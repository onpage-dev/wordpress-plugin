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
 * The poster of a video or audio attachment is used, and so are the images attached to a post with a
 * `[gallery]` or a `[playlist]`, which shows them without naming them.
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

    /** Candidates checked per query: each one adds two LIKE conditions. */
    private const CHUNK_SIZE = 100;

    /** Rows read per query when scanning a table, to keep memory flat on large sites. */
    private const ROW_BATCH_SIZE = 2000;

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
     * @return array<int, int>
     */
    public static function idsInValue(string $value): array
    {
        $ids = [];
        self::collectIds($value, $ids);

        return array_values(array_unique($ids));
    }

    /**
     * Adds the IDs of a value, or of the values of a decoded structure (not its keys).
     *
     * @param array<int, int> $ids
     */
    private static function collectIds(mixed $data, array &$ids, int $depth = 0): void
    {
        if ($depth > 32) return;

        if (is_object($data)) {
            // Incomplete classes (unserialize with allowed_classes false) read like arrays.
            $data = (array) $data;
        }

        if (is_array($data)) {
            foreach ($data as $item) self::collectIds($item, $ids, $depth + 1);
            return;
        }

        if (is_int($data)) {
            if ($data > 0) $ids[] = $data;
            return;
        }

        if (!is_string($data)) return;

        $value = trim($data);
        if ($value === '') return;

        // An ID, a list (`2887,2977`), or an ID with something after it (`2887|full`).
        if (preg_match('/^\d+(?:\s*+[,;|]\s*+[\w-]*+)*+$/', $value)) {
            foreach (self::wholeNumbers($value) as $id) $ids[] = $id;
            return;
        }

        $decoded = self::decodeStructure($value);
        if ($decoded !== null) {
            self::collectIds($decoded, $ids, $depth + 1);
            return;
        }

        foreach (self::idsInContent($value) as $id) $ids[] = $id;
    }

    /** The data of a serialized or JSON value, or null when the value is a text. */
    private static function decodeStructure(string $value): mixed
    {
        if (preg_match('/^[aOsi]:\d+[:;]/', $value)) {
            $data = @unserialize($value, ['allowed_classes' => false]);

            return $data === false ? null : $data;
        }

        if ($value[0] === '{' || $value[0] === '[') {
            // Some plugins store JSON with its slashes (`{\"id\":12}`).
            $data = json_decode($value, true) ?? json_decode(stripslashes($value), true);

            return is_array($data) ? $data : null;
        }

        return null;
    }

    /**
     * The numbers of a text that stand alone: not `300px`, `1.5` or `c12`.
     *
     * @return array<int, int>
     */
    private static function wholeNumbers(string $text): array
    {
        return array_map('intval', self::allMatches('/(?<![\w.])\d+(?!\w|\.\d)/', $text)[0]);
    }

    /**
     * Whether an option is read as a structured value (see idsInValue()): theme settings
     * (`theme_mods_*`, custom logo and header images), ACF option pages (`options_*`) and widgets
     * (`widget_*`, image and media widgets). Other options are often large blobs full of numbers
     * that are not attachments (cron, rewrite rules, plugin settings): only a whole-number value
     * and file URLs count for them.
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

        foreach (self::allMatches('/<!--\s*wp:.*?-->|\[[a-z][^\[\]]*+\]/is', $content)[0] as $tag) {
            // Only as a page reads it: `%222887%22` is 2887 in quotes, not 222887.
            $readings = self::readings($tag);
            foreach (self::wholeNumbers(end($readings)) as $id) $ids[] = $id;
        }

        foreach (self::readings($content) as $text) {
            $markup = self::allMatches('/(?:wp-image-|attachment[_-]id=|attachment-|"id"\s*:\s*|"mediaId"\s*:\s*)"?(\d+)/i', $text);
            foreach ($markup[1] as $id) $ids[] = (int) $id;

            foreach (self::allMatches('/(?:\b|_)ids?\s*=\s*["\']([\d,\s]+)["\']/i', $text)[1] as $list) {
                foreach (self::wholeNumbers($list) as $id) $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * `preg_match_all()` that never takes a failure (a text beyond the limits of PCRE) for "no match":
     * that would make a used file look unused.
     */
    private static function allMatches(string $pattern, string $text): array
    {
        if (preg_match_all($pattern, $text, $matches) === false) {
            throw onpage_http_exception('Media :: Failed to check where media are used: ' . preg_last_error_msg(), 500, 'request_failed');
        }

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
        for ($i = 0; $i < 3; $i++) {
            $before = $plain;

            if (str_contains($plain, '\\')) {
                $plain = preg_replace_callback(
                    '/(?:\\\\u[0-9a-f]{4})++/i',
                    static fn(array $match): string => (string) (json_decode('"' . $match[0] . '"') ?? $match[0]),
                    $plain
                ) ?? $plain;
                $plain = str_replace(['\\/', '\\"', "\\'", '\\\\'], ['/', '"', "'", '\\'], $plain);
            }
            if (str_contains($plain, '&')) $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_contains($plain, '%')) $plain = rawurldecode($plain);

            if ($plain === $before) break;
        }

        return $plain === $text ? [$text] : [$text, $plain];
    }

    /**
     * Whether a text names a file, at any image size.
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

        $dot = strrpos(basename($file), '.');
        $extension = $dot === false ? '' : substr(basename($file), $dot);
        $stem = substr($file, 0, strlen($file) - strlen($extension));

        foreach ($readings as $reading) {
            if (!str_contains($reading, $stem)) continue;

            $pattern = '#(?<![\w.-])' . preg_quote($stem, '#') . self::SIZE_SUFFIX . '*+' . preg_quote($extension, '#') . '(?![A-Za-z0-9])#';
            // `false`, a text the regular expression cannot go through, counts as a use.
            if (preg_match($pattern, $reading) !== 0) return true;
        }

        return false;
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

        preg_match_all('#uploads/([^\s"\'<>?\#\\\\)]+)#i', $text, $matches);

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
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
                 JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key IN (%s, %s)
                 WHERE p.post_type = 'attachment' AND p.ID IN ($placeholders)",
                RemoteMedia::TOKEN_META,
                RemoteMedia::SOURCE_URL_META,
                ...$chunk
            ));
            foreach ((array) $rows as $id) $found[] = (int) $id;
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
            $rows = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT o.element_id FROM {$table} c
                 JOIN {$table} o ON o.trid = c.trid AND o.element_type = 'post_attachment'
                 JOIN {$wpdb->postmeta} m ON m.post_id = o.element_id AND m.meta_key IN (%s, %s)
                 WHERE c.element_type = 'post_attachment' AND c.element_id IN ($placeholders)",
                RemoteMedia::TOKEN_META,
                RemoteMedia::SOURCE_URL_META,
                ...$chunk
            ));
            foreach ((array) $rows as $id) $units[(int) $id] ??= [(int) $id];
        }

        // Every member of each original's translation group.
        foreach (array_chunk(array_keys($units), 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT o.element_id AS original, t.element_id AS member FROM {$table} o
                 JOIN {$table} t ON t.trid = o.trid AND t.element_type = 'post_attachment'
                 WHERE o.element_type = 'post_attachment' AND o.element_id IN ($placeholders)",
                ...$chunk
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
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

                foreach (self::idsInValue($value) as $id) $ids[] = $id;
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

            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wp_attached_file' AND (" . implode(' OR ', $conditions) . ')',
                ...$args
            ), ARRAY_A);

            foreach ((array) $rows as $row) {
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
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_wp_attached_file' AND post_id IN ($placeholders)",
                ...$chunk
            ), ARRAY_A);
            foreach ((array) $rows as $row) $files[(int) $row['post_id']] = (string) $row['meta_value'];
        }

        $result = [];
        foreach ($units as $original => $members) {
            $file = $files[$original] ?? '';

            foreach ($members as $member) {
                if (($files[$member] ?? '') !== $file) continue 2;
            }

            if ($file !== '') {
                $holders = $wpdb->get_col($wpdb->prepare(
                    "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
                    $file
                ));
                foreach ((array) $holders as $holder) {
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

        $used = self::shownByParent($owner);
        $mark = static function (string $value, bool $reads_ids = true) use ($chunk, $owner, &$used): void {
            foreach ($reads_ids ? self::idsInValue($value) : [] as $id) {
                if (isset($owner[$id])) $used[$owner[$id]] = true;
            }

            $readings = self::readings($value);
            foreach ($chunk as $original => $unit) {
                if (!isset($used[$original]) && self::anyNamesFile($readings, $unit['file'])) $used[$original] = true;
            }
        };
        $mark_row = static fn(string $value) => $mark($value);

        $ignored_types = implode(',', array_map(static fn(string $type): string => "'" . \esc_sql($type) . "'", self::IGNORED_POST_TYPES));
        $ignored_keys = implode(',', array_map(static fn(string $key): string => "'" . \esc_sql($key) . "'", self::IGNORED_META_KEYS));

        // Post meta, trashed posts included. Of an attachment, only its poster (`_thumbnail_id`).
        self::scan(
            "SELECT m.meta_id AS cursor_id, m.meta_value AS value FROM {$wpdb->postmeta} m
             JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE (p.post_type NOT IN ($ignored_types) OR (p.post_type = 'attachment' AND m.meta_key = '_thumbnail_id'))
               AND m.meta_key NOT IN ($ignored_keys)
               AND (" . str_replace('{col}', 'm.meta_value', $like_sql) . ')
               AND m.meta_id > %d ORDER BY m.meta_id',
            $like_args,
            $mark_row
        );

        // Texts: post content and excerpt, term descriptions, comments (not WooCommerce's order notes, which no page shows).
        $texts = [
            [$wpdb->posts, 'ID', 'post_content', "post_type NOT IN ($ignored_types) AND post_status <> 'auto-draft'"],
            [$wpdb->posts, 'ID', 'post_excerpt', "post_type NOT IN ($ignored_types) AND post_status <> 'auto-draft'"],
            [$wpdb->term_taxonomy, 'term_taxonomy_id', 'description', '1 = 1'],
            [$wpdb->comments, 'comment_ID', 'comment_content', "comment_type <> 'order_note'"],
        ];
        foreach ($texts as [$table, $id, $column, $where]) {
            self::scan(
                "SELECT $id AS cursor_id, $column AS value FROM $table
                 WHERE $where AND (" . str_replace('{col}', $column, $like_sql) . ")
                   AND $id > %d ORDER BY $id",
                $like_args,
                $mark_row
            );
        }

        // Term meta (category and brand thumbnails, ACF term fields).
        self::scan(
            "SELECT meta_id AS cursor_id, meta_value AS value FROM {$wpdb->termmeta}
             WHERE (" . str_replace('{col}', 'meta_value', $like_sql) . ')
               AND meta_id > %d ORDER BY meta_id',
            $like_args,
            $mark_row
        );

        // Options (site icon, theme settings, ACF option pages, widgets), transients excluded.
        self::scan(
            "SELECT option_id AS cursor_id, option_value AS value, option_name AS name FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s
               AND (" . str_replace('{col}', 'option_value', $like_sql) . ')
               AND option_id > %d ORDER BY option_id',
            array_merge([$wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%'], $like_args),
            static function (string $value, array $row) use ($mark): void {
                $mark($value, self::isStructuredMediaOption((string) ($row['name'] ?? '')) || ctype_digit(trim($value)));
            }
        );

        return $used;
    }

    /**
     * The units with an attachment that its post shows without naming it: `[gallery]` and `[playlist]`
     * with no IDs show whatever is attached to the post they are in.
     *
     * @param array<int, int> $owner Map member ID => original ID.
     * @return array<int, true> Original IDs.
     */
    private static function shownByParent(array $owner): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($owner), '%d'));
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT a.ID FROM {$wpdb->posts} a
             JOIN {$wpdb->posts} p ON p.ID = a.post_parent
             WHERE a.ID IN ($placeholders) AND (p.post_content LIKE %s OR p.post_content LIKE %s)",
            ...array_merge(array_keys($owner), ['%[gallery%', '%[playlist%'])
        ));

        if ($wpdb->last_error !== '') {
            throw onpage_http_exception('Media :: Failed to check where media are used', 500, 'request_failed');
        }

        $used = [];
        foreach ($rows as $id) $used[$owner[(int) $id]] = true;

        return $used;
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

        $conditions = [];
        $args = [];
        foreach ($chunk as $unit) {
            foreach ($unit['members'] as $member) {
                $conditions[] = '{col} LIKE CAST(%s AS BINARY)';
                $args[] = '%' . $wpdb->esc_like((string) $member) . '%';
            }

            if ($unit['file'] !== '') {
                $conditions[] = '{col} LIKE CAST(%s AS BINARY)';
                $args[] = '%' . $wpdb->esc_like(self::likeNeedle($unit['file'])) . '%';
            }
        }

        return [implode(' OR ', $conditions), $args];
    }

    /**
     * The longest part of a file name that every spelling of its URL holds: letters, digits, `-` and
     * `_`, that JSON and URL encoding leave as they are. An accent or a double hyphen splits the name.
     */
    private static function likeNeedle(string $path): string
    {
        $needle = '';
        foreach (preg_split('/[^A-Za-z0-9_-]+|--+/', basename($path)) as $part) {
            if (strlen($part) > strlen($needle)) $needle = $part;
        }

        return $needle;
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
            $rows = $wpdb->get_results($wpdb->prepare($sql . ' LIMIT ' . self::ROW_BATCH_SIZE, ...array_merge($args, [$cursor])), ARRAY_A);

            if (!is_array($rows) || $wpdb->last_error !== '') {
                throw onpage_http_exception('Media :: Failed to check where media are used', 500, 'request_failed');
            }

            foreach ($rows as $row) {
                $on_value((string) $row['value'], $row);
                $cursor = (int) $row['cursor_id'];
            }

            if (count($rows) < self::ROW_BATCH_SIZE) return;
        }
    }
}
