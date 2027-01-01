# NextSync: API

Everything the NextSync phone apps and the web app use. All endpoints are OCS endpoints: send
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
  "live-photo-tagging": 1, "video-transcode": 1, "library": 1, "albums": 1,
  "feed": { "version": 1, "page-max": 5000, "retention-days": 30 }
}
```

- No `nextsync` block: the server app isn't installed.
- `index` (1.12.0+): the index progress endpoint exists.
- `live-photo-tagging` (1.15.0+): the server tags Live Photo pairs in Nextcloud itself (files
  metadata `files-live-photo` on both files, value = the other file's id), new uploads included.
  Clients don't need to PROPPATCH `nc:metadata-files-live-photo` themselves.
- `video-transcode` (1.17.0+): 1 when the server can stream smaller copies of videos (turned on by an admin,
  off by default since 1.22.7; ffmpeg found), see [Video streams](#video-streams); 0 otherwise.
- `library`, `albums` (1.19.0+): the [Library](#library) and [Albums](#albums) endpoints exist,
  and feed items carry the user's corrected `taken`/`lat`/`lon` and `archived`.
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
    "taken": 1795448400, "lat": 41.8781, "lon": -87.6298, "place": "Chicago", "country": "US",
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
- **`reset: true`:** the cursor is from another `root`, older than 30 days, its changes were
  removed, or it's from before items gained a field (1.20.0: `country`). Drop the cache for that root and start again without a cursor.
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
| `country` | 1.20.0+: two-letter country code of that town, or `null`. |
| `width`, `height` | Pixels as shown: rotated photos and portrait videos are reported portrait. |
| `livePhotoPeer` | `fileId` of the Live Photo partner: a photo and a video with the same name in the same folder (`IMG_1234.HEIC` + `IMG_1234.MOV`). Set on both. |
| `blurhash` | Nextcloud's own blurred placeholder (files metadata `blurhash`, the same as WebDAV `nc:metadata-blurhash`). `null` for videos and images without one. |
| `archived` | 1.19.0+: `true` when the user archived it in the web app (kept out of the timeline). |
| `favorite` | 1.21.0+: `true` when the user starred it in Nextcloud (web app heart, Files, phone). Adding or removing a star sends the item through as a change. |

**Corrections win.** From 1.19.0, when the user changed a photo's date or place in the web app,
`taken`, `lat`, `lon` and `place` are the corrected values (the file itself isn't changed).

**Values can arrive later.** When a fingerprint, date, location, size or blurhash is found or
changes (or the user corrects the date or place, or archives it), the file comes through the feed
again as a change. When half of a Live Photo pair is
added, moved or deleted, the other half comes through too.

## Video streams

`GET /index.php/apps/nextsync/video/{fileId}/index.m3u8` (basic auth with the app password)

An HLS playlist of a smaller copy of the user's own video (H.264 + AAC, long edge at most 1920 px,
~5 Mbit/s, 4-second segments). The first request starts ffmpeg and waits up to ~12 s for the first
two segments; while it's still converting the playlist is an `EVENT` playlist that grows (players
reload it), and it ends with `#EXT-X-ENDLIST` once done. Later plays reuse the finished copy. An admin can have copies of 4K videos made ahead of time (admin page), or all at once with
`occ nextsync:videos`.
Segments: `GET /index.php/apps/nextsync/video/{fileId}/s00000.ts` etc. (relative URLs in the playlist).

- `404`: no such video for this user. `501`: transcoding isn't available. `503`: busy (2 videos
  already converting), not ready in time, or ffmpeg failed — play the original file instead.

## Library

The web app's view of the signed-in user's photos and videos (their own folder only), newest first
by date taken. Phones can use it too. All under `/ocs/v2.php/apps/nextsync/api/v1/`.

**Views.** Several endpoints take `view`:

