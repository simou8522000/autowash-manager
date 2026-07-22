<?php

declare(strict_types=1);

namespace AutoWash\Manager\Admin\Notice;

use AutoWash\Manager\Core\Hook\SubscriberInterface;
use AutoWash\Manager\Core\Security\Capabilities;
use AutoWash\Manager\Database\Migration\Migrator;

/**
 * Renders operator-facing admin notices.
 *
 * Currently carries one notice, and it is the important one: a failed database
 * migration. That condition leaves the plugin in a state where it may appear to
 * work while quietly failing, and silence would let an operator continue taking
 * bookings against an incomplete schema.
 *
 * The notice is shown only to users who can act on it. Front-desk staff cannot
 * fix a schema problem, and an alarming message they are powerless to resolve
 * generates a support ticket rather than a fix.
 */
final class NoticeService implements SubscriberInterface
{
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

        $failure = get_option(Migrator::FAILURE_OPTION);

        if (!is_array($failure) || !isset($failure['message'])) {
            return;
        }

        $message = is_string($failure['message']) ? $failure['message'] : '';

        printf(
            '<div class="notice notice-error"><p><strong>%s</strong> %s</p><p><code>%s</code></p></div>',
            esc_html__('AutoWash Manager — database update failed.', 'autowash-manager'),
            esc_html__(
                'The plugin may not work correctly until this is resolved. Please contact support with the detail below.',
                'autowash-manager'
            ),
            esc_html($message)
        );
    }
}
