<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Booking\View;

use AutoWashManager\Admin\Booking\BookingScreen;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Shared\PaginatedResult;

/**
 * The booking list screen.
 *
 * The conventions every list in this plugin uses: wp-admin's own table markup
 * rather than WP_List_Table, a branch switcher, and every value escaped at the
 * point of output.
 *
 * THREE THINGS SET IT APART.
 *
 *   - A REFERENCE LOOKUP, not a search box. A booking has no name to search; a
 *     customer quotes "BK-000123" on the phone. The lookup is exact and a hit
 *     goes straight to the booking, so it is a navigation control rather than a
 *     filter.
 *   - A FILTER BAR: status, and a date range. The range is entered in the
 *     branch's timezone and converted before it reaches the Application layer.
 *   - NO ROW ACTIONS. Every lifecycle move happens on the detail screen, where the
 *     booking's status is visible and the legal transitions are known. A hover
 *     click that cancels a booking is not a risk worth taking for one saved page
 *     load.
 *
 * TIMES ARE SHOWN IN THE BRANCH'S TIMEZONE. Storage is UTC throughout; an operator
 * who reads "09:00" must be reading their own morning.
 */
final class BookingListView
{
    /**
     * @param PaginatedResult<Booking> $bookings
     * @param list<Branch>             $branches
     * @param array<int, string>       $customerNames Customer id => display name.
     * @param array<int, string>       $vehiclePlates Vehicle id => plate.
     * @param array<string, mixed>     $filters       Active filter values, for redisplay.
     */
    public function render(
        Branch $branch,
        PaginatedResult $bookings,
        array $branches,
        array $customerNames,
        array $vehiclePlates,
        array $filters
    ): void {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Bookings', 'autowash-manager'));

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(
                    sprintf('admin.php?page=%s&action=new&branch=%d', BookingScreen::SLUG, $branchId)
                )
            ),
            esc_html__('New Booking', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        $this->renderBranchSwitcher($branch, $branches);
        $this->renderReferenceLookup($branchId);
        $this->renderFilters($branchId, $filters);

        if ([] === $bookings->items) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html(
                    [] === $filters
                        ? __('No bookings at this branch yet.', 'autowash-manager')
                        : __('No bookings match these filters.', 'autowash-manager')
                )
            );

            echo '</div>';

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped table-view-list">';
        $this->renderHead();

        echo '<tbody>';

        foreach ($bookings->items as $booking) {
            $this->renderRow($booking, $branch, $customerNames, $vehiclePlates);
        }

        echo '</tbody>';
        $this->renderHead(true);
        echo '</table>';

