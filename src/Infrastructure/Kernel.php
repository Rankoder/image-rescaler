<?php

declare(strict_types=1);

namespace App\Infrastructure;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public static function fromEnvironment(): self
    {
        $rawEnv = $_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? (getenv('APP_ENV') ?: null);
        $env = is_string($rawEnv) && $rawEnv !== '' ? $rawEnv : 'prod';
        $rawDebug = $_ENV['APP_DEBUG'] ?? $_SERVER['APP_DEBUG'] ?? (getenv('APP_DEBUG') !== false ? getenv('APP_DEBUG') : null);
        $debug = $rawDebug !== null ? filter_var($rawDebug, FILTER_VALIDATE_BOOL) : $env !== 'prod';

        return new self($env, $debug);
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
}
