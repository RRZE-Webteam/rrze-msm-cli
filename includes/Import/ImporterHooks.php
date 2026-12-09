<?php

namespace RRZE\MultisiteManager\CLI\Import;

PHP_SAPI === 'cli' || exit;

/**
 * Hooks into the WordPress Importer (plugin wordpress-importer) during
 * "wp import". Loaded in the import subprocess by importer-hooks.php.
 *
 * - Media: an attachment that already exists (DuplicateFinder) is never
 *   downloaded again, whatever the mode. Its URLs in the content imported
 *   in this run are pointed to the existing file.
 * - Other content that already exists, by mode:
 *     skip    keep the existing item unchanged (no meta, terms, comments)
 *     replace update the existing item with the data of the export
 *     add     create it again as an additional item
 * - The decision comes once from msm-import (environment variable), never
 *   per item. Nothing extra is stored on the imported items.
 * - At the end a JSON report is written for msm-import.
 *
 * Hooks of the importer used (wordpress-importer 0.9.x): wp_import_existing_post,
 * wp_import_post_data_processed, wp_import_insert_post, wp_import_post_terms,
 * wp_import_post_comments, wp_import_post_meta, import_end. For counting new
 * attachments the core action add_attachment is used, because the importer
 * fires no action of its own after inserting an attachment.
 */
class ImporterHooks {
    public const MODES = ['skip', 'replace', 'add'];

    private string $mode;
    private string $reportFile;
    private DuplicateFinder $finder;

    /** @var array<int, array{id: int, by: string, action: string}> Source post ID => existing item. */
    private array $existing = [];

    /** @var array<int, true> Target post IDs inserted or replaced in this run. */
    private array $touched = [];

    /** @var array<string, string> Old URL (prefix) => URL of the existing file. */
    private array $remap = [];

    // Item being processed, for add_attachment.
    private ?array $current = null;

    private array $report = [
        'mode' => '',
        'media_reused' => [],
        'media_new' => 0,
        'skipped' => [],
        'replaced' => [],
        'added_again' => [],
        'new' => [],
        'urls_remapped' => 0,
    ];

    public function __construct(string $mode, string $reportFile) {
        $this->mode = in_array($mode, self::MODES, true) ? $mode : 'skip';
        $this->reportFile = $reportFile;
        $this->finder = new DuplicateFinder();
        $this->report['mode'] = $this->mode;
    }

    public function register(): void {
        add_filter('wp_import_existing_post', [$this, 'existingPost'], 10, 2);
        add_filter('wp_import_post_data_processed', [$this, 'postData'], 10, 2);
        add_action('wp_import_insert_post', [$this, 'postInserted'], 10, 4);
        add_action('add_attachment', [$this, 'attachmentInserted']);
        add_filter('wp_import_post_terms', [$this, 'terms'], 10, 3);
        add_filter('wp_import_post_comments', [$this, 'comments'], 10, 3);
        add_filter('wp_import_post_meta', [$this, 'meta'], 10, 3);
        add_action('import_end', [$this, 'end']);
    }

    /**
     * Filter wp_import_existing_post: decides whether the importer treats
     * the item as existing (returns its ID) or imports it (returns 0).
     *
     * @param int|string $postExists Result of the importer's own check.
     */
    public function existingPost($postExists, array $post): int {
        $this->current = null;
        $sourceId = (int)($post['post_id'] ?? 0);
        $type = (string)($post['post_type'] ?? '');
        $match = $this->finder->find($post);

        if ($match === null) {
            // Also when the importer's own check found an item in the trash:
            // import it again.
            return 0;
        }

        $title = (string)($post['post_title'] ?? '');
        if ($type === 'attachment') {
            $this->existing[$sourceId] = $match + ['action' => 'reuse'];
            $this->count('media_reused', $match['by']);
            $this->addRemap((string)($post['attachment_url'] ?? '') ?: (string)($post['guid'] ?? ''), $match['id']);
            $this->say(sprintf('Media "%s" exists as #%d (found by %s), reused, not downloaded again.', $title, $match['id'], $match['by']));
            return $match['id'];
        }

        switch ($this->mode) {
            case 'replace':
                $this->existing[$sourceId] = $match + ['action' => 'replace'];
                return 0;
            case 'add':
                $this->existing[$sourceId] = $match + ['action' => 'add'];
                $this->count('added_again', $type);
                $this->say(sprintf('%s "%s" exists as #%d (found by %s), created again (--duplicates=add).', $type, $title, $match['id'], $match['by']));
                return 0;
            default:
                $this->existing[$sourceId] = $match + ['action' => 'skip'];
                $this->count('skipped', $type);
                $this->say(sprintf('%s "%s" exists as #%d (found by %s), skipped.', $type, $title, $match['id'], $match['by']));
                return $match['id'];
        }
    }

    /**
     * Filter wp_import_post_data_processed: in mode replace the existing
     * post is updated instead of a new one created.
     */
    public function postData(array $postdata, array $post): array {
        $this->current = $post;
        $existing = $this->existing[(int)($post['post_id'] ?? 0)] ?? null;
        if ($existing !== null && $existing['action'] === 'replace') {
            $postdata['ID'] = $existing['id'];
            unset($postdata['import_id']);
        }

        return $postdata;
    }

