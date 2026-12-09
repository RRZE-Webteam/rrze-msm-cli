<?php

namespace RRZE\MultisiteManager\CLI\Support;

PHP_SAPI === 'cli' || exit;

/**
 * Lock file in the lock directory of the project, based on flock().
 *
 * The lock is held as long as the file handle is open. If the process ends
 * unexpectedly, the operating system releases it; a lock file left behind
 * does not block the next run. The file contains information about the
 * holder (JSON) for the message shown to a blocked run.
 */
class Lock {
    /** @var resource|null */
    private $handle = null;
    private string $file;

    /**
     * @param string $directory Lock directory.
     * @param string $name      Name of the lock, e.g. "msm-import-site42".
     */
    public function __construct(string $directory, string $name) {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);
        $this->file = rtrim($directory, '/') . '/' . $name . '.lock';
    }

    public function __destruct() {
        $this->release();
    }

    public function getFile(): string {
        return $this->file;
    }

    public function isHeld(): bool {
        return is_resource($this->handle);
    }

    /**
     * Acquires the lock without waiting.
     *
     * @param array $info Information about the holder, written to the file.
     * @return bool False if another process holds the lock.
     * @throws \RuntimeException If the lock file cannot be created.
     */
    public function acquire(array $info = []): bool {
        if ($this->isHeld()) {
            return true;
        }

        $directory = dirname($this->file);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Lock directory %s cannot be created (%s).', $directory, FileError::reason()));
        }

        // A few attempts: the file may be removed by the previous holder
        // between fopen() and flock().
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $handle = @fopen($this->file, 'c+');
            if ($handle === false) {
                throw new \RuntimeException(sprintf('Lock file %s cannot be opened (%s).', $this->file, FileError::reason()));
            }

            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                return false;
            }

            // Make sure the locked file is still the one at the path.
            clearstatcache(true, $this->file);
            $onDisk = @stat($this->file);
            $locked = fstat($handle);
            if ($onDisk !== false && $locked !== false && $onDisk['ino'] === $locked['ino'] && $onDisk['dev'] === $locked['dev']) {
                ftruncate($handle, 0);
                rewind($handle);
                fwrite($handle, (string)json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
                fflush($handle);
                $this->handle = $handle;

                return true;
            }

            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return false;
    }

    /**
     * Releases the lock and removes the lock file.
     */
    public function release(): void {
        if (!$this->isHeld()) {
            return;
        }

        // Remove the file while it is still locked, so that no other
        // process locks a file that is about to disappear.
        @unlink($this->file);
        flock($this->handle, LOCK_UN);
        fclose($this->handle);
        $this->handle = null;
    }

    /**
     * Information written by the current holder, or null.
     */
    public function readInfo(): ?array {
        $content = @file_get_contents($this->file);
        if ($content === false || trim($content) === '') {
            return null;
        }

        $info = json_decode($content, true);

        return is_array($info) ? $info : null;
    }
}
