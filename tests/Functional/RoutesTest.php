<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Application\Services\InputImages;
use App\Application\Validation\NameRule;
use App\Domain\Enums\ImageAddOutcome;
use App\Domain\Enums\ImageFormat;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;
use App\Infrastructure\Controllers\FileController;
use App\Infrastructure\Controllers\ImagesController;
use App\Infrastructure\Http\HttpKernel;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Tests\Support\HttpTestHelpers;
use Tests\Support\TestFiles;
use Tests\Support\Wiring;
use Throwable;
use TypeError;

final class RoutesTest extends TestCase
{
    use HttpTestHelpers;

    private TestFiles $files;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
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
            require __DIR__ . '/../../routes.php';
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertSame(200, http_response_code());
        $this->assertSame('{"status":"ok"}', $output);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function notFoundRoutes(): iterable
    {
        yield 'unknown path' => ['GET', '/nope'];
        yield 'POST /health' => ['POST', '/health'];
        yield 'trailing slash /files/thumb.jpg/' => ['GET', '/files/thumb.jpg/'];
        yield 'double slash //health' => ['GET', '//health'];
    }

    #[DataProvider('notFoundRoutes')]
    public function testUnmatchedRoutesReturnNotFound(string $method, string $uri): void
    {
        $response = Wiring::httpKernel()->handle(new ServerRequest($method, $uri));

        $this->assertErrorEnvelope(404, [[null, 'not_found']], $response);
    }

