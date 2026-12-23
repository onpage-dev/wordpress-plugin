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
            self::expect('list that starts with a comma', MediaUsage::idsInValue(',2887,2977,'), [2887, 2977]),
            self::expect('list separated by spaces', MediaUsage::idsInValue('2887 2977'), [2887, 2977]),
            self::expect('a measure', MediaUsage::idsInValue('2887 mm'), []),
            self::expect('ID, size and URL', MediaUsage::idsInValue('2887|full|https://a.it/x.jpg'), [2887]),
            self::expect('ID and an encoded structure', MediaUsage::idsInValue('1|%7B%22id%22%3A2887%7D'), [1, 22, 2887]),
            self::expect('ID as a JSON string', MediaUsage::idsInValue('"2887"'), [2887]),
            self::expect('JSON encoded for a URL', MediaUsage::idsInValue(rawurlencode('{"image":2887}')), [2887]),
            self::expect('JSON encoded for HTML', MediaUsage::idsInValue(htmlspecialchars('{"image":2887}')), [2887]),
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

    /** Values that cannot be walked to the end: none of their numbers is lost, and they take no time. */
    private static function caseValuesWithoutEnd(): array
    {
        $nested = 2887;
        for ($i = 0; $i < 60; $i++) $nested = ['x' => $nested];

        // Each level holds the one before twice: 2^30 items in a few hundred characters.
        $doubled = 'a:1:{i:0;i:2887;}';
        for ($i = 0; $i < 30; $i++) $doubled = 'a:2:{i:0;' . $doubled . 'i:1;R:' . (31 - $i) . ';}';

        $started = microtime(true);
        $errors = array_merge(
            self::expect('an array that holds itself', array_intersect([3362], MediaUsage::idsInValue('a:3:{i:0;R:1;i:1;R:1;i:2;i:3362;}')), [3362]),
            self::expect('an array held twice at every level', array_intersect([2887], MediaUsage::idsInValue($doubled)), [2887]),
            self::expect('a text held thousands of times', array_intersect([2887], MediaUsage::idsInValue(
                'a:9001:{i:0;s:90008:"' . str_repeat('[x 2887]', 11251) . '";' . implode('', array_map(static fn(int $i): string => "i:$i;R:2;", range(1, 9000))) . '}'
            )), [2887]),
            self::expect('60 levels, serialized', array_intersect([2887], MediaUsage::idsInValue(serialize($nested))), [2887]),
            self::expect('60 levels, JSON', array_intersect([2887], MediaUsage::idsInValue((string) json_encode($nested))), [2887]),
            self::expect('a block of two million characters', MediaUsage::idsInContent('<!-- wp:x {"id":2887,"src":"' . str_repeat('ab-', 700000) . '"} -->'), [2887]),
        );

        // Pieces a regular expression or a search could go over again and again, 300 KB of each: alone, and with
        // an end an expression looks for, or almost: without it PCRE gives up before it starts.
        foreach (['', '="1"]-->', '="x"]-->'] as $end) foreach (['<!-- wp:', '<!-- ', '[a', '[gallery ', '[vc_raw_html', '[vc_raw_html]a', '\\', '\\u00', '%25', '&amp;', '"id" ', 'id = "1 ', 'data-', 'mp4=', 'a="', '[video a=\'', '2887,', '2887 ', '1', '-1x', 'photo-1', 'uploads/', '{"a":', '[1,', '"\\"'] as $piece) {
            $text = str_repeat($piece, intdiv(300000, strlen($piece))) . $end;
            $piece_started = microtime(true);
            MediaUsage::idsInValue($text);
            MediaUsage::idsInContent($text);
            MediaUsage::rawHtml($text);
            MediaUsage::galleryPosts($text, 1);
            MediaUsage::uploadPathsInText($text);
            MediaUsage::refersToFile($text, '2026/12/photo.jpg');
            $errors = array_merge($errors, self::expect("300 KB of $piece$end under a second", microtime(true) - $piece_started < 1, true));
        }

        // Matches one after the other: each must not look at the rest of the text again.
        foreach (['data-1="1" ', 'uploads/a '] as $piece) {
            $text = str_repeat($piece, intdiv(1500000, strlen($piece)));
            $piece_started = microtime(true);
            MediaUsage::idsInContent($text);
            MediaUsage::uploadPathsInText($text);
            $errors = array_merge($errors, self::expect("1.5 MB of $piece under a second", microtime(true) - $piece_started < 1, true));
        }

        // The same without PCRE's compiler, which hides a loop that goes over a piece again and again. PHP
        // keeps the expressions it compiled, so it takes a process of its own.
        if ((string) ini_get('pcre.jit') === '1') {
            exec(escapeshellarg(PHP_BINARY) . ' -d pcre.jit=0 ' . escapeshellarg(__FILE__) . ' 2>&1', $output, $status);
            $errors = array_merge($errors, self::expect("without PCRE's compiler: " . implode(' ', preg_grep('/expected/', $output)), $status, 0));
        }

        return array_merge($errors, self::expect('all of them under 10 seconds', microtime(true) - $started < 10, true));
    }

    private static function caseRawHtml(): array
    {
        $html = '<a href="https://a.it/wp-content/uploads/2026/12/a.pdf">è</a>';

        return array_merge(
            self::expect('WPBakery Raw HTML', MediaUsage::rawHtml('[vc_row][vc_raw_html css="x"]' . base64_encode(rawurlencode($html)) . '[/vc_raw_html][/vc_row]'), [$html]),
            self::expect('WPBakery Raw JS', MediaUsage::rawHtml('[vc_raw_js]' . base64_encode(rawurlencode($html)) . '[/vc_raw_js]'), [$html]),
            self::expect('in a paragraph', MediaUsage::rawHtml('[vc_raw_html]<p>' . base64_encode(rawurlencode($html)) . '</p>[/vc_raw_html]'), [$html]),
            self::expect('no such element', MediaUsage::rawHtml('[vc_column_text]' . base64_encode($html) . '[/vc_column_text]'), []),
        );
    }

    private static function caseGalleryPosts(): array
    {
        return array_merge(
            self::expect('[gallery]', MediaUsage::galleryPosts('<p>x</p>[gallery columns="4"]', 5), [5]),
            self::expect('[playlist]', MediaUsage::galleryPosts('[playlist type="video"]', 5), [5]),
            self::expect('of another post', MediaUsage::galleryPosts('[gallery size="full" id="12"]', 5), [12]),
            self::expect('in JSON', MediaUsage::galleryPosts('{"shortcode":"[gallery id=\\"12\\"]"}', 5), [12]),
            self::expect('in JSON inside JSON', MediaUsage::galleryPosts((string) json_encode(['a' => json_encode(['b' => '[gallery ids="7"][gallery id="12"]'])]), 5), [12]),
            self::expect('[video] in JSON', MediaUsage::galleryPosts('{"shortcode":"[video mp4=\\"https:\/\/a.it\/x.mp4\\"]"}', 5), []),
            self::expect('in a widget', MediaUsage::galleryPosts('[gallery]', 0), [0]),
            self::expect('attribute in capitals', MediaUsage::galleryPosts('[gallery IDS="2887"]', 5), []),
            self::expect('with its own list', MediaUsage::galleryPosts('[gallery ids="2887,2977"]', 5), []),
            self::expect('with an empty list', MediaUsage::galleryPosts('[gallery ids=""]', 5), [5]),
            self::expect('another shortcode', MediaUsage::galleryPosts('[gallery_slider][galleries][video-gallery]', 5), []),
            self::expect('gallery block with dynamic content', MediaUsage::galleryPosts('<!-- wp:gallery {"dynamicContent":{"source":"core/attached-media"}} /-->', 5), [0]),
            self::expect('the same block in JSON', MediaUsage::galleryPosts('{"c":"{\\"source\\":\\"core\\/attached-media\\"}"}', 5), [0]),
            self::expect('[video] with no source', MediaUsage::galleryPosts('[video width="640"][/video]', 5), [5]),
            self::expect('[audio] with no source', MediaUsage::galleryPosts('[audio]', 5), [5]),
            self::expect('[video] with a file of another format', MediaUsage::galleryPosts('[video mp4="https://a.it/x.mov"][/video]', 5), [5]),
            self::expect('attributes WordPress does not see', MediaUsage::galleryPosts('[gallery ids="2887"link="file"]', 5), [5]),
            self::expect('quotes with a backslash in a text', MediaUsage::galleryPosts('[gallery ids=\"2887\"]', 5), [5]),
            self::expect('closed by a slash', MediaUsage::galleryPosts('[gallery id="12"/]', 5), [12]),
            self::expect('a bracket in an attribute', MediaUsage::galleryPosts('[gallery title="[a" id="12"]', 5), [12]),
            self::expect('an attribute after a word', MediaUsage::galleryPosts('[gallery wide id="12"]', 5), [12]),
            self::expect('an empty list', MediaUsage::galleryPosts('[gallery ids="0"]', 5), [5]),
            self::expect('[video] with a space after its file', MediaUsage::galleryPosts('[video mp4="https://a.it/x.mp4 "]', 5), [5]),
            self::expect('[video] with a file that is not its own', MediaUsage::galleryPosts('[video ogg="https://a.it/x.ogg"]', 5), [5]),
            self::expect('[audio] with a file that is not its own', MediaUsage::galleryPosts('[audio mp4="https://a.it/x.mp4"]', 5), [5]),
            self::expect('[video] with an address alone', MediaUsage::galleryPosts('[video https://a.it/?src=x.mp4]', 5), [5]),
            self::expect('[audio] with src', MediaUsage::galleryPosts("[audio src='https://a.it/x.mp3']", 5), []),
            self::expect('[video] with its source', MediaUsage::galleryPosts('[video width="640" mp4="https://a.it/x.mp4"][/video]', 5), []),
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
            self::expect('another data attribute', MediaUsage::idsInContent('<a data-image="2887" data-width="300px">x</a>'), [2887]),
            self::expect('shortcode that starts with a digit', MediaUsage::idsInContent('[3col image="2887"]'), [2887]),
            self::expect('a footnote', MediaUsage::idsInContent('acciaio [2887]'), []),
            self::expect('lines in a block', MediaUsage::idsInContent('<!-- wp:x {"list":"2887\\n2977"} /-->'), [2887, 2977]),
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
            // Images WordPress makes of the file, under another name
            ['a size in another format', str_replace('photo.jpg', 'photo-300x200.webp', $url), $file, true],
            ['a size in another format, format in the name', str_replace('photo.jpg', 'photo-300x200-jpg.webp', $url), $file, true],
            ['the image in another format', str_replace('photo.jpg', 'photo.webp', $url), $file, true],
            ['a size in a third format', str_replace('photo.jpg', 'photo-300x200-webp.avif', $url), $file, true],
            ['a path on a new line of a JSON text', (string) json_encode(['a' => "scheda:\n2026/12/photo.jpg"], JSON_UNESCAPED_SLASHES), $file, true],
            ['JSON in JSON, accented name', (string) json_encode(['a' => json_encode(['src' => 'https://a.it/wp-content/uploads/2026/12/curva-90°.pdf'])]), '2026/12/curva-90°.pdf', true],
            ['JSON in JSON in JSON', (string) json_encode([json_encode([json_encode(['https://a.it/wp-content/uploads/2026/12/схема.pdf'])])]), '2026/12/схема.pdf', true],
            ['preview of a PDF', 'https://a.it/wp-content/uploads/2026/12/scheda-pdf-212x300.jpg', '2026/12/scheda.pdf', true],
            ['whole preview of a PDF', 'https://a.it/wp-content/uploads/2026/12/scheda-pdf.jpg', '2026/12/scheda.pdf', true],
            ['preview of a PDF, name already taken', 'https://a.it/wp-content/uploads/2026/12/scheda-pdf-1-212x300.jpg', '2026/12/scheda.pdf', true],
            ['preview of the -1 copy of a PDF', 'https://a.it/wp-content/uploads/2026/12/scheda-1-pdf-212x300.jpg', '2026/12/scheda.pdf', false],
            // Other files
            ['a PDF and an image of the same name', str_replace('photo.jpg', 'photo.pdf', $url), $file, false],
            ['an image and a PDF of the same name', $url, '2026/12/photo.pdf', false],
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
            'values that cannot be walked to the end' => self::caseValuesWithoutEnd(...),
            'HTML encoded by WPBakery' => self::caseRawHtml(...),
            'galleries of the attached files' => self::caseGalleryPosts(...),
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
