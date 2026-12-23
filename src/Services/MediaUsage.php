<?php



namespace OnPage\Services;



/**
 * Finds out whether Media Library attachments imported by On Page® are still used.
 *
 * Used by `file_prune` on saves and by the `/media/unused` endpoints (see MediaPrune). The rule is
 * deliberately cautious: anything that looks like a reference keeps the file. A wrong "used" only
 * leaves a file in the library; a wrong "unused" would delete a file a page still shows.
 *
 * These are read: the meta, the content and the excerpt of any post that is not an attachment or a
 * revision, trashed posts included (so a restored post finds its files again; a WooCommerce product's
 * short description is its excerpt); the description and the meta of terms; comments and reviews;
 * options, transients excluded (see isStructuredMediaOption() for the IDs in them).
 *
 * An attachment counts as used when one of them holds:
 *  - its file (refersToFile()): the path under the uploads folder, at any image size, however the text
 *    around it is written (HTML, JSON, URL-encoded, a list);
 *  - its ID (idsInValue()): the whole value (ACF file/image fields, `_thumbnail_id`), a value of a
 *    structure (serialized arrays such as ACF galleries, JSON, comma lists such as
 *    `_product_image_gallery`), a whole number in a block's attributes or in a shortcode (ACF blocks,
 *    `[gallery ids]`, page builders), or the usual editor markup (`wp-image-N`, `attachment_id=N`).
 *
 * The poster of a video or audio attachment is used, and so are the files attached to a post that a
 * gallery or a player shows without naming them (see shownByGalleries()).
 *
 * What cannot be read counts as a use: a text beyond the limits of PCRE, a structure too deep or too
 * large to walk. A query that fails is an error, and nothing is deleted.
 *
 * Only attachments imported by On Page® (`_onpage_file_token` or `_onpage_source_url`) are ever
 * candidates, together with their WPML media translations (see resolveUnits()): the original and
 * its copies are used, kept and deleted as one unit. A file shared with any other attachment is
 * always kept: deleting it could take the file away from the other one.
 */
class MediaUsage
{
    /**
     * Meta keys that are no reference: numbers that are never attachment IDs (users, timestamps), and
     * WPML's own index of the media in the post's content and meta, which are read here anyway. WPML
     * refreshes that index at some saves only, so it still names a file the post stopped using.
     */
    private const IGNORED_META_KEYS = [
        '_edit_lock', '_edit_last', '_wp_old_date', '_wp_trash_meta_time', '_wp_desired_post_slug',
        'copied_media_ids', 'referenced_media_ids',
    ];

    /** Post types whose meta and content are not references: the attachments themselves and old revisions. */
    private const IGNORED_POST_TYPES = ['attachment', 'revision'];

    /** What WordPress adds to the name of an image: a size, `scaled`, `rotated`, the time of an edit. */
    private const SIZE_SUFFIX = '(?:-(?:\d+x\d+|scaled|rotated|e\d{10,}))';

    /** The formats of an image, which WordPress can turn one into another. */
    private const IMAGE_FORMATS = 'jpe?g|png|webp|avif|gif|hei[cf]';

    /**
     * What WordPress adds to the name of a file for the images it makes of it, whose extension can be
     * another: the preview of a PDF (`a.pdf` → `a-pdf-212x300.jpg`) and the sizes saved in another
     * format (`a.jpg` → `a-300x200.webp`, `a-300x200-jpg.webp`).
     */
    private const IMAGE_SUFFIX = '(?:' . self::SIZE_SUFFIX . '|-(?:pdf(?:-\d{1,2}(?=[.-]))?+|' . self::IMAGE_FORMATS . '))';

    /** The WPBakery elements that keep their HTML encoded, out of reach of a search in the text. */
    private const RAW_HTML_SHORTCODE = '[vc_raw_';

    /** What shows the files attached to a post without naming them (see galleryPosts()). */
    private const ATTACHED_FILES_MARKUP = ['[gallery', '[playlist', '[video', '[audio', 'attached-media'];

    /** How deep a structured value is walked, and how many times its own length is read (see idsInValue()). */
    private const MAX_DEPTH = 32;
    private const MAX_READS = 8;

    /** Candidates checked per query: each one adds two LIKE conditions. */
    private const CHUNK_SIZE = 100;

    /** Rows read per query when scanning a table, to keep memory flat on large sites. */
    private const ROW_BATCH_SIZE = 100;

    // ----------------------------------------------------------------------------------------
    // Text helpers (no database: covered by the offline test MediaUsageReferences.php)
    // ----------------------------------------------------------------------------------------

