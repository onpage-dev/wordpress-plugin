<?php



namespace OnPage\Tests;



use OnPage\Env;
use OnPage\Tests\Support\Audit;
use OnPage\Tests\Support\Keep;



require_once dirname(__DIR__) . '/Env.php';
require_once __DIR__ . '/Support/Audit.php';
require_once __DIR__ . '/Support/Keep.php';



/**
 * End-to-end check of what a term update does with `slug` and `parent`, on terms found by
 * `local_key` and on terms already on the site that the request takes over:
 *
 *   left out      an existing term keeps its slug and its parent, on
 *                 `POST /woocommerce/categories`, `POST /woocommerce/brands` (parent by
 *                 `local_key`) and `POST /terms` (parent by ID)
 *   taken over    a child category taken over by its slug keeps its parent; a category taken
 *                 over by its name keeps its slug
 *   sent          `slug: ""` makes the slug from the name again, a slug is written,
 *                 `parent: null` (or `0` on `/terms`) moves the term to the top level and a
 *                 parent moves it there
 *   new           a new term without them goes to the top level, with the slug WordPress
 *                 makes from the name
 *   languages     with WPML (`en` default and `it` active), a payload without `slug` keeps the
 *                 slug of every translation, and a map without `it` keeps the Italian one
 *   shared slug   with WPML, an English and an Italian category with the same slug keep it
 *                 when the payload leaves `slug` out, whichever is older, found by `local_key`
 *                 or taken over by name or slug, and both get the rest of the payload
 *   new language  with WPML, a translation created without `parent` goes under the parent's
 *                 Italian term, or to the top level when there is none; an existing one keeps
 *                 its own parent
 *
 * The categories taken over are created through `POST /woocommerce/categories` without a
 * `local_key`, as the site or a product import would leave them. Without WPML the language,
 * shared slug and new language scenarios are skipped and the rest runs as is.
 *
 * Needs WooCommerce, with brands (`product_brand`), on the test site.
 *
 * Create-and-delete flow: the terms are created here and removed again at the end, also when
 * an assertion fails. With `ONPAGE_TEST_KEEP=1` the final cleanup is skipped (see
 * `Support/Keep.php`).
 *
 * Configuration comes from the plugin `.env` (see `.env.example`):
 *
 *   WP_TEST_URL     base URL of the test WordPress site, e.g. http://localhost:8040
 *   WP_TEST_TOKEN   Bearer token, the same value stored in the `onpage_auth_token` option
 *
 * Run with: php src/Tests/TermSlugParentUnsent.php
 */
class TermSlugParentUnsent
{
    private const CATEGORIES = '/woocommerce/categories';
    private const BRANDS = '/woocommerce/brands';
    private const PREFIX = 'onpage-test-slugparent-';

    private string $base_url;
    private string $token;
    private bool $wpml = false;

    /** @var array<string, list<string>> endpoint => local_keys this run wrote, removed by teardown(). */
    private array $keys = [self::CATEGORIES => [], self::BRANDS => []];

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

    /** Saves one term on `$path` and returns the ID the endpoint answers. */
    private function save(string $path, array $item): int
    {
        if (isset($item['local_key']) && isset($this->keys[$path])) {
            $this->keys[$path][] = (string) $item['local_key'];
        }

        $ids = $this->requireOk('POST', $path, [$item]);
        $id = is_array($ids) ? (int) ($ids[0] ?? 0) : 0;
        if ($id <= 0) {
            throw new \RuntimeException("POST $path answered no ID: " . json_encode($ids));
        }

        return $id;
    }

    /** Saves one `product_cat` term through `POST /terms`, where `parent` is a term ID. */
    private function saveThroughTerms(array $item): int
    {
        $this->keys[self::CATEGORIES][] = (string) $item['local_key'];

        $ids = $this->requireOk('POST', '/terms', [['taxonomy' => 'product_cat'] + $item]);
        $id = is_array($ids) ? (int) ($ids[0] ?? 0) : 0;
        if ($id <= 0) {
            throw new \RuntimeException('POST /terms answered no ID: ' . json_encode($ids));
        }

        return $id;
    }

    /** Creates a category without a `local_key`, as the site or a product import would. */
    private function createUnkeyed(array $item): int
    {
        $id = $this->save(self::CATEGORIES, $item);
        $this->created_ids[] = $id;

        return $id;
    }

