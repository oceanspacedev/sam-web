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
- `2026_12_23_000000_route_requests_to_superiors_and_notify` marks the approval steps that belong to the requester's superiors, adds the personal WhatsApp switch (`users.whatsapp_notifications`, on for everyone) and lets a notification be found by its request (`notifications.outlet_request_id`, computed from `data`). It also clears the push ID of every phone that is stored for more than one account, so nobody gets another account's push. These users get push again after they sign in or open SAM App 3.0.0. Requests submitted before it keep their old step, so AR still decides those. Rolling back sends the open steps of superiors to AR.

## After deploying

1. `php artisan outlet-requests:adopt-legacy-noos --dry-run`, then run it without `--dry-run`. Pending and confirmed NOOs get a request on their old route (confirm, then approve). A legacy NOO is also adopted the first time someone acts on it, so this step is optional.
2. Open **Outlet → Filter → Tinjauan Data Lama**. Choose **Cabang belum digabung** and check **Alasan saat migrasi** on each outlet. A conflict remains a separate record with its existing status and history. Record the owner's decision about limits and PJP before a controlled follow-up migration. Avoid adding a second copy via Tambah Titik. A normal `migrate` skips a migration already recorded as complete. Check **Kode ganda atau kosong** separately.
3. In **Pengaturan → Jalur Persetujuan**, configure approver roles per request type, badan usaha and divisi. The role sets the level and the requester's TM names the person (see **Who decides, and how they hear about it**).
   - For an ASM → AR route, select ASM first and AR second. A superior role (one that leads somebody, in Pohon Peran or as TM: ASC, ASM, RGM, CSO, CSOFASTEV and others) needs no permission. Check the TM of the requesters instead.
   - A role that decides for an area, such as AR, needs `ApproveAssigned:OutletRequest` or `Approve:OutletRequest`, and must cover the affected region and cluster. Check for any prior broader grant, since permissions are additive. Avoid running the role seeder on existing installations because it replaces role assignments.
   - A NOO route needs AR or another role outside the reporting line, which sets the code and limit. SAM Web refuses one without it.
   - Roles with `Approve:OutletRequest` can also decide their assigned steps and have broader authority on default routes.
   - The default NOO route uses `Confirm:Register`, then `Approve:Register`. A reviewer with only `Reject:Register` may reject at either of these steps. This permission does not authorize decisions on configured role steps or other request types.
   - Without a rule here, a request other than NOO goes to the requester's superiors (see **Who decides, and how they hear about it**). Requesters cannot approve their own requests. New rules apply to new requests. Check pending requests against the steps saved when they were submitted.
4. Check the "Kendala" tab of **Pengajuan Outlet** for pending requests that nobody in scope can decide.
5. Prepare the notifications. Set `ONESIGNAL_API_KEY` to the App API Key from the OneSignal dashboard and send yourself one request to check that the push arrives. Keep a queue worker running on `notifications`. Run `php artisan schedule:run` every minute from cron. Without it a request that waits too long never reaches the bell of the next in line, and a new superior hears nothing about requests already waiting.
6. Check the TM of every sales and superior. Fill in and verify the WhatsApp number of everyone who decides, AR included. A number that is not verified gets no messages.

## Behavior changes