    /**
     * Action wp_import_insert_post (not fired for attachments).
     */
    public function postInserted($postId, $originalId, $postdata, $post): void {
        $postId = (int)$postId;
        if ($postId <= 0) {
            return;
        }

        $type = (string)($post['post_type'] ?? '');
        $this->touched[$postId] = true;

        $existing = $this->existing[(int)$originalId] ?? null;
        if ($existing !== null && $existing['action'] === 'replace') {
            $this->count('replaced', $type);
            $this->say(sprintf('%s "%s" exists as #%d (found by %s), replaced.', $type, (string)($post['post_title'] ?? ''), $postId, $existing['by']));
        } elseif ($existing === null) {
            $this->count('new', $type);
        }
    }

    /**
     * Action add_attachment (core): counts attachments the importer has just
     * downloaded.
     */
    public function attachmentInserted($postId): void {
        $post = $this->current;
        if ($post === null || ($post['post_type'] ?? '') !== 'attachment') {
            return;
        }
        $this->current = null;
        $this->report['media_new']++;
    }

    /**
     * Filter wp_import_post_terms. Replace: the importer sets the terms
     * without appending, the export's terms replace the old ones.
     */
    public function terms($terms, $postId, $post) {
        return $this->isKept($post) ? [] : $terms;
    }

    /**
     * Filter wp_import_post_comments. Replace: comments that already exist
     * on this post are not created a second time.
     */
    public function comments($comments, $postId, $post) {
        if ($this->isKept($post)) {
            return [];
        }
        if (!$this->isReplaced($post) || !is_array($comments)) {
            return $comments;
        }

        return array_values(array_filter($comments, static function ($comment) use ($postId) {
            $found = comment_exists((string)($comment['comment_author'] ?? ''), (string)($comment['comment_date'] ?? ''));
            return (int)$found !== (int)$postId;
        }));
    }

    /**
     * Filter wp_import_post_meta. The importer adds meta with
     * add_post_meta(); for a replaced post the old values of the same keys
     * are removed first, so that they are not doubled.
     */
    public function meta($meta, $postId, $post) {
        if ($this->isKept($post) || !is_array($meta)) {
            return $this->isKept($post) ? [] : $meta;
        }

        if ($this->isReplaced($post)) {
            foreach (array_unique(array_map(static fn($entry) => (string)($entry['key'] ?? ''), $meta)) as $key) {
                if ($key !== '') {
                    delete_post_meta((int)$postId, $key);
                }
            }
        }

        return $meta;
    }

    /**
     * Action import_end: points URLs of reused media in the content of this
     * run to the existing files and writes the report.
     */
    public function end(): void {
        $this->applyRemap();

        if ($this->reportFile !== '') {
            @file_put_contents($this->reportFile, wp_json_encode($this->report));
        }
    }

    /**
     * Remembers the URL replacements for a reused attachment: the file
     * itself and its size variants (name-300x200.jpg), like the importer
     * does for downloaded files. Also with JSON-escaped slashes (block
     * attributes).
     */
    private function addRemap(string $oldUrl, int $attachmentId): void {
        $newUrl = (string)wp_get_attachment_url($attachmentId);
        if ($oldUrl === '' || $newUrl === '' || $oldUrl === $newUrl) {
            return;
        }

        $pairs = [$oldUrl => $newUrl];
        $old = pathinfo((string)parse_url($oldUrl, PHP_URL_PATH));
        $new = pathinfo((string)parse_url($newUrl, PHP_URL_PATH));
        if (!empty($old['filename']) && !empty($new['filename'])) {
            // Size variants are named after the original without "-scaled".
            $oldStub = substr($oldUrl, 0, strrpos($oldUrl, '/') + 1) . preg_replace('/-scaled$/', '', $old['filename']) . '-';
            $newStub = substr($newUrl, 0, strrpos($newUrl, '/') + 1) . preg_replace('/-scaled$/', '', $new['filename']) . '-';
            $pairs[$oldStub] = $newStub;
        }

        foreach ($pairs as $from => $to) {
            $this->remap[$from] = $to;
            $this->remap[str_replace('/', '\\/', $from)] = str_replace('/', '\\/', $to);
        }
    }

    private function applyRemap(): void {
        if ($this->remap === [] || $this->touched === []) {
            return;
        }

        global $wpdb;
        // Longest first, so that a stub does not change a full URL that has
        // its own entry.
        uksort($this->remap, static fn($a, $b) => strlen($b) <=> strlen($a));
        $ids = array_keys($this->touched);
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            foreach ($this->remap as $from => $to) {
                $changed = $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE ID IN ($in) AND post_content LIKE %s",
                    $from,
                    $to,
                    '%' . $wpdb->esc_like($from) . '%'
                ));
                $this->report['urls_remapped'] += (int)$changed;
            }
        }
        foreach ($ids as $id) {
            clean_post_cache($id);
        }
        $this->say(sprintf('URLs of reused media pointed to the existing files in %d content changes.', $this->report['urls_remapped']));
    }

    private function isKept($post): bool {
        $action = $this->existing[(int)($post['post_id'] ?? 0)]['action'] ?? '';
        return $action === 'skip' || $action === 'reuse';
    }

    private function isReplaced($post): bool {
        return ($this->existing[(int)($post['post_id'] ?? 0)]['action'] ?? '') === 'replace';
    }

    private function count(string $section, string $key): void {
        $this->report[$section][$key] = ($this->report[$section][$key] ?? 0) + 1;
    }

    /**
     * Detail line in the importer output; msm-import writes it to the log
     * file only.
     */
    private function say(string $message): void {
        \WP_CLI::log('msm-import: ' . $message);
    }
}
