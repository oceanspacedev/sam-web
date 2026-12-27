# SAM API Documentation

Dokumen ini dibuat dari kode yang ada di repo, terutama `routes/api.php`, controller API, FormRequest, JsonResource, handler exception, dan schema tabel aktual via Laravel `Schema::getColumnListing`. Jangan menambah field request/response di client kalau tidak tercantum di dokumen ini atau di source code terkait.

Base path API adalah `/api`. Contoh path di dokumen ditulis tanpa domain, misalnya `POST /api/login`.

## Auth, Format, Error

Semua endpoint dalam group `auth:sanctum` membutuhkan header:

```http
Authorization: Bearer <access_token>
Accept: application/json
```

Endpoint publik saat ini:

| Method | Path |
|---|---|
| POST | `/api/login` |
| POST | `/api/login/whatsapp/request-otp` |
| POST | `/api/login/whatsapp/verify-otp` |
| POST | `/api/notif` |
| POST | `/api/test-upload` |

Mayoritas response sukses memakai envelope:

```json
{
  "meta": {
    "code": "integer",
    "status": "success",
    "message": "string"
  },
  "data": "mixed",
  "errors": null
}
```

Catatan pagination: endpoint list yang langsung mengembalikan Laravel `JsonResource::collection($paginator)` dapat menambahkan top-level `links` dan field pagination bawaan Laravel di `meta`, selain `meta.pagination` custom dari controller.

Validation error dari Laravel:

```json
{
  "meta": {
    "code": 422,
    "status": "error",
    "message": "Validation error"
  },
  "data": null,
  "errors": {
    "field": ["message"]
  }
}
```

Custom API error memakai envelope yang sama dengan `meta.status = "error"`. Authentication error memakai `401` dan message `Unauthenticated. Please login again.`. Throttle error memakai `429` dan message `Too many requests. Please slow down.`.

Catatan exception:

| Status | Sumber |
|---|---|
| 400 | `BadRequestException` untuk business rule |
| 401 | auth gagal atau `UnauthorizedException` |
| 403 | `ForbiddenException` atau `abort(403, ...)` |
| 404 | `ResourceNotFoundException` atau `ModelNotFoundException` |
| 422 | validation, upload, runtime file error |
| 429 | throttle |
| 502 | kegagalan kirim OTP WhatsApp |

## Resource Schema

Resource berikut adalah bentuk field response yang dipakai endpoint. Field relasi berbasis `whenLoaded` hanya muncul kalau controller meload relasinya.

### `UserResource`

Fields:

`id`, `username`, `nama_lengkap`, `role_id`, `tm_id`, `id_notif`, `profile_photo_path`, `profile_photo_url`, `whatsapp_number`, `nomor_whatsapp`, `whatsapp_verified_at`, `whatsapp_notifications` (bool).

Conditional fields:

`badan_usahas[]`, `divisis[]`, `regions[]`, `clusters[]` berisi item `{id, name}`. `role` berisi `{id, name, organizational_scope_level}`. `permissions` hanya muncul saat resource adalah user yang sedang login, berisi boolean:

`can_monitor_visit`, `can_manage_user`, `can_view_plan_visit_report`, `can_view_team_plan_visit_report`, `can_create_user`, `can_update_user`, `can_delete_user`, `can_manage_badan_usaha`, `can_manage_division`, `can_manage_region`, `can_manage_cluster`, `can_create_badan_usaha`, `can_update_badan_usaha`, `can_delete_badan_usaha`, `can_create_division`, `can_update_division`, `can_delete_division`, `can_create_region`, `can_update_region`, `can_delete_region`, `can_create_cluster`, `can_update_cluster`, `can_delete_cluster`.

### Organization Resources

`BadanUsahaResource`: `id`, `code`, `name`, `display_name`.

`DivisionResource`: `id`, `code`, `name`, `display_name`, `badanusaha_id`, conditional `badanusaha`.

`RegionResource`: `id`, `code`, `name`, `display_name`, `badanusaha_id`, `divisi_id`, conditional `badanusaha`, `divisi`.

`ClusterResource`: `id`, `code`, `name`, `display_name`, `badanusaha_id`, `divisi_id`, `region_id`, conditional `badanusaha`, `divisi`, `region`.

Relasi organisasi memakai bentuk `{id, code, name, display_name}`.

### `OutletCompactResource`

Fields: `id`, `kode_outlet`, `nama_outlet`, `status_outlet`, `latlong`, `radius`, conditional `badanusaha`, `divisi`, `region`, `cluster`.

### `OutletResource`

Fields:

`id`, `kode_outlet`, `nama_outlet`, `alamat_outlet`, `nama_pemilik_outlet`, `nomer_tlp_outlet`, `distric`, `poto_shop_sign`, `poto_depan`, `poto_kiri`, `poto_kanan`, `poto_ktp`, `video`, `limit`, `radius`, `latlong`, `last_reset_at`, `reset_count_yearly`, `status_outlet`.

Conditional fields: `badanusaha`, `region`, `cluster`, `divisi`.

`actions`: `can_reset`, `can_reset_location`, `can_delete`.

### `OutletChangeArchiveResource`

Fields: `id`, `outlet_id`, `kode_outlet`, `action`, `actor`, `old_values`, `new_values`, `changed_fields`, `restored_from_id`, `restored_by_user_id`, `restored_at`, `created_at`.

`actor`: `{id, name}`.

### `RegisterCompactResource`

Fields: `id`, `kode_outlet`, `nama_outlet`, `alamat_outlet`, `status`, `type`, `keterangan`, `distric`, `latlong`, `created_at`.

Conditional fields: `badanusaha`, `divisi`, `region`, `cluster`.

### `RegisterResource`

Fields:

`id`, `kode_outlet`, `nama_outlet`, `alamat_outlet`, `nama_pemilik_outlet`, `nomer_tlp_outlet`, `nomer_wakil_outlet`, `ktp_outlet`, `distric`, `poto_shop_sign`, `poto_depan`, `poto_kiri`, `poto_kanan`, `poto_ktp`, `video`, `latlong`, `radius`, `oppo`, `vivo`, `realme`, `samsung`, `xiaomi`, `fl`, `limit`, `status`, `type`, `keterangan`, `created_by_id`, `created_by`, `rejected_at`, `rejected_by_id`, `rejected_by`, `confirmed_at`, `confirmed_by_id`, `confirmed_by`, `approved_at`, `approved_by_id`, `approved_by`, `created_at`, `updated_at`.

Conditional fields: `region`, `cluster`, `badanusaha`, `divisi`.

`actions`: `can_confirm`, `can_reject`, `can_approve`.

### `VisitCompactResource`

Fields:

`id`, `tanggal_visit`, `user_id`, `visitable_type`, `visitable_id`, `outlet_id`, `register_id`, `tipe_visit`, `check_in_time`, `check_out_time`, `transaksi`, `durasi_visit`, `picture_visit_in`, `picture_visit_out`, `latlong_in`, `latlong_out`, `laporan_visit`.

Conditional fields: `visitable`, `outlet`, `register`, `user`.

### `VisitResource`

Fields:

`id`, `tanggal_visit`, `user_id`, `visitable_type`, `visitable_id`, `outlet_id`, `register_id`, `tipe_visit`, `latlong_in`, `latlong_out`, `check_in_time`, `check_out_time`, `laporan_visit`, `durasi_visit`, `picture_visit_in`, `picture_visit_out`, `transaksi`.