    /** @throws \RuntimeException When the term cannot be read back by its ID. */
    private function read(string $path, int $id): array
    {
        foreach ((array) $this->requireOk('GET', $path, null, 'id=' . $id) as $item) {
            if (is_array($item) && (int) ($item['id'] ?? 0) === $id) {
                return $item;
            }
        }

        throw new \RuntimeException("GET $path?id=$id did not return the term");
    }

    private static function key(string $name): string
    {
        return self::PREFIX . $name;
    }



    // ------------------------------------------------------------------ scenarios

    /** Categories and brands found by local_key keep a slug and a parent the payload leaves out. */
    private function assertLeftOutKeeps(): void
    {
        foreach (['category' => self::CATEGORIES, 'brand' => self::BRANDS] as $label => $path) {
            $parent = $this->save($path, ['local_key' => self::key("$label-parent"), 'name' => "On Page Test SP $label parent"]);
            $name = "On Page Test SP $label child";
            $id = $this->save($path, [
                'local_key' => self::key("$label-child"),
                'name' => $name,
                'slug' => self::key("$label-child-custom"),
                'parent' => self::key("$label-parent"),
            ]);
            $this->check("$label.created.parent", $parent, $this->read($path, $id)['parent'] ?? null);

            // The request the connector sends when neither the slug nor the parent is mapped.
            $this->check("$label.leftout.same.term", $id, $this->save($path, ['local_key' => self::key("$label-child"), 'name' => $name . ' renamed']));
            $after = $this->read($path, $id);
            $this->check("$label.leftout.slug.kept", self::key("$label-child-custom"), $after['slug'] ?? null);
            $this->check("$label.leftout.parent.kept", $parent, $after['parent'] ?? null);
        }
    }

    /** `POST /terms`, with the parent as a term ID, keeps a slug and a parent it leaves out; `0` moves to the top level. */
    private function assertTermsEndpointKeeps(): void
    {
        $parent = $this->saveThroughTerms(['local_key' => self::key('terms-parent'), 'name' => 'On Page Test SP terms parent']);
        $name = 'On Page Test SP terms child';
        $id = $this->saveThroughTerms([
            'local_key' => self::key('terms-child'),
            'name' => $name,
            'slug' => self::key('terms-child-custom'),
            'parent' => $parent,
        ]);

        $this->check('terms.leftout.same.term', $id, $this->saveThroughTerms(['local_key' => self::key('terms-child'), 'name' => $name]));
        $after = $this->read(self::CATEGORIES, $id);
        $this->check('terms.leftout.slug.kept', self::key('terms-child-custom'), $after['slug'] ?? null);
        $this->check('terms.leftout.parent.kept', $parent, $after['parent'] ?? null);

        $this->saveThroughTerms(['local_key' => self::key('terms-child'), 'name' => $name, 'parent' => 0]);
        $this->check('terms.zero.parent.top', 0, $this->read(self::CATEGORIES, $id)['parent'] ?? null);
    }

    /** A slug and a parent that are sent are still written: "" and null included. */
    private function assertSentIsWritten(): void
    {
        $parent = $this->save(self::CATEGORIES, ['local_key' => self::key('sent-parent'), 'name' => 'On Page Test SP sent parent']);
        $other = $this->save(self::CATEGORIES, ['local_key' => self::key('sent-other'), 'name' => 'On Page Test SP sent other']);
        $child = fn(string $case): array => [
            'local_key' => self::key("sent-$case"),
            'name' => "On Page Test SP sent $case",
            'slug' => self::key("sent-$case-custom"),
            'parent' => self::key('sent-parent'),
        ];

        // The request the connector sends today when neither is mapped: "" and null.
        $id = $this->save(self::CATEGORIES, $child('empty'));
        $this->save(self::CATEGORIES, ['slug' => '', 'parent' => null] + $child('empty'));
        $after = $this->read(self::CATEGORIES, $id);
        $this->check('sent.empty.slug.from.name', 'on-page-test-sp-sent-empty', $after['slug'] ?? null);
        $this->check('sent.null.parent.top', 0, $after['parent'] ?? null);

        $id = $this->save(self::CATEGORIES, $child('values'));
        $this->save(self::CATEGORIES, ['slug' => self::key('sent-values-new'), 'parent' => self::key('sent-other')] + $child('values'));
        $after = $this->read(self::CATEGORIES, $id);
        $this->check('sent.slug.written', self::key('sent-values-new'), $after['slug'] ?? null);
        $this->check('sent.parent.written', $other, $after['parent'] ?? null);
        $this->check('sent.parent.differs', true, $other !== $parent);

        $new = $this->save(self::CATEGORIES, ['local_key' => self::key('new'), 'name' => 'On Page Test SP new']);
        $created = $this->read(self::CATEGORIES, $new);
        $this->check('new.parent.top', 0, $created['parent'] ?? null);
        $this->check('new.slug.from.name', 'on-page-test-sp-new', $created['slug'] ?? null);
    }

