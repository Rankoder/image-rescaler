<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Domain\Interfaces\ImageLibrary;
use Tests\Support\HttpKernelTestCase;

/**
 * Eight processes add a different image to an input directory with nine images, all at the same moment:
 * exactly one of them fits the limit of ten.
 */
final class ImageLimitRaceTest extends HttpKernelTestCase
{
    private const int PROCESSES = 8;
    private const int LIMIT = 10;

    protected function setUp(): void
    {
        parent::setUp();

        for ($i = 1; $i <= self::LIMIT - 1; $i++) {
            $this->files->jpeg(60, 40, "storage/input/image_{$i}.jpg");
        }
    }

    public function testOnlyOneOfRacingAddsFitsTheLimit(): void
    {
        $source = $this->files->jpeg(60, 40, 'new.jpg');
        $startAt = (string) (microtime(true) + 1.5);

        $processes = [];
        for ($i = 1; $i <= self::PROCESSES; $i++) {
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/../Support/add-image-once.php', $this->input, $source, "new_{$i}.jpg", $startAt, (string) self::LIMIT],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $outcomes = [];
        foreach ($processes as [$process, $pipes]) {
            $outcomes[] = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($process), $errors);
        }

        $counts = array_count_values($outcomes);
        $this->assertSame(1, $counts['Added'] ?? 0, 'More than one add fitted the limit.');
        $this->assertSame(self::PROCESSES - 1, $counts['LimitReached'] ?? 0);
        self::bootKernel();
        $library = self::getContainer()->get(ImageLibrary::class);
        $this->assertInstanceOf(ImageLibrary::class, $library);
        $this->assertCount(self::LIMIT, $library->names());
    }
}
