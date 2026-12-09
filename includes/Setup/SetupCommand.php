<?php

namespace RRZE\MultisiteManager\CLI\Setup;

PHP_SAPI === 'cli' || exit;

use RRZE\MultisiteManager\CLI\Config;
use RRZE\MultisiteManager\CLI\Support\SystemUser;

/**
 * "bin/msm-cli setup": creates or updates config/msm-cli.ini and checks the
 * installation.
 *
 * Proposes each value (WordPress directory, WP-CLI, system user and group),
 * asks for confirmation, writes the INI file and checks that the system user
 * can read it and write to logs/ and locks/. Run again with an existing file,
 * it works as a check of the installation.
 *
 * Runs in the launcher before WordPress is loaded, so the messages are not
 * translatable.
 */
class SetupCommand {
    private const KEYS = ['WP_PATH', 'WP_CLI', 'WP_SYSTEM_USER', 'WP_SYSTEM_GROUP'];
    private const OPTIONS = ['path', 'wp-cli', 'user', 'group', 'config'];

    private string $rootDir;
    private string $name;
    private array $options = [];
    private bool $yes = false;
    // --wp-cli-yml: set up wp-cli.yml without asking.
    private bool $wpCliYml = false;
    private bool $interactive = false;
    private int $problems = 0;

    public function __construct(string $rootDir, string $name) {
        $this->rootDir = rtrim($rootDir, '/');
        $this->name = $name;
    }

    /**
     * @param string[] $args Arguments after "setup".
     * @return int Exit code: 0 without problems, 1 otherwise.
     */
    public function run(array $args): int {
        foreach ($args as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                $this->usage();
                return 0;
            }
            if ($arg === '--yes' || $arg === '-y') {
                $this->yes = true;
                continue;
            }
            if ($arg === '--wp-cli-yml') {
                $this->wpCliYml = true;
                continue;
            }
            if (preg_match('/^--([a-z-]+)=(.*)$/s', $arg, $match) && in_array($match[1], self::OPTIONS, true)) {
                $this->options[$match[1]] = trim($match[2]);
                continue;
            }
            $this->fail(sprintf('Unknown argument %s. See %s setup --help.', $arg, $this->name));
        }

        $this->interactive = stream_isatty(STDIN);
        if (!$this->interactive && !$this->yes) {
            $this->fail('Without a terminal setup cannot ask; pass the values as options and --yes.');
        }
        if (!SystemUser::isSupported()) {
            $this->fail('The PHP extension posix is required.');
        }

        $file = $this->targetFile();
        $old = $this->readExisting($file);

        $this->out(sprintf('rrze-msm-cli %s setup', Config::VERSION));
        $this->out(sprintf('Configuration file: %s (%s)', $file, $old === null ? 'new' : 'exists'));
        $old ??= [];

        $new = [];

        $this->section('1. WordPress directory');
        $new['WP_PATH'] = $this->askWordPressPath($old['WP_PATH'] ?? '');
        $this->checkMultisite($new['WP_PATH']);

        $this->section('2. WP-CLI');
        $new['WP_CLI'] = $this->askWpCli($old['WP_CLI'] ?? '');

        $this->section('3. System user and group');
        $uploads = Config::getUploadsPath($new['WP_PATH']);
        $uploadsUser = SystemUser::ownerOf($uploads);
        $uploadsGroup = SystemUser::groupOf($uploads);
        if ($uploadsUser === null) {
            $this->out(sprintf('Note: %s not found, no owner to propose.', $uploads));
        } else {
            $this->out(sprintf('%s belongs to %s:%s.', $uploads, $uploadsUser, $uploadsGroup));
        }
        $new['WP_SYSTEM_USER'] = $this->askAccount('user', $uploadsUser, $old['WP_SYSTEM_USER'] ?? '');
        $new['WP_SYSTEM_GROUP'] = $this->askAccount('group', $uploadsGroup, $old['WP_SYSTEM_GROUP'] ?? '');

        $this->section('4. Summary');
        $changed = $this->summary($old, $new, is_file($file));

