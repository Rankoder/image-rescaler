<?php

declare(strict_types=1);

namespace App\Infrastructure;

use App\Application\Services\ResizeAndStoreImage;
use App\Domain\Interfaces\ImageLibrary;
use App\Domain\Interfaces\ImageProcessor;
use App\Domain\Interfaces\StorageRegistry;
use App\Infrastructure\Controllers\FileController;
use App\Infrastructure\Http\JsonResponses;
use Aws\S3\S3Client;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public static function fromEnvironment(): self
    {
        $env = self::env('APP_ENV');
        $env = $env !== null && $env !== '' ? $env : 'prod';
        $debug = self::env('APP_DEBUG');

        return new self(
            $env,
            $debug !== null ? filter_var($debug, FILTER_VALIDATE_BOOL) : $env !== 'prod',
        );
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__, 2);
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->setParameter('app.post_max_size', ini_parse_quantity((string) ini_get('post_max_size')));
        $container->setParameter('app.temporary_directory', sys_get_temp_dir());

        if ($this->environment === 'test') {
            $container->addCompilerPass(new class implements CompilerPassInterface {
                public function process(ContainerBuilder $container): void
                {
                    foreach ([
                        ResizeAndStoreImage::class,
                        FileController::class,
                        JsonResponses::class,
                        Psr17Factory::class,
                        S3Client::class,
                        ImageLibrary::class,
                        ImageProcessor::class,
                        StorageRegistry::class,
                        LoggerInterface::class,
                    ] as $id) {
                        while ($container->hasAlias($id)) {
                            $alias = $container->getAlias($id);
                            $alias->setPublic(true);
                            $id = (string) $alias;
                        }

                        if ($container->hasDefinition($id)) {
                            $container->getDefinition($id)->setPublic(true);
                        }
                    }
                }
            });
        }
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }
}
