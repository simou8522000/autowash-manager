<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Settings;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Core\Config\Config;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;

/**
 * Handles the settings form submission.
 *
 * The first writing admin screen since Booking, and it follows the same
 * discipline the read-only Dashboard and Reports screens did not need: a nonce, a
 * capability check, and a redirect after the write. It makes no decision of its
 * own — SettingsFormInput validates, Config stores — it only wires the two
 * together and reports the outcome.
 *
 * IT WRITES TO Config, WHICH IS Core. There is no Application service in the path
 * because there is nothing to orchestrate: settings are plugin configuration, not
 * domain state, and Config already owns the typed, memoised, single-option store.
 * A save is validate-then-persist, all of which is either the form's job or
 * Config's.
 *
 * ALL-OR-NOTHING. If the one validatable field — the log level — is rejected,
 * nothing is written, so a bad submission never half-applies the uninstall flag.
 */
final class SettingsController implements SubscriberInterface
{
    public const ACTION_SAVE = 'awm_save_settings';

    public function __construct(
        private readonly Config $config,
        private readonly FlashNotices $notices,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_post_' . self::ACTION_SAVE => 'save',
        ];
    }

    public function save(): void
    {
        $this->authorise();

        $form = SettingsFormInput::fromSubmission($this->sanitisedPost());

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirect();
        }

        $this->config->setMany([
            'log_level'                => $form->logLevel(),
            'delete_data_on_uninstall' => $form->deleteDataOnUninstall(),
        ]);

        $this->notices->success(__('Settings saved.', 'autowash-manager'));

        $this->redirect();
    }

    // -----------------------------------------------------------------------
    // Request handling
    // -----------------------------------------------------------------------

    private function authorise(): void
    {
        if (!current_user_can(Capabilities::MANAGE_SETTINGS)) {
            wp_die(
                esc_html__('You do not have permission to manage settings.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        check_admin_referer(self::ACTION_SAVE);
    }

    /**
     * @return array<string, string>
     */
    private function sanitisedPost(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $level = isset($_POST['log_level']) && is_string($_POST['log_level'])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            ? sanitize_key(wp_unslash($_POST['log_level']))
            : '';

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $delete = isset($_POST['delete_data_on_uninstall']) && is_string($_POST['delete_data_on_uninstall'])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            ? sanitize_text_field(wp_unslash($_POST['delete_data_on_uninstall']))
            : '';

        return [
            'log_level'                => $level,
            'delete_data_on_uninstall' => $delete,
        ];
    }

    private function redirect(): never
    {
        wp_safe_redirect(admin_url('admin.php?page=' . SettingsScreen::SLUG));

        exit;
    }
}
