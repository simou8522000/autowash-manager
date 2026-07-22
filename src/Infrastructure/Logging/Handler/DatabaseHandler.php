<?php

declare(strict_types=1);

namespace AutoWash\Manager\Infrastructure\Logging\Handler;

use AutoWash\Manager\Database\Schema\Tables;
use AutoWash\Manager\Infrastructure\Logging\LogRecord;
use wpdb;

/**
 * Writes log records to the `autowash_logs` table.
 *
 * The default handler. A queryable log is what makes a support ticket
 * answerable in minutes rather than hours — an operator can be asked for a
 * filtered export rather than for shell access they do not have.
 *
 * Records are inserted outside any transaction. If a booking transaction rolls
 * back, the log entry explaining why must survive; rolling the diagnosis back
 * along with the failure would destroy exactly the evidence needed.
 */
final class DatabaseHandler implements HandlerInterface
{
    /**
     * Guards against recursion should the insert itself fail and be logged.
     */
    private bool $writing = false;

    public function __construct(
        private readonly wpdb $wpdb,
    ) {
    }

    public function handle(LogRecord $record): void
    {
        if ($this->writing) {
            return;
        }

        $this->writing = true;

        try {
            $this->wpdb->insert(
                Tables::logs(),
                [
                    'level'      => $record->level->value,
                    'severity'   => $record->level->severity(),
                    'message'    => $this->truncate($record->message, 1000),
                    'context'    => $record->contextAsJson(),
                    'created_at' => $record->timestamp->format('Y-m-d H:i:s'),
                ],
                ['%s', '%d', '%s', '%s', '%s']
            );
        } finally {
            $this->writing = false;
        }
    }

    /**
     * Multibyte-safe truncation so a long message cannot exceed the column and
     * cause the whole insert to be rejected.
     */
    private function truncate(string $value, int $limit): string
    {
        if (mb_strlen($value) <= $limit) {
            return $value;
        }

        return mb_substr($value, 0, $limit - 1) . '…';
    }
}
