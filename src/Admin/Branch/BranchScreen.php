<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Branch;

use AutoWashManager\Admin\Branch\View\BranchFormView;
use AutoWashManager\Admin\Branch\View\BranchListView;
use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Renders the branch screens.
 *
 * READS ONLY. Every write arrives at admin-post.php and is handled by
 * BranchController; this class never mutates anything, which is why it needs no
 * nonce of its own — there is nothing here for a forged request to cause. It
 * still checks the capability, because a menu callback can be reached directly
 * by URL even when the menu entry is hidden.
 *
 * ONE PAGE, THREE VIEWS, chosen by the `action` query argument — the pattern
 * wp-admin uses for posts, users and every core list screen. An operator's
 * browser history and bookmarks work the way they already expect.
 */
final class BranchScreen
{
    public const SLUG = 'autowash-branches';

    private const PER_PAGE = 20;

    public function __construct(
        private readonly BranchService $branches,
        private readonly BranchListView $listView,
        private readonly BranchFormView $formView,
        private readonly FlashNotices $notices,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_BRANCHES)) {
            wp_die(
                esc_html__('You do not have permission to manage branches.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        // Read-only navigation. Nonces protect state changes; requiring one to
        // view a list would break bookmarking without preventing anything.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $action = isset($_GET['action']) ? sanitize_key(wp_unslash((string) $_GET['action'])) : 'list';

        $this->renderNotices();

        match ($action) {
            'new'   => $this->formView->render(null),
            'edit'  => $this->renderEdit(),
            default => $this->renderList(),
        };
    }

    private function renderList(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $this->listView->render($this->branches->list(Pagination::of(self::PER_PAGE, $page)));
    }

    private function renderEdit(): void
    {
        $branchId = $this->requestedBranchId();

        if (null === $branchId) {
            $this->renderList();

            return;
        }

        try {
            $this->formView->render($this->branches->get($branchId));
        } catch (BranchNotFoundException) {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                esc_html__('That branch no longer exists.', 'autowash-manager')
            );

            $this->renderList();
        }
    }

    private function requestedBranchId(): ?BranchId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['branch']) ? (int) $_GET['branch'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return BranchId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    /**
     * Renders anything the previous request left behind.
     *
     * Messages come from server-side storage rather than the URL, so they are
     * still escaped here but were never attacker-supplied to begin with.
     */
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
