<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Services\ResizeAndStoreImage;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Adapters\Filesystem\InputDirectory;
use App\Infrastructure\Adapters\Image\InterventionImageProcessor;
use App\Infrastructure\Adapters\Storage\LazyStorageRegistry;
use App\Infrastructure\Controllers\FileController;
use App\Infrastructure\Http\HttpKernel;
use App\Infrastructure\Http\JsonResponses;
use App\Infrastructure\Kernel;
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
        $value = $this->bootContainer()->getParameter('app.post_max_size');
        assert(is_int($value));

        return $value;
    }

    public function httpFactory(): Psr17Factory
    {
        $factory = $this->bootContainer()->get(Psr17Factory::class);
        assert($factory instanceof Psr17Factory);

        return $factory;
    }

    public function jsonResponses(): JsonResponses
    {
        $responses = $this->bootContainer()->get(JsonResponses::class);
        assert($responses instanceof JsonResponses);

        return $responses;
    }

    public function imageLibrary(): ImageLibrary
    {
        $library = $this->bootContainer()->get(ImageLibrary::class);
        assert($library instanceof ImageLibrary);

        return $library;
    }

    public function httpKernel(
        ?StorageRegistry $storages = null,
        ?ImageLibrary $imageLibrary = null,
        ?ImageProcessor $imageProcessor = null,
        ?FileController $fileController = null,
        ?LoggerInterface $logger = null,
    ): HttpKernel {
        $kernel = $this->bootContainer(
            storages: $storages,
            imageLibrary: $imageLibrary,
            imageProcessor: $imageProcessor,
            fileController: $fileController,
            logger: $logger,
        )->get(HttpKernel::class);
        assert($kernel instanceof HttpKernel);

        return $kernel;
    }

    public function resizeAndStoreImage(
        ?ImageProcessor $processor = null,
        ?StorageRegistry $storages = null,
    ): ResizeAndStoreImage {
        $service = $this->bootContainer(
            storages: $storages,
            imageProcessor: $processor,
        )->get(ResizeAndStoreImage::class);
        assert($service instanceof ResizeAndStoreImage);

        return $service;
    }

    private function bootContainer(
        ?StorageRegistry $storages = null,
        ?ImageLibrary $imageLibrary = null,
        ?ImageProcessor $imageProcessor = null,
        ?FileController $fileController = null,
        ?LoggerInterface $logger = null,
    ): ContainerInterface {
        $_ENV['STORAGE_DIR'] = $_SERVER['STORAGE_DIR'] = $this->storageDirectory;
        $_ENV['INPUT_DIR'] = $_SERVER['INPUT_DIR'] = $this->inputDirectory;

        $kernel = new Kernel('test', false);
        $kernel->boot();
        $container = $kernel->getContainer();

        if ($storages !== null) {
            $container->set(LazyStorageRegistry::class, $storages);
        }
        if ($imageLibrary !== null) {
            $container->set(InputDirectory::class, $imageLibrary);
        }
        if ($imageProcessor !== null) {
            $container->set(InterventionImageProcessor::class, $imageProcessor);
        }
        if ($fileController !== null) {
            $container->set(FileController::class, $fileController);
        }
        if ($logger !== null) {
            $container->set(LoggerInterface::class, $logger);
        }

        return $container;
    }
}
