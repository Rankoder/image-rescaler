<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;

/**
 * The largest PNG the service accepts, cropped in a process of its own with the production memory limit
 * from docker/php.ini, so the result does not depend on the host's php.ini.
 */
final class LargestImageTest extends TestCase
{
    private const string MEMORY_LIMIT = '256M';

    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testCropsTheLargestPngWithinTheProductionMemoryLimit(): void
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=' . self::MEMORY_LIMIT, __DIR__ . '/../Support/crop-largest-png.php', $this->files->directory()],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $size = getimagesize($output);
        $this->assertNotFalse($size);
        $this->assertSame([60, 40, 'image/png'], [$size[0], $size[1], $size['mime']]);
    }
}
