<?php

/**
 * Plugin Name:       RRZE Multisite Manager CLI
 * Plugin URI:        https://github.com/RRZE-Webteam/rrze-msm-cli
 * Description:       Console and cron tools for the RRZE Multisite Manager: WP-CLI commands and scripts that run on the WordPress multisite server.
 * Version:           1.0.1
 * Requires at least: 6.9.4
 * Requires PHP:      8.3
 * Author:            RRZE-Webteam
 * Author URI:        https://www.wp.rrze.fau.de
 * License:           GNU General Public License v3
 * License URI:       http://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       rrze-msm-cli
 * Domain Path:       /languages
 *
 * The header fields are maintained by scripts/build-version.js from
 * package.json; do not edit them by hand.
 *
 * WP-CLI entry point of rrze-msm-cli. Not a WordPress plugin: the header
 * only carries the metadata. WP-CLI loads this file with --require, usually
 * through the launcher bin/msm-cli:
 *
 *     bin/msm-cli msm-import --help
 *     wp --require=/path/to/rrze-msm-cli/msm-cli.php msm-import --help
 */

namespace RRZE\MultisiteManager\CLI;

// Called directly ("php msm-cli.php"): this file does nothing on its own.
// Point to the launcher instead of ending silently.
if (PHP_SAPI === 'cli' && !defined('WP_CLI') && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    fwrite(STDERR, sprintf(
        'This file is loaded by WP-CLI and does nothing on its own. Use the launcher: %s/bin/msm-cli --help' . PHP_EOL,
        __DIR__
    ));
    exit(1);
}

// Return instead of exit: if WordPress ever loads this file as a plugin, it
// must not end the web request.
if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || !class_exists('WP_CLI')) {
    return;
}

require_once __DIR__ . '/includes/autoload.php';

// Translations from languages/rrze-msm-cli-<locale>.mo, if present.
\WP_CLI::add_hook('after_wp_load', static function (): void {
    $file = __DIR__ . '/' . Config::LANGUAGES_DIR . '/' . Config::TEXTDOMAIN . '-' . determine_locale() . '.mo';
    if (is_readable($file)) {
        load_textdomain(Config::TEXTDOMAIN, $file);
    }
});

// Commands. scripts/build-readme.js reads these lines for readme.txt.
\WP_CLI::add_command('msm-import', Command\ImportCommand::class);
\WP_CLI::add_command('msm-status', Command\StatusCommand::class);
