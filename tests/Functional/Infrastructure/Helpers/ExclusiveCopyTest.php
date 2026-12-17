<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Helpers;

use App\Infrastructure\Helpers\ExclusiveCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AppTestCase;

final class ExclusiveCopyTest extends AppTestCase
{
    /**
     * @return iterable<string, array{array<string, string>, bool, string}>
     */
    public static function targets(): iterable
    {
        yield 'copies to a free name and leaves no partial behind' => [[], true, 'new'];
        yield 'a taken name keeps its file and leaves no partial behind' => [['photo_v1.jpg' => 'original'], false, 'original'];
    }

    /**
     * @param array<string, string> $stored
     */
    #[DataProvider('targets')]
    public function testCopiesOnlyToAFreeName(array $stored, bool $isCopied, string $content): void
    {
        mkdir($this->storage);
        foreach ($stored as $name => $storedContent) {
            $this->files->add('storage/' . $name, $storedContent);
        }

        $this->assertSame($isCopied, (new ExclusiveCopy())->create($this->files->add('new.jpg', 'new'), $this->storage, 'photo_v1.jpg'));
        $this->assertSame(['.', '..', 'photo_v1.jpg'], scandir($this->storage));
        $this->assertStringEqualsFile($this->storage . '/photo_v1.jpg', $content);
    }

    public function testAMissingSourceIsAFailure(): void
    {
        $this->expectException(RuntimeException::class);

        (new ExclusiveCopy())->create($this->files->directory() . '/missing.jpg', $this->files->directory(), 'photo_v1.jpg');
    }
}
