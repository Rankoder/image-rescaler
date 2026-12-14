<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Services\ResizeAndStoreImage;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Controllers\FileController;
use App\Infrastructure\Http\HttpKernel;
use App\Infrastructure\Http\JsonResponses;
use App\Infrastructure\Kernel;
use Closure;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Boots the Symfony Kernel in the test environment for one directory, with optional service overrides before retrieval.
 */
final readonly class Wiring
{
    private function __construct(
        private string $storageDirectory,
        private string $inputDirectory,
    ) {}

    public static function forDirectory(string $root): self
    {
        $input = $root . '/storage/input';
        if (!mkdir($input, 0o777, true) && !is_dir($input)) {
            throw new RuntimeException('Cannot create ' . $input);
        }

        return new self($root . '/storage', $input);
    }

    public function storageDirectory(): string
    {
        return $this->storageDirectory;
    }

    public function inputDirectory(): string
    {
        return $this->inputDirectory;
    }

    public function storedPath(string $name): string
    {
        return $this->storageDirectory . '/' . $name;
    }

    /**
     * @return list<string>
     */
    public function storedMatching(string $prefix): array
    {
        return glob($this->storageDirectory . '/' . $prefix . '*') ?: [];
    }

    public function postMaxSize(): int
    {
        return $this->withContainer([], static function (ContainerInterface $container): int {
            $value = $container->getParameter('app.post_max_size');
            assert(is_int($value));

            return $value;
        });
    }

    public function httpFactory(): Psr17Factory
    {
        return $this->withContainer([], static function (ContainerInterface $container): Psr17Factory {
            $factory = $container->get(Psr17Factory::class);
            assert($factory instanceof Psr17Factory);

            return $factory;
        });
    }

    public function jsonResponses(): JsonResponses
    {
        return $this->withContainer([], static function (ContainerInterface $container): JsonResponses {
            $responses = $container->get(JsonResponses::class);
            assert($responses instanceof JsonResponses);

            return $responses;
        });
    }

    public function imageLibrary(): ImageLibrary
    {
        return $this->withContainer([], static function (ContainerInterface $container): ImageLibrary {
            $library = $container->get(ImageLibrary::class);
            assert($library instanceof ImageLibrary);

            return $library;
        });
    }

    public function httpKernel(
        ?StorageRegistry $storages = null,
        ?ImageLibrary $imageLibrary = null,
        ?ImageProcessor $imageProcessor = null,
        ?FileController $fileController = null,
        ?LoggerInterface $logger = null,
    ): HttpKernel {
        $overrides = [
            StorageRegistry::class => $storages,
            ImageLibrary::class => $imageLibrary,
            ImageProcessor::class => $imageProcessor,
            FileController::class => $fileController,
            LoggerInterface::class => $logger,
        ];

        return $this->withContainer($overrides, static function (ContainerInterface $container): HttpKernel {
            $kernel = $container->get(HttpKernel::class);
            assert($kernel instanceof HttpKernel);

            return $kernel;
        });
    }

    public function resizeAndStoreImage(
        ?ImageProcessor $processor = null,
        ?StorageRegistry $storages = null,
    ): ResizeAndStoreImage {
        $overrides = [
            StorageRegistry::class => $storages,
            ImageProcessor::class => $processor,
        ];

        return $this->withContainer($overrides, static function (ContainerInterface $container): ResizeAndStoreImage {
            $service = $container->get(ResizeAndStoreImage::class);
            assert($service instanceof ResizeAndStoreImage);

            return $service;
        });
    }

    /**
     * @template T
     * @param array<string, ?object> $overrides
     * @param Closure(ContainerInterface): T $resolve
     * @return T
     */
    private function withContainer(array $overrides, Closure $resolve): mixed
    {
        $previousEnv = $_ENV;
        $previousServer = $_SERVER;
        $_ENV['STORAGE_DIR'] = $_SERVER['STORAGE_DIR'] = $this->storageDirectory;
        $_ENV['INPUT_DIR'] = $_SERVER['INPUT_DIR'] = $this->inputDirectory;

        try {
            $kernel = new Kernel('test', true);
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            assert($container instanceof ContainerInterface);

            // Warm envCache with this test's directories before finally restores global $_ENV/$_SERVER,
            // because lazy storage/library services may be instantiated later during handle().
            $container->getParameter('app.storage_dir');
            $container->getParameter('app.input_dir');

            foreach ($overrides as $id => $service) {
                if ($service !== null) {
                    $container->set($id, $service);
                }
            }

            return $resolve($container);
        } finally {
            $_ENV = $previousEnv;
            $_SERVER = $previousServer;
        }
    }
}
