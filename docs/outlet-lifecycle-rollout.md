# Outlet lifecycle rollout

Deploy the SAM Web migrations and API before distributing the SAM App build with point selection.

## Before deploying

1. Take a restorable backup of the entire database and media. Include the change history in `outlet_change_archives`, existing permissions and role grants.
2. Run `php artisan plan-visits:week-conflicts --list` on production data. It counts sales who have more than one active plan for the same target in one ISO week. Legacy duplicates stay readable and are never deleted. New placements are refused (`plan_week_conflict`).
3. Pause writes, scheduled imports and queue workers during the backfill. Run `php artisan migrate:status` and check for unrelated pending migrations before running `php artisan migrate`. Restart workers with the new code before resuming traffic. Legacy `POST /outlet/{id}` edits now become pending requests and return 202.

## Migrations (in order)

- `2026_12_21_000000_create_outlet_lifecycle_tables` adds `outlet_details` (one point per existing master, copied from the master's physical columns), plus requests, steps, events, observations, approval workflows, and master columns (`operational_status`, `version`, `code_key`, `legacy_review`). Master IDs, files, PJP and history are kept.
  - The unique index is `(divisi_id, code_key)`. Code keys are upper-cased and trimmed. When codes collide, the lowest ID keeps the key and the others get `legacy_review = DUPLICATE_CODE` with a null key. The backfill marks legacy codes ending in `-CB` followed by digits as `BRANCH_CODE` for the final migration.
  - At this stage historical visits have an unknown point. Only a confirmed branch mapping can supply this link later.
- `2026_12_21_000100_add_outlet_request_permissions` grants submission to outlet viewers, monitoring to register list viewers and workflow management to system settings editors. Only roles with `Approve:Register` inherit `Approve:OutletRequest`. Check existing permissions separately because the migration skips permissions that already exist.
- `2026_12_21_000200_add_merged_into_plan_to_plan_visits` links a prospect plan to the master plan it merged into after a NOO conversion.
- `2026_12_22_000000_merge_legacy_branch_codes_into_points` handles each branch in a transaction. For example, `SJ001-CB1` and `SJ001-CB2` become separate points under `SJ001`, the outlet with that code in the same divisi and badan usaha. When the code is used twice, the outlet still in use is the parent, not a deleted one. Region and cluster remain on each point. New codes matching this suffix are reserved. Use **Tambah Titik** for a new branch.
  - The lowest detail ID remains the primary point. An older branch point is copied with a new ID to preserve that ordering. Other branch points retain their IDs. The master keeps its profile and shared credit limit. The old outlet is archived with `BRANCH_MERGED` and cannot be restored through regular outlet actions.
  - Existing Register links, visits, plans and supported history follow the master. The original registration code stays in the Register history. Visits with no point or snapshot get the branch ID and a `LEGACY_BRANCH` snapshot of its scope, without inventing GPS evidence. Existing check-in snapshots are preserved.
  - The code decides: `SJ001-CB1` is a branch of `SJ001`, also when the owner name, phone or KTP differs. The master keeps its own owner data. The branch's owner data stays on the archived outlet and its Register. A credit limit of 0 or 1 counts as "not set". Only a real branch limit that differs from the parent's blocks the merge, and limits are never added up.
  - Plans of finished weeks move to the master, also when the parent had its own plan in that week. When both have the same plan, or both have a live plan in the current or a later week, the parent's plan stays and the branch's plan is marked as merged into it (`merged_into_plan_id`). It is kept, not deleted.
  - Review blocks include a missing parent, two parents in use, different real limits, conflicting Register links, closed or archived records and active requests. A plan blocks only when the branch's plan was visited and the parent's matching plan was not, or the parent's matching plan is deleted. Inspect every reason before deciding whether to consolidate.
- `2026_12_22_000100_let_field_work_start_before_approval` links a visit to the undecided request it was made on, and records since when an approval step waits.
- `2026_12_22_000200_grant_outlet_requests_to_field_roles` gives `Create:OutletRequest` to every role whose users have recorded visits, and marks these roles as mobile roles. Rolling back keeps the grants.
- `2026_12_22_000300_add_client_request_id_to_registers_table` lets a registration be sent again after a lost answer without being stored twice.

## After deploying

1. `php artisan outlet-requests:adopt-legacy-noos --dry-run`, then run it without `--dry-run`. Pending and confirmed NOOs get a request on their old route (confirm, then approve). A legacy NOO is also adopted the first time someone acts on it, so this step is optional.
2. Open **Outlet → Filter → Tinjauan Data Lama**. Choose **Cabang belum digabung** and check **Alasan saat migrasi** on each outlet. A conflict remains a separate record with its existing status and history. Record the owner's decision about identity, limits and PJP before a controlled follow-up migration. Avoid adding a second copy via Tambah Titik. A normal `migrate` skips a migration already recorded as complete. Check **Kode ganda atau kosong** separately.
3. In **Pengaturan → Jalur Persetujuan**, configure approver roles per request type, badan usaha and divisi. Confirm that each approver covers the affected region and cluster.
   - Give ASM `ApproveAssigned:OutletRequest` to decide only steps assigned to that role. For an ASM → AR route, select ASM first and AR second. New installations seed the narrower grant for ASM. Existing installations must grant it explicitly. Check for any prior broader grant, since permissions are additive. Avoid running the role seeder on existing installations because it replaces role assignments.
   - Roles with `Approve:OutletRequest` can also decide their assigned steps and have broader authority on default routes.
   - The default NOO route uses `Confirm:Register`, then `Approve:Register`. A reviewer with only `Reject:Register` may reject at either of these steps. This permission does not authorize decisions on configured role steps or other request types.
   - Other default routes allow any holder of `Approve:OutletRequest` in scope to decide. Requesters cannot approve their own requests. New rules apply to new requests. Check pending requests against the steps saved when they were submitted.
4. Check the "Kendala" tab of **Pengajuan Outlet** for pending requests that nobody in scope can decide.

## Behavior changes

- SAM Web Register approve and reject go through the request engine. AR enters the code and limit in one action. A code already in use is refused, and the message names the master holding it and suggests redirect or duplicate. No `-CB` code is generated and nothing can override the refusal. `RegisterApprovalService` is removed.
- The credit limit and the check-in radius exist only in SAM Web. The outlet edit form changes `kode_outlet`, `status_outlet`, the limit, and the radius of an outlet with one point. With more points, each has **Ubah Radius** in its row on the edit page. Physical data, profile and organization change through Pengajuan Outlet.
- SAM App neither shows nor asks for a limit or radius. A NOO is approved in SAM Web, where AR enters the code and limit. From the app, AR can still send it back, reject it or redirect it. An approval without a code is refused (`code_required`).
- Admin create and import go through `OutletWriter`, which enforces a free normalized code (archived masters included) and records an archive. Import updates of an existing master need the importer to cover every one of its points. They never change operational status. `Create:Outlet` and import remain privileged master-data paths. Revoke them from roles that should only submit NOOs.
- Delete, force delete, restore of a master, and restore of a master archive (API and SAM Web) need the permission and coverage of every point. `actions.can_delete` follows the same rule.
- Reset (API and SAM Web) acts on one point the caller covers. On a multi-point master the caller must name the point (`outlet_detail_id`). Bulk reset skips such masters. Cooldown and yearly limits are unchanged.
- Check-in checks the point's status, scope and radius on the server. The default radius is 100 meters, also for a point whose stored radius is empty, 0 or negative. SAM App used to read 0 as no limit, so set a large radius in SAM Web for a point that must accept check-ins from anywhere. Points without GPS refuse check-in until GPS is captured through a request. Clients that omit `outlet_detail_id` (SAM App up to 2.8.2) are checked in at the nearest eligible point whose radius holds them.
- An outlet is also found by the name of any of its points, in SAM App, in SAM Web and when choosing a visit target. SAM App shows the matching store on the card.
- A new or restored outlet plan needs at least one active point in the sales user's scope. A plan covers the master once per sales user per ISO week. Switching points does not create a second plan. Plan exports leave the outlet's destination blank. Visit exports show the recorded point and leave unknown historical locations blank.
- Placing a plan locks the affected sales' user rows for the transaction (web, import, API, register conversion). Plans are never locked across a whole divisi.
- Visit detail: monitors see a visit when they cover where it took place (the point recorded at check-in) or the sales who made it. Other viewers get the snapshot reduced to id and name.
- Live Visit reports count distinct outlet masters reached (`unique_outlets`) and valid activities (`total_activities`). Existing plan targets and KPI rules stay in effect.
- Personal and team summaries also show distinct visited Register prospects that remain unlinked (`unique_prospects`). Matching or converting a prospect removes it from this count. `active_details` counts the currently active, visible points of active masters visited during the selected period.
- `new_outlets` counts only approved NOOs that created customers. `added_details` counts approved additional points, including redirected NOOs. Both use the requester's sales scope and the date of final approval, even in a week without visits. These four summary fields are shown in SAM Web and SAM App. The spreadsheet columns are unchanged.
- A NOO matched to an existing customer (REDIRECT or DUPLICATE) is no longer a prospect from the moment of the match, even while the redirected request waits. `/visit/targets`, plan creation (single and bulk), check-in and the SAM Web target choices refuse it, and the register cannot be confirmed or re-typed again. Its visits, check-out, and plans moved to the master stay.
- SAM Web Outlet lists a master once when the admin covers any of its points. Address, district, GPS, radius, photos, video, region, cluster and status in the list, view, region filter and export come from a covered point, never from the master's copy of the primary point. Master edit, delete and restore still need every point, and master archives stay hidden from admins who do not cover the primary point. The new Catatan Kunjungan tab lists visit notes on covered points with their follow-up request.
- Plan Visit shows why a plan needs review. Merged prospect plans show as Digabung: they cannot be edited, no visit realizes them, and the dashboard and plan exports do not count them as due. Giving a plan to another sales or target recomputes its review flag.
- The SAM Web visit form asks for the point (gerai) of a new or re-targeted outlet visit. It offers only active points that both the sales and the admin cover, picks one only when it is the only choice, and saves the point's snapshot. Edits that keep the target and point keep the recorded snapshot. Visit view and exports show the recorded point.
- `actions.can_reapply` is true on the requester's own rejected or cancelled non-NOO request that has not been sent again and that they can still submit. `source_request_id` must name such a request with the same type, outlet and point. A request is reapplied once (`already_reapplied`, 409).
- `observation_id` is accepted only on CLOSE_DETAIL of the noted point or on CLOSE_OUTLET (`invalid_observation`). A note has one live follow-up (`observation_followed_up`, 409); after a rejection or cancellation it can be followed up again, and a reapplication keeps its source's note. A note never closes a point by itself.

## Field work before approval

- A new point (Tambah Titik) can be visited as soon as it is submitted, and a moving point (Pindah Toko) at its old and its new address. Such a visit keeps a link to the request. A rejected point takes no more visits.
- Data the outlet does not have yet (address, district, GPS, owner, phone, photos, video) is stored at once. Changing a value that is already set waits for approval. A move only completes photos and video this way, and its approver still sees them in the request.
- Tambah Titik and Pindah Toko need four photos (shop sign, front, left, right) and a video of the new place. Drafts may lack them.
- LEAD, NOO, an upgrade without a stored video, and the SAM Web register form need a store video. SAM App releases up to 2.8.2 cannot record one and are exempt.
- A role's approval step that waits longer than two days can also be decided by the roles above it.
- An outlet is visited once a day per sales. Its main point and branches count as one, so a new branch of an outlet visited today can be visited from tomorrow.

Release in this order:

1. Allow requests of at least 64 MB in PHP (`upload_max_filesize`, `post_max_size`) and the web server. Then deploy SAM Web and run the migrations.
2. Distribute SAM App 2.9.0.
3. Raise `MOBILE_MIN_APP_VERSION` to 2.9.0 once it is in the stores. Until then older releases can register without a video.

## Verify the branch conversion

Compare the original outlet, register, visit and plan IDs against the backup. Count active outlets separately from archived rows. Check the original media paths, GPS, ownership, credit limits and the weekly plan per sales and master. Retry a partially interrupted migration only with writes paused. Each successful branch is recorded once.

```sql
SELECT status, COUNT(*) AS branches, COUNT(DISTINCT master_outlet_id) AS masters
FROM outlet_branch_merges GROUP BY status;

SELECT legacy_outlet_id, legacy_kode_outlet, base_code, master_outlet_id, reason
FROM outlet_branch_merges WHERE status = 'CONFLICT' ORDER BY legacy_outlet_id;

SELECT ref_table, COUNT(*) AS changed_rows FROM outlet_branch_merge_refs GROUP BY ref_table;
```

## Rollback

1. Stop writes, imports and workers. Back up the current database and media, including every point, request, decision, visit snapshot, observation and plan link added since deployment. If the new API has accepted writes, reconcile these changes before restoring service on the old release.
2. Keep the new release in place. Check `php artisan migrate:status` and the migration log. For the branch migration alone, use `php artisan migrate:rollback --step=1` only if it is the last migration. This restores the old associations from the mapping tables. It refuses to remove a point referenced by later visits, requests, observations or change history. If blocked, reconcile the newer data first. For the complete lifecycle release, use `php artisan migrate:rollback --step=8` only if the eight migrations above are the last eight applied in that order. Otherwise prepare a rollback specific to the applied migrations.
3. Verify that the intended migrations were reversed and that legacy IDs and records remain intact. Restore the previous application code and compatible clients, restart workers and resume traffic after checking Register, PJP and check-in.

A full rollback drops the new tables and columns and removes the permissions created by the migration. A multi-point master keeps only its primary point in the legacy columns. Master and plan rows created after deployment remain. Running the migrations again cannot reconstruct the lost points, decisions, visit locations, notes, plan links or NOO matches.