Conditional fields: `visitable`, `outlet`, `register`, `user`.

### `PlanVisitCompactResource`

Fields:

`id`, `user_id`, `visitable_type`, `visitable_id`, `outlet_id`, `register_id`, `target_type`, `target_type_label`, `type_register`, `register_type`, `target_badge_label`, `schedule_scope`, `period_start`, `period_end`, `schedule_week`, `schedule_year`, `tanggal_visit`.

Conditional fields: `visitable`, `outlet`, `register`.

### `PlanVisitResource`

Fields:

`id`, `tanggal_visit`, `user_id`, `visitable_type`, `visitable_id`, `outlet_id`, `register_id`, `schedule_scope`, `period_start`, `period_end`, `schedule_week`, `schedule_year`, `realized_at`, `realized_visit_id`, `is_realized`, `created_at`, `updated_at`.

Conditional fields: `user`, `visitable`, `outlet`, `register`, `realized_visit`.

### Raw `Register` Model

Beberapa workflow register mengembalikan model Eloquent `Register` mentah, bukan `RegisterResource`. Kolom tabel aktual:

`id`, `kode_outlet`, `badanusaha_id`, `divisi_id`, `nama_outlet`, `alamat_outlet`, `nama_pemilik_outlet`, `nomer_tlp_outlet`, `nomer_wakil_outlet`, `ktp_outlet`, `distric`, `region_id`, `cluster_id`, `poto_shop_sign`, `poto_depan`, `poto_kiri`, `poto_kanan`, `poto_ktp`, `video`, `oppo`, `vivo`, `realme`, `samsung`, `xiaomi`, `fl`, `latlong`, `limit`, `status`, `type`, `rejected_at`, `confirmed_at`, `approved_at`, `keterangan`, `tm_id`, `deleted_at`, `created_at`, `updated_at`, `created_by_id`, `rejected_by_id`, `confirmed_by_id`, `approved_by_id`.

## Authentication

### `POST /api/login`

Auth: public. Content-Type: `application/json`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `version` | yes | string, must be at least `2.1.0` by `version_compare` |
| `username` | yes | string |
| `password` | yes | string |
| `notif_id` | yes | string |

Output `200`: `meta.message = "Authenticated"`, `data = {access_token, token_type: "Bearer", user: UserResource}`, `errors = null`.

### `POST /api/logout`

Auth: required.

Input: none.

Output `200`: `meta.message = "Token Revoked"`, `data` is the return value of current token deletion, `errors = null`.

### `POST /api/login/whatsapp/request-otp`

Auth: public.

Input:

| Field | Required | Rule |
|---|---:|---|
| `whatsapp_number` | yes | normalized and validated by `WhatsAppNumber` |

Output `200`: `meta.message = "OTP berhasil dikirim."`, `data = {expires_in, masked_number}`.

Output `422`: custom validation envelope for invalid, unregistered, or inactive WhatsApp number.

Output `502`: `meta.message = "Gagal mengirim OTP WhatsApp."`, `data = null`.

### `POST /api/login/whatsapp/verify-otp`

Auth: public.

Input:

| Field | Required | Rule |
|---|---:|---|
| `whatsapp_number` | yes | normalized and validated by `WhatsAppNumber` |
| `otp` | yes | 6 digits after whitespace removal |
| `version` | no | if present, must be at least `2.0.0` |
| `notif_id` | no | string, saved to user notification id when present |

Output `200`: `meta.message = "Login berhasil."`, `data = {access_token, token_type: "Bearer", user: UserResource}`.

Output `422`: custom validation envelope for invalid OTP, invalid number, inactive number, or old version.

### `POST /api/user/whatsapp/request-otp`

Auth: required.

Input:

| Field | Required | Rule |
|---|---:|---|
| `whatsapp_number` | yes unless `nomor_whatsapp` is used | normalized and validated |
| `nomor_whatsapp` | alias | accepted as alias for `whatsapp_number` |

Output `200`: `meta.message = "OTP berhasil dikirim."`, `data = {expires_in, masked_number}`.

Output `422`: custom validation envelope for invalid number or number already used.

Output `502`: `meta.message = "Gagal mengirim OTP WhatsApp."`.

### `POST /api/user/whatsapp/verify-otp`

Auth: required.

Input:

| Field | Required | Rule |
|---|---:|---|
| `whatsapp_number` | yes unless `nomor_whatsapp` is used | normalized and validated |
| `nomor_whatsapp` | alias | accepted as alias for `whatsapp_number` |
| `otp` | yes | 6 digits after whitespace removal |

Output `200`: `meta.message = "WhatsApp berhasil diverifikasi."`, `data = UserResource`.

## Current User

### `GET /api/user`

Auth: required.

Input: none.

Output `200`: `meta.message = "Data profile user berhasil diambil"`, `data = {user: UserResource}`.

### `PUT /api/user`

Auth: required. Content-Type: `application/json`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `username` | no | string, max 255, no spaces, alpha dash, unique except current user |
| `nama_lengkap` | no | string, max 255 |
| `password` | no | nullable string, min 6 |

Output `200`: `meta.message = "Profil berhasil diperbarui"`, `data = UserResource`.

### `POST /api/user/photo`

