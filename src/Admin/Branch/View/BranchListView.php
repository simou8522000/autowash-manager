<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Branch\View;

use AutoWashManager\Admin\Branch\BranchController;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Shared\PaginatedResult;

/**
 * The branch list screen.
 *
 * NOT WP_List_Table, and the reason is worth recording. That class would supply
 * bulk actions, sortable columns and screen options — none of which this screen
 * needs for a handful of locations — in exchange for a hard dependency on a
 * WordPress class that the test suite runs without. Every class in this project
 * is loadable with WordPress unloaded, and buying convenience with that property
 * is a bad trade for a table of at most a few dozen rows.
 *
 * What it does keep is the markup: `wp-list-table widefat fixed striped`, row
 * actions on hover, the standard pagination block. The result is visually and
 * behaviourally the wp-admin table an operator already knows, because the
 * convention that matters to a user is the rendered page, not the base class.
 *
 * EVERY VALUE IS ESCAPED AT THE POINT OF OUTPUT. Branch names, cities and
 * country codes are operator-supplied and reach here unescaped by design —
 * sanitising on the way in and escaping on the way out are different jobs, and
 * doing the second one late is what makes it reliable.
 */
final class BranchListView
{
    /**
     * @param PaginatedResult<Branch> $branches
     */
    public function render(PaginatedResult $branches): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Branches', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        if ([] === $branches->items) {
            $this->renderEmptyState();
            echo '</div>';

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped table-view-list">';
        $this->renderHead();

        echo '<tbody>';

        foreach ($branches->items as $branch) {
            $this->renderRow($branch);
        }

        echo '</tbody>';
        $this->renderHead(true);
        echo '</table>';

        $this->renderPagination($branches);

        echo '</div>';
    }

    private function renderHead(bool $foot = false): void
    {
        $columns = [
            'name'     => __('Name', 'autowash-manager'),
            'slug'     => __('Identifier', 'autowash-manager'),
            'status'   => __('Status', 'autowash-manager'),
            'timezone' => __('Timezone', 'autowash-manager'),
            'currency' => __('Currency', 'autowash-manager'),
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

    private function renderRow(Branch $branch): void
    {
        $id       = $branch->requireId()->toInt();
        $editUrl  = admin_url(sprintf('admin.php?page=%s&action=edit&branch=%d', BranchScreen::SLUG, $id));

        echo '<tr>';

        printf(
            '<td class="column-name column-primary has-row-actions"><strong>'
            . '<a class="row-title" href="%s">%s</a></strong>%s%s</td>',
            esc_url($editUrl),
            esc_html($branch->name()),
            $branch->isDefault()
                ? ' <span class="post-state">— ' . esc_html__('Default', 'autowash-manager') . '</span>'
                : '',
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped inside rowActions().
            $this->rowActions($branch, $editUrl)
        );

        printf('<td class="column-slug"><code>%s</code></td>', esc_html($branch->slug()->value));

        printf(
            '<td class="column-status"><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr($branch->isActive() ? 'active' : 'inactive'),
            esc_html(
                $branch->isActive()
                    ? __('Active', 'autowash-manager')
                    : __('Inactive', 'autowash-manager')
            )
        );

        printf('<td class="column-timezone">%s</td>', esc_html($branch->timezone()->identifier));
        printf('<td class="column-currency">%s</td>', esc_html($branch->currency()->code));

        echo '</tr>';
    }

    /**
     * The hover actions under a branch name.
     *
     * Status changes are POSTs, not links. A GET that changes state can be
     * triggered by an image tag, prefetched by a browser, or crawled — and no
     * nonce survives that reliably. Each action is therefore a one-button form.
     *
     * THERE IS NO DELETE, because the domain has none: a branch is the parent of
     * every customer, vehicle and booking (ADR-018). Deactivation is the
     * removal, and the default branch cannot even be deactivated.
     */
    private function rowActions(Branch $branch, string $editUrl): string
    {
        $id = $branch->requireId()->toInt();

        $edit = sprintf(
            '<span class="edit"><a href="%s">%s</a></span>',
            esc_url($editUrl),
            esc_html__('Edit', 'autowash-manager')
        );

        if ($branch->isDefault()) {
            // Deactivating it is refused by the aggregate, so offering the
            // control would only produce an error the operator cannot act on.
            return sprintf('<div class="row-actions">%s</div>', $edit);
        }

        $action = $branch->isActive() ? 'deactivate' : 'activate';
        $label  = $branch->isActive()
            ? __('Deactivate', 'autowash-manager')
            : __('Activate', 'autowash-manager');

        ob_start();
        ?>
        <div class="row-actions">
            <?php
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
            echo $edit;
            ?> |
            <span class="<?php echo esc_attr($action); ?>">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      style="display:inline">
                    <?php wp_nonce_field(BranchController::ACTION_STATUS); ?>
                    <input type="hidden" name="action"
                           value="<?php echo esc_attr(BranchController::ACTION_STATUS); ?>">
                    <input type="hidden" name="branch_id" value="<?php echo esc_attr((string) $id); ?>">
                    <input type="hidden" name="status_action" value="<?php echo esc_attr($action); ?>">
                    <button type="submit" class="button-link"><?php echo esc_html($label); ?></button>
                </form>
            </span>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    private function renderEmptyState(): void
    {
        printf(
            '<div class="notice notice-info inline"><p>%s</p></div>',
            esc_html__(
                'No branches yet. Add one to start taking bookings.',
                'autowash-manager'
            )
        );
    }

    /**
     * @param PaginatedResult<Branch> $branches
     */
    private function renderPagination(PaginatedResult $branches): void
    {
        if ($branches->totalPages() <= 1) {
            return;
        }

        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $branches->pagination->page(),
            'total'     => $branches->totalPages(),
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
                    /* translators: %d: number of branches. */
                    _n('%d branch', '%d branches', $branches->total, 'autowash-manager'),
                    $branches->total
                )
            ),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup.
            $links
        );
    }
}
