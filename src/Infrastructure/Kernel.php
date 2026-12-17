<?php

declare(strict_types=1);

namespace App\Infrastructure;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

/**
 * The Symfony kernel of both entry points; fromEnvironment() takes prod when APP_ENV is empty.
 */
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
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($value) ? $value : null;
    }
}
