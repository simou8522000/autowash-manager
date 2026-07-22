<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Lifecycle;

use AutoWash\Manager\Core\Hook\SubscriberInterface;
use AutoWash\Manager\Core\Logging\LoggerInterface;
use AutoWash\Manager\Core\Security\Capabilities;

/**
 * Detects and completes a version upgrade at runtime.
 *
 * This class exists because the activation hook is NOT reliably fired on
 * upgrade. A plugin updated over FTP, by a managed host's auto-updater, by a
 * deployment pipeline, or by an unzip over the plugin directory reaches the new
 * version with no activation event at all. Relying solely on
 * register_activation_hook() means those installations run new code against an
 * old schema — a condition that surfaces later as inexplicable database errors.
 *
 * Checking on `admin_init` catches every case, at the cost of one option read
 * per admin request. That option is autoloaded, so the real cost is zero
 * additional queries.
 */
final class Upgrader implements SubscriberInterface
{
    public function __construct(
        private readonly SchemaUpdaterInterface $schema,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Priority 5: ahead of most plugin admin initialisation, so the
            // schema is current before anything queries it.
            'admin_init' => ['maybeUpgrade', 5],
        ];
    }

    public function maybeUpgrade(): void
    {
        $storedVersion = get_option(Activator::VERSION_OPTION, '0.0.0');
        $storedVersion = is_string($storedVersion) ? $storedVersion : '0.0.0';

        $schemaOutdated = $this->schema->hasPending();
        $codeUpgraded   = version_compare($storedVersion, AUTOWASH_VERSION, '<');

        if (!$schemaOutdated && !$codeUpgraded) {
            return;
        }

        if ($schemaOutdated) {
            $this->logger->info(
                'Pending schema migrations detected outside activation; running now.',
                [
                    'from_db_version' => $this->schema->currentVersion(),
                    'plugin_version'  => AUTOWASH_VERSION,
                ]
            );

            $this->schema->migrate();
        }

        if ($codeUpgraded) {
            // Capability sets can gain entries between releases; re-applying is
            // idempotent and keeps existing roles current.
            Capabilities::install();

            update_option(Activator::VERSION_OPTION, AUTOWASH_VERSION, true);

            $this->logger->info(
                'Plugin upgraded.',
                ['from' => $storedVersion, 'to' => AUTOWASH_VERSION]
            );
        }
    }
}
