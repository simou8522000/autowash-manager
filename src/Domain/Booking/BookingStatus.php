<?php

declare(strict_types=1);

namespace AutoWashManager\Domain\Booking;

/**
 * The lifecycle state of a booking, and the single source of truth for which
 * status transitions are legal.
 *
 * The state machine:
 *
 *   Scheduled  ──start()──────▶ InProgress
 *   Scheduled  ──cancel()─────▶ Cancelled
 *   Scheduled  ──markNoShow()─▶ NoShow
 *   InProgress ──complete()───▶ Completed
 *   InProgress ──cancel()─────▶ Cancelled     (work abandoned after it began)
 *
 * Completed, Cancelled and NoShow are terminal — no transition leaves them.
 *
 * reschedule() and replaceLines() are NOT status transitions: they leave the
 * status at Scheduled and are gated separately (only legal while Scheduled). The
 * aggregate owns that gate; this enum owns only status-to-status legality.
 *
 * No Deleted case (consistent with ADR-018): a booking that did not happen is
 * Cancelled or NoShow, and its history survives. There is no hard delete.
 */
enum BookingStatus: string
{
    case Scheduled  = 'scheduled';
    case InProgress = 'in_progress';
    case Completed  = 'completed';
    case Cancelled  = 'cancelled';
    case NoShow     = 'no_show';

    /**
     * The statuses this status may legally transition to.
     *
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Scheduled  => [self::InProgress, self::Cancelled, self::NoShow],
            self::InProgress => [self::Completed, self::Cancelled],
            self::Completed, self::Cancelled, self::NoShow => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * A terminal status has no legal transition out of it.
     */
    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }
}
