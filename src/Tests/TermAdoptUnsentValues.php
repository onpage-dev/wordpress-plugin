<?php



namespace OnPage\Tests;



use OnPage\Env;
use OnPage\Tests\Support\Audit;
use OnPage\Tests\Support\Keep;



require_once dirname(__DIR__) . '/Env.php';
require_once __DIR__ . '/Support/Audit.php';
require_once __DIR__ . '/Support/Keep.php';



/**
 * End-to-end check that a term already on the site, which a payload with a new `local_key`
 * takes over by its name or its slug, keeps its description when the payload leaves it out,
 * like a term found by `local_key` does.
 *
 *   name          an unkeyed category, taken over by its name without `description`, keeps
 *                 its description and gets the `local_key`
 *   slug          the same, taken over by its slug
 *   empty         `description: ""` still clears the description of a term taken over
 *   sent          a sent description is still written on a term taken over
 *   map           a category taken over by its name with a `slug` map without `en` keeps
 *                 its English slug and description
 *   translation   an unkeyed Italian category, not linked to any translation group, taken
 *                 over by its name as the Italian translation of a new category, keeps its
 *                 description
 *
 * The unkeyed categories are created through `POST /woocommerce/categories` without a
 * `local_key`, which is how a term looks when the site, a theme or a product import made it.
 *
 * Needs WooCommerce and WPML with `en` (the default language) and `it` active on the test
 * site, and `product_cat` translatable.
 *
 * Create-and-delete flow: the categories are created here and removed again at the end, also
 * when an assertion fails. With `ONPAGE_TEST_KEEP=1` the final cleanup is skipped (see
 * `Support/Keep.php`).
 *
 * Configuration comes from the plugin `.env` (see `.env.example`):
 *
 *   WP_TEST_URL     base URL of the test WordPress site, e.g. http://localhost:8040
 *   WP_TEST_TOKEN   Bearer token, the same value stored in the `onpage_auth_token` option
 *
 * Run with: php src/Tests/TermAdoptUnsentValues.php
 */
class TermAdoptUnsentValues
{
    private const DEFAULT_LANGUAGE = 'en';
    private const LANGUAGES = ['en', 'it'];
    private const PATH = '/woocommerce/categories';

    /** scenario => local_key the takeover sends. */
    private const KEYS = [
        'name' => 'onpage-test-adopt-name',
        'slug' => 'onpage-test-adopt-slug',
        'empty' => 'onpage-test-adopt-empty',
        'sent' => 'onpage-test-adopt-sent',
        'map' => 'onpage-test-adopt-map',
        'translation' => 'onpage-test-adopt-translation',
    ];

    private string $base_url;
    private string $token;

    /** @var list<int> IDs of the unkeyed categories this run created, removed by teardown(). */
    private array $created_ids = [];

    /** @var list<string> Assertion failures collected during the run. */
    private array $failures = [];



    private function __construct(string $base_url, string $token)
    {
        $this->base_url = rtrim($base_url, '/');
        $this->token = $token;
    }



    // ------------------------------------------------------------------- transport