| `view` | Photos and videos |
|---|---|
| `timeline` | Everything not archived. The video half of a Live Photo is left out (it plays with its photo). |
| `videos` | Videos not archived. |
| `archive` | Archived ones. |
| `folder:<fileId>` | Directly in that folder (`fileId` from `folders`). |
| `album:<id>` | In an album you own or that's shared with you. |
| `person:<id>` | With that person in them (Recognize). |
| `tag:<id>` | With that tag, not archived. |
| `place:<name>` | Taken in a place with that name, in any country. |
| `town:<CC>:<name>` | Taken in that town or city (`name` and `country` from `places`; `CC` is `--` when the town has no country). |
| `country:<CC>` | Taken in that country (two-letter code from `places` → `countries`). |
| `trip:<YYYY-MM-DD>` | A trip's own photos (its first day; see Memories). |
| `favorites` | Starred (Nextcloud favorites), not archived. |
| `bounds:<minLat>,<maxLat>,<minLon>,<maxLon>` | Taken inside that area (not archived). |
| `search:<text>` | File or folder name contains the text, or the place or country, a named person, a tag or one of your albums matches it. |

**Filters** (on `photos/days` and `photos`): `filter=` one or more of `photos`, `videos`, `live`
(Live Photos), `located`, `unlocated`, `edited`, `screenshots` (comma separated, all must match), and
`from=`/`to=` (Unix seconds, inclusive).

**Memories** have their own endpoints (below), so the web app and the phone apps show the same
ones. To show a memory's photos, use `view=timeline` with its `from`/`to`.

