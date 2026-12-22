<?php

declare(strict_types=1);

namespace ActiveDrupal\Tests;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Gives a test its own temporary directory, removed afterwards.
 */
trait TempDirTrait
{
    private ?string $tempDir = null;

    protected function tempDir(): string
    {
        if ($this->tempDir === null) {
            $base = sys_get_temp_dir() . '/active-drupal-test-' . bin2hex(random_bytes(6));
            mkdir($base, 0700, true);
            $this->tempDir = (string) realpath($base);
        }

        return $this->tempDir;
    }

    protected function tearDown(): void
    {
        if ($this->tempDir !== null) {
            (new Filesystem())->remove($this->tempDir);
            $this->tempDir = null;
        }
        parent::tearDown();
    }
}
