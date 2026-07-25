<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Vehicle\View;

use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\Vehicle\VehicleController;
use AutoWashManager\Admin\Vehicle\VehicleScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Vehicle\Vehicle;

/**
 * The vehicle list screen.
 *
 * The conventions every list in this plugin uses: wp-admin's own table markup
 * rather than WP_List_Table, a branch switcher, row actions as one-button POST
 * forms, and every value escaped at the point of output. The search box behaves
 * exactly as the customer one does.
 *
 * THE OWNER FILTER IS WHAT SETS THIS SCREEN APART. `&customer=N` narrows the list
 * to one customer's cars, shown as a dismissible subtitle with a Clear link, and
 * it survives paging because it lives in the query string. When it is active the
 * search box is not offered: searching within one customer's two vehicles is not
 * a question anyone asks, and offering both controls would raise the question of
 * which wins.
 *
 * OWNERS ARE NAMED, NOT NUMBERED. A vehicle holds only its owner's id, so the
 * screen passes down a map of id => name resolved through the Customer read API.
 * An owner outside that map — a customer beyond the roster page, or one since
 * removed — degrades to a plain id rather than a blank cell.
 *
 * NO ORDER COLUMN and no reorder form: vehicles have no display order. NO DELETE
 * and no row action implying one (ADR-018).
 */
final class VehicleListView
{
    /**
     * @param PaginatedResult<Vehicle> $vehicles
     * @param list<Branch>             $branches
     * @param array<int, string>       $ownerNames Customer id => display name.
     */
    public function render(
        Branch $branch,
        PaginatedResult $vehicles,
        array $branches,
        array $ownerNames,
        string $term = '',
        ?Customer $owner = null
    ): void {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Vehicles', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url($this->addVehicleUrl($branchId, $owner)),
            esc_html__('Add Vehicle', 'autowash-manager')
        );

        if (null !== $owner) {
            printf(
                '<span class="subtitle">%s <a href="%s">%s</a></span>',
                esc_html(
                    sprintf(
                        /* translators: %s: customer name. */
                        __('Vehicles of %s.', 'autowash-manager'),
                        $owner->name()->displayName()
                    )
                ),
                esc_url($this->listUrl($branchId)),
                esc_html__('Show all vehicles', 'autowash-manager')
            );
        } elseif ('' !== $term) {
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

        if (null === $owner) {
            $this->renderSearchBox($branchId, $term);
        }

        if ([] === $vehicles->items) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html($this->emptyMessage($term, $owner))
            );

            echo '</div>';

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped table-view-list">';
        $this->renderHead();

        echo '<tbody>';

        foreach ($vehicles->items as $vehicle) {
            $this->renderRow($vehicle, $branchId, $ownerNames);
        }

        echo '</tbody>';
        $this->renderHead(true);
        echo '</table>';

