<?php

declare(strict_types=1);

namespace App\Infrastructure;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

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