Auth: required. Content-Type: `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `profile_photo` | yes | file image, mimes `jpg,jpeg,png,webp`, max 10240 KB |

Output `200`: `meta.message = "Foto profil berhasil diperbarui"`, `data = UserResource`.

### `PUT /api/user/notification-settings`

Changes only the fields that are sent and returns `UserResource`.

| Field | Required | Rules |
| --- | --- | --- |
| `whatsapp` | no | boolean, the user's own WhatsApp switch |
| `notif_id` | no | UUID, the OneSignal subscription id of this phone. It is taken away from any other account that had it |

### `GET /api/user/stats`

Auth: required.

Input: none.

Output `200`: `meta.message = "Statistik berhasil diambil"`, `data = {month, month_id, visit_count, noo_count, lead_count}`.

### `DELETE /api/user`

Auth: required.

Input: none.

Output `200`: `meta.message = "Akun berhasil dihapus"`, `data = null`.

## Notifications

About outlet requests and answers to support tickets, newest first.

### `GET /api/notifications`

Query: `cursor`, `per_page` (max 50, default 20), `filter=task` for open tasks only. `meta.pagination` has `per_page` and `next_cursor`: send it as `cursor` for the next page, `null` means that was the last one.

Each item: `id` (UUID), `notice` (`DECIDE`, `OVERDUE`, `REVISE`, `APPROVED`, `REJECTED`, `REDIRECTED`, `DUPLICATE`; `OVERDUE` comes without push or WhatsApp), `label` (the notice in words, e.g. `Perlu persetujuan`), `title` (the outlet), `body` (what is asked and by whom, or the reason), `outlet_request_id` or `support_ticket_id`, `status`, `created_at`. An answer to a support ticket has no `notice`.

| `status` | Meaning |
| --- | --- |
| `TODO` | a decision or correction that waits for this user |
| `DONE` | was a task and has been handled, by this user or somebody else |
| `UNREAD`, `READ` | only informs |

### `GET /api/notifications/summary`

`data.unread_count` counts `TODO` and `UNREAD`, `data.task_count` only `TODO`.

### `POST /api/notifications/{id}/read` and `POST /api/notifications/read-all`

Mark `UNREAD` as `READ` and return the summary. A `TODO` stays as it is until the request moves on.

## Bantuan

Visit Manual (`MANUAL_VISIT`) and Reset Outlet (`RESET_DETAIL`) are outlet requests:

| type | payload | other |
|---|---|---|
| `MANUAL_VISIT` | `visit_date` (Y-m-d, at most 7 days back), `check_in_time`, `check_out_time` (H:i, as read off the phone), `utc_offset` (minutes the phone is ahead of UTC, e.g. `480` for WITA; without it the times are WIB), `laporan_visit`, `transaksi` (`YES`/`NO`) | `reason` and at least one photo in `evidence[]` |
| `RESET_DETAIL` | `with_owner` (bool, also clears the owner data) | `reason` |

A manual visit is decided by the superior of its sales, or at once by whoever holds `Create:Visit`. Sending the same `client_request_id` again returns the same request, so the app may keep a report on the phone and send it when SAM is reachable.

A visit the sales already checked in to that day is completed with the reported check-out, so the report must name the same point (`422` with the point's name otherwise). A day that already has a finished visit to the outlet is refused, both when the report is sent and when it is approved.

### `GET /api/visit/manual-outlets`

The open outlets of the user with their open points, at most 1000: `id`, `kode_outlet`, `nama_outlet`, `details[]` (`id`, `name`, `alamat_outlet`). The app keeps the list on the phone, so a manual visit can be reported while SAM cannot be reached.

Helpdesk reads the same reports, see [helpdesk-integration.md](helpdesk-integration.md).

### `GET /api/help-reports`

All reports of the user, newest first (`page`, `per_page` up to 50). Row: `ref`, `outlet_request_id` or `support_ticket_id`, `type_label`, `title`, `status` (`open`, `in_progress`, `done`, `cancelled`), `status_label`, `needs_reporter`, `created_at`, `updated_at`.

### `POST /api/support-tickets`

`category` (`APP_PROBLEM`, `QUESTION`), `client_request_id` (uuid, sending it again returns the same ticket), `body`, optional `attachments[]` (jpg, png, pdf, at most 5 of 10 MB) and `device[app|os|model]`.

### `GET /api/support-tickets/{id}`

The ticket with its `messages`: `from_staff`, `author_name`, `body`, `attachments`, `created_at`. Only for its reporter.

### `POST /api/support-tickets/{id}/messages`

`client_request_id`, and `body` or `attachments[]`. Opens an answered or closed ticket again.

### `POST /api/support-tickets/{id}/close`

The reporter marks the problem as solved.

## User Management

Permissions are checked by Spatie/Filament permissions in controller.

### `GET /api/users`

Auth: required. Permission: `ViewAny:User`.

Query:

| Field | Required | Rule |
|---|---:|---|
| `search` | no | string, searches `nama_lengkap` and `username` |
| `per_page` | no | integer, min 1, max 100, default 25 |

Output `200`: `meta.message = "Daftar user berhasil diambil"`, `meta.pagination = {current_page, per_page, has_more_pages}`, `data = UserResource[]`.

### `GET /api/users/{id}`

Auth: required. Permission: `ViewAny:User`.

Output `200`: `meta.message = "Detail user berhasil diambil"`, `data = UserResource`.

### `POST /api/users`

Auth: required. Permission: `Create:User`. Content-Type: `application/json`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `username` | yes | string, unique, max 255, no spaces, alpha dash |
| `nama_lengkap` | yes | string, max 255 |
| `password` | yes | string, min 6 |
| `role_id` | yes | integer, exists in `roles.id` |
| `id_notif` | no | nullable string, max 255 |
| `badanusaha_ids` | conditional | nullable array of existing non-deleted badan usaha ids |
| `divisi_ids` | conditional | nullable array of existing non-deleted division ids |
| `region_ids` | conditional | nullable array of existing non-deleted region ids |
| `cluster_ids` | conditional | nullable array of existing non-deleted cluster ids |

Organizational ids are validated by rule when provided. Controller also enforces required assignments based on the target role scope after fallback resolution.

Output `200`: `meta.message = "User berhasil dibuat"`, `data = UserResource`.

### `PUT /api/users/{id}`

Auth: required. Permission: `Update:User`. Content-Type: `application/json`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `username` | no | string, max 255, no spaces, alpha dash, unique except route user |
| `nama_lengkap` | no | string, max 255 |
| `password` | no | nullable string, min 6 |
| `role_id` | no | integer, exists in `roles.id` |
| `id_notif` | no | nullable string, max 255 |
| `badanusaha_ids` | conditional | nullable array of existing non-deleted ids |
| `divisi_ids` | conditional | nullable array of existing non-deleted ids |
| `region_ids` | conditional | nullable array of existing non-deleted ids |
| `cluster_ids` | conditional | nullable array of existing non-deleted ids |

Output `200`: `meta.message = "User berhasil diupdate"`, `data = UserResource`.

### `DELETE /api/users/{id}`

Auth: required. Permission: `Delete:User`.

Input: none.

Output `200`: `meta.message = "User berhasil dihapus"`, `data = null`.

Business rule: deleting self returns `400` with message `Tidak dapat menghapus akun sendiri`.

## Outlet

### `GET /api/outlet`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `page` | no | integer, min 1 |
| `search` | no | string |
| `per_page` | no | integer, min 1, default 10, max effective 50 |
| `status_outlet` | no | one of `MAINTAIN`, `MAINTANCE`, `UNMAINTAIN`, `UNMAINTANCE`, `UNPRODUCTIVE` |
| `badanusaha_id` | no | integer, min 1 |
| `divisi_id` | no | integer, min 1 |
| `region_id` | no | integer, min 1 |
| `cluster_id` | no | integer, min 1 |
| `lat` | no | numeric |
| `lng` | no | numeric |

Output `200` without `lat/lng`: `meta.message = "berhasil"`, `meta.pagination = {current_page, per_page, total, last_page}`, `data = OutletCompactResource[]` when `compact=true`, otherwise `OutletResource[]`.

Output `200` with both `lat` and `lng`: same message, no pagination, `data = resource[]`.

### `GET /api/outlet/{id}`

Auth: required.

Output `200`: `meta.message = "berhasil"`, `data = OutletResource`.

### `POST /api/outlet/{id}`

Auth: required. Content-Type: `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `alamat_outlet` | no | nullable string, max 2000 |
| `nama_pemilik_outlet` | no | nullable string, max 255 |
| `nomer_tlp_outlet` | no | nullable string, max 50 |
| `latlong` | no | nullable string, regex `latitude,longitude` |
| `poto_shop_sign` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `poto_depan` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `poto_kanan` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `poto_kiri` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `poto_ktp` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `photo0` to `photo4` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `photos` | no | array, max 5 files |
| `photos.*` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `video` | no | file validated by `VideoMimeOrSignature`, max 51200 KB |

Output `200`: `meta.message = "Outlet berhasil diupdate"`, `meta.archive_id` may be null or integer, `data = OutletResource`.

### `PATCH /api/outlet/{id}/reset`

Auth: required. Permission/gate: outlet reset.

Input: none.

Output `200`: `meta.message = "Media outlet berhasil direset"`, `meta.archive_id`, `data = null`.

