<?php

declare(strict_types=1);

namespace AutoWashManager\Rest;

use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * Resolves the branch a REST call operates on.
 *
 * Mirrors the admin screens' rule (see BookingScreen::currentBranch): an
 * explicit `?branch=` wins when it names a real branch, otherwise the default
 * branch is used. Every read endpoint is branch-scoped, exactly as the wp-admin
 * screens are, so the same data-isolation guarantees hold over REST.
 */
final class BranchContext
{
    public function __construct(
        private readonly BranchService $branches,
    ) {
    }

    /**
     * @param int $requested The `branch` request parameter (0 when absent).
     */
    public function resolve(int $requested): ?Branch
    {
        if ($requested > 0) {
            try {
                return $this->branches->get(BranchId::fromInt($requested));
            } catch (BranchNotFoundException | InvalidValueException) {
                // A stale bookmark or edited URL — fall through to the default.
            }
        }

        return $this->branches->defaultBranch();
    }
}
