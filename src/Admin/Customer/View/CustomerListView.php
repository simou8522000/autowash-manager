<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Customer\View;

use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\Customer\CustomerController;
use AutoWashManager\Admin\Customer\CustomerScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Shared\PaginatedResult;

/**
 * The customer list screen.
 *
 * The conventions every list in this plugin uses: wp-admin's own table markup
 * rather than WP_List_Table, a branch switcher, row actions as one-button POST
 * forms, and every value escaped at the point of output.
 *
 * TWO DEPARTURES, BOTH FOLLOWING THE DOMAIN.
 *
 *   - A SEARCH BOX, which no earlier screen has. A roster or a catalogue is a
 *     handful of rows; a customer list is unbounded, and the counter's real
 *     question is "who is 0501234567?". The box is a GET form so a search is
 *     bookmarkable and back-button friendly, and it carries the branch with it
 *     so searching does not silently move the operator to another location.
 *   - NO ORDER COLUMN and no reorder form. Customers have no display order —
 *     there is no such field on the aggregate or in the table.
 *
 * THERE IS NO DELETE, and no row action implies one (ADR-018).
 */
final class CustomerListView
{
    /**
     * @param PaginatedResult<Customer> $customers
     * @param list<Branch>              $branches
     */
    public function render(Branch $branch, PaginatedResult $customers, array $branches, string $term = ''): void
    {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Customers', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(
                    sprintf('admin.php?page=%s&action=new&branch=%d', CustomerScreen::SLUG, $branchId)
                )
            ),
            esc_html__('Add Customer', 'autowash-manager')
        );

        if ('' !== $term) {
            printf(
                '<span class="subtitle">%s</span>',
                esc_html(
                    sprintf(
                        /* translators: %s: the search term. */
                        __('Search results for: %s', 'autowash-manager'),
                        $term
                    )
                )
            );
        }

        echo '<hr class="wp-header-end">';

        $this->renderBranchSwitcher($branch, $branches);
        $this->renderSearchBox($branchId, $term);

        if ([] === $customers->items) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html(
                    '' === $term
                        ? __('No customers at this branch yet.', 'autowash-manager')
                        : __('No customer matched that search.', 'autowash-manager')
                )
            );

            echo '</div>';

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped table-view-list">';
        $this->renderHead();

        echo '<tbody>';

        foreach ($customers->items as $customer) {
            $this->renderRow($customer, $branchId);
        }

        echo '</tbody>';
        $this->renderHead(true);
        echo '</table>';

        $this->renderPagination($customers);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all.
     *
     * A customer belongs to exactly one branch, so this points at the step that
     * has to happen first rather than reporting a fault.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Customers', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add a branch before registering customers.', 'autowash-manager'),
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '</div>';
    }

    /**
     * The search box.
     *
     * A GET form, so the result is a URL an operator can bookmark or share, and
     * the browser's back button behaves. The branch travels as a hidden field
     * because a search must stay within the location being viewed.
     */
    private function renderSearchBox(int $branchId, string $term): void
    {
        echo '<form method="get" action="" class="search-form" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(CustomerScreen::SLUG));
        printf('<input type="hidden" name="branch" value="%s">', esc_attr((string) $branchId));

        printf(
            '<label class="screen-reader-text" for="awm-customer-search">%s</label>',
            esc_html__('Search customers', 'autowash-manager')
        );

        printf(
            '<input type="search" id="awm-customer-search" name="s" value="%s" placeholder="%s" class="regular-text">',
            esc_attr($term),
            esc_attr__('Name or phone number', 'autowash-manager')
        );

        submit_button(__('Search', 'autowash-manager'), 'secondary', 'submit', false);

        if ('' !== $term) {
            printf(
                ' <a href="%s" class="button-link">%s</a>',
                esc_url(
                    admin_url(sprintf('admin.php?page=%s&branch=%d', CustomerScreen::SLUG, $branchId))
                ),
                esc_html__('Clear', 'autowash-manager')
            );
        }

        echo '</form><br class="clear">';
    }

    /**
     * @param list<Branch> $branches
     */
    private function renderBranchSwitcher(Branch $current, array $branches): void
    {
        if (count($branches) < 2) {
            // One location needs no switcher, and an operator with one branch
            // should not be asked whose customers they are looking at.
            return;
        }

        echo '<form method="get" action="" class="alignleft actions" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(CustomerScreen::SLUG));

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
            'name'   => __('Name', 'autowash-manager'),
            'phone'  => __('Phone', 'autowash-manager'),
            'email'  => __('Email', 'autowash-manager'),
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

    private function renderRow(Customer $customer, int $branchId): void
    {
        $id      = $customer->requireId()->toInt();
        $editUrl = admin_url(
            sprintf(
                'admin.php?page=%s&action=edit&customer=%d&branch=%d',
                CustomerScreen::SLUG,
                $id,
                $branchId
            )
        );

        echo '<tr>';

        printf(
            '<td class="column-name column-primary has-row-actions"><strong>'
            . '<a class="row-title" href="%s">%s</a></strong>%s%s</td>',
            esc_url($editUrl),
            esc_html($customer->name()->displayName()),
            $customer->type()->isBusiness()
                ? ' <span class="post-state">— ' . esc_html__('Business', 'autowash-manager') . '</span>'
                : '',
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rowActions().
            $this->rowActions($customer, $editUrl, $branchId)
        );

        printf('<td class="column-phone">%s</td>', esc_html($customer->phone()->e164));

        printf(
            '<td class="column-email">%s</td>',
            null !== $customer->email()
                ? esc_html($customer->email()->value)
                : '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">'
                    . esc_html__('No email held', 'autowash-manager') . '</span>'
        );

        printf(
            '<td class="column-status"><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr($customer->isActive() ? 'active' : 'inactive'),
            esc_html(
                $customer->isActive()
                    ? __('Active', 'autowash-manager')
                    : __('Inactive', 'autowash-manager')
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
     * THERE IS NO DELETE. A customer accumulates vehicles, bookings and payment
     * history, so removing the record would orphan all of it (ADR-018).
     * Deactivation is the everyday removal — and it is deliberately not called
     * "delete", because erasing the personal data of someone exercising a right
     * to be forgotten is a separate flow that preserves financial records.
     */
    private function rowActions(Customer $customer, string $editUrl, int $branchId): string
    {
        $id     = $customer->requireId()->toInt();
        $action = $customer->isActive() ? 'deactivate' : 'activate';
        $label  = $customer->isActive()
            ? __('Deactivate', 'autowash-manager')
            : __('Reinstate', 'autowash-manager');

        ob_start();
        ?>
        <div class="row-actions">
            <span class="edit">
                <a href="<?php echo esc_url($editUrl); ?>"><?php echo esc_html__('Edit', 'autowash-manager'); ?></a>
            </span> |
            <span class="<?php echo esc_attr($action); ?>">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      style="display:inline">
                    <?php wp_nonce_field(CustomerController::ACTION_STATUS); ?>
                    <input type="hidden" name="action"
                           value="<?php echo esc_attr(CustomerController::ACTION_STATUS); ?>">
                    <input type="hidden" name="customer_id" value="<?php echo esc_attr((string) $id); ?>">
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
     * @param PaginatedResult<Customer> $customers
     */
    private function renderPagination(PaginatedResult $customers): void
    {
        if ($customers->totalPages() <= 1) {
            return;
        }

        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $customers->pagination->page(),
            'total'     => $customers->totalPages(),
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
                    /* translators: %d: number of customers. */
                    _n('%d customer', '%d customers', $customers->total, 'autowash-manager'),
                    $customers->total
                )
            ),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup.
            $links
        );
    }
}