Business rule: reset cooldown 30 days, max 4 resets per year. Violations return `400` with data including reset timing/count fields.

### `PATCH /api/outlet/{id}/reset-location`

Auth: required. Permission/gate: outlet reset location.

Input: none.

Output `200`: `meta.message = "Lokasi outlet dan data pendukung berhasil direset"`, `data = {last_reset_at, reset_count_yearly, archive_id}`.

### `GET /api/outlet/{id}/archives`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `page` | no | integer, min 1 |
| `per_page` | no | integer, min 1, max 50, default 10 |

Output `200`: `meta.message = "Riwayat perubahan outlet berhasil diambil"`, `meta.pagination = {current_page, per_page, total, last_page}`, `data = OutletChangeArchiveResource[]`.

### `PATCH /api/outlet/{id}/archives/{archiveId}/restore`

Auth: required. Permission: `Reset:Outlet` or `Update:Outlet`.

Input: none.

Output `200`: `meta.message = "Data outlet berhasil direstore dari arsip"`, `meta.archive_id`, `meta.restored_from_id`, `data = OutletResource`.

### `DELETE /api/outlet/{id}`

Auth: required.

Input: none.

Output `200`: `meta.message = "Outlet berhasil dihapus"`, `data = null`.

## Visit

### `GET /api/visit`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `period` | no | one of `today`, `day`, `week`, `month`, default `today` |
| `date` | no | date |
| `year` | no | integer 2000 to 2100 |
| `month` | no | integer 1 to 12 |
| `week` | no | integer 1 to 53 |
| `date_from` | no | date |
| `date_to` | no | date, after or equal `date_from` |
| `per_page` | no | integer, min 1, max 100, default 25 |

Filter priority: `date_from/date_to`, then `year/month`, then `period`.

Output `200`: `meta.message = "fetch visit succes"`, `meta.pagination = {current_page, per_page, total, last_page, has_more_pages}`, `data = VisitCompactResource[]` or `VisitResource[]`.

### `GET /api/visit/monitor`

Auth: required. Permission: `ViewAny:Visit`.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `date` | no | date, default today |
| `per_page` | no | integer, min 1, max 100, default 50 |

Output `200`: `meta.message = "fetch monitoring visit success"`, `meta.pagination = {current_page, per_page, has_more_pages}`, `data = VisitCompactResource[]` or `VisitResource[]`.

### `GET /api/visit/{id}`

Auth: required.

Output `200`: `meta.message = "fetch visit detail success"`, `data = VisitResource`.

If user cannot monitor all visits, controller restricts detail to own visits.

### `GET /api/visit/targets`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `search` | no | string |
| `context` | no | one of `extracall`, `planned`, default `extracall` |
| `lat` | required with `lng` | numeric, between -90 and 90 |
| `lng` | required with `lat` | numeric, between -180 and 180 |
| `nearby_radius_km` | no | numeric, between 5 and 10, default 10 |
| `limit` | no | integer, min 1, max 100, default 10 |

Order: with `context=extracall` and both `lat` and `lng`, targets come nearest first. Without `search`, the list holds only targets within `nearby_radius_km`. With `search`, it holds the nearest matches at any distance, and matches without a usable `latlong` come last, by name. Otherwise targets are ordered by name.

Output `200`: `meta.message = "berhasil mendapatkan target visit"`, `data = target[]`.

Outlet target fields:

`id`, `type`, `target_type`, `target_type_label`, `kode`, `nama`, `latlong`, `alamat`, `distric`, `badanusaha`, `divisi`, `region`, `cluster`, `plan_visit_min_days`, `radius`.

Register target adds: `type_register`, `register_type`.

### `POST /api/visit/checkin`

Auth: required. Content-Type: `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `outlet_id` | yes unless `register_id` is sent | nullable integer, exists in `outlets.id`; prohibited if `register_id` is sent |
| `register_id` | yes unless `outlet_id` is sent | nullable integer, exists in `registers.id`; prohibited if `outlet_id` is sent |
| `picture_visit` | yes | image file `jpg,jpeg,png`, max 10240 KB |
| `latlong_in` | yes | string, regex `latitude,longitude` |
| `tipe_visit` | yes | one of `PLANNED`, `EXTRACALL` |

Output `200`: `meta.message = "Check-in berhasil"`, `data = VisitResource`.

The server sets the visit type. The visit is `PLANNED` when the sales rep has an unrealized daily plan for that target dated exactly on the visit date, or an unrealized weekly plan whose Monday–Sunday period contains that date. Other visits are `EXTRACALL`. A Monday visit leaves Friday’s daily plan open. The request still accepts either value for `tipe_visit`. Check-in also requires no active same-day visit. Approved or rejected registers cannot be visited as register targets, and LEAD visits are limited to four per month.

### `POST /api/visit/{id}/checkout`

Auth: required. Content-Type: `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `latlong_out` | yes | string, regex `latitude,longitude` |
| `laporan_visit` | yes | string, max 3000 |
| `picture_visit` | yes | image file `jpg,jpeg,png`, max 10240 KB |
| `transaksi` | yes | one of `YES`, `NO` |

Output `200`: `meta.message = "Check-out berhasil"`, `data = VisitResource`.

## Plan Visit

### `GET /api/planvisit`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `period` | no | one of `today`, `day`, `week`, `month`, default `today` |
| `date` | no | date |
| `date_from` | no | date |
| `date_to` | no | date, after or equal `date_from` |
| `bulan` | no | integer 1 to 12 |
| `tahun` | no | integer 2000 to 2100 |
| `month` | no | integer 1 to 12 |
| `year` | no | integer 2000 to 2100 |
| `week` | no | integer 1 to 53 |
| `per_page` | no | integer, min 1, max 100, default 100 |

Filter priority: `bulan/tahun` or `month/year` without `week`, then `date_from/date_to`, then `period`.

Output `200`: `meta.message` can be `"berhasil"` or `"ok"` depending branch, `meta.pagination = {current_page, per_page, total, last_page, has_more_pages}`, `data = PlanVisitCompactResource[]` or `PlanVisitResource[]`.

### `POST /api/planvisit`

Auth: required. Content-Type: `application/json`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `tanggal_visit` | yes | date |
| `outlet_id` | yes unless `register_id` is sent | nullable integer, exists in `outlets.id`; prohibited if `register_id` is sent |
| `register_id` | yes unless `outlet_id` is sent | nullable integer, exists in `registers.id`; prohibited if `outlet_id` is sent |

Output `200`: `meta.message = "berhasil"`, `data = PlanVisitResource`.

Business rules include min plan day from system settings, register visit permission, and **one plan per target per ISO week** (below).

#### One plan per target per week

A sales holds at most one active plan per target (outlet or LEAD/NOO) per ISO week (Monday–Sunday, Asia/Jakarta): one weekly plan for that week, or one daily plan on one day of it. A soft-deleted plan does not hold the week. The same rule applies to `POST /api/planvisit/bulk`, the admin web form and the Excel import.

Output `400` when the week is already taken (also for the exact same day and scope):

```json
{
  "meta": {
    "code": 400,
    "status": "error",
    "message": "TOKO SENTOSA sudah punya plan Selasa 24 Nov. 1 outlet hanya 1 plan per minggu — hapus plan itu dulu kalau mau ganti hari."
  },
  "data": {
    "reason": "plan_week_conflict",
    "existing_plan": {
      "id": 123,
      "schedule_scope": "daily",
      "period_start": "2026-11-24",
      "period_end": "2026-11-24",
      "date_label": "Selasa 24 Nov"
    }
  },
  "errors": null
}
```

