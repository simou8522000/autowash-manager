<?php

declare(strict_types=1);

namespace AutoWashManager\Tests\Unit\Application\Booking\Support;

use AutoWashManager\Core\Transaction\TransactionInterface;
use Throwable;

/**
 * An in-memory stand-in for the transaction manager.
 *
 * It runs the callback immediately — there is no database here — while recording
 * enough to prove the service's transaction behaviour: that a write happened
 * inside a boundary at all, that the boundary committed, and that a failure
 * inside the callback rolls back and re-throws.
 *
 * `$active` is the useful part: a collaborator can read it during the callback to
 * assert it was invoked within the transaction rather than outside it.
 */
final class FakeTransaction implements TransactionInterface
{
    public bool $active = false;

    public int $started = 0;

    public int $committed = 0;

    public int $rolledBack = 0;

    public function transactional(callable $callback): mixed
    {
        ++$this->started;
        $this->active = true;

        try {
            $result = $callback();
        } catch (Throwable $e) {
            ++$this->rolledBack;
            $this->active = false;

            throw $e;
        }

        ++$this->committed;
        $this->active = false;

        return $result;
    }
}
