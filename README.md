# NextSync

Your photos and videos in Nextcloud by date, with albums, a map, people and folders, and the
server app for the **NextSync** photo backup apps on iOS and Android.

It gives every photo and video in your Nextcloud a fingerprint, reads where and when each one was
taken, and keeps a change feed, so the phones can tell what's already backed up without
downloading or listing everything.

![Timeline with memories](screenshots/timeline.png)

| Map | Places | Albums |
|---|---|---|
| [![Map](screenshots/thumbs/map.png)](screenshots/map.png) | [![Places](screenshots/thumbs/places.png)](screenshots/places.png) | [![Albums](screenshots/thumbs/albums.png)](screenshots/albums.png) |

## What it does

**In the browser** (NextSync in Nextcloud's top bar, for every user)

- **Photos:** everything by date taken, grouped by day, with a year bar to jump anywhere; also
  Videos and Archive.
- **Memories:** **On this day** a year ago and this month in past years, above the timeline.
- **Favorites:** a heart on any photo; the same as Nextcloud's stars in Files and the phone apps.
- **Duplicates:** exact copies of the same photo or video, so you can keep one.
- **Recently deleted:** restore photos and videos from the Nextcloud trash.
- **Albums:** the same albums as Nextcloud's Photos app; share with people, groups or a link.
- **Places** by country and town, and **search**, with filters.
- **Map:** a full-page map of where photos were taken, with the photos in view a click away.
- **People and Things:** from Nextcloud's Recognize app, if installed. Name, merge and fix people.
- **Folders**, and **changing the date or place** of one photo or many (files aren't rewritten).
- **Smaller video streams (experimental, off by default):** made with ffmpeg on the server.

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
- Photos and their locations never leave the server. The server's one download is the public
  town list, and only when you click **Update place list**.
- The web app's map pictures (the Map page and the Change place window) are loaded by each
  browser from OpenStreetMap: it sees the browser's address, the area shown and the server's name,
  never photos or pins. Choose your own map server or **Outline only** in Server setup → Map to
  avoid that. OpenStreetMap's free server is meant for light use; busy servers should use their
  own or a paid one.
- **Town search** in Change place uses the built-in town list on the server; what you type never
  leaves it.
- **Address search** in Change place (on by default with the OpenStreetMap map, a switch in Server
  setup → Map) asks OpenStreetMap's Nominatim only when someone presses search: it gets what they
  typed and the browser's address.

## Requirements

- Nextcloud 34 or 35
- PHP 8.2 or newer (Nextcloud 35 needs 8.3)
- Background jobs set to **Cron** (Administration settings → Basic settings), so the library keeps
  getting caught up

For the web app (all optional; the admin page's **Web app and server** section checks each one):

- **ffmpeg** for smaller video streams, if you turn them on (`sudo apt install ffmpeg`)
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
marked *Pre-release* (for example `v1.19.0-beta.14`). Install them by hand the same way. Back up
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

- **Memories:** cards above the timeline — **On this day** (today's date one year ago) and this month
  in each of the last 3 years. A card opens its photos; years with nothing are left out.
- **Timeline, Videos, Archive:** newest first, grouped by day; the year bar on the right jumps
  anywhere. Filter by photos, videos, Live Photos, with or without a place, changed, or year.
  Click a photo to view it; **i** shows its details.
- **Places:** your countries first, then every town and city your photos were taken in; click
  one to see them.
- **Favorites:** the heart in the viewer (or **F**), or **Favorite** on a selection. These are
  Nextcloud's stars, so they match Files and the phone apps.
- **Duplicates:** exact copies of the same photo or video, grouped, oldest copy first.
  **Select extra copies**, then delete them to the Nextcloud trash.
- **Recently deleted:** photos and videos in your Nextcloud trash. **Restore** puts them back;
  **Delete forever** removes them for good.
- **Search** (top of the side bar): file and folder names, places and countries, people, things
  and albums.
- **Select** photos (the circle on each one; shift-click for a range, or the circle next to a day)
  to add them to an album, change their date or place, archive, download or delete them.
- **Albums** are the Photos app's albums: the same albums in both apps. **Share** with people or
  groups on this Nextcloud, or create a **public link** (the page doesn't show where photos were
  taken).
- **Map:** a full-page street map with your photos grouped into pins; click a pin to zoom in, and
  up close to open the photo. **Show photos** (with how many are in view) lists the photos in the
  area beside the map; your browser remembers whether it's open. The map follows Nextcloud's
  light or dark theme. Map pictures come from OpenStreetMap unless the admin picks their own map
  server or the outline map (Server setup → Map).
- **Side bar:** the arrow next to NextSync shrinks it to icons; hover an icon for its name.
- **People** and **Things** (with Recognize): name people, merge people who are the same, choose
  each person's face photo, and take a person out of photos they're not in. **Folders**.

| Map with its photo list | Photo viewer |
|---|---|
| [![Map with photos](screenshots/thumbs/map-photos.png)](screenshots/map-photos.png) | [![Viewer](screenshots/thumbs/viewer.png)](screenshots/viewer.png) |

Changed dates and places are kept by NextSync, not written into the files, and the phone apps get
them too.

## First run

The background job catches up an existing library a little at a time (about 2 minutes of work
every 5 minutes). New uploads wait in NextSync's own queue and are fingerprinted in batches, up to
a minute each cron run. To do it all now:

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
| `occ nextsync:library [user…]` | Rebuilds the library table now, for every user or the ones named. It keeps itself up to date and is built automatically when needed; use this if something ever looks wrong. |
| `occ nextsync:delta` | Fingerprints new and changed files, and cleans up deleted ones. The same work as the background job, all at once. |
| `occ nextsync:full` | Reads every photo and video again and corrects any wrong fingerprint. Continues the admin page's **Check everything** if one is running. |
| `occ nextsync:status` | How many files are done, waiting and unreadable. |
| `occ nextsync:videos [--minutes=N]` | Makes the smaller copies of 4K videos now, one after another (needs video conversion on). Run it once to do them all, then from cron like the preview generator to keep up: `*/10 * * * * php -f /var/www/nextcloud/occ nextsync:videos`. A run that finds another one still going stops at once. |
| `occ nextsync:status --failed` | Which files couldn't be read, where they are on disk, and why. |
| `occ nextsync:status --location` | Why some photos have no location, with a sample you can check by hand. |

Add `--user <name>` to `delta` or `full` to do one user only, or `--dry-run` to see how many files
would be processed without changing anything.

## Admin page

**Administration settings → NextSync.** Only admins can see it. It has five tabs:

- **Overview:** what's running right now, how far indexing is (fingerprinted, date and place
  read, with a place), the totals, and **recommendations** for this server. **Hash now** runs the
  work in your browser until it's done.
- **Indexing:** when cron and the background job last ran, the run history, recent files,
  duplicates and unreadable files. **Retry unreadable files** and **Check everything** (re-read
  every file and fix any wrong fingerprint; it keeps going in the background) are here.
- **Library:** where photos were taken, how many have a location and a date, photos by year, the
  top places, and **Update place list** (downloads the public town list and rebuilds it here).
- **Users:** every account in a list you can search, filter, sort and export as CSV. Click a user
  for their profile, backup readiness, photos, locations, duplicates, storage and last login.
- **Server setup:** checks for speed (HTTPS, HTTP/2, database, PHP-FPM, OPcache, memory cache,
  cron), thumbnails (HEIC and video are tested with real files through Nextcloud's previews),
  video playback and apps (Photos, Recognize, Preview Generator), each with what to do. Also the
  **video conversion** settings and how the web app is used.

| Library | Users | Server setup |
|---|---|---|
| [![Library](screenshots/thumbs/admin-library.png)](screenshots/admin-library.png) | [![Users](screenshots/thumbs/admin-users.png)](screenshots/admin-users.png) | [![Server setup](screenshots/thumbs/admin-setup.png)](screenshots/admin-setup.png) |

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

**The browser tab still shows the old NextSync icon.**
Nextcloud keeps a copy of each app's tab icon. Make it rebuild them, then reload:

```bash
CB=$(sudo -u www-data php occ config:app:get theming cachebuster)
sudo -u www-data php occ config:app:set theming cachebuster --value=$((CB+1))
```

**Where to look when something goes wrong.**
NextSync writes warnings and errors to Nextcloud's log, under the app `nextsync`: Administration
settings → Logging, or `occ log:tail` / `data/nextcloud.log`. That includes errors in the web app
itself (reported by the browser), thumbnails that couldn't be made, and files whose date or
location couldn't be read.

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
Map: [Leaflet](https://leafletjs.com), BSD-2-Clause (see [js/vendor/leaflet.LICENSE](js/vendor/leaflet.LICENSE)); map data
© [OpenStreetMap](https://www.openstreetmap.org/copyright) contributors when OpenStreetMap is used.
Video streaming in the browser: [hls.js](https://github.com/video-dev/hls.js), Apache-2.0
(see [js/vendor/hls.LICENSE](js/vendor/hls.LICENSE)).
