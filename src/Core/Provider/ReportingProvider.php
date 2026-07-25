<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Provider;

use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Core\Container\Container;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Reporting\ReportingRepositoryInterface;
use AutoWashManager\Infrastructure\Persistence\Reporting\WpdbReportingRepository;
use wpdb;

/**
 * Wires the Reporting module: the aggregation repository and the read-only
 * application service.
 *
 * There is no aggregate, no mapper and no transaction here — the reporting
 * repository only reads, and it returns read models rather than entities, so it
 * needs neither hydration collaborators nor a write boundary. Application and
 * Domain depend on ReportingRepositoryInterface; only this provider names the
 * concrete wpdb class, the same rule every module's provider follows.
 *
 * This is module wiring, not presentation wiring: it binds a Domain contract to
 * its Infrastructure implementation and constructs an Application service. The
 * Reports screen and its wiring belong to a later phase and are not here.
 */
final class ReportingProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(
            WpdbReportingRepository::class,
            static fn (Container $c): WpdbReportingRepository => new WpdbReportingRepository(
                $c->get(wpdb::class),
                $c->get(LoggerInterface::class)
            )
        );

        $container->alias(ReportingRepositoryInterface::class, WpdbReportingRepository::class);

        $container->singleton(
            ReportService::class,
            static fn (Container $c): ReportService => new ReportService(
                $c->get(ReportingRepositoryInterface::class)
            )
        );
    }
}
