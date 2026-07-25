<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Shared;

use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\ServiceCatalog\Service;
use AutoWashManager\Domain\Shared\ComparableName;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Money;
use AutoWashManager\Domain\WashBay\WashBay;
use PHPUnit\Framework\TestCase;

/**
 * Every aggregate whose uniqueness rule is name-based reports its canonical form
 * through the one shared rule.
 *
 * WHY THIS IS ASSERTED ONCE, NOT PER MODULE. The defect being fixed was
 * divergence: Vehicle canonicalised, Service and WashBay did not, and each
 * module's own suite was satisfied with whatever that module did. Asserting the
 * shared semantics from outside both modules is the only arrangement in which a
 * third module quietly comparing raw names would be visible.
 *
 * @covers \AutoWashManager\Domain\ServiceCatalog\Service
 * @covers \AutoWashManager\Domain\WashBay\WashBay
 */
final class ComparableNameAdoptionTest extends TestCase
{
    /**
     * @return array<string, array{callable(string): object}>
     */
    public static function nameBearingAggregates(): array
    {
        return [
            'Service' => [static fn (string $name): object => Service::create(
                branchId: BranchId::fromInt(1),
                name: $name,
                price: Money::fromMinorUnits(5000, Currency::fromCode('SAR')),
                durationMinutes: 30,
            )],
            'WashBay' => [static fn (string $name): object => WashBay::create(
                branchId: BranchId::fromInt(1),
                name: $name,
            )],
        ];
    }

    /**
     * @dataProvider nameBearingAggregates
     */
    public function testTheComparableFormUsesTheSharedRule(callable $build): void
    {
        $aggregate = $build('Exterior Wash');

        $this->assertSame(
            ComparableName::from('Exterior Wash')->value(),
            $aggregate->comparableName()
        );
    }

    /**
     * @dataProvider nameBearingAggregates
     */
    public function testNamesDifferingOnlyByCaseShareAComparableForm(callable $build): void
    {
        // The behaviour the whole change exists to make true — and to make true
        // identically on SQLite and MySQL.
        $this->assertSame(
            $build('Exterior Wash')->comparableName(),
            $build('EXTERIOR WASH')->comparableName()
        );
    }

    /**
     * @dataProvider nameBearingAggregates
     */
    public function testTheDisplayNameIsUnchangedByAnyOfThis(callable $build): void
    {
        // The operator still sees what they typed. Only matching changed.
        $this->assertSame('Exterior Wash', $build('Exterior Wash')->name());
        $this->assertSame('EXTERIOR WASH', $build('EXTERIOR WASH')->name());
    }

    /**
     * @dataProvider nameBearingAggregates
     */
    public function testTheComparableFormFollowsARename(callable $build): void
    {
        // Derived, never stored on the aggregate, so it cannot drift from the
        // name it describes.
        $aggregate = $build('Exterior Wash');
        $aggregate->rename('Interior Clean');

        $this->assertSame(
            ComparableName::from('Interior Clean')->value(),
            $aggregate->comparableName()
        );
    }

    /**
     * @dataProvider nameBearingAggregates
     */
    public function testDistinctNamesKeepDistinctComparableForms(callable $build): void
    {
        $this->assertNotSame(
            $build('Exterior Wash')->comparableName(),
            $build('Interior Clean')->comparableName()
        );
    }
}
