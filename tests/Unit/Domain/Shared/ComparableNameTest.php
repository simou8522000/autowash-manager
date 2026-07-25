<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Shared;

use AutoWashManager\Domain\Shared\ComparableName;
use PHPUnit\Framework\TestCase;

/**
 * The rule that decides whether two business names are "the same".
 *
 * WHY THIS TEST MATTERS MOST. Until this class existed the rule was not code —
 * it was a column collation, so there was nothing to test and no way to state
 * what the product does. Every assertion here is a semantic that previously had
 * no defined answer.
 *
 * @covers \AutoWashManager\Domain\Shared\ComparableName
 */
final class ComparableNameTest extends TestCase
{
    public function testCaseIsFolded(): void
    {
        // The rule the whole change exists for: "Bay 1" and "bay 1" are one bay.
        $this->assertSame(
            ComparableName::from('Bay 1')->value(),
            ComparableName::from('bay 1')->value()
        );
    }

    public function testMixedAndUpperCaseAllAgree(): void
    {
        $this->assertSame('exterior wash', ComparableName::from('EXTERIOR WASH')->value());
        $this->assertSame('exterior wash', ComparableName::from('Exterior Wash')->value());
        $this->assertSame('exterior wash', ComparableName::from('eXtErIoR wAsH')->value());
    }

    public function testSurroundingWhitespaceIsIgnored(): void
    {
        $this->assertSame('bay 1', ComparableName::from('  Bay 1  ')->value());
    }

    public function testInnerWhitespaceIsCollapsed(): void
    {
        // Two spaces between words is a typo, not a different bay.
        $this->assertSame('bay 1', ComparableName::from("Bay \n\t  1")->value());
    }

    public function testAccentsAreSignificant(): void
    {
        // Deliberate and documented: folding diacritics correctly is
        // language-specific, and this product stores Arabic names where naive
        // folding changes meaning. A narrow rule that is exact beats a broad one
        // that is wrong — and it is now the SAME answer on every engine, which
        // the collation-driven behaviour never was.
        $this->assertNotSame(
            ComparableName::from('café')->value(),
            ComparableName::from('cafe')->value()
        );
    }

    public function testNonLatinNamesAreFoldedNotMangled(): void
    {
        // Arabic is caseless, so folding must leave it byte-identical rather
        // than corrupting it.
        $this->assertSame('مغسلة ١', ComparableName::from('مغسلة ١')->value());
    }

    public function testTurkishDottedCapitalIsFoldedWithMultibyteRules(): void
    {
        // A single-byte strtolower() would leave this untouched and quietly
        // split one name into two.
        $this->assertSame('i̇stanbul', ComparableName::from('İstanbul')->value());
    }

    public function testDistinctNamesStayDistinct(): void
    {
        $this->assertNotSame(
            ComparableName::from('Bay 1')->value(),
            ComparableName::from('Bay 2')->value()
        );
    }

    public function testPunctuationIsSignificant(): void
    {
        // Unlike a plate, a service name is prose: "Wax & Polish" and
        // "Wax Polish" are two different offerings.
        $this->assertNotSame(
            ComparableName::from('Wax & Polish')->value(),
            ComparableName::from('Wax Polish')->value()
        );
    }

    public function testTheOperationIsIdempotent(): void
    {
        // Callers must not need to know whether a value has already been through
        // here — the repository canonicalises an argument the aggregate may have
        // canonicalised already.
        $once  = ComparableName::from('  Bay   1 ')->value();
        $twice = ComparableName::from($once)->value();

        $this->assertSame($once, $twice);
    }

    public function testAnEmptyNameYieldsAnEmptyValue(): void
    {
        // Emptiness is the aggregate's rule to reject, not this one's; this
        // class only answers "are these the same".
        $this->assertSame('', ComparableName::from('   ')->value());
    }
}
