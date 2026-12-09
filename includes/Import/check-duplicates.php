<?php

/**
 * Run by msm-import before the import, in a subprocess on the target
 * website:
 *
 *   wp eval-file includes/Import/check-duplicates.php <file> --url=<target>
 *
 * Counts the items of the export that already exist on the target website
 * (DuplicateFinder) and prints the result as JSON on the last line.
 * Changes nothing.
 */

namespace RRZE\MultisiteManager\CLI\Import;

PHP_SAPI === 'cli' || exit;

if (!class_exists('WP_CLI') || !function_exists('add_filter')) {
    return;
}

require_once dirname(__DIR__) . '/autoload.php';

/** @var array $args Arguments of eval-file. */
$file = (string)($args[0] ?? '');
if ($file === '') {
    \WP_CLI::error('Missing export file.');
}

$finder = new DuplicateFinder();
$result = ['checked' => 0, 'content' => [], 'media' => 0, 'media_by' => [], 'content_by' => [], 'examples' => []];

foreach ((new WxrFile($file))->items() as $item) {
    // Items the importer does not process as posts.
    if ($item['post_type'] === '' || $item['post_type'] === 'nav_menu_item' || $item['status'] === 'auto-draft') {
        continue;
    }
    $result['checked']++;

    $match = $finder->find($item);
    if ($match === null) {
        continue;
    }

    if ($item['post_type'] === 'attachment') {
        $result['media']++;
        $result['media_by'][$match['by']] = ($result['media_by'][$match['by']] ?? 0) + 1;
        continue;
    }

    $result['content'][$item['post_type']] = ($result['content'][$item['post_type']] ?? 0) + 1;
    $result['content_by'][$match['by']] = ($result['content_by'][$match['by']] ?? 0) + 1;
    if (count($result['examples']) < 5) {
        $result['examples'][] = [
            'type' => $item['post_type'],
            'title' => mb_substr($item['post_title'], 0, 60),
            'id' => $match['id'],
            'by' => $match['by'],
        ];
    }
}

echo PHP_EOL, wp_json_encode($result), PHP_EOL;
