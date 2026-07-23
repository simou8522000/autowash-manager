<?php

declare(strict_types=1);

namespace AutoWashManager\Core\Transaction;

use Throwable;

/**
 * Contract for running work inside a database transaction.
 *
 * Declared in Core so the Application layer can control transaction boundaries
 * without depending on the Database layer (Application → Database is forbidden,
 * §7). The concrete TransactionManager lives in Database and implements this —
 * the same inversion used for SchemaUpdaterInterface (ADR-014). Application
 * depends on the contract; the container supplies the implementation.
 *
 * The transactional() boundary is what makes ADR-010's post-commit event
 * guarantee real for multi-step use cases: events recorded by any repository
 * inside the callback are buffered by the deferring dispatcher and released only
 * when the outermost transaction commits.
 */
interface TransactionInterface
{
    /**
     * Runs a callback inside a transaction, committing on success and rolling
     * back on any throwable.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     *
     * @throws Throwable Re-thrown after rollback.
     */
    public function transactional(callable $callback): mixed;
}
