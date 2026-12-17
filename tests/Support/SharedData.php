<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Rows used by more than one test class, through #[DataProviderExternal].
 */
final class SharedData
{
    /**
     * Images whose type and size read fine from the header (150 × 150 px) but whose content GD cannot decode.
     *
     * @return iterable<string, array{string, string}> the file name and the content
     */
    public static function undecodableImages(): iterable
    {
        $jpeg = TestFiles::image('jpeg');
        // cut before the start of scan (FF DA): the header is whole, the pixels are missing
        yield 'truncated JPEG' => ['cut.jpg', substr($jpeg, 0, (int) strpos($jpeg, "\xFF\xDA"))];
        yield 'animated WebP' => ['animated.webp', self::animated(TestFiles::image('webp'))];
    }

    /**
     * Files that /upload and /images both reject: what differs from a valid 150 × 150 photo.jpg, and the answer.
     *
     * @return iterable<string, array<string, mixed>>
     */
    public static function rejectedFiles(): iterable
    {
        $unsupported = [['file', 'unsupported_type']];

        yield 'empty file' => ['content' => '', 'errors' => [['file', 'empty']]];
        yield 'file over 5 MB' => ['content' => TestFiles::image() . str_repeat("\0", 5 * 1024 * 1024), 'errors' => [['file', 'too_large']]];
        yield 'GIF' => ['content' => TestFiles::image('gif'), 'clientFilename' => 'photo.gif', 'errors' => $unsupported];
        yield 'GIF polyglot named .jpg' => ['content' => "GIF89a\x01\x00\x01\x00<?php system(\$_GET['c']); ?>", 'errors' => $unsupported];
        yield 'PNG named .jpg' => ['content' => TestFiles::image('png'), 'errors' => [['file', 'extension_mismatch']]];
        yield 'file over 5000 px wide' => ['content' => TestFiles::image('jpeg', 5001, 1), 'errors' => [['file', 'dimensions_too_large']]];
        yield 'upload over the PHP upload limit' => ['uploadError' => UPLOAD_ERR_INI_SIZE, 'errors' => [['file', 'too_large']]];
        yield 'upload over the PHP form limit' => ['uploadError' => UPLOAD_ERR_FORM_SIZE, 'errors' => [['file', 'too_large']]];
        yield 'no file sent' => ['uploadError' => UPLOAD_ERR_NO_FILE, 'errors' => [['file', 'required']]];
        yield 'partly uploaded file' => ['uploadError' => UPLOAD_ERR_PARTIAL, 'status' => 400, 'errors' => [[null, 'malformed_request']]];
        foreach (self::undecodableImages() as $name => [$clientFilename, $content]) {
            yield $name => ['content' => $content, 'clientFilename' => $clientFilename, 'errors' => $unsupported];
        }
    }

    // Two frames of the image GD wrote, in the extended format with the animation flag
    private static function animated(string $webp): string
    {
        $side = substr(pack('V', 149), 0, 3);
        $chunk = static fn(string $id, string $data): string => $id . pack('V', strlen($data)) . $data . str_repeat("\0", strlen($data) % 2);
        // the bytes after the 12-byte RIFF header are the image chunk GD wrote
        $frame = $chunk('ANMF', str_repeat("\0", 6) . $side . $side . "\x64\0\0\0" . substr($webp, 12));
        $chunks = 'WEBP' . $chunk('VP8X', "\x02\0\0\0" . $side . $side) . $chunk('ANIM', str_repeat("\0", 6)) . $frame . $frame;

        return 'RIFF' . pack('V', strlen($chunks)) . $chunks;
    }
}
