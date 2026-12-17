<?php

declare(strict_types=1);

namespace Tests\Contract;

use Closure;
use App\Domain\Interfaces\StorageRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\HttpKernelTestCase;
use Tests\Support\SpyLogger;
use Tests\Support\TestFiles;
use Tests\Support\ThrowingStorageRegistry;
use Tests\Support\UndecodableImageData;

/**
 * One case per rule of openapi.yaml; every response is also checked against the contract.
 *
 * A row of a data provider names only what differs from the valid request (validRequest()): the fields, the image,
 * the client filename or the upload error, and the expected result. A request that PHP cut short, or that never
 * had a file part, is a row of rawRequests() instead.
 */
final class UploadContractTest extends HttpKernelTestCase
{
    use MatchesContract;

    private const string BASE_URL = 'http://localhost:8080';

    /** The frame of the valid request. */
    private const array FRAME = ['max_width' => '60', 'max_height' => '40'];

    /** The client filename of the valid request. */
    private const string CLIENT_FILENAME = 'photo.jpg';

    private string $outputName;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputName = uniqid('contract_test_');
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function croppedImages(): iterable
    {
        yield 'the valid request is cropped to the frame' => ['size' => [(int) self::FRAME['max_width'], (int) self::FRAME['max_height']]];
        yield 'the largest frame side' => [
            'size' => [5000, 40],
            'fields' => ['max_width' => '5000', 'max_height' => '40'],
            'source' => static fn(TestFiles $files): string => $files->jpeg(5000, 40),
        ];
        yield 'JPEG orientation is applied before the frame' => [
            'size' => [200, 300],
            'fields' => ['max_width' => '200', 'max_height' => '300'],
            'source' => static fn(TestFiles $files): string => $files->jpegWithOrientation(300, 200, 6, 'rotated.jpg'),
            'clientFilename' => 'rotated.jpg',
        ];
        yield 'an uppercase extension is accepted' => [
            'size' => [(int) self::FRAME['max_width'], (int) self::FRAME['max_height']],
            'clientFilename' => 'PHOTO.JPG',
        ];
    }