    /** A child category taken over by its slug keeps its parent; one taken over by its name keeps its slug. */
    private function assertTakeoverKeeps(): void
    {
        $parent = $this->save(self::CATEGORIES, ['local_key' => self::key('takeover-parent'), 'name' => 'On Page Test SP takeover parent']);

        $name = 'On Page Test SP takeover by slug';
        $slug = self::key('takeover-slug-custom');
        $id = $this->createUnkeyed(['name' => $name, 'slug' => $slug, 'parent' => self::key('takeover-parent')]);
        $this->check('takeover.slug.same.term', $id, $this->save(self::CATEGORIES, ['local_key' => self::key('takeover-slug'), 'name' => $name, 'slug' => $slug]));
        $this->check('takeover.slug.parent.kept', $parent, $this->read(self::CATEGORIES, $id)['parent'] ?? null);

        $name = 'On Page Test SP takeover by name';
        $slug = self::key('takeover-name-custom');
        $id = $this->createUnkeyed(['name' => $name, 'slug' => $slug]);
        $this->check('takeover.name.same.term', $id, $this->save(self::CATEGORIES, ['local_key' => self::key('takeover-name'), 'name' => $name]));
        $this->check('takeover.name.slug.kept', $slug, $this->read(self::CATEGORIES, $id)['slug'] ?? null);
    }

    /** With WPML, a payload without `slug` keeps every translation's slug; a map without `it` keeps the Italian one. */
    private function assertLanguagesKeep(): void
    {
        if (!$this->wpml) {
            echo "  skipped  languages: WPML is not active\n";

            return;
        }

        $key = self::key('languages');
        $name = ['en' => 'On Page Test SP languages', 'it' => 'On Page Test SP lingue'];
        $slug = ['en' => self::key('languages-en-custom'), 'it' => self::key('languages-it-custom')];
        $id = $this->save(self::CATEGORIES, ['local_key' => $key, 'name' => $name, 'slug' => $slug]);
        $it_id = (int) ($this->read(self::CATEGORIES, $id)['translations']['it'] ?? 0);
        $this->check('languages.it.created', true, $it_id > 0);

        $this->save(self::CATEGORIES, ['local_key' => $key, 'name' => $name]);
        $this->check('languages.leftout.en.slug.kept', $slug['en'], $this->read(self::CATEGORIES, $id)['slug'] ?? null);
        $this->check('languages.leftout.it.slug.kept', $slug['it'], $this->read(self::CATEGORIES, $it_id)['slug'] ?? null);

        $this->save(self::CATEGORIES, ['local_key' => $key, 'name' => $name, 'slug' => ['en' => self::key('languages-en-new')]]);
        $this->check('languages.map.en.slug.written', self::key('languages-en-new'), $this->read(self::CATEGORIES, $id)['slug'] ?? null);
        $this->check('languages.map.it.slug.kept', $slug['it'], $this->read(self::CATEGORIES, $it_id)['slug'] ?? null);
    }

