<?php

declare(strict_types=1);

namespace AutoWashManager\Application\Branch\Exception;

use AutoWashManager\Domain\Branch\Slug;
use RuntimeException;

/**
 * Raised when a branch request violates a rule that spans more than one record.
 *
 * WHY THIS LIVES IN APPLICATION, NOT DOMAIN. The rule below needs something the
 * Branch aggregate cannot see: the other branches. A branch never reaches across
 * to another root, so the rule — and the exception reporting it — belong to the
 * orchestrator that does have that information.
 *
 * Rules the aggregate CAN enforce alone keep their own home in the Domain and
 * throw InvalidValueException: an empty name, an unusable timezone, and the
 * refusal to deactivate the default branch or to reinterpret a currency once
 * financial records exist. Those are invariants, not coordination.
 *
 * Mirrors ServiceValidationException, StaffValidationException,
 * WashBayValidationException and VehicleValidationException — one validation
 * exception per module, with a named factory per rule.
 */
final class BranchValidationException extends RuntimeException
{
    /**
     * Slugs identify a branch permanently and appear in URLs, so two branches
     * sharing one would make the identifier ambiguous exactly where it is relied
     * on. Unlike a service name, this rule is unconditional — an inactive branch
     * still holds its slug, because deactivating is not deleting and the branch
     * may trade again.
     */
    public static function duplicateSlug(Slug $slug): self
    {
        return new self(
            sprintf(
                'Another branch already uses the identifier "%s". Choose a different name, '
                . 'or set the identifier explicitly.',
                $slug->value
            )
        );
    }
}
