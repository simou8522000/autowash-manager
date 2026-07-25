<?php

declare(strict_types=1);

namespace AutoWashManager\Database\Transaction;

use AutoWashManager\Core\Event\DeferringEventDispatcher;
use AutoWashManager\Core\Logging\LoggerInterface;
use AutoWashManager\Core\Transaction\TransactionInterface;
use Throwable;
use wpdb;

/**
 * Database transaction boundary, coupled to deferred event dispatch.
 *
 * WordPress provides no transaction API, so this wraps the raw statements. Two
 * details matter:
 *
 * 1. Nesting is depth-counted. MySQL does not support true nested transactions,
 *    so only the outermost begin/commit issues an actual statement. Without this
 *    counter, an inner commit would prematurely persist an outer transaction's
 *    partial work.
 *
 * 2. The transaction owns event release. Commit flushes the deferred dispatcher;
 *    rollback discards it. This is what makes ADR-010's post-commit guarantee
 *    structural rather than a convention a developer has to remember.
 *
 * Transactions require InnoDB. MyISAM silently ignores them, which is worse than
 * failing — so every table is created with ENGINE=InnoDB and the engine it
 * actually landed on is verified before the migration is allowed to succeed
 * (AbstractMigration::assertTransactionalEngine()). That check covers each table
 * at the moment it is created; it does not re-audit tables created by an earlier
 * plugin version.
 */
final class TransactionManager implements TransactionInterface
{
    private int $depth = 0;

    /**
     * Set when an inner scope fails, forcing the outermost commit to roll back.
     */
    private bool $rollbackOnly = false;

    public function __construct(
        private readonly wpdb $wpdb,
        private readonly DeferringEventDispatcher $dispatcher,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Runs a callback inside a transaction, committing on success and rolling
     * back on any throwable.
     *
     * This is the preferred entry point. Manual begin/commit is available but
     * invites the classic bug of an early return leaving a transaction open.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     *
     * @throws Throwable Re-thrown after rollback.
     */
    public function transactional(callable $callback): mixed
    {
        $this->begin();

        try {
            $result = $callback();
        } catch (Throwable $e) {
            $this->rollback();

            throw $e;
        }

        $this->commit();

        return $result;
    }

    public function begin(): void
    {
        if ($this->depth === 0) {
            $this->rollbackOnly = false;
            $this->wpdb->query('START TRANSACTION');
        }

        ++$this->depth;

        $this->dispatcher->beginDeferring();
    }

    /**
     * Commits the outermost transaction and releases buffered events.
     *
     * An inner scope that has already been rolled back marks the transaction
     * rollback-only, so the outermost commit rolls back instead of persisting
     * partial work.
     */
    public function commit(): void
    {
        if ($this->depth === 0) {
            $this->logger->warning('commit() called with no active transaction.');

            return;
        }

        --$this->depth;

        if ($this->depth > 0) {
            // Inner scope: nothing is persisted yet, and the dispatcher stays
            // deferred until the outermost scope resolves.
            $this->dispatcher->flush();

            return;
        }

        if ($this->rollbackOnly) {
            $this->wpdb->query('ROLLBACK');
            $this->dispatcher->discard();

            $this->logger->warning(
                'Transaction was marked rollback-only by an inner scope; changes were discarded.'
            );

            return;
        }

        $this->wpdb->query('COMMIT');

        // Only now is it safe to tell the world what happened.
        $this->dispatcher->flush();
    }

    public function rollback(): void
    {
        if ($this->depth === 0) {
            $this->logger->warning('rollback() called with no active transaction.');

            return;
        }

        --$this->depth;

        if ($this->depth > 0) {
            $this->rollbackOnly = true;
            $this->dispatcher->discard();

            return;
        }

        $this->wpdb->query('ROLLBACK');
        $this->dispatcher->discard();
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }
}