    /**
     * Attachment IDs a stored value refers to: a meta or option value, or a text a page shows.
     *
     * A value made of digits only is an ID. A structured value (serialized PHP, JSON, a list of
     * numbers) is decoded, and every whole number among its *values* is an ID: keys and the lengths
     * serialized strings carry are not. A string inside a structure is read like a value of its own,
     * so JSON or a text inside a serialized array counts too. Any other text refers to the IDs in its
     * markup (see idsInContent()): a number inside a sentence is not a reference.
     *
     * A structure that cannot be walked in a time proportional to its length gives every whole number
     * written in it: serialized data can refer to itself, or repeat a long text a thousand times in a
     * few bytes, and a visitor can write one (a field of an order).
     *
     * @return array<int, int>
     */
    public static function idsInValue(string $value): array
    {
        $ids = [];
        $bytes_left = self::MAX_READS * strlen($value);
        if (!self::collectIds($value, $ids, $bytes_left)) {
            foreach (self::readings($value) as $text) {
                foreach (self::wholeNumbers($text) as $id) $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * Adds the IDs of a value, or of the values of a decoded structure (not its keys).
     *
     * @param array<int, true> $ids Keyed by ID.
     * @return bool False when it stopped before the end, at MAX_DEPTH or with no bytes left to read.
     */
    private static function collectIds(mixed $data, array &$ids, int &$bytes_left, int $depth = 0): bool
    {
        $bytes_left -= is_string($data) ? strlen($data) : 1;
        if ($depth > self::MAX_DEPTH || $bytes_left < 0) return false;

        if (is_object($data)) {
            // Incomplete classes (unserialize with allowed_classes false) read like arrays.
            $data = (array) $data;
        }

        if (is_array($data)) {
            foreach ($data as $item) {
                if (!self::collectIds($item, $ids, $bytes_left, $depth + 1)) return false;
            }
            return true;
        }

        if (is_int($data)) {
            if ($data > 0) $ids[$data] = true;
            return true;
        }

        if (!is_string($data)) return true;

        $value = trim($data);
        if ($value === '') return true;

        // An ID, a list (`2887,2977`, `2887 2977`), or an ID with something after it (`2887|full`).
        if (preg_match('/^[\s,;|]*+\d++(?:\s*+[,;|]\s*+[\w-]*+|\s++\d++)*+$/', $value) !== 0) {
            foreach (self::wholeNumbers($value) as $id) $ids[$id] = true;
            return true;
        }

        // An ID with a text after it (`2887|full|https://…`): the text is read as well.
        if (preg_match('/^\d++\s*+\|/', $value)) {
            foreach (self::wholeNumbers($value) as $id) $ids[$id] = true;
        }

        $decoded = self::decodeStructure($value);
        if ($decoded === null) {
            // JSON encoded for a URL or for HTML.
            $readings = self::readings($value);
            $decoded = isset($readings[1]) ? self::decodeStructure(trim($readings[1])) : null;
        }
        if ($decoded !== null) return self::collectIds($decoded, $ids, $bytes_left, $depth + 1);

        foreach (self::idsInContent($value) as $id) $ids[$id] = true;

        return true;
    }

    /** The data of a serialized or JSON value, or null when the value is a text. */
    private static function decodeStructure(string $value): mixed
    {
        if ($value === '') return null;

        if (preg_match('/^[aOsi]:\d+[:;]/', $value)) {
            $data = @unserialize($value, ['allowed_classes' => false]);

            return $data === false ? null : $data;
        }

        if ($value[0] === '{' || $value[0] === '[') {
            // Some plugins store JSON with its slashes (`{\"id\":12}`).
            $data = json_decode($value, true) ?? json_decode(stripslashes($value), true);

            return is_array($data) ? $data : null;
        }

        if ($value[0] === '"') {
            $data = json_decode($value);

            return is_string($data) ? $data : null;
        }

        return null;
    }

    /**
     * The numbers of a text that stand alone: not `300px`, `1.5` or `c12`. The `\n` of a JSON text is a
     * space, not the letter before a number.
     *
     * @return array<int, int>
     */
    private static function wholeNumbers(string $text): array
    {
        return array_map('intval', self::allMatches('/(?<![\w.])\d++(?!\w|\.\d)/', str_replace(['\\n', '\\r', '\\t'], ' ', $text))[0]);
    }

    /**
     * Whether an option is read as a structured value (see idsInValue()): theme settings
     * (`theme_mods_*`, custom logo and header images), ACF option pages (`options_*`) and widgets
     * (`widget_*`, image and media widgets). An ACF option page that saves under a name of its own is
     * known by the field reference next to it (see findUsedInChunk()). Other options are often large
     * blobs full of numbers that are not attachments (cron, rewrite rules, plugin settings): only a
     * whole-number value and file URLs count for them.
     */
    public static function isStructuredMediaOption(string $option_name): bool
    {
        return (bool) preg_match('/^(theme_mods_|options_|_options_|widget_)/', $option_name);
    }

    /**
     * Attachment IDs a text refers to: any whole number in a block's attributes or in a shortcode,
     * whatever the attribute is called (blocks and page builders name theirs freely), and the usual
     * editor markup outside them.
     *
     * @return array<int, int>
     */
    public static function idsInContent(string $content): array
    {
        $ids = [];

        foreach (array_merge(self::blockTags($content), self::allMatches('/\[(?:[a-z]|\d[\w-]*+\s)[^\[\]]*+\]/i', $content)[0]) as $tag) {
            // Only as a page reads it: `%222887%22` is 2887 in quotes, not 222887.
            $readings = self::readings($tag);
            foreach (self::wholeNumbers(end($readings)) as $id) $ids[] = $id;
        }

        foreach (self::readings($content) as $text) {
            $markup = self::allMatches('/(?:wp-image-|attachment[_-]id=|attachment-|"id"\s*:\s*|"mediaId"\s*:\s*)"?(\d+)/i', $text);
            foreach ($markup[1] as $id) $ids[] = (int) $id;

            // In lower case instead of with `/i`, which looks for the capital up to the end of the text at every match.
            foreach (self::allMatches('/(?<![\w-])data-[\w-]++=["\'](\d++)["\']/', strtolower($text))[1] as $id) $ids[] = (int) $id;

            foreach (self::allMatches('/(?:\b|_)ids?\s*+=\s*+["\']([\d,\s]++)["\']/i', $text)[1] as $list) {
                foreach (self::wholeNumbers($list) as $id) $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * The opening comments of the blocks of a text (`<!-- wp:… -->`), attributes included. Found
     * without a regular expression, which gives up on a block of a million characters.
     *
     * @return array<int, string>
     */
    private static function blockTags(string $content): array
    {
        $tags = [];
        $start = 0;
        while (($start = strpos($content, '<!--', $start)) !== false) {
            $name = $start + 4 + strspn($content, " \t\r\n", $start + 4);
            if (substr_compare($content, 'wp:', $name, 3, true) !== 0) {
                $start += 4;
                continue;
            }

            // With no `-->` from here on, no other block is closed either.
            $end = strpos($content, '-->', $name);
            if ($end === false) break;

            $tags[] = substr($content, $start, $end - $start);
            $start = $end;
        }

        return $tags;
    }

    /**
     * The HTML of WPBakery's "Raw HTML" and "Raw JS", which the content holds URL-encoded and then in
     * base64.
     *
     * @return array<int, string>
     */
    public static function rawHtml(string $content): array
    {
        if (!str_contains($content, self::RAW_HTML_SHORTCODE)) return [];

        return array_map(
            static fn(string $encoded): string => rawurldecode((string) base64_decode(strip_tags($encoded))),
            self::allMatches('/\[vc_raw_(?:html|js)\b[^\[\]]*+\]([^\[]++)/', $content)[1]
        );
    }

    /**
     * The posts whose attached files a text shows without naming them. A `[gallery]` or a `[playlist]`
     * that lists no files shows those of the post in its `id`, or of the post it is in; so do a
     * `[video]` or an `[audio]` with no source, and the gallery block with dynamic content, which can show
     * those of any post.
     *
     * @param int $post_id The post the text is in; 0 for a text any page can show (a widget, a template).
     * @return array<int, int> Post IDs; 0 means any post.
     */
    public static function galleryPosts(string $text, int $post_id): array
    {
        $posts = [];

        // Of JSON (the data of a page builder), each text as the page shows it: there `\"` is a quote.
        $data = in_array(ltrim($text)[0] ?? '', ['{', '['], true) ? json_decode($text, true) : null;
        if (is_array($data)) {
            array_walk_recursive($data, static function (mixed $item) use (&$posts, $post_id): void {
                if (is_string($item)) foreach (self::galleryPosts($item, $post_id) as $id) $posts[$id] = $id;
            });

            return array_values($posts);
        }

        foreach (self::readings($text) as $reading) {
            // Whatever is around the block can change its post: a loop of posts, a block that shows a product.
            if (str_contains($reading, 'core/attached-media')) $posts[] = 0;

            [, $names, $attributes] = self::allMatches('/\[(gallery|playlist|video|audio)(?![\w-])([^\]]*+)/', $reading);
            foreach ($names as $i => $name) {
                $values = self::shortcodeAttributes($attributes[$i]);
                if ($name === 'video' || $name === 'audio') {
                    if (!self::namesItsSource($name, $values)) $posts[] = $post_id;
                } elseif (!preg_match('/[1-9]/', ($values['ids'] ?? '') . ($values['include'] ?? ''))) {
                    $posts[] = (int) ($values['id'] ?? 0) ?: $post_id;
                }
            }
        }

        return array_values(array_unique($posts));
    }

    /**
     * The attributes of a shortcode as WordPress reads them (`shortcode_parse_atts()`, same expression): one
     * it does not see, as in `ids="5"link="file"`, must not be seen here either.
     *
     * @return array<string, string>
     */
    private static function shortcodeAttributes(string $text): array
    {
        // The slash of `[gallery id="5"/]` closes the shortcode.
        $text = str_replace(["\u{00a0}", "\u{200b}"], ' ', str_ends_with($text, '/') ? substr($text, 0, -1) : $text);
        [, $double, $in_double, $single, $in_single, $bare, $in_bare] = self::allMatches(
            '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*\'([^\']*)\'(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)'
                . '|"[^"]*"(?:\s|$)|\'[^\']*\'(?:\s|$)|\S+(?:\s|$)/',
            $text
        );

        $attributes = [];
        foreach ($double as $i => $name) {
            $name .= $single[$i] . $bare[$i];
            if ($name !== '') $attributes[strtolower($name)] = stripcslashes($in_double[$i] . $in_single[$i] . $in_bare[$i]);
        }

        return $attributes;
    }

    /**
     * Whether a `[video]` or an `[audio]` plays a file of its own: `src`, or the attribute of one of its
     * formats with a file of that format. WordPress leaves out any other (`mp4="a.mov"`, `[audio mp4=…]`).
     *
     * @param array<string, string> $attributes
     */
    private static function namesItsSource(string $shortcode, array $attributes): bool
    {
        if (!empty($attributes['src'])) return true;

        $formats = $shortcode === 'video' ? ['mp4', 'm4v', 'webm', 'ogv', 'flv'] : ['mp3', 'ogg', 'flac', 'm4a', 'wav'];
        foreach ($formats as $format) {
            if (str_ends_with(strtolower($attributes[$format] ?? ''), ".$format")) return true;
        }

        return false;
    }

    /**
     * `preg_match_all()` that never takes a failure (a text beyond the limits of PCRE) for "no match":
     * that would make a used file look unused.
     *
     * @throws \RangeException On a text that cannot be read: the caller takes it for a use.
     */
    private static function allMatches(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $matches) === false) throw new \RangeException(preg_last_error_msg());

        return $matches;
    }

    /**
     * A text as it is and, when it differs, as a page reads it: JSON escapes (`\/`, `\"`, `\u00e8`),
     * HTML entities and URL encoding undone, also when one is inside another.
     *
     * @return array<int, string>
     */
    private static function readings(string $text): array
    {
        $plain = $text;
        for ($i = 0; $i < 5; $i++) {
            $before = $plain;

            if (str_contains($plain, '\\')) {
                // From left to right, one level at a time: in a JSON inside another, `\\u00e8` is `\u00e8`.
                $plain = preg_replace_callback(
                    '/(?:\\\\u[0-9a-f]{4})++|\\\\([\\\\\/"\'])/i',
                    static fn(array $match): string => $match[1] ?? (string) (json_decode('"' . $match[0] . '"') ?? $match[0]),
                    $plain
                ) ?? throw new \RangeException(preg_last_error_msg());
            }
            if (str_contains($plain, '&')) $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_contains($plain, '%')) $plain = rawurldecode($plain);

            if ($plain === $before) break;
        }

        return $plain === $text ? [$text] : [$text, $plain];
    }

    /**
     * Whether a text names a file, at any image size, or an image WordPress made of it.
     *
     * The file is looked for in the text, instead of reading the URLs out of it, so what comes before
     * and after does not matter: a quote, a full stop, a bracket, a list, `.webp` added at the end.
     * `a.pdf` is not in `a-1.pdf` nor in `xa.pdf`: those are other files.
     *
     * @param string $file Path under the uploads folder, as normalizeUploadPath() returns it.
     */
    public static function refersToFile(string $text, string $file): bool
    {
        return self::anyNamesFile(self::readings($text), $file);
    }

    /** @param array<int, string> $readings See readings(). */
    private static function anyNamesFile(array $readings, string $file): bool
    {
        if ($file === '') return false;

        [$stem, $extension] = self::splitExtension($file);

        // An image can be shown in another format under its own name; a PDF and an image of the same name
        // are two files.
        $is_image = preg_match('/^\.(?:' . self::IMAGE_FORMATS . ')$/i', $extension) === 1;
        $pattern = '#(?:(?<![\w.-])|(?<=\\\\[nrt]))' . preg_quote($stem, '#')
            . '(?:' . self::SIZE_SUFFIX . '*+' . preg_quote($extension, '#')
            . '|' . self::IMAGE_SUFFIX . ($is_image ? '*+' : '++') . '\.(?:' . self::IMAGE_FORMATS . '))(?![A-Za-z0-9])#';

        foreach ($readings as $reading) {
            if (!str_contains($reading, $stem)) continue;

            // `false`, a text the regular expression cannot go through, counts as a use.
            if (preg_match($pattern, $reading) !== 0) return true;
        }

        return false;
    }

    /** @return array{0: string, 1: string} The path without its extension, and the extension with its dot. */
    private static function splitExtension(string $path): array
    {
        $dot = strrpos(basename($path), '.');
        $extension = $dot === false ? '' : substr(basename($path), $dot);

        return [substr($path, 0, strlen($path) - strlen($extension)), $extension];
    }

    /**
     * Paths under the uploads folder a text refers to, normalized with normalizeUploadPath().
     *
     * @return array<int, string>
     */
    public static function uploadPathsInText(string $text): array
    {
        if (!str_contains($text, 'uploads')) return [];

        // JSON escapes slashes (`uploads\/2026\/12\/a.pdf`); URLs may encode spaces.
        $text = str_replace('\\/', '/', $text);

        preg_match_all('#uploads/([^\s"\'<>?\#\\\\)]+)#', $text, $matches);

        $paths = [];
        foreach ($matches[1] as $path) {
            $paths[] = self::normalizeUploadPath(rawurldecode($path));
        }

        return array_values(array_unique($paths));
    }

    /**
     * A path relative to the uploads folder, with the suffixes WordPress adds to images removed
     * (`photo-300x200.jpg`, `photo-scaled.jpg`, `photo-e1766400000000.jpg` → `photo.jpg`), so a
     * reference to any size of an image, or to the image before an edit, matches the attachment.
     */
    public static function normalizeUploadPath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return (string) preg_replace('/' . self::SIZE_SUFFIX . '++(?=\.[^.\/]+$)/', '', $path);
    }

    /** Whether a reference path (possibly with a `sites/N/` prefix) points to the given attached file. */
    public static function pathMatches(string $reference, string $attached_file): bool
    {
        return $reference === $attached_file || str_ends_with($reference, '/' . $attached_file);
    }

    // ----------------------------------------------------------------------------------------
    // Database
    // ----------------------------------------------------------------------------------------

    /**
     * The given IDs that are attachments imported by On Page® themselves (they carry the index meta).
     *
     * @param array<int, int> $ids
     * @return array<int, int>
     */
    public static function filterOnPageAttachments(array $ids): array
    {
        global $wpdb;

        $ids = self::positiveIds($ids);
        if ($ids === []) return [];

        $found = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = self::rows($wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
                 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN (%s, %s)
                 WHERE p.post_type = 'attachment' AND p.ID IN ($placeholders)",
                RemoteMedia::TOKEN_META,
                RemoteMedia::SOURCE_URL_META,
                ...$chunk
            )));
            foreach ($rows as $id) $found[] = (int) $id;
        }

