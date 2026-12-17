<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Services;

use App\Application\Services\FindStoredFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\StoredFileReader;
use App\Domain\ValueObjects\StoredFileInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FindStoredFileTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function names(): iterable
    {
        yield 'a good name is asked of the reader and its answer is returned' => ['thumb_v1.jpg', true];
        yield 'an absent image is null when the reader has none either' => ['missing.png', false];
        yield 'the maximum name length is asked of' => [str_repeat('a', 200) . '.jpg', true];
        yield 'one character over the maximum length' => [str_repeat('a', 201) . '.jpg', false];
        yield 'JPEG extension, which is not the canonical one' => ['thumb.jpeg', false];
        yield 'newline at the end' => ["thumb.jpg\n", false];
        yield 'partial file of the writer' => ['.0123456789abcdef-thumb_v1.jpg', false];
        yield 'parent directory' => ['../thumb.jpg', false];
        yield 'other extension' => ['notes.txt', false];
        yield 'no extension' => ['thumb', false];
        yield 'empty name' => ['', false];
    }

    #[DataProvider('names')]
    public function testFindsOnlyAStoredImageUnderAGoodName(string $name, bool $isFound): void
    {
        // The reader holds a file under every name but missing.png, so any other null comes from the name rules
        $reader = new class implements StoredFileReader {
            public function find(string $name): ?StoredFileInfo
            {
                return $name === 'missing.png' ? null : new StoredFileInfo('/storage/' . $name, ImageFormat::Jpeg);
            }
        };

        $found = (new FindStoredFile($reader))->handle($name);

        $this->assertEquals($isFound ? new StoredFileInfo('/storage/' . $name, ImageFormat::Jpeg) : null, $found);
    }
}
