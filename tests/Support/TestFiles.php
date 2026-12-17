<?php

declare(strict_types=1);

namespace Tests\Support;

use RuntimeException;

/**
 * A temporary directory of test files, removed with everything in it, and the images the files are made of.
 */
final class TestFiles
{
    // An EXIF block with a GPS tag, the marker the metadata tests look for
    private const string EXIF = "Exif\x00\x00II*\x00\x08\x00\x00\x00\x00\x00\x00\x00GPSLatitude";

    private readonly string $directory;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('image_rescaler_test_', true);
        mkdir($this->directory);
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Writes the file under a path relative to the directory, with the subdirectories the path names.
     */
    public function add(string $name, string $content = ''): string
    {
        $path = $this->directory . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * Symlinks are removed as links, never followed, so nothing outside the directory is touched.
     */
    public function remove(): void
    {
        self::removeTree($this->directory);
    }

    /**
     * Left half red, right half blue, so a crop from the centre can be told apart from a squeeze.
     *
     * @param 'jpeg'|'png'|'webp'|'gif' $type
     */
    public static function image(string $type = 'jpeg', int $width = 150, int $height = 150): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height)) ?: throw new RuntimeException('Cannot create an image');
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, (int) imagecolorallocate($image, 0, 0, 255));

        ob_start();
        match ($type) {
            'jpeg' => imagejpeg($image),
            'png' => imagepng($image),
            'webp' => imagewebp($image),
            'gif' => imagegif($image),
        };

        return (string) ob_get_clean();
    }

    /**
     * The image with a GPS tag in its metadata: an EXIF segment in a JPEG, a tEXt chunk in a PNG, an EXIF chunk in a WebP.
     *
     * @param 'jpeg'|'png'|'webp' $type
     */
    public static function withMetadata(string $type, int $width, int $height): string
    {
        $raw = self::image($type, $width, $height);

        return match ($type) {
            'jpeg' => self::withApp1($raw, self::EXIF),
            // the 8-byte signature and the 25-byte IHDR chunk come first
            'png' => substr($raw, 0, 33) . self::pngChunk('tEXt', "Comment\x00GPSLatitude 52.2297") . substr($raw, 33),
            'webp' => self::extendedWebp($raw, $width, $height),
        };
    }

    /**
     * A JPEG with an EXIF Orientation tag, numeric or, as some cameras write it, ASCII.
     */
    public static function rotatedJpeg(int $width, int $height, int|string $orientation): string
    {
        $entry = is_int($orientation)
            ? pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            : pack('vvV', 0x0112, 2, strlen($orientation) + 1) . str_pad($orientation . "\x00", 4, "\x00");

        return self::withApp1(self::image('jpeg', $width, $height), "Exif\x00\x00II*\x00\x08\x00\x00\x00" . pack('v', 1) . $entry . pack('V', 0));
    }

    /**
     * Runs the action as www-data when the tests run as root (the dev container), so a file without permission bits
     * is really unreadable there.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    public static function asUnprivileged(callable $action): mixed
    {
        if (posix_geteuid() !== 0) {
            return $action();
        }

        $user = posix_getpwnam('www-data') ?: throw new RuntimeException('There is no www-data user to run the action as.');
        posix_setegid($user['gid']);
        posix_seteuid($user['uid']);
        try {
            return $action();
        } finally {
            posix_seteuid(0);
            posix_setegid(0);
        }
    }

    // LEGACY-BEGIN
    public function jpeg(int $width, int $height, string $name = 'image.jpg'): string
    {
        return $this->add($name, self::image('jpeg', $width, $height));
    }

    public function png(int $width, int $height, string $name = 'image.png'): string
    {
        return $this->add($name, self::image('png', $width, $height));
    }

    public function webp(int $width, int $height, string $name = 'image.webp'): string
    {
        return $this->add($name, self::image('webp', $width, $height));
    }

    public function gif(int $width, int $height, string $name = 'image.gif'): string
    {
        return $this->add($name, self::image('gif', $width, $height));
    }

    public function withContent(string $content, string $name): string
    {
        return $this->add($name, $content);
    }

    public function jpegWithExif(int $width, int $height, string $name = 'exif.jpg'): string
    {
        return $this->add($name, self::withMetadata('jpeg', $width, $height));
    }

    public function pngWithText(int $width, int $height, string $name = 'text.png'): string
    {
        return $this->add($name, self::withMetadata('png', $width, $height));
    }

    public function webpWithExif(int $width, int $height, string $name = 'exif.webp'): string
    {
        return $this->add($name, self::withMetadata('webp', $width, $height));
    }

    public function jpegWithOrientation(int $width, int $height, int|string $orientation, string $name = 'oriented.jpg'): string
    {
        return $this->add($name, self::rotatedJpeg($width, $height, $orientation));
    }

    public function oversizedJpeg(int $bytes, string $name = 'big.jpg'): string
    {
        return $this->add($name, self::image('jpeg', 100, 100) . str_repeat("\0", $bytes));
    }
    // LEGACY-END

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::removeTree($path . '/' . $entry);
        }
        rmdir($path);
    }

    private static function withApp1(string $jpeg, string $payload): string
    {
        return substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload . substr($jpeg, 2);
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    // The extended format, the way cameras write it: VP8X with flag 0x08 announcing the EXIF chunk
    private static function extendedWebp(string $webp, int $width, int $height): string
    {
        $header = 'VP8X' . pack('V', 10) . "\x08\x00\x00\x00"
            . substr(pack('V', $width - 1), 0, 3) . substr(pack('V', $height - 1), 0, 3);
        // the bytes after the 12-byte RIFF header are the image chunk GD wrote
        $chunks = $header . substr($webp, 12)
            . 'EXIF' . pack('V', strlen(self::EXIF)) . self::EXIF . str_repeat("\x00", strlen(self::EXIF) % 2);

        return 'RIFF' . pack('V', strlen($chunks) + 4) . 'WEBP' . $chunks;
    }
}