- SAM Web Register approve and reject go through the request engine. AR enters the code and limit in one action. A code already in use is refused, and the message names the master holding it and suggests redirect or duplicate. No `-CB` code is generated and nothing can override the refusal. `RegisterApprovalService` is removed.
- The credit limit and the check-in radius exist only in SAM Web. The outlet edit form changes `kode_outlet`, `status_outlet`, the limit, and the radius of an outlet with one point. With more points, each has **Ubah Radius** in its row on the edit page. Physical data, profile and organization change through Pengajuan Outlet, except for a super admin and every role with `Approve:OutletRequest`, such as AR and AR - BADAN USAHA. They edit every field of the outlet and its main store on the same form, within their own area. The change is recorded in Riwayat Perubahan with the admin's name. Branches have **Ubah** in their row on the Toko & Cabang tab. A branch keeps its own region and cluster, so after moving an outlet with branches to another divisi, set them per branch.
- SAM App neither shows nor asks for a limit or radius. A NOO is approved in SAM Web, where AR enters the code and limit. From the app, AR can still send it back, reject it or redirect it. An approval without a code is refused (`code_required`).
- Admin create and import go through `OutletWriter`, which enforces a free normalized code (archived masters included) and records an archive. Import updates of an existing master need the importer to cover every one of its points. They never change operational status. `Create:Outlet` and import remain privileged master-data paths. Revoke them from roles that should only submit NOOs.
- Delete, force delete, restore of a master, and restore of a master archive (API and SAM Web) need the permission and coverage of every point. `actions.can_delete` follows the same rule.
- Reset (API and SAM Web) acts on one point the caller covers. On a multi-point master the caller must name the point (`outlet_detail_id`). Bulk reset skips such masters. Cooldown and yearly limits are unchanged.
- Check-in checks the point's status, scope and radius on the server. The default radius is 100 meters, also for a point whose stored radius is empty. Radius 0 means no limit: the point accepts check-ins from anywhere, also without GPS of its own. A negative radius in old rows counts as 0. Points without GPS refuse check-in until GPS is captured through a request. Clients that omit `outlet_detail_id` (SAM App up to 2.8.2) are checked in at the nearest eligible point whose radius holds them. These releases also measure the distance themselves, to one location only. For an outlet with another active point or a move under review, `GET /outlet/{id}` therefore sends them radius 0, which they read as "do not measure". The server still refuses a check-in that is too far away.
- An outlet is also found by the name of any of its points, in SAM App, in SAM Web and when choosing a visit target. SAM App shows the matching store on the card.
- A new or restored outlet plan needs at least one active point in the sales user's scope. A plan covers the master once per sales user per ISO week. Switching points does not create a second plan. Plan exports leave the outlet's destination blank. Visit exports show the recorded point and leave unknown historical locations blank.
- Placing a plan locks the affected sales' user rows for the transaction (web, import, API, register conversion). Plans are never locked across a whole divisi.
- Visit detail: monitors see a visit when they cover where it took place (the point recorded at check-in) or the sales who made it. Other viewers get the snapshot reduced to id and name.
- Live Visit reports count distinct outlet masters reached (`unique_outlets`) and valid activities (`total_activities`). Existing plan targets and KPI rules stay in effect.
- Personal and team summaries also show distinct visited Register prospects that remain unlinked (`unique_prospects`). Matching or converting a prospect removes it from this count. `active_details` counts the currently active, visible points of active masters visited during the selected period.
- `new_outlets` counts only approved NOOs that created customers. `added_details` counts approved additional points, including redirected NOOs. Both use the requester's sales scope and the date of final approval, even in a week without visits. These four summary fields are shown in SAM Web and SAM App. The spreadsheet columns are unchanged.
- A NOO matched to an existing customer (REDIRECT or DUPLICATE) is no longer a prospect from the moment of the match, even while the redirected request waits. `/visit/targets`, plan creation (single and bulk), check-in and the SAM Web target choices refuse it, and the register cannot be confirmed or re-typed again. Its visits, check-out, and plans moved to the master stay.
- SAM Web Outlet lists a master once when the admin covers any of its points. Address, district, GPS, radius, photos, video, region, cluster and status in the list, view, region filter and export come from a covered point, never from the master's copy of the primary point. Master edit, delete and restore still need every point, and master archives stay hidden from admins who do not cover the primary point.
- Plan Visit shows why a plan needs review. Merged prospect plans show as Digabung: they cannot be edited, no visit realizes them, and the dashboard and plan exports do not count them as due. Giving a plan to another sales or target recomputes its review flag.
- The SAM Web visit form asks for the point (toko or cabang) of a new or re-targeted outlet visit. It offers only active points that both the sales and the admin cover, picks one only when it is the only choice, and saves the point's snapshot. Edits that keep the target and point keep the recorded snapshot. Visit view and exports show the recorded point.
- `actions.can_reapply` is true on the requester's own rejected or cancelled non-NOO request that has not been sent again and that they can still submit. `source_request_id` must name such a request with the same type, outlet and point. A request is reapplied once (`already_reapplied`, 409).
- A store found closed on a visit is an ordinary visit with check-in, check-out and a report. Closing is only CLOSE_DETAIL or CLOSE_OUTLET. The table `outlet_observations` and the column `outlet_requests.observation_id` are left from an earlier design, hold nothing and are used by no code.

## Field work before approval

