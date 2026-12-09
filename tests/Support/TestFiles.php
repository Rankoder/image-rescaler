<?php

declare(strict_types=1);

namespace Tests\Support;

use GdImage;
use RuntimeException;

/**
 * Creates test files in a temporary directory of its own and removes them with it.
 * Names may contain subdirectories that already exist, such as 'storage/input/photo.jpg'.
 */
final class TestFiles
{
    // An EXIF block with a GPS tag, the marker the metadata tests look for
    private const string EXIF_PAYLOAD = "Exif\x00\x00II*\x00\x08\x00\x00\x00\x00\x00\x00\x00GPSLatitude";

    private readonly string $directory;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . '/' . uniqid('image_rescaler_test_', true);
        if (!mkdir($this->directory) && !is_dir($this->directory)) {
            throw new RuntimeException('Cannot create ' . $this->directory);
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function jpeg(int $width, int $height, string $name = 'image.jpg'): string
    {
        $path = $this->path($name);
        imagejpeg($this->canvas($width, $height), $path);

        return $path;
    }

    /**
     * A valid JPEG with an APP1 EXIF/GPS segment injected right after the SOI marker.
     */
    public function jpegWithExif(int $width, int $height, string $name = 'exif.jpg'): string
    {
        return $this->injectJpegApp1($this->jpeg($width, $height, $name), self::EXIF_PAYLOAD);
    }

    /**
     * A valid JPEG with an EXIF IFD0 Orientation tag (0x0112) injected right after the SOI marker.
     */
    public function jpegWithOrientation(int $width, int $height, int|string $orientation, string $name = 'oriented.jpg'): string
    {
        $entry = is_int($orientation)
            ? pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            : pack('vvV', 0x0112, 2, strlen($orientation) + 1) . str_pad($orientation . "\x00", 4, "\x00");
        $payload = "Exif\x00\x00II*\x00\x08\x00\x00\x00" . pack('v', 1) . $entry . pack('V', 0);

        return $this->injectJpegApp1($this->jpeg($width, $height, $name), $payload);
    }

    public function png(int $width, int $height, string $name = 'image.png'): string
    {
        $path = $this->path($name);
        imagepng($this->canvas($width, $height), $path);

        return $path;
    }

    /**
     * A valid PNG with a tEXt chunk holding GPS text, inserted right after the IHDR chunk.
     */
    public function pngWithText(int $width, int $height, string $name = 'text.png'): string
    {
        $path = $this->png($width, $height, $name);
        $raw = (string) file_get_contents($path);
        $data = "Comment\x00GPSLatitude 52.2297";
        $chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));
        // the 8-byte signature and the 25-byte IHDR chunk come first
        file_put_contents($path, substr($raw, 0, 33) . $chunk . substr($raw, 33));

        return $path;
    }

    public function webp(int $width, int $height, string $name = 'image.webp'): string
    {
        $path = $this->path($name);
        imagewebp($this->canvas($width, $height), $path);

        return $path;
    }

    /**
     * A valid WebP in the extended format with an EXIF/GPS chunk, the way cameras write it.
     */
    public function webpWithExif(int $width, int $height, string $name = 'exif.webp'): string
    {
        $path = $this->webp($width, $height, $name);
        $raw = (string) file_get_contents($path);
        // VP8X: flag 0x08 announces the EXIF chunk; canvas width and height minus one, 24 bits each
        $header = 'VP8X' . pack('V', 10) . "\x08\x00\x00\x00"
            . substr(pack('V', $width - 1), 0, 3) . substr(pack('V', $height - 1), 0, 3);
        // the bytes after the 12-byte RIFF header are the image chunk GD wrote
        $chunks = $header . substr($raw, 12)
            . 'EXIF' . pack('V', strlen(self::EXIF_PAYLOAD)) . self::EXIF_PAYLOAD
            . str_repeat("\x00", strlen(self::EXIF_PAYLOAD) % 2);
        file_put_contents($path, 'RIFF' . pack('V', strlen($chunks) + 4) . 'WEBP' . $chunks);

        return $path;
    }

    public function gif(int $width, int $height, string $name = 'image.gif'): string
    {
        $path = $this->path($name);
        imagegif($this->canvas($width, $height), $path);

        return $path;
    }

    public function withContent(string $content, string $name): string
    {
        $path = $this->path($name);
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * A valid JPEG padded with trailing bytes, so it still decodes but weighs more than the limit.
     */
    public function oversizedJpeg(int $bytes, string $name = 'big.jpg'): string
    {
        $path = $this->jpeg(100, 100, $name);
        file_put_contents($path, str_repeat("\0", $bytes), FILE_APPEND);

        return $path;
    }

    /**
     * Removes the directory with everything in it. Symlinks are removed as links, never followed,
     * so nothing outside the directory is touched.
     */
    public function remove(): void
    {
        self::removeTree($this->directory);
    }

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

    private function injectJpegApp1(string $path, string $payload): string
    {
        $raw = (string) file_get_contents($path);
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
        file_put_contents($path, substr($raw, 0, 2) . $app1 . substr($raw, 2));

        return $path;
    }

    private function path(string $name): string
    {
        return $this->directory . '/' . $name;
    }

    /**
     * Left half red, right half blue, so a crop from the centre can be told apart from a squeeze.
     */
    private function canvas(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        if ($image === false) {
            throw new RuntimeException('Cannot create an image');
        }
        $red = (int) imagecolorallocate($image, 255, 0, 0);
        $blue = (int) imagecolorallocate($image, 0, 0, 255);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, $height - 1, $red);
        imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, $height - 1, $blue);

        return $image;
    }
}
