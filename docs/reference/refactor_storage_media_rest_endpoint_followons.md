---
description: "Miscellaneous follow-on and cleanup tasks deferred from completed refactors — not blocking for current work"
---

# Follow-on Tasks — Miscellaneous Refactor Cleanup

This file is the bit bucket for deferred follow-on and cleanup items from completed
refactors. Items are added here rather than left in the originating doc so the source
docs can be closed out cleanly.

Source docs:

- `docs/refactored_storage_media_rest_endpoint_implementation.md` → Progress → Remaining — Follow-on Tasks
- `docs/problem_storage_media_endpoint_upload_field_miss.md` → Follow-on: Standing DB cruft cleanup
- `docs/problem_iphone_qr_code_shared_gallery_notifications.md` → Preventative Actions item 5
- `docs/refactored_iphone_qr_code_gallery_notifications.md` → Remaining Refactor Opportunities (items 2–4)

---

## Maintenance Role (Ansible)

No dedicated `maintenance` Ansible role exists. Hygiene tasks are currently placed in
`post_build_checks` as a temporary home. A future `maintenance` role should:

- Own all standing DB hygiene tasks.
- Run early in `site.yml` — before `validate_app`, `post_build_checks`, or any smoke-test role.
- Be idempotent and safe to run on every deploy.

### Tasks to move into the maintenance role when it is created

#### M-01 — `probe_jobs` orphan row cleanup
**Current location:** `post_build_checks/tasks/main.yml` (task `[M-01]`)
**Action:** Delete `probe_jobs` rows whose `asset_id` no longer exists in `assets`.
**Why deferred:** No maintenance role exists yet. Moving now would require creating the
role skeleton, which is out of scope for the storage refactor.

#### M-02 — `tus_uploads` orphan row cleanup
**Current location:** `post_build_checks/tasks/main.yml` (task `[M-02]`)
**Action:** Delete `tus_uploads` rows whose `asset_id` no longer exists in `assets`.
**Why deferred:** Same as M-01.

#### Guest soft-delete physical file removal
**Current location:** Not yet implemented anywhere.
**Action:** `guest-delete.php` sets `upload_jobs.guest_deleted = 1` (soft delete) but
does not remove the media file from disk or purge the database rows. A maintenance task
should periodically hard-delete assets where `upload_jobs.guest_deleted = 1` by:
1. Calling `MediaStorageService::delete()` (or the appropriate backend method) to remove
   the physical file.
2. Deleting the `assets` row (cascades `probe_jobs` and `tus_uploads` if FK cascade is
   present; otherwise delete explicitly first).
3. Deleting the `upload_jobs` row (cascades `anon_upload_attributions` via `fk_aua_job`).

Until this task exists, guest-deleted clips remain on disk and in the DB — they are only
hidden from the gallery by the `guest_deleted` flag. This is acceptable short-term.

**Context:** `docs/problem_iphone_qr_code_shared_gallery_notifications.md` — Preventative
Actions item 5 explains the guest delete flow and why hard deletion was not included in
the original fix.

---

## MediaStorageService / PHP

#### Session-cookie auth for `media-stream.php`
Guest gallery thumbnails are handled by the gallery nonce path (Phase 4). The remaining
gap is the browser admin panel: if admin thumbnail display via `<img>` tags is ever added,
session-cookie auth must be added to `media-stream.php` as a fourth credential path.
Not blocking for Tranche 1.

#### Retire `AZURE_BLOB_SAS_TOKEN`
Four admin PHP files still read this token directly rather than through `MediaStorageService`:
- `export_media_worker_azure.php`
- `import_media_zip_worker_azure.php`
- `import_media_zip.php`
- `export_media.php`

Retirement requires migrating all four to use `MediaStorageService` inline SAS calls. This
is Phase 10 (Tranche 2) work. Until then, keep the token in `.env.j2`.

#### Evaluate Apache `X-Sendfile` for local-mode read path
Relevant if PHP file serving becomes a CPU or throughput bottleneck under real load. Not a
known issue at current scale; revisit if profiling shows it.

#### Delete `src/Services/FallbackMediaBackend.php`
This is a migration-window-only class and must not persist in the codebase beyond Tranche 2.
Delete after Phase 11 step 9 backfill is verified complete.