        $this->renderPagination($bookings);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Bookings', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add a branch before taking bookings.', 'autowash-manager'),
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '</div>';
    }

    /**
     * Shown when a quoted reference matches nothing.
     *
     * A miss, not a fault: an operator mistyping a reference deserves the box
     * back with their term in it, not an error page.
     */
    public function renderReferenceMiss(Branch $branch, string $reference): void
    {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Bookings', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p></div>',
            esc_html(
                sprintf(
                    /* translators: %s: the booking reference that was looked up. */
                    __('No booking at this branch has the reference %s.', 'autowash-manager'),
                    $reference
                )
            )
        );

        $this->renderReferenceLookup($branchId, $reference);

        printf(
            '<p><a href="%s">%s</a></p>',
            esc_url($this->listUrl($branchId)),
            esc_html__('Back to all bookings', 'autowash-manager')
        );

        echo '</div>';
    }

    /**
     * The reference lookup.
     *
     * A GET form so a looked-up booking is a shareable URL. Exact match only —
     * there is no free-text search over bookings, because there is no text to
     * search: the reference IS the lookup key.
     */
    private function renderReferenceLookup(int $branchId, string $reference = ''): void
    {
        echo '<form method="get" action="" class="search-form" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(BookingScreen::SLUG));
        printf('<input type="hidden" name="branch" value="%s">', esc_attr((string) $branchId));

        printf(
            '<label class="screen-reader-text" for="awm-booking-ref">%s</label>',
            esc_html__('Booking reference', 'autowash-manager')
        );

        printf(
            '<input type="search" id="awm-booking-ref" name="ref" value="%s" placeholder="%s" class="regular-text">',
            esc_attr($reference),
            esc_attr__('Booking reference, e.g. BK-000123', 'autowash-manager')
        );

        submit_button(__('Find', 'autowash-manager'), 'secondary', 'submit', false);

        echo '</form><br class="clear">';
    }

    /**
     * The filter bar: status and a date range.
     *
     * Dates are entered in the branch's timezone; the screen converts them before
     * they reach the Application layer.
     *
     * @param array<string, mixed> $filters
     */
    private function renderFilters(int $branchId, array $filters): void
    {
        $status = is_string($filters['status'] ?? null) ? $filters['status'] : '';
        $from   = is_string($filters['from'] ?? null) ? $filters['from'] : '';
        $to     = is_string($filters['to'] ?? null) ? $filters['to'] : '';

        echo '<form method="get" action="" class="alignleft actions" style="margin:0 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(BookingScreen::SLUG));
        printf('<input type="hidden" name="branch" value="%s">', esc_attr((string) $branchId));

        printf(
            '<label class="screen-reader-text" for="awm-booking-status">%s</label>',
            esc_html__('Status', 'autowash-manager')
        );

        echo '<select id="awm-booking-status" name="status">';

        printf(
            '<option value=""%s>%s</option>',
            selected('', $status, false),
            esc_html__('Any status', 'autowash-manager')
        );

        foreach (BookingStatus::cases() as $case) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($case->value),
                selected($case->value, $status, false),
                esc_html($this->statusLabel($case))
            );
        }

        echo '</select> ';

        printf(
            '<label class="screen-reader-text" for="awm-booking-from">%s</label>'
            . '<input type="date" id="awm-booking-from" name="from" value="%s"> ',
            esc_html__('From date', 'autowash-manager'),
            esc_attr($from)
        );

        printf(
            '<label class="screen-reader-text" for="awm-booking-to">%s</label>'
            . '<input type="date" id="awm-booking-to" name="to" value="%s"> ',
            esc_html__('To date', 'autowash-manager'),
            esc_attr($to)
        );

        submit_button(__('Filter', 'autowash-manager'), 'secondary', 'submit', false);

        if ('' !== $status || '' !== $from || '' !== $to) {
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
            return;
        }

        echo '<form method="get" action="" class="alignleft actions" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(BookingScreen::SLUG));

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
            'reference' => __('Reference', 'autowash-manager'),
            'when'      => __('When', 'autowash-manager'),
            'customer'  => __('Customer', 'autowash-manager'),
            'vehicle'   => __('Vehicle', 'autowash-manager'),
            'total'     => __('Total', 'autowash-manager'),
            'status'    => __('Status', 'autowash-manager'),
        ];

        echo $foot ? '<tfoot><tr>' : '<thead><tr>';

        foreach ($columns as $key => $label) {
            printf(
                '<th scope="col" class="manage-column column-%s%s">%s</th>',
                esc_attr($key),
                'reference' === $key ? ' column-primary' : '',
                esc_html($label)
            );
        }

        echo $foot ? '</tr></tfoot>' : '</tr></thead>';
    }

    /**
     * @param array<int, string> $customerNames
     * @param array<int, string> $vehiclePlates
     */
    private function renderRow(
        Booking $booking,
        Branch $branch,
        array $customerNames,
        array $vehiclePlates
    ): void {
        $branchId   = $branch->requireId()->toInt();
        $id         = $booking->requireId()->toInt();
        $customerId = $booking->customerId()->toInt();
        $vehicleId  = $booking->vehicleId()->toInt();

        $detailUrl = admin_url(
            sprintf(
                'admin.php?page=%s&action=edit&booking=%d&branch=%d',
                BookingScreen::SLUG,
                $id,
                $branchId
            )
        );

        echo '<tr>';

        printf(
            '<td class="column-reference column-primary"><strong>'
            . '<a class="row-title" href="%s">%s</a></strong></td>',
            esc_url($detailUrl),
            esc_html($booking->reference()->value)
        );

        printf(
            '<td class="column-when">%s</td>',
            esc_html($this->localWindow($booking, $branch))
        );

        printf(
            '<td class="column-customer"><a href="%s">%s</a></td>',
            esc_url($this->listUrl($branchId) . '&customer=' . $customerId),
            esc_html(
                $customerNames[$customerId] ?? sprintf(
                    /* translators: %d: customer identifier. */
                    __('Customer #%d', 'autowash-manager'),
                    $customerId
                )
            )
        );

        printf(
            '<td class="column-vehicle"><a href="%s">%s</a></td>',
            esc_url($this->listUrl($branchId) . '&vehicle=' . $vehicleId),
            esc_html(
                $vehiclePlates[$vehicleId] ?? sprintf(
                    /* translators: %d: vehicle identifier. */
                    __('Vehicle #%d', 'autowash-manager'),
                    $vehicleId
                )
            )
        );

        printf(
            '<td class="column-total">%s %s</td>',
            esc_html($booking->total()->currency->code),
            esc_html($booking->total()->toDecimalString())
        );

        printf(
            '<td class="column-status"><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr(str_replace('_', '-', $booking->status()->value)),
            esc_html($this->statusLabel($booking->status()))
        );

        echo '</tr>';
    }

    /**
     * The booking's window, rendered in the branch's local time.
     */
    private function localWindow(Booking $booking, Branch $branch): string
    {
        $zone  = $branch->timezone()->toDateTimeZone();
        $start = $booking->window()->start->setTimezone($zone);
        $end   = $booking->window()->end->setTimezone($zone);

        return sprintf(
            '%s – %s (%d min)',
            $start->format('Y-m-d H:i'),
            $end->format('H:i'),
            $booking->durationInMinutes()
        );
    }

    private function statusLabel(BookingStatus $status): string
    {
        return match ($status) {
            BookingStatus::Scheduled  => __('Scheduled', 'autowash-manager'),
            BookingStatus::InProgress => __('In progress', 'autowash-manager'),
            BookingStatus::Completed  => __('Completed', 'autowash-manager'),
            BookingStatus::Cancelled  => __('Cancelled', 'autowash-manager'),
            BookingStatus::NoShow     => __('No-show', 'autowash-manager'),
        };
    }

    private function listUrl(int $branchId): string
    {
        return admin_url(sprintf('admin.php?page=%s&branch=%d', BookingScreen::SLUG, $branchId));
    }

    /**
     * @param PaginatedResult<Booking> $bookings
     */
    private function renderPagination(PaginatedResult $bookings): void
    {
        if ($bookings->totalPages() <= 1) {
            return;
        }

        $links = paginate_links([
            'base'      => add_query_arg('paged', '%#%'),
            'format'    => '',
            'current'   => $bookings->pagination->page(),
            'total'     => $bookings->totalPages(),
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
                    /* translators: %d: number of bookings. */
                    _n('%d booking', '%d bookings', $bookings->total, 'autowash-manager'),
                    $bookings->total
                )
            ),
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- paginate_links() returns escaped markup.
            $links
        );
    }
}
