<?php

namespace OnPage\Tests;

use OnPage\Services\MediaUsage;

require_once dirname(__DIR__) . '/Services/MediaUsage.php';

/**
 * Offline check of the rules `MediaUsage` reads references with (`file_prune`, `/media/unused`).
 *
 * A file is deleted only when nothing refers to it, so these rules decide what is safe to delete.
 * They must find every usual form of reference (an ID as a whole value, in a serialized ACF
 * gallery, in a list, in a block, in a shortcode, in editor markup; a file, at any image size, in
 * HTML, JSON or URL-encoded text) and must not read a number inside plain text, or a longer number,
 * as a reference.
 *
 * Needs no WordPress, no site and no `.env`: only the text helpers are called.
 *
 * Run with: php src/Tests/MediaUsageReferences.php
 */
class MediaUsageReferences
{
    /** @return list<string> */
    private static function expect(string $what, mixed $actual, mixed $expected): array
    {
        if (is_array($actual)) sort($actual);
        if (is_array($expected)) sort($expected);

        return $actual === $expected
            ? []
            : ["$what: expected " . json_encode($expected, JSON_UNESCAPED_SLASHES) . ', got ' . json_encode($actual, JSON_UNESCAPED_SLASHES)];
    }

    private static function caseIdsInValue(): array
    {
        return array_merge(
            // ACF file/image field, `_thumbnail_id`
            self::expect('whole value', MediaUsage::idsInValue('2887'), [2887]),
            self::expect('whole value with spaces', MediaUsage::idsInValue(' 2887 '), [2887]),
            // ACF gallery: serialized array of strings
            self::expect('serialized gallery', MediaUsage::idsInValue('a:2:{i:0;s:4:"2887";i:1;s:4:"2977";}'), [2887, 2977]),
            // Keys and string lengths are not values
            self::expect('serialized keys and lengths', MediaUsage::idsInValue('a:1:{i:36;s:36:"some text that is 36 characters long";}'), []),
            self::expect('serialized object', MediaUsage::idsInValue('O:8:"stdClass":1:{s:4:"logo";i:2887;}'), [2887]),
            self::expect('broken serialized', MediaUsage::idsInValue('a:2:{i:0;s:4:"2887"'), []),
            // WooCommerce `_product_image_gallery`
            self::expect('comma list', MediaUsage::idsInValue('2887,2977, 3072'), [2887, 2977, 3072]),
            self::expect('JSON', MediaUsage::idsInValue('{"file":2887,"sizes":[12]}'), [2887, 12]),
            // Not references
            self::expect('plain text', MediaUsage::idsInValue('Size 2887 mm'), []),
            self::expect('decimal', MediaUsage::idsInValue('28.87'), []),
            self::expect('empty', MediaUsage::idsInValue(''), []),
            self::expect('decimal in JSON', MediaUsage::idsInValue('{"price":2887.5}'), []),
            self::expect('JSON keys are not values', MediaUsage::idsInValue('{"2887":"x"}'), []),
            self::expect('nested comma list', MediaUsage::idsInValue('a:1:{s:3:"ids";s:9:"2887,2977";}'), [2887, 2977]),
            // An ID with something after it
            self::expect('ID and size', MediaUsage::idsInValue('2887|full'), [2887]),
            self::expect('list with a trailing comma', MediaUsage::idsInValue('2887,'), [2887]),
            self::expect('ID and size in an array', MediaUsage::idsInValue(serialize(['image' => '2887|full'])), [2887]),
            // A value inside a value is read like one of its own
            self::expect('JSON in a serialized array', MediaUsage::idsInValue(serialize(['data' => '{"image":2887}'])), [2887]),
            self::expect('serialized twice', MediaUsage::idsInValue(serialize(serialize(['2887']))), [2887]),
            self::expect('text in a serialized array', MediaUsage::idsInValue(serialize(['html' => '<p>x</p>[gallery ids="2887"]'])), [2887]),
            self::expect('JSON with its slashes', MediaUsage::idsInValue('{\\"image\\":2887}'), [2887]),
            // A text saved in a meta (ACF WYSIWYG) is read like post content
            self::expect('shortcode in a text', MediaUsage::idsInValue('<p>x</p>[gallery ids="2887"]'), [2887]),
            self::expect('a value that starts with a shortcode', MediaUsage::idsInValue('[gallery ids="2887"]'), [2887]),
            self::expect('image class in a text', MediaUsage::idsInValue('<img class="wp-image-2887">'), [2887]),
        );
    }

