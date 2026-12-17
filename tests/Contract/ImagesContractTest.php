<?php

declare(strict_types=1);

namespace Tests\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\HttpKernelTestCase;
use Tests\Support\TestFiles;

/**
 * The input directory over HTTP, through the kernel with a temporary input directory; every response checked against openapi.yaml.
 */
final class ImagesContractTest extends HttpKernelTestCase
{
    use MatchesContract;

    private string $outputName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputName = uniqid('images_test_');
        $this->files->jpeg(300, 200, 'storage/input/landscape.jpg');
        $this->files->png(200, 300, 'storage/input/portrait.png');
    }

    public function testListsTheImagesInTheInputDirectory(): void
    {
        $this->files->withContent('partial', 'storage/input/.0123456789abcdef-hidden.jpg');

        $response = $this->handle(self::request('GET', '/images'));

        $this->assertMatchesContract('get', '/images', $response);
        $this->assertSame([200, ['images' => ['landscape.jpg', 'portrait.png']]], [$response->getStatusCode(), $this->json($response)]);
    }

    /**
     * @return iterable<string, array{Closure(TestFiles): string, string, string, array{int, int, string}}>
     */
    public static function addedImages(): iterable
    {
        yield 'an image keeps its type under the extension of it' => [static fn(TestFiles $files): string => $files->webp(400, 400, 'upload.webp'), 'upload.webp', 'holiday', [400, 400, 'image/webp']];
        yield 'EXIF and GPS metadata are stripped' => [static fn(TestFiles $files): string => $files->jpegWithExif(200, 150, 'camera.jpg'), 'camera.jpg', 'clean', [200, 150, 'image/jpeg']];
        yield 'a rotated JPEG is stored upright' => [static fn(TestFiles $files): string => $files->jpegWithOrientation(300, 200, 6, 'rotated.jpg'), 'rotated.jpg', 'upright', [200, 300, 'image/jpeg']];
    }

    /**
     * @param Closure(TestFiles): string $source
     * @param array{int, int, string} $expected width, height and MIME type of the stored image
     */
    #[DataProvider('addedImages')]
    public function testAddsAnImageReencodedUnderTheGivenName(Closure $source, string $clientFilename, string $name, array $expected): void
    {
        $response = $this->addImage($source($this->files), $clientFilename, ['name' => $name]);

        $stored = $this->input . '/' . $name . '.' . pathinfo($clientFilename, PATHINFO_EXTENSION);
        $size = getimagesize($stored);
        $this->assertMatchesContract('post', '/images', $response);
        $this->assertSame([201, ['status' => 'success', 'name' => basename($stored)]], [$response->getStatusCode(), $this->json($response)]);
        $this->assertNotFalse($size);
        $this->assertSame($expected, [$size[0], $size[1], $size['mime']]);
        $this->assertStringNotContainsString("Exif\x00\x00", (string) file_get_contents($stored));
        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents($stored));
    }

    public function testRejectsAnAdditionWhenTheInputDirectoryHoldsTenImages(): void
    {
        for ($i = 3; $i <= 10; $i++) {
            $this->files->jpeg(100, 100, "storage/input/extra_{$i}.jpg");
        }

        $response = $this->addImage($this->files->jpeg(100, 100, 'eleventh.jpg'), 'eleventh.jpg', ['name' => 'eleventh']);

        $this->assertErrors(422, [[null, 'limit_reached']], 'post', '/images', $response);
        $this->assertCount(10, $this->listing());
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function rejectedAdditions(): iterable
    {
        yield 'name with a path' => ['errors' => [['name', 'invalid_characters']], 'fields' => ['name' => '../photo']];
        yield 'name too long' => ['errors' => [['name', 'too_long']], 'fields' => ['name' => str_repeat('a', 101)]];
        yield 'name sent as an array' => ['errors' => [['name', 'invalid_characters']], 'fields' => ['name' => ['photo']]];
        yield 'a taken name, and the image is kept' => [
            'errors' => [['name', 'already_exists']],
            'fields' => ['name' => 'landscape'],
            'source' => static fn(TestFiles $files): string => $files->jpeg(100, 100, 'other.jpg'),
            'clientFilename' => 'other.jpg',
        ];
        yield 'GIF' => [
            'errors' => [['file', 'unsupported_type']],
            'fields' => ['name' => 'photo'],
            'source' => static fn(TestFiles $files): string => $files->gif(100, 100, 'source.gif'),
            'clientFilename' => 'photo.gif',
        ];
        yield 'file not sent' => ['errors' => [['file', 'required']], 'uploadError' => UPLOAD_ERR_NO_FILE];
        yield 'partly uploaded file' => ['errors' => [[null, 'malformed_request']], 'status' => 400, 'uploadError' => UPLOAD_ERR_PARTIAL];
    }

    /**
     * @param list<array{?string, string}> $errors
     * @param array<string, string|list<string>> $fields
     * @param ?Closure(TestFiles): string $source
     */
    #[DataProvider('rejectedAdditions')]
    public function testRejectsAnAddition(
        array $errors,
        array $fields = [],
        ?Closure $source = null,
        string $clientFilename = 'photo.png',
        int $status = 422,
        int $uploadError = UPLOAD_ERR_OK,
    ): void {
        $original = (string) file_get_contents($this->input . '/landscape.jpg');
        $file = $source === null ? $this->files->png(100, 100, 'source.png') : $source($this->files);

        $response = $this->addImage($file, $clientFilename, $fields, $uploadError);

        $this->assertErrors($status, $errors, 'post', '/images', $response);
        $this->assertSame(['landscape.jpg', 'portrait.png'], $this->listing());
        $this->assertSame($original, file_get_contents($this->input . '/landscape.jpg'));
    }

    /**
     * @return iterable<string, array{list<array{?string, string}>, int, array<string, string>}>
     */
    public static function additionsWithoutAFile(): iterable
    {
        yield 'no file part' => [[['file', 'required']], 422, []];
        yield 'not multipart' => [[[null, 'malformed_request']], 400, ['Content-Type' => 'application/json']];
    }

    /**
     * @param list<array{?string, string}> $errors
     * @param array<string, string> $headers
     */
    #[DataProvider('additionsWithoutAFile')]
    public function testRejectsAnAdditionWithoutAFilePart(array $errors, int $status, array $headers): void
    {
        $request = $this->multipartRequest('/images');
        $request->headers->add($headers);

        $this->assertErrors($status, $errors, 'post', '/images', $this->handle($request));
        $this->assertSame(['landscape.jpg', 'portrait.png'], $this->listing());
    }

    public function testUploadCropsAnImageFromTheInputDirectory(): void
    {
        $response = $this->upload(['image' => 'portrait.png', 'output_filename' => $this->outputName]);

        $size = getimagesize($this->storage . '/' . $this->outputName . '_v1.png');
        $this->assertMatchesContract('post', '/upload', $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertNotFalse($size);
        $this->assertSame([60, 40], [$size[0], $size[1]]);
        $this->assertFileExists($this->input . '/portrait.png');
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function rejectedImageUploads(): iterable
    {
        yield 'missing' => [['image' => 'missing.jpg'], 'not_found'];
        yield 'outside the directory' => [['image' => '../../README.md'], 'not_found'];
        yield 'absolute path' => [['image' => '/etc/passwd'], 'not_found'];
        yield 'symlink pointing outside the directory' => [['image' => 'linked.jpg'], 'not_found'];
        yield 'smaller than the frame' => [['image' => 'landscape.jpg', 'max_width' => '400'], 'smaller_than_frame'];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('rejectedImageUploads')]
    public function testUploadRejectsAnImageFromTheDirectory(array $fields, string $code): void
    {
        $target = $this->files->withContent('secret', 'secret.jpg');
        symlink($target, $this->input . '/linked.jpg');

        $response = $this->upload($fields);

        $this->assertErrors(422, [['image', $code]], 'post', '/upload', $response);
        $this->assertStringNotContainsString($target, $this->body($response));
    }

    /**
     * @return iterable<string, array{string, int, list<string>}> the image field, the status and the error codes
     */
    public static function imageFieldsNextToAFile(): iterable
    {
        yield 'an empty image field is ignored' => ['', 200, []];
        yield 'an image name conflicts with the file' => ['landscape.jpg', 422, ['conflicts_with_file']];
    }

    /**
     * @param list<string> $codes
     */
    #[DataProvider('imageFieldsNextToAFile')]
    public function testUploadTakesAFileOrAnImageButNotBoth(string $image, int $status, array $codes): void
    {
        $file = $this->uploadedFile($this->files->jpeg(150, 150), 'photo.jpg');

        $response = $this->upload(['image' => $image, 'output_filename' => $this->outputName], ['file' => $file]);

        $errors = $this->json($response)['errors'] ?? [];
        $this->assertMatchesContract('post', '/upload', $response);
        $this->assertSame([$status, $codes], [$response->getStatusCode(), array_column(is_array($errors) ? $errors : [], 'code')]);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function addImage(string $source, string $clientFilename, array $fields = [], int $uploadError = UPLOAD_ERR_OK): Response
    {
        $file = $this->uploadedFile($source, $clientFilename, $uploadError);

        return $this->handle($this->multipartRequest('/images', ['file' => $file], $fields));
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, UploadedFile> $files
     */
    private function upload(array $fields, array $files = []): Response
    {
        return $this->handle($this->multipartRequest('/upload', $files, $fields + ['max_width' => '60', 'max_height' => '40']));
    }

    /**
     * @return list<string>
     */
    private function listing(): array
    {
        return array_values(array_filter(
            scandir($this->input) ?: [],
            static fn(string $name): bool => !str_starts_with($name, '.'),
        ));
    }
}
