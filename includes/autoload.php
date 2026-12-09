<?php

/**
 * Autoloader for the classes of rrze-msm-cli.
 *
 * Maps RRZE\MultisiteManager\CLI\Foo\Bar to includes/Foo/Bar.php.
 */

namespace RRZE\MultisiteManager\CLI;

PHP_SAPI === 'cli' || exit;

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    $length = strlen($prefix);

    if (strncmp($class, $prefix, $length) !== 0) {
        return;
    }

    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, $length)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
