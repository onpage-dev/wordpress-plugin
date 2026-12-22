<?php



namespace OnPage\Services;



/**
 * `file_prune` on saves, and the `/media/unused` endpoints.
 *
 * With `file_prune: true` on an element of `POST /posts`, `POST /woocommerce/products` or
 * `POST /woocommerce/variant-products`, the files the saved posts stop using are deleted at the
 * end of the request, when nothing else uses them (see MediaUsage for what "used" means).
 *
 * How the files a save stops using are found: while an element with `file_prune` is saved, the
 * first meta write on each post (its fields, featured image, gallery, translations and variations
 * alike) records the On Page® attachments the post refers to *before* the write. At the end of the
 * request the same posts are read again: an attachment they referred to before and no longer do is
 * a candidate. The check runs once per request, after every element is saved, so a file that moves
 * from one post to another in the same request is not deleted.
 */
class MediaPrune
{
    /** Response header listing the attachments a `file_prune` save deleted. */
    public const HEADER = 'X-OnPage-Pruned-Media';

    /** Time budget of one `/media/unused` request, below the usual 30s PHP and proxy limits. */
    private const TIME_BUDGET_SECONDS = 20;

    /** Attachments checked per round in `/media/unused`. */
    private const SCAN_BATCH_SIZE = 100;

    private static bool $enabled = false;

    private static bool $hooked = false;

    /** @var array<int, array<int, int>> Post ID => On Page® attachments it referred to before the request wrote it. */
    private static array $before = [];

    // ----------------------------------------------------------------------------------------
    // file_prune on saves
    // ----------------------------------------------------------------------------------------

    /**
     * Reads the `file_prune` flag of a batch element: `true` or `false`, default `false`.
     */
    public static function flagFromParams(array $params, string $error_prefix, int $element_index): bool
    {
        if (!array_key_exists('file_prune', $params) || $params['file_prune'] === null) {
            return false;
        }

        if (!is_bool($params['file_prune'])) {
            throw onpage_http_exception("$error_prefix :: Element $element_index :: Parameter 'file_prune' must be a boolean", 400, 'invalid_param');
        }

        return $params['file_prune'];
    }

    /**
     * Saves one batch element, recording what its posts refer to when `$prune` is true.
     *
     * @template T
     * @param callable(): T $save
     * @return T
     */
    public static function saveElement(bool $prune, callable $save): mixed
    {
        if ($prune) self::hook();

        $previous = self::$enabled;
        self::$enabled = $prune;
        try {
            return $save();
        } finally {
            self::$enabled = $previous;
        }
    }

    /**
     * Deletes the attachments the request's `file_prune` elements stopped using, when nothing else
     * uses them. Call it once, after every element is saved. The save itself already succeeded, so
     * nothing here makes the request fail: a file that cannot be deleted is left in place, and when
     * the check cannot be done nothing is deleted (`/media/unused` finds those files later).
     *
     * @return array<int, int> The deleted attachment IDs.
     */
    public static function flush(): array
    {
        $before = self::$before;
        self::reset();

        if ($before === []) return [];

        try {
            $unused = self::unusedSince($before);
        } catch (\Throwable $error) {
            error_log('On Page® file_prune: ' . $error->getMessage());

            return [];
        }

        return self::deleteUnits($unused);
    }

    /**
     * The units the posts referred to before the request, that nothing uses now.
     *
     * @param array<int, array<int, int>> $before See self::$before.
     * @return array<int, array<int, int>> Units keyed by original ID.
     */
    private static function unusedSince(array $before): array
    {
        $referenced_before = [];
        $referenced_after = [];
        foreach ($before as $post_id => $ids) {
            foreach ($ids as $id) $referenced_before[$id] = true;

            // A post deleted during the request refers to nothing any more.
            if (\get_post($post_id) instanceof \WP_Post) {
                foreach (MediaUsage::onPageAttachmentsOfPost($post_id) as $id) $referenced_after[$id] = true;
            }
        }

        $candidates = array_keys(array_diff_key($referenced_before, $referenced_after));

        return $candidates === [] ? [] : MediaUsage::findUnused($candidates);
    }

