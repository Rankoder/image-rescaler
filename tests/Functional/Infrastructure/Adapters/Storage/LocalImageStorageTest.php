<?php

declare(strict_types=1);

namespace Tests\Functional\Infrastructure\Adapters\Storage;

use App\Infrastructure\Adapters\Storage\LocalImageStorage;
use App\Infrastructure\Helpers\ExclusiveCopy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Tests\Support\TestFiles;

final class LocalImageStorageTest extends TestCase
{
    private TestFiles $files;
    private TestFiles $storage;

    protected function setUp(): void
    {
        $this->files = new TestFiles();
        $this->storage = new TestFiles();
    }

    protected function tearDown(): void
    {
        $this->files->remove();
        $this->storage->remove();
    }

    /**
     * @return iterable<string, array{list<string>, string, string}>
     */
    public static function uploads(): iterable
    {
        yield 'free name' => [[], '', 'thumb_v1.jpg'];
        yield 'clashing name gets the next version' => [['thumb_v1.jpg'], '', 'thumb_v2.jpg'];
        yield 'missing directory is created' => [[], '/nested', 'thumb_v1.jpg'];
    }

    /**
     * @param list<string> $stored each holding its own name
     */
    #[DataProvider('uploads')]
    public function testStoresUnderTheFirstFreeVersionAndRemovesTheTemporaryFile(array $stored, string $subdirectory, string $expected): void
    {
        foreach ($stored as $name) {
            $this->storage->withContent($name, $name);
        }
        $directory = $this->storage->directory() . $subdirectory;
        $temporary = $this->files->withContent('new', 'thumb.jpg');

        $this->assertSame($expected, $this->localStorage($directory)->upload($temporary, 'thumb.jpg'));
        $this->assertStringEqualsFile($directory . '/' . $expected, 'new');
        $this->assertSame($stored, array_map(fn(string $name): string => (string) file_get_contents($directory . '/' . $name), $stored));
        $this->assertFileDoesNotExist($temporary);
    }

    public function testRemovesTheTemporaryFileAlsoWhenStoringFails(): void
    {
        $temporary = $this->files->withContent('image', 'thumb.jpg');
        $blocked = $this->files->withContent('a file where the directory should be', 'blocked');

        try {
            @$this->localStorage($blocked . '/storage')->upload($temporary, 'thumb.jpg');
            $this->fail('Storing did not fail.');
        } catch (RuntimeException) {
            $this->assertFileDoesNotExist($temporary);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function publicUrls(): iterable
    {
        yield 'stored name' => ['thumb_v1.jpg', 'http://images.test:8081/files/thumb_v1.jpg'];
        yield 'special characters are percent-encoded' => ['a b#?&%ż.jpg', 'http://images.test:8081/files/a%20b%23%3F%26%25%C5%BC.jpg'];
    }

    #[DataProvider('publicUrls')]
    public function testThePublicUrlIsTheFileRouteOnTheHostAndPortOfTheGenerator(string $storedName, string $url): void
    {
        $this->assertSame($url, $this->localStorage()->publicUrlFor($storedName));
    }

    public function testANameWithAPathHasNoPublicUrl(): void
    {
        $this->expectException(InvalidParameterException::class);

        $this->localStorage()->publicUrlFor('../thumb_v1.jpg');
    }

    /**
     * The generator stands for the router with the host and port of a request; the route is the one FileController declares.
     */
    private function localStorage(?string $directory = null): LocalImageStorage
    {
        $routes = new RouteCollection();
        $routes->add('file', new Route('/files/{name}'));

        return new LocalImageStorage(
            $directory ?? $this->storage->directory(),
            new UrlGenerator($routes, RequestContext::fromUri('http://images.test:8081')),
            new ExclusiveCopy(),
        );
    }
}
