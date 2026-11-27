<?php

namespace App\Support;

use App\Exceptions\PlanVisitBusyException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Plan writes that can put a plan into a week (create, restore, move) run one
 * at a time per sales, so "one plan per target per week" is checked and
 * written atomically without a unique index: two requests for the same sales
 * cannot both pass the check before either has written.
 *
 * Same mechanism as the check-in lock (Cache::lock, shared cache store). The
 * lock is held until the surrounding database transaction commits or rolls
 * back (an Excel import runs in one), so another process never checks against
 * data that is not committed yet. It is re-entrant within one process.
 */
final class PlanVisitWriteLock
{
    /** Seconds a held lock lives at most, in case a process dies holding it. */
    private const TTL_SECONDS = 120;

    /** @var array<string, true> */
    private static array $held = [];

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws PlanVisitBusyException when another write of this sales holds the lock past the wait
     */
    public static function forUser(int $userId, ConnectionInterface $connection, callable $callback): mixed
    {
        $key = self::key($userId);

        if (isset(self::$held[$key])) {
            return $callback();
        }

        $lock = Cache::lock($key, self::TTL_SECONDS);

        try {
            $lock->block(max(0, (int) config('plan_visit.plan_lock_wait_seconds', 10)));
        } catch (LockTimeoutException) {
            throw PlanVisitBusyException::create();
        }

        self::$held[$key] = true;
        $released = false;
        $release = function () use ($key, $lock, &$released): void {
            if ($released) {
                return;
            }

            $released = true;
            unset(self::$held[$key]);
            $lock->release();
        };

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            // The refused write stored nothing.
            $release();

            throw $exception;
        }

        // Runs at once outside a transaction.
        $connection->afterCommit($release);
        $connection->afterRollBack($release);

        return $result;
    }

    public static function key(int $userId): string
    {
        return 'plan-visit-week:'.$userId;
    }
}
