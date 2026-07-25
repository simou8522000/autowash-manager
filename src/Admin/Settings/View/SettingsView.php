<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Settings\View;

use AutoWashManager\Admin\Settings\SettingsController;
use AutoWashManager\Core\Logging\LogLevel;

/**
 * The settings screen's markup: one write form in two sections, and a read-only
 * system panel.
 *
 * SECTIONED ON PURPOSE. The form is grouped into "Data & privacy" and
 * "Diagnostics", and the "System information" panel stands apart. The grouping is
 * not cosmetic: it is the seam a future module (payments, notifications) extends
 * by adding its own section, so v1 establishes the pattern of independent,
 * self-contained sections rather than one flat list.
 *
 * NO CALCULATION, NO BUSINESS LOGIC. It renders the current settings it is given
 * and the system facts it is given, and formats a timestamp. It never reads a
 * setting itself, never writes one, and never derives a value.
 *
 * The log-level options come from the LogLevel enum — the same values the logging
 * layer accepts — so the form can only ever offer a level the system understands.
 */
final class SettingsView
{
    public function render(
        string $logLevel,
        bool $deleteDataOnUninstall,
        string $pluginVersion,
        string $schemaVersion,
        bool $schemaPending,
        ?int $activatedAt,
        int $branchCount
    ): void {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Settings', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(SettingsController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">',
            esc_attr(SettingsController::ACTION_SAVE)
        );

        $this->renderDataAndPrivacy($deleteDataOnUninstall);
        $this->renderDiagnostics($logLevel);

        submit_button(__('Save Settings', 'autowash-manager'));

        echo '</form>';

        $this->renderSystemInformation(
            $pluginVersion,
            $schemaVersion,
            $schemaPending,
            $activatedAt,
            $branchCount
        );

        echo '</div>';
    }

    // -----------------------------------------------------------------------
    // Sections
    // -----------------------------------------------------------------------

    private function renderDataAndPrivacy(bool $deleteDataOnUninstall): void
    {
        printf('<h2>%s</h2>', esc_html__('Data & privacy', 'autowash-manager'));

        echo '<table class="form-table" role="presentation"><tbody>';

        printf(
            '<tr><th scope="row">%s</th><td><label for="awm-delete-data">'
            . '<input type="checkbox" id="awm-delete-data" name="delete_data_on_uninstall" value="1"%s> %s</label>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('On uninstall', 'autowash-manager'),
            checked($deleteDataOnUninstall, true, false),
            esc_html__('Permanently delete all plugin data when the plugin is uninstalled', 'autowash-manager'),
            esc_html__(
                'Off by default. When on, uninstalling permanently deletes all plugin data and cannot be undone.',
                'autowash-manager'
            )
        );

        echo '</tbody></table>';
    }

    private function renderDiagnostics(string $logLevel): void
    {
        printf('<h2>%s</h2>', esc_html__('Diagnostics', 'autowash-manager'));

        printf(
            '<table class="form-table" role="presentation"><tbody>'
            . '<tr><th scope="row"><label for="awm-log-level">%s</label></th><td>'
            . '<select id="awm-log-level" name="log_level">',
            esc_html__('Log level', 'autowash-manager')
        );

        foreach (LogLevel::cases() as $level) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($level->value),
                selected($level->value, $logLevel, false),
                esc_html(ucfirst($level->value))
            );
        }

        printf(
            '</select><p class="description">%s</p></td></tr></tbody></table>',
            esc_html__(
                'The minimum severity recorded to the log. Lower it only while diagnosing a problem.',
                'autowash-manager'
            )
        );
    }

    private function renderSystemInformation(
        string $pluginVersion,
        string $schemaVersion,
        bool $schemaPending,
        ?int $activatedAt,
        int $branchCount
    ): void {
        $rows = [
            __('Plugin version', 'autowash-manager') => '' === $pluginVersion
                ? $this->unknown()
                : $pluginVersion,
            __('Database schema version', 'autowash-manager') => $schemaPending
                ? sprintf(
                    /* translators: %s: the current schema version. */
                    __('%s (update pending)', 'autowash-manager'),
                    $schemaVersion
                )
                : $schemaVersion,
            __('Activated', 'autowash-manager') => $this->formatActivated($activatedAt),
            __('Branches', 'autowash-manager') => (string) $branchCount,
        ];

        printf('<h2>%s</h2>', esc_html__('System information', 'autowash-manager'));

        echo '<table class="widefat striped" style="max-width:480px"><tbody>';

        foreach ($rows as $label => $value) {
            printf(
                '<tr><th scope="row" style="width:220px">%s</th><td>%s</td></tr>',
                esc_html((string) $label),
                esc_html((string) $value)
            );
        }

        echo '</tbody></table>';
    }

    /**
     * The activation timestamp in the site's date/time format, or "Unknown" when
     * it was never recorded.
     */
    private function formatActivated(?int $activatedAt): string
    {
        if (null === $activatedAt) {
            return $this->unknown();
        }

        $format    = (string) get_option('date_format', 'Y-m-d') . ' ' . (string) get_option('time_format', 'H:i');
        $formatted = wp_date($format, $activatedAt);

        return is_string($formatted) ? $formatted : $this->unknown();
    }

    private function unknown(): string
    {
        return __('Unknown', 'autowash-manager');
    }
}