- A new point (Tambah Titik) can be visited as soon as it is submitted, and a moving point (Pindah Toko) at its old and its new address. Such a visit keeps a link to the request. A rejected point takes no more visits.
- Data the outlet does not have yet (address, district, GPS, owner, phone, photos, video) is stored at once. Changing a value that is already set waits for approval. A move only completes photos and video this way, and its approver still sees them in the request.
- Tambah Titik and Pindah Toko need four photos (shop sign, front, left, right) and a video of the new place. Drafts may lack them.
- LEAD, NOO, an upgrade without a stored video, and the SAM Web register form need a store video. SAM App releases up to 2.8.2 cannot record one and are exempt.
- An approval step of a role outside the reporting line, such as AR - BADAN USAHA, that waits longer than two days can also be decided by the roles above it.
- An outlet is visited once a day per sales. Its main point and branches count as one, so a new branch of an outlet visited today can be visited from tomorrow.

## Who decides, and how they hear about it

- NOO stays with AR: `Confirm:Register`, then `Approve:Register`.
- Every other request goes to the requester's TM (`users.tm_id`). The TM needs no permission, and the outlet may lie outside the TM's own area. After each two days without a decision the next TM up may decide as well, and after the last one AR (`Approve:OutletRequest`) too. The role of the TM does not matter, because the structure differs per badan usaha and divisi: an ASM can report to another ASM. A TM who left is skipped. A requester without a TM, or who is their own TM, goes straight to AR. The line is read at the moment it matters, so a TM who is set or replaced later takes over the requests that still wait.
- A rule in **Jalur Persetujuan** replaces this for its request type, badan usaha and divisi. Its superior roles follow the same line: an ASM step goes to the requester's own ASM, not to every ASM in the area. A requester without a superior at that level goes to the next one up. A level is left out when the requester stands at or above it, when nobody in the line reaches it, or when the same person also decides the next step. If the last step has nobody, AR decides it. The two-day rule applies to each of these steps.
- A rule that ends at the requester's own level, such as only ASM for a request of an ASM, takes effect at once. The request is stored as approved by the requester with the note "Diputuskan sendiri", and their superiors can open it. A NOO never ends this way, since AR sets its code and limit. Without a rule nobody decides their own request.
- Superiors see the requests of their team that have a step of the reporting line, wherever the outlet is. Requests that only AR and other roles outside the line decide, such as a NOO without a rule, stay limited to the viewer's own area.
- When a requester leaves (their user is deleted), a waiting request stays with the same people. One that was returned to them goes back to whoever returned it at the next `outlet-requests:ask-deciders` run, because nobody else can correct it. It can then be approved or rejected, but not returned again (`requester_left`).
- The step shows the names of those who can decide now, in SAM Web and in SAM App.

| Notification | To | Bell | Push | WhatsApp |
| --- | --- | --- | --- | --- |
| Perlu persetujuan | who can decide now | yes | yes | yes |
| Belum diputuskan | the next in line, after two days | yes | no | no |
| Perlu diperbaiki | requester | yes | yes | yes |
| Ditolak | requester | yes | yes | yes |
| Disetujui, Dialihkan, Duplikat | requester | yes | yes | no |

- The bell is in SAM App (Home) and SAM Web. A notification that asks for work stays unread until the request moves on, no matter how often it is opened. When one person decides, it closes for everyone who was asked. **Bersihkan** and **Tandai semua sudah dibaca** in the SAM Web bell leave it in place.
- There are no reminders. A request rings once for each person who has to act on it from the start. Whoever may decide only because it has waited finds it in the bell, without a push or a WhatsApp message.
- `outlet-requests:ask-deciders` runs every hour between 07:00 and 18:00. It adds the bell entry for everyone who may decide by then and has none yet: the next in line (silently), a new TM, or somebody whose notification got lost, the requester of a returned request included. It closes what no longer waits for someone, such as the notification of a former TM. Running it again sends nothing twice.
- Push needs SAM App 3.0.0 or a new sign-in. A phone rings only for the account that used it last, and signing out stops it.
- Each user can turn WhatsApp off in SAM App (Profile, Notifikasi WhatsApp) or in the SAM Web profile. The switch shows only with a verified number. Bell and push stay on.
- Super admins are asked only when they are the TM or when nobody else can decide. Whoever causes an event gets no push or WhatsApp about it.
- Adopting old NOOs sends nothing.

## Release order

1. Allow requests of at least 64 MB in PHP (`upload_max_filesize`, `post_max_size`) and the web server. Then deploy SAM Web and run the migrations.
2. Distribute SAM App 3.0.0.
3. Raise `MOBILE_MIN_APP_VERSION` to 3.0.0 once it is in the stores. Until then older releases can register without a video.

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
