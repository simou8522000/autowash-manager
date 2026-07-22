<?php

declare(strict_types=1);

namespace AutoWash\Manager\Core\Lifecycle;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A recorded schema migration failure.
 *
 * Exists so that presentation code can report a failed migration without
 * importing anything from the Database layer. Before this type existed,
 * NoticeService read Migrator::FAILURE_OPTION directly — a Presentation to
 * Database dependency caught by bin/check-layers.php.
 *
 * Deliberately a plain immutable value carrying only what an operator-facing
 * message needs. It is not a DTO for the whole migration state.
 */
final readonly class SchemaFailure
{
    public function __construct(
        public string $message,
        public string $atVersion,
        public DateTimeImmutable $occurredAt,
    ) {
    }

    /**
     * Rebuilds a failure record from its stored option array.
     *
     * Returns null for anything malformed. Option values survive manual database
     * edits, import/export tools and partial writes, so the stored shape cannot
     * be trusted — and a corrupt record must not prevent the admin screen from
     * rendering.
     *
     * @param mixed $stored
     */
    public static function fromStored(mixed $stored): ?self
    {
        if (!is_array($stored) || !isset($stored['message'])) {
            return null;
        }

        $message = is_string($stored['message']) ? $stored['message'] : '';

        if ('' === $message) {
            return null;
        }

        $version = isset($stored['version']) && is_string($stored['version'])
            ? $stored['version']
            : '0.0.0';

        $timestamp = isset($stored['time']) && is_numeric($stored['time'])
            ? (int) $stored['time']
            : 0;

        return new self(
            $message,
            $version,
            (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC'))
        );
    }
}