    /**
     * Performs one authenticated REST call against the test site, mirrored into the audit log.
     *
     * @return array{status: int, body: mixed} Decoded response, `body` null when not JSON.
     */
    private function request(string $method, string $path, mixed $body = null, string $query = ''): array
    {
        $url = $this->base_url . '/wp-json/onpage/v1' . $path . ($query === '' ? '' : '?' . $query);

        $handle = curl_init($url);
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        $payload = $body === null
            ? null
            : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_TIMEOUT, 60);

        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($handle, CURLOPT_POSTFIELDS, $payload);
        }

        curl_setopt($handle, CURLOPT_HTTPHEADER, $headers);

        Audit::request($method, $url, $payload);

        $started = microtime(true);
        $response = curl_exec($handle);
        $elapsed = microtime(true) - $started;
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);

        if ($response === false) {
            Audit::failure($error, $elapsed);

            throw new \RuntimeException("$method $url unreachable: $error");
        }

        Audit::response($status, (string) $response, $elapsed);

        return ['status' => $status, 'body' => json_decode((string) $response, true)];
    }

    /**
     * Performs a call that must answer `200`.
     *
     * Failures are raised, never `exit()`ed: PHP skips `finally` on exit, and skipping it
     * here would leave the fixture behind on the site.
     *
     * @throws \RuntimeException When the endpoint answers anything but `200`.
     */
    private function requireOk(string $method, string $path, mixed $body = null, string $query = ''): mixed
    {
        $response = $this->request($method, $path, $body, $query);
        if ($response['status'] !== 200) {
            throw new \RuntimeException(
                "$method $path answered {$response['status']}: "
                . json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        }

        return $response['body'];
    }

    /** Saves one category and returns the ID the endpoint answers. */
    private function saveCategory(array $item): int
    {
        $ids = $this->requireOk('POST', self::PATH, [$item]);
        $id = is_array($ids) ? (int) ($ids[0] ?? 0) : 0;
        if ($id <= 0) {
            throw new \RuntimeException('POST ' . self::PATH . ' answered no ID: ' . json_encode($ids));
        }

        return $id;
    }

    /** Creates a category without a `local_key`, as the site or a product import would. */
    private function createUnkeyed(array $item): int
    {
        $id = $this->saveCategory($item);
        $this->created_ids[] = $id;

        return $id;
    }

    /** @throws \RuntimeException When the category cannot be read back by its ID. */
    private function readCategory(int $id): array
    {
        foreach ((array) $this->requireOk('GET', self::PATH, null, 'id=' . $id) as $item) {
            if (is_array($item) && (int) ($item['id'] ?? 0) === $id) {
                return $item;
            }
        }

        throw new \RuntimeException('GET ' . self::PATH . "?id=$id did not return the category");
    }



    // ------------------------------------------------------------------ scenarios

    /** A category taken over by its name or its slug, with no `description`, keeps its own. */
    private function assertTakeoverKeepsDescription(): void
    {
        foreach (['name' => false, 'slug' => true] as $scenario => $send_slug) {
            $name = "On Page Test Adopt by $scenario";
            $slug = "onpage-test-adopt-by-$scenario";
            $id = $this->createUnkeyed(['name' => $name, 'slug' => $slug, 'description' => 'Description written on the site']);
            $this->check("$scenario.created.unkeyed", null, $this->readCategory($id)['local_key'] ?? null);

            $takeover = ['local_key' => self::KEYS[$scenario], 'name' => $name, 'parent' => null];
            if ($send_slug) {
                $takeover['slug'] = $slug;
            }

            $this->check("$scenario.same.term", $id, $this->saveCategory($takeover));
            $after = $this->readCategory($id);
            $this->check("$scenario.local_key", self::KEYS[$scenario], $after['local_key'] ?? null);
            $this->check("$scenario.description.kept", 'Description written on the site', $after['description'] ?? null);
        }
    }

    /** A description the takeover sends is written: `""` clears it, a text replaces it. */
    private function assertTakeoverWritesSentDescription(): void
    {
        foreach (['empty' => '', 'sent' => 'Description sent by the takeover'] as $scenario => $description) {
            $name = "On Page Test Adopt $scenario";
            $id = $this->createUnkeyed(['name' => $name, 'description' => 'Description written on the site']);

            $this->check("$scenario.same.term", $id, $this->saveCategory([
                'local_key' => self::KEYS[$scenario],
                'name' => $name,
                'description' => $description,
                'parent' => null,
            ]));
            $this->check("$scenario.description.written", $description, $this->readCategory($id)['description'] ?? null);
        }
    }

    /** A category taken over by its name with a `slug` map without `en` keeps its English slug. */
    private function assertTakeoverKeepsUnsentSlugLanguage(): void
    {
        $name = 'On Page Test Adopt map';
        $slug = 'onpage-test-adopt-map-custom';
        $id = $this->createUnkeyed(['name' => $name, 'slug' => $slug, 'description' => 'Description written on the site']);

        $this->check('map.same.term', $id, $this->saveCategory([
            'local_key' => self::KEYS['map'],
            'name' => ['en' => $name, 'it' => $name . ' IT'],
            'slug' => ['it' => 'onpage-test-adopt-map-it'],
            'parent' => null,
        ]));
        $after = $this->readCategory($id);
        $this->check('map.en.slug.kept', $slug, $after['slug'] ?? null);
        $this->check('map.en.description.kept', 'Description written on the site', $after['description'] ?? null);
    }

    /**
     * An Italian category outside any translation group, taken over by its name as the Italian
     * translation of a new category, keeps its description and joins the group.
     */
    private function assertTranslationTakeoverKeepsDescription(): void
    {
        $name = ['en' => 'On Page Test Adopt Translation', 'it' => 'On Page Test Adopt Traduzione'];
        $it_id = $this->createUnkeyed([
            'name' => ['it' => $name['it']],
            'description' => ['it' => 'Descrizione scritta sul sito'],
        ]);

        $base_id = $this->saveCategory(['local_key' => self::KEYS['translation'], 'name' => $name, 'parent' => null]);
        $base = $this->readCategory($base_id);
        $translations = is_array($base['translations'] ?? null) ? $base['translations'] : [];
        $this->check('translation.languages', self::LANGUAGES, self::sortedKeys($translations));
        $this->check('translation.it.same.term', $it_id, $translations['it'] ?? null);

        $it = $this->readCategory($it_id);
        $this->check('translation.it.local_key', self::KEYS['translation'], $it['local_key'] ?? null);
        $this->check('translation.it.description.kept', 'Descrizione scritta sul sito', $it['description'] ?? null);
    }



    // --------------------------------------------------------------------- support

    /** Records one comparison, printing the passing ones and collecting the rest. */
    private function check(string $label, mixed $expected, mixed $actual): void
    {
        if (self::normalize($expected) === self::normalize($actual)) {
            echo "  ok       $label\n";

            return;
        }

        $this->failures[] = sprintf(
            '%s: expected %s, got %s',
            $label,
            json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        echo "  FAILED   $label\n";
    }

    /** Flattens scalars to strings before comparing: IDs come back as int or string. */
    private static function normalize(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map([self::class, 'normalize'], $value);
        }

        return $value === null ? '' : (string) $value;
    }

    /** @return list<string> The languages of a translation map, sorted to compare as a set. */
    private static function sortedKeys(array $translations): array
    {
        $languages = array_map('strval', array_keys($translations));
        sort($languages);

        return $languages;
    }

    /**
     * Checks the site answers, accepts the token and has WPML with the test languages,
     * before anything is created.
     *
     * @throws \RuntimeException When the site is unreachable, rejects the token or lacks the languages.
     */
    private function preflight(): void
    {
        $response = $this->request('GET', '/languages');
        if ($response['status'] !== 200) {
            throw new \RuntimeException(
                "the site answered {$response['status']} on GET /languages: "
                . json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                . ' (wrong WP_TEST_URL or WP_TEST_TOKEN?)'
            );
        }

        $body = is_array($response['body']) ? $response['body'] : [];
        $languages = (array) ($body['languages'] ?? []);
        $has_languages = array_diff(self::LANGUAGES, $languages) === [];
        if (!($body['wpml_active'] ?? false) || !$has_languages || ($body['default'] ?? null) !== self::DEFAULT_LANGUAGE) {
            throw new \RuntimeException('the test needs WPML with en (default) and it active: ' . json_encode($body));
        }
    }

    /**
     * Removes the categories by `local_key` (every translation) and by the IDs this run
     * created, in case a takeover failed before it wrote the key.
     *
     * `?ignore=1` everywhere, and transport errors are downgraded to a warning: teardown runs
     * from a `finally`, so anything it threw would hide the failure the run is reporting.
     */
    private function teardown(): void
    {
        $calls = [[self::PATH, array_values(self::KEYS), 'ignore=1']];
        if ($this->created_ids !== []) {
            $calls[] = ['/terms', $this->created_ids, 'taxonomy=product_cat&ignore=1'];
        }

        foreach ($calls as [$path, $body, $query]) {
            try {
                $this->request('DELETE', $path, $body, $query);
            } catch (\RuntimeException $exception) {
                fwrite(STDERR, "  warning  cleanup of $path failed: {$exception->getMessage()}\n");
            }
        }
    }

    /** Prints the message on stderr and stops the run. Only before anything is created. */
    private static function fatal(string $message): never
    {
        fwrite(STDERR, "ERROR: $message\n");
        exit(1);
    }



    /** Builds the runner from `.env`, refusing to start without a target site. */
    public static function fromEnv(): self
    {
        if (!function_exists('curl_init')) {
            self::fatal("the PHP curl extension is not available");
        }

        $base_url = Env::get('WP_TEST_URL');
        $token = Env::get('WP_TEST_TOKEN');

        if (!is_string($base_url) || $base_url === '' || !is_string($token) || $token === '') {
            self::fatal("WP_TEST_URL and WP_TEST_TOKEN must be set in the .env file (see .env.example)");
        }

        return new self($base_url, $token);
    }

    /** Runs the whole flow and returns the process exit code. */
    public function run(): int
    {
        echo "test     terms taken over by name or slug keep a description the payload leaves out\n";
        echo "site     $this->base_url\n";

        try {
            $this->preflight();

            // A previous interrupted run would otherwise leave keyed categories behind, and a
            // takeover would then find them by local_key instead of taking them over.
            $this->teardown();

            try {
                // Independent scenarios: one failing must not hide the others.
                $scenarios = [
                    'assertTakeoverKeepsDescription',
                    'assertTakeoverWritesSentDescription',
                    'assertTakeoverKeepsUnsentSlugLanguage',
                    'assertTranslationTakeoverKeepsDescription',
                ];
                foreach ($scenarios as $scenario) {
                    try {
                        $this->$scenario();
                    } catch (\RuntimeException $exception) {
                        $this->failures[] = $exception->getMessage();
                    }
                }
            } finally {
                if (Keep::enabled()) {
                    echo "  cleanup  skipped, ONPAGE_TEST_KEEP is on: the data stays on the site\n";
                } else {
                    $this->teardown();
                    echo "  cleanup  categories removed\n";
                }
            }
        } catch (\RuntimeException $exception) {
            $this->failures[] = $exception->getMessage();
        }

        if ($this->failures !== []) {
            fwrite(STDERR, "\nFAILED: " . count($this->failures) . " problem(s)\n");
            foreach ($this->failures as $failure) {
                fwrite(STDERR, "  - $failure\n");
            }

            return 1;
        }

        echo "\nPASSED: terms taken over keep a description the payload leaves out\n";

        return 0;
    }
}



if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(TermAdoptUnsentValues::fromEnv()->run());
}
