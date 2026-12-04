<?php

declare(strict_types=1);

namespace Tests\Architecture;

use App\Infrastructure\Container;
use App\Infrastructure\Http\HttpKernel;
use App\Infrastructure\LazyStorageRegistry;
use PHPat\Selector\Selector;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

final class LayerDependencyTest
{
    // A whitelist: a new package or layer is forbidden in Domain without touching this rule
    public function test_domain_depends_only_on_itself_and_php(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Domain'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace('App\Domain'),
                Selector::isStandardClass(),
            )
            ->because('L1: Domain holds value objects, interfaces and enums only');
    }

    public function test_application_depends_only_on_domain_and_php(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Application'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace('App\Application'),
                Selector::inNamespace('App\Domain'),
                Selector::isStandardClass(),
            )
            ->because('L3: Application reaches the outside world only through Domain interfaces');
    }

    public function test_a_domain_port_is_implemented_only_under_adapters(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('App'),
                Selector::implements('/^App\\\\Domain\\\\Interfaces\\\\/', true),
                Selector::Not(Selector::inNamespace('App\Infrastructure\Adapters')),
                Selector::Not(Selector::classname(LazyStorageRegistry::class)),
            ))
            ->shouldNotExist()
            ->because('L4: a class implementing a Domain interface lives only under Adapters/');
    }

    public function test_a_controller_lives_under_controllers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('App'),
                Selector::classname('/Controller$/', true),
                Selector::Not(Selector::inNamespace('App\Infrastructure\Controllers')),
            ))
            ->shouldNotExist()
            ->because('L4: HTTP controllers live in Controllers/');
    }

    public function test_a_command_lives_under_cli(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('App'),
                Selector::classname('/Command$/', true),
                Selector::Not(Selector::inNamespace('App\Infrastructure\Cli')),
            ))
            ->shouldNotExist()
            ->because('L4: CLI commands live in Cli/');
    }

    public function test_entry_points_reach_no_adapter_helper_config_or_wiring(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AnyOf(
                Selector::inNamespace('App\Infrastructure\Controllers'),
                Selector::inNamespace('App\Infrastructure\Http'),
                Selector::inNamespace('App\Infrastructure\Cli'),
            ))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace('App\Infrastructure\Adapters'),
                Selector::inNamespace('App\Infrastructure\Helpers'),
                Selector::inNamespace('App\Infrastructure\Config'),
                Selector::classname(Container::class),
                Selector::classname(LazyStorageRegistry::class),
            )
            ->because('L4: entry points use Application services, not adapters, config or wiring');
    }

    public function test_http_does_not_depend_on_cli(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AnyOf(
                Selector::inNamespace('App\Infrastructure\Controllers'),
                Selector::inNamespace('App\Infrastructure\Http'),
            ))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('App\Infrastructure\Cli'))
            ->because('L4: HTTP and CLI entry points stay isolated from each other');
    }

    public function test_cli_does_not_depend_on_http(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Infrastructure\Cli'))
            ->shouldNotDependOn()
            ->classes(
                Selector::inNamespace('App\Infrastructure\Controllers'),
                Selector::inNamespace('App\Infrastructure\Http'),
            )
            ->because('L4: HTTP and CLI entry points stay isolated from each other');
    }

    // HttpKernel is the one route from Http to Controllers, so Http and Controllers form no cycle
    public function test_only_the_http_kernel_reaches_controllers(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::AllOf(
                Selector::inNamespace('App\Infrastructure\Http'),
                Selector::Not(Selector::classname(HttpKernel::class)),
            ))
            ->shouldNotDependOn()
            ->classes(Selector::inNamespace('App\Infrastructure\Controllers'))
            ->because('L4: HttpKernel is the only route from Http to Controllers');
    }

    public function test_controllers_do_not_depend_on_the_http_kernel(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Infrastructure\Controllers'))
            ->shouldNotDependOn()
            ->classes(Selector::classname(HttpKernel::class))
            ->because('L4: HttpKernel is the only route from Http to Controllers');
    }

    public function test_an_adapter_reaches_nothing_above_it(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Infrastructure\Adapters'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace('App\Infrastructure\Adapters'),
                Selector::inNamespace('App\Infrastructure\Helpers'),
                Selector::inNamespace('App\Application'),
                Selector::inNamespace('App\Domain'),
                Selector::isStandardClass(),
                Selector::Not(Selector::inNamespace('App')),
            )
            ->because('L4: an adapter implements a port; it reaches nothing above it');
    }

    public function test_helpers_depend_only_on_themselves_and_php(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Infrastructure\Helpers'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace('App\Infrastructure\Helpers'),
                Selector::isStandardClass(),
            )
            ->because('L4: Helpers are internal I/O utilities and implement no Domain interface');
    }

    public function test_config_depends_only_on_itself_and_php(): Rule
    {
        return PHPat::rule()
            ->classes(Selector::inNamespace('App\Infrastructure\Config'))
            ->canOnlyDependOn()
            ->classes(
                Selector::inNamespace('App\Infrastructure\Config'),
                Selector::isStandardClass(),
            )
            ->because('L4: Config is read once at startup and injected');
    }
}
