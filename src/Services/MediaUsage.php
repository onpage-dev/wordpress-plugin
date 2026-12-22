<?php



namespace OnPage\Services;



/**
 * Finds out whether Media Library attachments imported by On Page® are still used.
 *
 * Used by `file_prune` on saves and by the `/media/unused` endpoints (see MediaPrune). The rule is
 * deliberately cautious: anything that looks like a reference keeps the file. A wrong "used" only
 * leaves a file in the library; a wrong "unused" would delete a file a page still shows.
 *
 * An attachment counts as used when one of these holds it:
 *  - the meta of any post that is not an attachment or a revision, trashed posts included (so a
 *    restored post finds its files again): its ID as the whole value (ACF file/image fields,
 *    `_thumbnail_id`), inside a structured value (serialized arrays such as ACF galleries, JSON,
 *    comma lists such as `_product_image_gallery`), or its file path (URLs, such as WooCommerce
 *    downloads);
 *  - a text a page shows: the content or the excerpt of any such post (a WooCommerce product's
 *    short description is its excerpt), a term's description, a comment or a review. It counts with
 *    its file path, or its ID in the usual editor markup (`wp-image-N`, `"id":N`, `ids="N,M"`,
 *    `attachment_id=N`);
 *  - term meta and options (transients excluded), with the same rules as post meta.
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

    /** Candidates checked per query: each one adds two LIKE conditions. */
    private const CHUNK_SIZE = 100;

    /** Rows read per query when scanning a table, to keep memory flat on large sites. */
    private const ROW_BATCH_SIZE = 2000;

    // ----------------------------------------------------------------------------------------
    // Text helpers (no database: covered by the offline test MediaUsageReferences.php)
    // ----------------------------------------------------------------------------------------

    /**
     * Attachment IDs a meta or option value refers to.
     *
     * A value made of digits only is an ID. A structured value (serialized PHP, JSON, a comma
     * list of numbers) is decoded, and every whole number among its *values* is an ID: keys and
     * the lengths serialized strings carry are not. Plain text refers to nothing: a number inside
     * a sentence is not a reference.
     *
     * @return array<int, int>
     */
    public static function idsInValue(string $value): array
    {
        $value = trim($value);
        if ($value === '') return [];

        if (ctype_digit($value)) {
            return [(int) $value];
        }

        if (preg_match('/^\d+(\s*,\s*\d+)+$/', $value)) {
            return array_values(array_unique(array_map('intval', preg_split('/\s*,\s*/', $value))));
        }

        if (preg_match('/^[aOsi]:\d+[:;]/', $value)) {
            $data = @unserialize($value, ['allowed_classes' => false]);
            if ($data === false) return [];
        } elseif ($value[0] === '{' || $value[0] === '[') {
            $data = json_decode($value, true);
            if ($data === null) return [];
        } else {
            return [];
        }

        $ids = [];
        self::collectIds($data, $ids);

        return array_values(array_unique($ids));
    }

    /**
     * Adds the whole numbers among the values of a decoded structure (not its keys).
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

        if (is_int($data) && $data > 0) {
            $ids[] = $data;
        } elseif (is_string($data)) {
            $text = trim($data);
            if ($text !== '' && (ctype_digit($text) || preg_match('/^\d+(\s*,\s*\d+)+$/', $text))) {
                foreach (preg_split('/\s*,\s*/', $text) as $id) $ids[] = (int) $id;
            }
        }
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
     * Attachment IDs post content refers to through the usual editor markup.
     *
     * @return array<int, int>
     */
    public static function idsInContent(string $content): array
    {
        $ids = [];

        // Escaped JSON in block attributes (`\"id\":12`) reads like the plain form.
        $content = str_replace('\\"', '"', $content);

        preg_match_all('/(?:wp-image-|attachment[_-]id=|attachment-|"id"\s*:\s*|"mediaId"\s*:\s*)"?(\d+)/i', $content, $matches);
        foreach ($matches[1] as $id) $ids[] = (int) $id;

        preg_match_all('/\bids\s*=\s*["\']([\d,\s]+)["\']/i', $content, $lists);
        foreach ($lists[1] as $list) {
            foreach (preg_split('/[\s,]+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $id) $ids[] = (int) $id;
        }

        return array_values(array_unique($ids));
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
     * A path relative to the uploads folder, with the size suffixes WordPress adds to images
     * removed (`photo-300x200.jpg`, `photo-scaled.jpg` → `photo.jpg`), so a reference to any
     * size of an image matches the attachment.
     */
    public static function normalizeUploadPath(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        return (string) preg_replace('/-(?:\d+x\d+|scaled|rotated)(?=\.[^.\/]+$)/i', '', $path);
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
                $args[] = '%' . $wpdb->esc_like(self::likeStem($path)) . '%';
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

        $used = [];
        $mark = static function (array $ids, array $paths) use ($chunk, $owner, &$used): void {
            foreach ($ids as $id) {
                if (isset($owner[$id])) $used[$owner[$id]] = true;
            }
            foreach ($paths as $path) {
                foreach ($chunk as $original => $unit) {
                    if ($unit['file'] !== '' && self::pathMatches($path, $unit['file'])) $used[$original] = true;
                }
            }
        };

        $ignored_types = implode(',', array_map(static fn(string $type): string => "'" . \esc_sql($type) . "'", self::IGNORED_POST_TYPES));
        $ignored_keys = implode(',', array_map(static fn(string $key): string => "'" . \esc_sql($key) . "'", self::IGNORED_META_KEYS));

        // Post meta, trashed posts included.
        self::scan(
            "SELECT m.meta_id AS cursor_id, m.meta_value AS value FROM {$wpdb->postmeta} m
             JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE p.post_type NOT IN ($ignored_types) AND m.meta_key NOT IN ($ignored_keys)
               AND (" . str_replace('{col}', 'm.meta_value', $like_sql) . ')
               AND m.meta_id > %d ORDER BY m.meta_id',
            $like_args,
            static fn(string $value) => $mark(self::idsInValue($value), self::uploadPathsInText($value))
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
                static fn(string $value) => $mark(self::idsInContent($value), self::uploadPathsInText($value))
            );
        }

        // Term meta (category and brand thumbnails, ACF term fields).
        self::scan(
            "SELECT meta_id AS cursor_id, meta_value AS value FROM {$wpdb->termmeta}
             WHERE (" . str_replace('{col}', 'meta_value', $like_sql) . ')
               AND meta_id > %d ORDER BY meta_id',
            $like_args,
            static fn(string $value) => $mark(self::idsInValue($value), self::uploadPathsInText($value))
        );

        // Options (site icon, theme settings, ACF option pages, widgets), transients excluded.
        self::scan(
            "SELECT option_id AS cursor_id, option_value AS value, option_name AS name FROM {$wpdb->options}
             WHERE option_name NOT LIKE %s AND option_name NOT LIKE %s
               AND (" . str_replace('{col}', 'option_value', $like_sql) . ')
               AND option_id > %d ORDER BY option_id',
            array_merge([$wpdb->esc_like('_transient_') . '%', $wpdb->esc_like('_site_transient_') . '%'], $like_args),
            static function (string $value, array $row) use ($mark): void {
                $ids = self::isStructuredMediaOption((string) ($row['name'] ?? ''))
                    ? self::idsInValue($value)
                    : (ctype_digit(trim($value)) ? [(int) trim($value)] : []);

                $mark($ids, self::uploadPathsInText($value));
            }
        );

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
                $conditions[] = '{col} LIKE %s';
                $args[] = '%' . $wpdb->esc_like((string) $member) . '%';
            }

            if ($unit['file'] !== '') {
                $conditions[] = '{col} LIKE %s';
                $args[] = '%' . $wpdb->esc_like(self::likeStem($unit['file'])) . '%';
            }
        }

        return [implode(' OR ', $conditions), $args];
    }

    /** File name without folder and extension: it is in every URL of the file, whatever its size or encoding of the folder. */
    private static function likeStem(string $path): string
    {
        $name = basename($path);
        $dot = strrpos($name, '.');

        return $dot !== false && $dot > 0 ? substr($name, 0, $dot) : $name;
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
