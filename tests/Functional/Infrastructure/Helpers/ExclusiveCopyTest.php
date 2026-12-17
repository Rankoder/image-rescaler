<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Helpers;

use App\Infrastructure\Helpers\ExclusiveCopy;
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

    public function testCopiesToAFreeNameAndLeavesNoPartialBehind(): void
    {
        $this->assertTrue((new ExclusiveCopy())->create($this->sources->withContent('new', 'new.jpg'), $this->target->directory(), 'photo_v1.jpg'));
        $this->assertSame(['.', '..', 'photo_v1.jpg'], scandir($this->target->directory()));
        $this->assertStringEqualsFile($this->target->directory() . '/photo_v1.jpg', 'new');
    }

    public function testATakenNameKeepsItsFileAndLeavesNoPartialBehind(): void
    {
        $this->target->withContent('original', 'photo_v1.jpg');

        $this->assertFalse((new ExclusiveCopy())->create($this->sources->withContent('new', 'new.jpg'), $this->target->directory(), 'photo_v1.jpg'));
        $this->assertSame(['.', '..', 'photo_v1.jpg'], scandir($this->target->directory()));
        $this->assertStringEqualsFile($this->target->directory() . '/photo_v1.jpg', 'original');
    }

    public function testAMissingSourceIsAFailure(): void
    {
        $this->expectException(RuntimeException::class);

        (new ExclusiveCopy())->create($this->sources->directory() . '/missing.jpg', $this->target->directory(), 'photo_v1.jpg');
    }
}