    /**
     * With WPML, an English and an Italian category may have the same slug, while WordPress's
     * duplicate check on update ignores the language: the one it does not find first used to
     * fail with `duplicate_term_slug` when the payload left `slug` out, after the base term had
     * been written. Each case builds the pair through the API (WPML gives the second term the
     * same slug, since it is free in its language), then sends the group three times without
     * `slug`: once to take the Italian term over, once more with both terms in one group and the
     * names unchanged, and once with new names. Both slugs stay, and both terms get the
     * description and the name; a name with `&` is stored as WordPress stores it (`&amp;`), on
     * the term written past the duplicate check as on the other one.
     *
     *   translation   the English term is older; the Italian one is taken over by its name,
     *                 then found by `local_key`
     *   base          the Italian term is older; the English one is found by `local_key`
     *   base-name     the Italian term is older; the English one is taken over by its name
     *   base-slug     the Italian term is older; the English one is taken over by its slug,
     *                 sent as a map without `it`
     *
     * Last, the Italian term of the first pair is sent a slug that another category owns: it
     * keeps its own, shared slug, as a term whose slug is not shared does.
     */
    private function assertSharedSlugKept(): void
    {
        if (!$this->wpml) {
            echo "  skipped  shared slug: WPML is not active\n";

            return;
        }

        foreach (['translation', 'base', 'base-name', 'base-slug'] as $case) {
            $key = self::key("shared-$case");
            $slug = self::key("shared-$case-slug");
            $name = ['en' => "On Page Test SP shared $case", 'it' => "On Page Test SP condiviso $case"];
            $italian = ['name' => ['it' => $name['it']], 'slug' => ['it' => $slug]];
            $english = ['name' => ['en' => $name['en']], 'slug' => ['en' => $slug]];

            if ($case === 'translation') {
                $en_id = $this->save(self::CATEGORIES, ['local_key' => $key] + $english);
                $it_id = $this->createUnkeyed($italian);
            } else {
                $it_id = $this->createUnkeyed($italian);
                $en_id = $case === 'base'
                    ? $this->save(self::CATEGORIES, ['local_key' => $key] + $english)
                    : $this->createUnkeyed($english);
            }

            // Without the shared slug the case would pass without testing anything.
            $this->check("shared.$case.precondition.en.slug", $slug, $this->read(self::CATEGORIES, $en_id)['slug'] ?? null);
            $this->check("shared.$case.precondition.it.slug", $slug, $this->read(self::CATEGORIES, $it_id)['slug'] ?? null);

            $first = ['local_key' => $key, 'name' => $name, 'description' => ['en' => "$case en 1", 'it' => "$case it 1"]];
            if ($case === 'base-slug') {
                $first['slug'] = ['en' => $slug];
            }
            $second = ['local_key' => $key, 'name' => $name, 'description' => ['en' => "$case en 2", 'it' => "$case it 2"]];
            $third = [
                'local_key' => $key,
                'name' => ['en' => $name['en'] . ' & renamed', 'it' => $name['it'] . ' & renamed'],
                'description' => ['en' => "$case en 3", 'it' => "$case it 3"],
            ];

            foreach (['takeover' => $first, 'group' => $second, 'renamed' => $third] as $step => $item) {
                $response = $this->request('POST', self::CATEGORIES, [$item]);
                $this->check("shared.$case.$step.status", 200, $response['status']);
                $this->check("shared.$case.$step.same.term", $en_id, is_array($response['body']) ? ($response['body'][0] ?? null) : null);

                $en = $this->read(self::CATEGORIES, $en_id);
                $it = $this->read(self::CATEGORIES, $it_id);
                $this->check("shared.$case.$step.it.in.group", $it_id, $en['translations']['it'] ?? null);
                $this->check("shared.$case.$step.en.slug.kept", $slug, $en['slug'] ?? null);
                $this->check("shared.$case.$step.it.slug.kept", $slug, $it['slug'] ?? null);
                $this->check("shared.$case.$step.en.description.written", $item['description']['en'], $en['description'] ?? null);
                $this->check("shared.$case.$step.it.description.written", $item['description']['it'], $it['description'] ?? null);
                $this->check("shared.$case.$step.en.name.written", str_replace('&', '&amp;', $item['name']['en']), $en['name'] ?? null);
                $this->check("shared.$case.$step.it.name.written", str_replace('&', '&amp;', $item['name']['it']), $it['name'] ?? null);
            }

            if ($case === 'translation') {
                $owned = $this->save(self::CATEGORIES, [
                    'local_key' => self::key('shared-other'),
                    'name' => ['it' => 'On Page Test SP condiviso altro'],
                    'slug' => ['it' => self::key('shared-other-slug')],
                ]);
                $item = ['slug' => ['it' => self::key('shared-other-slug')], 'description' => ['en' => 'owned en', 'it' => 'owned it']] + $third;
                $this->check('shared.owned.status', 200, $this->request('POST', self::CATEGORIES, [$item])['status']);
                $it = $this->read(self::CATEGORIES, $it_id);
                $this->check('shared.owned.it.slug.kept', $slug, $it['slug'] ?? null);
                $this->check('shared.owned.it.description.written', 'owned it', $it['description'] ?? null);
                $this->check('shared.owned.owner.slug.kept', self::key('shared-other-slug'), $this->read(self::CATEGORIES, $owned)['slug'] ?? null);
            }
        }
    }

