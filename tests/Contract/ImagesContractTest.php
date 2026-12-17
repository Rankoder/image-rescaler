<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AppTestCase;
use Tests\Support\SharedData;
use Tests\Support\TestFiles;

/**
 * The input directory over HTTP: GET and POST /images, and POST /upload of an image from it.
 */
final class ImagesContractTest extends AppTestCase
{
    use MatchesContract;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files->add('storage/input/landscape.jpg', TestFiles::image('jpeg', 300, 200));
        $this->files->add('storage/input/portrait.png', TestFiles::image('png', 200, 300));
    }

    public function testListsTheImagesInTheInputDirectory(): void
    {
        $this->files->add('storage/input/.0123456789abcdef-hidden.jpg', 'partial');

        $response = $this->handle(self::request('GET', '/images'));

        $this->assertMatchesContract('get', '/images', $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['images' => ['landscape.jpg', 'portrait.png']], $this->json($response));
    }

    /**
     * @return iterable<string, array{string, string, string, array{int, int, string}}>
     */
    public static function addedImages(): iterable
    {
        yield 'an image keeps its type under the extension of it' => ['upload.webp', TestFiles::image('webp', 400, 400), 'holiday', [400, 400, 'image/webp']];
        yield 'EXIF and GPS metadata are stripped' => ['camera.jpg', TestFiles::withMetadata('jpeg', 200, 150), 'clean', [200, 150, 'image/jpeg']];
        yield 'a rotated JPEG is stored upright' => ['rotated.jpg', TestFiles::rotatedJpeg(300, 200, 6), 'upright', [200, 300, 'image/jpeg']];
    }

    /**
     * @param array{int, int, string} $expected width, height and MIME type of the stored image
     */
    #[DataProvider('addedImages')]
    public function testAddsAnImageReencodedUnderTheGivenName(string $clientFilename, string $content, string $name, array $expected): void
    {
        $response = $this->addImage(['name' => $name], $content, $clientFilename);

        $stored = $name . '.' . pathinfo($clientFilename, PATHINFO_EXTENSION);
        $size = getimagesize($this->input . '/' . $stored);
        $this->assertMatchesContract('post', '/images', $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['status' => 'success', 'name' => $stored], $this->json($response));
        $this->assertNotFalse($size);
        $this->assertSame($expected, [$size[0], $size[1], $size['mime']]);
        $this->assertStringNotContainsString('GPSLatitude', (string) file_get_contents($this->input . '/' . $stored));
    }

    public function testRejectsAnAdditionWhenTheInputDirectoryHoldsTenImages(): void
    {
        for ($i = 3; $i <= 10; $i++) {
            $this->files->add("storage/input/extra_{$i}.jpg", TestFiles::image('jpeg', 100, 100));
        }

        $response = $this->addImage(['name' => 'eleventh']);

        $this->assertErrors(422, [[null, 'limit_reached']], 'post', '/images', $response);
        $this->assertCount(10, $this->listing());
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function rejectedNames(): iterable
    {
        yield 'name with a path' => ['errors' => [['name', 'invalid_characters']], 'fields' => ['name' => '../photo']];
        yield 'name too long' => ['errors' => [['name', 'too_long']], 'fields' => ['name' => str_repeat('a', 101)]];
        yield 'name sent as an array' => ['errors' => [['name', 'invalid_characters']], 'fields' => ['name' => ['photo']]];
        yield 'a taken name, and the image is kept' => ['errors' => [['name', 'already_exists']], 'fields' => ['name' => 'landscape']];
    }

    /**
     * @param list<array{?string, string}> $errors
     * @param array<string, string|list<string>> $fields
     */
    #[DataProvider('rejectedNames')]
    #[DataProviderExternal(SharedData::class, 'rejectedFiles')]
    public function testRejectsAnAddition(
        array $errors,
        array $fields = [],
        ?string $content = null,
        string $clientFilename = 'photo.jpg',
        int $uploadError = UPLOAD_ERR_OK,
        int $status = 422,
    ): void {
        $original = (string) file_get_contents($this->input . '/landscape.jpg');

        $response = $this->addImage($fields, $content, $clientFilename, $uploadError);

        $this->assertErrors($status, $errors, 'post', '/images', $response);
        $this->assertSame(['landscape.jpg', 'portrait.png'], $this->listing());
        $this->assertStringEqualsFile($this->input . '/landscape.jpg', $original);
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
        $response = $this->upload(['image' => 'portrait.png', 'output_filename' => 'thumbnail']);

        $size = getimagesize($this->storage . '/thumbnail_v1.png');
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
        $target = $this->files->add('secret.jpg', 'secret');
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
        $response = $this->upload(['image' => $image, 'output_filename' => 'thumbnail'], ['file' => $this->uploadedFile(TestFiles::image(), 'photo.jpg')]);

        $errors = $this->json($response)['errors'] ?? [];
        $this->assertMatchesContract('post', '/upload', $response);
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($codes, array_column(is_array($errors) ? $errors : [], 'code'));
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function addImage(array $fields, ?string $content = null, string $clientFilename = 'photo.jpg', int $uploadError = UPLOAD_ERR_OK): Response
    {
        $file = $this->uploadedFile($content ?? TestFiles::image(), $clientFilename, $uploadError);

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
        return array_values(array_filter(scandir($this->input) ?: [], static fn(string $name): bool => !str_starts_with($name, '.')));
    }
}
