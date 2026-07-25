<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Reports\View;

use AutoWashManager\Admin\Booking\BookingScreen;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Admin\Dashboard\DashboardScreen;
use AutoWashManager\Admin\Reports\ReportRange;
use AutoWashManager\Admin\Reports\ReportsScreen;
use AutoWashManager\Domain\Booking\BookingStatus;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Reporting\PeriodRevenue;
use AutoWashManager\Domain\Reporting\RevenueTotals;
use AutoWashManager\Domain\Reporting\ServiceRevenue;
use AutoWashManager\Domain\Reporting\StatusCounts;
use AutoWashManager\Domain\Shared\Money;

/**
 * The reports screen's markup.
 *
 * Read-only throughout: figures, tables, a period filter and navigation links. No
 * form writes anything — the only forms are GET filters that reload the same
 * screen with a different branch or period.
 *
 * IT RENDERS WHAT IT IS GIVEN AND COMPUTES NOTHING. Every number arrives already
 * summed from the reporting layer; the view formats money and picks labels, and
 * never adds, averages or groups. Amounts are shown in the branch's currency,
 * which travels on each Money.
 *
 * MONEY IS LABELLED AS COMPLETED BOOKING VALUE, not "revenue received": the system
 * has no payment concept, so every total here is the value of completed work, and
 * the headings say so rather than implying takings.
 *
 * ALL PERIOD DATES ARE THE BRANCH'S LOCAL DATES — the range was resolved in branch
 * time before the query, and the labels shown are those local bounds.
 */
