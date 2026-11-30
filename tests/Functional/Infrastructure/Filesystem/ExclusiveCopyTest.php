<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Filesystem;

use App\Infrastructure\Filesystem\ExclusiveCopy;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestFiles;

final class ExclusiveCopyTest extends TestCase
{
    private TestFiles $sources;
    private TestFiles $target;

    protected function setUp(): void
    {
        $this->sources = new TestFiles();
        $this->target = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->sources->remove();
        $this->target->remove();
    }

    public function testCopiesFileToFreeNameAndLeavesNoPartialBehind(): void
    {
        $source = $this->sources->withContent('image', 'new.jpg');

        $this->assertTrue((new ExclusiveCopy())->create($source, $this->target->directory(), 'new_v1.jpg'));
        $this->assertStringEqualsFile($this->target->directory() . '/new_v1.jpg', 'image');
        $this->assertSame([], $this->hiddenFiles());
    }

    public function testReturnsFalseWhenNameIsTakenAndKeepsExistingFileWithoutLeavingPartial(): void
    {
        $existing = $this->target->withContent('original', 'new_v1.jpg');
        $source = $this->sources->withContent('replacement', 'new.jpg');

        $this->assertFalse((new ExclusiveCopy())->create($source, $this->target->directory(), 'new_v1.jpg'));
        $this->assertStringEqualsFile($existing, 'original');
        $this->assertSame([], $this->hiddenFiles());
    }

    public function testThrowsWhenSourceFileDoesNotExist(): void
    {
        $this->expectException(RuntimeException::class);

        (new ExclusiveCopy())->create($this->sources->directory() . '/missing.jpg', $this->target->directory(), 'new_v1.jpg');
    }

    /**
     * @return list<string>
     */
    private function hiddenFiles(): array
    {
        $entries = array_diff(scandir($this->target->directory()) ?: [], ['.', '..']);

        return array_values(array_filter(
            $entries,
            static fn(string $name): bool => str_starts_with($name, '.'),
        ));
    }
}
