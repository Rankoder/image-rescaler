<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Images whose type and size read fine from the header but whose content GD cannot decode, used through
 * #[DataProviderExternal]. Both are 150 × 150 px, so they pass every check before the decoding.
 */
final class UndecodableImageData
{
    /**
     * @return iterable<string, array{string, string}> file name and content
     */
    public static function images(): iterable
    {
        $files = new TestFiles();
        $jpeg = (string) file_get_contents($files->jpeg(150, 150));
        $webp = (string) file_get_contents($files->webp(150, 150));
        $files->remove();

        // cut before the start of scan (FF DA): the header is whole, the pixels are missing
        yield 'truncated JPEG' => ['cut.jpg', substr($jpeg, 0, (int) strpos($jpeg, "\xFF\xDA"))];
        yield 'animated WebP' => ['animated.webp', self::animated($webp)];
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
