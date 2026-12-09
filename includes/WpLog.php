<?php

namespace RRZE\MultisiteManager\CLI;

PHP_SAPI === 'cli' || exit;

/**
 * Status and error messages through the logging actions of the RRZE
 * plugins, as used by the RRZE Multisite Manager:
 *
 *     do_action('rrze.log.error|warning|notice|info', string $message, array $context)
 *
 * The actions are only fired in the WordPress context (do_action() exists);
 * without WordPress, or without a plugin listening to the actions
 * (e.g. rrze-log), the calls do nothing.
 *
 * Every entry gets the prefix "RRZE-MSM-CLI <source>:" and the context of
 * the instance (e.g. run_id, site_id), so that entries of one run can be
 * found together.
 */
class WpLog {
    public const PREFIX = 'RRZE-MSM-CLI';

    private const HOOKS = [
        'error' => 'rrze.log.error',
        'warning' => 'rrze.log.warning',
        'notice' => 'rrze.log.notice',
        'info' => 'rrze.log.info',
    ];

    private string $source;
    private array $context;

    /**
     * @param string $source  Name of the tool, e.g. "msm-import".
     * @param array  $context Context added to every entry.
     */
    public function __construct(string $source, array $context = []) {
        $this->source = $source;
        $this->context = $context;
    }

    /**
     * Adds context for all following entries.
     */
    public function addContext(array $context): void {
        $this->context = array_merge($this->context, $context);
    }

    public function getContext(): array {
        return $this->context;
    }

    public static function isAvailable(): bool {
        return function_exists('do_action');
    }

    /**
     * True if a plugin listens to the actions, e.g. rrze-log.
     */
    public static function hasListener(): bool {
        return function_exists('has_action') && has_action(self::HOOKS['error']) !== false;
    }

    public function error(string $message, array $context = []): void {
        $this->log('error', $message, $context);
    }

    public function warning(string $message, array $context = []): void {
        $this->log('warning', $message, $context);
    }

    public function notice(string $message, array $context = []): void {
        $this->log('notice', $message, $context);
    }

    public function info(string $message, array $context = []): void {
        $this->log('info', $message, $context);
    }

    private function log(string $level, string $message, array $context): void {
        if (!self::isAvailable()) {
            return;
        }

        do_action(
            self::HOOKS[$level],
            self::PREFIX . ' ' . $this->source . ': ' . $message,
            array_merge($this->context, $context)
        );
    }
}
