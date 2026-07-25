<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Dashboard;

use AutoWashManager\Admin\Dashboard\View\DashboardView;
use AutoWashManager\Application\Booking\BookingService;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Dashboard\DashboardService;
use AutoWashManager\Application\Vehicle\VehicleService;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * The dashboard: a branch's operational day at a glance.
 *
 * THE LANDING PAGE, AND READ-ONLY. It is the plugin's top-level menu entry, and
 * it writes nothing — there is no controller, no admin-post action, no nonce. Its
 * quick actions are links to the screens that own those writes.
 *
 * IT DELEGATES THE ASSEMBLY. DashboardService produces the summary from one load
 * of today's bookings plus five counts; this screen only resolves the branch it
 * is about, turns the customer and vehicle ids in the summary's booking lists
 * into names, and hands both to the view. Name resolution is the same capped-read
 * approach BookingScreen uses — a Presentation concern kept out of the service so
 * the service stays assertable with WordPress unloaded.
 *
 * BRANCH-SCOPED like every other screen: the summary is one branch's day, chosen
 * by the switcher, defaulting to the default branch.
 */
final class DashboardScreen
{
    public const SLUG = 'autowash-dashboard';

    /**
     * How many customers and vehicles the name maps cover. The dashboard's
     * booking lists are short — a handful of upcoming, in-progress and recent
     * rows — and their parties are drawn from the same branch these read from.
     */
    private const NAME_LOOKUP = 200;

    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly BranchService $branches,
        private readonly CustomerService $customers,
        private readonly VehicleService $vehicles,
        private readonly DashboardView $view,
    ) {
    }

    public function render(): void
    {
        if (!current_user_can(Capabilities::MANAGE_BOOKINGS)) {
            wp_die(
                esc_html__('You do not have permission to view the dashboard.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        $branch = $this->currentBranch();

        if (null === $branch) {
            $this->view->renderNoBranches();

            return;
        }

        $branchId = $branch->requireId();
        $summary  = $this->dashboard->summarise($branch);

        $this->view->render(
            $branch,
            $summary,
            $this->branchOptions(),
            $this->customerNames($branchId),
            $this->vehiclePlates($branchId)
        );
    }

    /**
     * The branch this dashboard is about.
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
     * Customer id => display name, so the booking lists can name their owners.
     *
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

    /**
     * Vehicle id => plate.
     *
     * @return array<int, string>
     */
    private function vehiclePlates(BranchId $branchId): array
    {
        $plates = [];

        foreach ($this->vehicles->list($branchId, Pagination::of(self::NAME_LOOKUP))->items as $vehicle) {
            $plates[$vehicle->requireId()->toInt()] = $vehicle->plate()->display();
        }

        return $plates;
    }
}
