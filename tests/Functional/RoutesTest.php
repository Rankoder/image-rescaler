<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tests\Support\HttpTestHelpers;
use Tests\Support\SpyLogger;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;
use Throwable;
use TypeError;

final class RoutesTest extends TestCase
{
    use HttpTestHelpers;

    private TestFiles $files;
    private Wiring $wiring;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->wiring = Wiring::forDirectory($this->files->directory());
    }

    protected function tearDown(): void
    {
        $this->files->remove();
    }

    #[RunInSeparateProcess]
    public function testRoutesScriptEmitsHealthResponse(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/health';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        ob_start();
        try {
            require __DIR__ . '/../../public/index.php';
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertSame(200, http_response_code());
        $this->assertSame('{"status":"ok"}', $output);
    }

    #[RunInSeparateProcess]
    public function testFrontControllerNameInThePathIsNotFound(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/index.php/health';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/../../public/index.php';

        ob_start();
        try {
            require __DIR__ . '/../../public/index.php';
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertSame(404, http_response_code());
        $this->assertSame('{"status":"error","errors":[{"field":null,"code":"not_found","message":"Not found."}]}', $output);
    }

    #[RunInSeparateProcess]
    public function testRoutesScriptReturnsJsonServerErrorWhenKernelBootFails(): void
    {
        $logFile = $this->files->directory() . '/php-error.log';
        ini_set('error_log', $logFile);

        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'invalid-env';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/health';
        $_SERVER['SCRIPT_NAME'] = '/index.php';

        ob_start();
        try {
            require __DIR__ . '/../../public/index.php';
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertSame(500, http_response_code());
        $this->assertSame('{"status":"error","errors":[{"field":null,"code":"server_error","message":"The image could not be processed or stored."}]}', $output);
        $this->assertStringNotContainsString('<', $output);
        $this->assertStringNotContainsString('invalid-env', $output);
        $this->assertStringContainsString('invalid-env', (string) file_get_contents($logFile));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notFoundRoutes(): iterable
    {
        yield 'unknown path' => ['GET', '/nope'];
        yield 'POST /health' => ['POST', '/health'];
        yield 'trailing slash /files/thumb.jpg/' => ['GET', '/files/thumb.jpg/'];
        // Request::create() reads a bare //health as a host, so the URI is absolute
        yield 'double slash //health' => ['GET', 'http://localhost//health'];
        yield 'trailing slash /health/' => ['GET', '/health/'];
    }

    #[DataProvider('notFoundRoutes')]
    public function testUnmatchedRoutesReturnNotFound(string $method, string $uri): void
    {
        $response = $this->wiring->httpKernel()->handle(self::request($method, $uri));

        $this->assertErrorEnvelope(404, [[null, 'not_found']], $response);
    }

    public function testPercentEncodedRoutePathIsRouted(): void
    {
        $response = $this->wiring->httpKernel()->handle(self::request('GET', '/%68ealth'));

        $this->assertSame([200, '{"status":"ok"}'], [$response->getStatusCode(), $this->body($response)]);
    }

    public function testEncodedFileNameFindsTheStoredFile(): void
    {
        $this->files->jpeg(60, 40, 'storage/a_b.jpg');

        $file = $this->wiring->httpKernel()->handle(self::request('GET', '/files/a%5Fb.jpg'));

        $this->assertSame([200, 'image/jpeg'], [$file->getStatusCode(), $this->header($file, 'Content-Type')]);
    }

    public function testQueryStringIsIgnoredDuringRouting(): void
    {
        $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');
        $kernel = $this->wiring->httpKernel();

        $file = $kernel->handle(self::request('GET', '/files/thumb_v1.jpg?v=1'));

        $this->assertSame([200, 'image/jpeg'], [$file->getStatusCode(), $this->header($file, 'Content-Type')]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function headSuccessRoutes(): iterable
    {
        yield 'health' => ['/health', ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store, private']];
        yield 'images' => ['/images', ['Content-Type' => 'application/json']];
        yield 'file' => ['/files/thumb_v1.jpg', [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'max-age=86400, public',
            'Last-Modified' => '',
        ]];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('headSuccessRoutes')]
    public function testHeadOnSuccessRoutesPreservesHeadersAndReturnsEmptyBody(string $uri, array $headers): void
    {
        $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');
        $kernel = $this->wiring->httpKernel();

        $response = $kernel->handle(self::request('HEAD', $uri));

        $this->assertSame(200, $response->getStatusCode());
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $this->header($response, $name));
        }
        $this->assertSame('', $this->body($response));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function headNotFoundUris(): iterable
    {
        yield 'missing file' => ['/files/missing.jpg'];
        yield 'POST-only route' => ['/upload'];
    }

    #[DataProvider('headNotFoundUris')]
    public function testHeadOnNotFoundRoutesReturns404WithEmptyBody(string $uri): void
    {
        $response = $this->wiring->httpKernel()->handle(self::request('HEAD', $uri));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json', $this->header($response, 'Content-Type'));
        $this->assertSame('', $this->body($response));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unsupportedMethods(): iterable
    {
        yield 'OPTIONS' => ['OPTIONS', '/health'];
        yield 'custom FOO' => ['FOO', '/upload'];
        yield 'PUT on unknown route' => ['PUT', '/nieistnieje'];
        yield 'lowercase get' => ['get', '/health'];
    }

    #[DataProvider('unsupportedMethods')]
    public function testUnsupportedMethodReturnsMethodNotAllowedWithAllowHeader(string $method, string $uri): void
    {
        $logger = new SpyLogger();
        $response = $this->wiring->httpKernel(logger: $logger)->handle(self::request($method, $uri));

        $this->assertSame('GET, POST, HEAD', $this->header($response, 'Allow'));
        $this->assertErrorEnvelope(405, [[null, 'method_not_allowed']], $response);
        $this->assertSame([], $logger->records);
    }

    public function testPostWithMethodOverrideHeaderIsHandledAsPlainPost(): void
    {
        $kernel = $this->wiring->httpKernel();
        $request = $this->multipartRequest(
            '/images',
            ['file' => $this->uploadedFile($this->files->jpeg(150, 150, 'source.jpg'), 'photo.jpg')],
        );
        $request->headers->set('X-HTTP-Method-Override', 'DELETE');

        $response = $kernel->handle($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['status' => 'success', 'name' => 'photo.jpg'], $this->json($response));
    }

    /**
     * @return iterable<string, array{'GET /images'|'GET /files/{name}'|'HEAD /files/{name}', Request, Throwable}>
     */
    public static function serverFailures(): iterable
    {
        $secret = '/var/www/storage/secret AKIAIOSFODNN7EXAMPLE';

        yield 'GET /images RuntimeException' => ['GET /images', self::request('GET', '/images'), new RuntimeException($secret)];
        yield 'GET /files/{name} TypeError' => ['GET /files/{name}', self::request('GET', '/files/thumb_v1.jpg'), new TypeError($secret)];
        yield 'HEAD /files/{name} TypeError' => ['HEAD /files/{name}', self::request('HEAD', '/files/thumb_v1.jpg'), new TypeError($secret)];
    }

    /**
     * @param 'GET /images'|'GET /files/{name}'|'HEAD /files/{name}' $route
     */
    #[DataProvider('serverFailures')]
    public function testFailureOnAnyRouteReturns500WithoutLeakingDetails(string $route, Request $request, Throwable $failure): void
    {
        $logger = new SpyLogger();
        $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');
        $kernel = $this->failingKernel($route, $failure, $logger);

        $response = $kernel->handle($request);
        $body = $this->body($response);

        $this->assertSame(500, $response->getStatusCode());
        if ($request->getMethod() === 'HEAD') {
            $this->assertSame('application/json', $this->header($response, 'Content-Type'));
            $this->assertSame('', $body);
        } else {
            $this->assertErrorEnvelope(500, [[null, 'server_error']], $response);
        }
        $this->assertStringNotContainsString('/var/www', $body);
        $this->assertStringNotContainsString('AKIA', $body);
        $this->assertStringNotContainsString('secret', $body);
        $this->assertCount(1, $logger->records);
        $this->assertSame(['error', $failure], [$logger->records[0][0], $logger->records[0][2]['exception']]);
    }

    public function testClientErrorsDoNotLogErrors(): void
    {
        $logger = new SpyLogger();
        $kernel = $this->wiring->httpKernel(logger: $logger);

        $kernel->handle(self::request('GET', '/nope'));
        $kernel->handle($this->multipartRequest('/upload', contentType: 'application/json'));
        $kernel->handle($this->multipartRequest('/images', contentType: 'application/json'));
        $kernel->handle($this->multipartRequest('/upload'));
        $kernel->handle($this->multipartRequest('/images'));

        $this->assertSame([], $logger->records);
    }

    /**
     * @param 'GET /images'|'GET /files/{name}'|'HEAD /files/{name}' $route
     */
    private function failingKernel(string $route, Throwable $failure, SpyLogger $logger): HttpKernelInterface
    {
        $throwingFileController = new class ($failure) {
            public function __construct(private Throwable $failure) {}

            public function show(string $name): never
            {
                throw $this->failure;
            }
        };

        $failingLibrary = new class ($failure) implements ImageLibrary {
            public function __construct(private Throwable $failure) {}

            public function names(): array
            {
                throw $this->failure;
            }

            public function path(string $name): ?string
            {
                return null;
            }

            public function addWithinLimit(string $sourcePath, string $name, int $limit): ImageAddOutcome
            {
                throw $this->failure;
            }
        };

        $failingProcessor = new class ($failure) implements ImageProcessor {
            public function __construct(private Throwable $failure) {}

            public function cover(string $sourcePath, int $width, int $height, ImageFormat $format): string
            {
                throw $this->failure;
            }

            public function reencode(string $sourcePath, ImageFormat $format): string
            {
                throw $this->failure;
            }
        };

        return match ($route) {
            'GET /images' => $this->wiring->httpKernel(
                imageLibrary: $failingLibrary,
                imageProcessor: $failingProcessor,
                logger: $logger,
            ),
            'GET /files/{name}', 'HEAD /files/{name}' => $this->wiring->httpKernel(
                fileController: $throwingFileController,
                logger: $logger,
            ),
        };
    }
}
