<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\StoredFileReader;
use App\Domain\ValueObjects\StoredFileInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;
use Tests\Support\AppTestCase;
use Tests\Support\HttpTestHelpers;
use Tests\Support\TestFiles;
use Throwable;
use TypeError;

/**
 * The routes through the kernel, and the front controller public/index.php in a process of its own.
 */
final class RoutesTest extends AppTestCase
{
    use HttpTestHelpers;

    private const string SERVER_ERROR = '{"status":"error","errors":[{"field":null,"code":"server_error","message":"The image could not be processed or stored."}]}';

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function frontControllerRequests(): iterable
    {
        yield 'health' => ['/health', 200, '{"status":"ok"}'];
        yield 'the front controller name in the path is not found' => [
            '/index.php/health',
            404,
            '{"status":"error","errors":[{"field":null,"code":"not_found","message":"Not found."}]}',
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('frontControllerRequests')]
    public function testTheFrontControllerAnswersTheRequest(string $uri, int $status, string $body): void
    {
        $output = $this->runFrontController($uri);

        $this->assertSame($status, http_response_code());
        $this->assertSame($body, $output);
    }

    #[RunInSeparateProcess]
    public function testTheFrontControllerReturnsJsonServerErrorWhenKernelBootFails(): void
    {
        $logFile = $this->files->add('php-error.log');
        ini_set('error_log', $logFile);
        $this->setEnvironment(['APP_ENV' => 'invalid-env']);

        $output = $this->runFrontController('/health');

        $this->assertSame(500, http_response_code());
        $this->assertSame(self::SERVER_ERROR, $output);
        $this->assertStringContainsString('invalid-env', (string) file_get_contents($logFile));
    }

    /**
     * @return iterable<string, array{string, string, int, string, 4?: array<string, string>}>
     */
    public static function clientErrors(): iterable
    {
        $allow = ['Allow' => 'GET, POST, HEAD'];

        yield 'unknown path' => ['GET', '/nope', 404, 'not_found'];
        yield 'POST /health' => ['POST', '/health', 404, 'not_found'];
        yield 'trailing slash /files/thumb.jpg/' => ['GET', '/files/thumb.jpg/', 404, 'not_found'];
        // Request::create() reads a bare //health as a host, so the URI is absolute
        yield 'double slash //health' => ['GET', 'http://localhost//health', 404, 'not_found'];
        yield 'trailing slash /health/' => ['GET', '/health/', 404, 'not_found'];
        yield 'OPTIONS' => ['OPTIONS', '/health', 405, 'method_not_allowed', $allow];
        yield 'custom FOO' => ['FOO', '/upload', 405, 'method_not_allowed', $allow];
        yield 'PUT on unknown route' => ['PUT', '/nieistnieje', 405, 'method_not_allowed', $allow];
        yield 'lowercase get' => ['get', '/health', 405, 'method_not_allowed', $allow];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('clientErrors')]
    public function testARouteOrMethodThatDoesNotExistIsAClientError(string $method, string $uri, int $status, string $code, array $headers = []): void
    {
        $response = $this->handle(self::request($method, $uri));

        $this->assertErrorEnvelope($status, [[null, $code]], $response);
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $this->header($response, $name));
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function routedPaths(): iterable
    {
        yield 'a percent-encoded route' => ['/%68ealth', 'application/json'];
        yield 'a percent-encoded file name' => ['/files/a%5Fb.jpg', 'image/jpeg'];
        yield 'a query string is ignored' => ['/files/thumb_v1.jpg?v=1', 'image/jpeg'];
    }

    #[DataProvider('routedPaths')]
    public function testRoutesThePathTheClientEncoded(string $uri, string $contentType): void
    {
        $this->files->add('storage/a_b.jpg', TestFiles::image());
        $this->files->add('storage/thumb_v1.jpg', TestFiles::image());

        $response = $this->handle(self::request('GET', $uri));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame($contentType, $this->header($response, 'Content-Type'));
    }

    /**
     * @return iterable<string, array{string, int, array<string, string>}>
     */
    public static function headRoutes(): iterable
    {
        $json = ['Content-Type' => 'application/json'];

        yield 'health' => ['/health', 200, $json + ['Cache-Control' => 'no-store, private']];
        yield 'images' => ['/images', 200, $json];
        yield 'file' => ['/files/thumb_v1.jpg', 200, [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'max-age=86400, public',
            'Last-Modified' => '',
        ]];
        yield 'missing file' => ['/files/missing.jpg', 404, $json];
        yield 'POST-only route' => ['/upload', 404, $json];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('headRoutes')]
    public function testHeadKeepsTheHeadersOfTheAnswerAndSendsNoBody(string $uri, int $status, array $headers): void
    {
        $this->files->add('storage/thumb_v1.jpg', TestFiles::image());

        $response = $this->handle(self::request('HEAD', $uri));

        $this->assertSame($status, $response->getStatusCode());
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $this->header($response, $name));
        }
        $this->assertSame('', $this->body($response));
    }

    public function testPostWithMethodOverrideHeaderIsHandledAsPlainPost(): void
    {
        $request = $this->multipartRequest('/images', ['file' => $this->uploadedFile(TestFiles::image(), 'photo.jpg')]);
        $request->headers->set('X-HTTP-Method-Override', 'DELETE');

        $response = $this->handle($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['status' => 'success', 'name' => 'photo.jpg'], $this->json($response));
    }

    /**
     * @return iterable<string, array{string, string, Throwable, string}>
     */
    public static function serverFailures(): iterable
    {
        $secret = '/var/www/storage/secret AKIAIOSFODNN7EXAMPLE';

        yield 'GET /images RuntimeException' => ['GET', '/images', new RuntimeException($secret), self::SERVER_ERROR];
        yield 'GET /files/{name} TypeError' => ['GET', '/files/thumb_v1.jpg', new TypeError($secret), self::SERVER_ERROR];
        yield 'HEAD /files/{name} TypeError' => ['HEAD', '/files/thumb_v1.jpg', new TypeError($secret), ''];
    }

    #[DataProvider('serverFailures')]
    public function testFailureOnAnyRouteReturns500WithoutLeakingDetails(string $method, string $uri, Throwable $failure, string $body): void
    {
        $failing = new readonly class ($failure) implements ImageLibrary, StoredFileReader {
            public function __construct(private Throwable $failure) {}

            public function names(): array
            {
                throw $this->failure;
            }

            public function path(string $name): ?string
            {
                throw $this->failure;
            }

            public function addWithinLimit(string $sourcePath, string $name, int $limit): ImageAddOutcome
            {
                throw $this->failure;
            }

            public function find(string $name): ?StoredFileInfo
            {
                throw $this->failure;
            }
        };

        $response = $this->handle(self::request($method, $uri), [ImageLibrary::class => $failing, StoredFileReader::class => $failing]);

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('application/json', $this->header($response, 'Content-Type'));
        $this->assertSame($body, $this->body($response));
        $this->assertSame([['error', $failure]], array_map(static fn(array $record): array => [$record[0], $record[2]['exception'] ?? null], $this->logger->records));
    }

    // Runs public/index.php as the web server would and returns what it prints
    private function runFrontController(string $uri): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/../../public/index.php';

        ob_start();
        try {
            require __DIR__ . '/../../public/index.php';
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
