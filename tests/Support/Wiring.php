<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Services\OutputFilename;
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

/**
 * The application's own Container, configured from phpunit.xml, with a way to swap the outside world for mocks.
 */
final class Wiring
{
    public static function config(): AppConfig
    {
        return AppConfig::fromEnvironment(getenv(), dirname(__DIR__, 2));
    }

    public static function container(): Container
    {
        return new Container(self::config());
    }

    public static function httpKernel(
        ?Container $container = null,
        ?HealthController $healthController = null,
        ?ImageController $imageController = null,
        ?ImagesController $imagesController = null,
        ?FileController $fileController = null,
        LoggerInterface $logger = new NullLogger(),
    ): HttpKernel {
        $container ??= self::container();

        return new HttpKernel(
            $healthController ?? $container->healthController(),
            $imageController ?? $container->imageController(),
            $imagesController ?? $container->imagesController(),
            $fileController ?? $container->fileController(),
            $container->jsonResponses(),
            $container->httpFactory(),
            $logger,
        );
    }

    public static function resizeAndStoreImage(
        ?ImageProcessor $processor = null,
        ?StorageRegistry $storages = null,
        ?ImageLibrary $library = null,
    ): ResizeAndStoreImage {
        return new ResizeAndStoreImage(
            new ResizeRequestValidator(self::container()->imageFileRules(), new NameRule(), $library ?? self::container()->inputDirectory()),
            new OutputFilename(),
            $processor ?? self::container()->imageProcessor(),
            $storages ?? self::container()->storageRegistry(),
        );
    }

    public static function imageController(
        ?ResizeAndStoreImage $resizeAndStoreImage = null,
    ): ImageController {
        $container = self::container();

        return new ImageController(
            $resizeAndStoreImage ?? $container->resizeAndStoreImage(),
            $container->jsonResponses(),
            self::config()->postMaxSize,
        );
    }
}
