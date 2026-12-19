# Admin: Export Media Archive — Process Documentation

**UI location:** Admin → System & Recovery → Section E: Export Media Archive
**Relevant source files:**
- `admin/admin_system.php` — UI + browser-side orchestration
- `admin/export_media.php` — HTTP entry point (prepare + start modes)
- `admin/export_media_worker.php` — server-side tar builder (local download path)
- `admin/export_media_worker_azure.php` — server-side Azure uploader (Azure path)
- `admin/export_media_status.php` — progress polling endpoint
- `admin/export_media_download.php` — serves the completed archive to the browser

---

## Purpose

Creates a `tar.gz` archive of media files (audio, video, thumbnails) currently stored on
the server's media volumes, filtered optionally by band/event name and/or file type.
Primary use cases:

- Preserving custom content (e.g. tutorial videos) before a database reset
- Full-corpus migration from one GigHive instance to another
- Point-in-time backup of a small-to-medium media library

> **Always pair with a Section C database backup.** The archive and the DB backup form a
> matched restore pair — the archive alone is not sufficient to reconstruct the catalogue.

---

## Size Limits and Recommended Approach by Library Size

| Library size | Recommended approach |
|---|---|
| Under ~5 GB | Local browser download on Chrome or Edge 86+ (streaming — no RAM ceiling) |
| 5 GB – 20 GB | Local download on Chrome/Edge 86+ works; expect long build + download times |
| Over 20 GB | **Rsync, direct volume backup, or Azure Blob Storage destination recommended** (lower midstream failure risk) |
| 130 GB + | Local streaming download is technically possible on Chrome/Edge 86+; rsync or direct volume backup is more reliable for archives this large |

---

## Filters

| Field | Behaviour |
|---|---|
| **Band / Event filter** | Matches `events.org_name` exactly. Leave blank to export all media. |
| **File type** | `All (audio + video)`, `Audio only`, or `Video only`. Thumbnails are always included with video files. |

---

## Destinations

### Local Download (default)