    /**
     * With WPML, a translation that a request creates while `parent` is left out goes under the
     * Italian term of the parent the English term keeps, as when the connector adds a language
     * with the parent unmapped; to the top level when that parent has no Italian term. An
     * existing translation keeps its own parent, here one the resolution would not give. Last,
     * a parent and its child get `it` in the same request.
     *
     * A same-language term with the translated name is taken over before anything is created:
     * under the parent's Italian term first, then at the top level, where 1.2.0 looked. It
     * keeps its own parent and slug.
     */
    private function assertNewTranslationParent(): void
    {
        if (!$this->wpml) {
            echo "  skipped  new translation parent: WPML is not active\n";

            return;
        }

        $name = fn(string $case): array => ['en' => "On Page Test SP tr $case", 'it' => "On Page Test SP tr $case it"];
        $italian = fn(int $id): int => (int) ($this->read(self::CATEGORIES, $id)['translations']['it'] ?? 0);
        $parent_of = fn(int $id): mixed => $id > 0 ? ($this->read(self::CATEGORIES, $id)['parent'] ?? null) : null;

        // English child of a parent that has an Italian term; then the child gets `it`.
        $parent = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-parent'), 'name' => $name('parent')]);
        $parent_it = $italian($parent);
        $this->check('translation.parent.it.created', true, $parent_it > 0);
        $child = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-child'), 'name' => ['en' => $name('child')['en']], 'parent' => self::key('tr-parent')]);
        $this->save(self::CATEGORIES, ['local_key' => self::key('tr-child'), 'name' => $name('child')]);
        $child_it = $italian($child);
        $this->check('translation.new.created', true, $child_it > 0);
        $this->check('translation.new.under.parent.it', $parent_it, $parent_of($child_it));
        $this->check('translation.new.base.parent.kept', $parent, $parent_of($child));

        // An Italian term with the translated name, at the top level and in no group, is taken
        // over as 1.2.0 did, with its parent and slug, instead of getting a second Italian term
        // under the parent's one.
        $loose = $this->createUnkeyed(['name' => ['it' => $name('loose')['it']]]);
        $loose_before = $this->read(self::CATEGORIES, $loose);
        $this->check('translation.toplevel.precondition.top', 0, $loose_before['parent'] ?? null);
        $loose_child = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-loose'), 'name' => ['en' => $name('loose')['en']], 'parent' => self::key('tr-parent')]);
        $this->save(self::CATEGORIES, ['local_key' => self::key('tr-loose'), 'name' => $name('loose')]);
        $loose_after = $this->read(self::CATEGORIES, $loose);
        $this->check('translation.toplevel.taken.over', $loose, $italian($loose_child));
        $this->check('translation.toplevel.parent.kept', 0, $loose_after['parent'] ?? null);
        $this->check('translation.toplevel.slug.kept', $loose_before['slug'] ?? null, $loose_after['slug'] ?? null);
        $this->check('translation.toplevel.base.parent.kept', $parent, $parent_of($loose_child));

        // With a term of that name under the parent's Italian term too, that one comes first.
        $nested = $this->createUnkeyed(['name' => ['it' => $name('both')['it']], 'parent' => self::key('tr-parent')]);
        $top = $this->createUnkeyed(['name' => ['it' => $name('both')['it']]]);
        $this->check('translation.nested.precondition.nested', $parent_it, $parent_of($nested));
        $this->check('translation.nested.precondition.top', 0, $parent_of($top));
        $both = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-both'), 'name' => ['en' => $name('both')['en']], 'parent' => self::key('tr-parent')]);
        $this->save(self::CATEGORIES, ['local_key' => self::key('tr-both'), 'name' => $name('both')]);
        $this->check('translation.nested.taken.over', $nested, $italian($both));
        $this->check('translation.nested.top.left.out', null, $this->read(self::CATEGORIES, $top)['local_key'] ?? null);

        // The parent has no Italian term: the new translation goes to the top level.
        $lone = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-lone'), 'name' => ['en' => $name('lone')['en']]]);
        $orphan = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-orphan'), 'name' => ['en' => $name('orphan')['en']], 'parent' => self::key('tr-lone')]);
        $this->save(self::CATEGORIES, ['local_key' => self::key('tr-orphan'), 'name' => $name('orphan')]);
        $orphan_it = $italian($orphan);
        $this->check('translation.untranslated.parent.created', true, $orphan_it > 0);
        $this->check('translation.untranslated.parent.top', 0, $parent_of($orphan_it));
        $this->check('translation.untranslated.parent.base.kept', $lone, $parent_of($orphan));

        // The Italian child moved under another Italian parent keeps it when the group is sent again.
        $other = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-other'), 'name' => $name('other')]);
        $other_it = $italian($other);
        $this->requireOk('POST', '/terms', [['taxonomy' => 'product_cat', 'id' => $child_it, 'name' => ['it' => $name('child')['it']], 'parent' => $other_it]]);
        $this->check('translation.existing.moved', $other_it, $parent_of($child_it));
        $this->save(self::CATEGORIES, ['local_key' => self::key('tr-child'), 'name' => $name('child')]);
        $this->check('translation.existing.parent.kept', $other_it, $parent_of($child_it));
        $this->check('translation.existing.base.parent.kept', $parent, $parent_of($child));

        // One request gives `it` to the parent and to its child.
        $batch_parent = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-batch-parent'), 'name' => ['en' => $name('batch parent')['en']]]);
        $batch_child = $this->save(self::CATEGORIES, ['local_key' => self::key('tr-batch-child'), 'name' => ['en' => $name('batch child')['en']], 'parent' => self::key('tr-batch-parent')]);
        $this->requireOk('POST', self::CATEGORIES, [
            ['local_key' => self::key('tr-batch-parent'), 'name' => $name('batch parent')],
            ['local_key' => self::key('tr-batch-child'), 'name' => $name('batch child')],
        ]);
        $batch_parent_it = $italian($batch_parent);
        $this->check('translation.batch.parent.it.created', true, $batch_parent_it > 0);
        $this->check('translation.batch.under.parent.it', $batch_parent_it, $parent_of($italian($batch_child)));
        $this->check('translation.batch.base.parent.kept', $batch_parent, $parent_of($batch_child));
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

        if (is_bool($value)) {
            return $value ? '1' : '';
        }

        return $value === null ? '' : (string) $value;
    }

