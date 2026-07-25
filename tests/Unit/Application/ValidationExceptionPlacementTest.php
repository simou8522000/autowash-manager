<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application;

use AutoWashManager\Application\Booking\Exception\BookingValidationException;
use AutoWashManager\Application\ServiceCatalog\Exception\ServiceValidationException;
use AutoWashManager\Application\Staff\Exception\StaffValidationException;
use AutoWashManager\Application\Vehicle\Exception\VehicleValidationException;
use AutoWashManager\Application\WashBay\Exception\WashBayValidationException;
use AutoWashManager\Domain\Vehicle\PlateNumber;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * The project-wide rule: a cross-aggregate validation failure raised by an
 * Application Service is reported by an Application-layer exception.
 *
 * WHY THIS IS ASSERTED CENTRALLY. The rule was previously followed by four
 * modules and broken by one, and nothing said so — each module's own suite was
 * perfectly happy with whatever that module did. A convention that only exists
 * in the modules already obeying it is not a convention; it is a coincidence.
 *
 * WHAT THIS DOES NOT ASSERT. That every exception belongs in the Application
 * layer. Invariants the aggregate enforces alone stay in the Domain and are
 * verified separately below, because moving those would be the opposite mistake.
 *
 * @covers \AutoWashManager\Application\Vehicle\Exception\VehicleValidationException
 */
final class ValidationExceptionPlacementTest extends TestCase
{
    /**
     * Every module that has an Application Service exposing cross-aggregate
     * rules. Branch and Customer have no Application Service and are absent by
     * fact, not by omission.
     *
     * @return list<array{class-string}>
     */
    public static function validationExceptions(): array
    {
        return [
            [BookingValidationException::class],
            [ServiceValidationException::class],
            [StaffValidationException::class],
            [VehicleValidationException::class],
            [WashBayValidationException::class],
        ];
    }

    /**
     * @param class-string $exception
     *
     * @dataProvider validationExceptions
     */
    public function testEveryValidationExceptionLivesInTheApplicationLayer(string $exception): void
    {
        $this->assertStringStartsWith(
            'AutoWashManager\\Application\\',
            $exception,
            'A rule the Application Service enforces must be reported from the Application layer.'
        );
    }

    /**
     * @param class-string $exception
     *
     * @dataProvider validationExceptions
     */
    public function testEveryValidationExceptionFollowsTheSameShape(string $exception): void
    {
        $reflection = new ReflectionClass($exception);

        $this->assertTrue($reflection->isFinal());
        $this->assertTrue($reflection->isSubclassOf(RuntimeException::class));
        $this->assertStringEndsWith('ValidationException', $exception);
    }

    /**
     * @param class-string $exception
     *
     * @dataProvider validationExceptions
     */
    public function testEveryRuleIsRaisedThroughANamedFactory(string $exception): void
    {
        // Named factories are what keep the message next to the rule instead of
        // scattered across call sites.
        $reflection = new ReflectionClass($exception);

        $factories = array_filter(
            $reflection->getMethods(),
            static fn (\ReflectionMethod $m): bool => $m->isStatic() && $m->isPublic()
        );

        $this->assertNotSame([], $factories);
    }

    public function testTheVehicleRuleKeptItsExactMessage(): void
    {
        // The exception moved layer; the operator-facing text did not change.
        $message = VehicleValidationException::duplicateActivePlate(
            PlateNumber::fromString('ABC 1234')
        )->getMessage();

        $this->assertSame(
            'An active vehicle with the plate "ABC 1234" already exists at this branch. '
            . 'Deactivate the existing vehicle first, or correct the plate.',
            $message
        );
    }

    public function testTheOldDomainExceptionIsGone(): void
    {
        // Structural: leaving the class behind as an alias would preserve the
        // very ambiguity this change removes.
        $this->assertFalse(
            class_exists('AutoWashManager\\Domain\\Vehicle\\Exception\\DuplicateActivePlateException'),
            'The Domain copy must not survive alongside the Application one.'
        );
    }

    /**
     * @dataProvider domainInvariantExceptions
     *
     * @param class-string $exception
     */
    public function testAggregateInvariantExceptionsStayInTheDomain(string $exception): void
    {
        // The other half of the rule, and the easier one to get wrong in the
        // opposite direction: these are enforced by an aggregate using data it
        // already holds, so they are Domain concerns and must not be moved.
        $this->assertStringStartsWith('AutoWashManager\\Domain\\', $exception);
        $this->assertTrue(class_exists($exception));
    }

    /**
     * @return list<array{class-string}>
     */
    public static function domainInvariantExceptions(): array
    {
        return [
            ['AutoWashManager\\Domain\\Shared\\Exception\\InvalidValueException'],
            ['AutoWashManager\\Domain\\Booking\\Exception\\BookingTransitionException'],
            ['AutoWashManager\\Domain\\Vehicle\\Exception\\OwnershipTransferException'],
        ];
    }
}
