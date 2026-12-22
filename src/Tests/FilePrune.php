<?php



namespace OnPage\Tests;



use OnPage\Env;
use OnPage\Tests\Support\Audit;
use OnPage\Tests\Support\Keep;



require_once dirname(__DIR__) . '/Env.php';
require_once __DIR__ . '/Support/Audit.php';
require_once __DIR__ . '/Support/Keep.php';



/**
 * End-to-end check for `file_prune` on saves and for `GET`/`DELETE /media/unused`.
 *
 * A post with an ACF `file` field, a repeater of files and a featured image gets new files, as
 * when On Page® regenerates a PDF. Without `file_prune` the old files stay; with it they are
 * deleted at the end of the request, and listed in the `X-OnPage-Pruned-Media` header. A file
 * still used by another post, a file not imported by On Page® (no token) and a file of a trashed
 * post are never deleted, by `file_prune` or by `/media/unused`; nor is one that only a product's short
 * description, a term's description or a page shows (a block, a page builder's shortcode, a gallery in a
 * text field, an encoded link, a `[gallery]` of the attached images). An image left out of an ACF gallery
 * or of a WooCommerce product gallery, a file replaced through `files` and a replaced product image
 * are pruned like a post field.
 *
 * Files are uploaded with `POST /media` and a `token`, so they count as imported by On Page®
 * without needing internet access.
 *
 * Create-and-delete flow; with `ONPAGE_TEST_KEEP=1` the final teardown is skipped.
 *
 * Needs a site with ACF and WooCommerce. Configuration from the plugin `.env`:
 *
 *   WP_TEST_URL     base URL of the test WordPress site, e.g. http://localhost:8040
 *   WP_TEST_TOKEN   Bearer token, the same value stored in the `onpage_auth_token` option
 *
 * Run with: php src/Tests/FilePrune.php
 */
class FilePrune
{
    private const POST_TYPE = 'onpage_test_prune';
    private const FIELD_GROUP_TITLE = 'On Page Test :: file prune';
    private const FIELD_GROUP_KEY = 'group_onpage_test_prune';
    private const KEY_MAIN = 'onpage-test-prune-main';
    private const KEY_OTHER = 'onpage-test-prune-other';
    private const KEY_TRASHED = 'onpage-test-prune-trashed';
    private const KEY_PRODUCT = 'onpage-test-prune-product';
    private const KEY_CATEGORY = 'onpage-test-prune-category';

    /** A 1x1 transparent PNG. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $base_url;
    private string $token;
    private string $run_id;

    /** @var array<string, int> Attachments uploaded by this run, by label. */
    private array $files = [];

    /** @var array<string, string> Their URLs, by label. */
    private array $urls = [];

    /** @var list<string> */
    private array $failures = [];



    private function __construct(string $base_url, string $token)
    {
        $this->base_url = rtrim($base_url, '/');
        $this->token = $token;
        $this->run_id = bin2hex(random_bytes(4));
    }



