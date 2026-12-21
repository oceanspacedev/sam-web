# Outlet lifecycle: rollout notes

Applies to commits `9220a05` onward on `staging`. Requirements: `Skema-Outlet-SAM.md`. Wire contract: `.audit/sam-outlet/contract.md`.

## Before deploying

1. Back up `outlets`, `registers`, `plan_visits`, `visits`, and `outlets_archives`. The migrations are additive and reversible, but the backfill writes new rows.
2. Run `php artisan plan-visits:week-conflicts --list` on production data. It counts sales who have more than one active plan for the same target in one ISO week. Legacy duplicates stay readable and are never deleted. New placements are refused (`plan_week_conflict`).
3. Make sure the queue worker is running. Legacy `POST /outlet/{id}` edits now become pending requests and return 202.

## Migrations (in order)

- `2026_12_21_000000_create_outlet_lifecycle_tables`: adds `outlet_details` (one point per existing master, copied from the master's physical columns), plus requests, steps, events, observations, approval workflows, and master columns (`operational_status`, `limit_mode`, `version`, `code_key`, `legacy_review`). Master IDs, files, PJP and history are kept.
  - The unique index is `(divisi_id, code_key)`. Code keys are upper-cased and trimmed. When codes collide, the lowest ID keeps the key and the others get `legacy_review = DUPLICATE_CODE` with a null key. Codes ending in `-CBn` get `BRANCH_CODE` and are never merged automatically.
  - Visits made before the migration keep `outlet_detail_id = null`, which means "point unknown".
- `2026_12_21_000100_add_outlet_request_permissions`: grants `Create/Approve/ViewAny:OutletRequest` and `*:ApprovalWorkflow` to roles that already hold the matching register or setting permissions.
- `2026_12_21_000200_add_merged_into_plan_to_plan_visits`: links a prospect plan to the master plan it merged into after a NOO conversion.

## After deploying

1. `php artisan outlet-requests:adopt-legacy-noos --dry-run`, then run it without `--dry-run`. Pending and confirmed NOOs get a request on their old route (confirm, then approve). A legacy NOO is also adopted the first time someone acts on it, so this step is optional.
2. Review masters where `legacy_review` is set (SAM Web shows "Tinjauan Data Lama" on the outlet page). Merge `-CB` customers by hand: use Tambah Titik requests, not code suffixes.
3. In **Pengaturan → Jalur Persetujuan**, configure approver roles per request type, badan usaha, and divisi. Every step role needs `Approve:OutletRequest`. With no rule, a NOO goes to the permission holders (Confirm:Register, then Approve:Register) and other types go to `Approve:OutletRequest` holders.
4. Check the "Kendala" tab of **Pengajuan Outlet** for pending requests that nobody in scope can decide.

## Behavior changes

- SAM Web Register approve and reject go through the request engine. AR enters the code and limit in one action. A code already in use is refused, and the message names the master holding it and suggests redirect or duplicate. No `-CB` code is generated and nothing can override the refusal. `RegisterApprovalService` is removed.
- The SAM Web outlet edit form changes only `kode_outlet` and `status_outlet`. Physical data, profile, organization, and limit change through Pengajuan Outlet.
- Admin create and import go through `OutletWriter`, which enforces a free normalized code (archived masters included) and records an archive. Import updates of an existing master need the importer to cover every one of its points. They never change operational status. `Create:Outlet` and import remain privileged master-data paths. Revoke them from roles that should only submit NOOs.
- Delete, force delete, restore of a master, and restore of a master archive (API and SAM Web) need the permission and coverage of every point. `actions.can_delete` follows the same rule.
- Reset (API and SAM Web) acts on one point the caller covers. On a multi-point master the caller must name the point (`outlet_detail_id`). Bulk reset skips such masters. Cooldown and yearly limits are unchanged.
- Check-in checks the point's status, scope, and radius on the server. Points without GPS refuse check-in until GPS is captured through a request.
- Placing a plan locks the affected sales' user rows for the transaction (web, import, API, register conversion). Plans are never locked across a whole divisi.
- Visit detail: monitors see a visit when they cover where it took place (the point recorded at check-in) or the sales who made it. Other viewers get the snapshot reduced to id and name.
- `PlanVisit` reports add `unique_outlets` and `total_activities`. KPIs that were already computed are not recalculated.

## Rollback

`php artisan migrate:rollback --step=3` removes the new tables and columns. Master and plan rows created after the deploy stay. Revert the code before rolling back the schema.