`meta.message` includes the target name and is ready to show. `existing_plan.date_label` gives the daily date or weekly range for a badge. Use `data.reason` to identify the error. Bulk returns target-specific reasons in `data.failed[]` with the same message and details. Display the message directly, since the target name is already included.

To show "already planned this week" before posting, read the week with `GET /api/planvisit?period=week&date=<any day of the week>` (or `week` + `tahun`) and look for the target's `visitable_type` + `visitable_id`; both daily and weekly plans of the week are returned.

#### No plan for a target already visited that week

A plan cannot be created, restored or moved into an ISO week in which the sales already has an **active** visit (any type, counted by `tanggal_visit`) to the same target. A soft-deleted visit does not block. A plan that existed before the visit stays and is realized by it. Same paths as above (single, bulk, admin web, import).

Output `400`:

```json
{
  "meta": {"code": 400, "status": "error", "message": "TOKO SINAR PHONE sudah dikunjungi Senin 23 Nov. Plan untuk outlet ini bisa dibuat mulai minggu depan."},
  "data": {"reason": "visited_this_week", "visit": {"id": 456, "tanggal_visit": "2026-11-23", "date_label": "Senin 23 Nov"}},
  "errors": null
}
```

In bulk, the refused target appears in `data.failed[]` with `message`, `reason: "visited_this_week"` and `visit`. An existing realized plan returns `visited_this_week` with the realizing visit. A legacy realization without a linked visit can return a null visit ID and the recorded realization date.

For a closed weekly request, bulk returns one `data.weekly_cutoff` object with `reason: "weekly_cutoff"`, `message`, `period_start`, `earliest_period_start`, and `blocked_count`. `data.failed[]` still lists independent target errors such as an existing plan or a prior visit. `failed_count` includes both the individual errors and the targets blocked only by the cutoff. A single request blocked by the cutoff returns HTTP 400 with the message and the same reason and period fields.

A visit becomes `PLANNED` and realizes the plan when it matches an open daily plan on the exact date or an open weekly plan covering the date for the same sales rep and target. If legacy data has several active plans for that target in the week, the same visit realizes them together. After a `PLANNED` visit, further visits to that target in the same ISO week are `EXTRACALL`.

### `DELETE /api/planvisit/{id}`

Auth: required.

Input body: none. `{id}` must be a numeric plan visit id.

Output `200`: `meta.message = "berhasil"`, `data = 1`.
Output `404`: `meta.status = "error"`, `meta.message = "Plan visit tidak ditemukan"`, `data = null`, `errors = null`.
Output `400`: `meta.status = "error"`, `meta.message = "Plan visit mingguan tidak dapat dihapus"`, `data = null`, `errors = null`.

Business rules: plan visit must belong to the authenticated user. Weekly plan visits cannot be deleted through this endpoint.

### `GET /api/planvisit/report`

Weekly Live Visit report of the authenticated user (own numbers only). Auth: required. Permission: `ViewAny:PlanVisit` (`permissions.can_view_plan_visit_report`).

Query:

| Field | Required | Rule |
|---|---:|---|
| `week` | no | integer 1 to 53, ISO week number; must exist in the year |
| `year` | no | integer 2000 to 2100, ISO week-year; default the current ISO year when `week` is sent |
| `tahun` | no | alias of `year` |
| `date` | no | calendar date `YYYY-MM-DD`, read in Asia/Jakarta; reports the week that contains it (used when `week` is not sent). A timestamp or an offset (`2027-01-03T17:00:00Z`) is rejected with `422` |

Without parameters the current week is reported. `user_id` and `cluster_id` are neither used nor validated here: whatever they hold, the response is the caller's own report.

How it counts (all dates in `timezone`, the week is Monday 00:00 to the next Monday 00:00):

- Three report rules come from the admin Settings > System Settings, section "Plan mingguan & laporan plan visit", and are resolved per sales like H+N: each field from the nearest level of the sales' organisation (Cluster, then Region, Divisi, Badan Usaha, Global) that sets it, else the system default. The rules are whether LEAD/NOO count (default yes), the status minimums (default Tercapai 90, Siap-siap 70) and the porsi plan minimums (default green 70, amber 50). A sales' organisation is the most specific unit the sales is assigned to (cluster, else region, else divisi, else badan usaha), and the path above it comes from that unit. With several units on that level, the lowest id wins.
- A dealer is the pair `(visitable_type, visitable_id)`; LEAD/NOO targets count as dealers unless the sales' "LEAD/NOO dihitung di laporan" rule is off.
- `total_plan` = distinct dealers with an active daily or weekly plan whose `period_start` falls in the week.
- `plan_tervisit` = distinct dealers counted in `total_plan` that also have an active `PLANNED` visit dated in the week.
- `plan_tidak_tervisit` = `max(0, total_plan - plan_tervisit)`. `extracall` = distinct dealers with an active `EXTRACALL` visit dated in the week. A dealer can count in both visit categories.
- `week.locked_at` is the next Monday at 00:00 Asia/Jakarta. `week.locked` becomes true at that boundary. Sementara and Final describe the week’s date status. The report always uses active rows. The weekly plan creation deadline is the sales' "Batas buat plan mingguan" setting (default Wednesday 17:00), resolved per sales the same way; it applies to weekly plan creation from the app, the admin form and the Excel import, and does not affect the report.
- `persen_plan_visit = plan_tervisit / total_plan`, `persen_extracall = extracall / total_plan`, `porsi_plan = plan_tervisit / (plan_tervisit + extracall)`; whole numbers, each rounded once from the exact ratio, half up (5/13 is `38`, 17/19 is `89`), `null` when the denominator is zero. Clients show them as they are and never round again; the admin page and the Excel export show the same values.
- `status` = `{key, label, color}` from the sales' status minimums applied to `persen_plan_visit` (default: `tercapai` >= 90 `success`, `siap_siap` 70 to 89 `warning`, `perlu_perhatian` below 70 `danger`). Keys, labels and colours are fixed; only the two minimums are configurable. The admin form keeps each warning minimum strictly below its success minimum; if a later change on a higher level meets a lower level's own value, the warning minimum is used as success − 1. It is decided on the whole number that is returned, so under the defaults a `persen_plan_visit` of 90 is always `tercapai`; `null` when there is no plan. `color` is the threshold's colour token.
- `porsi_color` = colour token of `porsi_plan` from the sales' porsi minimums (default `success` >= 70, `warning` 50 to 69, `danger` below 50); `gray` when `porsi_plan` is `null`.
- `kunjungan_per_hari` always has seven days (Senin to Minggu); `total` = distinct dealers visited that day, planned or not, so the days can sum to more than the weekly unique total. `total_kunjungan` is their sum.
- A visit counts when it is active and its `tanggal_visit` is in the week. "From check-in" means no check-out is needed. A visit an admin recorded on the web panel with an empty `check_in_time` counts too, as it does everywhere else in the system. The unvisited list uses the same rule.

Output `200`:

