<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\WashBay;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Admin\WashBay\View\WashBayFormView;
use AutoWashManager\Admin\WashBay\View\WashBayListView;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\WashBayId;

/**
 * Renders the wash bay screens.
 *
 * Reads only, exactly as BranchScreen, ServiceScreen and StaffScreen do: every
 * write arrives at admin-post.php. It still checks the capability, because a menu
 * callback is reachable by URL even when the entry is hidden.
 *
 * BRANCH-SCOPED, LIKE THE CATALOGUE AND THE ROSTER. Bays are a branch's physical
 * capacity, so every screen here needs a branch to be about. It comes from the
 * `branch` query argument, falling back to the default branch. Falling back to
 * "the first row returned" would silently change as branches are added, which is
 * why BranchService exposes the default explicitly.
 *
 * An installation with no branches shows an empty state pointing at the branch
 * screen rather than an error: a bay cannot exist before the location that holds
 * it, and that is a setup step, not a fault.
 */
final class WashBayScreen
{
    public const SLUG = 'autowash-wash-bays';

    private const PER_PAGE = 20;

    public function __construct(
        private readonly WashBayService $washBays,
        private readonly BranchService $branches,
        private readonly WashBayListView $listView,
        private readonly WashBayFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_BRANCHES)) {
            wp_die(
                esc_html__('You do not have permission to manage wash bays.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        $this->renderNotices();

        $branch = $this->currentBranch();

        if (null === $branch) {
            $this->listView->renderNoBranches();

            return;
        }

        // Read-only navigation; nonces protect state changes, and requiring one
        // to view a list would break bookmarking without preventing anything.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash((string) $_GET['action'])) : 'list';

        match ($action) {
            'new'   => $this->formView->render($branch, null),
            'edit'  => $this->renderEdit($branch),
            default => $this->renderList($branch),
        };
    }

    private function renderList(Branch $branch): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $this->listView->render(
            $branch,
            $this->washBays->list($branch->requireId(), Pagination::of(self::PER_PAGE, $page)),
            $this->branchOptions()
        );
    }

    private function renderEdit(Branch $branch): void
    {
        $washBayId = $this->requestedWashBayId();

        if (null === $washBayId) {
            $this->renderList($branch);

            return;
        }

        try {
            $this->formView->render($branch, $this->washBays->get($washBayId));
        } catch (WashBayNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That wash bay no longer exists.', 'autowash-manager')
            );

            $this->renderList($branch);
        }
    }

    /**
     * The branch this screen is about.
     */
    private function currentBranch(): ?Branch
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['branch']) ? (int) $_GET['branch'] : 0;

        if ($raw > 0) {
            try {
                return $this->branches->get(BranchId::fromInt($raw));
            } catch (BranchNotFoundException | InvalidValueException) {
                // A stale bookmark or an edited URL. Fall through to the default
                // rather than showing an error for a navigation mistake.
                $raw = 0;
            }
        }

        return $this->branches->defaultBranch();
    }

    /**
     * Every branch, for the switcher above the list.
     *
     * @return list<Branch>
     */
    private function branchOptions(): array
    {
        return $this->branches->list(Pagination::of(100))->items;
    }

    private function requestedWashBayId(): ?WashBayId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['wash_bay']) ? (int) $_GET['wash_bay'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return WashBayId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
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
