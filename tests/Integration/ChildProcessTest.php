<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AppTestCase;
use Tests\Support\TestFiles;

/**
 * Operations in processes of their own (tests/Support/child.php): racing writers, and the largest images within the
 * production memory limit from docker/php.ini, so the result does not depend on the host's php.ini.
 */
final class ChildProcessTest extends AppTestCase
{
    private const string CHILD = __DIR__ . '/../Support/child.php';

    /**
     * @return iterable<string, array{string, 'png'|'jpeg', int, int}>
     */
    public static function largestImages(): iterable
    {
        yield 'cover PNG to 60x40' => ['cover', 'png', 60, 40];
        yield 'cover PNG to 5000x5000' => ['cover', 'png', 5000, 5000];
        yield 'reencode 5000x5000 PNG' => ['reencode', 'png', 5000, 5000];
        yield 'reencode 5000x5000 rotated JPEG' => ['reencode', 'jpeg', 5000, 5000];
    }

    #[DataProvider('largestImages')]
    public function testProcessesTheLargestImagesWithinTheProductionMemoryLimit(string $operation, string $type, int $width, int $height): void
    {
        preg_match('/^memory_limit\s*=\s*(\S+)/m', (string) file_get_contents(__DIR__ . '/../../docker/php.ini'), $limit);
        $memoryLimit = $limit[1] ?? self::fail('memory_limit is missing from docker/php.ini');

        [[$exitCode, $output, $errors]] = self::runProcesses(
            [[PHP_BINARY, '-d', 'memory_limit=' . $memoryLimit, self::CHILD, $operation, $this->files->directory(), $type, (string) $width, (string) $height]],
        );

        $this->assertSame(0, $exitCode, $errors);
        $size = getimagesize($output);
        $this->assertNotFalse($size);
        $this->assertSame([$width, $height, 'image/' . $type], [$size[0], $size[1], $size['mime']]);
    }

    public function testUploadsUnderTheSameNameAtTheSameMomentNeverOverwriteEachOther(): void
    {
        mkdir($this->storage);

        $names = $this->race(16, 'store', $this->storage, 'thumb.jpg');

        $this->assertCount(16, array_unique($names), 'Two uploads were given the same name.');
        $this->assertCount(16, $this->storedFiles(), 'An upload overwrote another one.');
    }

    public function testOnlyOneOfRacingAddsFitsTheLimitOfTenImages(): void
    {
        for ($i = 1; $i <= 9; $i++) {
            $this->files->add("storage/input/image_{$i}.jpg", TestFiles::image('jpeg', 60, 40));
        }

        $outcomes = $this->race(8, 'add', $this->input, 'new_%d.jpg');

        $this->assertEquals(['Added' => 1, 'LimitReached' => 7], array_count_values($outcomes), 'More than one add fitted the limit.');
        $this->assertCount(10, glob($this->input . '/*') ?: []);
    }

    /**
     * @return list<string> what each process printed
     */
    private function race(int $processes, string $operation, string $directory, string $name): array
    {
        $source = $this->files->add('source.jpg', TestFiles::image('jpeg', 60, 40));
        $startAt = (string) (microtime(true) + 1.5);

        $commands = array_map(
            static fn(int $i): array => [PHP_BINARY, self::CHILD, $operation, $directory, $source, sprintf($name, $i), $startAt],
            range(1, $processes),
        );

        $results = self::runProcesses($commands);
        foreach ($results as [$exitCode, , $errors]) {
            $this->assertSame(0, $exitCode, $errors);
        }

        return array_column($results, 1);
    }
}
