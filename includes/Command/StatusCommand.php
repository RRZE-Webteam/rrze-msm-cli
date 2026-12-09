<?php

namespace RRZE\MultisiteManager\CLI\Command;

PHP_SAPI === 'cli' || exit;

use RRZE\MultisiteManager\CLI\Config;
use RRZE\MultisiteManager\CLI\Support\Lock;
use RRZE\MultisiteManager\CLI\Support\SystemUser;
use WP_CLI;

/**
 * WP-CLI command "wp msm-status". The documentation for WP-CLI is in __invoke().
 *
 * Read-only: it starts no metric runs, writes no options and sends no
 * requests to other servers.
 */
class StatusCommand {
    // Plugin of the RRZE Multisite Manager, found by its text domain, so
    // that another folder name also works.
    private const MSM_TEXTDOMAIN = 'rrze-multisite-manager';
    private const MSM_URL = 'https://github.com/RRZE-Webteam/rrze-multisite-manager';
    // Class of the Multisite Manager that reads its current metric snapshots.
    private const MSM_HISTORY_STORE = '\\RRZE\\MultisiteManager\\Metrics\\DashboardMetricsHistoryStore';
    // Network options of the Multisite Manager (see its doc/runtime-state.md).
    private const MSM_SCHEDULING_OPTION = 'rrze_msm_dashboard_metrics_scheduling_enabled';
    private const MSM_BATCH_STATE_OPTION = 'rrze_msm_dashboard_metrics_batch_state';
    private const MSM_BATCH_OFFSET_OPTION = 'rrze_msm_dashboard_metrics_batch_offset';
    private const MSM_BATCH_TOTAL_OPTION = 'rrze_msm_dashboard_metrics_batch_total';

    private Config $config;

    /**
     * Sections in output order: key => ['title' => string, 'rows' => [key => ['label', 'value', 'text']]].
     */
    private array $sections = [];

    /**
     * Notes and recommendations: ['level' => 'warning'|'notice', 'message' => string].
     */
    private array $notes = [];

