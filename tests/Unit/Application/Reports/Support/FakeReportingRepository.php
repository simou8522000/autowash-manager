<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Reports\Support;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Reporting\ReportingRepositoryInterface;
use AutoWashManager\Domain\Reporting\ReportPeriod;
use AutoWashManager\Domain\Reporting\RevenueTotals;
use AutoWashManager\Domain\Reporting\StatusCounts;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\DateRange;
use AutoWashManager\Domain\Shared\Money;

/**
 * Records the arguments the reporting repository is called with, so a unit test
 * can prove ReportService converts a branch's timezone and currency into exactly
 * the range, currency and period the repository receives — without a database.
 *
 * The returned values are canned; the interesting assertions are on what went IN,
 * because ReportService's whole job is that translation.
 */
final class FakeReportingRepository implements ReportingRepositoryInterface
{
    public ?BranchId $lastBranchId = null;

    public ?DateRange $lastRange = null;

    public ?Currency $lastCurrency = null;

    public ?ReportPeriod $lastPeriod = null;

    public ?int $lastLimit = null;

    public function completedRevenue(BranchId $branchId, DateRange $range, Currency $currency): RevenueTotals
    {
        $this->record($branchId, $range, $currency);

        return new RevenueTotals(3, Money::fromMinorUnits(9000, $currency), Money::fromMinorUnits(3000, $currency));
    }

    public function countsByStatus(BranchId $branchId, DateRange $range): StatusCounts
    {
        $this->lastBranchId = $branchId;
        $this->lastRange    = $range;

        return new StatusCounts(1, 2, 3, 4, 5);
    }

    public function completedRevenueByPeriod(
        BranchId $branchId,
        DateRange $range,
        Currency $currency,
        ReportPeriod $period,
    ): array {
        $this->record($branchId, $range, $currency);
        $this->lastPeriod = $period;

        return [];
    }

    public function topServices(BranchId $branchId, DateRange $range, Currency $currency, int $limit): array
    {
        $this->record($branchId, $range, $currency);
        $this->lastLimit = $limit;

        return [];
    }

    public function topCustomers(BranchId $branchId, DateRange $range, Currency $currency, int $limit): array
    {
        $this->record($branchId, $range, $currency);
        $this->lastLimit = $limit;

        return [];
    }

    /**
     * @param list<int> $customerIds
     */
    public array $lastCustomerIds = [];

    public function customerLifetimeStats(BranchId $branchId, array $customerIds, Currency $currency): array
    {
        $this->lastBranchId    = $branchId;
        $this->lastCurrency    = $currency;
        $this->lastCustomerIds = $customerIds;

        return [];
    }

    public int $returningRate = 42;

    public function returningCustomerRate(BranchId $branchId): int
    {
        $this->lastBranchId = $branchId;

        return $this->returningRate;
    }

    private function record(BranchId $branchId, DateRange $range, Currency $currency): void
    {
        $this->lastBranchId = $branchId;
        $this->lastRange    = $range;
        $this->lastCurrency = $currency;
    }
}
