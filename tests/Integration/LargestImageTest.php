<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;

/**
 * The largest images the service accepts, processed in their own processes with a booted kernel and the
 * production memory limit from docker/php.ini, so the result does not depend on the host's php.ini.
 */
final class LargestImageTest extends TestCase
{
    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    /**
     * @return iterable<string, array{string, int, int, string}>
     */
    public static function operations(): iterable
    {
        yield 'cover PNG to 60x40' => ['cover-small', 60, 40, 'image/png'];
        yield 'cover PNG to 5000x5000' => ['cover-full', 5000, 5000, 'image/png'];
        yield 'reencode 5000x5000 PNG' => ['reencode-png', 5000, 5000, 'image/png'];
        yield 'reencode 5000x5000 rotated JPEG' => ['reencode-rotated-jpeg', 5000, 5000, 'image/jpeg'];
    }

    #[DataProvider('operations')]
    public function testProcessesTheLargestImagesWithinTheProductionMemoryLimit(
        string $mode,
        int $expectedWidth,
        int $expectedHeight,
        string $expectedMime,
    ): void {
        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=' . $this->productionMemoryLimit(), __DIR__ . '/../Support/crop-largest-png.php', $this->files->directory(), $mode],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), $errors);
        $size = getimagesize($output);
        $this->assertNotFalse($size);
        $this->assertSame([$expectedWidth, $expectedHeight, $expectedMime], [$size[0], $size[1], $size['mime']]);
    }

    private function productionMemoryLimit(): string
    {
        $ini = (string) file_get_contents(__DIR__ . '/../../docker/php.ini');
        if (preg_match('/^memory_limit\s*=\s*(\S+)/m', $ini, $matches) !== 1) {
            self::fail('memory_limit is missing from docker/php.ini');
        }

        return $matches[1];
    }
}
