<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestFiles;

final class RemovePartialsScriptTest extends TestCase
{
    private TestFiles $sources;
    private TestFiles $storage;

    protected function setUp(): void
    {
        $this->sources = new TestFiles();
        $this->storage = new TestFiles();
    }

    protected function tearDown(): void
    {
        $inputDir = $this->storage->directory() . '/input';
        foreach (glob($inputDir . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        if (is_dir($inputDir)) {
            rmdir($inputDir);
        }

        foreach (glob($this->storage->directory() . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (is_link($path)) {
                unlink($path);
            }
        }

        $this->sources->remove();
        $this->storage->remove();
    }

    public function testRemovesPartialFilesAndKeepsOtherFilesAndSymlinks(): void
    {
        mkdir($this->storage->directory() . '/input');

        $rootPartial = $this->storage->withContent('stale', '.0123456789abcdef-old_v1.jpg');
        $inputPartial = $this->storage->withContent('stale', 'input/.fedcba9876543210-old.jpg');
        $lock = $this->storage->withContent('', '.lock');
        $gitkeep = $this->storage->withContent('keep', '.gitkeep');
        $shortPrefix = $this->storage->withContent('keep', '.1234-photo.jpg');
        $storedImage = $this->storage->withContent('image', 'new_v1.jpg');
        $inputImage = $this->storage->withContent('image', 'input/landscape.jpg');

        $symlinkTarget = $this->sources->withContent('outside', 'outside.jpg');
        $symlinkPartial = $this->storage->directory() . '/.aaaaaaaaaaaaaaaa-link.jpg';
        symlink($symlinkTarget, $symlinkPartial);

        $this->runScript($this->storage->directory());

        $this->assertFileDoesNotExist($rootPartial);
        $this->assertFileDoesNotExist($inputPartial);
        $this->assertFileExists($lock);
        $this->assertFileExists($gitkeep);
        $this->assertFileExists($shortPrefix);
        $this->assertFileExists($storedImage);
        $this->assertFileExists($inputImage);
        $this->assertTrue(is_link($symlinkPartial));
        $this->assertFileExists($symlinkTarget);
    }

    public function testExitsWithZeroWhenTheDirectoryDoesNotExist(): void
    {
        $this->runScript($this->storage->directory() . '/missing');
    }

    private function runScript(string $directory): void
    {
        $script = dirname(__DIR__, 2) . '/docker/remove-partials.sh';
        $process = proc_open(
            ['sh', $script, $directory],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
        $this->assertSame('', $output);
        $this->assertSame('', $errors);
    }
}
