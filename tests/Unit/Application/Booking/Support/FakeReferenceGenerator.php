<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking\Support;

use AutoWashManager\Domain\Booking\BookingReference;
use AutoWashManager\Domain\Booking\BookingReferenceGeneratorInterface;
use AutoWashManager\Domain\Branch\BranchId;

/**
 * A predictable reference generator.
 *
 * The real implementation belongs to Infrastructure and owns both the format and
 * the uniqueness probe. The service must not care about either, so this fake
 * hands back a counted reference and records which branch it was asked about —
 * the one interaction the service is actually responsible for.
 */
final class FakeReferenceGenerator implements BookingReferenceGeneratorInterface
{
    public int $calls = 0;

    /** @var list<int> */
    public array $branchesAsked = [];

    public function __construct(
        private readonly string $prefix = 'BK-',
    ) {
    }

    public function generate(BranchId $branchId): BookingReference
    {
        ++$this->calls;
        $this->branchesAsked[] = $branchId->toInt();

        return BookingReference::fromString(sprintf('%s%06d', $this->prefix, $this->calls));
    }
}
