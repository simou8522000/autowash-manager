<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Provider;

use AutoWash\Manager\Core\Config\Config;
use AutoWash\Manager\Core\Container\Container;
use AutoWash\Manager\Core\Logging\LoggerInterface;
use AutoWash\Manager\Core\Logging\LogLevel;
use AutoWash\Manager\Infrastructure\Logging\Handler\DatabaseHandler;
use AutoWash\Manager\Infrastructure\Logging\Handler\ErrorLogHandler;
use AutoWash\Manager\Infrastructure\Logging\Handler\HandlerInterface;
use AutoWash\Manager\Infrastructure\Logging\Logger;
use AutoWash\Manager\Infrastructure\Logging\SecretRedactor;
use wpdb;

/**
 * Wires the logging stack.
 *
 * Registered first in Plugin::PROVIDERS. Almost every other service takes a
 * logger, and while the two-phase split means registration order cannot break
 * correctness, keeping the foundation first makes the startup sequence readable.
 *
 * This provider is also the concrete demonstration of Dependency Inversion in
 * this codebase: it aliases the Core-owned LoggerInterface to the
 * Infrastructure-owned Logger. Consumers depend on the Core abstraction and
 * never learn that Infrastructure exists.
 */
final class LoggingProvider extends AbstractServiceProvider
{
    public function register(Container $container): void
    {
        $container->singleton(Config::class, static fn (): Config => new Config());

        $container->singleton(
            SecretRedactor::class,
            static fn (): SecretRedactor => new SecretRedactor()
        );

        $container->singleton(
            Logger::class,
            static function (Container $c): Logger {
                /** @var Config $config */
                $config = $c->get(Config::class);

                return new Logger(
                    handlers: self::handlers($c),
                    redactor: $c->get(SecretRedactor::class),
                    minimumLevel: self::minimumLevel($config),
                );
            }
        );

        // The inversion: every consumer asks for the interface.
        $container->alias(LoggerInterface::class, Logger::class);
    }

    /**
     * Builds the active handler set.
     *
     * @return list<HandlerInterface>
     */
    private static function handlers(Container $container): array
    {
        /** @var wpdb $wpdb */
        $wpdb = $container->get(wpdb::class);

        $handlers = [new DatabaseHandler($wpdb)];

        // error_log output is noise in production but invaluable when the
        // database handler is the thing that is broken.
        if (defined('WP_DEBUG') && WP_DEBUG) {
            $handlers[] = new ErrorLogHandler();
        }

        return $handlers;
    }

    /**
     * Resolves the minimum severity to record.
     *
     * Debug is forced on when WP_DEBUG is enabled, so a developer never has to
     * discover a second setting to see output.
     */
    private static function minimumLevel(Config $config): LogLevel
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            return LogLevel::Debug;
        }

        return LogLevel::fromStringOrDefault(
            $config->getString('log_level', 'warning'),
            LogLevel::Warning
        );
    }
}