    private static function caseStructuredOptions(): array
    {
        $errors = [];
        foreach (['theme_mods_storefront' => true, 'options_logo' => true, 'widget_media_image' => true, 'cron' => false, 'rewrite_rules' => false, 'icl_sitepress_settings' => false] as $name => $expected) {
            $errors = array_merge($errors, self::expect("isStructuredMediaOption($name)", MediaUsage::isStructuredMediaOption($name), $expected));
        }

        return $errors;
    }

    private static function caseIdsInContent(): array
    {
        return array_merge(
            self::expect('image class', MediaUsage::idsInContent('<img class="size-full wp-image-2887" src="x">'), [2887]),
            self::expect('block attribute', MediaUsage::idsInContent('<!-- wp:file {"id":2887,"href":"x"} -->'), [2887]),
            self::expect('escaped block attribute', MediaUsage::idsInContent('{\"id\":2887}'), [2887]),
            self::expect('gallery shortcode', MediaUsage::idsInContent('[gallery ids="2887, 2977"]'), [2887, 2977]),
            self::expect('attachment_id link', MediaUsage::idsInContent('?attachment_id=2887'), [2887]),
            self::expect('a number in text', MediaUsage::idsInContent('<p>Product 2887 is new</p>'), []),
            // Blocks and page builders name their attributes freely
            self::expect('ACF block, image', MediaUsage::idsInContent('<!-- wp:acf/hero {"data":{"immagine":2887,"_immagine":"field_1"}} /-->'), [2887]),
            self::expect('ACF block, gallery', MediaUsage::idsInContent('<!-- wp:acf/hero {"data":{"galleria":["2887","2977"]}} /-->'), [2887, 2977]),
            self::expect('gallery block', MediaUsage::idsInContent('<!-- wp:gallery {"ids":[2887]} /-->'), [2887]),
            self::expect('cover block', MediaUsage::idsInContent('<!-- wp:cover {"backgroundImageId":2887} /-->'), [2887]),
            self::expect('WPBakery image', MediaUsage::idsInContent('[vc_single_image image="2887" img_size="full"]'), [2887]),
            self::expect('WPBakery gallery', MediaUsage::idsInContent('[vc_gallery images="2887,2977"]'), [2887, 2977]),
            self::expect('WPBakery encoded JSON', MediaUsage::idsInContent('[vc_x values="%5B%7B%22image%22%3A%222887%22%7D%5D"]'), [2887]),
            self::expect('Divi gallery', MediaUsage::idsInContent('[et_pb_gallery gallery_ids="2887,2977"]'), [2887, 2977]),
            self::expect('Avada image', MediaUsage::idsInContent('[fusion_imageframe image_id="2887|full" /]'), [2887]),
            self::expect('data attribute', MediaUsage::idsInContent('<a data-attachment-id="2887">x</a>'), [2887]),
            self::expect('sizes in a block', MediaUsage::idsInContent('<!-- wp:x {"w":"2887px","h":28.87,"c":"c2887"} /-->'), []),
            self::expect('a number after a block', MediaUsage::idsInContent('<!-- wp:x {} -->2887<!-- /wp:x -->'), []),
        );
    }

    private static function caseUploadPaths(): array
    {
        return array_merge(
            self::expect('URL', MediaUsage::uploadPathsInText('https://a.it/wp-content/uploads/2026/12/NPT_x_it_202612-2.pdf'), ['2026/12/NPT_x_it_202612-2.pdf']),
            self::expect('JSON-escaped URL', MediaUsage::uploadPathsInText('"https:\/\/a.it\/wp-content\/uploads\/2026\/12\/a.pdf"'), ['2026/12/a.pdf']),
            self::expect('image size', MediaUsage::uploadPathsInText('/wp-content/uploads/2026/12/photo-300x200.jpg'), ['2026/12/photo.jpg']),
            self::expect('scaled image', MediaUsage::uploadPathsInText('/wp-content/uploads/2026/12/photo-scaled.jpg'), ['2026/12/photo.jpg']),
            self::expect('encoded space', MediaUsage::uploadPathsInText('/wp-content/uploads/2026/12/my%20file.pdf'), ['2026/12/my file.pdf']),
            self::expect('query string', MediaUsage::uploadPathsInText('/wp-content/uploads/2026/12/a.pdf?v=2'), ['2026/12/a.pdf']),
            self::expect('no uploads', MediaUsage::uploadPathsInText('https://a.it/other/a.pdf'), []),
        );
    }