    public function testQueryStringIsIgnoredDuringRouting(): void
    {
        $this->files->jpeg(60, 40, 'thumb_v1.jpg');
        $kernel = $this->kernelWithDirectories($this->files->directory(), $this->files->directory());

        $file = $kernel->handle(new ServerRequest('GET', '/files/thumb_v1.jpg?v=1'));

        $this->assertSame([200, 'image/jpeg'], [$file->getStatusCode(), $file->getHeaderLine('Content-Type')]);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function headSuccessRoutes(): iterable
    {
        yield 'health' => ['/health', ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']];
        yield 'images' => ['/images', ['Content-Type' => 'application/json']];
        yield 'file' => ['/files/thumb_v1.jpg', [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('headSuccessRoutes')]
    public function testHeadOnSuccessRoutesPreservesHeadersAndReturnsEmptyBody(string $uri, array $headers): void
    {
        $this->files->jpeg(60, 40, 'thumb_v1.jpg');
        $kernel = $this->kernelWithDirectories($this->files->directory(), $this->files->directory());

        $response = $kernel->handle(new ServerRequest('HEAD', $uri));

        $this->assertSame(200, $response->getStatusCode());
        foreach ($headers as $name => $value) {
            $this->assertSame($value, $response->getHeaderLine($name));
        }
        $this->assertSame('', (string) $response->getBody());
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
        $response = Wiring::httpKernel()->handle(new ServerRequest('HEAD', $uri));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $this->assertSame('', (string) $response->getBody());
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
        $logger = $this->spyLogger();
        $response = Wiring::httpKernel(logger: $logger)->handle(new ServerRequest($method, $uri));

        $this->assertSame('GET, POST, HEAD', $response->getHeaderLine('Allow'));
        $this->assertErrorEnvelope(405, [[null, 'method_not_allowed']], $response);
        $this->assertSame([], $logger->records);
    }

    public function testPostWithMethodOverrideHeaderIsHandledAsPlainPost(): void
    {
        $kernel = $this->kernelWithDirectories($this->files->directory(), $this->files->directory());
        $request = $this->multipartRequest(
            '/images',
            ['file' => $this->uploadedFile($this->files->jpeg(150, 150, 'source.jpg'), 'photo.jpg')],
        )->withHeader('X-HTTP-Method-Override', 'DELETE');

        $response = $kernel->handle($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(['status' => 'success', 'name' => 'photo.jpg'], $this->json($response));
    }

    /**
     * @return iterable<string, array{'GET /images'|'GET /files/{name}'|'HEAD /files/{name}', Throwable}>
     */
    public static function serverFailures(): iterable
    {
        $secret = '/var/www/storage/secret AKIAIOSFODNN7EXAMPLE';

        yield 'GET /images RuntimeException' => ['GET /images', new RuntimeException($secret)];
        yield 'GET /files/{name} TypeError' => ['GET /files/{name}', new TypeError($secret)];
        yield 'HEAD /files/{name} TypeError' => ['HEAD /files/{name}', new TypeError($secret)];
    }

    /**
     * @param 'GET /images'|'GET /files/{name}'|'HEAD /files/{name}' $route
     */
    #[DataProvider('serverFailures')]
    public function testFailureOnAnyRouteReturns500WithoutLeakingDetails(string $route, Throwable $failure): void
    {
        $logger = $this->spyLogger();
        $this->files->jpeg(60, 40, 'thumb_v1.jpg');
        $kernel = $this->failingKernel($route, $failure, $logger);

        $request = match ($route) {
            'GET /images' => new ServerRequest('GET', '/images'),
            'GET /files/{name}' => new ServerRequest('GET', '/files/thumb_v1.jpg'),
            'HEAD /files/{name}' => new ServerRequest('HEAD', '/files/thumb_v1.jpg'),
        };

        $response = $kernel->handle($request);
        $body = (string) $response->getBody();

        $this->assertSame(500, $response->getStatusCode());
        if ($request->getMethod() === 'HEAD') {
            $this->assertSame('application/json', $response->getHeaderLine('Content-Type'));
            $this->assertSame('', $body);
        } else {
            $this->assertErrorEnvelope(500, [[null, 'server_error']], $response);
        }
        $this->assertStringNotContainsString('/var/www', $body);
        $this->assertStringNotContainsString('AKIA', $body);
        $this->assertStringNotContainsString('secret', $body);
        $this->assertSame([['error', 'Request failed', ['exception' => $failure]]], $logger->records);
    }

    public function testClientErrorsDoNotLogErrors(): void
    {
        $logger = $this->spyLogger();
        $kernel = Wiring::httpKernel(logger: $logger);

        $kernel->handle(new ServerRequest('GET', '/nope'));
        $kernel->handle($this->multipartRequest('/upload', contentType: 'application/json'));
        $kernel->handle($this->multipartRequest('/images', contentType: 'application/json'));
        $kernel->handle($this->multipartRequest('/upload'));
        $kernel->handle($this->multipartRequest('/images'));

        $this->assertSame([], $logger->records);
    }

    private function kernelWithDirectories(string $storageDirectory, string $inputDirectory): HttpKernel
    {
        putenv('INPUT_DIR=' . $inputDirectory);
        try {
            $container = Wiring::container();
            $factory = $container->httpFactory();

            return Wiring::httpKernel(
                container: $container,
                fileController: new FileController(
                    $storageDirectory,
                    $factory,
                    $factory,
                    $container->jsonResponses(),
                ),
            );
        } finally {
            putenv('INPUT_DIR');
        }
    }

    /**
     * @param 'GET /images'|'GET /files/{name}'|'HEAD /files/{name}' $route
     */
    private function failingKernel(string $route, Throwable $failure, AbstractLogger $logger): HttpKernel
    {
        $container = Wiring::container();
        $factory = $container->httpFactory();
        $throwingResponseFactory = new class ($failure) implements ResponseFactoryInterface {
            public function __construct(private Throwable $failure) {}

            public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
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
            'GET /images' => Wiring::httpKernel(
                container: $container,
                imagesController: new ImagesController(
                    new InputImages($failingLibrary, $container->imageFileRules(), new NameRule(), $failingProcessor),
                    $container->jsonResponses(),
                    Wiring::config()->postMaxSize,
                ),
                logger: $logger,
            ),
            'GET /files/{name}', 'HEAD /files/{name}' => Wiring::httpKernel(
                container: $container,
                fileController: new FileController(
                    $this->files->directory(),
                    $throwingResponseFactory,
                    $factory,
                    $container->jsonResponses(),
                ),
                logger: $logger,
            ),
        };
    }

    /**
     * @return AbstractLogger&object{records: list<array{mixed, string, array<string, mixed>}>}
     */
    private function spyLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{mixed, string, array<string, mixed>}> */
            public array $records = [];

            /**
             * @param array<string, mixed> $context
             */
            public function log(mixed $level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [$level, (string) $message, $context];
            }
        };
    }
}
