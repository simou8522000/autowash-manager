<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Provider;

use AutoWash\Manager\Admin\Notice\NoticeService;
use AutoWash\Manager\Core\Container\Container;
use AutoWash\Manager\Core\Lifecycle\SchemaUpdaterInterface;

/**
 * Wires wp-admin services.
 *
 * isEnabled() returns false outside the admin area, so none of these bindings
 * are even registered on a frontend request. This is the request-context lazy
 * loading described in ARCHITECTURE.md §16.3: a visitor reading a blog post
 * never constructs an admin object.
 *
 * REST requests are excluded despite technically satisfying is_admin(), which
 * returns true for admin-ajax.php and REST calls routed through wp-admin. Admin
 * screen services have no business loading during an API call.
 */
final class AdminProvider extends AbstractServiceProvider
{
    public function isEnabled(): bool
    {
        if (!is_admin()) {
            return false;
        }

        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }

        return !wp_doing_ajax();
    }

    public function register(Container $container): void
    {
        $container->singleton(
            NoticeService::class,
            static fn (Container $c): NoticeService => new NoticeService(
                $c->get(SchemaUpdaterInterface::class)
            )
        );
    }

    public function boot(Container $container): void
    {
        $this->registerSubscribers($container, [NoticeService::class]);
    }
}
