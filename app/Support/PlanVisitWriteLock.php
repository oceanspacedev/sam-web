<?php

namespace App\Support;

use App\Exceptions\PlanVisitBusyException;
use App\Exceptions\PlanVisitStaleException;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\QueryException;

/**
 * The one guarded write path for the weekly plan/visit rules. Every write
 * that can change them runs inside forUser() for its sales:
 *
 * - plan create, restore and moves (PlanVisit::save),
 * - visit create, restore and moves (Visit::save / Visit::restore),
 * - the API check-in's own checks (active visit, same-day duplicate).
 *
 * Inside it the sales' `users` row is locked (SELECT … FOR UPDATE) in a
 * database transaction until the outermost transaction ends, so writes of one
 * sales are serialized by the database itself: no schema change, no shared
 * cache, nothing that expires. Everything the write validates is read again
 * inside the lock (current()), and a model whose placement changed since it
 * was loaded is refused (assertCurrentPlacement()).
 *
 * Waiting is bounded (plan_visit.lock_wait_seconds) and not retried: a busy
 * interactive request gets plan_busy at once. Inside a transaction we did not
 * open (an Excel import chunk), MySQL may already have rolled the whole
 * transaction back on a deadlock, so the error is left to that transaction to
 * fail as a unit.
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
     * @throws PlanVisitBusyException when the lock could not be had in time (outside a transaction)
     * @throws DeadlockException inside a caller's transaction, which must fail or restart as a unit
     */
    public static function forUser(int $userId, ConnectionInterface $connection, callable $callback): mixed
    {
        $nested = $connection->transactionLevel() > 0;

        try {
            return $connection->transaction(function () use ($userId, $connection, $callback, $nested): mixed {
                self::lockUserRow($userId, $connection);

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
            });
        } catch (QueryException|DeadlockException $exception) {
            if (! $nested && self::isBusy($exception)) {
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

    /**
     * Refuse saving a loaded copy whose placement columns no longer match the
     * stored row: another request moved, re-targeted, re-assigned, deleted or
     * restored it after this copy was loaded. Call inside forUser(), on the
     * outermost save only: a re-save from the model's own events has an
     * original that is not synced yet.
     *
     * @param  array<int, string>  $columns
     *
     * @throws PlanVisitStaleException
     */
    public static function assertCurrentPlacement(Model $model, array $columns): void
    {
        if (! $model->exists) {
            return;
        }

        $stored = self::current($model->newQueryWithoutScopes()->whereKey($model->getKey()))
            ->toBase()
            ->first($columns);

        if (! $stored) {
            throw PlanVisitStaleException::create();
        }

        foreach ($columns as $column) {
            if (self::normalize($model->getRawOriginal($column)) !== self::normalize($stored->{$column} ?? null)) {
                throw PlanVisitStaleException::create();
            }
        }
    }

    /** The same value as PHP set it and as the driver reads it back ('2026-12-01' vs '2026-12-01 00:00:00', 7 vs '7'). */
    private static function normalize(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        if ($value instanceof \DateTimeInterface || (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value))) {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        }

        return (string) $value;
    }

    private static function lockUserRow(int $userId, ConnectionInterface $connection): void
    {
        $mysql = in_array($connection->getDriverName(), ['mysql', 'mariadb'], true);
        $previous = null;

        if ($mysql) {
            $previous = $connection->selectOne('SELECT @@innodb_lock_wait_timeout AS seconds')->seconds ?? null;
            $connection->statement('SET SESSION innodb_lock_wait_timeout = '.max(1, (int) config('plan_visit.lock_wait_seconds', 5)));
        }

        try {
            $connection->table('users')->where('id', $userId)->lockForUpdate()->value('id');
        } finally {
            if ($mysql && $previous !== null) {
                $connection->statement('SET SESSION innodb_lock_wait_timeout = '.(int) $previous);
            }
        }
    }

    private static function isBusy(QueryException|DeadlockException $exception): bool
    {
        $previous = $exception instanceof DeadlockException ? $exception->getPrevious() : $exception;
        $code = $previous instanceof QueryException ? (int) ($previous->errorInfo[1] ?? 0) : 0;

        return in_array($code, self::BUSY_ERRORS, true)
            || str_contains($exception->getMessage(), 'Deadlock found')
            || str_contains($exception->getMessage(), 'Lock wait timeout');
    }
}