The archive is built on the server, transferred to the browser, and saved to the user's
download folder. See the [Full Process Flow](#full-process-flow-local-download) below.

### Azure Blob Storage

Available only when `AZURE_BLOB_ACCOUNT_NAME`, `AZURE_BLOB_CONTAINER`, and
`AZURE_BLOB_SAS_TOKEN` are set in the container environment. Files are uploaded directly
from the server to Azure — the browser receives only progress updates, never the file data.
This is the correct path for large libraries.

Blob key pattern:
```
gighive-export/<YYYYMMDD-HHmmss>/<org>/audio/<sha256>.<ext>
gighive-export/<YYYYMMDD-HHmmss>/<org>/video/<sha256>.<ext>
gighive-export/<YYYYMMDD-HHmmss>/<org>/video/thumbnails/<sha256>.png
```

---

## Full Process Flow: Local Download

### Step 1 — Prepare (database query + file scan)

The browser POSTs to `export_media.php` with `mode=prepare`. The server:

1. Queries the database for `assets` joined to `event_items` and `events`, filtered by
   `org_name` and `file_type`.
2. For each matching DB record, checks whether the physical file exists on disk at
   `/var/www/html/audio/<sha256>.<ext>` or `/var/www/html/video/<sha256>.<ext>`.
3. Also checks for a companion thumbnail at `/var/www/html/video/thumbnails/<sha256>.png`
   for each video file.
4. Returns the total file count and total bytes to the browser.

DB records with no matching file on disk are counted as `skipped` and excluded; they do
not cause an error.

### Step 2 — Confirmation prompt

The browser displays the count and size to the user and requires explicit confirmation
before proceeding. The prompt includes a note if any DB records were skipped due to
missing files.

### Step 3 — Start worker

The browser POSTs to `export_media.php` with `mode=start`. The server:

1. Re-runs the same file-existence check to produce a clean file list (matching prepare
   exactly, so the worker has no unexpected skips).
2. Generates a 16-character hex job ID (`bin2hex(random_bytes(8))`).
3. Creates a job directory: `/tmp/gighive_export_<jobId>/`
4. Writes `filelist.json` (the list of matching rows) to the job directory.
5. Writes an initial `status.json` to the job directory.
6. Spawns `export_media_worker.php` as a detached background process via `exec()`:
   ```
   php export_media_worker.php --job_id=<jobId> >> /tmp/gighive_export_<jobId>/worker.log 2>&1 &
   ```
7. Returns `{ success: true, job_id: "<jobId>" }` to the browser immediately.

### Step 4 — Server builds the archive (background worker)

`export_media_worker.php` runs entirely on the server with no browser involvement:

1. Reads and deletes `filelist.json`.
2. Iterates all rows, resolves file paths, separates audio files and video files (with
   thumbnails) into two flat lists.
3. Writes `audio_files.txt` and `video_files.txt` (one bare filename per line) to the
   job directory.
4. Runs a single `tar` command to build the archive:
   ```
   tar -czvf /tmp/gighive_export_<jobId>/archive.tar.gz \
       -C /var/www/html/audio  --files-from audio_files.txt \
       -C /var/www/html/video  --files-from video_files.txt
   ```
   The `-z` flag applies gzip compression. Because audio and video files are already in
   compressed formats (MP3, MP4, etc.), actual compression savings are negligible — the
   archive is approximately the same size as the source files.
5. Updates `status.json` after every file `tar` reports on its verbose stdout, providing
   live progress to the polling browser.
6. Cleans up `audio_files.txt` and `video_files.txt` regardless of outcome.
7. On success, writes a final `status.json` with `state=done` and `archive_bytes` (the
   size of the completed archive).
8. On failure, writes `state=error` to `status.json` and exits with code 1.

#### Archive internal structure

```
<sha256>.<ext>          ← audio files (flat, no subdirectory)
<sha256>.<ext>          ← video files (flat, no subdirectory)
thumbnails/<sha256>.png ← video thumbnails
```

### Step 5 — Browser polls for progress

The browser calls `export_media_status.php?job_id=<jobId>` every 1.5 seconds. This
endpoint reads `status.json` and returns the current `state` and `steps` array.

A stale-job guard fires if `state=running` and `updated_at` has not changed for more than
**3600 seconds** (1 hour) — the job directory is deleted and an error is returned to the
browser. This covers cases where the worker failed to start or was killed by the OS.

### Step 6 — Browser downloads the archive

Once the worker reports `state=done`, the browser fetches
`export_media_download.php?job_id=<jobId>`. The download endpoint:

1. Verifies `state=done` in `status.json`.
2. Sends the file with:
   - `Content-Type: application/gzip`
   - `Content-Disposition: attachment; filename="<filename>"`
   - `Content-Length: <bytes>`
3. Streams the archive in 256 KB chunks (`fread` loop).
4. **Deletes the entire job directory** (`/tmp/gighive_export_<jobId>/`) after the
   stream completes — including `status.json`, `archive.tar.gz`, and `worker.log`. The
   archive does not persist on the server after a successful download.

### Step 7 — Browser streams the archive directly to disk (Chrome / Edge 86+)

**Requires Chrome or Edge 86+.** On Firefox, Safari, or any other browser, clicking
"Download Archive" shows an error immediately and no server request is made. Admins on
other browsers must use rsync or direct volume backup instead.

The download uses the File System Access API (`showSaveFilePicker` + `WritableStream.pipeTo`):

1. A save-file picker dialog opens immediately after the size confirm (before the worker
   starts), so the user chooses a destination before the archive build begins.
2. Once the server build finishes, `fileHandle.createWritable()` opens the OS file handle.
3. `response.body.pipeThrough(progressTransform).pipeTo(fileWritable)` streams the response
   body directly to the chosen file location — no intermediate RAM accumulation.
4. A `TransformStream` intercepts bytes in flight to update the progress bar.
5. On success, `pipeTo()` closes the writable automatically.
6. On stream error, `writable.abort()` is called to discard the partial file at the
   chosen location.

**There is no browser RAM ceiling on Chrome or Edge 86+.** Archives of any size stream
directly to the OS file handle. If the stream is interrupted, the partial file is
discarded and the export must be restarted from scratch.

**Transfer flow:** (server) full `archive.tar.gz` built in `/tmp` → streamed over HTTP → (client) written directly to chosen location on disk.

This script checks available space in server `/tmp` before the export starts and shows an error if there is insufficient space. Available space on the client destination cannot be checked from the browser — ensure you have sufficient free space at your chosen save location before starting a large export.

---

## Browser Compatibility (Local Download)

**Chrome or Edge 86+ is required for local browser download.** Firefox, Safari, and
older browsers are blocked immediately on button click with a clear error message; no
server resources are consumed.

The download uses the File System Access API (`showSaveFilePicker` + `WritableStream`),
which streams data directly from the server to the OS file handle with **no intermediate
RAM accumulation**. Archives of any size can be downloaded on Chrome or Edge 86+.

**Practical guidance:**

- Under ~5 GB: local download on Chrome/Edge 86+ is reliable and fast.
- Over 20 GB: local download still works on Chrome/Edge 86+, but rsync or Azure Blob
  Storage is recommended for more reliable recovery if the connection drops mid-stream.
- Firefox/Safari admins: use rsync, `scp`, or direct volume backup (or the Azure Blob
  Storage destination if configured).

---

## Server-Side Temp Files

All temporary files are created under the system temp directory (typically `/tmp` inside
the Apache container):

```
/tmp/gighive_export_<jobId>/
    filelist.json       ← deleted by worker immediately after reading
    status.json         ← live progress; deleted by download endpoint after streaming
    audio_files.txt     ← deleted by worker after tar completes or fails
    video_files.txt     ← deleted by worker after tar completes or fails
    archive.tar.gz      ← the completed archive; deleted by download endpoint
    worker.log          ← stderr/stdout of the worker; deleted by download endpoint
```

**Disk space required on the server** during the build: approximately equal to the total
size of the exported media files (the archive is essentially the same size as the
originals). Ensure the server has sufficient free space on the volume hosting `/tmp`
before exporting large libraries.

The job directory is cleaned up automatically on:
- Successful download (by `export_media_download.php`)
- Stale-job timeout of 1 hour with no progress (by `export_media_status.php`)

There is no automatic cleanup for jobs that were started but never polled (e.g. the
browser was closed before the worker finished). These will persist until the OS clears
`/tmp` or a manual `rm -rf /tmp/gighive_export_*/` is run inside the container.

---

## Archive Filename Format

```
gighive_export_<org>_<YYYYMMDD_HHmmss>.tar.gz        ← filtered by org, all types
gighive_export_<org>_audio_<YYYYMMDD_HHmmss>.tar.gz  ← filtered by org, audio only
gighive_export_all_<YYYYMMDD_HHmmss>.tar.gz           ← no org filter, all types
```

Non-alphanumeric characters in the org name are replaced with underscores.

---

## Re-importing the Archive

Use **Section F: Import Media Archive** to restore files from an export archive. Section F
accepts the same `tar.gz` format. It is idempotent — files already present on disk are
skipped safely. The database catalogue must be restored separately using a Section B or C
database backup.

---

## Restore Pair Checklist

When using Export Media as part of a migration or full backup:

- [ ] Section C — Create Database Backup Now (creates `_latest.sql.gz`)
- [ ] Section E — Export Media Archive (creates `gighive_export_*.tar.gz`)
- [ ] Store both files together; note the timestamps match

To restore on a new instance:

- [ ] Section B — Restore Database From Backup (using the `_latest.sql.gz`)
- [ ] Section F — Import Media Archive (using the `gighive_export_*.tar.gz`)
