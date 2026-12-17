<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Interfaces\ImageLibrary;
use App\Infrastructure\Controllers\FileController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Tests\Support\HttpTestHelpers;
use Tests\Support\SpyLogger;
use Tests\Support\StorageLayout;
use Tests\Support\TestFiles;
use Tests\Support\UsesTemporaryDirectories;
use Throwable;
use TypeError;

/** The routes through the kernel, and the front controller public/index.php in a process of its own. */
final class RoutesTest extends KernelTestCase
{
    use HttpTestHelpers;
    use UsesTemporaryDirectories;

    private TestFiles $files;

    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new TestFiles();
        $layout = StorageLayout::create($this->files);
        $this->useTemporaryDirectories($layout['storage'], $layout['input']);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTemporaryDirectories();
        $this->files->remove();
    }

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

        $this->assertSame([$status, $body], [http_response_code(), $output]);
    }

    #[RunInSeparateProcess]
    public function testTheFrontControllerReturnsJsonServerErrorWhenKernelBootFails(): void
    {
        $logFile = $this->files->directory() . '/php-error.log';
        ini_set('error_log', $logFile);
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'invalid-env';

        $output = $this->runFrontController('/health');

        $this->assertSame(500, http_response_code());
        $this->assertSame('{"status":"error","errors":[{"field":null,"code":"server_error","message":"The image could not be processed or stored."}]}', $output);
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
        $response = $this->handle(self::request($method, $uri));

        $this->assertErrorEnvelope(404, [[null, 'not_found']], $response);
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
        $this->files->jpeg(60, 40, 'storage/a_b.jpg');
        $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');

        $response = $this->handle(self::request('GET', $uri));

        $this->assertSame([200, $contentType], [$response->getStatusCode(), $this->header($response, 'Content-Type')]);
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
        $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');

        $response = $this->handle(self::request('HEAD', $uri));

        $this->assertSame($status, $response->getStatusCode());
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $this->header($response, $name));
        }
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
        $response = $this->kernelLoggingTo($logger)->handle(self::request($method, $uri));

        $this->assertSame('GET, POST, HEAD', $this->header($response, 'Allow'));
        $this->assertErrorEnvelope(405, [[null, 'method_not_allowed']], $response);
        $this->assertSame([], $logger->records);
    }

    public function testPostWithMethodOverrideHeaderIsHandledAsPlainPost(): void
    {
        $upload = $this->uploadedFile($this->files->jpeg(150, 150, 'source.jpg'), 'photo.jpg');
        $request = $this->multipartRequest('/images', ['file' => $upload]);
        $request->headers->set('X-HTTP-Method-Override', 'DELETE');

        $response = $this->handle($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['status' => 'success', 'name' => 'photo.jpg'], $this->json($response));
    }

    /**
     * @return iterable<string, array{'GET /images'|'GET /files/{name}'|'HEAD /files/{name}', Request, Throwable, string}>
     */
    public static function serverFailures(): iterable
    {
        $secret = '/var/www/storage/secret AKIAIOSFODNN7EXAMPLE';
        $envelope = '{"status":"error","errors":[{"field":null,"code":"server_error","message":"The image could not be processed or stored."}]}';

        yield 'GET /images RuntimeException' => ['GET /images', self::request('GET', '/images'), new RuntimeException($secret), $envelope];
        yield 'GET /files/{name} TypeError' => ['GET /files/{name}', self::request('GET', '/files/thumb_v1.jpg'), new TypeError($secret), $envelope];
        yield 'HEAD /files/{name} TypeError' => ['HEAD /files/{name}', self::request('HEAD', '/files/thumb_v1.jpg'), new TypeError($secret), ''];
    }

    /**
     * @param 'GET /images'|'GET /files/{name}'|'HEAD /files/{name}' $route
     */
    #[DataProvider('serverFailures')]
    public function testFailureOnAnyRouteReturns500WithoutLeakingDetails(string $route, Request $request, Throwable $failure, string $body): void
    {
        $logger = new SpyLogger();
        $this->files->jpeg(60, 40, 'storage/thumb_v1.jpg');

        $response = $this->failingKernel($route, $failure, $logger)->handle($request);

        $this->assertSame([500, 'application/json', $body], [$response->getStatusCode(), $this->header($response, 'Content-Type'), $this->body($response)]);
        $this->assertCount(1, $logger->records);
        $this->assertSame(['error', $failure], [$logger->records[0][0], $logger->records[0][2]['exception']]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function clientErrors(): iterable
    {
        $multipart = 'multipart/form-data; boundary=contract';

        yield 'an unknown path' => ['GET', '/nope', $multipart];
        yield 'an upload that is not multipart' => ['POST', '/upload', 'application/json'];
        yield 'an image that is not multipart' => ['POST', '/images', 'application/json'];
        yield 'an upload with nothing in it' => ['POST', '/upload', $multipart];
        yield 'an image with nothing in it' => ['POST', '/images', $multipart];
    }

    #[DataProvider('clientErrors')]
    public function testClientErrorsDoNotLogErrors(string $method, string $uri, string $contentType): void
    {
        $logger = new SpyLogger();
        $request = self::request($method, $uri);
        $request->headers->set('Content-Type', $contentType);

        $this->kernelLoggingTo($logger)->handle($request);

        $this->assertSame([], $logger->records);
    }

    private function handle(Request $request): Response
    {
        return self::bootKernel()->handle($request);
    }

    private function kernelLoggingTo(SpyLogger $logger): KernelInterface
    {
        $kernel = self::bootKernel();
        self::getContainer()->set(LoggerInterface::class, $logger);

        return $kernel;
    }

    /** Runs public/index.php as the web server would and returns what it prints. */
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

    /**
     * @param 'GET /images'|'GET /files/{name}'|'HEAD /files/{name}' $route
     */
    private function failingKernel(string $route, Throwable $failure, SpyLogger $logger): KernelInterface
    {
        $kernel = $this->kernelLoggingTo($logger);
        $container = self::getContainer();

        match ($route) {
            'GET /images' => $container->set(ImageLibrary::class, new class ($failure) implements ImageLibrary {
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
            }),
            'GET /files/{name}', 'HEAD /files/{name}' => $container->set(FileController::class, new class ($failure) {
                public function __construct(private Throwable $failure) {}

                public function show(string $name): never
                {
                    throw $this->failure;
                }
            }),
        };

        return $kernel;
    }
}
