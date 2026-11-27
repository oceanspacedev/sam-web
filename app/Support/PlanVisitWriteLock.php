<?php

namespace App\Support;

use App\Exceptions\PlanVisitBusyException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;

/**
 * Writes that decide a sales' weekly plan/visit state run one at a time per
 * sales: plan create, restore and move (one plan per target per week), and
 * visit create, restore and move (one PLANNED visit per target per week).
 *
 * The serialization is a row lock on the sales' `users` row
 * (SELECT … FOR UPDATE) inside a database transaction, so it needs no schema
 * change and no shared cache, cannot expire, and is held until the outermost
 * transaction commits or rolls back (an Excel import chunk runs in one).
 * Re-entry within the same transaction is free.
 *
 * Reads that validate the write must see committed data. Entered outside a
 * transaction, the lock is the transaction's first statement, so the snapshot
 * of every later plain read is taken after the lock and is current. Entered
 * inside a transaction that may already hold an older snapshot (an import),
 * validation queries go through current() and become locking reads, which
 * always read the latest committed rows.
 */
final class PlanVisitWriteLock
{
    /** MySQL: lock wait timeout, deadlock. */
    private const BUSY_ERRORS = [1205, 1213];

    /** Depth of lock sections entered inside an existing transaction (per request / job). */
    private static int $nestedDepth = 0;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws PlanVisitBusyException when the lock wait timed out or deadlocks persisted
     */
    public static function forUser(int $userId, ConnectionInterface $connection, callable $callback): mixed
    {
        $nested = $connection->transactionLevel() > 0;

        try {
            return $connection->transaction(function () use ($userId, $connection, $callback, $nested): mixed {
                $connection->table('users')->where('id', $userId)->lockForUpdate()->value('id');

                if ($nested) {
                    self::$nestedDepth++;
                }

                try {
                    return $callback();
                } finally {
                    if ($nested) {
                        self::$nestedDepth--;
                    }
                }
            }, $nested ? 1 : 3);
        } catch (QueryException $exception) {
            if (in_array((int) ($exception->errorInfo[1] ?? 0), self::BUSY_ERRORS, true)) {
                throw PlanVisitBusyException::create();
            }

            throw $exception;
        }
    }

    /**
     * A validation query that must read committed data: a locking (shared)
     * read when the lock was entered inside an older transaction.
     *
     * @template TBuilder of EloquentBuilder|QueryBuilder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function current(EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        return self::$nestedDepth > 0 ? $query->sharedLock() : $query;
    }
}