    /**
     * Checks the site answers and accepts the token, and reads whether WPML has the test
     * languages, before anything is created.
     *
     * @throws \RuntimeException When the site is unreachable or rejects the token.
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
        $this->wpml = ($body['wpml_active'] ?? false)
            && array_diff(['en', 'it'], $languages) === []
            && ($body['default'] ?? null) === 'en';
        echo '  wpml     ' . ($this->wpml ? 'en (default) and it active' : 'not active, or without en (default) and it') . "\n";
    }

    /**
     * Removes the terms by `local_key` (children first, every translation) and the unkeyed
     * categories by the IDs this run created, in case a takeover failed before it wrote the key.
     *
     * `?ignore=1` everywhere, and transport errors are downgraded to a warning: teardown runs
     * from a `finally`, so anything it threw would hide the failure the run is reporting.
     */
    private function teardown(): void
    {
        $all = [
            'category-child', 'category-parent', 'brand-child', 'brand-parent', 'terms-child', 'terms-parent',
            'sent-empty', 'sent-values', 'sent-parent', 'sent-other', 'new', 'takeover-slug', 'takeover-name',
            'takeover-parent', 'languages', 'shared-translation', 'shared-base', 'shared-base-name',
            'shared-base-slug', 'shared-other', 'tr-child', 'tr-orphan', 'tr-batch-child', 'tr-loose', 'tr-both', 'tr-parent', 'tr-lone',
            'tr-other', 'tr-batch-parent',
        ];
        $keys = array_map([self::class, 'key'], $all);

        $calls = [
            [self::CATEGORIES, $keys, 'ignore=1'],
            [self::BRANDS, $keys, 'ignore=1'],
        ];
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
        echo "test     term updates keep a slug and a parent they leave out\n";
        echo "site     $this->base_url\n";

        try {
            $this->preflight();

            // A previous interrupted run would otherwise leave keyed terms behind, and a
            // takeover would then find them by local_key instead of taking them over.
            $this->teardown();

            try {
                // Independent scenarios: one failing must not hide the others.
                $scenarios = [
                    'assertLeftOutKeeps',
                    'assertTermsEndpointKeeps',
                    'assertSentIsWritten',
                    'assertTakeoverKeeps',
                    'assertLanguagesKeep',
                    'assertSharedSlugKept',
                    'assertNewTranslationParent',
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
                    echo "  cleanup  categories and brands removed\n";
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

        echo "\nPASSED: term updates keep a slug and a parent they leave out, and write the ones they send\n";

        return 0;
    }
}



if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(TermSlugParentUnsent::fromEnv()->run());
}
