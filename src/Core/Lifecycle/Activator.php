<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Lifecycle;

use AutoWashManager\Core\Plugin;
use AutoWashManager\Core\Security\Capabilities;

/**
 * One-time setup performed when the plugin is activated.
 *
 * Every step is idempotent. Deactivating and reactivating must never duplicate
 * data or reset an operator's configuration — a support instruction as common as
 * "try deactivating and reactivating" would otherwise be destructive advice.
 */
final class Activator
{
    public const VERSION_OPTION      = 'awm_version';
    public const ACTIVATED_AT_OPTION = 'awm_activated_at';

    /**
     * @param bool $networkWide Whether activation is network-wide on multisite.
     */
    public static function run(bool $networkWide = false): void
    {
        if ($networkWide && is_multisite()) {
            self::runForNetwork();

            return;
        }

        self::runForSite();
    }

    /**
     * Activates across every site in a network.
     *
     * Each site has its own tables, because Tables uses `$wpdb->prefix` rather
     * than `base_prefix`. The site count is capped: on a network with thousands
     * of sites, iterating all of them during an activation request would time
     * out. Larger networks are served by per-site activation instead.
     */
    private static function runForNetwork(): void
    {
        $sites = get_sites(['number' => 200, 'fields' => 'ids']);

        foreach ($sites as $siteId) {
            switch_to_blog((int) $siteId);

            try {
                self::runForSite();
            } finally {
                restore_current_blog();
            }
        }
    }

    private static function runForSite(): void
    {
        $plugin    = Plugin::instance();
        $container = $plugin->container();

        // Providers must be registered so the migrator and its dependencies
        // resolve; activation can run before the normal boot sequence.
        $plugin->registerProviders();

        /** @var SchemaUpdaterInterface $schema */
        $schema = $container->get(SchemaUpdaterInterface::class);
        $schema->migrate();

        // Seed baseline data only once the schema is present. The seeder is
        // idempotent, so reactivation does not duplicate the default branch.
        /** @var InstallationSeederInterface $seeder */
        $seeder = $container->get(InstallationSeederInterface::class);
        $seeder->seed();

        Capabilities::install();

        update_option(self::VERSION_OPTION, AWM_VERSION, true);

        if (false === get_option(self::ACTIVATED_AT_OPTION)) {
            add_option(self::ACTIVATED_AT_OPTION, time(), '', false);
        }

        // Rewrite rules are flushed here and nowhere else. Flushing on `init`
        // is a well-known performance mistake: it rewrites the rules option on
        // every single request.
        flush_rewrite_rules();
    }
}
