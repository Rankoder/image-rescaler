<?php

declare(strict_types=1);

namespace Tests\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;

/**
 * The input directory over HTTP, sent through the Kernel of a wiring whose input directory is a temporary one; every response checked against openapi.yaml.
 */
final class ImagesContractTest extends TestCase
{
    use MatchesContract;

    private TestFiles $files;
    private Wiring $wiring;
    private string $outputName;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->wiring = Wiring::forDirectory($this->files->directory());
        $this->outputName = uniqid('images_test_');
        $this->files->jpeg(300, 200, 'storage/input/landscape.jpg');
        $this->files->png(200, 300, 'storage/input/portrait.png');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    public function testListsTheImagesInTheInputDirectory(): void
    {
        $this->files->withContent('partial', 'storage/input/.0123456789abcdef-hidden.jpg');

        $response = $this->dispatch('GET', '/images');

        $this->assertMatchesContract('get', '/images', $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['images' => ['landscape.jpg', 'portrait.png']], $this->json($response));
    }

    public function testAddsAnImageUnderTheGivenNameWithTheExtensionOfItsType(): void
    {
        $response = $this->addImage($this->files->webp(400, 400, 'upload.webp'), 'upload.webp', ['name' => 'holiday']);

        $this->assertMatchesContract('post', '/images', $response);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['status' => 'success', 'name' => 'holiday.webp'], $this->json($response));
        $stored = $this->wiring->inputDirectory() . '/holiday.webp';
        $this->assertFileExists($stored);
        $size = getimagesize($stored);
        $this->assertNotFalse($size);
        $this->assertSame([400, 400], [$size[0], $size[1]]);
        $this->assertSame('image/webp', $size['mime']);
    }

    public function testReencodesUploadedImageAndStripsExifAndGpsMetadata(): void
    {
        $source = $this->files->jpegWithExif(200, 150, 'camera.jpg');
        $response = $this->addImage($source, 'camera.jpg', ['name' => 'clean']);

        $this->assertMatchesContract('post', '/images', $response);
        $this->assertSame(201, $response->getStatusCode());
        $stored = $this->wiring->inputDirectory() . '/clean.jpg';
        $this->assertFileExists($stored);
        $size = getimagesize($stored);
        $this->assertNotFalse($size);
        $this->assertSame('image/jpeg', $size['mime']);
        $bytes = (string) file_get_contents($stored);
        $this->assertStringNotContainsString("Exif\x00\x00", $bytes);
        $this->assertStringNotContainsString('GPSLatitude', $bytes);
    }

    public function testReencodesRotatedJpegToUprightDimensionsAndStripsExif(): void
    {
        $source = $this->files->jpegWithOrientation(300, 200, 6, 'rotated.jpg');
        $response = $this->addImage($source, 'rotated.jpg', ['name' => 'upright']);

        $this->assertMatchesContract('post', '/images', $response);
        $this->assertSame(201, $response->getStatusCode());
        $stored = $this->wiring->inputDirectory() . '/upright.jpg';
        $this->assertFileExists($stored);
        $size = getimagesize($stored);
        $this->assertNotFalse($size);
        $this->assertSame([200, 300, 'image/jpeg'], [$size[0], $size[1], $size['mime']]);
        $this->assertStringNotContainsString("Exif\x00\x00", (string) file_get_contents($stored));
    }

    public function testATakenNameIsRejectedAndTheImageIsKept(): void
    {
        $original = (string) file_get_contents($this->wiring->inputDirectory() . '/landscape.jpg');

        $response = $this->addImage($this->files->jpeg(100, 100, 'other.jpg'), 'other.jpg', ['name' => 'landscape']);

        $this->assertErrors(422, [['name', 'already_exists']], 'post', '/images', $response);
        $this->assertSame($original, file_get_contents($this->wiring->inputDirectory() . '/landscape.jpg'));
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
     * @return iterable<string, array{Closure(TestFiles): ?string, string, array<string, string|list<string>>, list<array{string, string}>}>
     */
    public static function rejectedAdditions(): iterable
    {
        $png = static fn(TestFiles $files): string => $files->png(100, 100, 'source.png');

        yield 'name with a path' => [$png, 'photo.png', ['name' => '../photo'], [['name', 'invalid_characters']]];
        yield 'name too long' => [$png, 'photo.png', ['name' => str_repeat('a', 101)], [['name', 'too_long']]];
        yield 'name sent as an array' => [$png, 'photo.png', ['name' => ['photo']], [['name', 'invalid_characters']]];
        yield 'GIF' => [
            static fn(TestFiles $files): string => $files->gif(100, 100, 'source.gif'),
            'photo.gif',
            ['name' => 'photo'],
            [['file', 'unsupported_type']],
        ];
        yield 'no file' => [static fn(TestFiles $files): ?string => null, '', [], [['file', 'required']]];
    }

    /**
     * @param Closure(TestFiles): ?string $source the file to send, or null to send no file
     * @param array<string, string|list<string>> $fields
     * @param list<array{string, string}> $errors
     */
    #[DataProvider('rejectedAdditions')]
    public function testRejectsAnAddition(Closure $source, string $clientFilename, array $fields, array $errors): void
    {
        $file = $source($this->files);

        $response = $file === null
            ? $this->dispatch('POST', '/images', fields: $fields)
            : $this->addImage($file, $clientFilename, $fields);

        $this->assertErrors(422, $errors, 'post', '/images', $response);
        $this->assertSame(['landscape.jpg', 'portrait.png'], $this->listing());
    }

    public function testAnAdditionThatIsNotMultipartIsMalformed(): void
    {
        $response = $this->dispatch('POST', '/images', contentType: 'application/json');

        $this->assertErrors(400, [[null, 'malformed_request']], 'post', '/images', $response);
    }

    public function testUploadCropsAnImageFromTheInputDirectory(): void
    {
        $response = $this->dispatch('POST', '/upload', fields: [
            'image' => 'portrait.png',
            'max_width' => '60',
            'max_height' => '40',
            'output_filename' => $this->outputName,
        ]);

        $this->assertMatchesContract('post', '/upload', $response);
        $this->assertSame(200, $response->getStatusCode());
        $size = getimagesize($this->wiring->storedPath($this->outputName . '_v1.png'));
        $this->assertNotFalse($size);
        $this->assertSame([60, 40], [$size[0], $size[1]]);
        $this->assertFileExists($this->wiring->inputDirectory() . '/portrait.png');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function imagesNotFound(): iterable
    {
        yield 'missing' => ['missing.jpg'];
        yield 'outside the directory' => ['../../README.md'];
        yield 'absolute path' => ['/etc/passwd'];
        yield 'symlink pointing outside the directory' => ['linked.jpg'];
    }

    #[DataProvider('imagesNotFound')]
    public function testUploadRejectsAnImageThatIsNotInTheDirectory(string $image): void
    {
        $target = $this->files->withContent('secret', 'secret.jpg');
        symlink($target, $this->wiring->inputDirectory() . '/linked.jpg');

        $response = $this->dispatch('POST', '/upload', fields: ['image' => $image, 'max_width' => '60', 'max_height' => '40']);

        $this->assertErrors(422, [['image', 'not_found']], 'post', '/upload', $response);
        $this->assertStringNotContainsString($target, $this->body($response));
    }

    public function testUploadAppliesTheFileRulesToAnImageFromTheDirectory(): void
    {
        $response = $this->dispatch('POST', '/upload', fields: ['image' => 'landscape.jpg', 'max_width' => '400', 'max_height' => '40']);

        $this->assertErrors(422, [['image', 'smaller_than_frame']], 'post', '/upload', $response);
    }

    public function testAnEmptyImageFieldIsIgnoredNextToAFile(): void
    {
        $response = $this->dispatch('POST', '/upload', files: ['file' => $this->uploadedFile($this->files->jpeg(150, 150), 'photo.jpg')], fields: [
            'image' => '',
            'max_width' => '60',
            'max_height' => '40',
            'output_filename' => $this->outputName,
        ]);

        $this->assertMatchesContract('post', '/upload', $response);
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAnAdditionWhoseFileWasNotSentIsRequired(): void
    {
        $response = $this->addImage($this->files->jpeg(100, 100, 'none.jpg'), 'none.jpg', [], UPLOAD_ERR_NO_FILE);

        $this->assertErrors(422, [['file', 'required']], 'post', '/images', $response);
        $this->assertSame(['landscape.jpg', 'portrait.png'], $this->listing());
    }

    public function testAnAdditionThatIsPartlyUploadedIsMalformed(): void
    {
        $response = $this->addImage($this->files->jpeg(100, 100, 'partial.jpg'), 'partial.jpg', [], UPLOAD_ERR_PARTIAL);

        $this->assertErrors(400, [[null, 'malformed_request']], 'post', '/images', $response);
        $this->assertSame(['landscape.jpg', 'portrait.png'], $this->listing());
    }

    public function testUploadTakesAFileOrAnImageButNotBoth(): void
    {
        $source = $this->files->jpeg(150, 150, 'photo.jpg');

        $response = $this->dispatch('POST', '/upload', files: ['file' => $this->uploadedFile($source, 'photo.jpg')], fields: [
            'image' => 'landscape.jpg',
            'max_width' => '60',
            'max_height' => '40',
        ]);

        $this->assertErrors(422, [['image', 'conflicts_with_file']], 'post', '/upload', $response);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function addImage(string $source, string $clientFilename, array $fields = [], int $uploadError = UPLOAD_ERR_OK): Response
    {
        return $this->dispatch('POST', '/images', files: ['file' => $this->uploadedFile($source, $clientFilename, $uploadError)], fields: $fields);
    }

    /**
     * @param array<string, UploadedFile> $files
     * @param array<string, string|list<string>> $fields
     */
    private function dispatch(
        string $method,
        string $uri,
        array $files = [],
        array $fields = [],
        string $contentType = 'multipart/form-data; boundary=contract',
    ): Response {
        $request = $method === 'POST'
            ? $this->multipartRequest($uri, $files, $fields, $contentType)
            : self::request($method, $uri);

        return $this->wiring->httpKernel()->handle($request);
    }

    /**
     * @return list<string>
     */
    private function listing(): array
    {
        return array_values(array_filter(
            scandir($this->wiring->inputDirectory()) ?: [],
            static fn(string $name): bool => !str_starts_with($name, '.'),
        ));
    }
}
