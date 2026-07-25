<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Dashboard\View;

use AutoWashManager\Admin\Booking\BookingScreen;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\Customer\CustomerScreen;
use AutoWashManager\Admin\Dashboard\DashboardScreen;
use AutoWashManager\Admin\Vehicle\VehicleScreen;
use AutoWashManager\Application\Dashboard\DashboardSummary;
use AutoWashManager\Domain\Booking\Booking;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\Branch;

/**
 * The dashboard screen's markup.
 *
 * Read-only throughout: cards, lists and counts, plus quick-action LINKS to the
 * screens that own writes. There is no form here and no POST — a dashboard that
 * could change state would be a surprise on a landing page.
 *
 * ALL TIMES ARE RENDERED IN THE BRANCH'S TIMEZONE. Storage is UTC; an operator
 * reading "09:00" must be reading their own morning. The conversion is the same
 * boundary the booking screens apply.
 *
 * NO MONEY, NO CHARTS. The dashboard is an operational overview; revenue and
 * trends are the Reports module's, and nothing here anticipates them.
 */
final class DashboardView
{
    /**
     * @param list<Branch>       $branches
     * @param array<int, string> $customerNames Customer id => display name.
     * @param array<int, string> $vehiclePlates Vehicle id => plate.
     */
    public function render(
        Branch $branch,
        DashboardSummary $summary,
        array $branches,
        array $customerNames,
        array $vehiclePlates
    ): void {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Dashboard', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        $this->renderBranchSwitcher($branch, $branches);
        $this->renderQuickActions($branchId);
        $this->renderSummaryCards($summary);

        if (!$summary->hasBookingsToday()) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html__('No bookings today yet.', 'autowash-manager')
            );
        } else {
            $this->renderBookingPanels($branch, $summary, $customerNames, $vehiclePlates);
        }

        $this->renderStaticCounts($summary);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all — a fresh install lands
     * here, so it points at the first step rather than showing empty cards.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Dashboard', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add your first branch to start using AutoWash Manager.', 'autowash-manager'),
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '</div>';
    }

    // -----------------------------------------------------------------------
    // Sections
    // -----------------------------------------------------------------------

    private function renderSummaryCards(DashboardSummary $summary): void
    {
        $cards = [
            __('Bookings today', 'autowash-manager')    => $summary->todayTotal,
            __('Scheduled', 'autowash-manager')         => $summary->scheduledCount,
            __('In progress', 'autowash-manager')       => $summary->inProgressCount,
            __('Completed today', 'autowash-manager')   => $summary->completedTodayCount,
            __('Cancelled / no-show', 'autowash-manager') => $summary->cancelledTodayCount + $summary->noShowTodayCount,
        ];

        echo '<div class="awm-cards" style="display:flex;flex-wrap:wrap;gap:12px;margin:12px 0">';

        foreach ($cards as $label => $value) {
            printf(
                '<div class="card" style="flex:1;min-width:140px;text-align:center;padding:12px">'
                . '<div style="font-size:2em;font-weight:600">%s</div>'
                . '<div class="description">%s</div></div>',
                esc_html((string) $value),
                esc_html((string) $label)
            );
        }

        echo '</div>';
    }

    /**
     * @param array<int, string> $customerNames
     * @param array<int, string> $vehiclePlates
     */
    private function renderBookingPanels(
        Branch $branch,
        DashboardSummary $summary,
        array $customerNames,
        array $vehiclePlates
    ): void {
        $this->renderBookingList(
            __('In progress', 'autowash-manager'),
            __('Nothing is in progress right now.', 'autowash-manager'),
            $branch,
            $summary->inProgress,
            $customerNames,
            $vehiclePlates
        );

        $this->renderBookingList(
            __('Upcoming today', 'autowash-manager'),
            __('Nothing further scheduled today.', 'autowash-manager'),
            $branch,
            $summary->upcoming,
            $customerNames,
            $vehiclePlates
        );

        $this->renderBookingList(
            __('Recent activity', 'autowash-manager'),
            __('No activity today.', 'autowash-manager'),
            $branch,
            $summary->recentActivity,
            $customerNames,
            $vehiclePlates
        );
    }

    /**
     * @param list<Booking>      $bookings
     * @param array<int, string> $customerNames
     * @param array<int, string> $vehiclePlates
     */
    private function renderBookingList(
        string $heading,
        string $emptyMessage,
        Branch $branch,
        array $bookings,
        array $customerNames,
        array $vehiclePlates
    ): void {
        printf('<h2>%s</h2>', esc_html($heading));

        if ([] === $bookings) {
            printf('<p class="description">%s</p>', esc_html($emptyMessage));

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';

        foreach (
            [
                __('When', 'autowash-manager'),
                __('Reference', 'autowash-manager'),
                __('Customer', 'autowash-manager'),
                __('Vehicle', 'autowash-manager'),
                __('Status', 'autowash-manager'),
            ] as $label
        ) {
            printf('<th scope="col">%s</th>', esc_html($label));
        }

        echo '</tr></thead><tbody>';

        foreach ($bookings as $booking) {
            $this->renderBookingRow($branch, $booking, $customerNames, $vehiclePlates);
        }

        echo '</tbody></table>';
    }

    /**
     * @param array<int, string> $customerNames
     * @param array<int, string> $vehiclePlates
     */
    private function renderBookingRow(
        Branch $branch,
        Booking $booking,
        array $customerNames,
        array $vehiclePlates
    ): void {
        $branchId   = $branch->requireId()->toInt();
        $customerId = $booking->customerId()->toInt();
        $vehicleId  = $booking->vehicleId()->toInt();

        $detailUrl = admin_url(
            sprintf(
                'admin.php?page=%s&action=edit&booking=%d&branch=%d',
                BookingScreen::SLUG,
                $booking->requireId()->toInt(),
                $branchId
            )
        );

        $localStart = $booking->window()->start
            ->setTimezone($branch->timezone()->toDateTimeZone())
            ->format('H:i');

        echo '<tr>';

        printf('<td>%s</td>', esc_html($localStart));

        printf(
            '<td><a href="%s">%s</a></td>',
            esc_url($detailUrl),
            esc_html($booking->reference()->value)
        );

        printf(
            '<td>%s</td>',
            esc_html(
                $customerNames[$customerId] ?? sprintf(
                    /* translators: %d: customer identifier. */
                    __('Customer #%d', 'autowash-manager'),
                    $customerId
                )
            )
        );

        printf(
            '<td>%s</td>',
            esc_html(
                $vehiclePlates[$vehicleId] ?? sprintf(
                    /* translators: %d: vehicle identifier. */
                    __('Vehicle #%d', 'autowash-manager'),
                    $vehicleId
                )
            )
        );

        printf(
            '<td><span class="awm-status awm-status--%s">%s</span></td>',
            esc_attr(str_replace('_', '-', $booking->status()->value)),
            esc_html($this->statusLabel($booking->status()))
        );

        echo '</tr>';
    }

    private function renderStaticCounts(DashboardSummary $summary): void
    {
        $counts = [
            __('Customers', 'autowash-manager') => $summary->customerCount,
            __('Vehicles', 'autowash-manager')  => $summary->vehicleCount,
            __('Services', 'autowash-manager')  => $summary->serviceCount,
            __('Staff', 'autowash-manager')     => $summary->staffCount,
            __('Wash bays', 'autowash-manager') => $summary->washBayCount,
        ];

        printf('<h2>%s</h2>', esc_html__('At a glance', 'autowash-manager'));

        echo '<div class="awm-counts" style="display:flex;flex-wrap:wrap;gap:12px">';

        foreach ($counts as $label => $value) {
            printf(
                '<div class="card" style="flex:1;min-width:120px;text-align:center;padding:10px">'
                . '<div style="font-size:1.5em;font-weight:600">%s</div>'
                . '<div class="description">%s</div></div>',
                esc_html((string) $value),
                esc_html((string) $label)
            );
        }

        echo '</div>';
    }

    private function renderQuickActions(int $branchId): void
    {
        $actions = [
            __('New Booking', 'autowash-manager') => sprintf(
                'admin.php?page=%s&action=new&branch=%d',
                BookingScreen::SLUG,
                $branchId
            ),
            __('Add Customer', 'autowash-manager') => sprintf(
                'admin.php?page=%s&action=new&branch=%d',
                CustomerScreen::SLUG,
                $branchId
            ),
            __('Add Vehicle', 'autowash-manager') => sprintf(
                'admin.php?page=%s&action=new&branch=%d',
                VehicleScreen::SLUG,
                $branchId
            ),
        ];

        echo '<p>';

        foreach ($actions as $label => $path) {
            printf(
                '<a href="%s" class="button button-primary" style="margin-right:6px">%s</a>',
                esc_url(admin_url($path)),
                esc_html((string) $label)
            );
        }

        echo '</p>';
    }

    /**
     * @param list<Branch> $branches
     */
    private function renderBranchSwitcher(Branch $current, array $branches): void
    {
        if (count($branches) < 2) {
            return;
        }

        echo '<form method="get" action="" class="alignright" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(DashboardScreen::SLUG));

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
}