final class ReportsView
{
    /**
     * @param list<Branch>                                     $branches
     * @param list<PeriodRevenue>                              $byDay
     * @param list<PeriodRevenue>                              $byMonth
     * @param list<ServiceRevenue>                             $topServices
     * @param list<array{customer: \AutoWashManager\Domain\Reporting\CustomerRevenue, name: string}> $topCustomers
     */
    public function render(
        Branch $branch,
        ReportRange $range,
        array $branches,
        RevenueTotals $revenue,
        StatusCounts $status,
        array $byDay,
        array $byMonth,
        array $topServices,
        array $topCustomers
    ): void {
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Reports', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        $this->renderQuickLinks($branchId);
        $this->renderBranchSwitcher($branch, $branches, $range);
        $this->renderPeriodFilter($branchId, $range);

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: 1: branch name, 2: from date, 3: to date, 4: timezone. */
                    __('%1$s — %2$s to %3$s (%4$s). All amounts are completed booking value.', 'autowash-manager'),
                    $branch->name(),
                    $range->fromLabel,
                    $range->toLabel,
                    (string) $branch->timezone()
                )
            )
        );

        if (0 === $status->total()) {
            printf(
                '<div class="notice notice-info inline"><p>%s</p></div>',
                esc_html__('No bookings in this period.', 'autowash-manager')
            );
        }

        $this->renderSummaryCards($revenue, $status);
        $this->renderStatusBreakdown($status);
        $this->renderSeries(__('Revenue by day', 'autowash-manager'), $byDay);
        $this->renderSeries(__('Revenue by month', 'autowash-manager'), $byMonth);
        $this->renderTopServices($topServices);
        $this->renderTopCustomers($topCustomers);

        echo '</div>';
    }

    /**
     * Shown when the installation has no branches at all.
     */
    public function renderNoBranches(): void
    {
        echo '<div class="wrap">';

        printf('<h1 class="wp-heading-inline">%s</h1>', esc_html__('Reports', 'autowash-manager'));

        echo '<hr class="wp-header-end">';

        printf(
            '<div class="notice notice-warning inline"><p>%s</p>'
            . '<p><a href="%s" class="button button-primary">%s</a></p></div>',
            esc_html__('Add a branch before viewing reports.', 'autowash-manager'),
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new')),
            esc_html__('Add Branch', 'autowash-manager')
        );

        echo '</div>';
    }

    // -----------------------------------------------------------------------
    // Sections
    // -----------------------------------------------------------------------

    private function renderSummaryCards(RevenueTotals $revenue, StatusCounts $status): void
    {
        $cards = [
            __('Completed booking value', 'autowash-manager') => $this->money($revenue->completedRevenue),
            __('Completed bookings', 'autowash-manager')      => (string) $revenue->completedCount,
            __('Average booking value', 'autowash-manager')   => $this->money($revenue->averageValue),
            __('Bookings in period', 'autowash-manager')      => (string) $status->total(),
        ];

        echo '<div class="awm-cards" style="display:flex;flex-wrap:wrap;gap:12px;margin:12px 0">';

        foreach ($cards as $label => $value) {
            printf(
                '<div class="card" style="flex:1;min-width:160px;text-align:center;padding:12px">'
                . '<div style="font-size:1.6em;font-weight:600">%s</div>'
                . '<div class="description">%s</div></div>',
                esc_html($value),
                esc_html((string) $label)
            );
        }

        echo '</div>';
    }

    private function renderStatusBreakdown(StatusCounts $status): void
    {
        $rows = [
            [BookingStatus::Completed, $status->completed],
            [BookingStatus::Scheduled, $status->scheduled],
            [BookingStatus::InProgress, $status->inProgress],
            [BookingStatus::Cancelled, $status->cancelled],
            [BookingStatus::NoShow, $status->noShow],
        ];

        printf('<h2>%s</h2>', esc_html__('Bookings by status', 'autowash-manager'));

        echo '<table class="wp-list-table widefat fixed striped" style="max-width:480px">';
        printf(
            '<thead><tr><th scope="col">%s</th><th scope="col">%s</th></tr></thead><tbody>',
            esc_html__('Status', 'autowash-manager'),
            esc_html__('Bookings', 'autowash-manager')
        );

        foreach ($rows as [$case, $count]) {
            printf(
                '<tr><td>%s</td><td>%s</td></tr>',
                esc_html($this->statusLabel($case)),
                esc_html((string) $count)
            );
        }

        printf(
            '<tr><td><strong>%s</strong></td><td><strong>%s</strong></td></tr>',
            esc_html__('Total', 'autowash-manager'),
            esc_html((string) $status->total())
        );

        echo '</tbody></table>';
    }

    /**
     * @param list<PeriodRevenue> $points
     */
    private function renderSeries(string $heading, array $points): void
    {
        printf('<h2>%s</h2>', esc_html($heading));

        if ([] === $points) {
            printf(
                '<p class="description">%s</p>',
                esc_html__('No completed bookings in this period.', 'autowash-manager')
            );

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped" style="max-width:640px"><thead><tr>';

        foreach (
            [
                __('Period (UTC)', 'autowash-manager'),
                __('Completed', 'autowash-manager'),
                __('Value', 'autowash-manager'),
            ] as $label
        ) {
            printf('<th scope="col">%s</th>', esc_html($label));
        }

        echo '</tr></thead><tbody>';

        foreach ($points as $point) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html($point->bucket),
                esc_html((string) $point->completedCount),
                esc_html($this->money($point->revenue))
            );
        }

        echo '</tbody></table>';
    }

    /**
     * @param list<ServiceRevenue> $services
     */
    private function renderTopServices(array $services): void
    {
        printf('<h2>%s</h2>', esc_html__('Top services', 'autowash-manager'));

        if ([] === $services) {
            printf(
                '<p class="description">%s</p>',
                esc_html__('No completed services in this period.', 'autowash-manager')
            );

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';

        foreach (
            [
                __('Service', 'autowash-manager'),
                __('Bookings', 'autowash-manager'),
                __('Units', 'autowash-manager'),
                __('Value', 'autowash-manager'),
            ] as $label
        ) {
            printf('<th scope="col">%s</th>', esc_html($label));
        }

        echo '</tr></thead><tbody>';

        foreach ($services as $service) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html($service->name),
                esc_html((string) $service->bookings),
                esc_html((string) $service->quantity),
                esc_html($this->money($service->revenue))
            );
        }

        echo '</tbody></table>';
    }

    /**
     * @param list<array{customer: \AutoWashManager\Domain\Reporting\CustomerRevenue, name: string}> $customers
     */
    private function renderTopCustomers(array $customers): void
    {
        printf('<h2>%s</h2>', esc_html__('Top customers', 'autowash-manager'));

        if ([] === $customers) {
            printf(
                '<p class="description">%s</p>',
                esc_html__('No completed bookings in this period.', 'autowash-manager')
            );

            return;
        }

        echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';

        foreach (
            [
                __('Customer', 'autowash-manager'),
                __('Completed bookings', 'autowash-manager'),
                __('Value', 'autowash-manager'),
            ] as $label
        ) {
            printf('<th scope="col">%s</th>', esc_html($label));
        }

        echo '</tr></thead><tbody>';

        foreach ($customers as $row) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html($row['name']),
                esc_html((string) $row['customer']->bookings),
                esc_html($this->money($row['customer']->revenue))
            );
        }

        echo '</tbody></table>';
    }

    // -----------------------------------------------------------------------
    // Controls
    // -----------------------------------------------------------------------

    private function renderQuickLinks(int $branchId): void
    {
        printf(
            '<p><a href="%s" class="button">%s</a> <a href="%s" class="button">%s</a></p>',
            esc_url(admin_url(sprintf('admin.php?page=%s&branch=%d', DashboardScreen::SLUG, $branchId))),
            esc_html__('Dashboard', 'autowash-manager'),
            esc_url(admin_url(sprintf('admin.php?page=%s&branch=%d', BookingScreen::SLUG, $branchId))),
            esc_html__('Bookings', 'autowash-manager')
        );
    }

    /**
     * The preset buttons and the custom-range form.
     */
    private function renderPeriodFilter(int $branchId, ReportRange $range): void
    {
        $presets = [
            ReportRange::TODAY => __('Today', 'autowash-manager'),
            ReportRange::WEEK  => __('This week', 'autowash-manager'),
            ReportRange::MONTH => __('This month', 'autowash-manager'),
        ];

        echo '<p>';

        foreach ($presets as $key => $label) {
            printf(
                '<a href="%s" class="button %s">%s</a> ',
                esc_url(
                    admin_url(sprintf('admin.php?page=%s&branch=%d&range=%s', ReportsScreen::SLUG, $branchId, $key))
                ),
                $range->preset === $key ? 'button-primary' : '',
                esc_html((string) $label)
            );
        }

        echo '</p>';

        echo '<form method="get" action="" class="alignleft actions" style="margin:0 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(ReportsScreen::SLUG));
        printf('<input type="hidden" name="branch" value="%s">', esc_attr((string) $branchId));
        printf('<input type="hidden" name="range" value="%s">', esc_attr(ReportRange::CUSTOM));

        printf(
            '<label class="screen-reader-text" for="awm-report-from">%s</label>'
            . '<input type="date" id="awm-report-from" name="from" value="%s"> ',
            esc_html__('From date', 'autowash-manager'),
            esc_attr($range->fromLabel)
        );

        printf(
            '<label class="screen-reader-text" for="awm-report-to">%s</label>'
            . '<input type="date" id="awm-report-to" name="to" value="%s"> ',
            esc_html__('To date', 'autowash-manager'),
            esc_attr($range->toLabel)
        );

        submit_button(__('Apply', 'autowash-manager'), 'secondary', 'submit', false);

        echo '</form><br class="clear">';
    }

    /**
     * @param list<Branch> $branches
     */
    private function renderBranchSwitcher(Branch $current, array $branches, ReportRange $range): void
    {
        if (count($branches) < 2) {
            return;
        }

        echo '<form method="get" action="" class="alignright" style="margin:6px 0 12px">';

        printf('<input type="hidden" name="page" value="%s">', esc_attr(ReportsScreen::SLUG));
        // Carry the chosen period across a branch switch.
        printf('<input type="hidden" name="range" value="%s">', esc_attr($range->preset));
        printf('<input type="hidden" name="from" value="%s">', esc_attr($range->fromLabel));
        printf('<input type="hidden" name="to" value="%s">', esc_attr($range->toLabel));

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

    private function money(Money $money): string
    {
        return $money->currency->code . ' ' . $money->toDecimalString();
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
