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

    public function testCropsTheImageToExactlyTheFrame(): void
    {
        $response = $this->upload();

        $storedName = $this->outputName . '_v1.jpg';
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($storedName, $this->json($response)['path']);
        $size = getimagesize($this->wiring->storedPath($storedName));
        $this->assertNotFalse($size);
        $this->assertSame(
            [(int) self::FRAME['max_width'], (int) self::FRAME['max_height'], IMAGETYPE_JPEG],
            [$size[0], $size[1], $size[2]],
        );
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
     * @return iterable<string, array{Closure(TestFiles): string, string, string}>
     */
    public static function rejectedFiles(): iterable
    {
        yield 'empty file' => [
            static fn(TestFiles $files): string => $files->withContent('', 'source'),
            'photo.jpg',
            'empty',
        ];
        yield 'over 5 MB' => [
            static fn(TestFiles $files): string => $files->oversizedJpeg(5 * 1024 * 1024),
            'photo.jpg',
            'too_large',
        ];
        yield 'GIF' => [static fn(TestFiles $files): string => $files->gif(150, 150), 'photo.gif', 'unsupported_type'];
        yield 'GIF polyglot named .jpg' => [
            static fn(TestFiles $files): string => $files->withContent("GIF89a\x01\x00\x01\x00<?php system(\$_GET['c']); ?>", 'shell.jpg'),
            'shell.jpg',
            'unsupported_type',
        ];
        yield 'PNG named .jpg' => [static fn(TestFiles $files): string => $files->png(150, 150), 'photo.jpg', 'extension_mismatch'];
        yield 'over 5000 px wide' => [static fn(TestFiles $files): string => $files->jpeg(5001, 1), 'photo.jpg', 'dimensions_too_large'];
        yield 'smaller than the frame' => [static fn(TestFiles $files): string => $files->jpeg(50, 30), 'photo.jpg', 'smaller_than_frame'];
    }

    /**
     * @param Closure(TestFiles): string $source
     */
    #[DataProvider('rejectedFiles')]
    public function testRejectsTheFile(Closure $source, string $clientFilename, string $code): void
    {
        $response = $this->upload(source: $source($this->files), clientFilename: $clientFilename);

        $this->assertErrors(422, [['file', $code]], 'post', '/upload', $response);
        $this->assertSame([], $this->wiring->storedMatching($this->outputName));
    }

    public function testAFileOverThePhpUploadLimitIsTooLarge(): void
    {
        $response = $this->upload(uploadError: UPLOAD_ERR_INI_SIZE);

        $this->assertErrors(422, [['file', 'too_large']], 'post', '/upload', $response);
    }

    public function testARequestOverThePhpPostLimitIsTooLargeRatherThanMissingEverything(): void
    {
        // PHP hands such a request over with no fields and no files
        $request = $this->multipartRequest('/upload');
        $request->headers->set('Content-Length', (string) ($this->wiring->postMaxSize() + 1));

        $this->assertErrors(422, [['file', 'too_large']], 'post', '/upload', $this->send($request));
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

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function fieldsSentAsArrays(): iterable
    {
        yield 'service' => ['service', ['s3'], 'unsupported'];
        yield 'max_width' => ['max_width', ['60'], 'not_integer'];
        yield 'max_height' => ['max_height', ['40'], 'not_integer'];
        yield 'output_filename' => ['output_filename', ['thumbnail'], 'invalid_characters'];
    }

    /**
     * @param list<string> $value
     */
    #[DataProvider('fieldsSentAsArrays')]
    public function testAFieldSentAsAnArrayIsRejectedByItsOwnRule(string $field, array $value, string $code): void
    {
        $response = $this->upload([$field => $value]);

        $this->assertErrors(422, [[$field, $code]], 'post', '/upload', $response);
    }

    public function testAFieldSentAsAnArrayComesTogetherWithTheErrorsOfOtherFields(): void
    {
        $response = $this->upload([
            'max_width' => '39',
            'service' => ['s3'],
        ]);

        $this->assertErrors(422, [['max_width', 'out_of_range'], ['service', 'unsupported']], 'post', '/upload', $response);
    }

    public function testAnImageSentAsAnArrayWithAFileConflictsWithTheFile(): void
    {
        $response = $this->upload(['image' => ['landscape.jpg']]);

        $this->assertErrors(422, [['image', 'conflicts_with_file']], 'post', '/upload', $response);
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

    public function testAcceptsTheFrameLimits(): void
    {
        $response = $this->upload(['max_width' => '5000', 'max_height' => '40'], source: $this->files->jpeg(5000, 40));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesContract('post', '/upload', $response);
    }

    public function testAppliesJpegExifOrientationBeforeFrameValidationAndOutput(): void
    {
        $response = $this->upload(
            ['max_width' => '200', 'max_height' => '300'],
            source: $this->files->jpegWithOrientation(300, 200, 6, 'rotated.jpg'),
            clientFilename: 'rotated.jpg',
        );

        $storedName = $this->outputName . '_v1.jpg';
        $this->assertSame(200, $response->getStatusCode());
        $this->assertMatchesContract('post', '/upload', $response);
        $size = getimagesize($this->wiring->storedPath($storedName));
        $this->assertNotFalse($size);
        $this->assertSame([200, 300, IMAGETYPE_JPEG], [$size[0], $size[1], $size[2]]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function rejectedOutputNames(): iterable
    {
        yield 'path traversal' => ['../../etc/passwd', 'invalid_characters'];
        yield 'over 100 characters' => [str_repeat('a', 101), 'too_long'];
        yield 'trailing newline' => ["thumbnail\n", 'invalid_characters'];
    }

    #[DataProvider('rejectedOutputNames')]
    public function testRejectsTheOutputFilename(string $outputFilename, string $code): void
    {
        $response = $this->upload(['output_filename' => $outputFilename]);

        $this->assertErrors(422, [['output_filename', $code]], 'post', '/upload', $response);
    }

    public function testErrorsOfDifferentFieldsComeTogether(): void
    {
        $response = $this->upload(
            [
                'max_width' => '39',
                'max_height' => 'abc',
                'service' => 'ftp',
                'output_filename' => '../x',
            ],
            source: $this->files->gif(150, 150),
            clientFilename: 'photo.gif',
        );

        $this->assertErrors(422, [
            ['file', 'unsupported_type'],
            ['max_width', 'out_of_range'],
            ['max_height', 'not_integer'],
            ['service', 'unsupported'],
            ['output_filename', 'invalid_characters'],
        ], 'post', '/upload', $response);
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

    public function testAFileNotSentIsRequired(): void
    {
        $response = $this->upload(uploadError: UPLOAD_ERR_NO_FILE);

        $this->assertErrors(422, [['file', 'required']], 'post', '/upload', $response);
    }

    public function testAPartlyUploadedFileIsMalformed(): void
    {
        $response = $this->upload(uploadError: UPLOAD_ERR_PARTIAL);

        $this->assertErrors(400, [[null, 'malformed_request']], 'post', '/upload', $response);
    }

    public function testAFileOverThePhpFormLimitIsTooLarge(): void
    {
        $response = $this->upload(uploadError: UPLOAD_ERR_FORM_SIZE);

        $this->assertErrors(422, [['file', 'too_large']], 'post', '/upload', $response);
    }

    public function testAnUppercaseExtensionIsAccepted(): void
    {
        $response = $this->upload(clientFilename: 'PHOTO.JPG');

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testRejectsAFrameSideAbove5000(): void
    {
        $response = $this->upload(['max_width' => '5001']);

        $this->assertErrors(422, [['max_width', 'out_of_range']], 'post', '/upload', $response);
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