        $this->renderPagination($vehicles);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Vehicles', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add a branch before registering vehicles.', 'autowash-manager'),
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '</div>';
    }

    private function emptyMessage(string $term, ?Customer $owner): string
    {
        if (null !== $owner) {
            return __('This customer has no vehicles yet.', 'autowash-manager');
        }

        return '' === $term
            ? __('No vehicles at this branch yet.', 'autowash-manager')
            : __('No vehicle matched that search.', 'autowash-manager');
    }

    /**
     * The search box.
     *
     * A GET form, so a search is a URL an operator can bookmark and the back
     * button behaves. The branch travels as a hidden field because a search must
     * stay within the location being viewed.
     */
    private function renderSearchBox(int $branchId, string $term): void
    {
        echo '<form method="get" action="" class="search-form" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(VehicleScreen::SLUG));
        printf('<input type="hidden" name="branch" value="%s">', esc_attr((string) $branchId));

        printf(
            '<label class="screen-reader-text" for="awm-vehicle-search">%s</label>',
            esc_html__('Search vehicles', 'autowash-manager')
        );

        printf(
            '<input type="search" id="awm-vehicle-search" name="s" value="%s" placeholder="%s" class="regular-text">',
            esc_attr($term),
            esc_attr__('Plate, make or model', 'autowash-manager')
        );

        submit_button(__('Search', 'autowash-manager'), 'secondary', 'submit', false);

        if ('' !== $term) {
            printf(
                ' <a href="%s" class="button-link">%s</a>',
                esc_url($this->listUrl($branchId)),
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
            // One location needs no switcher.
            return;
        }

        echo '<form method="get" action="" class="alignleft actions" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(VehicleScreen::SLUG));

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
            'plate'   => __('Plate', 'autowash-manager'),
            'type'    => __('Type', 'autowash-manager'),
            'vehicle' => __('Vehicle', 'autowash-manager'),
            'owner'   => __('Owner', 'autowash-manager'),
            'status'  => __('Status', 'autowash-manager'),
        ];

        echo $foot ? '<tfoot><tr>' : '<thead><tr>';

        foreach ($columns as $key => $label) {
            printf(
                '<th scope="col" class="manage-column column-%s%s">%s</th>',
                esc_attr($key),
                'plate' === $key ? ' column-primary' : '',
                esc_html($label)
            );
        }

        echo $foot ? '</tr></tfoot>' : '</tr></thead>';
    }

    /**
     * @param array<int, string> $ownerNames
     */
    private function renderRow(Vehicle $vehicle, int $branchId, array $ownerNames): void
    {
        $id      = $vehicle->requireId()->toInt();
        $ownerId = $vehicle->customerId()->toInt();
        $editUrl = admin_url(
            sprintf(
                'admin.php?page=%s&action=edit&vehicle=%d&branch=%d',
                VehicleScreen::SLUG,
                $id,
                $branchId
            )
        );

        echo '<tr>';

        printf(
            '<td class="column-plate column-primary has-row-actions"><strong>'
            . '<a class="row-title" href="%s">%s</a></strong>%s</td>',
            esc_url($editUrl),
            esc_html($vehicle->plate()->display()),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in rowActions().
            $this->rowActions($vehicle, $editUrl, $branchId)
        );

        printf('<td class="column-type">%s</td>', esc_html($vehicle->type()->value));

        printf('<td class="column-vehicle">%s</td>', esc_html($this->describe($vehicle)));

        printf(
            '<td class="column-owner"><a href="%s">%s</a></td>',
            esc_url($this->listUrl($branchId) . '&customer=' . $ownerId),
            esc_html(
                $ownerNames[$ownerId] ?? sprintf(
                    /* translators: %d: customer identifier. */
                    __('Customer #%d', 'autowash-manager'),
                    $ownerId
                )
            )
        );

        printf(
            '<td class="column-status"><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr($vehicle->isActive() ? 'active' : 'inactive'),
            esc_html(
                $vehicle->isActive()
                    ? __('Active', 'autowash-manager')
                    : __('Inactive', 'autowash-manager')
            )
        );

        echo '</tr>';
    }

    /**
     * Make, model and year as one readable cell, skipping whatever is not held.
     */
    private function describe(Vehicle $vehicle): string
    {
        $parts = array_filter([
            $vehicle->make(),
            $vehicle->model(),
            null === $vehicle->modelYear() ? null : (string) $vehicle->modelYear(),
        ]);

        return [] === $parts ? '—' : implode(' ', $parts);
    }

    /**
     * Hover actions.
     *
     * State changes are POSTs, not links: a GET that changes state can be fired
     * by an image tag or a prefetch, and no nonce survives that reliably.
     *
     * THERE IS NO DELETE. A vehicle accrues bookings, so removing the record
     * would orphan them (ADR-018). Deactivation is the removal — and it also
     * releases the plate, which is exactly what allows a plate transferred to a
     * new car to be registered again.
     *
     * TRANSFER IS NOT HERE EITHER. It lives on the edit form, because choosing a
     * new owner needs a control, and because it must be a deliberate act rather
     * than a hover click.
     */
    private function rowActions(Vehicle $vehicle, string $editUrl, int $branchId): string
    {
        $id     = $vehicle->requireId()->toInt();
        $action = $vehicle->isActive() ? 'deactivate' : 'activate';
        $label  = $vehicle->isActive()
            ? __('Deactivate', 'autowash-manager')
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
                    <?php wp_nonce_field(VehicleController::ACTION_STATUS); ?>
                    <input type="hidden" name="action"
                           value="<?php echo esc_attr(VehicleController::ACTION_STATUS); ?>">
                    <input type="hidden" name="vehicle_id" value="<?php echo esc_attr((string) $id); ?>">
                    <input type="hidden" name="branch_id" value="<?php echo esc_attr((string) $branchId); ?>">
                    <input type="hidden" name="status_action" value="<?php echo esc_attr($action); ?>">
                    <button type="submit" class="button-link"><?php echo esc_html($label); ?></button>
                </form>
            </span>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    private function listUrl(int $branchId): string
    {
        return admin_url(sprintf('admin.php?page=%s&branch=%d', VehicleScreen::SLUG, $branchId));
    }

    /**
     * Carries the owner through to the form when the list is already filtered to
     * one, so adding a second car for the same customer needs no picker.
     */
    private function addVehicleUrl(int $branchId, ?Customer $owner): string
    {
        $url = admin_url(
            sprintf('admin.php?page=%s&action=new&branch=%d', VehicleScreen::SLUG, $branchId)
        );

        return null === $owner ? $url : $url . '&customer=' . $owner->requireId()->toInt();
    }

    /**
     * @param PaginatedResult<Vehicle> $vehicles
     */
    private function renderPagination(PaginatedResult $vehicles): void
    {
        if ($vehicles->totalPages() <= 1) {
            return;
        }

        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $vehicles->pagination->page(),
            'total'     => $vehicles->totalPages(),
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
                    /* translators: %d: number of vehicles. */
                    _n('%d vehicle', '%d vehicles', $vehicles->total, 'autowash-manager'),
                    $vehicles->total
                )
            ),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup.
            $links
        );
    }
}