    /**
     * @param list<int> $size
     * @param array<string, string|list<string>> $fields
     * @param ?Closure(TestFiles): string $source
     */
    #[DataProvider('croppedImages')]
    public function testCropsTheImage(
        array $size,
        array $fields = [],
        ?Closure $source = null,
        string $clientFilename = self::CLIENT_FILENAME,
    ): void {
        $response = $this->send($this->validRequest($fields, $source === null ? null : $source($this->files), $clientFilename));

        $storedName = $this->outputName . '_v1.jpg';
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($storedName, $this->json($response)['path']);
        $stored = getimagesize($this->storage . '/' . $storedName);
        $this->assertNotFalse($stored);
        $this->assertSame([$size[0], $size[1], IMAGETYPE_JPEG], [$stored[0], $stored[1], $stored[2]]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function requestAddresses(): iterable
    {
        yield 'the default address' => [self::BASE_URL . '/upload', [], self::BASE_URL];
        yield 'another host and port' => ['http://images.test:8081/upload', [], 'http://images.test:8081'];
        yield 'a forwarded host does not change the url' => ['http://images.test:8081/upload', ['X-Forwarded-Host' => 'evil.test'], 'http://images.test:8081'];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requestAddresses')]
    public function testTheUrlFollowsTheAddressOfTheRequest(string $uri, array $headers, string $origin): void
    {
        $request = $this->validRequest(uri: $uri);
        $request->headers->add($headers);

        $response = $this->send($request);

        $rawBody = $this->body($response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"url":"' . $origin . '/files/' . $this->outputName . '_v1.jpg"', $rawBody);
        $this->assertStringNotContainsString('\/', $rawBody);
    }

    public function testAClientFilenameWithAPathOnlyShapesASafeNameInStorage(): void
    {
        $publicDir = __DIR__ . '/../../public/';
        $publicBefore = scandir($publicDir);

        $response = $this->send($this->validRequest(clientFilename: '../public/shell.jpg', withOutputName: false));

        $path = $this->json($response)['path'] ?? null;
        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsString($path);
        $this->assertMatchesRegularExpression('/^resized_shell_\w+_v1\.jpg$/', $path);
        $this->assertFileExists($this->storage . '/' . $path);
        $this->assertSame($publicBefore, scandir($publicDir));
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function rejectedRequests(): iterable
    {
        yield 'empty file' => [
            'source' => static fn(TestFiles $files): string => $files->withContent('', 'source'),
            'errors' => [['file', 'empty']],
        ];
        yield 'file over 5 MB' => [
            'source' => static fn(TestFiles $files): string => $files->oversizedJpeg(5 * 1024 * 1024),
            'errors' => [['file', 'too_large']],
        ];
        yield 'GIF' => [
            'source' => static fn(TestFiles $files): string => $files->gif(150, 150),
            'clientFilename' => 'photo.gif',
            'errors' => [['file', 'unsupported_type']],
        ];
        yield 'GIF polyglot named .jpg' => [
            'source' => static fn(TestFiles $files): string => $files->withContent("GIF89a\x01\x00\x01\x00<?php system(\$_GET['c']); ?>", 'shell.jpg'),
            'clientFilename' => 'shell.jpg',
            'errors' => [['file', 'unsupported_type']],
        ];
        yield 'PNG named .jpg' => [
            'source' => static fn(TestFiles $files): string => $files->png(150, 150),
            'errors' => [['file', 'extension_mismatch']],
        ];
        yield 'file over 5000 px wide' => [
            'source' => static fn(TestFiles $files): string => $files->jpeg(5001, 1),
            'errors' => [['file', 'dimensions_too_large']],
        ];
        yield 'file smaller than the frame' => [
            'source' => static fn(TestFiles $files): string => $files->jpeg(50, 30),
            'errors' => [['file', 'smaller_than_frame']],
        ];
        yield 'upload over the PHP upload limit' => ['uploadError' => UPLOAD_ERR_INI_SIZE, 'errors' => [['file', 'too_large']]];
        yield 'upload over the PHP form limit' => ['uploadError' => UPLOAD_ERR_FORM_SIZE, 'errors' => [['file', 'too_large']]];
        yield 'no file sent' => ['uploadError' => UPLOAD_ERR_NO_FILE, 'errors' => [['file', 'required']]];
        yield 'partly uploaded file' => ['status' => 400, 'uploadError' => UPLOAD_ERR_PARTIAL, 'errors' => [[null, 'malformed_request']]];
        yield 'frame side above 5000' => ['fields' => ['max_width' => '5001'], 'errors' => [['max_width', 'out_of_range']]];
        yield 'negative frame side' => ['fields' => ['max_height' => '-1'], 'errors' => [['max_height', 'out_of_range']]];
        yield 'field sent as an array comes with the errors of other fields' => [
            'fields' => ['max_width' => '39', 'service' => ['s3']],
            'errors' => [['max_width', 'out_of_range'], ['service', 'unsupported']],
        ];
        yield 'image sent as an array with a file conflicts with the file' => [
            'fields' => ['image' => ['landscape.jpg']],
            'errors' => [['image', 'conflicts_with_file']],
        ];
        yield 'errors of different fields come together' => [
            'source' => static fn(TestFiles $files): string => $files->gif(150, 150),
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
        yield 'output_filename sent as an array' => [
            'fields' => ['output_filename' => ['thumbnail']],
            'errors' => [['output_filename', 'invalid_characters']],
        ];
        yield 'output name with path traversal' => [
            'fields' => ['output_filename' => '../../etc/passwd'],
            'errors' => [['output_filename', 'invalid_characters']],
        ];
        yield 'output name over 100 characters' => [
            'fields' => ['output_filename' => str_repeat('a', 101)],
            'errors' => [['output_filename', 'too_long']],
        ];
        yield 'output name with a trailing newline' => [
            'fields' => ['output_filename' => "thumbnail\n"],
            'errors' => [['output_filename', 'invalid_characters']],
        ];
    }

    /**
     * @param list<array{?string, string}> $errors
     * @param array<string, string|list<string>> $fields
     * @param ?Closure(TestFiles): string $source
     */
    #[DataProvider('rejectedRequests')]
    public function testRejectsTheRequest(
        array $errors,
        int $status = 422,
        array $fields = [],
        ?Closure $source = null,
        string $clientFilename = self::CLIENT_FILENAME,
        int $uploadError = UPLOAD_ERR_OK,
    ): void {
        $request = $this->validRequest($fields, $source === null ? null : $source($this->files), $clientFilename, $uploadError);
        $response = $this->send($request);

        $this->assertErrorEnvelope($status, $errors, $response);
        $this->assertSame([], $this->storedFiles());
    }

    #[DataProviderExternal(UndecodableImageData::class, 'images')]
    public function testAnImageThatDoesNotDecodeIsAnUnsupportedType(string $name, string $content): void
    {
        $response = $this->send($this->validRequest([], $this->files->withContent($content, $name), $name, UPLOAD_ERR_OK));

        $this->assertErrorEnvelope(422, [['file', 'unsupported_type']], $response);
    }

    /**
     * What is left of a request that PHP cut short or that never had a file part: the upload errors of the file
     * parts, the fields, and the headers of the request.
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
        yield 'an image sent as an array without a file is not found' => [
            'errors' => [['image', 'not_found']],
            'fields' => self::FRAME + ['service' => 'local', 'output_filename' => 'thumbnail', 'image' => ['landscape.jpg']],
        ];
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
        $files = array_map(fn(int $error): UploadedFile => $this->uploadedFile('/not/uploaded', self::CLIENT_FILENAME, $error), $uploadErrors);
        $request = $this->multipartRequest('/upload', $files, $fields);
        $request->headers->add($headers);

        $this->assertErrorEnvelope($status, $errors, $this->send($request));
        $this->assertSame([], $this->storedFiles());
    }

    public function testAStorageFailureReturnsTheErrorEnvelope(): void
    {
        $failure = new RuntimeException('Storage offline');
        $logger = new SpyLogger();
        $kernel = self::bootKernel();
        self::getContainer()->set(StorageRegistry::class, new ThrowingStorageRegistry($failure));
        self::getContainer()->set(LoggerInterface::class, $logger);

        $response = $kernel->handle($this->validRequest());

        $this->assertMatchesContract('post', '/upload', $response);
        $this->assertErrorEnvelope(500, [[null, 'server_error']], $response);
        $this->assertCount(1, $logger->records);
        $this->assertSame(['error', $failure], [$logger->records[0][0], $logger->records[0][2]['exception']]);
    }

    public function testMethodNotAllowedResponseMatchesTheContract(): void
    {
        $response = $this->send(self::request('PUT', '/upload'));

        $this->assertSame('GET, POST, HEAD', $this->header($response, 'Allow'));
        $this->assertErrorEnvelope(405, [[null, 'method_not_allowed']], $response);
    }

    /**
     * The valid request every test starts from: a 150 × 150 image, the 60 × 40 frame and the local service.
     * The fields a test passes replace the defaults; everything else stays valid.
     *
     * @param array<string, string|list<string>> $fields
     */
    private function validRequest(
        array $fields = [],
        ?string $source = null,
        string $clientFilename = self::CLIENT_FILENAME,
        int $uploadError = UPLOAD_ERR_OK,
        bool $withOutputName = true,
        string $uri = self::BASE_URL . '/upload',
    ): Request {
        $defaults = ['service' => 'local'] + ($withOutputName ? ['output_filename' => $this->outputName] : []);

        return $this->multipartRequest(
            $uri,
            ['file' => $this->uploadedFile($source ?? $this->files->jpeg(150, 150), $clientFilename, $uploadError)],
            $fields + self::FRAME + $defaults,
        );
    }

    /** @return list<string> everything in the storage directory but the input directory, partial files included */
    private function storedFiles(): array
    {
        return array_values(array_diff(scandir($this->storage) ?: [], ['.', '..', basename($this->input)]));
    }

    private function send(Request $request): Response
    {
        $response = $this->handle($request);
        $this->assertMatchesContract('post', '/upload', $response);

        return $response;
    }
}
