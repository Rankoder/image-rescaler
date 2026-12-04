<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Application\Validation\NameRule;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use App\Infrastructure\Helpers\ExclusiveCopy;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;

/**
 * Eight processes add a different image to an input directory with nine images, all at the same moment:
 * exactly one of them fits the limit of ten.
 */
final class ImageLimitRaceTest extends TestCase
{
    private const int PROCESSES = 8;
    private const int LIMIT = 10;

    private TestFiles $files;
    private string $input;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->input = Wiring::forDirectory($this->files->directory())->config()->inputDirectory;
        for ($i = 1; $i <= self::LIMIT - 1; $i++) {
            $this->files->jpeg(60, 40, "storage/input/image_{$i}.jpg");
        }
    }

    protected function tearDown(): void
    {
        $this->files->remove();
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
        $this->assertCount(self::LIMIT, (new InputDirectory($this->input, new ExclusiveCopy(), new NameRule()))->names());
    }
}
