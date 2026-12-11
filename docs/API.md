# NextSync: phone API

Everything the NextSync phone apps use. All endpoints are OCS endpoints: send
`OCS-APIRequest: true` and `Accept: application/json`, signed in as the user (an app password is
best). The full shared contract for the media feed lives in the NextSync project doc
"NextSync media feed - API contract (v1)".

Every endpoint is **strictly per user**: a user only ever sees and matches their own photos and
videos, in their own folder. Files shared with them, group folders and external storage are never
included.

## Capability

`GET /ocs/v2.php/cloud/capabilities`

```json
"nextsync": {
  "hashes": true, "algorithm": "sha1", "api-version": 1, "check-max": 5000, "index": 1,
  "live-photo-tagging": 1, "video-transcode": 1,
  "feed": { "version": 1, "page-max": 5000, "retention-days": 30 }
}
```

- No `nextsync` block: the server app isn't installed.
- `index` (1.12.0+): the index progress endpoint exists.
- `live-photo-tagging` (1.15.0+): the server tags Live Photo pairs in Nextcloud itself (files
  metadata `files-live-photo` on both files, value = the other file's id), new uploads included.
  Clients don't need to PROPPATCH `nc:metadata-files-live-photo` themselves.
- `video-transcode` (1.17.0+): 1 when the server can stream smaller copies of videos (ffmpeg found
  and not turned off), see [Video streams](#video-streams); 0 otherwise.
- `feed.version == 1`: the media feed is available. Clients ignore higher versions they don't know.

## Bulk check

Which of these fingerprints are already on the server?

```
POST /ocs/v2.php/apps/nextsync/api/v1/check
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

- Hashes in `found` are already on the server; the paths say where.
- A hash that's missing isn't on the server, **or isn't fingerprinted yet**. Once index progress
  says `complete`, a miss really means it's not there.
- Lowercase hex SHA-1 of the original file bytes. Up to `check-max` (5,000) per call.

## Index progress

How far the server is with fingerprinting this user's files. Phones wait for `complete` before
the first backup.

```
GET /ocs/v2.php/apps/nextsync/api/v1/index
```

```json
{"ocs": {"data": {"total": 120000, "hashed": 42000, "pending": 77950, "failed": 50, "complete": false, "updated": 1795712345}}}
```

| Field | Meaning |
|---|---|
| `total` | The user's own photos and videos: the files `check` can return. |
| `pending` | No usable fingerprint yet: never done, changed since, or moved in from another user. |
| `failed` | Couldn't be read and unchanged since. These don't block. |
| `hashed` | `total - pending - failed`. Fingerprints from an upload's `OC-Checksum` count. |
| `complete` | `pending == 0`. |
| `updated` | When the counts were computed. Cached up to 60 s; fine to call every 30 s. |

While `pending > 0`, that user's files go to the front of the server's queue, oldest waiting user
first.

## Media feed

One paged feed of the user's photos and videos, so phones don't walk every folder with PROPFIND
or look up places on the device.

```
GET /ocs/v2.php/apps/nextsync/api/v1/media?root=Photos&cursor=<cursor>&limit=2000
```

| Parameter | Meaning |
|---|---|
| `root` | Folder relative to the user's files, no leading or trailing `/`. `""` = all files. |
| `cursor` | Leave out for a full snapshot. Send back the last cursor you got for changes since then. |
| `limit` | Page size, 1 to `page-max` (default 2,000). |

```json
{
  "cursor": "opaque", "more": true, "reset": false,
  "items": [{
    "fileId": 1234, "path": "Photos/IMG_0001.HEIC", "size": 2345678, "mtime": 1795448405,
    "etag": "6741f0c2a1b2c", "mime": "image/heic", "sha1": "38f90fe0…",
    "taken": 1795448400, "lat": 41.8781, "lon": -87.6298, "place": "Chicago",
    "width": 4032, "height": 3024, "livePhotoPeer": 1235, "blurhash": "LKO2?U%2Tw=w]~RBVZRi};RPxuwH"
  }],
  "deleted": [{"fileId": 999, "path": "Photos/old/IMG_9.jpg"}],
  "mounts": ["Photos/Shared from Bob"]
}
```

**Paging**

- **No cursor: snapshot.** Every photo and video under `root`, in pages ordered by `fileId`, with
  `more: true` until the last page. The last page's cursor points at the change log.
- **With a cursor: changes.** `items` are added or changed files; a move comes as the same
  `fileId` with its new `path`. `deleted` are files deleted or moved out of `root`. Apply a page,
  then store its cursor; replaying a page is safe.
- **`reset: true`:** the cursor is from another `root`, older than 30 days, or its changes were
  removed. Drop the cache for that root and start again without a cursor.
- **`mounts`:** folders under `root` that aren't the user's own storage (incoming shares, group
  folders, external storage). Not listed in v1; clients list them with PROPFIND. Sent on the first
  snapshot page and whenever it changes; keep the last list when the key is absent.
- **Errors:** `400` bad root, limit or cursor; `404` root not found; `401` not signed in.

**Item fields.** All are read by the server app from the files themselves, and `null` when not
known.

| Field | Meaning |
|---|---|
| `sha1` | Fingerprint, or `null` until done; it then arrives as a change. |
| `taken` | Unix seconds. Photos: EXIF date taken, in the photo's own time zone when it has one, else UTC. Videos: the iPhone's local creation date, else the recorded creation time. |
| `lat`, `lon` | Photos: EXIF GPS. Videos: iPhone location, Android `©xyz` or 3GPP `loci`. `0,0` counts as none. |
| `place` | Nearest town within 50 km, from the built-in GeoNames list. |
| `width`, `height` | Pixels as shown: rotated photos and portrait videos are reported portrait. |
| `livePhotoPeer` | `fileId` of the Live Photo partner: a photo and a video with the same name in the same folder (`IMG_1234.HEIC` + `IMG_1234.MOV`). Set on both. |
| `blurhash` | Nextcloud's own blurred placeholder (files metadata `blurhash`, the same as WebDAV `nc:metadata-blurhash`). `null` for videos and images without one. |

**Values can arrive later.** When a fingerprint, date, location, size or blurhash is found or
changes, the file comes through the feed again as a change. When half of a Live Photo pair is
added, moved or deleted, the other half comes through too.

## Video streams

`GET /index.php/apps/nextsync/video/{fileId}/index.m3u8` (basic auth with the app password)

An HLS playlist of a smaller copy of the user's own video (H.264 + AAC, long edge at most 1920 px,
~5 Mbit/s, 4-second segments). The first request starts ffmpeg and waits up to ~12 s for the first
two segments; while it's still converting the playlist is an `EVENT` playlist that grows (players
reload it), and it ends with `#EXT-X-ENDLIST` once done. Later plays reuse the finished copy.
Segments: `GET /index.php/apps/nextsync/video/{fileId}/s00000.ts` etc. (relative URLs in the playlist).

- `404`: no such video for this user. `501`: transcoding isn't available. `503`: busy (2 videos
  already converting), not ready in time, or ffmpeg failed — play the original file instead.

## How changes are tracked

The app records every add, change, move or rename (including whole folders), copy, delete and
trash restore of a photo or video in `oc_nextsync_changes`, plus a change whenever a fingerprint,
metadata or blurhash arrives. Deletes are kept as tombstones, and entries older than 30 days are
removed daily. The feed reads each file's current state when it answers, so replaying a page gives
the same result.

Uploads that send `OC-Checksum: SHA1:<hex>` (as NextSync does) are usable by the bulk check
straight away; the server confirms the fingerprint later. The fingerprint is also saved in
Nextcloud's own checksum field, so WebDAV `oc:checksums` reports it for every file.