#### Route `api/guest-stream.php` through `MediaStorageService`
**Current location:** `ansible/roles/docker/files/apache/webroot/api/guest-stream.php`
**Gap:** Guest video streaming (`stream_url` returned by `guest-gallery.php` → `GET /guest-stream.php?nonce=…&job_id=…`)
resolves `file_relpath` against the webroot and serves it with `is_file()` / `fopen()` /
`readfile()`, including its own `Range` handling. It never calls `MediaStorageService`, so the
Phase 4 claim that "the direct filesystem read path is closed" does not hold for this endpoint.
`guest-gallery.php` already uses `MediaStorageService::make()->exists()` for thumbnails; only the
stream path bypasses the service.
**Impact:** Works in `local` mode today. In `azure_blob` mode guest streams return
`404 file not found on disk` for any asset that exists only in Blob.
**Action:** Replace the disk read with `MediaStorageService::make()->getMeta()` /
`stream()` / `streamRange()` (same pattern as `media-stream.php`), deriving `type`/`key`
from the asset `checksum_sha256` + extension instead of `file_relpath`.
**Verification:** Add a `post_build_checks` task that requests a guest stream with a valid
nonce and asserts `206` on a `Range: bytes=0-99` request; re-run it with
`GIGHIVE_MEDIA_STORAGE_BACKEND=azure_blob` during Tranche 2.
**When:** Before Phase 11 Blob cutover (Tranche 2).

#### Admin media tooling bypasses `MediaStorageService` (local paths)
**Current location:** `admin/*.php`, `db/delete_media_files.php`
**Gap:** No file under `admin/` uses `MediaStorageService`. Besides the four
`AZURE_BLOB_SAS_TOKEN` files listed above, the local-mode admin tools read and write the
media directories directly, for example:
- `admin/clear_media_files.php` — `unlink()` over `MEDIA_LOCAL_AUDIO_DIR` / `MEDIA_LOCAL_VIDEO_DIR` / `MEDIA_LOCAL_THUMB_DIR`
- `db/delete_media_files.php` — `unlink()` of the media file and thumbnail
- `admin/export_media_worker.php` — hard-coded `/var/www/html/audio` and `/var/www/html/video`
- `admin/import_media_zip_worker.php` — writes into hard-coded `/var/www/html/audio` / `/var/www/html/video`
**Impact:** Each admin feature carries its own local vs `_azure` code path instead of the single
backend switch. In `azure_blob` mode, delete/clear actions would leave Blob objects behind, and
import/export depend on the separate `_azure` workers staying in sync.
**Action:** Audit all `admin/` and `db/` media read/write/delete paths (including
`iphone_import_worker.php` and the `import_manifest_*` flow) and route them through
`MediaStorageService` (`put`, `delete`, `list`, `exists`). Fold into the Phase 10 work that
retires `AZURE_BLOB_SAS_TOKEN`, so the `_azure` worker variants can be deleted.
**When:** Tranche 2 (Phase 10).

---

## `tus_local_staging_dir` group_vars gap (pre-existing)
`TusUploadConfig.php` hardcodes `'/tmp/tus-staging'` as a fallback when `TUS_LOCAL_STAGING_DIR`
env var is absent. The env var is set in `.env.j2` via
`{{ tus_local_staging_dir | default('/tmp/tus-staging') }}` but `tus_local_staging_dir` is
not declared in any group_vars file. Not introduced by this fix; tracked here to avoid loss.

---

## GuestGalleryView — Optional Cleanup

**Source:** `docs/refactored_iphone_qr_code_gallery_notifications.md` → Remaining Refactor Opportunities

Core behavior and bug fixes are complete. The items below are cleanup-only; none are
blockers or missing functionality.

#### GG-01 — Remove inline logging from ViewBuilder body  (MEDIUM)

`let _ = logWithTimestamp(...)` expressions in `GuestGalleryView`'s `@ViewBuilder` body
fire on every re-render. Move to `.onAppear` on the relevant row, or remove entirely
once debugging is confirmed done.

#### GG-02 — Remove `VideoPlayer` init logging  (LOW)

`logWithTimestamp(...)` in `VideoPlayerView.init` fires on every SwiftUI re-render that
reconstructs the destination view. Remove once debugging is done.

#### GG-03 — Split `loadGallery` responsibilities  (LOW / optional)

`loadGallery` currently handles multiple concerns. Only worth splitting if the function
grows further. Candidate extraction:
- `refreshViewState(from: [GuestUploadRecord])` — sets `viewedIds`, `ownUploadIds`
- `persistLastSeen(vc: Int)` — updates `lastSeenVideoCount` across all event records
