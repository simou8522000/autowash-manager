<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Staff;

use AutoWashManager\Admin\Staff\View\StaffFormView;
use AutoWashManager\Admin\Staff\View\StaffListView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\StaffId;

/**
 * Renders the roster screens.
 *
 * Reads only, exactly as BranchScreen and ServiceScreen do: every write arrives
 * at admin-post.php. It still checks the capability, because a menu callback is
 * reachable by URL even when the entry is hidden.
 *
 * BRANCH-SCOPED, LIKE THE CATALOGUE. A roster belongs to a branch, so every
 * screen here needs a branch to be about. It comes from the `branch` query
 * argument, falling back to the default branch. Falling back to "the first row
 * returned" would silently change as branches are added, which is why
 * BranchService exposes the default explicitly.
 *
 * An installation with no branches shows an empty state pointing at the branch
 * screen rather than an error: nobody can be rostered before a location exists,
 * and that is a setup step, not a fault.
 */
final class StaffScreen
{
    public const SLUG = 'autowash-staff';

    private const PER_PAGE = 20;

    public function __construct(
        private readonly StaffService $staff,
        private readonly BranchService $branches,
        private readonly StaffListView $listView,
        private readonly StaffFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_BRANCHES)) {
            wp_die(
                esc_html__('You do not have permission to manage staff.', 'autowash-manager'),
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
            $this->staff->list($branch->requireId(), Pagination::of(self::PER_PAGE, $page)),
            $this->branchOptions()
        );
    }

    private function renderEdit(Branch $branch): void
    {
        $staffId = $this->requestedStaffId();

        if (null === $staffId) {
            $this->renderList($branch);

            return;
        }

        try {
            $this->formView->render($branch, $this->staff->get($staffId));
        } catch (StaffNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That staff member no longer exists.', 'autowash-manager')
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

    private function requestedStaffId(): ?StaffId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['staff']) ? (int) $_GET['staff'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return StaffId::fromInt($raw);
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
