<?php

namespace RRZE\MultisiteManager\CLI;

PHP_SAPI === 'cli' || exit;

/**
 * Central settings of rrze-msm-cli.
 *
 * Constants hold the defaults. Server-specific values come from the INI file
 * config/msm-cli.ini (see config/msm-cli.ini.example) and take precedence
 * where a getter says so. The class does not depend on WordPress, so the
 * launcher bin/msm-cli can use it before WordPress is loaded.
 */
class Config {
    // VERSION, REQUIRES_PHP and REQUIRES_WP are maintained by
    // scripts/build-version.js from package.json; do not edit them by hand.
    public const VERSION = '1.0.0';
    public const REQUIRES_PHP = '8.3';
    public const REQUIRES_WP = '6.9.4';
    public const TEXTDOMAIN = 'rrze-msm-cli';

    // INI file relative to the project root; MSM_CONFIG_FILE overrides it.
    public const CONFIG_FILE = 'config/msm-cli.ini';
    public const LOG_DIR = 'logs';
    public const LOCK_DIR = 'locks';
    public const LANGUAGES_DIR = 'languages';

    // WP-CLI binaries, checked in this order after WP_CLI from the INI file.
    public const WP_CLI_CANDIDATES = [
        '/proj/cms/wp-cli/wp',
        '/usr/local/bin/wp',
    ];

    // WordPress directories, checked in this order after WP_PATH from the
    // INI file when no --path is given. Intentionally empty for now: only
    // --path and WP_PATH are used (decision of 08.12.2026).
    public const WP_PATH_CANDIDATES = [];

    // System user that owns the files of the WordPress installation, used
    // when WP_SYSTEM_USER is not set in the INI file. bin/msm-cli runs
    // WP-CLI as this user, so that new files and directories belong to it.
    public const WP_SYSTEM_USER = 'www-data';
    // Group of the files, used when WP_SYSTEM_GROUP is not set in the INI
    // file. bin/msm-cli runs WP-CLI with this primary group.
    public const WP_SYSTEM_GROUP = 'www-data';
    // Uploads directory relative to the WordPress directory. bin/msm-cli
    // compares its owner with the system user.
    public const UPLOADS_DIR = 'wp-content/uploads';

    // msm-import: PHP settings for the import process, plugin used for the
    // import and default for --authors.
    public const IMPORT_PHP_INI = [
        'memory_limit' => '1024M',
    ];
    public const IMPORTER_PLUGIN = 'wordpress-importer';
    public const IMPORT_DEFAULT_AUTHORS = 'create';
    // Maximum number of websites listed by msm-import --search.
    public const SITE_SEARCH_LIMIT = 50;

    private string $rootDir;
    private string $configFile;
    private bool $fileLoaded = false;
    private array $settings = [];

    /**
     * The default file config/msm-cli.ini is optional: without it the
     * defaults apply. A file given explicitly (parameter or environment
     * variable MSM_CONFIG_FILE) must exist.
     *
     * @throws \RuntimeException If an explicitly given file does not exist,
     *                           or the file is not readable or cannot be parsed.
     */
    public function __construct(?string $configFile = null) {
        $this->rootDir = dirname(__DIR__);

        $source = 'parameter';
        $envFile = getenv('MSM_CONFIG_FILE');
        if ($configFile === null && is_string($envFile) && $envFile !== '') {
            $configFile = $envFile;
            $source = 'MSM_CONFIG_FILE';
        }

        if ($configFile !== null && !is_file($configFile)) {
            throw new \RuntimeException(sprintf('Configuration file %s (%s) does not exist or is not a file.', $configFile, $source));
        }

        $this->configFile = $configFile ?? $this->rootDir . '/' . self::CONFIG_FILE;
        $this->settings = $this->readIni($this->configFile);
        $this->fileLoaded = is_file($this->configFile);
    }

    /**
     * False if the optional default file does not exist and only the
     * defaults are used.
     */
    public function isFileLoaded(): bool {
        return $this->fileLoaded;
    }

    public function getRootDir(): string {
        return $this->rootDir;
    }

    public function getConfigFile(): string {
        return $this->configFile;
    }

    public function getLogDir(): string {
        return $this->rootDir . '/' . self::LOG_DIR;
    }

    public function getLockDir(): string {
        return $this->rootDir . '/' . self::LOCK_DIR;
    }

    public function getLanguagesDir(): string {
        return $this->rootDir . '/' . self::LANGUAGES_DIR;
    }

    /**
     * Entry file for WP-CLI (--require).
     */
    public function getCommandFile(): string {
        return $this->rootDir . '/msm-cli.php';
    }

    /**
     * Value from the INI file; empty values count as missing.
     */
    public function get(string $key, string $default = ''): string {
        $value = $this->settings[$key] ?? '';
        $value = is_scalar($value) ? trim((string)$value) : '';

        return $value === '' ? $default : $value;
    }

    /**
     * @return string[] WP-CLI binaries in the order they are checked.
     */
    public function getWpCliCandidates(): array {
        return $this->withConfigured('WP_CLI', self::WP_CLI_CANDIDATES);
    }

    public function findWpCli(): ?string {
        foreach ($this->getWpCliCandidates() as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return string[] WordPress directories in the order they are checked.
     */
    public function getWpPathCandidates(): array {
        return $this->withConfigured('WP_PATH', self::WP_PATH_CANDIDATES);
    }

    public function findWordPressPath(): ?string {
        foreach ($this->getWpPathCandidates() as $candidate) {
            if (self::isWordPressPath($candidate)) {
                return rtrim($candidate, '/');
            }
        }

        return null;
    }

    /**
     * System user for files of the WordPress installation.
     */
    public function getSystemUser(): string {
        return $this->get('WP_SYSTEM_USER', self::WP_SYSTEM_USER);
    }

    /**
     * System group for files of the WordPress installation.
     */
    public function getSystemGroup(): string {
        return $this->get('WP_SYSTEM_GROUP', self::WP_SYSTEM_GROUP);
    }

    public static function getUploadsPath(string $wpPath): string {
        return rtrim($wpPath, '/') . '/' . self::UPLOADS_DIR;
    }

    /**
     * A WordPress directory contains wp-load.php.
     */
    public static function isWordPressPath(string $path): bool {
        return $path !== '' && is_file(rtrim($path, '/') . '/wp-load.php');
    }

    /**
     * @param string[] $defaults
     * @return string[]
     */
    private function withConfigured(string $key, array $defaults): array {
        $configured = $this->get($key);
        $candidates = $configured === '' ? $defaults : array_merge([$configured], $defaults);

        return array_values(array_unique($candidates));
    }

    /**
     * @throws \RuntimeException
     */
    private function readIni(string $file): array {
        if (!is_file($file)) {
            return [];
        }
        if (!is_readable($file)) {
            throw new \RuntimeException(sprintf('Configuration file %s is not readable.', $file));
        }

        $values = @parse_ini_file($file, false, INI_SCANNER_RAW);
        if (!is_array($values)) {
            throw new \RuntimeException(sprintf('Configuration file %s could not be parsed.', $file));
        }

        // INI_SCANNER_RAW keeps surrounding quotes in some PHP versions.
        return array_map(
            static fn($value) => is_string($value) ? preg_replace('/^"(.*)"$/s', '$1', trim($value)) : $value,
            $values
        );
    }
}
