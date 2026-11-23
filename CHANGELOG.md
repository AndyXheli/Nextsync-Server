# Changelog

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
