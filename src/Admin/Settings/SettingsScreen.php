<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Settings;

use AutoWashManager\Admin\Settings\View\SettingsView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Core\Config\Config;
use AutoWashManager\Core\Lifecycle\Activator;
use AutoWashManager\Core\Lifecycle\SchemaUpdaterInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * The settings screen.
 *
 * ADMIN-ONLY, and the only screen behind MANAGE_SETTINGS — plugin configuration
 * is an owner's decision, not a manager's or a counter's. It reads the current
 * settings from Config and gathers the read-only system facts, then hands both to
 * the view; the writing is a separate POST handled by SettingsController.
 *
 * NO BRANCH SWITCHER, deliberately, and the only screen without one. Settings are
 * global plugin configuration, not a branch's data, so there is nothing to scope
 * and nothing to switch. The only branch fact shown is a count, for the system
 * panel, read through the ordinary BranchService list.
 *
 * IT DEPENDS ON Config, WHICH IS Core. Presentation may depend on Core (the layer
 * check forbids only Infrastructure and Database), so reading and — in the
 * controller — writing settings needs no Application service: there is no
 * aggregate to protect and no rule to orchestrate, and a service that merely
 * proxied Config would be ceremony. This is the shape the architecture review
 * concluded, made concrete.
 */
final class SettingsScreen
{
    public const SLUG = 'autowash-settings';

    public function __construct(
        private readonly Config $config,
        private readonly SchemaUpdaterInterface $schema,
        private readonly BranchService $branches,
        private readonly SettingsView $view,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_SETTINGS)) {
            wp_die(
                esc_html__('You do not have permission to manage settings.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        $this->renderNotices();

        $this->view->render(
            $this->config->getString('log_level', 'warning'),
            $this->config->getBool('delete_data_on_uninstall', false),
            $this->pluginVersion(),
            $this->schema->currentVersion(),
            $this->schema->hasPending(),
            $this->activatedAt(),
            $this->branches->list(Pagination::of(1))->total
        );
    }

    /**
     * The running plugin version, from the bootstrap constant.
     */
    private function pluginVersion(): string
    {
        return defined('AWM_VERSION') && is_string(AWM_VERSION) ? AWM_VERSION : '';
    }

    /**
     * The activation timestamp already stored on first activation, or null if it
     * was never recorded. Not invented here — only read back.
     */
    private function activatedAt(): ?int
    {
        $stored = get_option(Activator::ACTIVATED_AT_OPTION);

        return is_numeric($stored) ? (int) $stored : null;
    }

    private function renderNotices(): void
    {
        foreach ($this->notices->pull() as $notice) {
            printf(
                '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
                esc_attr(FlashNotices::ERROR === $notice['type'] ? 'error' : 'success'),
                esc_html($notice['message'])
            );
        }
    }
}