    /** Forgets what the request recorded, without deleting anything (on a failed request). */
    public static function reset(): void
    {
        self::$before = [];
        self::$enabled = false;
    }

    /** Adds the response header listing the deleted attachments, when there are any. */
    public static function addHeader(\WP_REST_Response $response, array $deleted_ids): void
    {
        if ($deleted_ids !== []) {
            $response->header(self::HEADER, implode(',', $deleted_ids));
        }
    }

    /** Registers the meta write filters once per request. */
    private static function hook(): void
    {
        if (self::$hooked) return;
        self::$hooked = true;

        foreach (['add_post_metadata', 'update_post_metadata', 'delete_post_metadata'] as $filter) {
            \add_filter($filter, [self::class, 'recordBeforeWrite'], 1, 2);
        }
    }

    /**
     * Filter callback, run before every post meta write: records what the post refers to the first
     * time the request writes it. Returns `$check` untouched, so the write goes on as usual.
     *
     * @internal Public only because WordPress calls it.
     */
    public static function recordBeforeWrite(mixed $check, mixed $object_id): mixed
    {
        $post_id = (int) $object_id;
        if (!self::$enabled || $post_id <= 0 || isset(self::$before[$post_id])) {
            return $check;
        }

        // Attachments are written while files are imported: they are not the posts being saved.
        if (\get_post_type($post_id) === 'attachment') {
            return $check;
        }

        try {
            self::$before[$post_id] = MediaUsage::onPageAttachmentsOfPost($post_id);
        } catch (\Throwable $error) {
            // Not known what the post refers to: nothing of it is a candidate, and the save goes on.
            self::$before[$post_id] = [];
            error_log('On Page® file_prune: ' . $error->getMessage());
        }

        return $check;
    }

    // ----------------------------------------------------------------------------------------
    // GET and DELETE /media/unused
    // ----------------------------------------------------------------------------------------

    /**
     * Handles `GET /media/unused`: the attachments imported by On Page® that nothing uses.
     *
     * Walks the library by ascending ID from `after`, and stops at `per_page` results or when the
     * time budget is spent. `next_after` is where the next request starts, or null at the end.
     *
     * @return array{items: array<int, array>, next_after: int|null}
     */
    public static function listUnusedFromRequest(\WP_REST_Request $request): array
    {
        $per_page = min(Input::positiveInt($request->get_param('per_page')) ?? 100, 100);
        $filters = self::readFilters($request);

        $result = self::walkUnused(
            self::readAfter($request),
            $per_page,
            $filters,
            static fn(array $units): array => $units
        );

        $items = [];
        foreach ($result['found'] as $original => $members) {
            $items[] = self::buildItem($original, $members);
        }

        return [
            'items' => $items,
            'next_after' => $result['next_after'],
        ];
    }

    /**
     * Handles `DELETE /media/unused`.
     *
     * With a JSON array of attachment IDs as the body, checks and deletes only those: an ID that
     * is in use, not imported by On Page® or not found is skipped, with the reason. Without a body
     * (or with `[]`), walks the library like the GET and deletes up to `limit` unused attachments.
     *
     * @return array{deleted: array<int, int>, skipped: array<int, array{attachment_id: int, reason: string}>, next_after: int|null}
     */
    public static function deleteUnusedFromRequest(\WP_REST_Request $request): array
    {
        $ids = self::readOptionalIdList($request);

        if ($ids !== []) {
            return self::deleteListed($ids);
        }

        $limit = min(Input::positiveInt($request->get_param('limit')) ?? 100, 500);

        $deleted = [];
        $result = self::walkUnused(
            self::readAfter($request),
            $limit,
            self::readFilters($request),
            static function (array $units) use (&$deleted): array {
                $ids = self::deleteUnits($units);
                foreach ($ids as $id) $deleted[] = $id;

                // Count a unit as done when its original is gone.
                return array_filter($units, static fn(array $members, int $original): bool => in_array($original, $ids, true), ARRAY_FILTER_USE_BOTH);
            }
        );

        return [
            'deleted' => $deleted,
            'skipped' => [],
            'next_after' => $result['next_after'],
        ];
    }