        sort($found);

        return $found;
    }

    /**
     * Groups attachments into units: an attachment imported by On Page® (the original) with its
     * WPML media translations. WPML Media Translation gives each language its own attachment, a
     * copy sharing the original's file, and a post in that language refers to its copy. A unit is
     * used when any of its members is, and is deleted as a whole.
     *
     * IDs that are neither imported by On Page® nor a WPML copy of such an attachment are left out.
     *
     * @param array<int, int> $ids Originals or copies.
     * @return array<int, array<int, int>> Map original ID => member IDs (the original first).
     */
    public static function resolveUnits(array $ids): array
    {
        global $wpdb;

        $ids = self::positiveIds($ids);
        if ($ids === []) return [];

        $originals = self::filterOnPageAttachments($ids);
        $units = [];
        foreach ($originals as $id) $units[$id] = [$id];

        if (!\onpage_is_wpml_active()) return $units;

        $table = $wpdb->prefix . 'icl_translations';

        // Copies given instead of their original.
        $copies = array_values(array_diff($ids, $originals));
        foreach (array_chunk($copies, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = self::rows($wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT o.element_id FROM {$table} c
                 JOIN {$table} o ON o.trid = c.trid AND o.element_type = 'post_attachment'
                 JOIN {$wpdb->postmeta} m ON m.post_id = o.element_id AND m.meta_key IN (%s, %s)
                 WHERE c.element_type = 'post_attachment' AND c.element_id IN ($placeholders)",
                RemoteMedia::TOKEN_META,
                RemoteMedia::SOURCE_URL_META,
                ...$chunk
            )));
            foreach ($rows as $id) $units[(int) $id] ??= [(int) $id];
        }

        // Every member of each original's translation group.
        foreach (array_chunk(array_keys($units), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = self::rows($wpdb->get_results($wpdb->prepare(
                "SELECT o.element_id AS original, t.element_id AS member FROM {$table} o
                 JOIN {$table} t ON t.trid = o.trid AND t.element_type = 'post_attachment'
                 WHERE o.element_type = 'post_attachment' AND o.element_id IN ($placeholders)",
                ...$chunk
            ), ARRAY_A));
            foreach ($rows as $row) {
                $original = (int) $row['original'];
                $member = (int) $row['member'];
                if (!in_array($member, $units[$original], true)) $units[$original][] = $member;
            }
        }

        ksort($units);

        return $units;
    }

    /**
     * Originals (see resolveUnits()) of the attachments a post's meta refers to, by ID or by file path.
     *
     * @return array<int, int>
     */
    public static function onPageAttachmentsOfPost(int $post_id): array
    {
        $meta = \get_post_meta($post_id);
        if (!is_array($meta)) return [];

        $ids = [];
        $paths = [];
        foreach ($meta as $key => $values) {
            if (in_array($key, self::IGNORED_META_KEYS, true)) continue;

            foreach ((array) $values as $value) {
                if (!is_string($value)) continue;

                try {
                    foreach (self::idsInValue($value) as $id) $ids[] = $id;
                } catch (\RangeException) {
                    // Not read here: findUnused() reads it again, and takes it for a use.
                }
                foreach (self::uploadPathsInText($value) as $path) $paths[] = $path;
            }
        }

        return array_keys(self::resolveUnits(array_merge($ids, self::attachmentIdsByPaths($paths))));
    }

    /**
     * Attachment IDs whose file is one of the given upload paths.
     *
     * @param array<int, string> $paths Normalized paths, as uploadPathsInText() returns them.
     * @return array<int, int>
     */
    private static function attachmentIdsByPaths(array $paths): array
    {
        global $wpdb;

        $paths = array_values(array_unique($paths));
        if ($paths === []) return [];

        $ids = [];
        foreach (array_chunk($paths, 100) as $chunk) {
            $conditions = [];
            $args = [];
            foreach ($chunk as $path) {
                // The base name finds the row; pathMatches() then checks the whole path.
                $conditions[] = 'meta_value LIKE %s';
                $args[] = '%' . $wpdb->esc_like(self::likeNeedle($path)) . '%';
            }

            $rows = self::rows($wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wp_attached_file' AND (" . implode(' OR ', $conditions) . ')',
                ...$args
            ), ARRAY_A));

            foreach ($rows as $row) {
                $attached = self::normalizeUploadPath((string) $row['meta_value']);
                foreach ($chunk as $path) {
                    if (self::pathMatches($path, $attached)) {
                        $ids[] = (int) $row['post_id'];
                        break;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * The units (see resolveUnits()) that nothing uses any more, and can be deleted.
     *
     * A unit is left out when one of its members has a file of its own (a translation with a
     * different file), or when its file is shared with an attachment outside the unit.
     *
     * @param array<int, int> $candidate_ids Originals or copies.
     * @return array<int, array<int, int>> Map original ID => member IDs, sorted by original.
     */
    public static function findUnused(array $candidate_ids): array
    {
        $units = self::loadUnitFiles(self::resolveUnits($candidate_ids));
        $units = array_diff_key($units, self::shownByGalleries($units));

        $unused = [];
        foreach (array_chunk($units, self::CHUNK_SIZE, true) as $chunk) {
            $used = self::findUsedInChunk($chunk);
            foreach ($chunk as $original => $unit) {
                if (!isset($used[$original])) $unused[$original] = $unit['members'];
            }
        }

        ksort($unused);

        return $unused;
    }

    /**
     * Adds the normalized attached file to each unit, and drops the units that cannot be deleted
     * safely (see findUnused()).
     *
     * @param array<int, array<int, int>> $units
     * @return array<int, array{members: array<int, int>, file: string}>
     */
    private static function loadUnitFiles(array $units): array
    {
        global $wpdb;

        $member_ids = array_merge([], ...array_values($units));
        if ($member_ids === []) return [];

        $files = [];
        foreach (array_chunk($member_ids, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = self::rows($wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wp_attached_file' AND post_id IN ($placeholders)",
                ...$chunk
            ), ARRAY_A));
            foreach ($rows as $row) $files[(int) $row['post_id']] = (string) $row['meta_value'];
        }

        $result = [];
        foreach ($units as $original => $members) {
            $file = $files[$original] ?? '';

            foreach ($members as $member) {
                if (($files[$member] ?? '') !== $file) continue 2;
            }

            if ($file !== '') {
                $holders = self::rows($wpdb->get_col($wpdb->prepare(
                    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
                    $file
                )));
                foreach ($holders as $holder) {
                    if (!in_array((int) $holder, $members, true)) continue 2;
                }
            }

            $result[$original] = ['members' => $members, 'file' => $file === '' ? '' : self::normalizeUploadPath($file)];
        }

        return $result;
    }

    /**
     * The units of a chunk that something uses.
     *
     * SQL narrows the rows with a substring test (a member ID, or the file's base name); PHP then
     * applies the exact rules, so `12` inside `112` or inside plain text is not a reference.
     *
     * @param array<int, array{members: array<int, int>, file: string}> $chunk Keyed by original ID.
     * @return array<int, true> Original IDs of the used units.
     */
    private static function findUsedInChunk(array $chunk): array
    {
        global $wpdb;

        $owner = [];
        foreach ($chunk as $original => $unit) {
            foreach ($unit['members'] as $member) $owner[$member] = $original;
        }

        [$like_sql, $like_args] = self::likeConditions($chunk);

        $used = [];
        /** @param null|callable(string): array<int, int> $ids_in How the IDs are read; null: files only. */
        $mark = static function (string $value, ?callable $ids_in) use ($chunk, $owner, &$used): void {
            try {
                foreach ([$value, ...self::rawHtml($value)] as $text) {
                    foreach ($ids_in === null ? [] : $ids_in($text) as $id) {
                        if (isset($owner[$id])) $used[$owner[$id]] = true;
                    }

                    $readings = self::readings($text);
                    foreach ($chunk as $original => $unit) {
                        if (!isset($used[$original]) && self::anyNamesFile($readings, $unit['file'])) $used[$original] = true;
                    }
                }
            } catch (\RangeException) {
                // A text that cannot be read: whatever the query found in it is a use.
                foreach ($chunk as $original => $unit) {
                    foreach (self::needles($unit) as $needle) {
                        if (str_contains($value, $needle)) $used[$original] = true;
                    }
                }
            }
        };
        $mark_value = static fn(string $value) => $mark($value, self::idsInValue(...));

        $ignored_types = implode(',', array_map(static fn(string $type): string => "'" . \esc_sql($type) . "'", self::IGNORED_POST_TYPES));
        $ignored_keys = implode(',', array_map(static fn(string $key): string => "'" . \esc_sql($key) . "'", self::IGNORED_META_KEYS));

        // Post meta, trashed posts included. Of an attachment, only its poster (`_thumbnail_id`). The join
        // order is fixed: starting from the posts, MySQL reads and sorts every meta again for each batch.
        self::scan(
            "SELECT m.meta_id AS cursor_id, m.meta_value AS value FROM {$wpdb->postmeta} m
             STRAIGHT_JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE (p.post_type NOT IN ($ignored_types) OR (p.post_type = 'attachment' AND m.meta_key = '_thumbnail_id'))
               AND m.meta_key NOT IN ($ignored_keys)
               AND (" . str_replace('{col}', 'm.meta_value', $like_sql) . ')
               AND m.meta_id > %d ORDER BY m.meta_id',
            $like_args,
            $mark_value
        );

        // Texts: post content and excerpt, term descriptions, comments. Anyone can write a comment, so it is
        // read as the text it is, never as a structure. WooCommerce's order notes are left out: a shop has
        // many, and only the customer of the order sees the ones written to them.
        $mark_comment = static fn(string $value) => $mark($value, self::idsInContent(...));
        $texts = [
            [$wpdb->posts, 'ID', 'post_content', "post_type NOT IN ($ignored_types) AND post_status <> 'auto-draft'", $mark_value],
            [$wpdb->posts, 'ID', 'post_excerpt', "post_type NOT IN ($ignored_types) AND post_status <> 'auto-draft'", $mark_value],
            [$wpdb->term_taxonomy, 'term_taxonomy_id', 'description', '1 = 1', $mark_value],
            [$wpdb->comments, 'comment_ID', 'comment_content', "comment_type <> 'order_note'", $mark_comment],
        ];
        foreach ($texts as [$table, $id, $column, $where, $on_value]) {
            self::scan(
                "SELECT $id AS cursor_id, $column AS value FROM $table
                 WHERE $where AND (" . str_replace('{col}', $column, $like_sql) . ")
                   AND $id > %d ORDER BY $id",
                $like_args,
                $on_value
            );
        }

        // Term meta (category and brand thumbnails, ACF term fields).
        self::scan(
            "SELECT meta_id AS cursor_id, meta_value AS value FROM {$wpdb->termmeta}
             WHERE (" . str_replace('{col}', 'meta_value', $like_sql) . ')
               AND meta_id > %d ORDER BY meta_id',
            $like_args,
            $mark_value
        );

        // Options (site icon, theme settings, ACF option pages, widgets), transients excluded. Next to each
        // field of an option page ACF saves `_<name>` with the key of the field, whatever the page calls them.
        self::scan(
            "SELECT option_id AS cursor_id, option_value AS value, option_name AS name,
                    (SELECT f.option_value FROM {$wpdb->options} f WHERE f.option_name = CONCAT('_', o.option_name) LIMIT 1) AS field
             FROM {$wpdb->options} o
             WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s
               AND (" . str_replace('{col}', 'option_value', $like_sql) . ')
               AND option_id > %d ORDER BY option_id',
            array_merge([$wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%'], $like_args),
            static function (string $value, array $row) use ($mark): void {
                $structured = self::isStructuredMediaOption((string) $row['name'])
                    || str_starts_with((string) $row['field'], 'field_')
                    || ctype_digit(trim($value));
                $mark($value, $structured ? self::idsInValue(...) : null);
            }
        );

        return $used;
    }

    /**
     * The units with an attachment that a gallery or a player shows without naming it (see galleryPosts()),
     * wherever that is: a content, an excerpt, a text field, a term, a widget, a template.
     *
     * @param array<int, array{members: array<int, int>, file: string}> $units Keyed by original ID.
     * @return array<int, true> Original IDs.
     */
    private static function shownByGalleries(array $units): array
    {
        global $wpdb;

        $attached = [];
        foreach (array_chunk($units, 500, true) as $chunk) {
            $owner = [];
            foreach ($chunk as $original => $unit) {
                foreach ($unit['members'] as $member) $owner[$member] = $original;
            }

            $placeholders = implode(',', array_fill(0, count($owner), '%d'));
            $rows = self::rows($wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_parent FROM {$wpdb->posts} WHERE post_parent > 0 AND ID IN ($placeholders)",
                ...array_keys($owner)
            ), ARRAY_A));
            foreach ($rows as $row) $attached[(int) $row['post_parent']][$owner[(int) $row['ID']]] = true;
        }
        if ($attached === []) return [];

        $shown = [];
        $on_value = static function (string $value, array $row) use (&$shown): void {
            $in_post = self::isPagePart((string) $row['post_type']) ? 0 : (int) $row['post_id'];
            try {
                foreach (self::galleryPosts($value, $in_post) as $post_id) $shown[$post_id] = true;
            } catch (\RangeException) {
                $shown[0] = true;
            }
        };
        $like = implode(' OR ', array_fill(0, count(self::ATTACHED_FILES_MARKUP), '{col} LIKE CAST(%s AS BINARY)'));
        $like_args = array_map(static fn(string $markup): string => "%$markup%", self::ATTACHED_FILES_MARKUP);
        $sources = [
            [$wpdb->posts, 'ID', 'ID', 'post_type', 'post_content', "post_type <> 'revision'"],
            [$wpdb->posts, 'ID', 'ID', 'post_type', 'post_excerpt', "post_type <> 'revision'"],
            ["{$wpdb->postmeta} STRAIGHT_JOIN {$wpdb->posts} ON ID = post_id", 'meta_id', 'post_id', 'post_type', 'meta_value', "post_type <> 'revision'"],
            [$wpdb->term_taxonomy, 'term_taxonomy_id', '0', "''", 'description', '1 = 1'],
            [$wpdb->termmeta, 'meta_id', '0', "''", 'meta_value', '1 = 1'],
            [$wpdb->options, 'option_id', '0', "''", 'option_value', "LEFT(option_name, 11) <> '_transient_' AND LEFT(option_name, 16) <> '_site_transient_'"],
        ];
        foreach ($sources as [$table, $id, $post_id, $post_type, $column, $where]) {
            self::scan(
                "SELECT $id AS cursor_id, $post_id AS post_id, $post_type AS post_type, $column AS value FROM $table
                 WHERE $where AND (" . str_replace('{col}', $column, $like) . ") AND $id > %d ORDER BY $id",
                $like_args,
                $on_value
            );
        }

        return array_replace([], ...array_values(isset($shown[0]) ? $attached : array_intersect_key($attached, $shown)));
    }

    /**
     * Whether other pages show the posts of a type as a part of themselves: synced patterns, templates and
     * their parts, page builder templates. A gallery there shows the files of the page it ends up in.
     * They are the types with no page of their own that have an editor, or a name page builders give them,
     * and the variations, whose text shows in the page of their product.
     * When in doubt a type is one of them: its galleries then keep files, they never lose one.
     */
    private static function isPagePart(string $post_type): bool
    {
        $type = \get_post_type_object($post_type);

        return $type !== null
            && (\post_type_supports($post_type, 'editor') || \post_type_supports($post_type, 'elementor')
                || preg_match('/template|layout|block|header|footer|popup|library|product_variation/', $post_type))
            && ($type->exclude_from_search || !\is_post_type_viewable($type));
    }

    /** @return array<int, int> */
    private static function positiveIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    }

    /**
     * SQL `({col} LIKE %s OR ...)` matching a row that may refer to one of the units, with its
     * arguments. `{col}` is replaced by the caller with the column to test.
     *
     * The patterns are compared byte for byte, several times faster on long texts than with the
     * collation of the column. They hold plain ASCII only, and PHP compares byte for byte anyway.
     *
     * @param array<int, array{members: array<int, int>, file: string}> $chunk
     * @return array{0: string, 1: array<int, string>}
     */
    private static function likeConditions(array $chunk): array
    {
        global $wpdb;

        // A text with encoded HTML is always read: the search does not see inside it.
        $needles = [self::RAW_HTML_SHORTCODE];
        foreach ($chunk as $unit) $needles = array_merge($needles, self::needles($unit));

        return [
            implode(' OR ', array_fill(0, count($needles), '{col} LIKE CAST(%s AS BINARY)')),
            array_map(static fn(string $needle): string => '%' . $wpdb->esc_like($needle) . '%', $needles),
        ];
    }

    /**
     * What a text that refers to a unit holds, however it is written: a member ID, or a part of the
     * name of its file.
     *
     * @param array{members: array<int, int>, file: string} $unit
     * @return array<int, string>
     */
    private static function needles(array $unit): array
    {
        $needles = array_map('strval', $unit['members']);
        if ($unit['file'] !== '') $needles[] = self::likeNeedle($unit['file']);

        return $needles;
    }

    /**
     * The longest part of a file name that every spelling of its URL holds: letters, digits, `-` and
     * `_`, that JSON and URL encoding leave as they are. An accent or a double hyphen, also one a size
     * makes with the end of the name, splits it.
     * The extension is left out, since an image WordPress makes of the file can have another; a name
     * with no such part (`照片.jpg`) is looked for by its folder.
     */
    private static function likeNeedle(string $path): string
    {
        [$stem] = self::splitExtension($path);
        foreach ([basename($stem), dirname($stem), $path] as $name) {
            $needle = '';
            foreach (preg_split('/[^A-Za-z0-9_-]+|--+/', $name) as $part) {
                $part = trim($part, '-');
                if (strlen($part) > strlen($needle)) $needle = $part;
            }
            if ($needle !== '') return $needle;
        }

        return '';
    }

    /**
     * The rows a query returned. A failed query returns none, which would read as "nothing uses it".
     */
    private static function rows(mixed $rows): array
    {
        global $wpdb;

        if (!is_array($rows) || $wpdb->last_error !== '') {
            throw onpage_http_exception('Media :: Failed to check where media are used', 500, 'request_failed');
        }

        return $rows;
    }

    /**
     * Runs a keyset-paginated query (its last placeholder is the cursor) and passes each value on.
     *
     * @param array<int, string> $args Arguments before the cursor.
     */
    private static function scan(string $sql, array $args, callable $on_value): void
    {
        global $wpdb;

        $cursor = 0;
        while (true) {
            $rows = self::rows($wpdb->get_results($wpdb->prepare($sql . ' LIMIT ' . self::ROW_BATCH_SIZE, ...array_merge($args, [$cursor])), ARRAY_A));

            foreach ($rows as $row) {
                $on_value((string) $row['value'], $row);
                $cursor = (int) $row['cursor_id'];
            }

            if (count($rows) < self::ROW_BATCH_SIZE) return;
        }
    }
}