    public function __construct() {
        try {
            $this->config = new Config();
        } catch (\RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /**
     * Shows the most important data of the WordPress installation.
     *
     * Shows WordPress, server, network and database data, the status of the
     * RRZE Multisite Manager with its latest metrics, and the status of
     * rrze-msm-cli (configuration, running imports). If the Multisite
     * Manager is missing or not network-activated, a recommendation follows.
     *
     * Read-only: the command starts no metric run and changes nothing. The
     * metrics of the Multisite Manager are the ones of its last completed
     * run.
     *
     * ## OPTIONS
     *
     * [--format=<format>]
     * : Output format.
     * ---
     * default: text
     * options:
     *   - text
     *   - json
     * ---
     *
     * ## EXAMPLES
     *
     *     # Overview
     *     $ wp msm-status
     *
     *     # For monitoring scripts
     *     $ wp msm-status --format=json
     */
    public function __invoke(array $args, array $assocArgs): void {
        $format = (string)($assocArgs['format'] ?? 'text');
        if (!in_array($format, ['text', 'json'], true)) {
            WP_CLI::error(__('--format must be text or json.', 'rrze-msm-cli'));
        }

        $this->collectWordPress();
        $this->collectNetwork();
        $this->collectServer();
        $this->collectDatabase();
        $this->collectMultisiteManager();
        $this->collectCli();

        if ($format === 'json') {
            $this->printJson();
        } else {
            $this->printText();
        }
    }

    // -----------------------------------------------------------------------
    // WordPress, network, server, database
    // -----------------------------------------------------------------------

    private function collectWordPress(): void {
        global $wp_version, $wp_db_version;

        $this->section('wordpress', __('WordPress', 'rrze-msm-cli'));
        $this->row('wordpress', 'version', __('Version', 'rrze-msm-cli'), (string)$wp_version);
        $this->row('wordpress', 'db_version', __('Database version', 'rrze-msm-cli'), (string)$wp_db_version);
        $this->row('wordpress', 'path', __('Directory', 'rrze-msm-cli'), untrailingslashit(ABSPATH));
        $this->row('wordpress', 'content_dir', __('Content directory', 'rrze-msm-cli'), WP_CONTENT_DIR);
        $this->row('wordpress', 'environment', __('Environment type', 'rrze-msm-cli'), wp_get_environment_type());
        $this->row('wordpress', 'locale', __('Language', 'rrze-msm-cli'), get_locale());
        $this->row('wordpress', 'debug', 'WP_DEBUG', defined('WP_DEBUG') && WP_DEBUG);
        $this->row('wordpress', 'cron_disabled', 'DISABLE_WP_CRON', defined('DISABLE_WP_CRON') && DISABLE_WP_CRON);
        $this->row('wordpress', 'external_object_cache', __('External object cache', 'rrze-msm-cli'), wp_using_ext_object_cache());
        $this->row('wordpress', 'memory_limit', 'WP_MEMORY_LIMIT', defined('WP_MEMORY_LIMIT') ? (string)WP_MEMORY_LIMIT : '');

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $this->row('wordpress', 'plugins_installed', __('Installed plugins', 'rrze-msm-cli'), count(get_plugins()));
        $this->row('wordpress', 'mu_plugins', __('Must-use plugins', 'rrze-msm-cli'), count(get_mu_plugins()));
        $this->row('wordpress', 'themes_installed', __('Installed themes', 'rrze-msm-cli'), count(wp_get_themes()));
    }

    private function collectNetwork(): void {
        $this->section('network', __('Network', 'rrze-msm-cli'));

        if (!is_multisite()) {
            $this->row('network', 'multisite', __('Multisite', 'rrze-msm-cli'), false);
            $this->note('warning', __('This WordPress installation is not a multisite. The commands of rrze-msm-cli need a multisite.', 'rrze-msm-cli'));
            return;
        }

        $network = get_network();
        $this->row('network', 'multisite', __('Multisite', 'rrze-msm-cli'), true);
        $this->row('network', 'name', __('Name', 'rrze-msm-cli'), $network ? (string)$network->site_name : '');
        $this->row('network', 'main_site_url', __('Main website', 'rrze-msm-cli'), network_home_url());
        $this->row('network', 'subdomain_install', __('Subdomain installation', 'rrze-msm-cli'), is_subdomain_install());
        $this->row('network', 'networks', __('Networks', 'rrze-msm-cli'), (int)get_networks(['count' => true]));

        $networkId = get_current_network_id();
        $count = static fn(array $query): int => (int)get_sites(array_merge(['count' => true, 'network_id' => $networkId], $query));
        $this->row('network', 'sites_total', __('Websites', 'rrze-msm-cli'), $count([]));
        $this->row('network', 'sites_archived', __('Archived websites', 'rrze-msm-cli'), $count(['archived' => 1]));
        $this->row('network', 'sites_spam', __('Websites marked as spam', 'rrze-msm-cli'), $count(['spam' => 1]));
        $this->row('network', 'sites_deleted', __('Deactivated websites', 'rrze-msm-cli'), $count(['deleted' => 1]));
        $this->row('network', 'users', __('Users', 'rrze-msm-cli'), (int)get_user_count());
        $this->row('network', 'plugins_network_active', __('Network-activated plugins', 'rrze-msm-cli'), count((array)get_site_option('active_sitewide_plugins', [])));
    }

    private function collectServer(): void {
        $this->section('server', __('Server', 'rrze-msm-cli'));
        $this->row('server', 'hostname', __('Host name', 'rrze-msm-cli'), (string)gethostname());
        $this->row('server', 'php_version', __('PHP version', 'rrze-msm-cli'), PHP_VERSION);
        $this->row('server', 'php_memory_limit', 'memory_limit', (string)ini_get('memory_limit'));
        $this->row('server', 'process_user', __('Running as', 'rrze-msm-cli'), sprintf('%s:%s', SystemUser::current() ?? '?', SystemUser::currentGroup() ?? '?'));

        $uploads = wp_upload_dir(null, false);
        $basedir = (string)($uploads['basedir'] ?? '');
        $this->row('server', 'uploads_dir', __('Uploads directory', 'rrze-msm-cli'), $basedir);
        if ($basedir !== '' && is_dir($basedir)) {
            $this->row('server', 'uploads_owner', __('Owner of the uploads directory', 'rrze-msm-cli'), sprintf('%s:%s', SystemUser::ownerOf($basedir) ?? '?', SystemUser::groupOf($basedir) ?? '?'));
            $total = @disk_total_space($basedir);
            $free = @disk_free_space($basedir);
            if ($total !== false && $free !== false && $total > 0) {
                $this->row(
                    'server',
                    'uploads_volume_free_bytes',
                    __('Free space on the uploads volume', 'rrze-msm-cli'),
                    (int)$free,
                    sprintf(
                        /* translators: 1: free space, 2: volume size, 3: percentage */
                        __('%1$s of %2$s (%3$s %%)', 'rrze-msm-cli'),
                        size_format($free, 1),
                        size_format($total, 1),
                        number_format_i18n($free / $total * 100, 1)
                    )
                );
                $this->row('server', 'uploads_volume_total_bytes', __('Size of the uploads volume', 'rrze-msm-cli'), (int)$total, size_format($total, 1), false);
                if ($free / $total < 0.1) {
                    $this->note('warning', __('Less than 10 % free space on the uploads volume.', 'rrze-msm-cli'));
                }
            }
        }
    }

    private function collectDatabase(): void {
        global $wpdb;

        $this->section('database', __('Database', 'rrze-msm-cli'));
        $this->row('database', 'server', __('Server version', 'rrze-msm-cli'), (string)$wpdb->db_server_info());
        $this->row('database', 'host', __('Host', 'rrze-msm-cli'), defined('DB_HOST') ? (string)DB_HOST : '');
        $this->row('database', 'name', __('Name', 'rrze-msm-cli'), defined('DB_NAME') ? (string)DB_NAME : '');
        $this->row('database', 'prefix', __('Table prefix', 'rrze-msm-cli'), (string)$wpdb->base_prefix);
        $this->row('database', 'charset', __('Character set', 'rrze-msm-cli'), (string)$wpdb->charset);

        // Size of all tables of this installation (base prefix), from the
        // table status; no table is read.
        $size = $wpdb->get_var($wpdb->prepare(
            'SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE %s',
            $wpdb->esc_like($wpdb->base_prefix) . '%'
        ));
        if (is_numeric($size)) {
            $this->row('database', 'size_bytes', __('Size of the tables', 'rrze-msm-cli'), (int)$size, size_format((int)$size, 1));
        }
    }

    // -----------------------------------------------------------------------
    // RRZE Multisite Manager
    // -----------------------------------------------------------------------

    private function collectMultisiteManager(): void {
        $this->section('multisite_manager', __('RRZE Multisite Manager', 'rrze-msm-cli'));

        [$file, $data] = $this->findMultisiteManager();
        if ($file === null) {
            $this->row('multisite_manager', 'status', __('Status', 'rrze-msm-cli'), 'not_installed', __('not installed', 'rrze-msm-cli'));
            $this->note('notice', sprintf(
                /* translators: %s: URL of the plugin */
                __('The RRZE Multisite Manager is not installed. It is recommended for managing the multisite and provides further metrics here. Install it and activate it network-wide: %s', 'rrze-msm-cli'),
                self::MSM_URL
            ));
            return;
        }

        $networkActive = is_multisite() && is_plugin_active_for_network($file);
        $active = $networkActive || is_plugin_active($file);
        $status = $networkActive ? 'network_active' : ($active ? 'active_main_site' : 'inactive');
        $statusText = [
            'network_active' => __('network-activated', 'rrze-msm-cli'),
            'active_main_site' => __('active on the main website only', 'rrze-msm-cli'),
            'inactive' => __('installed, not active', 'rrze-msm-cli'),
        ][$status];

        $this->row('multisite_manager', 'status', __('Status', 'rrze-msm-cli'), $status, $statusText);
        $this->row('multisite_manager', 'version', __('Version', 'rrze-msm-cli'), (string)($data['Version'] ?? ''));
        $this->row('multisite_manager', 'plugin', __('Plugin file', 'rrze-msm-cli'), $file);

        if (!$networkActive) {
            $this->note('notice', sprintf(
                /* translators: %s: WP-CLI command */
                __('The RRZE Multisite Manager is installed but not activated network-wide. It is a network plugin; activate it with: %s', 'rrze-msm-cli'),
                'wp plugin activate ' . dirname($file) . ' --network'
            ));
            return;
        }

        $this->collectMultisiteManagerMetrics();
    }

    /**
     * @return array{0: ?string, 1: array} Plugin file relative to the plugin directory and its header data.
     */
    private function findMultisiteManager(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        foreach (get_plugins() as $file => $data) {
            if (($data['TextDomain'] ?? '') === self::MSM_TEXTDOMAIN) {
                return [$file, $data];
            }
        }

        return [null, []];
    }

    /**
     * Metrics of the last completed run of the Multisite Manager, read with
     * its own class from its central metrics table.
     */
    private function collectMultisiteManagerMetrics(): void {
        $section = 'multisite_manager';

        $scheduling = (bool)get_site_option(self::MSM_SCHEDULING_OPTION, false);
        $this->row($section, 'metrics_scheduling', __('Scheduled metric runs', 'rrze-msm-cli'), $scheduling);
        if (!$scheduling) {
            $this->note('notice', __('Scheduled metric runs of the Multisite Manager are disabled; its metrics are not updated.', 'rrze-msm-cli'));
        }

        $state = get_site_option(self::MSM_BATCH_STATE_OPTION, []);
        if (is_array($state) && (string)($state['run_id'] ?? '') !== '') {
            $offset = (int)get_site_option(self::MSM_BATCH_OFFSET_OPTION, 0);
            $total = (int)get_site_option(self::MSM_BATCH_TOTAL_OPTION, 0);
            $phase = (string)($state['phase'] ?? '');
            $this->row($section, 'metrics_run', __('Metric run', 'rrze-msm-cli'), [
                'running' => true,
                'phase' => $phase,
                'offset' => $offset,
                'total' => $total,
            ], sprintf(
                /* translators: 1: processed websites, 2: total websites, 3: phase */
                __('running: %1$d of %2$d websites%3$s', 'rrze-msm-cli'),
                $offset,
                $total,
                $phase === '' ? '' : sprintf(' (%s)', $phase)
            ));
        } else {
            $this->row($section, 'metrics_run', __('Metric run', 'rrze-msm-cli'), ['running' => false], __('not running', 'rrze-msm-cli'));
        }

        $class = self::MSM_HISTORY_STORE;
        if (!class_exists($class)) {
            $this->note('warning', __('The metrics of the Multisite Manager could not be read: its classes are not loaded (WP-CLI started with --skip-plugins?), or its version is too old or too new.', 'rrze-msm-cli'));
            return;
        }

        try {
            $snapshots = (new $class())->getCurrentSnapshots();
        } catch (\Throwable $e) {
            $this->note('warning', sprintf(
                /* translators: %s: error message */
                __('The metrics of the Multisite Manager could not be read: %s', 'rrze-msm-cli'),
                $e->getMessage()
            ));
            return;
        }

        if ($snapshots === []) {
            $this->row($section, 'metrics_recorded_at', __('Last metric run', 'rrze-msm-cli'), null, __('none yet', 'rrze-msm-cli'));
            $this->note('notice', __('The Multisite Manager has no completed metric run yet.', 'rrze-msm-cli'));
            return;
        }

        $summary = $snapshots[0] ?? [];
        unset($snapshots[0]);

        $recordedAt = (int)($summary['recorded_at'] ?? 0);
        if ($recordedAt === 0 && $snapshots !== []) {
            $recordedAt = max(array_map(static fn(array $row): int => (int)($row['recorded_at'] ?? 0), $snapshots));
        }
        $this->row(
            $section,
            'metrics_recorded_at',
            __('Last metric run', 'rrze-msm-cli'),
            $recordedAt > 0 ? gmdate('c', $recordedAt) : null,
            $recordedAt > 0 ? sprintf(
                /* translators: 1: date and time, 2: time span like "3 hours" */
                __('%1$s (%2$s ago)', 'rrze-msm-cli'),
                wp_date(get_option('date_format') . ' ' . get_option('time_format'), $recordedAt),
                human_time_diff($recordedAt)
            ) : __('unknown', 'rrze-msm-cli')
        );
        if ($recordedAt > 0 && time() - $recordedAt > 2 * DAY_IN_SECONDS) {
            $this->note('warning', __('The last metric run of the Multisite Manager is older than two days. Check WP-Cron and the Monitoring page of the Multisite Manager.', 'rrze-msm-cli'));
        }

        if ($summary !== []) {
            $statusCounts = [
                'websites_total' => __('Websites (metrics)', 'rrze-msm-cli'),
                'websites_active' => __('active', 'rrze-msm-cli'),
                'websites_archived' => __('archived', 'rrze-msm-cli'),
                'websites_blocked' => __('blocked', 'rrze-msm-cli'),
                'websites_deleted' => __('deleted', 'rrze-msm-cli'),
            ];
            $parts = [];
            $values = [];
            foreach ($statusCounts as $key => $label) {
                $values[$key] = (int)($summary[$key] ?? 0);
                if ($key !== 'websites_total') {
                    $parts[] = sprintf('%s %s', number_format_i18n($values[$key]), $label);
                }
            }
            $this->row($section, 'websites', __('Websites (metrics)', 'rrze-msm-cli'), $values, sprintf(
                '%s (%s)',
                number_format_i18n($values['websites_total']),
                implode(', ', $parts)
            ));
        }

        $counts = [
            'post_count' => __('Posts', 'rrze-msm-cli'),
            'page_count' => __('Pages', 'rrze-msm-cli'),
            'media_count' => __('Media files', 'rrze-msm-cli'),
        ];
        foreach ($counts as $key => $label) {
            $sum = array_sum(array_map(static fn(array $row): int => (int)($row[$key] ?? 0), $snapshots));
            $this->row($section, $key, $label, $sum, number_format_i18n($sum));
        }

        $bytes = [
            'space_used_bytes' => __('Storage used by websites', 'rrze-msm-cli'),
            'media_bytes' => __('Measured media storage', 'rrze-msm-cli'),
            'database_bytes' => __('Website database tables', 'rrze-msm-cli'),
        ];
        foreach ($bytes as $key => $label) {
            $known = array_filter($snapshots, static fn(array $row): bool => isset($row[$key]) && $row[$key] !== null && $row[$key] !== '');
            if ($known === []) {
                continue;
            }
            $sum = array_sum(array_map(static fn(array $row): int => (int)$row[$key], $known));
            $missing = count($snapshots) - count($known);
            $text = size_format($sum, 1);
            if ($missing > 0) {
                $text = sprintf(
                    /* translators: 1: size, 2: number of websites without a value */
                    _n('at least %1$s (%2$d website without value)', 'at least %1$s (%2$d websites without value)', $missing, 'rrze-msm-cli'),
                    $text,
                    $missing
                );
            }
            $this->row($section, $key, $label, ['bytes' => $sum, 'websites_without_value' => $missing], $text);
        }

        // The five websites with the most storage used.
        $withSpace = array_filter($snapshots, static fn(array $row): bool => isset($row['space_used_bytes']) && $row['space_used_bytes'] !== null);
        uasort($withSpace, static fn(array $a, array $b): int => (int)$b['space_used_bytes'] <=> (int)$a['space_used_bytes']);
        $top = [];
        foreach (array_slice($withSpace, 0, 5, true) as $blogId => $row) {
            $top[] = [
                'site_id' => (int)$blogId,
                'url' => untrailingslashit((string)get_home_url((int)$blogId)),
                'space_used_bytes' => (int)$row['space_used_bytes'],
            ];
        }
        if ($top !== []) {
            $this->row($section, 'largest_websites', __('Largest websites', 'rrze-msm-cli'), $top, implode("\n", array_map(
                static fn(array $site): string => sprintf('%s  %s (ID %d)', size_format($site['space_used_bytes'], 1), $site['url'], $site['site_id']),
                $top
            )));
        }
    }

    // -----------------------------------------------------------------------
    // rrze-msm-cli
    // -----------------------------------------------------------------------

    private function collectCli(): void {
        $this->section('msm_cli', 'rrze-msm-cli');
        $this->row('msm_cli', 'version', __('Version', 'rrze-msm-cli'), Config::VERSION);
        $this->row(
            'msm_cli',
            'config_file',
            __('Configuration file', 'rrze-msm-cli'),
            $this->config->getConfigFile(),
            $this->config->isFileLoaded() ? $this->config->getConfigFile() : sprintf(
                /* translators: %s: path of the configuration file */
                __('%s (missing, defaults used)', 'rrze-msm-cli'),
                $this->config->getConfigFile()
            )
        );
        $this->row('msm_cli', 'system_account', __('Configured system user and group', 'rrze-msm-cli'), sprintf('%s:%s', $this->config->getSystemUser(), $this->config->getSystemGroup()));

        $imports = [];
        foreach (glob($this->config->getLockDir() . '/*.lock') ?: [] as $file) {
            $lock = new Lock(dirname($file), basename($file, '.lock'));
            $info = $lock->readInfo() ?? [];
            $imports[] = [
                'lock_file' => $file,
                'site_id' => isset($info['site_id']) ? (int)$info['site_id'] : null,
                'site_url' => (string)($info['site_url'] ?? ''),
                'pid' => isset($info['pid']) ? (int)$info['pid'] : null,
                'started' => (string)($info['started'] ?? ''),
                'running' => $this->isProcessRunning($info),
            ];
        }

        $running = array_values(array_filter($imports, static fn(array $import): bool => $import['running'] === true));
        $lines = array_map(static fn(array $import): string => sprintf(
            '%s (PID %s, %s)%s',
            $import['site_url'] !== '' ? $import['site_url'] : basename($import['lock_file']),
            $import['pid'] ?? '?',
            $import['started'],
            $import['running'] === false ? ' – ' . __('left over, process ended', 'rrze-msm-cli') : ($import['running'] === null ? ' – ' . __('on another host or unknown', 'rrze-msm-cli') : '')
        ), $imports);

        $this->row('msm_cli', 'imports', __('Running imports', 'rrze-msm-cli'), $imports, $imports === []
            ? __('none', 'rrze-msm-cli')
            : sprintf('%d%s', count($running), "\n" . implode("\n", $lines)));
    }

    /**
     * True if the process of a lock still runs, false if it ended, null if
     * unknown (other host, no PID, no posix).
     */
    private function isProcessRunning(array $info): ?bool {
        $pid = (int)($info['pid'] ?? 0);
        if ($pid <= 0 || ($info['host'] ?? '') !== gethostname() || !function_exists('posix_kill')) {
            return null;
        }

        if (posix_kill($pid, 0)) {
            return true;
        }

        // EPERM: the process exists but belongs to another user.
        return posix_get_last_error() === 1;
    }

    // -----------------------------------------------------------------------
    // Output
    // -----------------------------------------------------------------------

    private function section(string $key, string $title): void {
        $this->sections[$key] = ['title' => $title, 'rows' => []];
    }

    /**
     * @param mixed       $value Raw value for JSON.
     * @param string|null $text  Text for the text output; derived from the value if null.
     * @param bool        $show  False: only in JSON.
     */
    private function row(string $section, string $key, string $label, mixed $value, ?string $text = null, bool $show = true): void {
        if ($text === null) {
            $text = match (true) {
                is_bool($value) => $value ? __('yes', 'rrze-msm-cli') : __('no', 'rrze-msm-cli'),
                is_int($value) => number_format_i18n($value),
                default => (string)$value,
            };
        }

        $this->sections[$section]['rows'][$key] = ['label' => $label, 'value' => $value, 'text' => $text, 'show' => $show];
    }

    private function note(string $level, string $message): void {
        $this->notes[] = ['level' => $level, 'message' => $message];
    }

    private function printText(): void {
        $width = 0;
        foreach ($this->sections as $section) {
            foreach ($section['rows'] as $row) {
                $width = max($width, mb_strlen($row['label']));
            }
        }

        foreach ($this->sections as $section) {
            WP_CLI::log(WP_CLI::colorize('%B' . $section['title'] . '%n'));
            foreach ($section['rows'] as $row) {
                if (!$row['show']) {
                    continue;
                }
                $text = $row['text'] === '' ? '–' : $row['text'];
                $lines = explode("\n", $text);
                $first = array_shift($lines);
                WP_CLI::log(sprintf('  %s%s  %s', $row['label'], str_repeat(' ', $width - mb_strlen($row['label'])), $first));
                foreach ($lines as $line) {
                    WP_CLI::log(sprintf('  %s  %s', str_repeat(' ', $width), $line));
                }
            }
            WP_CLI::log('');
        }

        foreach ($this->notes as $note) {
            if ($note['level'] === 'warning') {
                WP_CLI::warning($note['message']);
            } else {
                WP_CLI::log(WP_CLI::colorize('%Y' . __('Note:', 'rrze-msm-cli') . '%n ') . $note['message']);
            }
        }
    }

    private function printJson(): void {
        $data = [];
        foreach ($this->sections as $key => $section) {
            foreach ($section['rows'] as $rowKey => $row) {
                $data[$key][$rowKey] = $row['value'];
            }
        }
        $data['notes'] = $this->notes;

        WP_CLI::line((string)wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
