<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Coupon\Command;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Coupon\Discount;
use DateTimeImmutable;

/**
 * The intent to create a coupon at a branch.
 *
 * The discount arrives already built and validated as a Discount value object.
 * The code stays a plain string because normalisation (upper-casing) is the
 * aggregate's business and the uniqueness rule must match the normalised form.
 */
final readonly class CreateCoupon
{
    public function __construct(
        public BranchId $branchId,
        public string $code,
        public Discount $discount,
        public ?DateTimeImmutable $startsAt = null,
        public ?DateTimeImmutable $endsAt = null,
    ) {
    }
}
