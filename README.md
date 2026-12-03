# NextSync Hashes (Nextcloud server app)

Server side of NextSync's duplicate detection: works like the Immich server. Every photo and video
in Nextcloud gets a SHA-1 hash, computed **once on the server** and refreshed when the file changes.
The phone only has to hash its own photos (once, cached) and compare.

## What it does

Only files in **users' own folders** are handled: each user's home storage (their `files/`).
External storage, group folders and other shared storage are left out. A file shared with someone
is hashed once, as its owner's file.

| | |
|---|---|
| Photos and videos being hashed | location, date taken and size read and stored with the hash: photos from EXIF and their image data, videos from their MP4/QuickTime metadata (iPhone, Android `©xyz`, 3GPP `loci`). Nothing comes from the Photos app. |
| Upload with `OC-Checksum: SHA1:…` (NextSync) | fingerprint usable by the bulk check immediately; confirmed by the background job |
| New upload / edit / copy through Nextcloud | queued and hashed in the background (never slows the upload) |
| Existing library, files added by other apps, SMB, `files:scan` | backfilled every 5 min (~2 min of work per run), or all at once with `occ nextsync:delta` |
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
sudo -u www-data php occ nextsync:delta                 # hash the existing library now (optional)
sudo -u www-data php occ nextsync:status
```

Requires Nextcloud 29–35, PHP 8.1+.

**Releasing:** bump `<version>` in `appinfo/info.xml`, add a `CHANGELOG.md` entry and push to `main`.
GitHub Actions lints, builds the zip, tags `vX.Y.Z` and publishes the release. Build locally with
`scripts/build-zip.sh`. Background jobs should run via system cron.

## Hashing from the command line

```bash
sudo -u www-data php occ nextsync:delta          # new and changed files (same as the background job)
sudo -u www-data php occ nextsync:full           # re-read every photo and video, correct any wrong hash
sudo -u www-data php occ nextsync:full --user=andy
sudo -u www-data php occ nextsync:delta --dry-run   # how many files each mode would process
sudo -u www-data php occ nextsync:status
```

| Command | Processes | Use it when |
|---|---|---|
| `nextsync:delta` | new files, files changed since hashed, unconfirmed upload fingerprints, images whose EXIF hasn't been read; removes hashes of deleted files | catching up now instead of waiting for the background job |
| `nextsync:full` | every photo and video, re-read and compared | checking everything is right; corrects any wrong hash |

`occ nextsync:status --failed` lists files that could not be hashed, with the user, path, path on
disk and the reason (read error, or "not reachable" when no user can open the file).

Stored hashes stay in use during a full check, so phones keep matching and only get changes for
files whose hash actually changed. Files added straight to the server's disk (not through Nextcloud) need `occ files:scan`
first so Nextcloud knows about them.

## Admin page

**Administration settings → NextSync** (admins only; the page and its actions return 403 for everyone else):

* **Right now:** what's hashing (background job, upload, "Hash now", or `occ`), the current file,
  files and data done this run, speed, and time left. When nothing is running it says why and when the
  background job runs next.
* **Statistics:** photos and videos hashed, data hashed, files waiting, upload jobs queued, unreadable
  files, duplicate copies within each user and the space they use, a per-user table (every account with
  its status, and **Indexed for backup**: how many of their photos/videos have a usable hash, what's
  left, and whether their phone is waiting and going first), hashes in the last hour and day, background job
  last and next run, and the last finished run.
* **Where and when:** a map of where photos were taken, how many have a location and a date taken
  (from Nextcloud's metadata or NextSync's own EXIF read), top places, photos by year, and coverage
  per user. Cached for 10 minutes; "Refresh" recomputes.
* **Lists:** recently hashed files, the most duplicated files with their paths, and unreadable files.
* **Buttons:** Hash now (runs in 20-second batches until done, can be stopped), Retry unreadable
  files, and Check everything (a full check in batches, with progress; continues in the background
  if you leave the page).

## Media feed (API v1)

One paged feed of a user's own photos and videos, so the phone apps don't have to walk every
folder with PROPFIND or reverse-geocode on the device. The full contract is the project doc
"NextSync media feed - API contract (v1)"; this server implements sections 1 and 2.

**Capability:** `nextsync.feed = {"version": 1, "page-max": 5000, "retention-days": 30}`.
Clients use the feed only when `feed.version == 1`, otherwise they keep using PROPFIND.

```
GET /ocs/v2.php/apps/nextsync/api/v1/media?root=Photos&cursor=<cursor>&limit=2000
OCS-APIRequest: true
Accept: application/json
```

* `root`: a folder relative to the user's files, without a leading or trailing `/`. `""` means all files.
* No `cursor`: a **snapshot** of every photo/video under root, in pages ordered by fileId
  (`more: true` until the last page). The last page's cursor points at the change log.
* With a `cursor`: **changes** since then. `items` are added or changed files (a move comes as the
  same fileId with its new path); `deleted` are files deleted or moved out of root. Changes are
  idempotent: apply a page, then store its cursor.
* `reset: true`: the cursor is from another root, older than 30 days, or its changes were pruned.
  Drop the cache for that root and start again without a cursor.
* `mounts`: folders under root that aren't the user's own storage (incoming shares, group folders,
  external storage). Not listed in v1; clients PROPFIND them. Sent on the first snapshot page and
  whenever the list changes.
* Errors: `400` bad root, limit or cursor; `404` root not found; `401` not signed in.

Item fields: `fileId`, `path`, `size`, `mtime`, `etag`, `mime`, `sha1` (null until hashed; it then
arrives as a change), `taken`, `lat`, `lon`, `place`, `width`, `height`, `livePhotoPeer`, `blurhash`. The
fields come from NextSync's own reading of each file (no Photos app needed) and are `null` when
not present: `taken`, `lat`/`lon`, `width`/`height` from the file; `place` is the nearest town
within 50 km from a built-in GeoNames list; `livePhotoPeer` pairs a photo and a video with the
same base name in the same folder.

`blurhash` is Nextcloud's own blurred-placeholder string (files metadata key `blurhash`, the same
value as WebDAV `nc:metadata-blurhash`); NextSync never computes one. It's `null` for videos and
for images Nextcloud hasn't made one for yet; when Nextcloud makes or changes one, the item comes
through the feed again. Nextcloud makes them for new uploads when previews are enabled. For photos
uploaded before Nextcloud 28 (or before previews were on), generate them once with
`occ files:scan --all --generate-metadata`; they then reach the phones on their own.

Everything is read by NextSync while hashing (no Photos app needed). Photo dates use the photo's
time-zone offset when it has one, else UTC; video dates use the iPhone's local time when present,
else the recorded creation time. When a location, date or size is found or changes, the file comes
through the feed as a change. After an upgrade, existing files get a one-time background read.

**Strictly per user:** only files in the user's own storage are listed, the same as the hash check.

**How changes are tracked:** the file listener writes every add, change, move/rename (including
whole folders), copy, delete and trash restore of a photo or video to `oc_nextsync_changes`, plus a
change whenever a fingerprint arrives or is corrected. Deletes are kept as tombstones. A daily job
removes entries older than 30 days. The feed reads each file's current state when it answers, so
replaying a page gives the same result.

## API for the phone

**Detect the app:** `GET /ocs/v2.php/cloud/capabilities` →
`"nextsync": {"hashes": true, "algorithm": "sha1", "api-version": 1, "check-max": 5000, "index": 1, "feed": {...}}`

`index` (1.12.0+) means the index progress endpoint below exists.

**Index progress (wait for it before the first backup):**

```
GET /ocs/v2.php/apps/nextsync/api/v1/index
OCS-APIRequest: true
```

```json
{"ocs": {"data": {"total": 120000, "hashed": 42000, "pending": 77950, "failed": 50, "complete": false, "updated": 1795712345}}}
```

* Counts the signed-in user's own photos and videos: the same files `check` can return.
* `pending`: no usable hash yet (never hashed, changed since, or moved in from another user).
  `failed`: unreadable and unchanged since; these don't block. `complete` = `pending == 0`.
  `hashed` = `total - pending - failed`. Hashes taken from an upload's `OC-Checksum` count as hashed.
* `updated`: when the counts were computed (cached up to 60 s with a memory cache configured).
  Fine to call every 30 s.
* While `pending > 0`, that user's files go to the front of the background hash queue (oldest
  waiting user first), so a new user isn't stuck behind everyone else's backfill. The background
  job runs every 5 minutes for about 2 minutes; `occ nextsync:delta --user <id>` does it all now.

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
* Anything missing isn't on the server **or isn't hashed yet**. Once `index` says `complete`, a miss
  means it's really not there.
* **Strictly per user.** Each hash is stored with the user who owns the file, and a user is only
  ever matched against their own files: never another user's, and never files shared with them.
  Files on storage with no single owner (group folders, shared external storage) are hashed but never
  matched. Max 5000 hashes per call.

## Tested

On a fresh Nextcloud 31 (SQLite): WebDAV uploads without `OC-Checksum`, files copied straight to
disk + `files:scan`, a file replaced outside Nextcloud, deletes, the bulk check, a second user
(sees nothing of the first user's files), and the capability. Every stored hash matched `sha1sum`.

## Credits

Place names: [GeoNames](https://www.geonames.org), CC BY 4.0 (see `data/README.md`).

Place lookups are offline. To refresh the town list, use **Update place list** on the admin page:
it downloads the public `cities.json` (GeoNames, about 17 MB) and rebuilds the list in
`<datadirectory>/appdata_<instanceid>/nextsync/places`, which survives app upgrades. Nothing is
sent from the server. `scripts/build-places.py cities.json` rebuilds the list shipped in `data/`.
Map outlines: [Natural Earth](https://www.naturalearthdata.com), public domain.

## Releasing to the Nextcloud App Store

One-time: request the app certificate for `nextsync` (key and CSR stay on your own machine,
`~/.nextcloud/certificates/`), then register the app at https://apps.nextcloud.com/developer/apps/new.

Each release:

1. Bump `<version>` in `appinfo/info.xml` and add a matching `## x.y.z` entry to `CHANGELOG.md`.
2. `scripts/build-zip.sh` builds `build/nextsync-<version>.tar.gz`.
3. Attach it to a GitHub release (tag `v<version>`), so it has a public download URL.
4. Sign it: `openssl dgst -sha512 -sign ~/.nextcloud/certificates/nextsync.key nextsync-<version>.tar.gz | openssl base64`
5. Upload at https://apps.nextcloud.com/developer/apps/releases/new with the download URL and signature.

## Licence

AGPL-3.0-or-later (see `LICENSE`). Place names: GeoNames, CC BY 4.0 (see `data/README.md`).