```json
{
  "meta": { "code": 200, "status": "success", "message": "Laporan live visit berhasil diambil" },
  "data": {
    "week": { "week": 50, "year": 2026, "start": "2026-12-07", "end": "2026-12-13", "label": "Week 50 · 7 – 13 Des 2026", "locked": false, "locked_at": "2026-12-14T00:00:00+07:00" },
    "timezone": "Asia/Jakarta",
    "current_week": { "week": 50, "year": 2026 },
    "as_of": "2026-12-09T10:00:00+07:00",
    "user": { "id": 12, "username": "abdurachim", "nama_lengkap": "ABDURACHIM NR" },
    "summary": {
      "total_plan": 30,
      "plan_tervisit": 25,
      "plan_tidak_tervisit": 5,
      "extracall": 7,
      "persen_plan_visit": 83,
      "persen_extracall": 23,
      "porsi_plan": 78,
      "porsi_color": "success",
      "status": { "key": "siap_siap", "label": "Siap-siap", "color": "warning" }
    },
    "kunjungan_per_hari": [
      { "date": "2026-12-07", "day": "Senin", "total": 3 },
      { "date": "2026-12-08", "day": "Selasa", "total": 6 },
      { "date": "2026-12-09", "day": "Rabu", "total": 7 },
      { "date": "2026-12-10", "day": "Kamis", "total": 6 },
      { "date": "2026-12-11", "day": "Jumat", "total": 7 },
      { "date": "2026-12-12", "day": "Sabtu", "total": 7 },
      { "date": "2026-12-13", "day": "Minggu", "total": 0 }
    ],
    "total_kunjungan": 36,
    "plan_belum_tervisit": [
      { "target_type": "outlet", "id": 123, "kode_outlet": "D0123", "nama_outlet": "CELL MART SUMBER", "distric": "Cirebon Kab." }
    ]
  },
  "errors": null
}
```

`plan_belum_tervisit` lists all dealers with an active plan and no PLANNED visit that week, sorted by name. Its length equals `plan_tidak_tervisit`. The list is unpaginated; `target_type` is `outlet` or `register`. `kode_outlet`, `nama_outlet` and `distric` are nullable: a dealer that was permanently removed is still listed (last), with these three `null`.

Output `403`: the role lacks `ViewAny:PlanVisit`. Output `422`: invalid `week`, `year` or `date`.

### `GET /api/planvisit/report/team`

Weekly Live Visit report of every sales inside the caller's organizational scope. Auth: required. Permission: `View:LaporanPlanVisit` (`permissions.can_view_team_plan_visit_report`).

Query: `week`, `year`/`tahun`, `date` as above, plus:

| Field | Required | Rule |
|---|---:|---|
| `cluster_id` | no | integer >= 1, exists in `clusters.id`; only sales assigned to that cluster |
| `user_id` | no | integer >= 1; only that sales. A user outside the caller's scope gives an empty report |

An empty filter value means no filter; `0`, a negative or a non-numeric value is rejected with `422`.

One row per sales that has a plan or a visit in the week, highest `persen_plan_visit` first. `summary` is the sum of the rows (a dealer planned by two sales counts once for each).

Each row is counted and coloured with its own sales' rules: LEAD/NOO, and `status`/`porsi_color` thresholds. The `summary` status and `porsi_color` use the caller's own resolved rules, or the Global level when the caller has no organisation assignment. So in a team whose regions use different rules, a row and the summary can colour the same percentage differently. The Excel export fills each row's `(%) PLAN VISIT` cell with that sales' status colour, and a note on the cell gives the status and the porsi plan colour.

Output `200`:

```json
{
  "meta": { "code": 200, "status": "success", "message": "Laporan live visit tim berhasil diambil" },
  "data": {
    "week": { "week": 50, "year": 2026, "start": "2026-12-07", "end": "2026-12-13", "label": "Week 50 · 7 – 13 Des 2026", "locked": false, "locked_at": "2026-12-14T00:00:00+07:00" },
    "timezone": "Asia/Jakarta",
    "current_week": { "week": 50, "year": 2026 },
    "as_of": "2026-12-09T10:00:00+07:00",
    "filters": { "cluster_id": null },
    "summary": {
      "sales_count": 3, "total_plan": 90, "plan_tervisit": 70, "plan_tidak_tervisit": 20, "extracall": 29,
      "persen_plan_visit": 78, "persen_extracall": 32, "porsi_plan": 71, "porsi_color": "success",
      "status": { "key": "siap_siap", "label": "Siap-siap", "color": "warning" }
    },
    "rows": [
      {
        "user": { "id": 11, "username": "tedy.b", "nama_lengkap": "TEDY BRAMASTA" },
        "atasan": { "id": 4, "nama_lengkap": "ASM SUPERVISOR" },
        "clusters": [ { "id": 7, "name": "CSW1" } ],
        "total_plan": 30, "plan_tervisit": 30, "plan_tidak_tervisit": 0, "extracall": 2,
        "persen_plan_visit": 100, "persen_extracall": 7, "porsi_plan": 94, "porsi_color": "success",
        "status": { "key": "tercapai", "label": "Tercapai", "color": "success" },
        "kunjungan_per_hari": { "senin": 6, "selasa": 3, "rabu": 4, "kamis": 6, "jumat": 3, "sabtu": 4, "minggu": 0 }
      }
    ]
  },
  "errors": null
}
```

`atasan` comes from `users.tm_id` and is `null` when it is empty. The admin page Laporan > Live Visit shows the same numbers and exports them to Excel. A Sementara report downloads as `laporan-live-visit-{year}-W{week}-sementara.xlsx` with `PLAN WEEK n (SEMENTARA)` in column E. Final uses `laporan-live-visit-{year}-W{week}.xlsx` with `PLAN WEEK n` in column E.

Output `403`: the role lacks `View:LaporanPlanVisit`. Output `422`: invalid `week`, `year`, `date`, `cluster_id` or `user_id`.

The permission is granted per role in the admin panel: Settings > Roles > edit the role > tab Pages > "Laporan Live Visit".

## Registers

### `GET /api/registers`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `per_page` | no | integer, min 1, max 100 |

Output `200`: `meta.message = "fetch register success"`, `data = RegisterCompactResource[]` or `RegisterResource[]`. If `per_page` is present, `meta.pagination = {current_page, per_page, total, last_page, has_more_pages}`.

### `GET /api/registers/all`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `search` | no | string, searches `nama_outlet`, `kode_outlet`, `distric` |
| `status` | no | one of `lead`, `pending`, `confirmed`, `approved`, `rejected` |
| `per_page` | no | integer, min 1, max 100 |

Output `200`: same shape as `GET /api/registers`.

### `GET /api/registers/pending`

Auth: required.

Query:

| Field | Required | Rule |
|---|---:|---|
| `compact` | no | boolean, default true |
| `per_page` | no | integer, min 1, max 100 |

Output `200`: `meta.message = "fetch register success"`, `data = RegisterCompactResource[]` or `RegisterResource[]`. Includes pagination only when `per_page` is sent.

### `GET /api/registers/{id}`

Auth: required.

Output `200`: `meta.message = "berhasil"`, `data = RegisterResource`.

### `POST /api/registers/leads`

