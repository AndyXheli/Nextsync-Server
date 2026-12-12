# NextSync

Your photos and videos in Nextcloud by date, with albums, a map, people and folders, and the
server app for the **NextSync** photo backup apps on iOS and Android.

It gives every photo and video in your Nextcloud a fingerprint, reads where and when each one was
taken, and keeps a change feed, so the phones can tell what's already backed up without
downloading or listing everything.

![NextSync admin page](screenshots/store/1-overview.png)

## What it does

**In the browser** (NextSync in Nextcloud's top bar, for every user)

- **Photos:** everything by date taken, grouped by day, with a year bar to jump anywhere; also
  Videos and Archive.
- **Albums:** the same albums as Nextcloud's Photos app; share with people, groups or a link.
- **Places** and **search**, with filters.
- **Map:** where photos were taken, with no map service involved.
- **People and Things:** from Nextcloud's Recognize app, if installed.
- **Folders**, and **changing the date or place** of one photo or many (files aren't rewritten).
- **Smooth video playback:** smaller streams made with ffmpeg on the server.

**For the phone apps**

- **Fingerprints every photo and video** (SHA-1), once, on the server. New uploads are done as they
  arrive and your existing library is caught up in the background.
- **Answers "is this already backed up?"** in bulk: a phone sends up to 5,000 fingerprints and gets
  back the ones that are already there.
- **Reads each file's details itself:** date taken, GPS location, size and Live Photo pairs, from
  photos (JPEG, HEIC, PNG and more) and videos (iPhone and Android). No extra apps needed.
- **Names places offline:** the nearest town within 50 km, from a built-in GeoNames list.
- **Sends phones only what changed** through a media feed, after one full sync.

**Private by design**

- Each user's files are only ever matched against their own files, never anyone else's.
- Only users' own folders are included: no external storage, group folders or shares.
- Nothing about your users or their photos leaves the server. The one download the app can make
  is the public town list, and only when you click **Update place list**.

## Requirements

- Nextcloud 34 or 35
- PHP 8.1 or newer
- Background jobs set to **Cron** (Administration settings → Basic settings), so the library keeps
  getting caught up

For the web app (all optional; the admin page's **Web app and server** section checks each one):

- **ffmpeg** for smooth video playback (`sudo apt install ffmpeg`)
- Nextcloud previews for **HEIC** (iPhone photos) and **videos**: add `OC\Preview\HEIC` and
  `OC\Preview\Movie` to `enabledPreviewProviders` in `config.php`
- A memory cache (**APCu**, `memcache.local`) so big libraries load quickly
- Nextcloud's **Recognize** app for People and Things
- Nextcloud's **Photos** app (shipped with Nextcloud) for albums; without it NextSync keeps its
  own albums

## Install

**From the App Store:** Apps → search **NextSync** → Download and enable.

**By hand:** download `nextsync-<version>.tar.gz` from the
[latest release](https://github.com/AndyXheli/Nextsync-Server/releases/latest), then on the server:

```bash
cd /var/www/nextcloud
sudo tar -xzf ~/nextsync-<version>.tar.gz -C apps/
sudo chown -R www-data:www-data apps/nextsync
sudo -u www-data php occ app:enable nextsync
```

**Beta versions** are on the [releases page](https://github.com/AndyXheli/Nextsync-Server/releases)
marked *Pre-release* (for example `v1.19.0-beta.2`). Install them by hand the same way. Back up
the server first: Nextcloud can't go back to an older version.

**To update by hand,** replace the folder and run the upgrade:

```bash
cd /var/www/nextcloud
sudo rm -rf apps/nextsync
sudo tar -xzf ~/nextsync-<version>.tar.gz -C apps/
sudo chown -R www-data:www-data apps/nextsync
sudo -u www-data php occ upgrade
```

## Using it

Everyone gets **NextSync** in Nextcloud's top bar:

- **Timeline, Videos, Archive:** newest first, grouped by day; the year bar on the right jumps
  anywhere. Filter by photos, videos, Live Photos, with or without a place, changed, or year.
  Click a photo to view it; **i** shows its details.
- **Places:** every town and city your photos were taken in; click one to see them.
- **Search** (top of the side bar): file and folder names, places, people, things and albums.
- **Select** photos (the circle on each one; shift-click for a range, or the circle next to a day)
  to add them to an album, change their date or place, archive, download or delete them.
- **Albums** are the Photos app's albums: the same albums in both apps. **Share** with people or
  groups on this Nextcloud, or create a **public link** (the page doesn't show where photos were
  taken).
- **Map**, **People** and **Things** (with Recognize), and **Folders**.

Changed dates and places are kept by NextSync, not written into the files, and the phone apps get
them too.

## First run

The background job catches up an existing library a little at a time (about 2 minutes of work
every 5 minutes). To do it all now:

```bash
sudo -u www-data php occ nextsync:delta
```

It reads every photo and video once, so a large library takes a while. Run it inside `screen` or
`tmux` if your SSH session might drop.

**Optional: blurred previews for older photos.** The phones show Nextcloud's blurred placeholder
while a thumbnail loads. Nextcloud only makes those for new uploads, so generate them once for
everything else:

```bash
sudo -u www-data php occ files:scan --all --generate-metadata
```

## Commands

| Command | What it does |
|---|---|
| `occ nextsync:delta` | Fingerprints new and changed files, and cleans up deleted ones. The same work as the background job, all at once. |
| `occ nextsync:full` | Reads every photo and video again and corrects any wrong fingerprint. Continues the admin page's **Check everything** if one is running. |
| `occ nextsync:status` | How many files are done, waiting and unreadable. |
| `occ nextsync:status --failed` | Which files couldn't be read, where they are on disk, and why. |
| `occ nextsync:status --location` | Why some photos have no location, with a sample you can check by hand. |

Add `--user <name>` to `delta` or `full` to do one user only, or `--dry-run` to see how many files
would be processed without changing anything.

## Admin page

**Administration settings → NextSync.** Only admins can see it.

The top of the page shows what's running right now, with progress, and the totals: photos, videos,
data, files waiting, duplicates and files that couldn't be read. **Hash now** runs the work in your
browser until it's done.

**Where and when** maps where photos were taken and shows how many have a location and a date,
photos by year, and the top places.

![Where and when](screenshots/where-and-when.png)

**Users** lists every account in a compact list you can search (name, email, group or
organisation), filter (Needs attention, Ready, Indexing, Phone waiting, Never signed in,
Disabled), sort by any column and page through. Click a user to see their profile, groups,
backup readiness, photos, locations, duplicates, unreadable files, storage and last login.
**Export CSV** downloads the list as shown.

![Users](screenshots/per-user.png)

**Activity** shows when cron and the background job last ran, and the last runs.

**Web app and server** checks what the web app uses on this server and how to fix what's missing:
video conversion (ffmpeg found, its version, copies stored), thumbnails for photos, HEIC and
videos, the memory cache, Recognize (faces and objects, people found) and PHP. It also has the
**video conversion** settings (on/off, space for converted copies, ffmpeg's path, delete copies)
and how the web app is used: albums, shares, public links, corrected and archived photos.

**Maintenance:**

- **Retry unreadable files:** try the files that failed again.
- **Check everything:** re-read every file and fix any wrong fingerprint. It keeps going in the
  background if you leave the page.
- **Update place list:** download the latest public town list and rebuild it on the server.

![Maintenance](screenshots/maintenance.png)

## Troubleshooting

**A new user, or files copied straight onto the server, don't show up.**
Nextcloud doesn't know about files put on its disk directly until it scans them. Scan, then catch up:

```bash
sudo -u www-data php occ files:scan <user>
sudo -u www-data php occ nextsync:delta
```

**I moved files from one user to another.**
Scan both users, then run `delta`. The old owner's entries are removed and the new owner's are
added. Moves made with `occ files:transfer-ownership` are picked up the same way.

```bash
sudo -u www-data php occ files:scan <old-user>
sudo -u www-data php occ files:scan <new-user>
sudo -u www-data php occ nextsync:delta
```

**`delta` says everything is done, but the page says "Checking everything".**
They're different jobs. `delta` looks for files without a fingerprint. **Check everything**
re-reads every file to confirm its fingerprint is still right. To finish it now, run
`occ nextsync:full`, or stop it on the admin page.

**Some files couldn't be read.**
`occ nextsync:status --failed` lists them with their path on disk and the reason. Fix the file or
its permissions, then click **Retry unreadable files**.

**Lots of photos have no location.**
`occ nextsync:status --location` breaks it down: usually screenshots, saved images and photos
taken with location turned off. It prints a sample you can check with `exiftool`.

**Nothing happens in the background.**
Check that background jobs use **Cron** and that the system cron runs `cron.php` every 5 minutes.
The admin page's **Activity** section shows when cron and the job last ran.

## For developers

- [API](docs/API.md): capability, bulk check, index progress, the media feed, the library and
  albums.
- [Releasing](docs/RELEASING.md): building, signing and publishing to the App Store.
- `scripts/build-zip.sh` builds `build/nextsync-<version>.tar.gz` (and a `.zip`), after checking
  every PHP and JS file for syntax errors.

## Licence

AGPL-3.0-or-later (see [LICENSE](LICENSE)).

Place names: [GeoNames](https://www.geonames.org), CC BY 4.0 (see [data/README.md](data/README.md)).
Map outlines: [Natural Earth](https://www.naturalearthdata.com), public domain.
Video streaming in the browser: [hls.js](https://github.com/video-dev/hls.js), Apache-2.0
(see [js/vendor/hls.LICENSE](js/vendor/hls.LICENSE)).
