<?php

namespace RRZE\MultisiteManager\CLI\Support;

PHP_SAPI === 'cli' || exit;

/**
 * Explains why a file operation failed, for error messages: the reason of
 * the operating system and the account the process runs as.
 */
class FileError {
    /**
     * Text like "Permission denied; process runs as www-data:www-data".
     * Call it directly after the failed operation (uses error_get_last()).
     */
    public static function reason(): string {
        $error = error_get_last();
        $message = is_array($error) ? (string)($error['message'] ?? '') : '';
        // "fopen(/path): Failed to open stream: Permission denied" -> "Permission denied"
        if (preg_match('/:\s*([^:]+)$/', $message, $match)) {
            $message = trim($match[1]);
        }

        $parts = [];
        if ($message !== '') {
            $parts[] = $message;
        }
        $user = SystemUser::current();
        if ($user !== null) {
            $parts[] = sprintf('process runs as %s:%s', $user, SystemUser::currentGroup() ?? '?');
        }

        return implode('; ', $parts);
    }
}
