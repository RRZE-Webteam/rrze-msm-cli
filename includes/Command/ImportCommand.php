<?php

namespace RRZE\MultisiteManager\CLI\Command;

PHP_SAPI === 'cli' || exit;

use RRZE\MultisiteManager\CLI\Config;
use RRZE\MultisiteManager\CLI\Import\ImporterHooks;
use RRZE\MultisiteManager\CLI\Import\WxrFile;
use RRZE\MultisiteManager\CLI\Log;
use RRZE\MultisiteManager\CLI\Support\Lock;
use RRZE\MultisiteManager\CLI\Support\SystemUser;
use RRZE\MultisiteManager\CLI\WpLog;
use WP_CLI;
use WP_CLI\Utils;

/**
 * WP-CLI command "wp msm-import". The documentation for WP-CLI is in __invoke().
 */
class ImportCommand {
    private Config $config;
    private ?Log $log = null;
    private ?WpLog $wpLog = null;
    private ?Lock $lock = null;
    private array $assocArgs = [];
    // Results of the run for the final log entry.
    private array $result = [];
    // Copy of the export file without control characters, removed at the end.
    private ?string $cleanFile = null;

    public function __destruct() {
        $this->removeCleanFile();
    }

    public function __construct() {
        try {
            $this->config = new Config();
        } catch (\RuntimeException $e) {
            WP_CLI::error($e->getMessage());
        }
    }

    /**
     * Imports a WordPress export file (WXR) into an existing website of the multisite.
     *
     * Steps: check the target website and the export file, show a summary,
     * import with the WordPress Importer (attachments are downloaded from the
     * source website), replace the old URL with the URL of the target website
     * (only in the tables of the target website, with dry run and confirmation)
     * and create missing image sizes.
     *
     * ## OPTIONS
     *
     * [<file>]
     * : WordPress export file (WXR/XML).
     *
     * [--site=<site>]
     * : Target website: site ID or URL. The website must already exist.
     *
     * [--old-url=<url>]
     * : URL of the source website. After the import it is replaced with the URL of the target website.
     *
     * [--authors=<authors>]
     * : Assignment of authors: create, skip or path to a mapping CSV file.
     * ---
     * default: create
     * ---
     *
     * [--duplicates=<mode>]
     * : What to do with content that already exists on the target website (e.g. from an earlier import): skip, replace or add. Without this option the command asks if it finds such content; without a terminal it skips. Media files already in the media library are always reused and never downloaded again.
     * ---
     * options:
     *   - skip
     *   - replace
     *   - add
     * ---
     *
     * [--search=<term>]
     * : List websites whose domain or path contains the term, then exit.
     *
     * [--skip-url-rewrite]
     * : Do not replace the old URL after the import.
     *
     * [--skip-regenerate]
     * : Do not create missing image sizes after the import.
     *
     * [--strip-control-chars]
     * : If the export file contains control characters that are not allowed in XML (e.g. from pasted terminal output), import a cleaned copy without asking. The original file stays unchanged.
     *
     * [--ignore-owner]
     * : Run even if the process user or group differs from the owner of the uploads directory. Only needed when the command is called with wp directly instead of through bin/msm-cli.
     *
     * [--yes]
     * : Answer all questions with yes (for runs without a terminal).
     *
     * ## EXAMPLES
     *
     *     # Find the target website
     *     $ wp msm-import --search=institut
     *
     *     # Import into website 42
     *     $ wp msm-import /tmp/export.xml --site=42 --old-url=https://alt.example.org/unterseite
     *
     *     # Import by URL without questions
     *     $ wp msm-import /tmp/export.xml --site=https://www.example.org/neu --old-url=https://alt.example.org --yes
     */
    public function __invoke(array $args, array $assocArgs): void {
        $this->assocArgs = $assocArgs;

        if (!is_multisite()) {
            WP_CLI::error(__('This WordPress installation is not a multisite.', 'rrze-msm-cli'));
        }

        if (isset($assocArgs['search'])) {
            $this->searchSites((string)$assocArgs['search']);
            return;
        }

        $file = (string)($args[0] ?? '');
        $target = (string)($assocArgs['site'] ?? '');
        $oldUrl = rtrim((string)($assocArgs['old-url'] ?? ''), '/');
        $authors = (string)($assocArgs['authors'] ?? Config::IMPORT_DEFAULT_AUTHORS);

        if ($file === '' || $target === '' || $oldUrl === '') {
            WP_CLI::error(__('Missing arguments. Required: <file> --site=<id|url> --old-url=<url>. See: wp help msm-import', 'rrze-msm-cli'));
        }
        if (isset($assocArgs['duplicates']) && !in_array($assocArgs['duplicates'], ImporterHooks::MODES, true)) {
            WP_CLI::error(__('--duplicates must be skip, replace or add.', 'rrze-msm-cli'));
        }
        if (!in_array($authors, ['create', 'skip'], true) && !is_readable($authors)) {
            WP_CLI::error(sprintf(
                /* translators: %s: value of --authors */
                __('--authors must be create, skip or a readable mapping file: %s', 'rrze-msm-cli'),
                $authors
            ));
        }

        $this->checkProcessOwner();

        $file = realpath($file) ?: $file;
        $startedAt = microtime(true);

        $site = $this->checkTargetSite($target);
        $this->startWpLog($site, $file, $oldUrl);
        $this->acquireLock($site, $file, $oldUrl);

        $importFile = $this->prepareExportFile($file);
        $wxr = $this->checkExportFile($importFile, $file);
        $findings = $this->summarize($site, $wxr, $oldUrl, $authors);
        $duplicates = $this->chooseDuplicateMode($site, $importFile, $wxr);

        if (!$this->confirm(__('Continue?', 'rrze-msm-cli'), true)) {
            WP_CLI::log(__('Cancelled. Nothing was imported.', 'rrze-msm-cli'));
            $this->wpLog->info('Import cancelled before start');
            $this->lock->release();
            $this->removeCleanFile();
            return;
        }

        try {
            $this->log = new Log($this->config->getLogDir(), 'msm-import-site' . $site->blog_id);
        } catch (\RuntimeException $e) {
            $this->fail($e->getMessage() . ' ' . $this->permissionHint(), 'Log file could not be created', ['message' => $e->getMessage()]);
        }
        $this->log->write(sprintf('msm-import %s --site=%d --old-url=%s --authors=%s', $file, $site->blog_id, $oldUrl, $authors));
        $this->wpLog->addContext(['log_file' => $this->log->getFile()]);
        if (isset($this->result['control_characters_removed'])) {
            $this->log->write(sprintf(
                'Control characters removed: %d (%s), first lines: %s; imported copy: %s',
                $this->result['control_characters_removed'],
                implode(', ', array_map(static fn($name, $count) => $name . ' x' . $count, array_keys($this->result['control_characters']), $this->result['control_characters'])),
                implode(', ', $this->result['control_character_lines']),
                $importFile
            ));
        }

        $startContext = [
            'authors' => $authors,
            'duplicates' => $duplicates,
            'items' => $wxr['items'],
            'post_types' => $wxr['post_types'],
            'source_url' => $wxr['base_blog_url'],
        ];
        if ($findings !== []) {
            $this->wpLog->warning('Import started with warnings', $startContext + ['warnings' => $findings]);
        } else {
            $this->wpLog->notice('Import started', $startContext);
        }

        $this->runImport($site, $importFile, $authors, $duplicates);
        $this->removeCleanFile();

        if (!Utils\get_flag_value($assocArgs, 'skip-url-rewrite', false)) {
            $this->rewriteUrls($site, $oldUrl);
        } else {
            $this->result['url_rewrite'] = 'skipped (--skip-url-rewrite)';
        }
        if (!Utils\get_flag_value($assocArgs, 'skip-regenerate', false)) {
            $this->regenerateImages($site, $wxr);
        } else {
            $this->result['image_sizes'] = 'skipped (--skip-regenerate)';
        }

        $this->result['duration_seconds'] = (int)round(microtime(true) - $startedAt);
        if (($this->result['failed_items'] ?? 0) > 0 || ($this->result['image_sizes'] ?? '') === 'errors') {
            $this->wpLog->warning('Import completed with problems', $this->result);
        } else {
            $this->wpLog->notice('Import completed', $this->result);
        }

        $this->lock->release();

        WP_CLI::success(sprintf(
            /* translators: %s: path of the log file */
            __('Done. Log file: %s', 'rrze-msm-cli'),
            $this->log->getFile()
        ));
    }

