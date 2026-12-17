<?php

declare(strict_types=1);

namespace Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AppTestCase;
use Tests\Support\HttpTestHelpers;
use Tests\Support\SharedData;
use Tests\Support\TestFiles;

/**
 * One case per rule of openapi.yaml for POST /upload. A row names only what differs from the valid request:
 * a 150 × 150 photo.jpg, the 60 × 40 frame, the local service and the output name "thumbnail".
 */
final class UploadContractTest extends AppTestCase
{
    use HttpTestHelpers;

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function acceptedRequests(): iterable
    {
        yield 'the valid request is cropped to the frame' => [];
        yield 'the largest frame side' => ['fields' => ['max_width' => '5000'], 'content' => TestFiles::image('jpeg', 5000, 40), 'size' => [5000, 40]];
        yield 'JPEG orientation is applied before the frame' => [
            'fields' => ['max_width' => '200', 'max_height' => '300'],
            'content' => TestFiles::rotatedJpeg(300, 200, 6),
            'size' => [200, 300],
        ];
        yield 'an uppercase extension is accepted' => ['clientFilename' => 'PHOTO.JPG'];
        yield 'an empty image field is ignored' => ['fields' => ['image' => '']];
        yield 'another host and port' => ['uri' => 'http://images.test:8081/upload'];
        yield 'a forwarded host does not change the url' => ['uri' => 'http://images.test:8081/upload', 'headers' => ['X-Forwarded-Host' => 'evil.test']];
        yield 'a client filename with a path only shapes a safe name in storage' => [
            'fields' => ['output_filename' => ''],
            'clientFilename' => '../public/shell.jpg',
            'path' => '/^resized_shell_\w+_v1\.jpg$/',
        ];
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $headers
     * @param array{int, int} $size
     */
    #[DataProvider('acceptedRequests')]
    public function testStoresTheImageCroppedToTheFrameAndAnswersWithItsUrl(
        array $fields = [],
        ?string $content = null,
        string $clientFilename = 'photo.jpg',
        string $uri = 'http://localhost:8080/upload',
        array $headers = [],
        array $size = [60, 40],
        string $path = '/^thumbnail_v1\.jpg$/',
    ): void {
        $publicBefore = scandir(__DIR__ . '/../../public/');
        $request = $this->validRequest($fields, $content, $clientFilename, uri: $uri);
        $request->headers->add($headers);

        $response = $this->send($request);

        $stored = $this->json($response)['path'] ?? null;
        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsString($stored);
        $this->assertMatchesRegularExpression($path, $stored);
        $this->assertSame(str_replace('/upload', '/files/', $uri) . $stored, $this->json($response)['url'] ?? null);
        $this->assertStringNotContainsString('\/', $this->body($response));
        $this->assertSame([$stored], $this->storedFiles());
        $this->assertSame([$size[0], $size[1], IMAGETYPE_JPEG], array_slice(getimagesize($this->storage . '/' . $stored) ?: [], 0, 3));
        $this->assertSame($publicBefore, scandir(__DIR__ . '/../../public/'));
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function rejectedFields(): iterable
    {
        yield 'file smaller than the frame' => ['content' => TestFiles::image('jpeg', 50, 30), 'errors' => [['file', 'smaller_than_frame']]];
        yield 'frame side above 5000' => ['fields' => ['max_width' => '5001'], 'errors' => [['max_width', 'out_of_range']]];
        yield 'negative frame side' => ['fields' => ['max_height' => '-1'], 'errors' => [['max_height', 'out_of_range']]];
        yield 'field sent as an array comes with the errors of other fields' => [
            'fields' => ['max_width' => '39', 'service' => ['s3']],
            'errors' => [['max_width', 'out_of_range'], ['service', 'unsupported']],
        ];
        yield 'an image name conflicts with the file' => ['fields' => ['image' => 'landscape.jpg'], 'errors' => [['image', 'conflicts_with_file']]];
        yield 'image sent as an array with a file conflicts with the file' => ['fields' => ['image' => ['landscape.jpg']], 'errors' => [['image', 'conflicts_with_file']]];
        yield 'errors of different fields come together' => [
            'content' => TestFiles::image('gif'),
            'clientFilename' => 'photo.gif',
            'fields' => ['max_width' => '39', 'max_height' => 'abc', 'service' => 'ftp', 'output_filename' => '../x'],
            'errors' => [
                ['file', 'unsupported_type'],
                ['max_width', 'out_of_range'],
                ['max_height', 'not_integer'],
                ['service', 'unsupported'],
                ['output_filename', 'invalid_characters'],
            ],
        ];
        yield 'service sent as an array' => ['fields' => ['service' => ['s3']], 'errors' => [['service', 'unsupported']]];
        yield 'max_width sent as an array' => ['fields' => ['max_width' => ['60']], 'errors' => [['max_width', 'not_integer']]];
        yield 'max_height sent as an array' => ['fields' => ['max_height' => ['40']], 'errors' => [['max_height', 'not_integer']]];
        yield 'output_filename sent as an array' => ['fields' => ['output_filename' => ['thumbnail']], 'errors' => [['output_filename', 'invalid_characters']]];
        yield 'output name with path traversal' => ['fields' => ['output_filename' => '../../etc/passwd'], 'errors' => [['output_filename', 'invalid_characters']]];
        yield 'output name over 100 characters' => ['fields' => ['output_filename' => str_repeat('a', 101)], 'errors' => [['output_filename', 'too_long']]];
        yield 'output name with a trailing newline' => ['fields' => ['output_filename' => "thumbnail\n"], 'errors' => [['output_filename', 'invalid_characters']]];
    }

    /**
     * @param list<array{?string, string}> $errors
     * @param array<string, string|list<string>> $fields
     */
    #[DataProvider('rejectedFields')]
    #[DataProviderExternal(SharedData::class, 'rejectedFiles')]
    public function testRejectsTheRequest(
        array $errors,
        int $status = 422,
        array $fields = [],
        ?string $content = null,
        string $clientFilename = 'photo.jpg',
        int $uploadError = UPLOAD_ERR_OK,
    ): void {
        $response = $this->send($this->validRequest($fields, $content, $clientFilename, $uploadError));

        $this->assertErrorEnvelope($status, $errors, $response);
        $this->assertSame([], $this->storedFiles());
    }

    /**
     * What is left of a request that PHP cut short or that never had a file part: the upload errors of the file
     * parts, the fields, and the headers of the request. The input directory holds landscape.jpg (300 × 200) and
     * linked.jpg, a symlink to a file outside it.
     *
     * @return iterable<string, array<string, mixed>>
     */
    public static function rawRequests(): iterable
    {
        yield 'a request that is not multipart' => ['errors' => [[null, 'malformed_request']], 'status' => 400, 'headers' => ['Content-Type' => 'application/json']];
        yield 'a request with no fields and no file reports all of them at once' => ['errors' => [['file', 'required'], ['max_width', 'required'], ['max_height', 'required']]];
        // no Content-Length: PHP may have dropped the fields after the file, so the file is reported alone
        yield 'a chunked request with an oversized file reports the file alone' => ['errors' => [['file', 'too_large']], 'uploadErrors' => ['file' => UPLOAD_ERR_INI_SIZE]];
        yield 'a request of known length with an oversized file still reports its other fields' => [
            'errors' => [['file', 'too_large'], ['max_width', 'out_of_range'], ['max_height', 'required']],
            'uploadErrors' => ['file' => UPLOAD_ERR_INI_SIZE],
            'fields' => ['max_width' => '39'],
            'headers' => ['Content-Length' => '1024'],
        ];
        // PHP hands such a request over with no fields and no files
        yield 'a request over the PHP post limit is too large rather than missing everything' => [
            'errors' => [['file', 'too_large']],
            'headers' => ['Content-Length' => (string) (ini_parse_quantity((string) ini_get('post_max_size')) + 1)],
        ];
        $frame = ['max_width' => '60', 'max_height' => '40'];
        yield 'an image sent as an array without a file is not found' => [
            'errors' => [['image', 'not_found']],
            'fields' => $frame + ['service' => 'local', 'output_filename' => 'thumbnail', 'image' => ['landscape.jpg']],
        ];
        yield 'image field: missing' => ['errors' => [['image', 'not_found']], 'fields' => $frame + ['image' => 'missing.jpg']];
        yield 'image field: outside the directory' => ['errors' => [['image', 'not_found']], 'fields' => $frame + ['image' => '../../README.md']];
        yield 'image field: absolute path' => ['errors' => [['image', 'not_found']], 'fields' => $frame + ['image' => '/etc/passwd']];
        yield 'image field: symlink pointing outside the directory' => ['errors' => [['image', 'not_found']], 'fields' => $frame + ['image' => 'linked.jpg']];
        yield 'image field: smaller than the frame' => ['errors' => [['image', 'smaller_than_frame']], 'fields' => ['max_width' => '400'] + $frame + ['image' => 'landscape.jpg']];
    }

    /**
     * @param list<array{?string, string}> $errors
     * @param array<string, int> $uploadErrors the upload error of each file part, by field name
     * @param array<string, string|list<string>> $fields
     * @param array<string, string> $headers
     */
    #[DataProvider('rawRequests')]
    public function testRejectsTheRequestAsItArrivedFromPhp(
        array $errors,
        int $status = 422,
        array $uploadErrors = [],
        array $fields = [],
        array $headers = [],
    ): void {
        $this->files->add('storage/input/landscape.jpg', TestFiles::image('jpeg', 300, 200));
        symlink($this->files->add('secret.jpg', 'secret'), $this->input . '/linked.jpg');
        $files = array_map(fn(int $error): UploadedFile => $this->uploadedFile('', 'photo.jpg', $error), $uploadErrors);
        $request = $this->multipartRequest('/upload', $files, $fields);
        $request->headers->add($headers);

        $response = $this->send($request);

        $this->assertErrorEnvelope($status, $errors, $response);
        $this->assertSame([], $this->storedFiles());
        $this->assertStringNotContainsString($this->files->directory(), $this->body($response));
    }

    public function testAStorageFailureReturnsTheErrorEnvelope(): void
    {
        $this->setEnvironment(['DROPBOX_ACCESS_TOKEN' => '']);

        $response = $this->send($this->validRequest(['service' => 'dropbox']));

        $this->assertErrorEnvelope(500, [[null, 'server_error']], $response);
        $this->assertInstanceOf(RuntimeException::class, $this->logger->records[0][2]['exception'] ?? null);
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function validRequest(
        array $fields = [],
        ?string $content = null,
        string $clientFilename = 'photo.jpg',
        int $uploadError = UPLOAD_ERR_OK,
        string $uri = 'http://localhost:8080/upload',
    ): Request {
        return $this->multipartRequest(
            $uri,
            ['file' => $this->uploadedFile($content ?? TestFiles::image(), $clientFilename, $uploadError)],
            $fields + ['max_width' => '60', 'max_height' => '40', 'service' => 'local', 'output_filename' => 'thumbnail'],
        );
    }

    private function send(Request $request): Response
    {
        $response = $this->handle($request);
        $this->assertMatchesContract('post', '/upload', $response);

        return $response;
    }
}
