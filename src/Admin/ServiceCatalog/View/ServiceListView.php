<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\ServiceCatalog\View;

use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\ServiceCatalog\ServiceController;
use AutoWashManager\Admin\ServiceCatalog\ServiceScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\Shared\PaginatedResult;

/**
 * The catalogue list screen.
 *
 * BranchListView's conventions throughout: wp-admin's own table markup rather
 * than WP_List_Table, row actions as one-button POST forms, and every value
 * escaped at the point of output.
 *
 * TWO ADDITIONS THE CATALOGUE NEEDS. A branch switcher, because a catalogue
 * belongs to a location and an operator with several needs to move between them;
 * and a reorder control, because ReorderServices exists and display order is
 * what a booking form shows. Ordering is submitted as a number per row, which
 * works without JavaScript — the sequence is assembled by ServiceFormInput.
 */
final class ServiceListView
{
    /**
     * @param PaginatedResult<Service> $services
     * @param list<Branch>             $branches
     */
    public function render(Branch $branch, PaginatedResult $services, array $branches): void
    {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Services', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(
                    sprintf('admin.php?page=%s&action=new&branch=%d', ServiceScreen::SLUG, $branchId)
                )
            ),
            esc_html__('Add Service', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        $this->renderBranchSwitcher($branch, $branches);

        if ([] === $services->items) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html__('No services in this catalogue yet.', 'autowash-manager')
            );

            echo '</div>';

            return;
        }

        printf(
            '<form method="post" action="%s">',
            esc_url(admin_url('admin-post.php'))
        );

        wp_nonce_field(ServiceController::ACTION_REORDER);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(ServiceController::ACTION_REORDER),
            esc_attr((string) $branchId)
        );

        echo '<table class="wp-list-table widefat fixed striped table-view-list">';
        $this->renderHead();

        echo '<tbody>';

        foreach ($services->items as $service) {
            $this->renderRow($service, $branchId);
        }

        echo '</tbody>';
        $this->renderHead(true);
        echo '</table>';

        submit_button(__('Save Order', 'autowash-manager'), 'secondary', 'submit', false);

        echo '</form>';

        $this->renderPagination($services);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all.
     *
     * A catalogue cannot exist before a location does, so this points at the
     * step that has to happen first rather than reporting a fault.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Services', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add a branch before building a service catalogue.', 'autowash-manager'),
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
            // should not be asked to think about which catalogue they are in.
            return;
        }

        echo '<form method="get" action="" class="alignleft actions" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(ServiceScreen::SLUG));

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
            'order'    => __('Order', 'autowash-manager'),
            'name'     => __('Name', 'autowash-manager'),
            'price'    => __('Price', 'autowash-manager'),
            'duration' => __('Duration', 'autowash-manager'),
            'status'   => __('Status', 'autowash-manager'),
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

    private function renderRow(Service $service, int $branchId): void
    {
        $id      = $service->requireId()->toInt();
        $editUrl = admin_url(
            sprintf(
                'admin.php?page=%s&action=edit&service=%d&branch=%d',
                ServiceScreen::SLUG,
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
            esc_attr((string) $service->displayOrder())
        );

        printf(
            '<td class="column-name column-primary has-row-actions"><strong>'
            . '<a class="row-title" href="%s">%s</a></strong>%s%s</td>',
            esc_url($editUrl),
            esc_html($service->name()),
            $service->isPublic()
                ? ''
                : ' <span class="post-state">— ' . esc_html__('Internal', 'autowash-manager') . '</span>',
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rowActions().
            $this->rowActions($service, $editUrl, $branchId)
        );

        printf(
            '<td class="column-price">%s %s</td>',
            esc_html($service->currency()->code),
            esc_html($service->price()->toDecimalString())
        );

        printf(
            '<td class="column-duration">%s</td>',
            esc_html(
                sprintf(
                    /* translators: %d: number of minutes. */
                    _n('%d minute', '%d minutes', $service->durationMinutes(), 'autowash-manager'),
                    $service->durationMinutes()
                )
            )
        );

        printf(
            '<td class="column-status"><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr($service->isActive() ? 'active' : 'inactive'),
            esc_html(
                $service->isActive()
                    ? __('Active', 'autowash-manager')
                    : __('Retired', 'autowash-manager')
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
     * THERE IS NO DELETE. A service accrues booking lines that reference its id,
     * so removing it would strand them (ADR-018). Retiring is the removal, and a
     * retired service can be brought back unless another has taken its name.
     */
    private function rowActions(Service $service, string $editUrl, int $branchId): string
    {
        $id     = $service->requireId()->toInt();
        $action = $service->isActive() ? 'deactivate' : 'activate';
        $label  = $service->isActive()
            ? __('Retire', 'autowash-manager')
            : __('Activate', 'autowash-manager');

        ob_start();
        ?>
        <div class="row-actions">
            <span class="edit">
                <a href="<?php echo esc_url($editUrl); ?>"><?php echo esc_html__('Edit', 'autowash-manager'); ?></a>
            </span> |
            <span class="<?php echo esc_attr($action); ?>">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                      style="display:inline">
                    <?php wp_nonce_field(ServiceController::ACTION_STATUS); ?>
                    <input type="hidden" name="action"
                           value="<?php echo esc_attr(ServiceController::ACTION_STATUS); ?>">
                    <input type="hidden" name="service_id" value="<?php echo esc_attr((string) $id); ?>">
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
     * @param PaginatedResult<Service> $services
     */
    private function renderPagination(PaginatedResult $services): void
    {
        if ($services->totalPages() <= 1) {
            return;
        }

        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $services->pagination->page(),
            'total'     => $services->totalPages(),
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
                    /* translators: %d: number of services. */
                    _n('%d service', '%d services', $services->total, 'autowash-manager'),
                    $services->total
                )
            ),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup.
            $links
        );
    }
}
