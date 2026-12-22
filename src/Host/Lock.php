<?php

declare(strict_types=1);

namespace ActiveDrupal\Host;

/**
 * An exclusive, advisory file lock, released when the object is destroyed.
 */
final class Lock
{
    /** @var resource|null */
    private $handle;

    /**
     * @param resource $handle
     */
    private function __construct($handle, public readonly string $file)
    {
        $this->handle = $handle;
    }

    /**
     * @throws LockException when the lock is still held by someone else after $waitSeconds
     */
    public static function acquire(string $file, int $waitSeconds = 0, string $purpose = ''): self
    {
        $directory = dirname($file);
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            throw new LockException(sprintf('Cannot open lock file %s', $file));
        }
        $deadline = microtime(true) + $waitSeconds;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (microtime(true) >= $deadline) {
                $holder = trim((string) stream_get_contents($handle));
                fclose($handle);
                throw new LockException(sprintf(
                    'Another operation is running on this environment%s. Try again when it has finished.',
                    $holder === '' ? '' : ' (' . $holder . ')'
                ));
            }
            usleep(250_000);
        }
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, trim(sprintf('%s pid %d since %s', $purpose, getmypid(), gmdate('Y-m-d H:i:s\Z'))));
        fflush($handle);

        return new self($handle, $file);
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            ftruncate($this->handle, 0);
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
