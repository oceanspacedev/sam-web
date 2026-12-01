<?php

namespace App\Support;

use App\Models\User;

/**
 * The reporting line of users.tm_id ("atasan"): who reports to whom.
 *
 * The line is not a clean ASM -> sales tree. Sales can report straight to an
 * RGM, an ASM can report to another ASM, and old data has loops. So "the team
 * of a leader" is everyone below them at any depth, and the walk keeps a
 * visited set so a loop cannot run forever.
 *
 * This only knows the reporting line, not access. Callers must still limit the
 * result to the viewer's organizational scope (PlanVisitWeeklyReport does).
 */
class SalesHierarchy
{
    /** @var array<int, array<int>>|null tm_id => direct report ids */
    private ?array $children = null;

    /**
     * Ids of everyone below $leaderId at any depth, not $leaderId itself.
     * Deleted users are included: their past weeks still count in a report.
     *
     * @return array<int>
     */
    public function descendantIds(int $leaderId): array
    {
        $children = $this->children();
        $seen = [$leaderId => true];
        $queue = [$leaderId];
        $ids = [];

        while ($queue !== []) {
            foreach ($children[array_shift($queue)] ?? [] as $childId) {
                if (isset($seen[$childId])) {
                    continue;
                }

                $seen[$childId] = true;
                $ids[] = $childId;
                $queue[] = $childId;
            }
        }

        return $ids;
    }

    /**
     * Ids of users that have at least one direct report.
     *
     * @return array<int>
     */
    public function leaderIds(): array
    {
        return array_keys($this->children());
    }

    /**
     * @return array<int, array<int>>
     */
    private function children(): array
    {
        if ($this->children !== null) {
            return $this->children;
        }

        $this->children = [];

        // One small query (id, tm_id) for the whole user table; walking it in PHP
        // works the same on MySQL and the SQLite test database.
        foreach (User::withTrashed()->whereNotNull('tm_id')->whereColumn('tm_id', '!=', 'id')->toBase()->get(['id', 'tm_id']) as $row) {
            $this->children[(int) $row->tm_id][] = (int) $row->id;
        }

        return $this->children;
    }
}