    // ---------------------------------------------------------------------
    // Lock
    // ---------------------------------------------------------------------

    /**
     * Locks the import into this website. Imports into other websites can
     * run at the same time. The lock is released at the end, on cancel,
     * and by the operating system if the process ends unexpectedly.
     */
    private function acquireLock(\WP_Site $site, string $file, string $oldUrl): void {
        $this->lock = new Lock($this->config->getLockDir(), 'msm-import-site' . (int)$site->blog_id);

        try {
            $acquired = $this->lock->acquire([
                'command' => 'msm-import',
                'site_id' => (int)$site->blog_id,
                'site_url' => $this->siteHomeUrl($site),
                'file' => $file,
                'old_url' => $oldUrl,
                'pid' => getmypid(),
                'host' => (string)gethostname(),
                'system_user' => $this->systemUser(),
                'started' => date('c'),
                'run_id' => $this->wpLog->getContext()['run_id'] ?? '',
            ]);
        } catch (\RuntimeException $e) {
            $this->fail($e->getMessage() . ' ' . $this->permissionHint(), 'Lock file could not be created', ['message' => $e->getMessage()]);
        }

        if ($acquired) {
            WP_CLI::debug('Lock acquired: ' . $this->lock->getFile(), 'msm-import');
            return;
        }

        $holder = $this->lock->readInfo() ?? [];
        $this->wpLog->warning('Import blocked: another import into this website is running', [
            'lock_file' => $this->lock->getFile(),
            'holder' => $holder,
        ]);

        WP_CLI::error(sprintf(
            /* translators: 1: site ID, 2: process ID, 3: start time, 4: system user, 5: export file, 6: lock file */
            __('Another import into website %1$d is running (PID %2$s, started %3$s by %4$s, file %5$s). Lock file: %6$s', 'rrze-msm-cli'),
            (int)$site->blog_id,
            (string)($holder['pid'] ?? '?'),
            (string)($holder['started'] ?? '?'),
            (string)($holder['system_user'] ?? '?'),
            (string)($holder['file'] ?? '?'),
            $this->lock->getFile()
        ));
    }

    // ---------------------------------------------------------------------
    // Target website
    // ---------------------------------------------------------------------

    private function searchSites(string $term): void {
        $term = trim($term);
        if ($term === '') {
            WP_CLI::error(__('--search needs a search term.', 'rrze-msm-cli'));
        }

        $sites = get_sites([
            'search' => $term,
            'search_columns' => ['domain', 'path'],
            'number' => Config::SITE_SEARCH_LIMIT + 1,
            'orderby' => 'domain',
        ]);

        if ($sites === []) {
            WP_CLI::log(sprintf(
                /* translators: %s: search term */
                __('No website found for "%s".', 'rrze-msm-cli'),
                $term
            ));
            return;
        }

        $more = count($sites) > Config::SITE_SEARCH_LIMIT;
        $sites = array_slice($sites, 0, Config::SITE_SEARCH_LIMIT);

        $items = array_map(fn(\WP_Site $site): array => [
            'blog_id' => $site->blog_id,
            'url' => $site->domain . $site->path,
            'blogname' => (string)get_blog_option((int)$site->blog_id, 'blogname'),
            'status' => $this->siteFlags($site) ?: 'ok',
        ], $sites);

        Utils\format_items('table', $items, ['blog_id', 'url', 'blogname', 'status']);

        if ($more) {
            WP_CLI::warning(sprintf(
                /* translators: %d: maximum number of results */
                __('Only the first %d results are shown. Please refine the search.', 'rrze-msm-cli'),
                Config::SITE_SEARCH_LIMIT
            ));
        }
    }

    private function checkTargetSite(string $target): \WP_Site {
        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Target website', 'rrze-msm-cli') . ' ==%n'));

        $site = $this->resolveSite($target);
        if ($site === null) {
            WP_CLI::error(sprintf(
                /* translators: %s: site ID or URL */
                __('The target website "%s" does not exist in this multisite. Search with: wp msm-import --search=<term>', 'rrze-msm-cli'),
                $target
            ));
        }

        $flags = $this->siteFlags($site);
        $blogId = (int)$site->blog_id;

        WP_CLI::log(sprintf('   %-12s %d', __('Site ID:', 'rrze-msm-cli'), $blogId));
        WP_CLI::log(sprintf('   %-12s %s', __('URL:', 'rrze-msm-cli'), $this->siteHomeUrl($site)));
        WP_CLI::log(sprintf('   %-12s %s', __('Title:', 'rrze-msm-cli'), (string)get_blog_option($blogId, 'blogname')));
        WP_CLI::log(sprintf('   %-12s %s', __('Email:', 'rrze-msm-cli'), (string)get_blog_option($blogId, 'admin_email')));

        if ($flags !== '') {
            WP_CLI::warning(sprintf(
                /* translators: %s: list of flags such as archived, deleted, spam */
                __('The target website is marked as: %s', 'rrze-msm-cli'),
                $flags
            ));
        }

        return $site;
    }

    /**
     * Finds a website by ID or by exact domain and path. Unlike
     * get_site_by_path() this never falls back to a parent website.
     */
    private function resolveSite(string $target): ?\WP_Site {
        $target = trim($target);

        if (ctype_digit($target)) {
            $site = get_site((int)$target);
            return $site instanceof \WP_Site ? $site : null;
        }

        [$domain, $path] = $this->splitUrl($target);
        if ($domain === '') {
            return null;
        }

        $sites = get_sites([
            'domain' => $domain,
            'path' => $path,
            'number' => 1,
        ]);

        return $sites[0] ?? null;
    }

    /**
     * @return array{0: string, 1: string} Domain in lower case and path with
     *                                     leading and trailing slash.
     */
    private function splitUrl(string $url): array {
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) {
            $url = 'https://' . $url;
        }

        $parts = wp_parse_url($url);
        $domain = strtolower((string)($parts['host'] ?? ''));
        $path = trim((string)($parts['path'] ?? ''), '/');