    /**
     * One authenticated REST call, mirrored into the audit log.
     *
     * @return array{status: int, body: mixed, headers: array<string, string>}
     */
    private function request(string $method, string $path, mixed $body = null, string $query = '', ?array $multipart = null): array
    {
        $url = $this->base_url . '/wp-json/onpage/v1' . $path . ($query === '' ? '' : '?' . $query);

        $handle = curl_init($url);
        $headers = ['Authorization: Bearer ' . $this->token, 'Accept: application/json'];
        $payload = $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response_headers = [];

        curl_setopt($handle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($handle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($handle, CURLOPT_TIMEOUT, 120);
        curl_setopt($handle, CURLOPT_HEADERFUNCTION, static function ($handle, string $line) use (&$response_headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) $response_headers[strtolower(trim($parts[0]))] = trim($parts[1]);

            return strlen($line);
        });

        if ($multipart !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $multipart);
            $payload = '(multipart: ' . implode(', ', array_keys($multipart)) . ')';
        } elseif ($payload !== null) {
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

        return ['status' => $status, 'body' => json_decode((string) $response, true), 'headers' => $response_headers];
    }

    /** A call that must answer `200`; returns the whole response. */
    private function requireOk(string $method, string $path, mixed $body = null, string $query = '', ?array $multipart = null): array
    {
        $response = $this->request($method, $path, $body, $query, $multipart);
        if ($response['status'] !== 200) {
            throw new \RuntimeException(
                "$method $path answered {$response['status']}: "
                . json_encode($response['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );
        }

        return $response;
    }

    private function check(string $step, bool $ok, string $detail = ''): void
    {
        if ($ok) {
            echo "  ok       $step\n";
            return;
        }

        $this->failures[] = $step . ($detail === '' ? '' : " ($detail)");
    }



    // ------------------------------------------------------------------ fixture

    private function createFixture(): void
    {
        $this->requireOk('POST', '/post-types', [[
            'post_type' => self::POST_TYPE,
            'singular_label' => 'On Page Test Prune',
            'plural_label' => 'On Page Test Prune',
            'supports' => ['title', 'editor', 'thumbnail'],
        ]]);

        $this->requireOk('POST', '/field-groups', [[
            'title' => self::FIELD_GROUP_TITLE,
            'key' => self::FIELD_GROUP_KEY,
            'description' => 'Fixture of test src/Tests/FilePrune.php',
            'locations' => [
                ['param' => 'post_type', 'operator' => '==', 'value' => self::POST_TYPE],
            ],
            'fields' => [
                ['key' => 'prune_sheet', 'name' => 'prune_sheet', 'label' => 'Sheet', 'type' => 'file'],
                ['key' => 'prune_gallery', 'name' => 'prune_gallery', 'label' => 'Gallery', 'type' => 'gallery'],
                ['key' => 'prune_text', 'name' => 'prune_text', 'label' => 'Text', 'type' => 'wysiwyg'],
                [
                    'key' => 'prune_downloads',
                    'name' => 'prune_downloads',
                    'label' => 'Downloads',
                    'type' => 'repeater',
                    'sub_fields' => [
                        ['key' => 'prune_name', 'name' => 'prune_name', 'label' => 'Name', 'type' => 'text'],
                        ['key' => 'prune_file', 'name' => 'prune_file', 'label' => 'File', 'type' => 'file'],
                    ],
                ],
            ],
        ]]);

        echo "  fixture  post type and field group created\n";
    }

    /** Uploads a file; with `$onpage` it gets a token, as a file imported by On Page® does. */
    private function upload(string $label, bool $onpage = true): int
    {
        $path = tempnam(sys_get_temp_dir(), 'onpage-prune-');
        file_put_contents($path, base64_decode(self::PNG_BASE64));

        $fields = ['file' => new \CURLFile($path, 'image/png', "onpage-test-prune-$label.png")];
        if ($onpage) {
            $fields['token'] = "onpage-test-prune-{$this->run_id}-$label";
        }

        try {
            $items = $this->requireOk('POST', '/media', null, '', $fields)['body'];
        } finally {
            @unlink($path);
        }

        $id = (int) ($items[0]['attachment_id'] ?? 0);
        if ($id <= 0) {
            throw new \RuntimeException('POST /media did not return an attachment_id: ' . json_encode($items));
        }

        $this->urls[$label] = (string) ($items[0]['url'] ?? '');

        return $this->files[$label] = $id;
    }

    /** Whether an attachment is still in the Media Library. */
    private function exists(string $label): bool
    {
        $id = $this->files[$label];

        // The newest media come first: the files of this run are on the first page.
        $page = $this->requireOk('GET', '/media', null, 'per_page=100')['body'];
        foreach ((array) $page as $item) {
            if ((int) ($item['attachment_id'] ?? 0) === $id) return true;
        }

        return false;
    }

    /** @return array{ids: list<int>, pruned: list<int>} */
    private function savePost(string $local_key, array $fields, bool $prune): array
    {
        $element = [
            'type' => self::POST_TYPE,
            'title' => "On Page Test :: prune $local_key",
            'status' => 'draft',
            'local_key' => $local_key,
        ] + $fields;
        if ($prune) $element['file_prune'] = true;

        $response = $this->requireOk('POST', '/posts', [$element]);

        return ['ids' => (array) $response['body'], 'pruned' => self::prunedHeader($response)];
    }

    /** @return list<int> */
    private static function prunedHeader(array $response): array
    {
        $header = $response['headers'][strtolower('X-OnPage-Pruned-Media')] ?? '';

        return $header === '' ? [] : array_map('intval', explode(',', $header));
    }

    /** Compares the originals uploaded by this run; WPML copies listed next to them are ignored. */
    private function sameIds(array $actual, array $labels): bool
    {
        $actual = array_values(array_intersect($actual, $this->files));
        $expected = array_map(fn(string $label): int => $this->files[$label], $labels);
        sort($actual);
        sort($expected);

        return $actual === $expected;
    }

    /**
     * For a failure message: how the site sees the expected files a listing left out (token,
     * parent post), so an intermittent failure explains itself.
     */
    private function describeMissing(array $listed, array $labels): string
    {
        $media = [];
        foreach ((array) $this->requireOk('GET', '/media', null, 'per_page=100')['body'] as $item) {
            $media[(int) ($item['attachment_id'] ?? 0)] = $item;
        }

        $missing = [];
        foreach ($labels as $label) {
            $id = $this->files[$label];
            if (in_array($id, $listed, true)) continue;

            $item = $media[$id] ?? null;
            $missing[$label] = $item === null
                ? 'not in GET /media'
                : ['post_id' => $item['post_id'] ?? null, 'token' => $item['token'] ?? null];
        }

        return json_encode($missing, JSON_UNESCAPED_SLASHES);
    }

    /** Every unused attachment the site lists, walking all the pages. */
    private function listUnused(string $query = ''): array
    {
        $ids = [];
        $after = 0;
        for ($guard = 0; $guard < 200; $guard++) {
            $body = $this->requireOk('GET', '/media/unused', null, trim("after=$after&$query", '&'))['body'];
            foreach ((array) ($body['items'] ?? []) as $item) $ids[] = (int) $item['attachment_id'];

            if (($body['next_after'] ?? null) === null) return $ids;
            $after = (int) $body['next_after'];
        }

        throw new \RuntimeException('GET /media/unused never reached the end');
    }



    // ------------------------------------------------------------------ scenarios

    private function runSteps(): void
    {
        foreach (['sheet1', 'sheet2', 'row1', 'row2', 'thumb1', 'thumb2', 'shared', 'trashed', 'product1', 'product2', 'gallery1', 'gallery2', 'gallery3', 'files1', 'files2', 'pgallery1', 'pgallery2', 'excerpt', 'description', 'page_block', 'page_builder', 'page_link', 'page_text'] as $label) {
            $this->upload($label);
        }
        $this->upload('manual', false);
        echo '  media    uploaded ' . count($this->files) . " files\n";

        // 1. First save, then new files without file_prune: the old ones stay.
        $first = $this->savePost(self::KEY_MAIN, [
            'thumbnail' => $this->files['thumb1'],
            'acf_fields' => [
                'prune_sheet' => $this->files['sheet1'],
                'prune_downloads' => [['prune_name' => 'Scheda', 'prune_file' => $this->files['row1']]],
            ],
        ], false);
        $main_id = (int) ($first['ids'][0] ?? 0);

        $this->savePost(self::KEY_OTHER, ['acf_fields' => ['prune_sheet' => $this->files['shared']]], false);

        $second = $this->savePost(self::KEY_MAIN, [
            'thumbnail' => $this->files['thumb2'],
            'acf_fields' => [
                'prune_sheet' => $this->files['sheet2'],
                'prune_downloads' => [['prune_name' => 'Scheda', 'prune_file' => $this->files['row2']]],
            ],
        ], false);
        $this->check('without file_prune nothing is deleted', $second['pruned'] === [] && $this->exists('sheet1') && $this->exists('row1') && $this->exists('thumb1'));

        // 2. GET /media/unused lists the replaced files (and the ones not used yet), never a file
        //    in use or uploaded by hand.
        $unused = $this->listUnused();
        $expected_unused = ['sheet1', 'row1', 'thumb1', 'trashed', 'product1', 'product2', 'gallery1', 'gallery2', 'gallery3', 'files1', 'files2', 'pgallery1', 'pgallery2', 'excerpt', 'description', 'page_block', 'page_builder', 'page_link', 'page_text'];
        $this->check(
            'GET /media/unused lists the replaced files and the ones not used yet',
            $this->sameIds($unused, $expected_unused),
            'got ' . json_encode(array_values(array_intersect($unused, $this->files))) . ' files ' . json_encode($this->files)
                . ' missing ' . $this->describeMissing($unused, $expected_unused)
        );

        $page = $this->requireOk('GET', '/media/unused', null, "post_id=$main_id&per_page=1")['body'];
        $this->check(
            'GET /media/unused pages with next_after',
            count((array) ($page['items'] ?? [])) === 1 && is_int($page['next_after'] ?? null),
            json_encode($page)
        );

        // 3. With file_prune: the files the post stops using are deleted, and listed in the header.
        $third = $this->savePost(self::KEY_MAIN, [
            'thumbnail' => $this->files['thumb2'],
            'acf_fields' => [
                'prune_sheet' => $this->files['shared'],
                'prune_downloads' => [['prune_name' => 'Scheda', 'prune_file' => $this->files['row1']]],
            ],
        ], true);
        $this->check('file_prune deletes the replaced field and repeater files', $this->sameIds($third['pruned'], ['sheet2', 'row2']), 'header ' . json_encode($third['pruned']) . ' files ' . json_encode($this->files));
        $this->check('the deleted files are gone', !$this->exists('sheet2') && !$this->exists('row2'));
        $this->check('a file the post uses again is kept', $this->exists('row1'));
        $this->check('file_prune leaves files the save did not replace', $this->exists('sheet1') && $this->exists('thumb1'));

        // 4. A file another post still uses is not deleted.
        $fourth = $this->savePost(self::KEY_MAIN, ['acf_fields' => ['prune_sheet' => $this->files['manual']]], true);
        $this->check('a file used by another post is kept', $fourth['pruned'] === [] && $this->exists('shared'), 'header ' . json_encode($fourth['pruned']));

        // 5. A file not imported by On Page® is not deleted.
        $fifth = $this->savePost(self::KEY_MAIN, ['acf_fields' => ['prune_sheet' => $this->files['sheet1']]], true);
        $this->check('a file uploaded by hand is kept', $fifth['pruned'] === [] && $this->exists('manual'), 'header ' . json_encode($fifth['pruned']));

        // 6. The featured image is pruned like a field.
        $sixth = $this->savePost(self::KEY_MAIN, ['thumbnail' => $this->files['thumb1']], true);
        $this->check('a replaced featured image is deleted', $this->sameIds($sixth['pruned'], ['thumb2']), 'header ' . json_encode($sixth['pruned']));

        // 7. A trashed post keeps its files.
        $this->savePost(self::KEY_TRASHED, ['acf_fields' => ['prune_sheet' => $this->files['trashed']]], false);
        $this->requireOk('POST', '/posts', [['type' => self::POST_TYPE, 'local_key' => self::KEY_TRASHED, 'status' => 'trash']]);
        $this->check('a file of a trashed post is not unused', !in_array($this->files['trashed'], $this->listUnused(), true));

        // 8. WooCommerce product image.
        $this->requireOk('POST', '/woocommerce/products', [['local_key' => self::KEY_PRODUCT, 'name' => 'On Page Test Prune', 'status' => 'draft', 'image' => $this->files['product1']]]);
        $product = $this->requireOk('POST', '/woocommerce/products', [[
            'local_key' => self::KEY_PRODUCT, 'name' => 'On Page Test Prune', 'image' => $this->files['product2'], 'file_prune' => true,
        ]]);
        $this->check('a replaced product image is deleted', $this->sameIds(self::prunedHeader($product), ['product1']), 'header ' . json_encode(self::prunedHeader($product)));

        // 9. DELETE /media/unused with a list: deletes the unused ones, explains the others.
        $deleted = $this->requireOk('DELETE', '/media/unused', [$this->files['sheet1'], $this->files['thumb2'] ?? 0, $this->files['shared'], $this->files['manual'], $this->files['row1']])['body'];
        $reasons = [];
        foreach ((array) ($deleted['skipped'] ?? []) as $skip) $reasons[(int) $skip['attachment_id']] = $skip['reason'];
        $this->check(
            'DELETE /media/unused with a list skips what is used or not from On Page',
            ($reasons[$this->files['sheet1']] ?? null) === 'in_use'
                && ($reasons[$this->files['shared']] ?? null) === 'in_use'
                && ($reasons[$this->files['manual']] ?? null) === 'not_onpage'
                && ($reasons[$this->files['thumb2']] ?? null) === 'not_found'
                && ($reasons[$this->files['row1']] ?? null) === 'in_use',
            json_encode($deleted)
        );

        // 10. DELETE /media/unused without a body, scoped to the files attached to the post. While another
        //     post shows them with a [gallery], or in a loop of posts, none is deleted, although nothing
        //     names them.
        $this->savePost(self::KEY_MAIN, ['acf_fields' => ['prune_sheet' => $this->files['shared']]], false);
        $this->savePost(self::KEY_OTHER, ['acf_fields' => ['prune_sheet' => $this->files['shared'], 'prune_text' => "[gallery id=\"$main_id\"]"]], false);
        $shown = $this->requireOk('DELETE', '/media/unused', null, "post_id=$main_id")['body'];
        $this->check('a file attached to a post whose [gallery] another post shows is kept', ($shown['deleted'] ?? null) === [] && $this->exists('sheet1'), json_encode($shown));
        $loop = '<!-- wp:query --><!-- wp:post-template --><!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /--><!-- /wp:post-template --><!-- /wp:query -->';
        $this->savePost(self::KEY_OTHER, ['acf_fields' => ['prune_sheet' => $this->files['shared'], 'prune_text' => $loop]], false);
        $shown = $this->requireOk('DELETE', '/media/unused', null, "post_id=$main_id")['body'];
        $this->check('a file attached to a post that a loop of posts shows in a gallery is kept', ($shown['deleted'] ?? null) === [] && $this->exists('sheet1'), json_encode($shown));
        $this->savePost(self::KEY_OTHER, ['acf_fields' => ['prune_sheet' => $this->files['shared'], 'prune_text' => '']], false);
        $swept = $this->requireOk('DELETE', '/media/unused', null, "post_id=$main_id")['body'];
        $this->check('DELETE /media/unused deletes the unused files of the post', $this->sameIds((array) ($swept['deleted'] ?? []), ['sheet1']), json_encode($swept));
        $this->check('and keeps the ones in use', !$this->exists('sheet1') && $this->exists('thumb1') && $this->exists('shared') && $this->exists('row1'));

        // 11. ACF gallery: the image left out of the list is deleted, the ones kept stay.
        $this->savePost(self::KEY_MAIN, ['acf_fields' => ['prune_gallery' => [$this->files['gallery1'], $this->files['gallery2']]]], false);
        $gallery = $this->savePost(self::KEY_MAIN, ['acf_fields' => ['prune_gallery' => [$this->files['gallery2'], $this->files['gallery3']]]], true);
        $this->check('an image left out of an ACF gallery is deleted', $this->sameIds($gallery['pruned'], ['gallery1']), 'header ' . json_encode($gallery['pruned']));
        $this->check('the gallery images kept stay', $this->exists('gallery2') && $this->exists('gallery3'));

        // 12. `files` of POST /posts writes the same ACF fields: a replaced file is deleted.
        $this->savePost(self::KEY_MAIN, ['files' => ['prune_sheet' => $this->files['files1']]], false);
        $files = $this->savePost(self::KEY_MAIN, ['files' => ['prune_sheet' => $this->files['files2']]], true);
        $this->check('a file replaced through `files` is deleted', $this->sameIds($files['pruned'], ['files1']), 'header ' . json_encode($files['pruned']));
        $this->check('the file another post uses is still kept', $this->exists('shared'));

        // 13. WooCommerce product gallery.
        $this->requireOk('POST', '/woocommerce/products', [['local_key' => self::KEY_PRODUCT, 'name' => 'On Page Test Prune', 'gallery' => [$this->files['pgallery1'], $this->files['pgallery2']]]]);
        $product_gallery = $this->requireOk('POST', '/woocommerce/products', [[
            'local_key' => self::KEY_PRODUCT, 'name' => 'On Page Test Prune', 'gallery' => [$this->files['pgallery2']], 'file_prune' => true,
        ]]);
        $this->check('an image left out of a product gallery is deleted', $this->sameIds(self::prunedHeader($product_gallery), ['pgallery1']), 'header ' . json_encode(self::prunedHeader($product_gallery)));
        $this->check('the product image and the gallery image kept stay', $this->exists('pgallery2') && $this->exists('product2'));

        // 14. A file only a text shows: a product's short description (its excerpt), a term's description.
        $this->requireOk('POST', '/woocommerce/products', [[
            'local_key' => self::KEY_PRODUCT, 'name' => 'On Page Test Prune',
            'short_description' => '<p><img class="wp-image-' . $this->files['excerpt'] . '" src="https://example.com/x.png"></p>',
        ]]);
        $this->requireOk('POST', '/woocommerce/categories', [[
            'local_key' => self::KEY_CATEGORY, 'name' => 'On Page Test Prune',
            'description' => '<a href="https://example.com/?attachment_id=' . $this->files['description'] . '">Scheda</a>',
        ]]);
        $unused = $this->listUnused();
        $this->check('a file only a product short description shows is not unused', !in_array($this->files['excerpt'], $unused, true));
        $this->check('a file only a term description shows is not unused', !in_array($this->files['description'], $unused, true));
        $this->requireOk('POST', '/woocommerce/products', [['local_key' => self::KEY_PRODUCT, 'name' => 'On Page Test Prune', 'short_description' => '']]);
        $this->check('and is unused once the text no longer shows it', in_array($this->files['excerpt'], $this->listUnused(), true));

        // 15. A file only a page shows, in ways that name it differently: each is the only use of its file.
        $encoded = rawurlencode($this->urls['page_link']);
        $this->savePost(self::KEY_OTHER, [
            'content' => '<!-- wp:acf/hero {"name":"acf/hero","data":{"immagine":' . $this->files['page_block'] . '},"mode":"preview"} /-->'
                . "\n\n[vc_single_image image=\"{$this->files['page_builder']}\" img_size=\"full\"]"
                . "\n\n[vc_btn title=\"PDF\" link=\"url:$encoded|title:PDF\"]",
            'acf_fields' => ['prune_sheet' => $this->files['shared'], 'prune_text' => '<p>Foto</p>[gallery ids="' . $this->files['page_text'] . '"]'],
        ], false);
        $labels = ['page_block', 'page_builder', 'page_link', 'page_text'];
        $unused = $this->listUnused();
        foreach ($labels as $label) {
            $this->check("a file only a page shows is not unused ($label)", !in_array($this->files[$label], $unused, true));
        }
        $kept = $this->requireOk('DELETE', '/media/unused', array_map(fn(string $label): int => $this->files[$label], $labels))['body'];
        $this->check('and DELETE /media/unused keeps it', ($kept['deleted'] ?? null) === [] && count((array) ($kept['skipped'] ?? [])) === count($labels), json_encode($kept));

        $this->savePost(self::KEY_OTHER, ['content' => 'x', 'acf_fields' => ['prune_sheet' => $this->files['shared'], 'prune_text' => '']], false);
        $unused = $this->listUnused();
        $this->check('and is unused once the page no longer shows it', array_diff(array_map(fn(string $label): int => $this->files[$label], $labels), $unused) === [], json_encode($unused));

        // 16. A flag that is not a boolean is rejected.
        $bad = $this->request('POST', '/posts', [['type' => self::POST_TYPE, 'local_key' => self::KEY_MAIN, 'title' => 'x', 'file_prune' => 'yes']]);
        $this->check("file_prune 'yes': 400 invalid_param", $bad['status'] === 400 && ($bad['body']['code'] ?? null) === 'invalid_param', json_encode($bad['body']));
    }



    // ------------------------------------------------------------------ run

    private function teardown(): void
    {
        $calls = [
            ['/posts', [
                ['local_key' => self::KEY_MAIN, 'type' => self::POST_TYPE],
                ['local_key' => self::KEY_OTHER, 'type' => self::POST_TYPE],
                ['local_key' => self::KEY_TRASHED, 'type' => self::POST_TYPE],
            ]],
            ['/woocommerce/products', [self::KEY_PRODUCT]],
            ['/woocommerce/categories', [self::KEY_CATEGORY]],
            ['/media', array_values($this->files)],
            ['/field-groups', [self::FIELD_GROUP_TITLE]],
            ['/post-types', [self::POST_TYPE]],
        ];

        foreach ($calls as [$path, $body]) {
            if ($body === []) continue;

            try {
                $this->request('DELETE', $path, $body, 'ignore=1');
            } catch (\RuntimeException $exception) {
                fwrite(STDERR, "  warning  cleanup of $path failed: {$exception->getMessage()}\n");
            }
        }
    }

    private static function fatal(string $message): never
    {
        fwrite(STDERR, "ERROR: $message\n");
        exit(1);
    }

    public static function fromEnv(): self
    {
        if (!function_exists('curl_init')) {
            self::fatal('the PHP curl extension is not available');
        }

        $base_url = Env::get('WP_TEST_URL');
        $token = Env::get('WP_TEST_TOKEN');

        if (!is_string($base_url) || $base_url === '' || !is_string($token) || $token === '') {
            self::fatal('WP_TEST_URL and WP_TEST_TOKEN must be set in the .env file (see .env.example)');
        }

        return new self($base_url, $token);
    }

    public function run(): int
    {
        echo "test     file_prune and /media/unused\n";
        echo "site     $this->base_url\n";

        try {
            $this->request('GET', '/post-types')['status'] === 200
                || throw new \RuntimeException('the site does not answer GET /post-types (wrong WP_TEST_URL or WP_TEST_TOKEN?)');

            $this->teardown();

            try {
                $this->createFixture();
                $this->runSteps();
            } finally {
                if (Keep::enabled()) {
                    echo "  cleanup  skipped, ONPAGE_TEST_KEEP is on: the data stays on the site\n";
                } else {
                    $this->teardown();
                    echo "  cleanup  posts, product, files, field group and post type removed\n";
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

        echo "\nPASSED: replaced files were pruned, files in use or uploaded by hand were kept\n";

        return 0;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(FilePrune::fromEnv()->run());
}