    private static function caseRefersToFile(): array
    {
        $file = '2026/12/photo.jpg';
        $url = 'https://a.it/wp-content/uploads/2026/12/photo.jpg';
        $accented = '2026/12/caffè.jpg';

        $checks = [
            ['URL', $url, $file, true],
            ['URL at another size', str_replace('photo.', 'photo-300x200.', $url), $file, true],
            ['URL of the image before an edit', $url, MediaUsage::normalizeUploadPath('2026/12/photo-e1766400000000.jpg'), true],
            ['URL at a size, after an edit', str_replace('photo.', 'photo-e1766400000000-300x200.', $url), $file, true],
            ['full stop after it', "Listino: $url.", $file, true],
            ['bracket after it', "[button link=$url]x[/button]", $file, true],
            ['first of a list', "$url,https://a.it/x.jpg", $file, true],
            ['.webp after it', "$url.webp", $file, true],
            ['HTML entities', "url(&quot;$url&quot;)", $file, true],
            ['URL-encoded', '[vc_btn link="url:' . rawurlencode($url) . '|title:x"]', $file, true],
            ['URL-encoded twice', rawurlencode(rawurlencode($url)), $file, true],
            ['JSON', (string) json_encode(['src' => $url]), $file, true],
            ['JSON in JSON', (string) json_encode((string) json_encode(['src' => $url])), $file, true],
            ['no uploads folder in the URL', 'https://cdn.a.it/2026/12/photo.jpg', $file, true],
            ['accent', 'https://a.it/wp-content/uploads/2026/12/caffè.jpg', $accented, true],
            ['accent, URL-encoded', '/wp-content/uploads/2026/12/caff%C3%A8.jpg', $accented, true],
            ['accent, JSON', (string) json_encode('/uploads/2026/12/caffè.jpg'), $accented, true],
            // Other files
            ['the -1 copy', str_replace('photo.', 'photo-1.', $url), $file, false],
            ['another extension', str_replace('.jpg', '.jpgx', $url), $file, false],
            ['a longer name', str_replace('photo.', 'my-photo.', $url), 'photo.jpg', false],
            ['another month', str_replace('/12/', '/11/', $url), $file, false],
            ['capitals', strtoupper($url), $file, false],
            ['no file', $url, '', false],
        ];

        $errors = [];
        foreach ($checks as [$what, $text, $path, $expected]) {
            $errors = array_merge($errors, self::expect("refersToFile, $what", MediaUsage::refersToFile($text, $path), $expected));
        }

        return $errors;
    }

    private static function casePathMatches(): array
    {
        $errors = [];

        $checks = [
            ['2026/12/a.pdf', '2026/12/a.pdf', true],
            ['sites/2/2026/12/a.pdf', '2026/12/a.pdf', true],
            // The `-1` copy is another file: a reference to it does not keep the original, and back
            ['2026/12/a-1.pdf', '2026/12/a.pdf', false],
            ['2026/12/a.pdf', '2026/12/a-1.pdf', false],
            ['2026/12/xa.pdf', '2026/12/a.pdf', false],
            ['2026/11/a.pdf', '2026/12/a.pdf', false],
        ];

        foreach ($checks as [$reference, $file, $expected]) {
            $errors = array_merge($errors, self::expect("pathMatches($reference, $file)", MediaUsage::pathMatches($reference, $file), $expected));
        }

        return $errors;
    }

    public static function run(): int
    {
        $cases = [
            'IDs in meta and option values' => self::caseIdsInValue(...),
            'options read as structured values' => self::caseStructuredOptions(...),
            'IDs in post content' => self::caseIdsInContent(...),
            'upload paths in text' => self::caseUploadPaths(...),
            'files named in a text' => self::caseRefersToFile(...),
            'reference path against attached file' => self::casePathMatches(...),
        ];

        $failures = [];

        foreach ($cases as $title => $case) {
            $errors = $case();
            echo '  [' . ($errors === [] ? 'ok' : 'FAILED') . "] $title\n";

            foreach ($errors as $error) {
                echo "         $error\n";
            }

            $failures = array_merge($failures, $errors);
        }

        $total = count($cases);

        if ($failures !== []) {
            fwrite(STDERR, "\nFAILED: " . count($failures) . " assertion(s) across $total cases\n");

            return 1;
        }

        echo "\nPASSED: $total of $total cases\n";

        return 0;
    }
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    exit(MediaUsageReferences::run());
}
