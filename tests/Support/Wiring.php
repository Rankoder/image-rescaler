<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Services\ResizeAndStoreImage;
use App\Application\Validation\NameRule;
use App\Application\Validation\ResizeRequestValidator;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Config\AppConfig;
use App\Infrastructure\Container;
use App\Infrastructure\Controllers\FileController;
use App\Infrastructure\Controllers\HealthController;
use App\Infrastructure\Controllers\ImageController;
use App\Infrastructure\Controllers\ImagesController;
use App\Infrastructure\Http\HttpKernel;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The application's own Container for one test: its storage and input directories live inside the given directory,
 * and a way to swap the outside world for mocks.
 */
final class Wiring
{
    private readonly AppConfig $config;
    private readonly Container $container;

    private function __construct(string $root)
    {
        $this->config = AppConfig::fromEnvironment(['INPUT_DIR' => $root . '/storage/input'] + getenv(), $root);
        $this->container = new Container($this->config);
    }

    public static function forDirectory(string $root): self
    {
        $input = $root . '/storage/input';
        if (!mkdir($input, 0o777, true) && !is_dir($input)) {
            throw new RuntimeException('Cannot create ' . $input);
        }

        return new self($root);
    }

    public function config(): AppConfig
    {
        return $this->config;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function storedPath(string $name): string
    {
        return $this->config->storageDirectory . '/' . $name;
    }

    /**
     * @return list<string>
     */
    public function storedMatching(string $prefix): array
    {
        return glob($this->config->storageDirectory . '/' . $prefix . '*') ?: [];
    }

    public function httpKernel(
        ?HealthController $healthController = null,
        ?ImageController $imageController = null,
        ?ImagesController $imagesController = null,
        ?FileController $fileController = null,
        LoggerInterface $logger = new NullLogger(),
    ): HttpKernel {
        return new HttpKernel(
            $healthController ?? $this->container->healthController(),
            $imageController ?? $this->container->imageController(),
            $imagesController ?? $this->container->imagesController(),
            $fileController ?? $this->container->fileController(),
            $this->container->jsonResponses(),
            $this->container->httpFactory(),
            $logger,
        );
    }

    public function resizeAndStoreImage(
        ?ImageProcessor $processor = null,
        ?StorageRegistry $storages = null,
        ?ImageLibrary $library = null,
    ): ResizeAndStoreImage {
        return new ResizeAndStoreImage(
            new ResizeRequestValidator($this->container->imageFileRules(), new NameRule(), $library ?? $this->container->inputDirectory()),
            new NameRule(),
            $processor ?? $this->container->imageProcessor(),
            $storages ?? $this->container->storageRegistry(),
        );
    }

    public function imageController(
        ?ResizeAndStoreImage $resizeAndStoreImage = null,
    ): ImageController {
        return new ImageController(
            $resizeAndStoreImage ?? $this->resizeAndStoreImage(),
            $this->container->jsonResponses(),
            $this->config->postMaxSize,
        );
    }
}
