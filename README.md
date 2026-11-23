# NextSync Hashes (Nextcloud server app)

Server side of NextSync's duplicate detection: works like the Immich server. Every photo and video
in Nextcloud gets a SHA-1 hash, computed **once on the server** and refreshed when the file changes.
The phone only has to hash its own photos (once, cached) and compare.

## What it does

| | |
|---|---|
| Upload with `OC-Checksum: SHA1:…` (NextSync) | fingerprint usable by the bulk check immediately; confirmed by the background job |
| New upload / edit / copy through Nextcloud | queued and hashed in the background (never slows the upload) |
| Existing library, files added by other apps, SMB, `files:scan` | backfilled every 5 min (~2 min of work per run), or all at once with `occ nextsync:hash` |
| Deleted file | its hash is removed |
| Previews, trash, versions, chunk uploads | ignored |

Hashes are stored in two places:

1. **Nextcloud's own `checksum` field** → every file now has `oc:checksums` = `SHA1:<hex>` in a WebDAV
   PROPFIND, not just files uploaded with `OC-Checksum`. The NextSync apps already read this, so they
   benefit without any changes.
2. **Its own table (`oc_nextsync_hash`)** → powers the bulk check below.

## Install

Download `nextsync-<version>.zip` from the [latest release](../../releases/latest), copy it to the
server, then:

```bash
sudo unzip -q nextsync-<version>.zip -d /var/www/nextcloud/apps/    # or custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/apps/nextsync
sudo -u www-data php occ app:enable nextsync
sudo -u www-data php occ nextsync:hash                  # hash the existing library now (optional)
sudo -u www-data php occ nextsync:status
```

Requires Nextcloud 29–35, PHP 8.1+.

**Releasing:** bump `<version>` in `appinfo/info.xml`, add a `CHANGELOG.md` entry and push to `main`.
GitHub Actions lints, builds the zip, tags `vX.Y.Z` and publishes the release. Build locally with
`scripts/build-zip.sh`. Background jobs should run via system cron.

## Admin page

**Administration settings → NextSync** (admins only; the page and its actions return 403 for everyone else):

* **Right now:** what's hashing (background job, upload, "Hash now", or `occ`), the current file,
  files and data done this run, speed, and time left. When nothing is running it says why and when the
  background job runs next.
* **Statistics:** photos and videos hashed, data hashed, files waiting, upload jobs queued, unreadable
  files, duplicate copies within each user and the space they use, a per-user table, hashes in the last hour and day, background job
  last and next run, and the last finished run.
* **Lists:** recently hashed files, the most duplicated files with their paths, and unreadable files.
* **Buttons:** Hash now (runs in 20-second batches until done, can be stopped), Retry unreadable
  files, Rehash everything.

## API for the phone

**Detect the app:** `GET /ocs/v2.php/cloud/capabilities` →
`"nextsync": {"hashes": true, "algorithm": "sha1", "api-version": 1, "check-max": 5000}`

**Bulk check (like Immich's bulk-upload-check):**

```
POST /ocs/v2.php/apps/nextsync/api/v1/check
OCS-APIRequest: true
Accept: application/json
Content-Type: application/json

{"checksums": ["38f90fe0ba52cca5a91a63abd50b1c23ff29db65", "..."]}
```

```json
{"ocs": {"data": {"found": {
  "38f90fe0ba52cca5a91a63abd50b1c23ff29db65": [
    {"fileId": 6, "path": "Photos/IMG_0001.jpg", "size": 1212, "mtime": 1795448405}
  ]
}}}}
```

* Hashes in `found` are already on the server: skip them (and the paths say where they are).
* Anything missing isn't on the server **or isn't hashed yet**. Check `occ nextsync:status` after
  install; once "Pending" is 0, a miss means it's really not there.
* **Strictly per user.** Each hash is stored with the user who owns the file, and a user is only
  ever matched against their own files: never another user's, and never files shared with them.
  Files on storage with no single owner (group folders, shared external storage) are hashed but never
  matched. Max 5000 hashes per call.

## Tested

On a fresh Nextcloud 31 (SQLite): WebDAV uploads without `OC-Checksum`, files copied straight to
disk + `files:scan`, a file replaced outside Nextcloud, deletes, the bulk check, a second user
(sees nothing of the first user's files), and the capability. Every stored hash matched `sha1sum`.
