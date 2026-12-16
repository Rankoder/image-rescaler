<?php

declare(strict_types=1);

namespace Tests\Contract;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\SpyLogger;
use Tests\Support\TestFiles;
use Tests\Support\ThrowingStorageRegistry;
use Tests\Support\Wiring;

/**
 * One case per rule of openapi.yaml; every response is also checked against the contract.
 *
 * A row of a data provider names only what differs from the valid request (validRequest()): the fields, the image,
 * the client filename or the upload error, and the expected result.
 */
final class UploadContractTest extends TestCase
{
    use MatchesContract;

    private const string BASE_URL = 'http://localhost:8080';

    /** The frame of the valid request. */
    private const array FRAME = ['max_width' => '60', 'max_height' => '40'];

    /** The client filename of the valid request. */
    private const string CLIENT_FILENAME = 'photo.jpg';

    private TestFiles $files;
    private Wiring $wiring;
    private string $outputName;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->wiring = Wiring::forDirectory($this->files->directory());
        $this->outputName = uniqid('contract_test_');
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function croppedImages(): iterable
    {
        yield 'the valid request is cropped to the frame' => [
            'size' => [(int) self::FRAME['max_width'], (int) self::FRAME['max_height']],
        ];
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
        $response = $this->upload($fields, $source === null ? null : $source($this->files), $clientFilename);

        $storedName = $this->outputName . '_v1.jpg';
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($storedName, $this->json($response)['path']);
        $stored = getimagesize($this->wiring->storedPath($storedName));
        $this->assertNotFalse($stored);
        $this->assertSame([$size[0], $size[1], IMAGETYPE_JPEG], [$stored[0], $stored[1], $stored[2]]);
    }