Auth: required. Content-Type: `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `nama_outlet` | yes | string, max 255 |
| `alamat_outlet` | yes | string |
| `nama_pemilik` | yes | string, max 255 |
| `nomer_pemilik` | yes | string, max 50 |
| `nomer_perwakilan` | no | nullable string, max 50 |
| `distric` | yes | string, max 255 |
| `latlong` | yes | string, regex `latitude,longitude` |
| `oppo` | yes | integer, min 0, max 99 |
| `vivo` | yes | integer, min 0, max 99 |
| `samsung` | yes | integer, min 0, max 99 |
| `xiaomi` | yes | integer, min 0, max 99 |
| `realme` | yes | integer, min 0, max 99 |
| `fl` | yes | integer, min 0, max 99 |
| `ktpnpwp` | no | nullable string, max 255 |
| `badanusaha_id` | conditional | nullable integer, existing non-deleted badan usaha |
| `divisi_id` | conditional | nullable integer, existing non-deleted division |
| `region_id` | conditional | nullable integer, existing non-deleted region |
| `cluster_id` | conditional | nullable integer, existing non-deleted cluster |
| `bu` | conditional | nullable string, max 255, code/name fallback |
| `div` | conditional | nullable string, max 255, code/name fallback |
| `reg` | conditional | nullable string, max 255, code/name fallback |
| `clus` | conditional | nullable string, max 255, code/name fallback |
| `photo0` to `photo3` | no | image file `jpg,jpeg,png`, max 10240 KB |
| `video` | yes | file validated by `VideoMimeOrSignature`, max 51200 KB. Optional for `X-App-Version` up to 2.8.2 or without that header |
| `client_request_id` | no | UUID, one per form content. Sending the same one again returns the first answer and stores nothing |
| `replaces_request_ids[]` | no | UUIDs, at most 20. `client_request_id` of earlier sends of this store that got no answer before the form was changed. Those that arrived are withdrawn (request `CANCELLED`, registration deleted) and this one is stored. `409` with `data.reason = "registration_handled"` and nothing stored when one of them was already worked with: confirmed, decided, sent back, matched, planned or visited |
| `attributes[<key>]` | per attribute | custom register attributes, see `GET /api/register-attributes` |

Controller requires complete organizational hierarchy after resolving request values and current user defaults.

Custom attributes are resolved from the final hierarchy and register type (each attribute is `hidden`, `optional` or `required` per type: LEAD is a prospect, NOO is complete), then validated per definition: `number` → integer within `min`/`max`; `select` → one of `options`; `boolean` → boolean; `date` → `Y-m-d`; `image` → image file `jpg,jpeg,png,webp`, max 10240 KB; `text`/`textarea` → string, length within `min`/`max` (default max 255 / 2000). Errors use the key `attributes.<key>`. Values are stored as a snapshot in `registers.custom_attributes` and copied to `outlets.custom_attributes` on approval.

`required` is only enforced for requests that support attributes: the app sends the `X-App-Version` header (or any `attributes[...]` value). A request without both, i.e. an older app release that cannot show the attributes, is validated as if every attribute were optional, so it keeps submitting as before. This applies to leads, NOOs and upgrades.

Output `200`: `meta.message = "berhasil menambahkan LEAD " + nama_outlet`, `data = null`.

### `POST /api/registers/noos`

Auth: required. Content-Type: `multipart/form-data`.

Input: same as lead, except `ktpnpwp` is required and `photo0` to `photo4` are accepted.

Output `200`: `meta.message = "berhasil menambahkan register " + nama_outlet`, `data = null`.

### `PATCH /api/registers/{id}/upgrade`

Auth: required. Content-Type: `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `id` | from route | required integer, exists in `registers.id` |
| `noktp` | yes | string, max 20 |
| `photo` | yes | image file `jpg,jpeg,png`, max 10240 KB |
| `video` | conditional | required while the lead has no stored video, same file rule and app version exemption as for a lead |

Output `200`: `meta.message = "berhasil menambahkan Lead " + request nama_outlet`, `data = null`.

| `attributes[<key>]` | per attribute | NOO custom attributes (`GET /api/register-attributes?register_id=<id>&type=NOO`) |

Values stored while the register was a LEAD are kept and satisfy `required`; only missing NOO attributes must be sent. Sent values replace stored ones. Errors use `attributes.<key>`; the register stays LEAD when validation fails.

Note: controller message uses `request->nama_outlet`, but `UpgradeLeadRequest` does not validate `nama_outlet`.

Business rule: target register must have `type = LEAD`; controller changes it to `NOO`.

### `PATCH /api/registers/{id}/confirm`

Auth: required. Authorization policy: `confirm`.

Input JSON:

| Field | Required | Rule |
|---|---:|---|
| `id` | yes | integer, exists in `registers.id`; current FormRequest expects this in the body |
| `status` | yes | one of `CONFIRMED`, `PENDING` |
| `limit` | yes | integer, min 0 |
| `kode_outlet` | yes | string, max 50, no whitespace |

Output `200`: `meta.message = "berhasil update"`, `data = raw Register model`.

Business rules: register must be `type = NOO` and current status must be `PENDING`.

### `PATCH /api/registers/{id}/approve`

Auth: required. Authorization policy: `approve`.

Input JSON:

| Field | Required | Rule |
|---|---:|---|
| `id` | yes | integer, exists in `registers.id`; current FormRequest expects this in the body |
| `status` | yes | exactly `APPROVED` |
| `duplicate_resolution` | no | one of `branch`, `override`, `reject`; default `branch` |

Output `200`: `meta.message = "berhasil update"`, `meta.outlet_id`, `meta.duplicate_resolution`, `meta.final_kode_outlet`, `meta.archive_id`, `data = raw Register model`.

Business rules: register must be `type = NOO`, status must be `CONFIRMED`, and `kode_outlet` must exist before approval.

### `PATCH /api/registers/{id}/reject`

Auth: required. Authorization policy: `reject`.

Input JSON:

| Field | Required | Rule |
|---|---:|---|
| `id` | yes | integer, exists in `registers.id`; current FormRequest expects this in the body |
| `status` | yes | exactly `REJECTED` |
| `alasan` | yes | string, max 500 |

Output `200`: `meta.message = "berhasil update"`, `data = raw Register model`.

Business rules: register must be `type = NOO`; already `APPROVED` or `REJECTED` registers cannot be rejected again.

### `GET /api/register-attributes`

Auth: required. Replaces the removed `GET /api/divisions/{id}/register-fields`.

Custom register attributes configured inline on System Settings. Attributes from every level of the hierarchy (global → badan usaha → division → region → cluster) are merged by `key`; a more specific level overrides an inherited attribute, and an inactive override hides it.

Query:

| Field | Required | Rule |
|---|---:|---|
| `register_id` | no | integer; a register visible to the user, its hierarchy replaces the four ids below (used for the LEAD → NOO upgrade) |
| `badanusaha_id` | no | integer |
| `divisi_id` | no | integer |
| `region_id` | no | integer |
| `cluster_id` | no | integer |
| `type` | no | `LEAD` or `NOO` (default `NOO`); attributes `hidden` for the type are left out and `is_required` is resolved for it |

Output `200`: `meta.message = "berhasil"`, `data` ordered by `sort_order`:

```json
[
  {
    "key": "lama_usaha",
    "label": "Lama Usaha",
    "type": "text | textarea | number | select | boolean | date | image",
    "options": [],
    "is_required": true,
    "applies_to": "both",
    "placeholder": null,
    "helper_text": null,
    "suffix": "tahun",
    "min": 0,
    "max": 100,
    "sort_order": 1
  }
]
```

