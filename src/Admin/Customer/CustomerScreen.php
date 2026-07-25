<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Customer;

use AutoWashManager\Admin\Customer\View\CustomerFormView;
use AutoWashManager\Admin\Customer\View\CustomerListView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Renders the customer screens.
 *
 * Reads only, exactly as every other screen does: every write arrives at
 * admin-post.php. It still checks the capability, because a menu callback is
 * reachable by URL even when the entry is hidden.
 *
 * BRANCH-SCOPED, like the catalogue, the roster and the bays. A customer belongs
 * to exactly one branch, so every screen here needs a branch to be about. It
 * comes from the `branch` query argument, falling back to the default branch.
 *
 * THE ONE STRUCTURAL DIFFERENCE FROM EVERY PRIOR SCREEN: this one searches. A
 * roster or a catalogue is a handful of rows that paging alone can serve; a
 * customer list is unbounded, and the counter's actual question is "who is
 * 0501234567?" rather than "show me page nine". The term arrives as `s`, which is
 * what wp-admin's own list tables use, and an empty term falls back to the full
 * list rather than searching for nothing.
 *
 * An installation with no branches shows an empty state pointing at the branch
 * screen rather than an error: a customer cannot belong to a location that does
 * not exist, and that is a setup step, not a fault.
 */
final class CustomerScreen
{
    public const SLUG = 'autowash-customers';

    private const PER_PAGE = 20;

    public function __construct(
        private readonly CustomerService $customers,
        private readonly BranchService $branches,
        private readonly CustomerListView $listView,
        private readonly CustomerFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_CUSTOMERS)) {
            wp_die(
                esc_html__('You do not have permission to manage customers.', 'autowash-manager'),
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

        $term       = $this->searchTerm();
        $pagination = Pagination::of(self::PER_PAGE, $page);

        // An empty box means "show me everyone", not "find the empty string".
        $customers = '' === $term
            ? $this->customers->list($branch->requireId(), $pagination)
            : $this->customers->search($branch->requireId(), $term, $pagination);

        $this->listView->render($branch, $customers, $this->branchOptions(), $term);
    }

    private function renderEdit(Branch $branch): void
    {
        $customerId = $this->requestedCustomerId();

        if (null === $customerId) {
            $this->renderList($branch);

            return;
        }

        try {
            $this->formView->render($branch, $this->customers->get($customerId));
        } catch (CustomerNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That customer no longer exists.', 'autowash-manager')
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

    private function searchTerm(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET['s']) || !is_string($_GET['s'])) {
            return '';
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return trim(sanitize_text_field(wp_unslash($_GET['s'])));
    }

    private function requestedCustomerId(): ?CustomerId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['customer']) ? (int) $_GET['customer'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return CustomerId::fromInt($raw);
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
