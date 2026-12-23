<?php

namespace App\Support;

use App\Models\Role;
use App\Models\User;

/**
 * The reporting line of users.tm_id ("atasan"): who reports to whom. One
 * instance per request or job, emptied when a user or a role changes.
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
    /** @var array<int, array{tm_id: ?int, role_id: ?int, name: string, active: bool}>|null */
    private ?array $people = null;

    /** @var array<int, array{parent_id: ?int, name: string}>|null */
    private ?array $roles = null;

    /** @var array<int, array<int>>|null tm_id => direct report ids */
    private ?array $children = null;

    public function forget(): void
    {
        $this->people = $this->children = $this->roles = null;
    }

    /**
     * The superiors of a user, nearest first. One who left is passed over:
     * their own superior takes their place.
     *
     * @return list<int>
     */
    public function superiorIds(int $userId): array
    {
        $people = $this->people();
        $seen = [$userId => true];
        $ids = [];

        for ($id = $people[$userId]['tm_id'] ?? null; $id !== null && ! isset($seen[$id]); $id = $people[$id]['tm_id'] ?? null) {
            $seen[$id] = true;

            if ($people[$id]['active'] ?? false) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The superiors who may decide for a user, nearest first. The TM names the
     * person, whatever their role: the structure differs per badan usaha and
     * divisi. A level only sets where the line starts: at the first superior
     * who holds that role or, for a role in the role tree (Pohon Peran), who is
     * not below it there.
     *
     * @return list<int>
     */
    public function deciderIds(int $userId, ?int $levelRoleId = null): array
    {
        $superiors = $this->superiorIds($userId);

        if ($levelRoleId === null) {
            return $superiors;
        }

        foreach ($superiors as $index => $id) {
            if ($this->reaches($this->roleIdOf($id), $levelRoleId)) {
                return array_slice($superiors, $index);
            }
        }

        return [];
    }

    /** Whether a user holds this role, or one above it in the role tree. */
    public function standsAt(int $userId, int $roleId): bool
    {
        return in_array($this->roleIdOf($userId), $this->roleLine($roleId), true);
    }

    /** @return list<int> roles that lead others: in the role tree, or as the TM of someone with another role */
    public function leadingRoleIds(): array
    {
        $people = $this->people();
        $leading = array_column($this->roles(), 'parent_id');

        foreach ($people as $person) {
            $tm = $people[$person['tm_id']] ?? null;

            if ($person['active'] && ($tm['active'] ?? false) && $tm['role_id'] !== $person['role_id']) {
                $leading[] = $tm['role_id'];
            }
        }

        return array_values(array_unique(array_filter($leading)));
    }

    private function reaches(?int $roleId, int $levelRoleId): bool
    {
        if ($roleId === $levelRoleId || $roleId === null) {
            return $roleId !== null;
        }

        $inTree = count($this->roleLine($levelRoleId)) > 1 || in_array($levelRoleId, array_column($this->roles(), 'parent_id'), true);

        return $inTree && ! in_array($levelRoleId, $this->roleLine($roleId), true);
    }

    /** @return list<int> a role and those above it in the role tree, nearest first */
    public function roleLine(int $roleId): array
    {
        $roles = $this->roles();
        $line = [];

        for ($id = $roleId; $id !== null && ! in_array($id, $line, true); $id = $roles[$id]['parent_id'] ?? null) {
            $line[] = $id;
        }

        return $line;
    }

    public function roleIdOf(int $userId): ?int
    {
        return $this->people()[$userId]['role_id'] ?? null;
    }

    public function roleNameOf(int $userId): ?string
    {
        return $this->roles()[$this->roleIdOf($userId)]['name'] ?? null;
    }

    /** @return list<int> */
    public function userIds(): array
    {
        return array_keys($this->people());
    }

    public function nameOf(int $userId): ?string
    {
        return $this->people()[$userId]['name'] ?? null;
    }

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

        foreach ($this->people() as $id => $person) {
            if ($person['tm_id'] !== null) {
                $this->children[$person['tm_id']][] = $id;
            }
        }

        return $this->children;
    }

    /**
     * One small query for the whole user table; walking it in PHP works the
     * same on MySQL and the SQLite test database.
     *
     * @return array<int, array{tm_id: ?int, role_id: ?int, name: string, active: bool}>
     */
    private function people(): array
    {
        return $this->people ??= User::withTrashed()->toBase()->get(['id', 'tm_id', 'role_id', 'nama_lengkap', 'deleted_at'])
            ->mapWithKeys(fn (object $row): array => [(int) $row->id => [
                'tm_id' => $row->tm_id === null || (int) $row->tm_id === (int) $row->id ? null : (int) $row->tm_id,
                'role_id' => $row->role_id === null ? null : (int) $row->role_id,
                'name' => (string) $row->nama_lengkap,
                'active' => $row->deleted_at === null,
            ]])
            ->all();
    }

    /** @return array<int, array{parent_id: ?int, name: string}> */
    private function roles(): array
    {
        return $this->roles ??= Role::withTrashed()->toBase()->get(['id', 'parent_role_id', 'name'])
            ->mapWithKeys(fn (object $row): array => [(int) $row->id => [
                'parent_id' => $row->parent_role_id === null ? null : (int) $row->parent_role_id,
                'name' => (string) $row->name,
            ]])
            ->all();
    }
}
