<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Reports;

use AutoWashManager\Admin\Reports\View\ReportsView;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Reports\ReportService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The reports screen: a branch's operational figures over a chosen period.
 *
 * READ-ONLY, and the money screen. It is gated on VIEW_REPORTS — the capability
 * managers and administrators hold and front-desk staff deliberately do not, the
 * first screen in the plugin behind that grant. It writes nothing: no controller,
 * no admin-post action, no nonce. Its only outgoing links are navigation.
 *
 * IT DELEGATES EVERY FIGURE. ReportService (over the reporting read layer) does
 * all the counting and summing in SQL; this screen resolves the branch, turns the
 * request into a UTC range through ReportRange, asks ReportService, resolves the
 * customer ids in the top-customers rows into names, and hands it all to the view.
 * It performs no calculation that belongs to the reporting layer.
 *
 * THE TIMEZONE BOUNDARY IS CROSSED ONCE, in ReportRange: the operator's preset or
 * local dates become a UTC range there, and everything below stays UTC.
 *
 * BRANCH-SCOPED like every other screen, and necessarily so — money is per-branch
 * and cannot be aggregated across currencies, so there is no all-branches view.
 */
final class ReportsScreen
{
    public const SLUG = 'autowash-reports';

    /**
     * How many customers the name map covers. The top-customers list is short
     * (capped by ReportService), and its members are drawn from this branch's
     * roster, so one capped read names them all.
     */
    private const NAME_LOOKUP = 200;

    public function __construct(
        private readonly ReportService $reports,
        private readonly BranchService $branches,
        private readonly CustomerService $customers,
        private readonly ReportsView $view,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::VIEW_REPORTS)) {
            wp_die(
                esc_html__('You do not have permission to view reports.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        $branch = $this->currentBranch();

        if (null === $branch) {
            $this->view->renderNoBranches();

            return;
        }

        $range = ReportRange::fromRequest(
            $branch->timezone(),
            $this->requestedPreset(),
            $this->requestedDate('from'),
            $this->requestedDate('to'),
            new DateTimeImmutable('now', new DateTimeZone('UTC'))
        );

        $this->view->render(
            $branch,
            $range,
            $this->branchOptions(),
            $this->reports->revenueSummary($branch, $range->range),
            $this->reports->statusBreakdown($branch, $range->range),
            $this->reports->revenueByDay($branch, $range->range),
            $this->reports->revenueByMonth($branch, $range->range),
            $this->reports->topServices($branch, $range->range),
            $this->customerRows($branch, $range),
        );
    }

    /**
     * The top-customers rows paired with resolved display names.
     *
     * ReportService returns customer ids and figures; a name lives on the customer
     * record, so the ids are resolved here with one capped read — a Presentation
     * concern, never a per-row lookup and never a join in the reporting query.
     *
     * @return list<array{customer: \AutoWashManager\Domain\Reporting\CustomerRevenue, name: string}>
     */
    private function customerRows(Branch $branch, ReportRange $range): array
    {
        $names = $this->customerNames($branch->requireId());

        $rows = [];

        foreach ($this->reports->topCustomers($branch, $range->range) as $customer) {
            $id = $customer->customerId;

            $rows[] = [
                'customer' => $customer,
                'name'     => $names[$id] ?? sprintf(
                    /* translators: %d: customer identifier. */
                    __('Customer #%d', 'autowash-manager'),
                    $id
                ),
            ];
        }

        return $rows;
    }

    /**
     * The branch this report is about.
     */
    private function currentBranch(): ?Branch
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $raw = isset($_GET['branch']) ? (int) $_GET['branch'] : 0;

        if ($raw > 0) {
            try {
                return $this->branches->get(BranchId::fromInt($raw));
            } catch (BranchNotFoundException | InvalidValueException) {
                // A stale bookmark or an edited URL. Fall through to the default.
                $raw = 0;
            }
        }

        return $this->branches->defaultBranch();
    }

    /**
     * @return list<Branch>
     */
    private function branchOptions(): array
    {
        return $this->branches->list(Pagination::of(100))->items;
    }

    /**
     * @return array<int, string>
     */
    private function customerNames(BranchId $branchId): array
    {
        $names = [];

        foreach ($this->customers->list($branchId, Pagination::of(self::NAME_LOOKUP))->items as $customer) {
            $names[$customer->requireId()->toInt()] = $customer->name()->displayName();
        }

        return $names;
    }

    private function requestedPreset(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return isset($_GET['range']) ? sanitize_key(wp_unslash((string) $_GET['range'])) : ReportRange::MONTH;
    }

    /**
     * A `Y-m-d` request value, or null. ReportRange validates it strictly; this
     * only pulls it out of the request.
     */
    private function requestedDate(string $key): ?string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
            return null;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $value = trim(sanitize_text_field(wp_unslash($_GET[$key])));

        return '' === $value ? null : $value;
    }
}
