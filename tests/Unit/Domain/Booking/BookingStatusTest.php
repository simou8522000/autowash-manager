<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Domain\Booking;

use AutoWashManager\Domain\Booking\BookingStatus;
use PHPUnit\Framework\TestCase;

/**
 * The transition-legality table — the single source of truth the aggregate
 * consults before any status change.
 *
 * @covers \AutoWashManager\Domain\Booking\BookingStatus
 */
final class BookingStatusTest extends TestCase
{
    public function testTheBackingValuesAreStable(): void
    {
        // These reach the database and a public WordPress action; changing one
        // is a breaking change, so they are pinned here deliberately.
        $this->assertSame('scheduled', BookingStatus::Scheduled->value);
        $this->assertSame('in_progress', BookingStatus::InProgress->value);
        $this->assertSame('completed', BookingStatus::Completed->value);
        $this->assertSame('cancelled', BookingStatus::Cancelled->value);
        $this->assertSame('no_show', BookingStatus::NoShow->value);
    }

    public function testThereAreExactlyFiveStatuses(): void
    {
        $this->assertCount(5, BookingStatus::cases());
    }

    public function testScheduledMayStartCancelOrBecomeANoShow(): void
    {
        $this->assertSame(
            [BookingStatus::InProgress, BookingStatus::Cancelled, BookingStatus::NoShow],
            BookingStatus::Scheduled->allowedTransitions()
        );
    }

    public function testInProgressMayCompleteOrCancel(): void
    {
        $this->assertSame(
            [BookingStatus::Completed, BookingStatus::Cancelled],
            BookingStatus::InProgress->allowedTransitions()
        );
    }

    /**
     * @dataProvider terminalStatuses
     */
    public function testTerminalStatusesAllowNoTransition(BookingStatus $status): void
    {
        $this->assertSame([], $status->allowedTransitions());
        $this->assertTrue($status->isTerminal());
    }

    /**
     * @dataProvider nonTerminalStatuses
     */
    public function testNonTerminalStatusesAreNotTerminal(BookingStatus $status): void
    {
        $this->assertFalse($status->isTerminal());
        $this->assertNotSame([], $status->allowedTransitions());
    }

    /**
     * @dataProvider legalTransitions
     */
    public function testLegalTransitionsAreAllowed(BookingStatus $from, BookingStatus $to): void
    {
        $this->assertTrue($from->canTransitionTo($to));
    }

    public function testEveryTransitionNotInTheTableIsRefused(): void
    {
        foreach (BookingStatus::cases() as $from) {
            foreach (BookingStatus::cases() as $to) {
                $expected = in_array($to, $from->allowedTransitions(), true);

                $this->assertSame(
                    $expected,
                    $from->canTransitionTo($to),
                    sprintf('%s -> %s', $from->value, $to->value)
                );
            }
        }
    }

    public function testAStatusCannotTransitionToItself(): void
    {
        foreach (BookingStatus::cases() as $status) {
            $this->assertFalse(
                $status->canTransitionTo($status),
                sprintf('%s must not transition to itself.', $status->value)
            );
        }
    }

    /**
     * @return iterable<string, array{BookingStatus}>
     */
    public static function terminalStatuses(): iterable
    {
        yield 'completed' => [BookingStatus::Completed];
        yield 'cancelled' => [BookingStatus::Cancelled];
        yield 'no show'   => [BookingStatus::NoShow];
    }

    /**
     * @return iterable<string, array{BookingStatus}>
     */
    public static function nonTerminalStatuses(): iterable
    {
        yield 'scheduled'   => [BookingStatus::Scheduled];
        yield 'in progress' => [BookingStatus::InProgress];
    }

    /**
     * @return iterable<string, array{BookingStatus, BookingStatus}>
     */
    public static function legalTransitions(): iterable
    {
        yield 'scheduled -> in progress' => [BookingStatus::Scheduled, BookingStatus::InProgress];
        yield 'scheduled -> cancelled'   => [BookingStatus::Scheduled, BookingStatus::Cancelled];
        yield 'scheduled -> no show'     => [BookingStatus::Scheduled, BookingStatus::NoShow];
        yield 'in progress -> completed' => [BookingStatus::InProgress, BookingStatus::Completed];
        yield 'in progress -> cancelled' => [BookingStatus::InProgress, BookingStatus::Cancelled];
    }
}