        if (!$changed) {
            $this->out('The configuration file is unchanged.');
        } elseif ($this->confirm(sprintf('Write %s?', $file))) {
            $this->write($file, $new);
        } else {
            $this->out('Nothing written.');
            return 1;
        }

        $this->section('5. Permissions');
        $this->checkPermissions($file, $new);

        $this->section('6. WP-CLI configuration (wp-cli.yml)');
        $this->setupWpCliYml($new['WP_PATH']);

        $this->out('');
        if ($this->problems > 0) {
            $this->out(sprintf('Setup finished with %d problem(s), see above.', $this->problems));
            return 1;
        }
        $this->out('Setup finished, no problems found.');

        return 0;
    }

    private function usage(): void {
        $this->out(<<<TXT
Usage: {$this->name} setup [--path=<wordpress>] [--wp-cli=<file>] [--user=<user>] [--group=<group>] [--config=<file>] [--wp-cli-yml] [--yes]

Creates or updates config/msm-cli.ini and checks the installation. Each value
is proposed and can be confirmed with Enter or replaced. Values given as
options are taken without asking. Run again with an existing file, setup
works as a check.

Options:
  --path=<wordpress>   WordPress directory (WP_PATH)
  --wp-cli=<file>      WP-CLI binary (WP_CLI)
  --user=<user>        System user (WP_SYSTEM_USER)
  --group=<group>      System group (WP_SYSTEM_GROUP)
  --config=<file>      Configuration file to write; default MSM_CONFIG_FILE,
                       otherwise config/msm-cli.ini
  --wp-cli-yml         Add msm-cli.php to wp-cli.yml in the WordPress
                       directory, so that "wp msm-status" works there
                       directly; without it setup asks (default no)
  --yes, -y            Accept all proposals and questions, including
                       permission changes (needed without a terminal);
                       does not set up wp-cli.yml, see --wp-cli-yml

TXT);
    }

    // -----------------------------------------------------------------------
    // Configuration file
    // -----------------------------------------------------------------------

    private function targetFile(): string {
        $file = $this->options['config'] ?? '';
        if ($file === '') {
            $env = getenv('MSM_CONFIG_FILE');
            $file = is_string($env) && $env !== '' ? $env : $this->rootDir . '/' . Config::CONFIG_FILE;
        }
        if ($file[0] !== '/') {
            $file = getcwd() . '/' . $file;
        }
        if (is_dir($file)) {
            $this->fail(sprintf('%s is a directory.', $file));
        }

        return $file;
    }

    /**
     * @return array<string, string>|null Values of the existing file, null if there is none.
     */
    private function readExisting(string $file): ?array {
        if (!is_file($file)) {
            return null;
        }

        try {
            $config = new Config($file);
        } catch (\RuntimeException $e) {
            $this->fail($e->getMessage() . ' Fix the file or move it away (setup then creates a new one), or run setup as a user who can read it.');
        }

        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = $config->get($key);
        }

        return $values;
    }

    /**
     * Shows old and new values.
     *
     * @return bool True if a value changes or the file does not exist yet.
     */
    private function summary(array $old, array $new, bool $exists): bool {
        $changed = !$exists;
        foreach (self::KEYS as $key) {
            $before = $old[$key] ?? '';
            if ($exists && $before !== $new[$key]) {
                $changed = true;
                $this->out(sprintf('  %-16s %s (was: %s)', $key, $new[$key], $before === '' ? 'empty' : $before));
            } else {
                $this->out(sprintf('  %-16s %s', $key, $new[$key]));
            }
        }

        return $changed;
    }

    /**
     * Writes the file based on the existing one (or the example file, for
     * its comments). An existing file is kept as <file>.bak. A new file gets
     * mode 640 and the system group.
     */
    private function write(string $file, array $values): void {
        $exists = is_file($file);
        $example = $this->rootDir . '/' . Config::CONFIG_FILE . '.example';
        $base = $exists ? $file : $example;
        $content = is_readable($base) ? (string)file_get_contents($base) : '';

        foreach (self::KEYS as $key) {
            $line = $key . '="' . $values[$key] . '"';
            $content = preg_replace('/^' . $key . '=.*$/m', $line, $content, -1, $count);
            if ($count === 0) {
                $content = rtrim($content) . ($content === '' ? '' : "\n") . $line . "\n";
            }
        }

        $dir = dirname($file);
        if (!is_dir($dir) || !is_writable($dir)) {
            $this->fail(sprintf('Cannot write to %s. Run setup as a user who can (e.g. root).', $dir));
        }

        if ($exists && !@copy($file, $file . '.bak')) {
            $this->fail(sprintf('Could not create the backup %s.bak.', $file));
        }

        $temp = $file . '.tmp-' . getmypid();
        if (@file_put_contents($temp, $content) === false) {
            $this->fail(sprintf('Could not write %s.', $temp));
        }
        if ($exists) {
            @chmod($temp, fileperms($file) & 0777);
            @chgrp($temp, (int)filegroup($file));
        } else {
            @chmod($temp, 0640);
            @chgrp($temp, $values['WP_SYSTEM_GROUP']);
        }
        if (!@rename($temp, $file)) {
            @unlink($temp);
            $this->fail(sprintf('Could not replace %s.', $file));
        }

        $this->out(sprintf('Written: %s%s', $file, $exists ? sprintf(' (backup: %s.bak)', $file) : ''));
    }

    // -----------------------------------------------------------------------
    // Values
    // -----------------------------------------------------------------------

    private function askWordPressPath(string $configured): string {
        $candidates = [$this->options['path'] ?? '', $configured];
        for ($dir = getcwd(); $dir !== false && $dir !== '/' && $dir !== ''; $dir = dirname($dir)) {
            $candidates[] = $dir;
        }
        $candidates = array_merge($candidates, Config::WP_PATH_CANDIDATES);

        return $this->ask(
            'WordPress directory',
            'path',
            $this->firstValid($candidates, $this->checkWordPressPath(...)),
            $this->checkWordPressPath(...),
            static fn(string $path) => rtrim($path, '/')
        );
    }

    private function checkWordPressPath(string $path): ?string {
        if ($path === '' || $path[0] !== '/') {
            return 'Give an absolute path.';
        }

        return Config::isWordPressPath($path) ? null : sprintf('%s contains no wp-load.php.', $path);
    }

    /**
     * Looks for define('MULTISITE', true) in wp-config.php, where WordPress
     * looks for it: in the directory or one level above.
     */
    private function checkMultisite(string $wpPath): void {
        foreach ([$wpPath . '/wp-config.php', dirname($wpPath) . '/wp-config.php'] as $file) {
            if (!is_file($file)) {
                continue;
            }
            if (!is_readable($file)) {
                $this->out(sprintf('Note: %s is not readable, multisite not checked.', $file));
                return;
            }
            if (preg_match('/define\s*\(\s*[\'"]MULTISITE[\'"]\s*,\s*true\s*\)/i', (string)file_get_contents($file))) {
                $this->out('Multisite: yes');
            } else {
                $this->problem(sprintf('No define(\'MULTISITE\', true) found in %s. The commands need a multisite.', $file));
            }
            return;
        }

        $this->out('Note: wp-config.php not found, multisite not checked.');
    }

    private function askWpCli(string $configured): string {
        $candidates = array_merge([$this->options['wp-cli'] ?? '', $configured], Config::WP_CLI_CANDIDATES);
        $inPath = trim((string)shell_exec('command -v wp 2>/dev/null'));
        if ($inPath !== '') {
            $candidates[] = $inPath;
        }

        $wpCli = $this->ask(
            'WP-CLI',
            'wp-cli',
            $this->firstValid($candidates, $this->checkWpCli(...)),
            $this->checkWpCli(...)
        );
        $this->out('Version: ' . $this->wpCliVersion($wpCli));

        return $wpCli;
    }

    private function checkWpCli(string $file): ?string {
        if ($file === '' || $file[0] !== '/') {
            return 'Give an absolute path.';
        }
        if (!is_file($file) || !is_executable($file)) {
            return sprintf('%s is not an executable file.', $file);
        }

        return $this->wpCliVersion($file) === null ? sprintf('%s --version failed.', $file) : null;
    }

    private function wpCliVersion(string $file): ?string {
        $command = escapeshellarg($file) . ' --version' . (SystemUser::current() === 'root' ? ' --allow-root' : '') . ' 2>/dev/null';
        exec($command, $output, $code);
        // PHP notices of WP-CLI itself may come before the version line.
        $lines = array_values(array_filter(array_map('trim', $output), static fn(string $line) => str_starts_with($line, 'WP-CLI')));
        $version = $lines[0] ?? '';

        return $code === 0 && $version !== '' ? $version : null;
    }

    /**
     * @param string      $kind       "user" or "group".
     * @param string|null $uploads    Owner or group of the uploads directory.
     * @param string      $configured Value of the existing file, '' if none.
     */
    private function askAccount(string $kind, ?string $uploads, string $configured): string {
        $check = $kind === 'user' ? $this->checkUser(...) : $this->checkGroup(...);
        $default = $kind === 'user' ? Config::WP_SYSTEM_USER : Config::WP_SYSTEM_GROUP;

        $value = $this->ask(
            $kind === 'user' ? 'System user' : 'System group',
            $kind,
            // A configured value comes first, so that a check run with --yes
            // does not silently change it; the uploads owner comes next.
            $this->firstValid([$this->options[$kind] ?? '', $configured, (string)$uploads, $default], $check),
            $check
        );

        if ($uploads !== null && $value !== $uploads) {
            $this->out(sprintf('Note: the uploads directory belongs to %s "%s"; the launcher will ask on each run.', $kind, $uploads));
        }
        if ($value === 'root') {
            $this->out('Note: WP-CLI will run as root (with --allow-root). Files of WordPress should not belong to root.');
        }

        return $value;
    }

    private function checkUser(string $name): ?string {
        return SystemUser::exists($name) ? null : sprintf('The user "%s" does not exist.', $name);
    }

    private function checkGroup(string $name): ?string {
        return SystemUser::groupExists($name) ? null : sprintf('The group "%s" does not exist.', $name);
    }

    /**
     * @param string[] $candidates
     */
    private function firstValid(array $candidates, callable $check): ?string {
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && $check($candidate) === null) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Value from the option, otherwise asked with the proposal as default.
     * Without a terminal the proposal is taken.
     *
     * @param callable(string): ?string $check     Returns an error message or null.
     * @param callable(string): string  $normalize
     */
    private function ask(string $label, string $option, ?string $proposal, callable $check, ?callable $normalize = null): string {
        $normalize ??= static fn(string $value) => $value;

        if (isset($this->options[$option]) && $this->options[$option] !== '') {
            $value = $normalize($this->options[$option]);
            $this->validate($value, $check, '--' . $option);
            $this->out(sprintf('%s: %s (--%s)', $label, $value, $option));
            return $value;
        }

        if (!$this->interactive) {
            if ($proposal === null) {
                $this->fail(sprintf('No value found for %s; pass --%s.', $label, $option));
            }
            $this->out(sprintf('%s: %s', $label, $proposal));
            return $normalize($proposal);
        }

        while (true) {
            fwrite(STDOUT, $proposal === null ? sprintf('%s: ', $label) : sprintf('%s [%s]: ', $label, $proposal));
            $line = fgets(STDIN);
            if ($line === false) {
                $this->fail('Input ended.');
            }
            $value = trim($line);
            if ($value === '') {
                if ($proposal === null) {
                    continue;
                }
                $value = $proposal;
            }
            $value = $normalize($value);

            $error = $this->syntaxError($value) ?? $check($value);
            if ($error === null) {
                return $value;
            }
            $this->out('  ' . $error);
        }
    }

    private function validate(string $value, callable $check, string $source): void {
        $error = $this->syntaxError($value) ?? $check($value);
        if ($error !== null) {
            $this->fail(sprintf('%s: %s', $source, $error));
        }
    }

    /**
     * Values are written as KEY="value"; quotes and line breaks would break
     * the file for bash and PHP.
     */
    private function syntaxError(string $value): ?string {
        return preg_match('/["\r\n]/', $value) ? 'Quotes and line breaks are not allowed.' : null;
    }

    // -----------------------------------------------------------------------
    // Permissions
    // -----------------------------------------------------------------------

    /**
     * Checks as the system user and group: read the INI file, write to
     * logs/, locks/ and the uploads directory. Offers to fix the first three;
     * the uploads directory belongs to WordPress and is only reported.
     */
    private function checkPermissions(string $file, array $values): void {
        $user = $values['WP_SYSTEM_USER'];
        $group = $values['WP_SYSTEM_GROUP'];
        $viaSudo = SystemUser::sudoPrefix($user, $group) !== [];
        $this->out(sprintf('Checked as %s:%s%s.', $user, $group, $viaSudo ? ' (via sudo)' : ''));

        if ($viaSudo && !SystemUser::canRunAs($user, $group)) {
            $this->problem(sprintf(
                'sudo does not allow running as %s:%s (or needs a password that was not given). The launcher needs this; permissions not checked. Run setup as %s.',
                $user,
                $group,
                $user === SystemUser::current() ? 'root' : 'root or as ' . $user
            ));
            return;
        }

        $this->checkPath($file, ['r'], 'read', $group, 0640, $user, $group);
        foreach ([$this->rootDir . '/' . Config::LOG_DIR, $this->rootDir . '/' . Config::LOCK_DIR] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0775)) {
                $this->problem(sprintf('%s does not exist and could not be created.', $dir));
                continue;
            }
            $this->checkPath($dir, ['d', 'w', 'x'], 'write to', $group, 0770, $user, $group);
        }

        $uploads = Config::getUploadsPath($values['WP_PATH']);
        if (!is_dir($uploads)) {
            $this->out(sprintf('Note: %s not found, not checked.', $uploads));
        } elseif (SystemUser::canAccess($user, $group, $uploads, ['d', 'w', 'x'])) {
            $this->out(sprintf('  ok  write to %s', $uploads));
        } else {
            $this->problem(sprintf('%s:%s cannot write to %s. Imported media would fail; check the user and group.', $user, $group, $uploads));
        }
    }

    /**
     * @param string[] $flags     Flags of test(1).
     * @param int      $groupBits Permission bits the group needs (e.g. 0640 gives g+r).
     */
    private function checkPath(string $path, array $flags, string $verb, string $fixGroup, int $groupBits, string $user, string $group): void {
        if (SystemUser::canAccess($user, $group, $path, $flags)) {
            $this->out(sprintf('  ok  %s %s', $verb, $path));
            return;
        }

        $mode = sprintf('g+%s', $groupBits & 0020 ? 'rwx' : 'r');
        $commands = sprintf('chgrp %s %s && chmod %s %s', escapeshellarg($fixGroup), escapeshellarg($path), $mode, escapeshellarg($path));
        $this->out(sprintf('  !!  %s:%s cannot %s %s', $user, $group, $verb, $path));

        if (!$this->confirm(sprintf('Fix it (%s)?', $commands))) {
            $this->problem(sprintf('Not fixed. To fix later: %s', $commands));
            return;
        }

        $perms = @fileperms($path);
        $add = $groupBits & 0020 ? 0070 : 0040;
        if (!@chgrp($path, $fixGroup) || $perms === false || !@chmod($path, ($perms & 07777) | $add)) {
            $this->problem(sprintf('Could not change %s (needs root or the owner and membership in %s). Run as root: %s', $path, $fixGroup, $commands));
            return;
        }
        clearstatcache();

        if (SystemUser::canAccess($user, $group, $path, $flags)) {
            $this->out(sprintf('  ok  %s %s (fixed)', $verb, $path));
        } else {
            $this->problem(sprintf('%s:%s still cannot %s %s; check the parent directories and ACLs.', $user, $group, $verb, $path));
        }
    }

    // -----------------------------------------------------------------------
    // wp-cli.yml
    // -----------------------------------------------------------------------

    /**
     * Offers to load msm-cli.php through wp-cli.yml in the WordPress
     * directory, so that "wp msm-status" works there without the launcher.
     * Creates the file or appends a require block; an existing require list
     * is not changed (no YAML parser before WP-CLI), setup prints the line
     * to add instead. Optional: never counts as a problem.
     */
    private function setupWpCliYml(string $wpPath): void {
        $entry = $this->rootDir . '/msm-cli.php';

        // WP-CLI reads wp-cli.local.yml and wp-cli.yml from the current
        // directory upwards.
        foreach (['wp-cli.local.yml', 'wp-cli.yml'] as $name) {
            $candidate = $wpPath . '/' . $name;
            if (is_readable($candidate) && str_contains((string)file_get_contents($candidate), $entry)) {
                $this->out(sprintf('  ok  %s loads %s; "wp msm-status" works in %s.', $candidate, $entry, $wpPath));
                return;
            }
        }

        $file = $wpPath . '/wp-cli.yml';
        $exists = is_file($file);
        $content = $exists ? (string)@file_get_contents($file) : '';
        $line = "  - '" . str_replace("'", "''", $entry) . "'";

        if ($exists && preg_match('/^require\s*:/m', $content)) {
            $this->out(sprintf('%s has its own require list. To call the commands directly with wp, add this line to it:', $file));
            $this->out($line);
            return;
        }

        if (!$this->wpCliYml) {
            if (!$this->interactive || $this->yes) {
                $this->out(sprintf('Not set up: the commands work through %s only. To call them directly with wp in the WordPress directory, run setup with --wp-cli-yml.', $this->name));
                return;
            }

            $this->out(sprintf('With an entry in %s, "wp msm-status" and "wp msm-import" work directly in %s.', $file, $wpPath));
            $this->out('msm-import called that way checks the process user itself and stops if it differs from the owner of the uploads directory.');
            if (is_dir($wpPath . '/.git')) {
                $this->out('Note: the WordPress directory is a Git working copy; the file may show up as untracked or be removed by a deployment.');
            }
            if (!$this->confirmNo(sprintf('%s %s?', $exists ? 'Extend' : 'Create', $file))) {
                $this->out(sprintf('Not set up: the commands work through %s only.', $this->name));
                return;
            }
        }

        if (!is_writable($exists ? $file : $wpPath)) {
            $this->problem(sprintf('Cannot write %s. Add these lines as a user who can:', $file));
            $this->out('require:');
            $this->out($line);
            return;
        }

        $block = "# rrze-msm-cli: WP-CLI commands msm-status and msm-import (added by bin/msm-cli setup)\nrequire:\n" . $line . "\n";
        if ($exists) {
            if (!@copy($file, $file . '.bak')) {
                $this->problem(sprintf('Could not create the backup %s.bak; %s not changed.', $file, $file));
                return;
            }
            $written = @file_put_contents($file, trim($content) === '' ? $block : rtrim($content) . "\n\n" . $block);
        } else {
            $written = @file_put_contents($file, $block);
            @chmod($file, 0644);
        }

        if ($written === false) {
            $this->problem(sprintf('Could not write %s.', $file));
            return;
        }
        $this->out(sprintf('  ok  %s %s%s', $exists ? 'extended' : 'created', $file, $exists ? sprintf(' (backup: %s.bak)', $file) : ''));
    }

    // -----------------------------------------------------------------------
    // Output and questions
    // -----------------------------------------------------------------------

    private function confirm(string $question): bool {
        if ($this->yes) {
            $this->out($question . ' yes (--yes)');
            return true;
        }

        fwrite(STDOUT, $question . ' [Y/n] ');
        $answer = strtolower(trim((string)fgets(STDIN)));

        return $answer === '' || $answer === 'y' || $answer === 'yes' || $answer === 'j' || $answer === 'ja';
    }

    /**
     * Question with default no; without a terminal or with --yes the
     * caller decides before asking.
     */
    private function confirmNo(string $question): bool {
        fwrite(STDOUT, $question . ' [y/N] ');
        $answer = strtolower(trim((string)fgets(STDIN)));

        return in_array($answer, ['y', 'yes', 'j', 'ja'], true);
    }

    private function section(string $title): void {
        $this->out('');
        $this->out($title);
    }

    private function problem(string $message): void {
        $this->problems++;
        $this->out('Problem: ' . $message);
    }

    private function out(string $line): void {
        fwrite(STDOUT, $line . PHP_EOL);
    }

    private function fail(string $message): never {
        fwrite(STDERR, 'Error: ' . $message . PHP_EOL);
        exit(1);
    }
}
