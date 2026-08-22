<?php

declare(strict_types=1);

namespace AutoWashManager\Infrastructure\Persistence\Review;

use AutoWashManager\Domain\Booking\BookingId;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Review\Rating;
use AutoWashManager\Domain\Review\Review;
use AutoWashManager\Domain\Review\ReviewId;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Translates between a Review entity and its database row.
 *
 * The rating is a plain integer column; the booking id and comment are both
 * nullable. reconstitute() re-runs no validation — a stored row was validated on
 * the way in, and the Rating clamps rather than throws so a historical review
 * always loads. wpdb returns every column as a string; timestamps are
 * 'Y-m-d H:i:s' and always read back as UTC.
 */
final class ReviewMapper
{
    public const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    public function toEntity(array $row): Review
    {
        return Review::reconstitute(
            id: ReviewId::fromScalar($this->requireScalar($row, 'id')),
            branchId: BranchId::fromScalar($this->requireScalar($row, 'branch_id')),
            customerId: CustomerId::fromScalar($this->requireScalar($row, 'customer_id')),
            bookingId: BookingId::fromNullable($this->nullableInt($row['booking_id'] ?? null)),
            rating: Rating::reconstitute((int) ($row['rating'] ?? 0)),
            comment: $this->nullableString($row['comment'] ?? null),
            createdAt: $this->toDateTime($row['created_at'] ?? null),
            updatedAt: $this->toDateTime($row['updated_at'] ?? null),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toRow(Review $review): array
    {
        return [
            'branch_id'   => $review->branchId()->toInt(),
            'customer_id' => $review->customerId()->toInt(),
            'booking_id'  => $review->bookingId()?->toInt(),
            'rating'      => $review->rating()->value,
            'comment'     => $review->comment(),
            'created_at'  => $review->createdAt()->format(self::DATETIME_FORMAT),
            'updated_at'  => $review->updatedAt()->format(self::DATETIME_FORMAT),
        ];
    }

    /**
     * @return list<string>
     */
    public function rowFormats(): array
    {
        return [
            '%d', // branch_id
            '%d', // customer_id
            '%d', // booking_id
            '%d', // rating
            '%s', // comment
            '%s', // created_at
            '%s', // updated_at
        ];
    }

    /**
     * The update payload omits created_at, which is set once and never moves.
     *
     * @return array<string, mixed>
     */
    public function toUpdateRow(Review $review): array
    {
        $row = $this->toRow($review);

        unset($row['created_at']);

        return $row;
    }

    /**
     * @return list<string>
     */
    public function updateFormats(): array
    {
        $formats = $this->rowFormats();

        array_splice($formats, -2, 1); // drop created_at

        return array_values($formats);
    }

    // -----------------------------------------------------------------------

    private function toDateTime(mixed $value): DateTimeImmutable
    {
        $raw = $this->nullableString($value);

        if (null === $raw || '0000-00-00 00:00:00' === $raw) {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }

        $parsed = DateTimeImmutable::createFromFormat(self::DATETIME_FORMAT, $raw, new DateTimeZone('UTC'));

        return false === $parsed ? new DateTimeImmutable('now', new DateTimeZone('UTC')) : $parsed;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @throws InvalidValueException
     */
    private function requireScalar(array $row, string $column): int|string
    {
        $value = $row[$column] ?? null;

        if (is_int($value) || is_string($value)) {
            return $value;
        }

        throw InvalidValueException::because(
            'Review row',
            sprintf('is missing the required column "%s"', $column)
        );
    }

    private function nullableInt(mixed $value): ?int
    {
        if (null === $value || '' === $value) {
            return null;
        }

        $int = (int) $value;

        return 0 === $int ? null : $int;
    }

    private function nullableString(mixed $value): ?string
    {
        if (null === $value) {
            return null;
        }

        $string = trim((string) $value);

        return '' === $string ? null : $string;
    }
}
