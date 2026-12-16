<?php

declare(strict_types=1);

namespace Tests\Unit\Application\Services;

use App\Application\Services\FindStoredFile;
use App\Domain\Enums\ImageFormat;
use App\Domain\ValueObjects\StoredFileInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RecordingStoredFileReader;

final class FindStoredFileTest extends TestCase
{
    public function testAGoodNameIsAskedOfTheReaderAndItsAnswerIsReturned(): void
    {
        $found = new StoredFileInfo('/storage/thumb_v1.jpg', ImageFormat::Jpeg);
        $reader = new RecordingStoredFileReader($found);

        $this->assertSame($found, (new FindStoredFile($reader))->handle('thumb_v1.jpg'));
        $this->assertSame(['thumb_v1.jpg'], $reader->asked);
    }

    public function testAnAbsentImageIsNullWhenTheReaderHasNoneEither(): void
    {
        $reader = new RecordingStoredFileReader(null);

        $this->assertNull((new FindStoredFile($reader))->handle('missing.png'));
        $this->assertSame(['missing.png'], $reader->asked);
    }

    public function testTheMaximumNameLengthIsAskedOf(): void
    {
        $name = str_repeat('a', 200) . '.jpg';
        $reader = new RecordingStoredFileReader(null);

        (new FindStoredFile($reader))->handle($name);

        $this->assertSame([$name], $reader->asked);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesTheReaderIsNeverAsked(): iterable
    {
        yield 'one character over the maximum length' => [str_repeat('a', 201) . '.jpg'];
        yield 'JPEG extension, which is not the canonical one' => ['thumb.jpeg'];
        yield 'newline at the end' => ["thumb.jpg\n"];
        yield 'partial file of the writer' => ['.0123456789abcdef-thumb_v1.jpg'];
        yield 'parent directory' => ['../thumb.jpg'];
        yield 'other extension' => ['notes.txt'];
        yield 'no extension' => ['thumb'];
        yield 'empty name' => [''];
    }

    #[DataProvider('namesTheReaderIsNeverAsked')]
    public function testANameThatCannotBeAStoredImageIsNullWithoutAskingTheReader(string $name): void
    {
        $reader = new RecordingStoredFileReader(new StoredFileInfo('/storage/thumb.jpg', ImageFormat::Jpeg));

        $this->assertNull((new FindStoredFile($reader))->handle($name));
        $this->assertSame([], $reader->asked);
    }
}