| Endpoint | What it does |
|---|---|
| `GET photos/days?view=&tz=` | `{view, tz, total, days: [["2026-12-11", 14], …]}`, newest day first. Days are in `tz` (an IANA name; default: the user's Nextcloud time zone). |
| `GET photos?view=&offset=&limit=` | One page: `{total, offset, items}`. `limit` 1-1,000 (default 200). The sum of `days` counts before a day is that day's `offset`. |
| `GET photos/items?ids=1,2,3` | Details of up to 1,000 of your own files, each with `people: [{id, name}]`. |
| `POST photos/edit` | Change date and/or place, see below. Returns `{changed}`. |
| `POST photos/archive` `{fileIds, archived}` | Archive (`true`) or bring back (`false`). Returns `{changed}`. |
| `POST photos/favorite` `{fileIds, favorite}` | Star (`true`) or unstar (`false`) your own files. These are Nextcloud's favorites, the same as in Files and the phone apps' hearts. Returns `{changed, favorites: [ids still starred]}`. |
| `POST client-error` `{message, where, stack, view, version}` | The web app reports its own script errors; logged as a warning in Nextcloud's log. At most 20 per user per hour. |
| `GET duplicates` | `{groups: [{ids, size}], extra, bytes}`: your photos and videos that are exact copies of each other (same SHA-1). Each group's `ids` are oldest file first; groups with the most space to free come first. `extra` is the copies beyond the first, `bytes` the space they take. Only files the server has fingerprinted are compared. |
| `GET map` | `{points: [[fileId, lat, lon], …]}` for every timeline photo with a place. |
| `GET map/clusters?bounds=&zoom=` | Pins for a map: `bounds` is `minLat,maxLat,minLon,maxLon` (longitudes may go past ±180), `zoom` 0-22. The area is cut into squares of 180 / 2^zoom degrees: `{clusters: [{center: [lat, lon], count, preview: {fileId, etag}}]}`, `preview` being the newest photo in the square. |
| `GET map/start` | `{start: {lat, lon, count} \| null}`: where the newest photo with a place was taken. |
| `GET folders?path=` | `{path, fileId, name, count, folders: [{fileId, name, path, count, cover}]}`: sub-folders that have photos somewhere inside, with how many and a cover `fileId`. `count` is the photos directly in `path`. |
| `GET people` | `{available, people: [{id, name, count, cover: {fileId, x, y, w, h}}]}`. `available` is `false` without Recognize. The cover is the largest face, as fractions (0-1) of the photo. |
| `PUT people/{id}` `{name}` | Name a person (updates Recognize's name, so it's the same everywhere). 409 if another person already has that name. |
| `GET people/{id}/faces` | `{faces: [{detectionId, fileId, x, y, w, h}]}`: every face of this person in your photos, biggest first. |
| `PUT people/{id}/cover` `{detectionId}` | Show this face for the person (kept per user by NextSync, by face, so it survives merges and Recognize regrouping). Without a pick, a person keeps the face they were first shown with. |
| `POST people/{id}/merge` `{people: [ids]}` | Move those people's faces into this person and delete them (in Recognize). Returns `{moved}`. |
| `POST people/{id}/remove` `{fileIds}` | "Not this person": unassign this person's faces in those photos. Returns `{removed}`. |
| `GET tags` | `{tags: [{id, name, count, cover}]}`: visible tags on your photos (Recognize's object tags and any others). |
| `GET places` | `{places: [{name, country, count, cover, lat, lon}], countries: [{code, count, places, cover, lat, lon}]}`: towns and cities where your timeline photos were taken, and their countries, most photos first (the same offline list as `place` and `country` in the feed). Towns with the same name in different countries are separate. `country` / `code` is a two-letter code (`null` if unknown); `places` is how many towns. |
| `GET places/search?q=&region=` | 1.21.1+: `{results: [{name, country, lat, lon}]}`: up to 10 towns and cities from the server's offline town list whose name contains `q` (accents ignored, at least 2 characters), for Change place. Whole-name and starts-with matches first, then towns the user has photos in, then towns in `region` (two-letter code, e.g. from the browser's language). Nothing is looked up outside the server. |
| `GET search?q=` | For a search box: `{q, countries, places, people, tags, albums, count}`: up to 8 matching countries (by name in the user's language or English, or exact code), places, named people, tags and albums, and how many photos `view=search:<q>` lists. At least 2 characters. |
| `GET settings/timeline` | 1.22.2+: the user's timeline folders `{show: [paths], hide: [paths], chosen}` (paths relative to their files; `show` empty = all their files; `chosen` false until they've saved a choice). |
| `PUT settings/timeline` | Body `{show, hide}` (up to 50 each). Views `timeline`, `videos`, `bounds:` and `search:`, places, countries and the map only include photos in `show` folders (or anywhere when empty) and not in `hide` folders, counting subfolders. `favorites`, `person:`, `tag:`, albums and `folder:` aren't affected. The phone feed isn't affected. |

**Items** have the same fields as the media feed (without `sha1`), plus `name`, `owner`,
`dateSource` (`edited`, `file` or `modified` when the file has no date and its last-change time is
used), `archived`, `edited`, `screenshot` (marked as one in its details, as iPhone does, or
named `Screenshot…` / in a `Screenshots` folder) and `favorite` (starred by you; always `false` for other people's
photos). `path` is `null` for other people's photos (shared albums).

**Changing date and place** (`POST photos/edit`): only your own files, up to 5,000 at once.

```json
{"fileIds": [1, 2], "taken": 1795448400}      set this date (Unix seconds) on all of them
{"fileIds": [1, 2], "shift": -3600}           move each one's date by this many seconds
{"fileIds": [1, 2], "resetDate": true}        back to the file's own date
{"fileIds": [1, 2], "lat": 41.88, "lon": -87.63}   set this place
{"fileIds": [1, 2], "noLocation": true}       remove the place
{"fileIds": [1, 2], "resetLocation": true}    back to the file's own place
```

A date and a place change can go in one request. NextSync keeps the corrections in its own table;
files are never rewritten.

**Your own originals:** `GET /index.php/apps/nextsync/file/{fileId}` (Range supported, `?download=1`
to download). Previews: Nextcloud's `/index.php/core/preview?fileId=…`.

## Memories

On this day, past months, trips and Year in places, worked out on the server from the timeline
(`view=timeline`) and the offline place list. All under `/ocs/v2.php/apps/nextsync/api/v1/`, all
`GET`, all taking `tz=` (IANA time zone; empty = the user's Nextcloud time zone), which decides where
days start and end. Apps only draw them: the words ("On this day", "2 years ago", "Trip · Jul 2–5,
2024", "2026 in places") are made by each app from the fields, in its own language.

**`memories`** → `{tz, memories: [...]}`, the memories row, at most 4 cards in this order:

1. **On this day**: today's date in the most recent past year with photos.
2. **The featured card** (`featured: true`): Year in places in December and January, else a trip
   that ended in the last 30 days. With neither, On this day is the featured card.
3. **Trips** (filling the free places): recent ones, then ones from past years that started within
   30 days of today's date.
4. **This month in past years**, as one card (always kept when there's room for nothing else).

| `kind` | Extra fields |
|---|---|
| `day` | `year`, `yearsAgo` (photos on today's date in the most recent past year that has some) |
| `trip` | `start`, `end` (`YYYY-MM-DD`), `place`, `country`, `places` (town names in visiting order), `countries`, `yearsAgo` (0 = recent) |
| `year` | `year`, `towns`, `countries`, `trips`, `photos` |
| `months` | `month` (1–12), `years: [{year, yearsAgo, from, to, count, cover}]` newest first (this month in each of the last 3 years that has photos) |

Every card also has `key` (`day-2025-12-29`, `trip-2024-07-02`, `year-2026`, `months-12`),
`featured`, `from`/`to` (Unix seconds, inclusive), `count` and `cover` (a photo item, same fields as
`photos`, or null). A `months` card opens a page with one card per year; each of those opens that
month (`view=timeline` with the year's `from`/`to`).

**Familiar places** of a year are the towns with photos on 10 or more days that year, plus the
town with photos on the most days. **A trip** is one or more days in a row with photos taken more
than 50 km (about 30 miles) from all of them. A trip of a single day has to
reach more than 100 km (about 60 miles), so a visit nearby isn't a trip. A trip needs at least 5
photos, 3 of them with a place. One day in a familiar place or without located photos doesn't end
a trip; two such days in a row do. **A trip's photos** are the ones taken away, plus photos
without a place taken between a day's first and last photo away, so photos at home before leaving
aren't part of it. Show them with `view=trip:<start>` (e.g. `trip:2024-07-02`) on `photos/days` and
`photos`; a day's `from`/`to` narrows it to that day.

**`memories/trip/{YYYY-MM-DD}`** (the trip's start) → the trip's card fields plus `days: [{day, from,
to, count, place, country}]` (`place` null on a day without located photos). 404 if there's no
such trip.

**`memories/year/{YYYY}`** → `{year, from, to, towns, countries, trips, photos, places, tripList}`.
`places: [{name, country, count, month, allYear, first, cover}]` in the order first visited that
year; `month` (1–12) is the first month there, `allYear` is true with photos in 6 or more months,
`first` is true when there were no photos there in earlier years. `tripList`: that year's trips as
cards. 404 when the year has no photos.

**`memories/years`** → `{years: [{year, towns, countries, photos, cover}]}`, years with located
photos, newest first.

**`memories/trips`** → `{trips: [trip cards]}`, every trip, newest first.

Memories are worked out from the user's photos once and saved on the server (table
`nextsync_memories`); they're worked out again only when the photos change, so these calls are
cheap. Apps should still keep the last answer and show it at once, then refresh in the background.

**`memories/page`** → `{shelves: [{id, count, cards, …}]}`, the whole Memories page (opened by
**See all** next to the Memories row). Draw the shelves in the order sent and skip any id you don't
know; empty shelves are left out. Ids: `highlights` (the Memories row's cards), `trips` (every trip,
newest first), `years` (Year in places for each year, newest first), `onthisday` (with `month`,
`day`: today's date in each past year with photos, kind `day`), `months` (with `month`: this month in
each past year with photos, kind `month`: `{key, year, month, yearsAgo, from, to, count, cover}`,
opened like a `day` card with `from`–`to`).

## Albums

**Albums are the Photos app's albums.** NextSync shows the same albums as Nextcloud's Photos app:
yours, and those shared with you directly or through a group. They have ids like `p12`.

- **Reading** goes through NextSync's API (below), which reads the Photos app's tables.
- **Changing** goes through the Photos app's own WebDAV album API, so both apps always agree:

| Change | Request |
|---|---|
| Create | `MKCOL /remote.php/dav/photos/<you>/albums/<name>` |
| Add a photo (your own) | `COPY /remote.php/dav/files/<you>/<path>` with `Destination: …/photos/<you>/albums/<name>/<file name>` (409 = already in it) |
| Remove a photo | `DELETE …/photos/<you>/albums/<name>/<fileId>-<file name>` |
| Rename | `MOVE …/photos/<you>/albums/<name>` with `Destination: …/photos/<you>/albums/<new name>` |
| Delete (yours) / leave (shared) | `DELETE …/photos/<you>/albums/<name>` / `DELETE …/photos/<you>/sharedalbums/<name> (<owner>)` |
| Share, public link | `PROPPATCH` the album with `nc:collaborators` = JSON `[{id, type}]` (0 user, 1 group, 3 link; send `{"id": "", "type": 3}` to create a link). The list replaces the current one. |

Albums shared with you use `…/photos/<you>/sharedalbums/<name> (<owner>)/…` the same way (you can add and remove your own photos).

| Endpoint (OCS) | What it does |
|---|---|
| `GET albums` | `{own: [album], shared: [album], photos: true}` |
| `GET albums/{id}` | One album you own or that's shared with you. |
| `GET albums/items?ids=p12,p13` | 1.22.2-beta.6+ (capability `album-items: 1`): `{"p12": {version, ids: [fileId]}}` for up to 50 albums, newest first. Albums you can't see are left out. |

Album: `{id, source: "photos", name, count, cover, start, end, version, updated, owner, ownerName, shares, link, collaborators, members}`. `members` (1.22.2+): who it's shared with, `[{id, type: "user"|"group", name}]`, for the owner and for people it's shared with.
For the owner only: `shares` (`[{user, type, name}]`, users and groups), `link` (the public link's
token) and `collaborators` (the raw list for `PROPPATCH`). Photos: `GET photos?view=album:p12`.
`cover` is the most recently added photo, as in the Photos app.
`version` (1.22.2-beta.6+): changes whenever photos are added or removed; a phone that saved an album's ids re-reads them only when it changes.

**Upgrading from 1.19.0-beta.1/beta.2:** albums made in NextSync move into the Photos app once,
with their photos, shares and public link (the same link keeps working).

**Without the Photos app,** NextSync keeps its own albums (numeric ids) and these OCS endpoints
change them: `POST albums {name, fileIds?}`, `PUT albums/{id} {name?, cover?}`,
`DELETE albums/{id}`, `POST albums/{id}/files {fileIds}`, `POST albums/{id}/files/remove {fileIds}`,
`PUT albums/{id}/shares {users}`, `POST`/`DELETE albums/{id}/link`.

**Shared albums** (signed in, the album shared with you):
`/index.php/apps/nextsync/album/{id}/preview/{fileId}?x=&y=&a=` and `…/album/{id}/file/{fileId}`.

**Public links** (no sign-in; wrong tokens are throttled): the page is
`/index.php/apps/nextsync/s/{token}` (Photos app links work here too, and NextSync's links work in
the Photos app at `/apps/photos/public/{token}`); JSON at `…/s/{token}/album`, `…/s/{token}/days?tz=`,
`…/s/{token}/photos?offset=&limit=`; images at `…/s/{token}/preview/{fileId}` and
`…/s/{token}/file/{fileId}`. Items on public links have no location.

## Smart albums

Server app 1.22.0+ (capability `smart-albums: 1`). A smart album is a normal album (in the Photos
app when it's installed, else NextSync's own) that the server keeps filled with the user's photos
taken at chosen places: whole countries and/or towns, as listed by `GET places`. A background job
adds new matches every 15 minutes. Each photo is added once only, so one the user takes out stays
out. Deleting the album ends the smart album.

| Method | Path | Body | Result |
|---|---|---|---|
| GET | `smart-albums` | | `{smartAlbums: [{id, album, name, places, added, filled}]}` |
| POST | `smart-albums` | `{name, places: [{town: "Chicago" \| null, country: "US"}]}` | the smart album (the album is made and filled right away) |
| DELETE | `smart-albums/{id}` | | `{id}` — stops filling; the album and its photos stay |

`album` is the album's id as used by `albums/{id}` (`"p12"` for a Photos app album). `town: null`
means the whole country, which covers its towns. At most 50 places. A name already used by one of
the user's albums answers 409.

## How changes are tracked

The app records every add, change, move or rename (including whole folders), copy, delete and
trash restore of a photo or video in `oc_nextsync_changes`, plus a change whenever a fingerprint,
metadata or blurhash arrives. Deletes are kept as tombstones, and entries older than 30 days are
removed daily. The feed reads each file's current state when it answers, so replaying a page gives
the same result.

Uploads that send `OC-Checksum: SHA1:<hex>` (as NextSync does) are usable by the bulk check
straight away; the server confirms the fingerprint later. The fingerprint is also saved in
Nextcloud's own checksum field, so WebDAV `oc:checksums` reports it for every file.
