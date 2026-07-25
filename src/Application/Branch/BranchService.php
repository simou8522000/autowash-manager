<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Branch;

use AutoWashManager\Application\Branch\Command\ActivateBranch;
use AutoWashManager\Application\Branch\Command\CreateBranch;
use AutoWashManager\Application\Branch\Command\DeactivateBranch;
use AutoWashManager\Application\Branch\Command\UpdateBranchDetails;
use AutoWashManager\Application\Branch\Exception\BranchValidationException;
use AutoWashManager\Core\Transaction\TransactionInterface;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\CurrencyChangeGuardInterface;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Shared\PaginatedResult;
use AutoWashManager\Domain\Shared\Pagination;

/**
 * Application service for branches.
 *
 * WHY THIS EXISTS NOW. Branch shipped with a Domain and an Infrastructure layer
 * and no Application layer — it predates the pattern. Nothing suffered while the
 * only caller was a seeder, but an admin screen calling a repository directly
 * would put orchestration in a controller and reach past every rule this layer
 * holds. The Presentation slice could not be built correctly without it.
 *
 * ORCHESTRATION ONLY. Every rule the aggregate can enforce with data it already
 * holds stays in the aggregate: the name is non-empty, the default branch cannot
 * be deactivated, the currency cannot be reinterpreted once financial records
 * exist, activation is idempotent. This service adds exactly the rules that need
 * something the aggregate cannot see.
 *
 * 1. SLUG UNIQUENESS. Two branches sharing a permanent identifier makes it
 *    ambiguous where it is most relied upon. It spans rows, so it lives here.
 *
 * 2. THE CURRENCY GUARD. The aggregate refuses the change, but it cannot ask the
 *    booking tables whether money already exists. The service supplies the
 *    guard; the aggregate makes the decision (ADR seam already in place).
 *
 * 3. TRANSACTION BOUNDARIES. Every write runs inside transactional(), so
 *    recorded events are buffered by the deferring dispatcher and released only
 *    after the commit (ADR-010). The service never dispatches an event itself.
 *
 * READ METHODS ARE DELIBERATE. list() and get() are thin, but a controller that
 * held a repository in order to read would also be able to write with it. One
 * collaborator, one direction.
 *
 * NO delete() (ADR-018), because there is none to expose: a branch is the parent
 * of every customer, vehicle and booking, and removing it would strand them.
 *
 * NO CLOCK IS INJECTED. No rule here depends on the current time, so the
 * aggregate stamps its own timestamps — the VehicleService pattern.
 *
 * Depends only on Domain contracts and a Core transaction contract; never on
 * Infrastructure or Database.
 */
final class BranchService
{
    public function __construct(
        private readonly BranchRepositoryInterface $branches,
        private readonly CurrencyChangeGuardInterface $currencyGuard,
        private readonly TransactionInterface $transactions,
    ) {
    }

    /**
     * Opens a branch.
     *
     * @throws BranchValidationException When the identifier is already taken.
     * @throws InvalidValueException     When the aggregate rejects a field.
     */
    public function create(CreateBranch $command): BranchId
    {
        // Derived from the name unless supplied: an operator names a location,
        // they do not think about URL identifiers.
        $slug = $command->slug ?? Slug::fromName($command->name);

        $this->assertSlugIsFree($slug);

        $branch = Branch::create(
            slug: $slug,
            name: $command->name,
            timezone: $command->timezone,
            currency: $command->currency,
        );

        $this->transactions->transactional(function () use ($branch): void {
            $this->branches->save($branch);
        });

        return $branch->requireId();
    }

    /**
     * Corrects a branch's details.
     *
     * The slug is not touched: it is permanent once anything references the
     * branch, and the aggregate offers no way to change it.
     *
     * @throws BranchNotFoundException
     * @throws InvalidValueException When the aggregate rejects a field, or
     *                               refuses a currency change.
     */
    public function updateDetails(UpdateBranchDetails $command): void
    {
        $branch = $this->branches->get($command->branchId);

        $branch->rename($command->name);
        $branch->changeTimezone($command->timezone);
        $branch->changeCurrency($command->currency, $this->currencyGuard);
        $branch->changePhone($command->phone);
        $branch->changeEmail($command->email);
        $branch->changeAddress($command->addressLines, $command->city, $command->countryCode);

        $this->persistIfChanged($branch);
    }

    /**
     * @throws BranchNotFoundException
     */
    public function activate(ActivateBranch $command): void
    {
        $branch = $this->branches->get($command->branchId);
        $branch->activate();

        $this->persistIfChanged($branch);
    }

    /**
     * @throws BranchNotFoundException
     * @throws InvalidValueException When this is the default branch.
     */
    public function deactivate(DeactivateBranch $command): void
    {
        $branch = $this->branches->get($command->branchId);
        $branch->deactivate();

        $this->persistIfChanged($branch);
    }

    // -----------------------------------------------------------------------
    // Reading
    // -----------------------------------------------------------------------

    /**
     * @return PaginatedResult<Branch>
     */
    public function list(Pagination $pagination): PaginatedResult
    {
        return $this->branches->findAll($pagination);
    }

    /**
     * @throws BranchNotFoundException
     */
    public function get(BranchId $id): Branch
    {
        return $this->branches->get($id);
    }

    /**
     * The branch a screen should show when the operator has not chosen one.
     *
     * Null only on an installation whose seed has not yet run. Branch-scoped
     * screens need somewhere to land, and landing on "the first row returned"
     * would silently change as branches are added.
     */
    public function defaultBranch(): ?Branch
    {
        return $this->branches->findDefault();
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * Saves inside a transaction, but only when the aggregate actually changed.
     *
     * Every mutator on Branch is a no-op when given its current value, recording
     * no event and leaving updatedAt alone. Writing in that case would burn a
     * round trip to store a byte-identical row, so the absence of a recorded
     * event is taken as proof there is nothing to persist. Same approach as
     * ServiceCatalogService, StaffService and WashBayService.
     */
    private function persistIfChanged(Branch $branch): void
    {
        if (!$branch->hasRecordedEvents()) {
            return;
        }

        $this->transactions->transactional(function () use ($branch): void {
            $this->branches->save($branch);
        });
    }

    /**
     * @throws BranchValidationException
     */
    private function assertSlugIsFree(Slug $slug, ?BranchId $excluding = null): void
    {
        if ($this->branches->slugExists($slug, $excluding)) {
            throw BranchValidationException::duplicateSlug($slug);
        }
    }
}
