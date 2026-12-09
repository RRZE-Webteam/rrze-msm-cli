<?php

namespace RRZE\MultisiteManager\CLI\Import;

PHP_SAPI === 'cli' || exit;

/**
 * Finds content of the current website that corresponds to an item of an
 * export file. Used by the check before the import and by ImporterHooks
 * during the import, so that both come to the same result.
 *
 * Writes nothing: the checks use only data that WordPress keeps anyway.
 * Order of the checks (first match wins):
 *  - Attachments:
 *      file:       _wp_attached_file = year/month/file name of the source URL.
 *  - Other content:
 *      slug:       same slug (post_name) and post type.
 *  - All:
 *      title_date: same title, date and post type (the check of the
 *                  WordPress Importer itself, post_exists()).
 *
 * Items in the trash and auto drafts do not count as existing.
 *
 * Needs WordPress (current website = target website).
 */
class DuplicateFinder {
    /**
     * @var array{types: array<int, string>, file: array<string, int>,
     *     slug: array<string, array<string, int>>}|null
     */
    private ?array $index = null;

    /**
     * @param array $item Item as the WordPress Importer or WxrFile::items()
     *                    gives it (post_type, post_title, post_date,
     *                    post_name, guid, attachment_url).
     * @return array{id: int, by: string}|null Existing post and the check
     *                                         that found it.
     */
    public function find(array $item): ?array {
        $this->load();

        $type = (string)($item['post_type'] ?? '');
        if ($type === '') {
            return null;
        }

        if ($type === 'attachment') {
            $url = trim((string)($item['attachment_url'] ?? ''));
            if ($url === '') {
                $url = trim((string)($item['guid'] ?? ''));
            }
            foreach ($url !== '' ? self::uploadPaths($url) : [] as $path) {
                $id = $this->index['file'][$path] ?? 0;
                if ($id > 0) {
                    return ['id' => $id, 'by' => 'file'];
                }
            }
        } else {
            $slug = trim((string)($item['post_name'] ?? ''));
            $id = $slug !== '' ? ($this->index['slug'][$type][$slug] ?? 0) : 0;
            if ($id > 0) {
                return ['id' => $id, 'by' => 'slug'];
            }
        }

        $title = (string)($item['post_title'] ?? '');
        $date = (string)($item['post_date'] ?? '');
        if ($title !== '' && $date !== '') {
            if (!function_exists('post_exists')) {
                require_once ABSPATH . 'wp-admin/includes/post.php';
            }
            $id = (int)post_exists($title, '', $date, $type);
            if ($id > 0 && ($this->index['types'][$id] ?? '') === $type) {
                return ['id' => $id, 'by' => 'title_date'];
            }
        }

        return null;
    }

    /**
     * Paths below the uploads directory under which the importer stores the
     * file of a source URL: year/month/name, as it is and as WordPress
     * sanitizes it (sanitize_file_name of the decoded name).
     *
     * @return string[]
     */
    public static function uploadPaths(string $url): array {
        $path = (string)parse_url($url, PHP_URL_PATH);
        if ($path === '') {
            return [];
        }

        $name = basename($path);
        $folder = preg_match('#/(\d{4}/\d{2})/[^/]+$#', $path, $match) ? $match[1] . '/' : '';
        $paths = [$folder . $name];
        if (function_exists('sanitize_file_name')) {
            $paths[] = $folder . sanitize_file_name(rawurldecode($name));
        }

        return array_values(array_unique(array_filter($paths, static fn($p) => $p !== '' && $p !== '/')));
    }

    /**
     * Reads the lookup tables once: one query per kind instead of one per
     * item.
     */
    private function load(): void {
        if ($this->index !== null) {
            return;
        }

        global $wpdb;
        $index = ['types' => [], 'file' => [], 'slug' => []];

        $rows = $wpdb->get_results(
            "SELECT ID, post_type, post_name FROM {$wpdb->posts}"
            // Attachments have the status inherit; for other types inherit
            // means revision.
            . " WHERE (post_type = 'attachment' AND post_status <> 'trash')"
            . " OR (post_type <> 'attachment' AND post_status NOT IN ('trash', 'auto-draft', 'inherit'))",
            ARRAY_N
        );
        foreach ((array)$rows as [$id, $type, $slug]) {
            $id = (int)$id;
            $index['types'][$id] = (string)$type;
            if ($type !== 'attachment' && $slug !== '') {
                $index['slug'][$type][(string)$slug] ??= $id;
            }
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare("SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_wp_attached_file'),
            ARRAY_N
        );
        foreach ((array)$rows as [$postId, $value]) {
            $postId = (int)$postId;
            if (($index['types'][$postId] ?? '') === 'attachment' && $value !== '') {
                $index['file'][(string)$value] ??= $postId;
            }
        }

        $this->index = $index;
    }
}
