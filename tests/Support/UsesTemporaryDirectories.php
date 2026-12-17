<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Points STORAGE_DIR and INPUT_DIR at temporary directories for one kernel test. Call it before the kernel boots,
 * because the services read the variables when they are first used, and restore the previous values afterwards.
 */
trait UsesTemporaryDirectories
{
    /** @var array{array<int|string, mixed>, array<int|string, mixed>}|null */
    private ?array $environmentBeforeTest = null;

    protected function useTemporaryDirectories(string $storage, string $input): void
    {
        $this->environmentBeforeTest ??= [$_ENV, $_SERVER];
        $_ENV['STORAGE_DIR'] = $_SERVER['STORAGE_DIR'] = $storage;
        $_ENV['INPUT_DIR'] = $_SERVER['INPUT_DIR'] = $input;
    }

    protected function restoreTemporaryDirectories(): void
    {
        if ($this->environmentBeforeTest === null) {
            return;
        }

        [$_ENV, $_SERVER] = $this->environmentBeforeTest;
        $this->environmentBeforeTest = null;
    }
}