    /**
     * Checks the listed IDs and deletes the unused ones, with their WPML copies.
     *
     * @param array<int, int> $ids Originals or copies.
     */
    private static function deleteListed(array $ids): array
    {
        $units = MediaUsage::resolveUnits($ids);
        $unused = MediaUsage::findUnused(array_keys($units));

        $original_of = [];
        foreach ($units as $original => $members) {
            foreach ($members as $member) $original_of[$member] = $original;
        }

        $deleted = self::deleteUnits($unused);

        $skipped = [];
        foreach ($ids as $id) {
            if (!isset($original_of[$id])) {
                $skipped[] = ['attachment_id' => $id, 'reason' => \get_post_type($id) === 'attachment' ? 'not_onpage' : 'not_found'];
            } elseif (!isset($unused[$original_of[$id]])) {
                $skipped[] = ['attachment_id' => $id, 'reason' => 'in_use'];
            } elseif (!in_array($id, $deleted, true)) {
                $skipped[] = ['attachment_id' => $id, 'reason' => 'delete_failed'];
            }
        }

        return ['deleted' => $deleted, 'skipped' => $skipped, 'next_after' => null];
    }

    /**
     * Walks the On Page® attachments by ascending ID, collecting the unused units.
     *
     * @param callable(array<int, array<int, int>>): array<int, array<int, int>> $on_unused Receives
     *        each round's unused units and returns the ones to count (the GET counts them all, the
     *        DELETE those it deleted).
     * @return array{found: array<int, array<int, int>>, next_after: int|null} Units keyed by original ID.
     */
    private static function walkUnused(int $after, int $limit, array $filters, callable $on_unused): array
    {
        $started = microtime(true);
        $found = [];

        while (count($found) < $limit) {
            $batch = self::nextOnPageAttachments($after, self::SCAN_BATCH_SIZE, $filters);
            if ($batch === []) {
                return ['found' => $found, 'next_after' => null];
            }

            // Only the batch's own originals: a copy found through WPML is listed with its original.
            $unused = array_intersect_key(MediaUsage::findUnused($batch), array_flip($batch));

            // Stop inside the batch once the limit is reached, so the cursor resumes right after
            // the last unit returned and nothing is skipped.
            $room = $limit - count($found);
            if (count($unused) > $room) {
                $unused = array_slice($unused, 0, $room, true);
                $after = array_key_last($unused);
            } else {
                $after = end($batch);
            }

            foreach ($on_unused($unused) as $original => $members) $found[$original] = $members;

            if (microtime(true) - $started > self::TIME_BUDGET_SECONDS) break;
        }

        // Stopped by the limit or the time budget: say where to go on, unless nothing is left.
        $has_more = self::nextOnPageAttachments($after, 1, $filters) !== [];

        return ['found' => $found, 'next_after' => $has_more ? $after : null];
    }

