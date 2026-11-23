# Changelog

## 1.4.0 - 2026-11-23
- Uploads that carry `OC-Checksum: SHA1:<hex>` (NextSync always sends it, on the PUT or on the
  final MOVE of a chunked upload) are findable by the bulk check the moment they land, with no wait
  for the background job.
- The background job still reads the file and confirms the fingerprint; a wrong one is corrected
  and logged as a warning.
- New "From uploads, confirming" count on the admin page and in `occ nextsync:status`.

## 1.3.0 - 2026-11-23
- Run history: the last 20 runs (background job, Hash now, occ) with time, result, files and
  duration, including runs that found nothing to hash.
- Admin page shows when Nextcloud cron last ran and its mode (warns if it isn't "Cron" or hasn't
  run for 15+ minutes), and when the last new upload was hashed.
- `occ nextsync:status` shows the same: cron, last upload, anything running now, recent runs.

## 1.2.0 - 2026-11-23
- Hashes are kept per user. The phone's bulk check only matches the signed-in user's own files,
  never other users' files or files shared with them.
- Duplicate counts on the admin page are per user; new "Per user" table.
- Supports Nextcloud 29-35.

## 1.1.0 - 2026-11-23
- Admin-only page under Administration settings -> NextSync: live activity (source, current file,
  speed, time left), statistics, recently hashed, most duplicated, unreadable files.
- Buttons: Hash now, Stop, Retry unreadable files, Rehash everything.

## 1.0.0 - 2026-11-23
- SHA-1 of every photo and video, computed on the server and kept up to date.
- Written to Nextcloud's checksum field, so WebDAV reports `oc:checksums` for every file.
- Bulk check API (`/ocs/v2.php/apps/nextsync/api/v1/check`) and capability for the phone apps.
- Background backfill job, `occ nextsync:hash` and `occ nextsync:status`.