        return [$domain, $path === '' ? '/' : '/' . $path . '/'];
    }

    private function siteFlags(\WP_Site $site): string {
        $flags = [];
        foreach (['archived', 'deleted', 'spam'] as $flag) {
            if ((int)$site->$flag === 1) {
                $flags[] = $flag;
            }
        }

        return implode(', ', $flags);
    }

    private function siteHomeUrl(\WP_Site $site): string {
        return rtrim(get_home_url((int)$site->blog_id), '/');
    }

    /**
     * Value for --url of WP-CLI subprocesses.
     */
    private function siteCliUrl(\WP_Site $site): string {
        return $site->domain . $site->path;
    }

    // ---------------------------------------------------------------------
    // Export file
    // ---------------------------------------------------------------------

    /**
     * Looks for control characters that are not allowed in XML. If there
     * are some, imports a cleaned copy after confirmation (or with
     * --strip-control-chars); the original file stays unchanged.
     *
     * @return string File to import: the original or the cleaned copy.
     */
    private function prepareExportFile(string $file): string {
        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Export file', 'rrze-msm-cli') . ' ==%n'));

        if (!is_file($file) || !is_readable($file)) {
            // analyze() reports it.
            return $file;
        }

        $wxr = new WxrFile($file);
        try {
            $found = $wxr->findControlCharacters();
        } catch (\RuntimeException $e) {
            $this->fail($this->wxrErrorMessage($e, $file), 'Export file not readable', ['message' => $e->getMessage()]);
        }
        if ($found['count'] === 0) {
            return $file;
        }

        $characters = implode(', ', array_map(
            static fn(string $name, int $count): string => sprintf('%s × %d', $name, $count),
            array_keys($found['characters']),
            $found['characters']
        ));
        WP_CLI::warning(sprintf(
            /* translators: 1: number of characters, 2: characters with counts, 3: line numbers */
            _n(
                'The export file contains %1$d control character that is not allowed in XML (%2$s), in line %3$s. It comes from the content (e.g. pasted terminal output) and is invisible on the website; WordPress exports it unchanged.',
                'The export file contains %1$d control characters that are not allowed in XML (%2$s), in lines %3$s. They come from the content (e.g. pasted terminal output) and are invisible on the website; WordPress exports them unchanged.',
                $found['count'],
                'rrze-msm-cli'
            ),
            $found['count'],
            $characters,
            implode(', ', $found['lines']) . ($found['line_count'] > count($found['lines']) ? ' ' . __('and more', 'rrze-msm-cli') : '')
        ));

        if (!Utils\get_flag_value($this->assocArgs, 'strip-control-chars', false)
            && !$this->confirm(__('Import a cleaned copy without these characters? The original file stays unchanged.', 'rrze-msm-cli'), true)) {
            $this->fail(
                sprintf(
                    /* translators: 1: option, 2: command */
                    __('The export file is not valid XML. Import a cleaned copy with %1$s, or clean the file yourself, e.g.: %2$s', 'rrze-msm-cli'),
                    '--strip-control-chars',
                    sprintf("perl -pe 's/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]//g' %s > clean.xml", escapeshellarg($file))
                ),
                'Export file contains control characters; cleaning declined',
                ['control_characters' => $found['count']]
            );
        }

        $target = sprintf('%s/msm-import-%s-%d.xml', rtrim(sys_get_temp_dir(), '/'), pathinfo($file, PATHINFO_FILENAME), getmypid());
        try {
            $removed = $wxr->writeWithoutControlCharacters($target);
        } catch (\RuntimeException $e) {
            $this->fail(
                sprintf(
                    /* translators: 1: error message, 2: temporary directory */
                    __('The cleaned copy could not be created: %1$s Check the free space in %2$s.', 'rrze-msm-cli'),
                    $e->getMessage(),
                    sys_get_temp_dir()
                ),
                'Cleaned copy of the export file could not be created',
                ['message' => $e->getMessage()]
            );
        }
        $this->cleanFile = $target;

        $this->result['control_characters_removed'] = $removed;
        $this->result['control_characters'] = $found['characters'];
        $this->result['control_character_lines'] = $found['lines'];
        $this->wpLog->notice('Control characters removed from the export file', [
            'removed' => $removed,
            'characters' => $found['characters'],
            'lines' => $found['lines'],
            'clean_copy' => $target,
        ]);

        WP_CLI::log(sprintf(
            /* translators: 1: number of removed characters, 2: path of the copy */
            _n(
                '%1$d control character removed. Importing the cleaned copy %2$s (deleted afterwards).',
                '%1$d control characters removed. Importing the cleaned copy %2$s (deleted afterwards).',
                $removed,
                'rrze-msm-cli'
            ),
            $removed,
            $target
        ));

        return $target;
    }

    /**
     * @param string $file     File to analyze (original or cleaned copy).
     * @param string $original Original file, for messages.
     */
    private function checkExportFile(string $file, string $original): array {
        try {
            $wxr = (new WxrFile($file))->analyze();
        } catch (\RuntimeException $e) {
            $this->fail($this->wxrErrorMessage($e, $original), 'Export file invalid', ['message' => $e->getMessage()]);
        }

        WP_CLI::log(sprintf(
            /* translators: 1: number of items, 2: WXR version */
            __('Valid WordPress export with %1$d items (WXR %2$s).', 'rrze-msm-cli'),
            $wxr['items'],
            $wxr['wxr_version']
        ));

        return $wxr;
    }

    private function wxrErrorMessage(\RuntimeException $e, string $file): string {
        switch ($e->getCode()) {
            case WxrFile::ERROR_NOT_READABLE:
                /* translators: %s: file path */
                return sprintf(__('The file %s does not exist or is not readable.', 'rrze-msm-cli'), $file);
            case WxrFile::ERROR_EMPTY:
                /* translators: %s: file path */
                return sprintf(__('The file %s is empty.', 'rrze-msm-cli'), $file);
            case WxrFile::ERROR_MALFORMED:
                /* translators: 1: file path, 2: parser message */
                return sprintf(__('The file %1$s is not well-formed XML: %2$s', 'rrze-msm-cli'), $file, $e->getMessage());
            case WxrFile::ERROR_NOT_WXR:
                return __('The file is XML but not a WordPress export (WXR).', 'rrze-msm-cli');
            case WxrFile::ERROR_NO_ITEMS:
                return __('The export file contains no items.', 'rrze-msm-cli');
            case WxrFile::ERROR_NO_XMLREADER:
                return __('The PHP extension xmlreader is missing.', 'rrze-msm-cli');
        }

        return $e->getMessage();
    }

    /**
     * Shows the summary before the import.
     *
     * @return array Findings for the log entry (English keys, empty if none).
     */
    private function summarize(\WP_Site $site, array $wxr, string $oldUrl, string $authors): array {
        $findings = [];
        $flags = $this->siteFlags($site);
        if ($flags !== '') {
            $findings['target_site_flags'] = $flags;
        }

        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Content of the export file', 'rrze-msm-cli') . ' ==%n'));

        if ($wxr['base_blog_url'] !== '') {
            WP_CLI::log(sprintf(
                /* translators: %s: URL */
                __('Source according to the export: %s', 'rrze-msm-cli'),
                $wxr['base_blog_url']
            ));
            if ($this->normalizeUrl($wxr['base_blog_url']) !== $this->normalizeUrl($oldUrl)) {
                $findings['old_url_differs_from_export'] = $wxr['base_blog_url'];
                WP_CLI::warning(sprintf(
                    /* translators: %s: URL given with --old-url */
                    __('The old URL (%s) does not match the source in the export.', 'rrze-msm-cli'),
                    $oldUrl
                ));
            }
        }

        $registered = $this->registeredPostTypes($site);
        $missing = 0;

        WP_CLI::log('');
        WP_CLI::log(__('Content types:', 'rrze-msm-cli'));
        foreach ($wxr['post_types'] as $type => $count) {
            $line = sprintf('   %6d  %s', $count, $type);
            if ($registered !== null && !in_array($type, $registered, true)) {
                $line .= WP_CLI::colorize('  %Y<- ' . __('not registered on the target website', 'rrze-msm-cli') . '%n');
                $missing++;
                $findings['post_types_not_registered'][] = $type;
            }
            WP_CLI::log($line);
        }

        if ($registered === null) {
            $findings['post_types_not_checked'] = true;
            WP_CLI::warning(__('The content types of the target website could not be determined.', 'rrze-msm-cli'));
        }
        if (!isset($wxr['post_types']['attachment'])) {
            $findings['no_attachments'] = true;
            WP_CLI::warning(__('The export contains no attachments. No images will be transferred.', 'rrze-msm-cli'));
        }
        if ($missing > 0) {
            WP_CLI::warning(sprintf(
                /* translators: %d: number of content types */
                _n(
                    '%d content type is not registered on the target website and will NOT be imported.',
                    '%d content types are not registered on the target website and will NOT be imported.',
                    $missing,
                    'rrze-msm-cli'
                ),
                $missing
            ));
        }

        WP_CLI::log('');
        WP_CLI::log(__('Note: Please check that all plugins active and in use on the source website are also active on the target website, so that their custom post types can be imported.', 'rrze-msm-cli'));
        WP_CLI::log('');
        WP_CLI::log(sprintf(
            /* translators: %s: plugin slug */
            __('If not active, the plugin %s will be activated on the target website.', 'rrze-msm-cli'),
            Config::IMPORTER_PLUGIN
        ));
        /* translators: %s: value of --authors */
        WP_CLI::log(sprintf(__('Author assignment: --authors=%s', 'rrze-msm-cli'), $authors));
        if (!Utils\get_flag_value($this->assocArgs, 'skip-url-rewrite', false)) {
            WP_CLI::log(sprintf(
                /* translators: 1: old URL, 2: new URL */
                __('After the import: replace %1$s with %2$s (with dry run and confirmation)', 'rrze-msm-cli'),
                $oldUrl,
                $this->siteHomeUrl($site)
            ));
        }

        return $findings;
    }

    /**
     * Post types registered on the target website. Runs in a subprocess with
     * --url, because plugins activated only on the target website are not
     * loaded in this process.
     *
     * @return string[]|null Null if the list could not be determined.
     */
    private function registeredPostTypes(\WP_Site $site): ?array {
        $result = $this->wp(Utils\esc_cmd(
            'post-type list --field=name --format=json --url=%s',
            $this->siteCliUrl($site)
        ));
        if ($result->return_code !== 0) {
            return null;
        }

        $types = json_decode($result->stdout, true);

        return is_array($types) ? array_map('strval', $types) : null;
    }

    // ---------------------------------------------------------------------
    // Import
    // ---------------------------------------------------------------------

    private function ensureImporter(\WP_Site $site): void {
        $plugin = Config::IMPORTER_PLUGIN;
        $url = $this->siteCliUrl($site);

        if ($this->wp(Utils\esc_cmd('plugin is-installed %s', $plugin))->return_code !== 0) {
            /* translators: %s: plugin slug */
            WP_CLI::log(sprintf(__('Installing the plugin %s ...', 'rrze-msm-cli'), $plugin));
            $this->wpOrFail(Utils\esc_cmd('plugin install %s', $plugin));
            $this->wpLog->notice('Importer plugin installed', ['plugin' => $plugin]);
        }

        if ($this->wp(Utils\esc_cmd('plugin is-active %s --url=%s', $plugin, $url))->return_code !== 0) {
            /* translators: %s: plugin slug */
            WP_CLI::log(sprintf(__('Activating the plugin %s on the target website ...', 'rrze-msm-cli'), $plugin));
            $this->wpOrFail(Utils\esc_cmd('plugin activate %s --url=%s', $plugin, $url));
            $this->wpLog->notice('Importer plugin activated on the target website', ['plugin' => $plugin]);
        }
    }

    // ---------------------------------------------------------------------
    // Existing content
    // ---------------------------------------------------------------------

    /**
     * Checks which items of the export already exist on the target website
     * and asks once what to do with existing content (not media: existing
     * media files are always reused).
     *
     * @return string skip | replace | add
     */
    private function chooseDuplicateMode(\WP_Site $site, string $file, array $wxr): string {
        $option = isset($this->assocArgs['duplicates']) ? (string)$this->assocArgs['duplicates'] : null;

        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Existing content on the target website', 'rrze-msm-cli') . ' ==%n'));

        $check = $this->checkDuplicates($site, $file);
        if ($check === null) {
            WP_CLI::warning(__('The check for existing content failed. Existing items are recognized during the import.', 'rrze-msm-cli'));
            $mode = $option ?? 'skip';
            /* translators: %s: skip, replace or add */
            WP_CLI::log(sprintf(__('Existing content: %s', 'rrze-msm-cli'), $mode));
            return $mode;
        }

        $this->result['existing_media'] = $check['media'];
        $this->result['existing_content'] = $check['content'];

        if ($check['media'] > 0) {
            WP_CLI::log(sprintf(
                /* translators: 1: number of media files, 2: how they were found */
                _n(
                    '%1$d media file is already in the media library (%2$s). It is reused and not downloaded again.',
                    '%1$d media files are already in the media library (%2$s). They are reused and not downloaded again.',
                    $check['media'],
                    'rrze-msm-cli'
                ),
                $check['media'],
                $this->describeMatches($check['media_by'])
            ));
        }

        $total = array_sum($check['content']);
        if ($total === 0) {
            WP_CLI::log($check['media'] > 0
                ? __('No other content of the export exists on the target website.', 'rrze-msm-cli')
                : __('No content of the export exists on the target website.', 'rrze-msm-cli'));
            return $option ?? 'skip';
        }

        $types = [];
        foreach ($check['content'] as $type => $count) {
            $types[] = $count . ' ' . $type;
        }
        WP_CLI::log(sprintf(
            /* translators: 1: number of items, 2: list like "12 page, 3 post", 3: how they were found */
            _n(
                '%1$d item of the export already exists on the target website: %2$s (%3$s).',
                '%1$d items of the export already exist on the target website: %2$s (%3$s).',
                $total,
                'rrze-msm-cli'
            ),
            $total,
            implode(', ', $types),
            $this->describeMatches($check['content_by'])
        ));
        foreach ($check['examples'] as $example) {
            WP_CLI::log(sprintf('   %s "%s" -> #%d', $example['type'], $example['title'], $example['id']));
        }
        if ($total > count($check['examples'])) {
            WP_CLI::log('   ...');
        }

        if ($option !== null) {
            /* translators: %s: skip, replace or add */
            WP_CLI::log(sprintf(__('Existing content: %s (--duplicates)', 'rrze-msm-cli'), $option));
            return $option;
        }

        $choices = [
            's' => ['skip', __('skip: keep the existing items unchanged', 'rrze-msm-cli')],
            'r' => ['replace', __('replace: overwrite them with the export (title, content, terms, fields)', 'rrze-msm-cli')],
            'a' => ['add', __('add: create them again as additional items', 'rrze-msm-cli')],
        ];
        $mode = $this->choose(__('What should happen with the existing items?', 'rrze-msm-cli'), $choices, 's');
        /* translators: %s: skip, replace or add */
        WP_CLI::log(sprintf(__('Existing content: %s', 'rrze-msm-cli'), $mode));

        return $mode;
    }

    /**
     * Runs includes/Import/check-duplicates.php on the target website.
     *
     * @return array{content: array<string, int>, content_by: array<string, int>, media: int,
     *     media_by: array<string, int>, examples: array}|null
     */
    private function checkDuplicates(\WP_Site $site, string $file): ?array {
        $script = dirname(__DIR__) . '/Import/check-duplicates.php';
        $result = $this->wp(Utils\esc_cmd('eval-file %s %s --url=%s', $script, $file, $this->siteCliUrl($site)));
        if ($result->return_code !== 0) {
            $this->wpLog->warning('Check for existing content failed', ['stderr' => mb_substr((string)$result->stderr, 0, 500)]);
            return null;
        }

        // Plugins may print notices before the JSON; use the last line.
        $lines = array_filter(array_map('trim', explode("\n", (string)$result->stdout)));
        $data = json_decode((string)end($lines), true);
        if (!is_array($data) || !isset($data['content'], $data['media'])) {
            return null;
        }

        return [
            'content' => (array)$data['content'],
            'content_by' => (array)($data['content_by'] ?? []),
            'media' => (int)$data['media'],
            'media_by' => (array)($data['media_by'] ?? []),
            'examples' => (array)($data['examples'] ?? []),
        ];
    }

    /**
     * "found by slug 10, title and date 3"
     *
     * @param array<string, int> $by Check => count.
     */
    private function describeMatches(array $by): string {
        $names = [
            'file' => __('file name', 'rrze-msm-cli'),
            'slug' => __('slug', 'rrze-msm-cli'),
            'title_date' => __('title and date', 'rrze-msm-cli'),
        ];
        $parts = [];
        foreach ($by as $key => $count) {
            $parts[] = ($names[$key] ?? $key) . ' ' . (int)$count;
        }

        /* translators: %s: list like "slug 10, title and date 3" */
        return sprintf(__('found by %s', 'rrze-msm-cli'), implode(', ', $parts));
    }

    /**
     * Shows the result of ImporterHooks (JSON report of the subprocess).
     */
    private function reportDuplicates(string $reportFile): void {
        $data = is_file($reportFile) ? json_decode((string)file_get_contents($reportFile), true) : null;
        @unlink($reportFile);
        if (!is_array($data)) {
            WP_CLI::warning(__('No report about existing content from the import.', 'rrze-msm-cli'));
            return;
        }

        $sum = static fn($value): int => is_array($value) ? (int)array_sum($value) : 0;
        $this->result['media_reused'] = $sum($data['media_reused'] ?? []);
        $this->result['media_new'] = (int)($data['media_new'] ?? 0);
        $this->result['content_skipped'] = $sum($data['skipped'] ?? []);
        $this->result['content_replaced'] = $sum($data['replaced'] ?? []);
        $this->result['content_added_again'] = $sum($data['added_again'] ?? []);
        $this->result['content_new'] = $sum($data['new'] ?? []);

        WP_CLI::log(sprintf(
            /* translators: 1: new media files, 2: reused media files */
            __('Media: %1$d downloaded, %2$d already in the media library and reused.', 'rrze-msm-cli'),
            $this->result['media_new'],
            $this->result['media_reused']
        ));
        WP_CLI::log(sprintf(
            /* translators: 1: new, 2: skipped, 3: replaced, 4: created again */
            __('Content: %1$d new, %2$d existing skipped, %3$d existing replaced, %4$d existing created again.', 'rrze-msm-cli'),
            $this->result['content_new'],
            $this->result['content_skipped'],
            $this->result['content_replaced'],
            $this->result['content_added_again']
        ));
        if ((int)($data['urls_remapped'] ?? 0) > 0) {
            $this->result['urls_remapped'] = (int)$data['urls_remapped'];
            WP_CLI::log(sprintf(
                /* translators: %d: number of changes */
                _n(
                    'Links to reused media files point to the existing files (%d change).',
                    'Links to reused media files point to the existing files (%d changes).',
                    $this->result['urls_remapped'],
                    'rrze-msm-cli'
                ),
                $this->result['urls_remapped']
            ));
        }
    }

    private function runImport(\WP_Site $site, string $file, string $authors, string $duplicates): void {
        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Import', 'rrze-msm-cli') . ' ==%n'));

        $this->ensureImporter($site);

        WP_CLI::log(sprintf(
            /* translators: %s: path of the log file */
            __('Details of every item go to the log file: %s', 'rrze-msm-cli'),
            $this->log->getFile()
        ));
        WP_CLI::log('');

        // Settings for ImporterHooks in the subprocess (importer-hooks.php).
        $reportFile = sys_get_temp_dir() . '/msm-import-report-' . getmypid() . '.json';
        @unlink($reportFile);
        putenv('MSM_CLI_DUPLICATES=' . $duplicates);
        putenv('MSM_CLI_IMPORT_REPORT=' . $reportFile);

        try {
            [$exitCode, $stats] = $this->streamWp([
                'import',
                $file,
                '--url=' . $this->siteCliUrl($site),
                '--authors=' . $authors,
                '--skip=image_resize',
                '--require=' . dirname(__DIR__) . '/Import/importer-hooks.php',
            ]);
        } finally {
            putenv('MSM_CLI_DUPLICATES');
            putenv('MSM_CLI_IMPORT_REPORT');
        }

        if ($exitCode !== 0) {
            $this->fail(
                sprintf(
                    /* translators: %s: path of the log file */
                    __('The import was aborted with an error. Details in %s', 'rrze-msm-cli'),
                    $this->log->getFile()
                ),
                'Import aborted with an error',
                ['exit_code' => $exitCode, 'failed_items' => $stats['failed']]
            );
        }

        $failed = $stats['failed'];
        $this->result['failed_items'] = $failed;
        $this->result['php_messages'] = $stats['php_messages'];

        WP_CLI::log('');
        $this->reportDuplicates($reportFile);
        if ($stats['php_messages'] > 0) {
            WP_CLI::log(sprintf(
                /* translators: 1: number of messages, 2: path of the log file */
                _n(
                    '%1$d PHP notice of plugins or WordPress during the import, see %2$s.',
                    '%1$d PHP notices of plugins or WordPress during the import, see %2$s.',
                    $stats['php_messages'],
                    'rrze-msm-cli'
                ),
                $stats['php_messages'],
                $this->log->getFile()
            ));
        }
        if ($failed === 0) {
            WP_CLI::success(__('Import finished. All items were imported.', 'rrze-msm-cli'));
            $this->wpLog->info('Import step finished, all items imported');
            return;
        }

        $this->wpLog->warning('Import step finished, some items could not be imported', ['failed_items' => $failed]);

        WP_CLI::warning(sprintf(
            /* translators: %d: number of items */
            _n(
                'Import finished, but %d item could not be imported.',
                'Import finished, but %d items could not be imported.',
                $failed,
                'rrze-msm-cli'
            ),
            $failed
        ));
        /* translators: %s: path of the log file */
        WP_CLI::log(sprintf(__('   Details: grep "Failed to import" %s', 'rrze-msm-cli'), $this->log->getFile()));
        WP_CLI::log(__('   Running the import again with the same file and --duplicates=skip fetches the missing attachments; existing items and media files are not created again.', 'rrze-msm-cli'));
    }

    // ---------------------------------------------------------------------
    // URLs
    // ---------------------------------------------------------------------

    private function rewriteUrls(\WP_Site $site, string $oldUrl): void {
        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Rewrite URLs', 'rrze-msm-cli') . ' ==%n'));

        $newUrl = $this->siteHomeUrl($site);
        if ($this->normalizeUrl($oldUrl) === $this->normalizeUrl($newUrl)) {
            WP_CLI::log(__('Old and new URL are identical, nothing to rewrite.', 'rrze-msm-cli'));
            $this->result['url_rewrite'] = 'not needed (identical URLs)';
            return;
        }

        // Block attributes (JSON) contain URLs with escaped slashes.
        $pairs = [
            'plain' => [$oldUrl, $newUrl],
            'json' => [str_replace('/', '\\/', $oldUrl), str_replace('/', '\\/', $newUrl)],
        ];

        /* translators: %s: URL */
        WP_CLI::log(sprintf(__('Old: %s', 'rrze-msm-cli'), $oldUrl));
        /* translators: %s: URL */
        WP_CLI::log(sprintf(__('New: %s', 'rrze-msm-cli'), $newUrl));
        WP_CLI::log(sprintf(
            /* translators: %d: site ID */
            __('Scope: only tables of website %d, GUIDs stay unchanged', 'rrze-msm-cli'),
            (int)$site->blog_id
        ));

        $planned = [];
        foreach ($pairs as $key => [$from, $to]) {
            $planned[$key] = $this->searchReplace($site, $from, $to, true);
        }
        $total = array_sum($planned);

        WP_CLI::log(sprintf(
            /* translators: 1: plain replacements, 2: JSON-escaped replacements, 3: total */
            __('Planned replacements (dry run): %1$d (plain) + %2$d (JSON-escaped) = %3$d', 'rrze-msm-cli'),
            $planned['plain'],
            $planned['json'],
            $total
        ));

        if ($total === 0) {
            WP_CLI::log(__('The old URL was not found, nothing to do. If unexpected: check the spelling of the old URL (http/https, www).', 'rrze-msm-cli'));
            $this->result['url_rewrite'] = 'not needed (old URL not found)';
            $this->wpLog->info('URL rewrite: old URL not found', ['old_url' => $oldUrl]);
            return;
        }

        if (!$this->confirm(__('Run these replacements now?', 'rrze-msm-cli'), true)) {
            WP_CLI::log(__('URLs are not rewritten. To do it later:', 'rrze-msm-cli'));
            WP_CLI::log('   ' . Utils\esc_cmd('wp search-replace %s %s --url=%s --skip-columns=guid', $oldUrl, $newUrl, $this->siteCliUrl($site)));
            $this->result['url_rewrite'] = 'declined';
            $this->wpLog->warning('URL rewrite declined, old URLs remain in the content', ['old_url' => $oldUrl, 'new_url' => $newUrl, 'planned_replacements' => $total]);
            return;
        }

        $done = 0;
        foreach ($pairs as [$from, $to]) {
            $done += $this->searchReplace($site, $from, $to, false);
        }

        /* translators: %d: number of replacements */
        WP_CLI::success(sprintf(_n('%d replacement made.', '%d replacements made.', $done, 'rrze-msm-cli'), $done));
        $this->result['url_rewrite'] = 'done';
        $this->result['url_replacements'] = $done;
        $this->wpLog->info('URL rewrite done', ['old_url' => $oldUrl, 'new_url' => $newUrl, 'replacements' => $done]);

        $this->wp(Utils\esc_cmd('cache flush --url=%s', $this->siteCliUrl($site)));
    }

    /**
     * @return int Number of (planned) replacements.
     */
    private function searchReplace(\WP_Site $site, string $from, string $to, bool $dryRun): int {
        $command = Utils\esc_cmd(
            'search-replace %s %s --url=%s --skip-columns=guid --format=count',
            $from,
            $to,
            $this->siteCliUrl($site)
        );
        if ($dryRun) {
            $command .= ' --dry-run';
        }

        $result = $this->wp($command);
        $this->log->write('wp ' . $command . ' => ' . $result->stdout . ($result->stderr !== '' ? ' / ' . $result->stderr : ''));

        if ($result->return_code !== 0) {
            $this->fail(
                sprintf(
                    /* translators: %s: error output */
                    __('search-replace failed: %s', 'rrze-msm-cli'),
                    $result->stderr
                ),
                'URL rewrite (search-replace) failed',
                ['dry_run' => $dryRun, 'stderr' => $result->stderr]
            );
        }

        return (int)trim($result->stdout);
    }

    // ---------------------------------------------------------------------
    // Image sizes
    // ---------------------------------------------------------------------

    private function regenerateImages(\WP_Site $site, array $wxr): void {
        WP_CLI::log('');
        WP_CLI::log(WP_CLI::colorize('%B== ' . __('Image sizes', 'rrze-msm-cli') . ' ==%n'));

        $this->compareImageSizes($site, $wxr);

        $url = $this->siteCliUrl($site);
        if (!$this->confirm(__('Create the image sizes (thumbnails) now?', 'rrze-msm-cli'), true)) {
            WP_CLI::log(__('Image sizes are not created. To do it later:', 'rrze-msm-cli'));
            WP_CLI::log('   ' . Utils\esc_cmd('wp media regenerate --yes --only-missing --url=%s', $url));
            $this->result['image_sizes'] = 'declined';
            return;
        }

        [$exitCode] = $this->streamWp(['media', 'regenerate', '--yes', '--only-missing', '--url=' . $url]);
        if ($exitCode !== 0) {
            WP_CLI::warning(__('Creating the image sizes reported errors. Details in the log file.', 'rrze-msm-cli'));
            $this->result['image_sizes'] = 'errors';
            $this->wpLog->warning('Creating image sizes reported errors', ['exit_code' => $exitCode]);
            return;
        }

        WP_CLI::success(__('Image sizes created.', 'rrze-msm-cli'));
        $this->result['image_sizes'] = 'done';
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Prepares the entries for the rrze.log.* actions of this run.
     */
    private function startWpLog(\WP_Site $site, string $file, string $oldUrl): void {
        $this->wpLog = new WpLog('msm-import', [
            'run_id' => bin2hex(random_bytes(6)),
            'site_id' => (int)$site->blog_id,
            'site_url' => $this->siteHomeUrl($site),
            'file' => $file,
            'old_url' => $oldUrl,
            'system_user' => $this->systemUser(),
        ]);

        if (!WpLog::hasListener()) {
            WP_CLI::debug('No listener for the rrze.log.* actions (e.g. rrze-log not active); status entries go only to the log file.', 'msm-import');
        }
    }

    /**
     * Logs an error through rrze.log.error, then ends the command.
     *
     * @param string $message    Message for the console (translated).
     * @param string $logMessage Message for the log entry (English).
     */
    private function fail(string $message, string $logMessage, array $context = []): void {
        if ($this->wpLog !== null) {
            $this->wpLog->error($logMessage, $context);
        }
        if ($this->log !== null) {
            $this->log->write('ERROR: ' . $message);
        }
        if ($this->lock !== null) {
            $this->lock->release();
        }
        $this->removeCleanFile();

        WP_CLI::error($message);
    }

    /**
     * Stops if the process runs as another user or group than the owner of
     * the uploads directory: imported media would belong to the wrong
     * account (e.g. root), and WordPress could not change them later.
     *
     * Skipped when started through bin/msm-cli, which has already chosen
     * user and group (environment variable MSM_CLI_LAUNCHER), with
     * --ignore-owner, without posix, or if the uploads directory is missing.
     */
    private function checkProcessOwner(): void {
        if (getenv('MSM_CLI_LAUNCHER') === '1' || !empty($this->assocArgs['ignore-owner']) || !SystemUser::isSupported()) {
            return;
        }

        $uploads = (string)(wp_upload_dir(null, false)['basedir'] ?? '');
        $owner = SystemUser::ownerOf($uploads);
        $group = SystemUser::groupOf($uploads);
        if ($owner === null || $group === null) {
            return;
        }

        $user = (string)SystemUser::current();
        $currentGroup = (string)SystemUser::currentGroup();
        if ($user === $owner && $currentGroup === $group) {
            return;
        }

        WP_CLI::error(sprintf(
            /* translators: 1: user:group of the process, 2: uploads directory, 3: user:group of the directory, 4: path of the launcher */
            __('This process runs as %1$s, but %2$s belongs to %3$s. Imported media would belong to the wrong account. Start the import with %4$s, which runs it as the right user, or pass --ignore-owner.', 'rrze-msm-cli'),
            $user . ':' . $currentGroup,
            $uploads,
            $owner . ':' . $group,
            $this->config->getRootDir() . '/bin/msm-cli msm-import'
        ));
    }

    /**
     * Compares the image sizes of the source (from the attachment metadata
     * in the export) with the sizes registered on the target website, and
     * names both themes if known. The sizes depend on the theme and plugins;
     * the importer downloads only the original images, so a size that the
     * target does not create is missing in posts that link to it.
     */
    private function compareImageSizes(\WP_Site $site, array $wxr): void {
        $source = (array)($wxr['image_sizes'] ?? []);
        $themes = array_keys((array)($wxr['themes'] ?? []));
        $target = $this->targetImageSetup($site);

        if ($target !== null) {
            WP_CLI::log(sprintf(
                /* translators: 1: theme name, 2: stylesheet */
                __('Theme of the target website: %1$s (%2$s)', 'rrze-msm-cli'),
                $target['name'],
                $target['stylesheet']
            ));
        }
        WP_CLI::log($themes === []
            ? __('Theme of the source website: not recorded in the export (only block themes and additional CSS name it).', 'rrze-msm-cli')
            /* translators: %s: theme slugs */
            : sprintf(__('Theme of the source website (from the export): %s', 'rrze-msm-cli'), implode(', ', $themes)));

        if ($source === []) {
            WP_CLI::log(__('The export contains no image size information (no attachments with metadata); no comparison possible.', 'rrze-msm-cli'));
            return;
        }
        if ($target === null) {
            WP_CLI::warning(__('The image sizes of the target website could not be read; no comparison possible.', 'rrze-msm-cli'));
            return;
        }

        $missing = [];
        $different = [];
        $rows = [];
        foreach ($source as $name => $size) {
            $sourceText = sprintf('%d×%d', $size['width'], $size['height']);
            $targetSize = $target['sizes'][$name] ?? null;
            if ($targetSize === null) {
                $missing[] = $name . ' ' . $sourceText;
                $rows[] = [$name, $sourceText, '–', __('not created on the target', 'rrze-msm-cli')];
                continue;
            }

            $width = (int)($targetSize['width'] ?? 0);
            $height = (int)($targetSize['height'] ?? 0);
            $crop = !empty($targetSize['crop']);
            $targetText = sprintf('%s×%s%s', $width ?: '∞', $height ?: '∞', $crop ? ' ' . __('cropped', 'rrze-msm-cli') : '');

            // Cropped sizes have exact dimensions; others fit into a box
            // (0 = unlimited), so the source must not be larger than the box.
            $differs = $crop
                ? ($width !== $size['width'] || $height !== $size['height'])
                : (($width > 0 && $size['width'] > $width) || ($height > 0 && $size['height'] > $height));
            if ($differs) {
                $different[] = sprintf('%s %s → %s', $name, $sourceText, $targetText);
            }
            $rows[] = [$name, $sourceText, $targetText, $differs ? __('different', 'rrze-msm-cli') : 'ok'];
        }

        $widths = [0, 0, 0];
        foreach ($rows as $row) {
            for ($i = 0; $i < 3; $i++) {
                $widths[$i] = max($widths[$i], mb_strlen($row[$i]));
            }
        }
        $header = [__('Size', 'rrze-msm-cli'), __('Source', 'rrze-msm-cli'), __('Target', 'rrze-msm-cli')];
        foreach (array_merge([$header + [3 => '']], $rows) as $row) {
            WP_CLI::log(sprintf(
                '   %s  %s  %s  %s',
                $row[0] . str_repeat(' ', max(0, $widths[0] - mb_strlen($row[0]))),
                $row[1] . str_repeat(' ', max(0, $widths[1] - mb_strlen($row[1]))),
                $row[2] . str_repeat(' ', max(0, $widths[2] - mb_strlen($row[2]))),
                $row[3]
            ));
        }

        $this->result['image_sizes_missing'] = $missing;
        $this->result['image_sizes_different'] = $different;

        if ($missing === [] && $different === []) {
            WP_CLI::log(sprintf(
                /* translators: %d: number of image sizes */
                _n(
                    'The image size of the source also exists on the target website.',
                    'All %d image sizes of the source also exist on the target website.',
                    count($source),
                    'rrze-msm-cli'
                ),
                count($source)
            ));
            return;
        }

        if ($themes !== [] && !in_array($target['stylesheet'], $themes, true)) {
            WP_CLI::log(__('The source used another theme than the target website.', 'rrze-msm-cli'));
        }
        WP_CLI::warning(sprintf(
            /* translators: 1: number of missing sizes, 2: number of different sizes */
            __('%1$d image sizes of the source are not created on the target website, %2$d have other dimensions. Images in posts that link to these sizes (file names like bild-300x200.jpg) will be missing after the import; regenerating creates only the sizes of the target website. Check such posts, or insert the images again.', 'rrze-msm-cli'),
            count($missing),
            count($different)
        ));
        $this->wpLog->warning('Image sizes of the source differ from the target website', [
            'missing' => $missing,
            'different' => $different,
            'source_themes' => $themes,
            'target_theme' => $target['stylesheet'],
        ]);
    }

    /**
     * Theme and registered image sizes of the target website, read in a
     * subprocess with --url (plugins and theme of that website are loaded).
     *
     * @return array{stylesheet: string, name: string, sizes: array<string, array>}|null
     */
    private function targetImageSetup(\WP_Site $site): ?array {
        $code = '$theme = wp_get_theme();'
            . ' echo wp_json_encode(["stylesheet" => get_stylesheet(), "name" => (string)$theme->get("Name"), "sizes" => wp_get_registered_image_subsizes()]);';
        $result = $this->wp(Utils\esc_cmd('eval %s --url=%s', $code, $this->siteCliUrl($site)));
        if ($result->return_code !== 0) {
            return null;
        }

        // Plugins may print notices before the JSON; use the last line.
        $lines = array_filter(array_map('trim', explode("\n", (string)$result->stdout)));
        $data = json_decode((string)end($lines), true);
        if (!is_array($data) || !is_array($data['sizes'] ?? null)) {
            return null;
        }

        return [
            'stylesheet' => (string)($data['stylesheet'] ?? ''),
            'name' => (string)($data['name'] ?? ''),
            'sizes' => $data['sizes'],
        ];
    }

    private function removeCleanFile(): void {
        if ($this->cleanFile !== null) {
            @unlink($this->cleanFile);
            $this->cleanFile = null;
        }
    }

    /**
     * Hint for errors with the log and lock directories.
     */
    private function permissionHint(): string {
        return sprintf(
            /* translators: %s: command */
            __('The system user must be able to write to logs/ and locks/ and to existing files there. Check and fix it with: %s', 'rrze-msm-cli'),
            'sudo ' . $this->config->getRootDir() . '/bin/msm-cli setup'
        );
    }

    private function systemUser(): string {
        return SystemUser::current() ?? (string)get_current_user();
    }

    /**
     * Asks a yes/no question. Unlike WP_CLI::confirm() a "no" does not end
     * the command. Without a terminal and without --yes the answer is no.
     *
     * @param bool $defaultYes Enter alone means yes ([Y/n]). All questions
     *                         of msm-import use it (decision of 09.12.2026).
     */
    /**
     * Asks for one of several choices. Enter alone takes the default.
     * Without a terminal (and with --yes) the default is taken.
     *
     * @param array<string, array{0: string, 1: string}> $choices Key => [value, description].
     */
    private function choose(string $question, array $choices, string $default): string {
        if (Utils\get_flag_value($this->assocArgs, 'yes', false) || !stream_isatty(STDIN)) {
            return $choices[$default][0];
        }

        WP_CLI::log($question);
        foreach ($choices as $key => [, $description]) {
            WP_CLI::log(sprintf('   [%s] %s%s', $key, $description, $key === $default ? ' ' . __('(default)', 'rrze-msm-cli') : ''));
        }
        $keys = implode('/', array_map(static fn($key) => $key === $default ? strtoupper($key) : $key, array_keys($choices)));

        while (true) {
            fwrite(STDOUT, sprintf('%s [%s] ', __('Choice', 'rrze-msm-cli'), $keys));
            $line = fgets(STDIN);
            if ($line === false) {
                return $choices[$default][0];
            }
            $answer = strtolower(trim($line));
            if ($answer === '') {
                return $choices[$default][0];
            }
            foreach ($choices as $key => [$value]) {
                if ($answer === $key || $answer === $value) {
                    return $value;
                }
            }
        }
    }

    private function confirm(string $question, bool $defaultYes = false): bool {
        if (Utils\get_flag_value($this->assocArgs, 'yes', false)) {
            return true;
        }
        if (!stream_isatty(STDIN)) {
            WP_CLI::warning(__('No terminal for the question, answering "no". Use --yes for runs without a terminal.', 'rrze-msm-cli'));
            return false;
        }

        fwrite(STDOUT, $question . ($defaultYes ? ' [Y/n] ' : ' [y/n] '));
        $answer = strtolower(trim((string)fgets(STDIN)));
        if ($answer === '' && $defaultYes) {
            return true;
        }

        return in_array($answer, ['y', 'yes', 'j', 'ja'], true);
    }

    /**
     * Runs a WP-CLI command in a subprocess and returns its output.
     * Runtime arguments such as --path are passed on by WP-CLI.
     *
     * @return object{stdout: string, stderr: string, return_code: int}
     */
    private function wp(string $command): object {
        return WP_CLI::runcommand($command, [
            'launch' => true,
            'exit_error' => false,
            'return' => 'all',
        ]);
    }

    private function wpOrFail(string $command): void {
        $result = $this->wp($command);
        if ($result->return_code !== 0) {
            $output = $result->stderr ?: $result->stdout;
            $this->fail(sprintf('wp %s: %s', $command, $output), 'WP-CLI subcommand failed', ['command' => $command, 'output' => $output]);
        }
        if ($result->stdout !== '') {
            WP_CLI::log($result->stdout);
        }
    }

    /**
     * Runs a WP-CLI command in a subprocess, shows its output live and
     * writes it to the log file. Uses its own PHP settings (IMPORT_PHP_INI).
     *
     * @param string[] $args Command and arguments, unescaped.
     * @return array{0: int, 1: int} Exit code and number of output lines
     *                               reporting "Failed to import".
     */
    private function streamWp(array $args): array {
        $command = [Utils\get_php_binary()];
        foreach (Config::IMPORT_PHP_INI as $key => $value) {
            $command[] = '-d';
            $command[] = $key . '=' . $value;
        }
        $command[] = $GLOBALS['argv'][0];
        $command[] = '--path=' . rtrim(ABSPATH, '/');

        $runner = WP_CLI::get_runner();
        if (!empty($runner->config['user'])) {
            $command[] = '--user=' . $runner->config['user'];
        }
        if (!empty($runner->config['allow-root'])) {
            $command[] = '--allow-root';
        }
        $command = array_merge($command, $args);

        $this->log->write('$ ' . implode(' ', array_map('escapeshellarg', $command)));

        $process = proc_open($command, [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            $this->fail(__('The subprocess could not be started.', 'rrze-msm-cli'), 'Subprocess could not be started', ['command' => $args[0] ?? '']);
        }

        $stats = ['failed' => 0, 'skipped' => 0, 'php_messages' => 0];
        $tty = stream_isatty(STDOUT);
        $progressShown = false;
        $progressMessage = '';
        $lastStep = -1;
        // Last lines of the output, shown if the subprocess fails.
        $tail = [];

        while (($line = fgets($pipes[1])) !== false) {
            // Everything goes to the log file; the console gets only
            // progress, errors and warnings.
            $this->log->raw($line);
            $text = rtrim($line, "\r\n");
            $tail[] = $text;
            if (count($tail) > 10) {
                array_shift($tail);
            }

            $kind = $this->classifyOutputLine($text, $progress);
            if ($kind === 'progress') {
                [$current, $total] = $progress;
                $message = sprintf(
                    /* translators: 1: current item, 2: total items, 3: percentage */
                    __('Item %1$d of %2$d (%3$d %%)', 'rrze-msm-cli'),
                    $current,
                    $total,
                    $total > 0 ? (int)floor($current * 100 / $total) : 0
                );
                if ($tty) {
                    fwrite(STDOUT, "\r\033[K   " . $message);
                    $progressShown = true;
                    $progressMessage = $message;
                } else {
                    // Without a terminal (cron, pipe): one line per 10 %.
                    $step = $total > 0 ? (int)floor($current * 10 / $total) : 0;
                    if ($step > $lastStep) {
                        $lastStep = $step;
                        fwrite(STDOUT, '   ' . $message . PHP_EOL);
                    }
                }
                continue;
            }

            if ($kind === 'failed') {
                $stats['failed']++;
            } elseif ($kind === 'skipped') {
                $stats['skipped']++;
                continue;
            } elseif ($kind === 'php') {
                $stats['php_messages']++;
                continue;
            } elseif ($kind !== 'important') {
                continue;
            }

            if ($progressShown) {
                // Print the message above the progress line and redraw it.
                fwrite(STDOUT, "\r\033[K   " . $text . PHP_EOL . '   ' . $progressMessage);
            } else {
                fwrite(STDOUT, '   ' . $text . PHP_EOL);
            }
        }
        fclose($pipes[1]);

        if ($progressShown) {
            fwrite(STDOUT, PHP_EOL);
        }

        $exitCode = proc_close($process);
        if ($exitCode !== 0 && $tail !== []) {
            WP_CLI::log(__('Last lines of the output:', 'rrze-msm-cli'));
            foreach ($tail as $text) {
                WP_CLI::log('   ' . $text);
            }
        }

        return [$exitCode, $stats];
    }

    /**
     * Sorts a line of WP-CLI output for the console.
     *
     * @param array|null $progress Set to [current, total] for progress lines.
     * @return string progress | failed | skipped | php | important | detail
     */
    private function classifyOutputLine(string $text, ?array &$progress = null): string {
        $progress = null;

        // wp import: "-- 303 of 779 (in file …)"; wp media regenerate: "3/120 Regenerated …"
        if (preg_match('/^-- (\d+) of (\d+)\b/', $text, $match) || preg_match('/^(\d+)\/(\d+) /', $text, $match)) {
            $progress = [(int)$match[1], (int)$match[2]];
            return 'progress';
        }
        if (str_contains($text, 'Failed to import')) {
            return 'failed';
        }
        // WordPress Importer: 'Post "…" already exists.', 'Media "…" already exists.'
        if (preg_match('/ already exists\.?$/', $text)) {
            return 'skipped';
        }
        // PHP notices of plugins (display_errors): "Deprecated: … in /x.php on line 12"
        if (preg_match('/^(PHP )?(Warning|Notice|Deprecated|Strict Standards):.* on line \d+$/', $text)) {
            return 'php';
        }
        if (preg_match('/^(Warning|Error|Success):|Fatal error/', $text)) {
            return 'important';
        }

        return 'detail';
    }

    /**
     * Removes scheme and trailing slash and lowercases the URL, so that
     * https://example.org/sub/ and http://Example.org/sub are equal.
     */
    private function normalizeUrl(string $url): string {
        $url = strtolower(trim($url));
        $url = (string)preg_replace('#^https?://#', '', $url);

        return rtrim($url, '/');
    }
}