`RegisterResource.custom_attributes` returns the stored values as `[{ key, label, type, value, suffix, display_value }]`; for `image`, `value` is the storage path and `display_value` the file URL.

## Master Data

All endpoints below require auth.

### `GET /api/badanusaha`

Input: none.

Output `200`: `meta.message = "berhasil"`, `data = BadanUsahaResource[]`.

### `GET /api/divisi`

Query:

| Field | Required | Rule |
|---|---:|---|
| `bu` | no | badan usaha id, code, or name |

Output `200`: `meta.message = "berhasil"`, `data = DivisionResource[]`.

### `GET /api/region`

Query:

| Field | Required | Rule |
|---|---:|---|
| `bu` | no | badan usaha id, code, or name |
| `div` | no | division id, code, or name |

Output `200`: `meta.message = "berhasil"`, `data = RegionResource[]`.

### `GET /api/cluster`

Query:

| Field | Required | Rule |
|---|---:|---|
| `bu` | no | badan usaha id, code, or name |
| `div` | no | division id, code, or name |
| `reg` | no | region id, code, or name |

Output `200`: `meta.message = "berhasil"`, `data = ClusterResource[]`.

### `GET /api/form-options`

Query:

| Field | Required | Rule |
|---|---:|---|
| `role_id` | no | integer, exists in `roles.id` |
| `include_options` | no | boolean, default true |

Output `200`: `meta.message = "berhasil"`, `data = {scope_level, fields}`.

`fields` has keys `badanusaha`, `divisi`, `region`, `cluster`. Each field has `visible`, `required`, `options`.

Options are organization resources from `OrganizationalName::resource`, with parent ids included for division, region, and cluster options.

### `GET /api/roles`

Input: none.

Output `200`: `meta.message = "berhasil"`, `data = role[]` with fields `{id, name}`.

## Organization Management

All endpoints below require auth and permission checks. List endpoints use simple pagination with `meta.pagination = {current_page, per_page, has_more_pages}`. Delete endpoints return `data = null`.

Validation note: `code` is normalized with `OrganizationalName::formatCode`, `name` is trimmed, and `code`/`name` must be unique under the same parent.

### Badan Usaha Management

| Method | Path | Input | Output |
|---|---|---|---|
| GET | `/api/management/badanusaha` | query `search?: string`, `per_page?: integer 1..100` | `BadanUsahaResource[]`, message `Daftar badan usaha berhasil diambil` |
| GET | `/api/management/badanusaha/{id}` | none | `BadanUsahaResource`, message `Detail badan usaha berhasil diambil` |
| POST | `/api/management/badanusaha` | JSON `code` required string max 255, `name` required string max 255 | `201`, `BadanUsahaResource`, message `Badan usaha berhasil dibuat` |
| PUT | `/api/management/badanusaha/{id}` | JSON `code` sometimes required string max 255, `name` sometimes required string max 255 | `BadanUsahaResource`, message `Badan usaha berhasil diperbarui` |
| DELETE | `/api/management/badanusaha/{id}` | none | `data = null`, message `Badan usaha berhasil dihapus` |

### Division Management

| Method | Path | Input | Output |
|---|---|---|---|
| GET | `/api/management/divisi` | query `search?: string`, `badanusaha_id?: integer`, `per_page?: integer 1..100` | `DivisionResource[]`, message `Daftar divisi berhasil diambil` |
| GET | `/api/management/divisi/{id}` | none | `DivisionResource`, message `Detail divisi berhasil diambil` |
| POST | `/api/management/divisi` | JSON `badanusaha_id` required existing non-deleted id, `code` required string max 255, `name` required string max 255 | `201`, `DivisionResource`, message `Divisi berhasil dibuat` |
| PUT | `/api/management/divisi/{id}` | JSON `badanusaha_id`, `code`, `name` all optional but if present required | `DivisionResource`, message `Divisi berhasil diperbarui` |
| DELETE | `/api/management/divisi/{id}` | none | `data = null`, message `Divisi berhasil dihapus` |

### Region Management

| Method | Path | Input | Output |
|---|---|---|---|
| GET | `/api/management/region` | query `search?: string`, `badanusaha_id?: integer`, `divisi_id?: integer`, `per_page?: integer 1..100` | `RegionResource[]`, message `Daftar region berhasil diambil` |
| GET | `/api/management/region/{id}` | none | `RegionResource`, message `Detail region berhasil diambil` |
| POST | `/api/management/region` | JSON `divisi_id` required existing non-deleted id, `code` required string max 255, `name` required string max 255 | `201`, `RegionResource`, message `Region berhasil dibuat` |
| PUT | `/api/management/region/{id}` | JSON `divisi_id`, `code`, `name` all optional but if present required | `RegionResource`, message `Region berhasil diperbarui` |
| DELETE | `/api/management/region/{id}` | none | `data = null`, message `Region berhasil dihapus` |

### Cluster Management

| Method | Path | Input | Output |
|---|---|---|---|
| GET | `/api/management/cluster` | query `search?: string`, `badanusaha_id?: integer`, `divisi_id?: integer`, `region_id?: integer`, `per_page?: integer 1..100` | `ClusterResource[]`, message `Daftar cluster berhasil diambil` |
| GET | `/api/management/cluster/{id}` | none | `ClusterResource`, message `Detail cluster berhasil diambil` |
| POST | `/api/management/cluster` | JSON `region_id` required existing non-deleted id, `code` required string max 255, `name` required string max 255 | `201`, `ClusterResource`, message `Cluster berhasil dibuat` |
| PUT | `/api/management/cluster/{id}` | JSON `region_id`, `code`, `name` all optional but if present required | `ClusterResource`, message `Cluster berhasil diperbarui` |
| DELETE | `/api/management/cluster/{id}` | none | `data = null`, message `Cluster berhasil dihapus` |

Delete business rule: deletion is blocked when the record still has dependencies such as child organization records, outlets, registers, users, or system settings. Error is `400`.

## Utility and Legacy

### `POST /api/test-upload`

Auth: public. Content-Type: usually `multipart/form-data`.

Input:

| Field | Required | Rule |
|---|---:|---|
| `file` | no | uploaded file; when present passed to `FileUploadService::uploadImageOptimized` |
| `type` | no | string, default `photo` |

Output `200`: `meta.message = "Upload accepted"`, `data = null`.

Output `429`: `meta.message = "Rate limit exceeded"`, `data = {retry_after}`.

### `POST /api/notif`

Route exists, but the target method is `SendNotif::sendMessage($content, array $id)`. It does not read a `Request` object and does not return a JSON response. Because the route has no path parameters and the method requires scalar/array arguments, there is no reliable request body contract documented in the current code.

Do not build a client integration against `/api/notif` until the controller signature is changed to accept `Request` and returns a JSON envelope.

## Source Files

Route source: `routes/api.php`.

Request validation source:

`app/Http/Requests/API/*.php` and `app/Http/Requests/API/Management/*.php`.

Response/resource source:

`app/Http/Controllers/API/*.php`, `app/Http/Controllers/SettingController.php`, `app/Http/Resources/*.php`, `app/Http/Resources/*/*.php`.

Exception envelope source:

`bootstrap/app.php` and `app/Exceptions/Api/*.php`.
