<?php

/**
 * Loaded with --require in the subprocess "wp import" that msm-import
 * starts. Registers ImporterHooks once WordPress is loaded. Settings come
 * from environment variables set by msm-import (once for the whole run):
 *
 *   MSM_CLI_DUPLICATES     skip | replace | add (default skip)
 *   MSM_CLI_IMPORT_REPORT  path of the JSON report written at the end
 */

namespace RRZE\MultisiteManager\CLI\Import;

PHP_SAPI === 'cli' || exit;

if (!class_exists('WP_CLI')) {
    return;
}

require_once dirname(__DIR__) . '/autoload.php';

\WP_CLI::add_hook('after_wp_load', static function (): void {
    (new ImporterHooks(
        (string)getenv('MSM_CLI_DUPLICATES') ?: 'skip',
        (string)getenv('MSM_CLI_IMPORT_REPORT')
    ))->register();
});
