<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Seed;

use AutoWashManager\Core\Config\Config;
use AutoWashManager\Core\Lifecycle\InstallationSeederInterface;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Branch\BranchRepositoryInterface;
use AutoWashManager\Domain\Branch\Slug;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Timezone;
use Throwable;

/**
 * Creates the default branch on activation.
 *
 * Every customer, vehicle and booking carries a branch (ADR-008), so an
 * installation without one cannot record anything. This seeder is what makes
 * the branch concept invisible to a single-location operator: a branch exists
 * from the first moment, they never create it, and the branch UI stays hidden
 * until a second one appears.
 *
 * IDEMPOTENT. Runs on every activation, including reactivation after a
 * troubleshooting cycle, and does nothing when a default already exists.
 *
 * NEVER THROWS. A seeding failure is logged and swallowed. A plugin that
 * refuses to activate cannot be repaired through the admin screens, which
 * leaves a non-technical operator with no route forward at all.
 *
 * DEFAULTS ARE TAKEN FROM WORDPRESS. The site's own timezone and blog name are
 * the best available guesses, and both are things the operator has already set
 * deliberately. Falling back to UTC and a generic name only when they are
 * unusable.
 */
final class DefaultBranchSeeder implements InstallationSeederInterface
{
    private const FALLBACK_NAME     = 'Main Branch';
    private const FALLBACK_SLUG     = 'main';
    private const FALLBACK_CURRENCY = 'USD';

    public function __construct(
        private readonly BranchRepositoryInterface $branches,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function seed(): void
    {
        try {
            $this->seedDefaultBranch();
        } catch (Throwable $e) {
            // Deliberately contained — see the class docblock.
            $this->logger->error(
                'Default branch seeding failed. The plugin is active but has no branch.',
                ['exception' => $e::class, 'message' => $e->getMessage()]
            );
        }
    }

    private function seedDefaultBranch(): void
    {
        if (null !== $this->branches->findDefault()) {
            $this->logger->debug('Default branch already exists; seeding skipped.');

            return;
        }

        $branch = Branch::create(
            slug: $this->resolveSlug(),
            name: $this->resolveName(),
            timezone: $this->resolveTimezone(),
            currency: $this->resolveCurrency(),
            isDefault: true,
        );

        $this->branches->save($branch);

        // Recorded so later code can resolve the implicit branch without a query.
        $this->config->set('default_branch_id', $branch->requireId()->toInt());

        $this->logger->info(
            'Default branch created.',
            [
                'branch_id' => $branch->requireId()->toInt(),
                'slug'      => $branch->slug()->value,
                'timezone'  => $branch->timezone()->identifier,
                'currency'  => $branch->currency()->code,
            ]
        );
    }

    /**
     * Derives a slug from the site name, falling back to a fixed one.
     *
     * Collisions are resolved with a numeric suffix rather than by failing:
     * activation must not stop because a branch named "main" happens to exist.
     */
    private function resolveSlug(): Slug
    {
        try {
            $candidate = Slug::fromName($this->siteName());
        } catch (Throwable) {
            // A non-Latin site name yields no usable slug; that is expected.
            $candidate = Slug::fromString(self::FALLBACK_SLUG);
        }

        if (!$this->branches->slugExists($candidate)) {
            return $candidate;
        }

        for ($suffix = 2; $suffix <= 50; ++$suffix) {
            $next = $candidate->withSuffix($suffix);

            if (!$this->branches->slugExists($next)) {
                return $next;
            }
        }

        // Effectively unreachable; a unique-enough last resort rather than a throw.
        return Slug::fromString(self::FALLBACK_SLUG . '-' . time());
    }

    private function resolveName(): string
    {
        $name = trim($this->siteName());

        return '' === $name ? self::FALLBACK_NAME : $name;
    }

    /**
     * Uses the site's configured timezone when it is a real IANA identifier.
     *
     * WordPress permits a fixed offset such as "+03:00" in this setting, which
     * cannot express daylight saving and is rejected by Timezone. In that case
     * UTC is the honest fallback: a wrong-but-stable zone is easier for an
     * operator to spot and correct than one that drifts twice a year.
     */
    private function resolveTimezone(): Timezone
    {
        $configured = function_exists('wp_timezone_string') ? wp_timezone_string() : '';

        try {
            return Timezone::fromString(is_string($configured) ? $configured : '');
        } catch (Throwable) {
            $this->logger->notice(
                'Site timezone is not a valid IANA identifier; defaulting the branch to UTC.',
                ['configured' => is_string($configured) ? $configured : '']
            );

            return Timezone::utc();
        }
    }

    private function resolveCurrency(): Currency
    {
        try {
            return Currency::fromCode($this->config->getString('currency', self::FALLBACK_CURRENCY));
        } catch (Throwable) {
            return Currency::fromCode(self::FALLBACK_CURRENCY);
        }
    }

    private function siteName(): string
    {
        if (!function_exists('get_bloginfo')) {
            return self::FALLBACK_NAME;
        }

        $name = get_bloginfo('name');

        return is_string($name) ? $name : self::FALLBACK_NAME;
    }
}