    /**
     * IDs of the next attachments imported by On Page®, after `$after`, in ascending order.
     *
     * @return array<int, int>
     */
    private static function nextOnPageAttachments(int $after, int $count, array $filters): array
    {
        global $wpdb;

        $where = ["p.post_type = 'attachment'", 'p.ID > %d'];
        $args = [$after];

        if ($filters['post_id'] !== null) {
            $where[] = 'p.post_parent = %d';
            $args[] = $filters['post_id'];
        }

        if ($filters['mime_type'] !== null) {
            // Same rule as GET /media: a full type, or a main type alone (`image` matches `image/png`).
            if (str_contains($filters['mime_type'], '/')) {
                $where[] = 'p.post_mime_type = %s';
                $args[] = $filters['mime_type'];
            } else {
                $where[] = 'p.post_mime_type LIKE %s';
                $args[] = $wpdb->esc_like($filters['mime_type']) . '/%';
            }
        }

        $args[] = RemoteMedia::TOKEN_META;
        $args[] = RemoteMedia::SOURCE_URL_META;
        $args[] = $count;

        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p
             WHERE " . implode(' AND ', $where) . "
               AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key IN (%s, %s))
             ORDER BY p.ID LIMIT %d",
            ...$args
        ));

        if (!is_array($ids) || $wpdb->last_error !== '') {
            throw onpage_http_exception('Media :: Failed to list media', 500, 'request_failed');
        }

        return array_map('intval', $ids);
    }

    /**
     * Deletes units: the WPML copies first, then the original, so the shared file goes with the
     * last one (WPML keeps a file while another attachment still points to it). A member WordPress
     * refuses to delete, or whose deletion fails, is skipped.
     *
     * @param array<int, array<int, int>> $units Map original ID => member IDs.
     * @return array<int, int> The deleted IDs.
     */
    private static function deleteUnits(array $units): array
    {
        $deleted = [];
        foreach ($units as $original => $members) {
            $copies = array_values(array_diff($members, [$original]));
            foreach (array_merge($copies, [$original]) as $id) {
                // wp_delete_attachment() also deletes the file and every meta row, On Page® index included.
                try {
                    $is_deleted = (bool) \wp_delete_attachment($id, true);
                } catch (\Throwable $error) {
                    // Another plugin's hook failed, before or after the deletion.
                    error_log("On Page® media $id: " . $error->getMessage());
                    \clean_post_cache($id);
                    $is_deleted = \get_post($id) === null;
                }
                if ($is_deleted) $deleted[] = $id;
            }
        }

        return $deleted;
    }

    /**
     * A row of `GET /media/unused`: the original, with its WPML copies in `translations`.
     *
     * @param array<int, int> $members
     */
    private static function buildItem(int $attachment_id, array $members): array
    {
        $attachment = \get_post($attachment_id);
        $file = \get_attached_file($attachment_id);

        return [
            'attachment_id' => $attachment_id,
            'filename' => is_string($file) && $file !== '' ? \wp_basename($file) : '',
            'url' => \wp_get_attachment_url($attachment_id) ?: null,
            'mime_type' => $attachment instanceof \WP_Post ? $attachment->post_mime_type : null,
            'post_id' => $attachment instanceof \WP_Post ? (int) $attachment->post_parent : 0,
            'token' => Input::stringOrNull(\get_post_meta($attachment_id, RemoteMedia::TOKEN_META, true)),
            'source_url' => Input::stringOrNull(\get_post_meta($attachment_id, RemoteMedia::SOURCE_URL_META, true)),
            'translations' => array_values(array_diff($members, [$attachment_id])),
        ];
    }

    /** @return array{post_id: int|null, mime_type: string|null} */
    private static function readFilters(\WP_REST_Request $request): array
    {
        $post_id = null;
        $raw_post_id = Input::requestString($request, 'post_id');
        if ($raw_post_id !== null) {
            $post_id = $raw_post_id === '0' ? 0 : Input::positiveInt($raw_post_id);
            if ($post_id === null) {
                throw onpage_http_exception("Media :: Parameter 'post_id' must be a post ID (positive integer) or 0", 400, 'invalid_param');
            }
        }

        return [
            'post_id' => $post_id,
            'mime_type' => Input::requestString($request, 'mime_type'),
        ];
    }

    private static function readAfter(\WP_REST_Request $request): int
    {
        $raw = Input::requestString($request, 'after');
        if ($raw === null || $raw === '0') return 0;

        $after = Input::strictPositiveInt($raw);
        if ($after === null) {
            throw onpage_http_exception("Media :: Parameter 'after' must be an attachment ID (positive integer) or 0", 400, 'invalid_param');
        }

        return $after;
    }

    /**
     * The body of `DELETE /media/unused`: absent, `[]` or a JSON array of attachment IDs.
     *
     * @return array<int, int>
     */
    private static function readOptionalIdList(\WP_REST_Request $request): array
    {
        if (trim((string) $request->get_body()) === '') return [];

        $ids = [];
        foreach (Input::requireJsonList($request, 'Media') as $i => $value) {
            $id = Input::strictPositiveInt($value);
            if ($id === null) {
                throw onpage_http_exception("Media :: Element $i :: Attachment ID must be a positive integer", 400, 'invalid_param');
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }
}
