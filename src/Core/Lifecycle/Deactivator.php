<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Lifecycle;

/**
 * Cleanup performed when the plugin is deactivated.
 *
 * Deliberately conservative. Deactivation MUST NEVER destroy data.
 *
 * Operators deactivate to troubleshoot a conflict, to test a theory, or because
 * a support article told them to. A plugin that deletes records on deactivation
 * turns routine diagnosis into irreversible data loss. Tables, options, roles
 * and settings all survive untouched; only transient and scheduled state is
 * cleared.
 *
 * Data removal happens exclusively in uninstall.php, and only when the operator
 * has explicitly opted in.
 */
final class Deactivator
{
    /**
     * Cron hooks the plugin registers. Kept here so deactivation cannot leave
     * an orphaned schedule firing against code that is no longer loaded.
     *
     * @var list<string>
     */
    private const CRON_HOOKS = [
        'autowash_prune_logs',
        'autowash_retry_notifications',
    ];

    public static function run(): void
    {
        foreach (self::CRON_HOOKS as $hook) {
            wp_clear_scheduled_hook($hook);
        }

        self::clearTransients();

        flush_rewrite_rules();
    }

    /**
     * Removes the plugin's transients.
     *
     * Deleted directly rather than through delete_transient() for each known
     * key, because cached fragments are keyed dynamically and cannot be
     * enumerated. The migration lock is deliberately excluded: a migration may
     * legitimately be in progress in another process.
     */
    private static function clearTransients(): void
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options}
                 WHERE option_name LIKE %s
                    OR option_name LIKE %s",
                $wpdb->esc_like('_transient_autowash_') . '%',
                $wpdb->esc_like('_transient_timeout_autowash_') . '%'
            )
        );

        wp_cache_flush();
    }
}