    public function testSuccessResponseDoesNotEscapeSlashesInUrl(): void
    {
        $response = $this->upload();

        $storedName = $this->outputName . '_v1.jpg';
        $rawBody = $this->body($response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"url":"' . self::BASE_URL . '/files/' . $storedName . '"', $rawBody);
        $this->assertStringNotContainsString('\/', $rawBody);
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function requestAddresses(): iterable
    {
        yield 'another host and port' => ['http://images.test:8081/upload', [], 'http://images.test:8081'];
        yield 'a forwarded host does not change the url' => [
            'http://images.test:8081/upload',
            ['X-Forwarded-Host' => 'evil.test'],
            'http://images.test:8081',
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('requestAddresses')]
    public function testTheUrlFollowsTheAddressOfTheRequest(string $uri, array $headers, string $origin): void
    {
        $request = $this->validRequest(uri: $uri);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        $response = $this->send($request);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($origin . '/files/' . $this->outputName . '_v1.jpg', $this->json($response)['url']);
    }

    public function testAClientFilenameWithAPathOnlyShapesASafeNameInStorage(): void
    {
        $publicDir = __DIR__ . '/../../public/';
        $publicBefore = scandir($publicDir);

        $response = $this->upload(clientFilename: '../public/shell.jpg', withOutputName: false);

        $path = $this->json($response)['path'] ?? null;
        $this->assertSame(200, $response->getStatusCode());
        $this->assertIsString($path);
        $this->assertMatchesRegularExpression('/^resized_shell_\w+_v1\.jpg$/', $path);
        $this->assertFileExists($this->wiring->storedPath($path));
        $this->assertSame($publicBefore, scandir($publicDir));
    }

    public function testARequestThatIsNotMultipartIsMalformed(): void
    {
        $request = $this->multipartRequest('/upload', contentType: 'application/json');

        $response = $this->wiring->httpKernel()->handle($request);

        $this->assertErrors(400, [[null, 'malformed_request']], 'post', '/upload', $response);
    }

    public function testMissingRequiredFieldsAreAllReportedAtOnce(): void
    {
        $response = $this->send($this->multipartRequest('/upload'));

        $this->assertErrors(422, [['file', 'required'], ['max_width', 'required'], ['max_height', 'required']], 'post', '/upload', $response);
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
        yield 'upload over the PHP upload limit' => [
            'uploadError' => UPLOAD_ERR_INI_SIZE,
            'errors' => [['file', 'too_large']],
        ];
        yield 'upload over the PHP form limit' => [
            'uploadError' => UPLOAD_ERR_FORM_SIZE,
            'errors' => [['file', 'too_large']],
        ];
        yield 'no file sent' => [
            'uploadError' => UPLOAD_ERR_NO_FILE,
            'errors' => [['file', 'required']],
        ];
        yield 'partly uploaded file' => [
            'status' => 400,
            'uploadError' => UPLOAD_ERR_PARTIAL,
            'errors' => [[null, 'malformed_request']],
        ];
        yield 'frame side above 5000' => [
            'fields' => ['max_width' => '5001'],
            'errors' => [['max_width', 'out_of_range']],
        ];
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
            'fields' => [
                'max_width' => '39',
                'max_height' => 'abc',
                'service' => 'ftp',
                'output_filename' => '../x',
            ],
            'errors' => [
                ['file', 'unsupported_type'],
                ['max_width', 'out_of_range'],
                ['max_height', 'not_integer'],
                ['service', 'unsupported'],
                ['output_filename', 'invalid_characters'],
            ],
        ];
        yield 'service sent as an array' => [
            'fields' => ['service' => ['s3']],
            'errors' => [['service', 'unsupported']],
        ];
        yield 'max_width sent as an array' => [
            'fields' => ['max_width' => ['60']],
            'errors' => [['max_width', 'not_integer']],
        ];
        yield 'max_height sent as an array' => [
            'fields' => ['max_height' => ['40']],
            'errors' => [['max_height', 'not_integer']],
        ];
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
        $response = $this->upload(
            $fields,
            $source === null ? null : $source($this->files),
            $clientFilename,
            $uploadError,
        );

        $this->assertErrors($status, $errors, 'post', '/upload', $response);
        $this->assertSame([], $this->wiring->storedMatching($this->outputName));
    }

    public function testAChunkedRequestWithAnOversizedFileReportsTheFileAlone(): void
    {
        // no Content-Length: PHP may have dropped the fields after the file, so the file is reported alone
        $request = $this->multipartRequest('/upload', ['file' => $this->uploadedFile($this->validImage(), self::CLIENT_FILENAME, UPLOAD_ERR_INI_SIZE)]);

        $this->assertErrors(422, [['file', 'too_large']], 'post', '/upload', $this->send($request));
    }

    public function testAKnownLengthRequestWithAnOversizedFileStillReportsItsOtherFields(): void
    {
        $request = $this->multipartRequest(
            '/upload',
            ['file' => $this->uploadedFile($this->validImage(), self::CLIENT_FILENAME, UPLOAD_ERR_INI_SIZE)],
            ['max_width' => '39'],
        );
        $request->headers->set('Content-Length', '1024');

        $this->assertErrors(422, [
            ['file', 'too_large'],
            ['max_width', 'out_of_range'],
            ['max_height', 'required'],
        ], 'post', '/upload', $this->send($request));
    }

    public function testARequestOverThePhpPostLimitIsTooLargeRatherThanMissingEverything(): void
    {
        // PHP hands such a request over with no fields and no files
        $request = $this->multipartRequest('/upload');
        $request->headers->set('Content-Length', (string) ($this->wiring->postMaxSize() + 1));

        $this->assertErrors(422, [['file', 'too_large']], 'post', '/upload', $this->send($request));
    }

    public function testAnImageSentAsAnArrayWithoutAFileIsNotFound(): void
    {
        $request = $this->multipartRequest('/upload', fields: self::FRAME + [
            'service' => 'local',
            'output_filename' => $this->outputName,
            'image' => ['landscape.jpg'],
        ]);

        $this->assertErrors(422, [['image', 'not_found']], 'post', '/upload', $this->send($request));
    }

    public function testAStorageFailureReturnsTheErrorEnvelope(): void
    {
        $failure = new RuntimeException('Storage offline');
        $logger = new SpyLogger();
        $kernel = $this->wiring->httpKernel(
            storages: new ThrowingStorageRegistry($failure),
            logger: $logger,
        );

        $this->assertErrors(500, [[null, 'server_error']], 'post', '/upload', $kernel->handle($this->validRequest()));
        $this->assertCount(1, $logger->records);
        $this->assertSame(['error', $failure], [$logger->records[0][0], $logger->records[0][2]['exception']]);
    }

    public function testMethodNotAllowedResponseMatchesTheContract(): void
    {
        $response = $this->wiring->httpKernel()->handle(self::request('PUT', '/upload'));

        $this->assertSame('GET, POST, HEAD', $this->header($response, 'Allow'));
        $this->assertErrors(405, [[null, 'method_not_allowed']], 'post', '/upload', $response);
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
            ['file' => $this->uploadedFile($source ?? $this->validImage(), $clientFilename, $uploadError)],
            $fields + self::FRAME + $defaults,
        );
    }

    /**
     * @param array<string, string|list<string>> $fields
     */
    private function upload(
        array $fields = [],
        ?string $source = null,
        string $clientFilename = self::CLIENT_FILENAME,
        int $uploadError = UPLOAD_ERR_OK,
        bool $withOutputName = true,
    ): Response {
        return $this->send($this->validRequest($fields, $source, $clientFilename, $uploadError, $withOutputName));
    }

    private function validImage(): string
    {
        return $this->files->jpeg(150, 150);
    }

    private function send(Request $request): Response
    {
        $response = $this->wiring->httpKernel()->handle($request);
        $this->assertMatchesContract('post', '/upload', $response);

        return $response;
    }
}
