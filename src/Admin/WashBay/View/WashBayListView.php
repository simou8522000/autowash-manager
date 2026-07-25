<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\WashBay\View;

use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\WashBay\WashBayController;
use AutoWashManager\Admin\WashBay\WashBayScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\WashBay\WashBay;

/**
 * The wash bay list screen.
 *
 * ServiceListView's and StaffListView's conventions throughout: wp-admin's own
 * table markup rather than WP_List_Table, a branch switcher, row actions as
 * one-button POST forms, a position input per row for reordering, and every value
 * escaped at the point of output.
 *
 * THREE COLUMNS: order, label, status. There is no occupancy column and no
 * "free at" indicator — occupancy is derived from bookings over a time range and
 * belongs to the scheduling read model, which spans two tables. Showing it here
 * would make this screen answer a question its own module cannot.
 */
final class WashBayListView
{
    /**
     * @param PaginatedResult<WashBay> $washBays
     * @param list<Branch>             $branches
     */
    public function render(Branch $branch, PaginatedResult $washBays, array $branches): void
    {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Wash Bays', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(
                    sprintf('admin.php?page=%s&action=new&branch=%d', WashBayScreen::SLUG, $branchId)
                )
            ),
            esc_html__('Add Wash Bay', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        $this->renderBranchSwitcher($branch, $branches);

        if ([] === $washBays->items) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html__('This branch has no wash bays yet.', 'autowash-manager')
            );

            echo '</div>';

            return;
        }

        printf(
            '<form method="post" action="%s">',
            esc_url(admin_url('admin-post.php'))
        );

        wp_nonce_field(WashBayController::ACTION_REORDER);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(WashBayController::ACTION_REORDER),
            esc_attr((string) $branchId)
        );

        echo '<table class="wp-list-table widefat fixed striped table-view-list">';
        $this->renderHead();

        echo '<tbody>';

        foreach ($washBays->items as $washBay) {
            $this->renderRow($washBay, $branchId);
        }

        echo '</tbody>';
        $this->renderHead(true);
        echo '</table>';

        submit_button(__('Save Order', 'autowash-manager'), 'secondary', 'submit', false);

        echo '</form>';

        $this->renderPagination($washBays);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all.
     *
     * A bay cannot exist before the location that holds it, so this points at the
     * step that has to happen first rather than reporting a fault.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Wash Bays', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add a branch before setting up wash bays.', 'autowash-manager'),
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '</div>';
    }

    /**
     * @param list<Branch> $branches
     */
    private function renderBranchSwitcher(Branch $current, array $branches): void
    {
        if (count($branches) < 2) {
            // One location needs no switcher, and an operator with one branch
            // should not be asked to think about whose bays they are looking at.
            return;
        }

        echo '<form method="get" action="" class="alignleft actions" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(WashBayScreen::SLUG));

        printf(
            '<label class="screen-reader-text" for="awm-branch-switch">%s</label>',
            esc_html__('Branch', 'autowash-manager')
        );

        echo '<select id="awm-branch-switch" name="branch">';

        foreach ($branches as $branch) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr((string) $branch->requireId()->toInt()),
                selected($branch->requireId()->toInt(), $current->requireId()->toInt(), false),
                esc_html($branch->name())
            );
        }

        echo '</select>';

        submit_button(__('Switch', 'autowash-manager'), 'secondary', 'submit', false);

        echo '</form><br class="clear">';
    }

    private function renderHead(bool $foot = false): void
    {
        $columns = [
            'order'  => __('Order', 'autowash-manager'),
            'name'   => __('Label', 'autowash-manager'),
            'status' => __('Status', 'autowash-manager'),
        ];

        echo $foot ? '<tfoot><tr>' : '<thead><tr>';

        foreach ($columns as $key => $label) {
            printf(
                '<th scope="col" class="manage-column column-%s%s">%s</th>',
                esc_attr($key),
                'name' === $key ? ' column-primary' : '',
                esc_html($label)
            );
        }

        echo $foot ? '</tr></tfoot>' : '</tr></thead>';
    }

    private function renderRow(WashBay $washBay, int $branchId): void
    {
        $id      = $washBay->requireId()->toInt();
        $editUrl = admin_url(
            sprintf(
                'admin.php?page=%s&action=edit&wash_bay=%d&branch=%d',
                WashBayScreen::SLUG,
                $id,
                $branchId
            )
        );

        echo '<tr>';

        printf(
            '<td class="column-order"><label class="screen-reader-text" for="awm-pos-%1$s">%2$s</label>'
            . '<input type="number" id="awm-pos-%1$s" name="position[%1$s]" value="%3$s" '
            . 'class="small-text" min="0" step="1"></td>',
            esc_attr((string) $id),
            esc_html__('Display order', 'autowash-manager'),
            esc_attr((string) $washBay->displayOrder())
        );

        printf(
            '<td class="column-name column-primary has-row-actions"><strong>'
            . '<a class="row-title" href="%s">%s</a></strong>%s</td>',
            esc_url($editUrl),
            esc_html($washBay->name()),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rowActions().
            $this->rowActions($washBay, $editUrl, $branchId)
        );

        printf(
            '<td class="column-status"><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr($washBay->isActive() ? 'active' : 'inactive'),
            esc_html(
                $washBay->isActive()
                    ? __('In service', 'autowash-manager')
                    : __('Out of service', 'autowash-manager')
            )
        );

        echo '</tr>';
    }

    /**
     * Hover actions.
     *
     * State changes are POSTs, not links: a GET that changes state can be fired
     * by an image tag or a prefetch, and no nonce survives that reliably.
     *
     * THERE IS NO DELETE. A bay accrues history and will accrue booking
     * assignments once that module exists, so removing it would strand them
     * (ADR-018). Taking it out of service is the removal, and returning it can be
     * refused if another bay has taken its label meanwhile — which is exactly why
     * a decommissioned bay is free to keep that label in the first place.
     */
    private function rowActions(WashBay $washBay, string $editUrl, int $branchId): string
    {
        $id     = $washBay->requireId()->toInt();
        $action = $washBay->isActive() ? 'deactivate' : 'activate';
        $label  = $washBay->isActive()
            ? __('Take out of service', 'autowash-manager')
            : __('Return to service', 'autowash-manager');

        ob_start();
        ?>
        <div class="row-actions">
            <span class="edit">
                <a href="<?php echo esc_url($editUrl); ?>"><?php echo esc_html__('Edit', 'autowash-manager'); ?></a>
            </span> |
            <span class="<?php echo esc_attr($action); ?>">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      style="display:inline">
                    <?php wp_nonce_field(WashBayController::ACTION_STATUS); ?>
                    <input type="hidden" name="action"
                           value="<?php echo esc_attr(WashBayController::ACTION_STATUS); ?>">
                    <input type="hidden" name="wash_bay_id" value="<?php echo esc_attr((string) $id); ?>">
                    <input type="hidden" name="branch_id" value="<?php echo esc_attr((string) $branchId); ?>">
                    <input type="hidden" name="status_action" value="<?php echo esc_attr($action); ?>">
                    <button type="submit" class="button-link"><?php echo esc_html($label); ?></button>
                </form>
            </span>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @param PaginatedResult<WashBay> $washBays
     */
    private function renderPagination(PaginatedResult $washBays): void
    {
        if ($washBays->totalPages() <= 1) {
            return;
        }

        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $washBays->pagination->page(),
            'total'     => $washBays->totalPages(),
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
        ]);

        if (!is_string($links) || '' === $links) {
            return;
        }

        printf(
            '<div class="tablenav bottom"><div class="tablenav-pages">'
            . '<span class="displaying-num">%s</span>%s</div></div>',
            esc_html(
                sprintf(
                    /* translators: %d: number of wash bays. */
                    _n('%d wash bay', '%d wash bays', $washBays->total, 'autowash-manager'),
                    $washBays->total
                )
            ),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup.
            $links
        );
    }
}
