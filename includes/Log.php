<?php

namespace RRZE\MultisiteManager\CLI;

PHP_SAPI === 'cli' || exit;

use RRZE\MultisiteManager\CLI\Support\FileError;

/**
 * Simple log file in the log directory of the project.
 */
class Log {
    /** @var resource|null */
    private $handle = null;
    private string $file;

    /**
     * @throws \RuntimeException If the log file cannot be opened.
     */
    public function __construct(string $directory, string $name) {
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Log directory %s cannot be created (%s).', $directory, FileError::reason()));
        }

        $this->file = rtrim($directory, '/') . '/' . $name . '-' . date('Ymd-His') . '.log';
        $handle = @fopen($this->file, 'ab');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Log file %s cannot be opened (%s).', $this->file, FileError::reason()));
        }
        $this->handle = $handle;
    }

    public function __destruct() {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    public function getFile(): string {
        return $this->file;
    }

    /**
     * Writes a line with timestamp.
     */
    public function write(string $message): void {
        $this->raw('[' . date('Y-m-d H:i:s') . '] ' . rtrim($message, "\n") . "\n");
    }

    /**
     * Writes text unchanged, e.g. output of a subprocess.
     */
    public function raw(string $text): void {
        if (is_resource($this->handle)) {
            fwrite($this->handle, $text);
        }
    }
}
