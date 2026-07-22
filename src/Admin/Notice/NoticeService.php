<?php

declare(strict_types=1);

namespace AutoWash\Manager\Admin\Notice;

use AutoWash\Manager\Core\Hook\SubscriberInterface;
use AutoWash\Manager\Core\Lifecycle\SchemaUpdaterInterface;
use AutoWash\Manager\Core\Security\Capabilities;

/**
 * Renders operator-facing admin notices.
 *
 * Currently carries one notice, and it is the important one: a failed database
 * migration. That condition leaves the plugin able to appear functional while
 * quietly failing, and silence would let an operator keep taking bookings
 * against an incomplete schema.
 *
 * The notice is shown only to users who can act on it. Front-desk staff cannot
 * fix a schema problem, and an alarming message they are powerless to resolve
 * produces a support ticket rather than a fix.
 *
 * Note the dependency: SchemaUpdaterInterface lives in Core, not Database.
 * Presentation may not reach into persistence (ARCHITECTURE.md §7), and an
 * earlier revision of this class violated that by reading the migrator's option
 * key directly. bin/check-layers.php caught it.
 */
final class NoticeService implements SubscriberInterface
{
    public function __construct(
        private readonly SchemaUpdaterInterface $schema,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_notices' => 'render',
        ];
    }

    public function render(): void
    {
        $this->renderMigrationFailure();
    }

    private function renderMigrationFailure(): void
    {
        if (!current_user_can(Capabilities::MANAGE_SETTINGS)) {
            return;
        }

        $failure = $this->schema->lastFailure();

        if (null === $failure) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%s</strong> %s</p><p><code>%s</code></p></div>',
            esc_html__('AutoWash Manager — database update failed.', 'autowash-manager'),
            esc_html__(
                'The plugin may not work correctly until this is resolved.',
                'autowash-manager'
            ),
            esc_html($failure->message)
        );
    }
}
