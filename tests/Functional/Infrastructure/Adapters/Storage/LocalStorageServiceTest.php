<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Storage;

use App\Infrastructure\Helpers\ExclusiveCopy;
use App\Infrastructure\Adapters\Storage\LocalStorageService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tests\Support\TestFiles;

final class LocalStorageServiceTest extends TestCase
{
    private TestFiles $files;
    private TestFiles $storage;
    private LocalStorageService $service;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->storage = new TestFiles();
        $this->service = new LocalStorageService($this->storage->directory(), self::urlGenerator('http://images.test:8081'), new ExclusiveCopy());
    }

    protected function tearDown(): void
    {
        $this->files->remove();
        $this->storage->remove();
    }

    public function testAClashingNameGetsTheNextVersion(): void
    {
        $first = $this->files->withContent('first', 'thumb.jpg');
        $this->assertSame('thumb_v1.jpg', $this->service->upload($first, 'thumb.jpg'));
        $this->assertFileDoesNotExist($first);

        $second = $this->files->withContent('second', 'thumb.jpg');
        $this->assertSame('thumb_v2.jpg', $this->service->upload($second, 'thumb.jpg'));

        $this->assertStringEqualsFile($this->storage->directory() . '/thumb_v1.jpg', 'first');
        $this->assertStringEqualsFile($this->storage->directory() . '/thumb_v2.jpg', 'second');
    }

    public function testCreatesTheDirectoryWhenItIsMissing(): void
    {
        $directory = $this->storage->directory() . '/nested';
        $service = new LocalStorageService($directory, self::urlGenerator('http://images.test'), new ExclusiveCopy());

        $service->upload($this->files->withContent('x', 'a.png'), 'a.png');

        $this->assertFileExists($directory . '/a_v1.png');
    }

    public function testRemovesTheTemporaryFileAlsoWhenStoringFails(): void
    {
        $temporary = $this->files->withContent('image', 'thumb.jpg');
        $blocked = $this->files->withContent('a file where the directory should be', 'blocked');
        $service = new LocalStorageService($blocked . '/storage', self::urlGenerator('http://images.test'), new ExclusiveCopy());

        try {
            @$service->upload($temporary, 'thumb.jpg');
            $this->fail('Storing did not fail.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($temporary);
        }
    }

    public function testThePublicUrlIsTheFileRouteOnTheHostAndPortOfTheGenerator(): void
    {
        $this->assertSame('http://images.test:8081/files/thumb_v1.jpg', $this->service->getPublicUrl('thumb_v1.jpg'));
    }

    /**
     * The generator stands for the router with the host and port of a request; the route is the one FileController declares.
     */
    private static function urlGenerator(string $uri): UrlGenerator
    {
        $routes = new RouteCollection();
        $routes->add('file', new Route('/files/{name}'));

        return new UrlGenerator($routes, RequestContext::fromUri($uri));
    }
}
