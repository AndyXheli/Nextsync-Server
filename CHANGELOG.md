# Changelog

## 1.22.7 - 2027-01-01

**Memories**
- **Trips:** days when your photos were taken far from the places you're often at (home, work,
  family: any town with photos on 10 or more days that year) become a trip, like "Chicago · Trip ·
  Jul 2–5, 2024". A single day away has to be more than about 60 miles (100 km). A trip shows only
  the photos taken away, day by day with the place of each day.
- **Year in places:** how many towns, countries, trips and photos in a year, with a card for each
  place in the order you went there.
- **On this day** (the most recent past year with photos on today's date) and **this month through
  the years**.
- **Memories row** above the timeline: On this day first, then the year or a recent trip, trips and
  this month; same-size cards, each with its own cover photo. **See all** opens the Memories page
  with every trip, year, On this day and month.
- **Play as a story:** trips and years play full screen, one photo at a time.
- Memories are worked out on the server, once, and saved; they're only worked out again when your
  photos change. The phone apps can show the same memories. Nothing leaves the server.

**Screenshots filter**
- A new **Screenshots** chip: iPhone screenshots from the mark iOS puts in them; Android, Mac and
  Windows screenshots from their name or a `Screenshots` folder.

**Places**
- Photos are named after the **town or city**, not a nearby neighborhood (for example San Francisco
  instead of Chinatown); bigger places win near their centre. Existing photos are renamed on their own.
- **Update place list** downloads the list straight from GeoNames. Admins are warned (Administration
  → Overview and the NextSync admin page) when it's more than 6 months old, and can let it update
  itself (off by default).

**Video**
- **Video conversion is off by default and marked experimental:** videos play as the original files.
  When an admin turns it on, a video is converted the first time it's played and the copy is kept.
  Servers where it was already on keep it on.
- **HDR videos no longer look washed out** in converted copies; older HDR copies are remade the next
  time they're played. 60 fps videos convert faster.

After updating, each library is re-indexed once, existing PNG images get a one-time quick check for
screenshots, and memories are worked out once.

## 1.22.7-beta.14 - 2027-01-01
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **HDR videos no longer look washed out:** converted copies of iPhone HDR videos keep their contrast
  and colour. Copies already made of HDR videos are remade by themselves the next time they're played.
- **Each card in the Memories row has its own cover photo.** On 1 January, On this day, last year's
  Year in places and the month card could all show the same photo (the first one of the year).

## 1.22.7-beta.13 - 2027-01-01
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Simpler video conversion:** the option to get 4K videos ready in the background is gone. When
  conversion is on, a video is converted the first time it's played and the copy is kept for next
  time; nothing runs in the background. Copies already made are kept and used.

## 1.22.7-beta.12 - 2026-12-31
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **4K videos ready before you play them (optional, off by default):** a new checkbox on the admin page
  lets the server make the smaller copies of 4K videos in the background, the newest first, one at a
  time. It stands still while a video someone is watching is converted, and stays within the space you
  set for copies.
- **Better colours for HDR videos:** white is nearly white instead of grey, and skin tones are no
  longer too dark. Older copies of HDR videos are remade by themselves.
- **Faster conversion** of 60 fps videos.

## 1.22.7-beta.11 - 2026-12-31
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Video conversion is off by default and marked experimental.** Videos play as the original files
  unless an admin turns conversion on (Administration → NextSync → Video playback, or
  `occ config:app:set nextsync video_transcode --value=yes`). Converting 4K or HDR video can take
  longer than playing the original. Servers where an admin already turned it on keep it on.

## 1.22.7-beta.10 - 2026-12-30
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **On this day comes first** in the Memories row, before Year in places and trips, like the
  iPhone app.

## 1.22.7-beta.9 - 2026-12-30
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **On this day** in the Memories row now shows the most recent past year with photos on today's
  date (for example "4 years ago"), not only last year, the same as the iPhone app.
- **Trips are worked out from familiar places instead of one hometown:** any town with photos on 10
  or more days that year (plus your most-photographed town) is familiar, and a trip is time spent
  far from all of them. A second home or a weekend place no longer shows up as trips, and a day of
  photos from home (for example ones someone sent you) no longer splits a trip in two. Memories are
  worked out again once after updating.

## 1.22.7-beta.8 - 2026-12-30
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Memories row matches the phone apps:** the cards above the timeline are all the same size,
  three across on a phone (six on a wide screen), instead of one wide card.

## 1.22.7-beta.7 - 2026-12-30
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Screenshots filter:** a new **Screenshots** chip next to Live Photos. iPhone screenshots are
  found from the "Screenshot" mark iOS puts in their details; Android, Mac and Windows screenshots
  from their name (`Screenshot…`) or a `Screenshots` folder.
- After updating, existing PNG images get a one-time quick check in the background (only the start
  of each file is read), and each library is re-indexed once.

## 1.22.7-beta.6 - 2026-12-30
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Place list age warning:** when the place list is more than 6 months old, admins see a warning in
  **Administration → Overview** and on the NextSync admin page, with a link to update it.
- **Automatic place list updates (optional, off by default):** a new checkbox on the admin page lets
  the server download the latest GeoNames list by itself once the list is 6 months old. If it
  fails, the warning says why.

## 1.22.7-beta.5 - 2026-12-30
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Places are named after the town or city:** photos in big cities were sometimes named after a
  nearby neighborhood (for example "Chinatown" for a photo elsewhere in San Francisco). The place
  list now leaves out neighborhoods, so they show the city. Existing photos are renamed on their
  own, and memories (trips, Year in places) follow.
- **Update place list** on the admin page now downloads the list straight from GeoNames, with the
  same rule.

## 1.22.7-beta.4 - 2026-12-29
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Memories page:** **See all** next to the Memories row opens one page with everything: For you,
  Trips, Year in places, On this day (today's date in every past year) and this month through the
  years. The phone apps will show the same page.
- **Lighter on the server:** memories are worked out once and saved, and only worked out again
  when your photos change (added, deleted, moved in time or given a place). Opening the app just
  reads them, and they're kept through server restarts. Deleting a user removes theirs.
- **Tidier:** Year in places moved from Places to the Memories page, and the separate All trips link
  is gone (trips are on the Memories page).

## 1.22.7-beta.3 - 2026-12-29
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Trips show only the trip's photos:** a trip's page no longer includes photos taken at home on
  the same days (for example before leaving). It shows the photos taken away, plus photos without a
  place taken in between.
- **A one-day visit nearby isn't a trip any more:** a single day away has to be more than about 60
  miles (100 km) from home. Two or more days away still count from about 30 miles (50 km).
- **More trips:** the Memories row shows trips from around this time of year (within a month) in
  past years, filling the free places, and **All trips** next to "Memories" opens every trip by year.
- **Faster memories:** the server keeps the worked-out memories for 10 minutes (starting afresh as
  soon as photos or places change), and the web app keeps them while it's open, so Year in places
  on Places and the Memories row show at once when you come back to them.

## 1.22.7-beta.2 - 2026-12-29
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Memories row, tidier:** at most 4 cards, always in the same order. The most special memory
  (Year in places in December and January, otherwise a recent trip, otherwise On this day) is shown
  wide at the front.
- **This month in past years** is now one card ("December · 2025 · 2024 · 2023") with a slice of
  each year, instead of a card per year. It opens a page with a card for each year.

## 1.22.7-beta.1 - 2026-12-29
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

**Memories: trips and Year in places**
- **Trips:** NextSync spots days when your photos were taken away from your usual town (more than
  about 30 miles / 50 km) and groups them into a trip, like "Chicago · Trip · Jul 2–5, 2024". Recent trips and trips
  from this week in past years show in the Memories row above the timeline. A trip's page shows its
  photos day by day, with the place of each day.
- **Year in places:** in December and January, a card for the year: how many towns, countries,
  trips and photos, then a card for each place in the order you went there, marked "first visit"
  where it was. Every year can be opened from the top of Places.
- **Play as a story:** trips and years play full screen, one photo at a time (tap, arrow keys or
  Esc).
- Memories are worked out on the server from the place names NextSync already has, so the phone
  apps can show the same ones. Nothing new leaves the server.

## 1.22.6 - 2026-12-27

- **Video playback:** the smaller stream for big phone videos (4K, 60/120 fps, HDR) is made much
  faster, so it keeps ahead of playback: at most 30 frames a second (with ffmpeg 4.4 or newer), a
  faster encoder setting, and decoding on the server's GPU when it has one.
- **HDR videos:** the smaller stream gets normal (SDR) colours instead of looking washed out or too
  bright (needs ffmpeg's zscale filter, as in most ffmpeg builds).
- **Restoring from the trash:** a photo's fingerprint is kept while it's in the trash, so when it's
  restored the phone apps see right away that it's back.

## 1.22.6-beta.2 - 2026-12-27
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Restoring from the trash:** a photo's fingerprint is kept while it's in the trash, so when it's
  restored the phone apps see right away that it's back (no waiting for it to be fingerprinted again).

## 1.22.6-beta.1 - 2026-12-27
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Video playback:** the smaller stream for big phone videos (4K, 60/120 fps, HDR) is made much
  faster, so it keeps ahead of playback: at most 30 frames a second (with ffmpeg 4.4 or newer), a
  faster encoder setting, and decoding on the server's GPU when it has one (otherwise the CPU, as
  before).
- **HDR videos:** the smaller stream gets normal (SDR) colours instead of being labelled HDR, so it no
  longer looks washed out or too bright (needs ffmpeg's zscale filter, as in most ffmpeg builds).

## 1.22.5 - 2026-12-26

- **Get the phone app:** a new item at the bottom of the web app's menu shows QR codes for the
  phone apps. The Android code opens NextSync in Google Play; the iPhone code opens the TestFlight
  beta. Admins get the same codes on the admin page's Overview, with **Print**.
- The codes are drawn in the browser; the links aren't sent anywhere.

## 1.22.5-beta.2 - 2026-12-25
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Get the phone app:** the Android app is now in Google Play, so its QR code opens the Google Play
  store page (no "Beta" note). The iPhone code still goes to the TestFlight beta.

## 1.22.5-beta.1 - 2026-12-24
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Get the phone app** now shows: the QR codes go to the beta apps (TestFlight for iPhone, Google
  Play testing for Android), with a "Beta" note under each. They'll switch to the App Store and
  Google Play once the apps are released.

## 1.22.4 - 2026-12-24

- **Phone app QR codes (ready, not shown yet):** once the iPhone and Android apps are in the App
  Store and Google Play, **Get the phone app** at the bottom of the web app's menu shows a QR code
  for each, and the admin page's Overview shows them with **Print**. They appear as soon as the
  store links are added. The codes are drawn in the browser; the links aren't sent anywhere.
- **Credits:** the Places page names where its town and city names come from (GeoNames, CC BY 4.0),
  and street-address results in Change place show "© OpenStreetMap contributors".
- New `THIRD-PARTY-NOTICES.md` lists the open-source code and data inside the app and their licences.
- The app description notes that Nextcloud is a trademark of Nextcloud GmbH and that NextSync is an
  independent app.
- Needs PHP 8.2 or newer (PHP 8.1 is end of life).

## 1.22.4-beta.2 - 2026-12-24
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Credits:** the Places page names where its town and city names come from (GeoNames, CC BY 4.0),
  and street-address results in Change place show "© OpenStreetMap contributors".
- New `THIRD-PARTY-NOTICES.md` lists the open-source code and data inside the app and their licences.
- The app description notes that Nextcloud is a trademark of Nextcloud GmbH and that NextSync is an
  independent app.
- Third-party notices also list the QR code library used for the phone app codes.

## 1.22.4-beta.1 - 2026-12-24
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Phone app QR codes (ready, not shown yet):** once the iPhone and Android apps are in the App
  Store and Google Play, a **Get the phone app** item at the bottom of the web app's menu shows a
  QR code for each, and the admin page's Overview shows them with **Print**. They appear as soon
  as the store links are added; until then nothing changes.
- The codes are drawn in the browser; the links aren't sent to any QR service.

## 1.22.3 - 2026-12-23

**Admin page, cleaned up**
- **Three tabs instead of five:** Overview, Users and Server setup.
- **Overview** has one status card (what NextSync is doing and how far it is), with every action
  in one **Actions** menu: Fingerprint now, Retry unreadable files and Check everything. Next to
  it are Recommendations and a small Library card.
- Everything technical (cron, the background job, run history, recently fingerprinted, most
  duplicated and unreadable files) is under **Diagnostics**, closed until you open it.
- The Library tab's map, years chart and top places are gone: users see those in the web app.
  The town list moved to Server setup → **Map and places**.
- "Hash" is now "Fingerprint" everywhere on the page.

**New checks on Server setup**
- **Library load time**, **File locking**, **APCu memory** and **Thumbnails ready ahead of time**.
- **Uploads:** whether PHP accepts the phones' 10 MB upload pieces, and whether there's enough
  time to join your largest video.
- **Storage:** free space on the data folder, with users' files, video copies and thumbnails.
- The checks only read settings and count; nothing is changed. **Check again** refreshes them.

**Other**
- Needs PHP 8.2 or newer (PHP 8.1 is end of life; Nextcloud 34 already needs 8.2).
- Code checked against Nextcloud 34's and 35's API, and tidied: two unused services are no
  longer loaded.
- Every change is now tested on a real Nextcloud 34 and 35 before release.

## 1.22.3-beta.2 - 2026-12-23
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- Code checked with PHPStan against Nextcloud 34's and 35's API; nothing changes in how the app works.
- Tidied what it found: two unused services no longer loaded, simpler code for counting places,
  countries and map clusters, and comments that now match what functions return.

## 1.22.3-beta.1 - 2026-12-23
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

**Admin page, cleaned up**
- **Three tabs instead of five:** Overview, Users and Server setup.
- **Overview** has one status card (what NextSync is doing and how far it is), with every action
  in one **Actions** menu: Fingerprint now, Retry unreadable files (with how many) and Check
  everything. Next to it are Recommendations and a small Library card.
- Everything technical (cron, the background job, rates, the phone change log, run history,
  recently fingerprinted, most duplicated and unreadable files) is under **Diagnostics**, closed
  until you open it.
- The Library tab's map, years chart and top places are gone: users see those in the web app.
- The town list moved to Server setup → **Map and places**.
- "Hash" is now "Fingerprint" everywhere on the page.

**New checks on Server setup**
- **Library load time**, **File locking**, **APCu memory**, **Thumbnails ready ahead of time**
  (on Nextcloud versions that keep a preview table).
- **Uploads:** whether PHP accepts the phones' 10 MB upload pieces, and whether there's enough
  time to join your largest video.
- **Storage:** free space on the data folder, with users' files, video copies and thumbnails.
- The checks only read settings and count; nothing is changed. They're kept for 10 minutes;
  **Check again** works them out again.

## 1.22.2 - 2026-12-22
Back up first; Nextcloud can't go back to an older version. Covers 1.22.2-beta.1 to 1.22.2-beta.11.

**New**
- **Timeline folders.** Choose which folders the timeline shows (button at the top of the
  timeline): pick folders to show, or keep All my files, and folders to leave out, such as
  Screenshots. Memories, places, the map, Videos and search follow it; Favorites, albums, people
  and Folders still show everything. Each person has their own setting, and the first time
  someone opens NextSync it asks. Folders can also be hidden or shown straight from Folders.
- **Day or Month.** A switch on the filter bar groups photos by day (as before) or by month.
- **See who an album is shared with.** Profile pictures of the owner and everyone it's shared
  with sit under the album's title and on album cards, with a share button for your own albums.
- **Sort and group albums** by newest or oldest photos, title or number of items, and by year.
- **Albums open instantly in the phone apps**: albums carry a `version`, and phones can read the
  photos of many albums at once (`GET /api/v1/albums/items`, capability `album-items: 1`).

**Better**
- **Deleting shows progress** ("Deleting 4 of 10…") and finishes faster.
- **Duplicates fills the page** in an even grid, and deleted copies disappear right away without
  reloading the page.

**Fixed**
- Profile pictures in the album Share window show the whole picture.
- The highlighted button in dialogs no longer looks faded when it has focus.

## 1.22.2-beta.11 - 2026-12-22
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Day or Month.** The Year choice is gone from the grouping switch for now; anyone who had
  picked Year goes back to Day.

## 1.22.2-beta.10 - 2026-12-22
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Day, Month or Year.** A switch on the right of the filter bar groups the photos by day (as
  before: month titles with each day under them), by month (one group per month, smaller
  photos) or by year (one group per year, small photos to skim years quickly). It stays on the
  same photos when you switch, is remembered in your browser, and works in the timeline,
  Favorites, Videos, albums, places and the other photo views.

## 1.22.2-beta.9 - 2026-12-22
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Deleting shows what's happening.** A message at the bottom says "Deleting 4 of 10…" with a
  progress bar, then "10 items moved to Recently deleted". Deletes run four at a time, so big
  selections finish faster.
- **Duplicates updates in place.** The Delete button says "Deleting…", each copy fades out as
  soon as it's gone, a group disappears once only one copy is left, and the total at the top
  updates. No more waiting for the whole page to reload.

## 1.22.2-beta.8 - 2026-12-22
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Duplicates lines up.** Groups are now in an even grid: equal columns across the page, every
  row starting at the same edge, panels in a row the same height, and every photo the same size
  (copies two to a row inside a group).

## 1.22.2-beta.7 - 2026-12-22
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Duplicates fills the page.** Groups now sit side by side across the whole width (each in its
  own light panel, as wide as its copies, up to four a row) instead of one long column with
  empty space on the right. On phones they still stack.

## 1.22.2-beta.6 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Albums open instantly in the phone apps.** Each album in the albums list now has a `version`
  that changes when photos are added or removed, and `GET /api/v1/albums/items?ids=p12,p13` returns
  the photo ids of up to 50 albums at once. Phones keep the lists and re-read only albums that
  changed. Capability `album-items: 1`.

## 1.22.2-beta.5 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Profile pictures in the album Share window look right again.** Since beta.4 they showed a
  zoomed-in corner of the picture; they're now the whole picture, round, like under the title.

## 1.22.2-beta.4 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **See who an album is shared with.** Under an album's title, the "Shared with …" line is now
  profile pictures: the owner first, then everyone it's shared with (groups show a group icon;
  more than six show "+N"), a link icon when it has a public link, and for your own albums a
  share button that opens sharing. Album cards in Albums show the same small pictures. People
  an album is shared with see who else has it too.

## 1.22.2-beta.3 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Choose your timeline on first visit.** The first time someone opens NextSync, it asks whether
  the timeline should show all their files or only folders they choose (**Choose folders** opens
  Timeline folders). Asked once per person; people who already use NextSync see it once after
  this update. Closing it keeps all files.
- The highlighted button in dialogs no longer looks faded when it has focus.

## 1.22.2-beta.2 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Timeline folders.** Choose which folders the timeline shows: **Timeline folders** at the top
  of the timeline. Pick one or more folders to show (or keep **All my files**), and folders to
  leave out, such as Screenshots. Memories, places, the map, Videos and search follow the same
  choice; Favorites, albums, people, Things and Folders still show everything. Each person has
  their own setting, and your files aren't changed.
- **Hide a folder from the timeline** straight from Folders: open the folder and choose **Hide
  from timeline** (or **Show in timeline** to bring it back, **Add to timeline** for a folder
  outside your chosen ones).

## 1.22.2-beta.1 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Sort and group albums.** Albums has two new menus: sort by newest photos, oldest photos, title
  or number of items, and group by year (or no grouping). Your choice is remembered in this
  browser.

## 1.22.1 - 2026-12-21
Back up first; Nextcloud can't go back to an older version. Covers 1.21.1-beta.1 to 1.22.1-beta.1.

**New**
- **Smart albums** (first released in 1.22.0). Albums → New album → Smart album: pick countries
  or towns, name it, and it fills itself with every photo taken there; new uploads are added every
  15 minutes. It's a normal album, so it shows in the Photos app and the phone apps.
- **Change place uses a real map**: zoom to the street, click or drag the pin. With Outline only,
  no map server is used.
- **Find a town or a street address in Change place.** Town search uses the list on your server;
  address search asks OpenStreetMap only when you press search, and can be switched off in
  Administration settings → NextSync → Map.

**Fixed**
- Change place search answers right away instead of taking 10 seconds or more the first time.
- Recently deleted: big deletes and restores report correctly (Live Photos no longer count as
  failed), show progress, and finish faster.

## 1.22.1-beta.1 - 2026-12-21
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Smart albums** (also released on their own as 1.22.0). In Albums, **New album → Smart
  album**: search for countries or towns, add them, name it, create. The album fills itself with
  every photo taken there, and new uploads are added automatically (every 15 minutes). A photo you
  take out stays out; delete the album to stop. It's a normal album, so it shows up in the Photos
  app, can be shared, and appears in the phone apps. Smart albums have a ✨ mark in the album list.
- Phones can make and list them too: `GET/POST/DELETE /api/v1/smart-albums` (capability
  `smart-albums: 1`).

## 1.22.0 - 2026-12-21

**New**
- **Smart albums.** In Albums, **New album → Smart album**: search for countries or towns, add
  them, name it, create. The album fills itself with every photo taken there, and new uploads are
  added automatically (every 15 minutes). A photo you take out stays out; delete the album to stop.
  It's a normal album, so it shows up in the Photos app, can be shared, and appears in the phone
  apps. Smart albums have a ✨ mark in the album list.
- Phones can make and list them too: `GET/POST/DELETE /api/v1/smart-albums` (capability
  `smart-albums: 1`).

## 1.21.1-beta.3 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Recently deleted: big deletes and restores report correctly.** Nextcloud deletes or restores a
  Live Photo's photo and video together, so the second file's request found nothing and was
  counted as failed, though it went. NextSync now checks the trash afterwards and only reports
  files that are really still there. It also shows progress ("Deleting 40 of 216…") and works
  four files at a time, so large selections finish faster.

## 1.21.1-beta.2 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Search in Change place answers right away.** The first search on a server took 10 seconds or
  more (preparing the town list), so nothing seemed to happen. It now takes under a second, and
  the list opens as soon as you type, with "Searching…" and the address search row. If town
  search fails, the list says so instead of staying closed.
- The prepared town list is kept in Nextcloud's own temp folder.

## 1.21.1-beta.1 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Change place uses a real map.** The Change place window now shows the same street map as the
  Map page (OpenStreetMap unless the admin picked their own map server in Administration settings →
  NextSync → Map): zoom in to the street, click to drop the pin, or drag the pin. With **Outline
  only** it keeps the built-in outline and no map server is used.
- **Find a town in Change place.** Type a town or city (accents don't matter) and pick it from the
  list; the pin moves there. Towns you already have photos in come first. The search uses the town
  list on your server, so what you type never leaves it.
- **Find a street address in Change place.** Type an address and choose "Search addresses" (or
  press Enter when no town matches); the pin goes to the street. This asks OpenStreetMap's address
  search (Nominatim), only when you press search, never while typing; it gets what you typed and
  your browser's address. It's on when the map is OpenStreetMap and can be switched off in
  Administration settings → NextSync → Map (**Address search**).
- The admin page and README now say what OpenStreetMap sees (the browser's address, the area shown
  and the server's name, never photos), that it's also used in Change place, and that its free
  server is meant for light use.

## 1.21.0 - 2026-12-18
Back up first; Nextcloud can't go back to an older version. Covers 1.20.1-beta.1 to 1.21.0-beta.5.

**New**
- **Recently deleted.** A page with the photos and videos in your Nextcloud trash, newest first,
  showing where each came from and when it was deleted. **Restore** them or **Delete forever**.
- **Zoom both ways.** Mouse wheel, click or double-click, pinch or double-tap, the **+** and **−**
  buttons, or the + − 0 keys. Drag to move around; on phones, swiping pans while zoomed in.
- **Hearts reach the phone apps sooner.** Adding or removing a heart (web, Files or a phone) sends
  that photo through the phone feed as a change, and feed items now carry `favorite`. Phone apps
  updated to read it show the change on their next refresh.

**Faster and lighter on the server**
- **The library is kept in its own table**, updated as files are uploaded, moved, deleted or
  changed. The timeline, places, map and filters read it instead of rebuilding each user's library
  after every change, so big libraries load as fast as small ones. Each user's table is built
  once, in a few seconds, when first needed; `occ nextsync:library [user…]` builds it straight away.
- **Big backups no longer flood the job list.** New uploads go into NextSync's own queue and one
  background job fingerprints them in batches, instead of one job per file.
- **People's pictures are kept in their own table** instead of in each user's settings.

**Fixes**
- **Videos start right away.** The original file plays first; the converted stream is only used
  when the browser can't play it.
- **A person's picture stays put** after merging people or Recognize regrouping them. The person
  you merge into keeps their picture.
- **The grid stays on the same photos** when you show or hide the side bar, resize the window, or
  delete, archive or change photos.

**For admins**
- **More goes into Nextcloud's log** (app "nextsync") as warnings: web app script errors (at most
  20 an hour per user), thumbnails that couldn't be made, dates or locations that couldn't be read,
  and server errors in the web app's requests.

## 1.21.0-beta.5 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Hearts reach the phone apps sooner.** Adding or removing a heart (in the web app, Files or a
  phone) now sends that photo through the phone feed as a change, and every photo in the feed
  says whether it's a favorite (`favorite`). Phone apps updated to read it show the change on
  their next refresh. A photo also hearted in the phone's own gallery keeps that heart; the app
  never changes the phone's own favorites.

## 1.21.0-beta.4 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **More goes into Nextcloud's log** (Administration settings → Logging, app "nextsync"), as
  warnings, so problems can be traced:
  - errors in the web app itself (script errors in the browser), with the page, version and
    browser; at most 20 an hour per user;
  - a thumbnail that couldn't be made, with the file and why (e.g. HEIC or video thumbnails the
    server can't make);
  - a photo or video whose date or location couldn't be read;
  - a change the phone apps should hear about that couldn't be recorded;
  - server errors in the web app's requests.
  Expected cases (a file that's gone, a wrong link) still aren't logged.

## 1.21.0-beta.3 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Recently deleted.** A page with the photos and videos in your Nextcloud trash, newest first,
  showing where each came from and when it was deleted. Select some (or all) to **Restore** them
  to their folder and the timeline, or **Delete forever** (asks first; can't be undone). Deleted
  folders stay in Files → Deleted files.

## 1.21.0-beta.2 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **The library table is now the only way the library is read.** The old rebuild-everything-in-
  memory way is gone. If a user's table ever needs building (a new user, or after a future update
  changes what it holds), it's built right then, once, in a few seconds; nothing waits for a
  background job any more. `occ nextsync:library` still rebuilds it on demand.

## 1.21.0-beta.1 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **The library is kept in its own table.** Every photo and video's date, folder, flags, location
  and place are stored once and kept up to date as files are uploaded, moved, deleted, changed or
  fingerprinted. Opening the timeline, places, the map or a filter reads that table instead of
  rebuilding each user's whole library after every change, so big libraries load as fast as small
  ones and a phone backing up no longer causes rebuilds.
- Each user's table is built once by a background job after you upgrade; until then everything
  works the old way (from beta.2: built when first needed). `occ nextsync:library [user…]` builds it straight away. The admin page shows
  how many users are ready.
- Nothing changes in what you see, in the API or in the phone apps.

## 1.20.1-beta.5 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Lighter on the server during big backups.** New uploads used to add one background job each
  to Nextcloud's job list (5,000 photos = 5,000 jobs). They now go into NextSync's own queue,
  and one job fingerprints them in batches. Jobs already waiting from before still run.
- **People's pictures are kept in their own table** instead of a long list in each user's
  settings, which Nextcloud loads on many requests. Existing picks move over when you upgrade.
  Removed with the user's other NextSync data when a user is deleted.

## 1.20.1-beta.4 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Deleting no longer jumps to the end.** After you delete, archive or change photos, the grid
  stays on the same day and photo instead of jumping to the bottom (a bug from beta.3).

## 1.20.1-beta.3 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **The photos stay put when you shrink or show the side bar** (or resize the window). The grid
  changes its number of columns, and it used to keep the same scroll position, so you jumped to
  other photos. It now keeps the photo at the top of the screen where it was.

## 1.20.1-beta.2 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **A person's picture stays put.** The face you pick for someone is now remembered by the face
  itself, not by the person, so it survives merging and Recognize regrouping people. When you merge
  people, the person you merge into keeps their picture; if you hadn't picked one for them, they
  take the picked face of the person merged in. People you never picked a face for keep the face
  they were first shown with, instead of switching whenever a bigger face is found. The same
  pictures show on the web and in the phone apps.

## 1.20.1-beta.1 - 2026-12-18
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Zooming photos works both ways.** Zoom with the mouse wheel, a click or double-click, pinching
  or double-tapping on a phone, the new **+** and **−** buttons in the viewer, or the + − 0 keys.
  Drag to move around a zoomed photo. On phones, swiping moves around the photo while zoomed in
  instead of jumping to the next one.
- **Videos start right away.** The viewer plays the original file straight away, like Files and
  the Photos app. The converted stream is only used when the browser can't play the original
  (for example HEVC video in some browsers).

## 1.20.0 - 2026-12-14
Back up first; Nextcloud can't go back to an older version.

- **Places by country.** Places starts with your countries, then towns and cities showing their
  country; a country opens its towns and photos. Country names are in your own language, and
  search finds countries. Towns with the same name in different countries are kept apart.
- **Favorites.** A heart in the viewer (or F) and in the selection bar, and a Favorites page.
  These are Nextcloud's own stars, the same as in Files and the phone apps.
- **Duplicates.** Exact copies of the same photo or video, grouped with the oldest first, so you
  can delete the extra copies.
- **Country in the phone feed.** Each photo's place now comes with its country, so the phone apps
  can group places by country.
- **Less work for the database.** Finding photos uses Nextcloud's file-type index instead of
  reading every file; search does too. A user's timeline is only rebuilt when their own files
  change, not when anyone uploads.
- **Sharper, bigger app icon.** Plain shapes that fill their box like Nextcloud's own icons, crisp
  at any size and the same size as the other apps in the app menu.

## 1.20.0-beta.3 - 2026-12-13
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Places by country.** The Places page starts with your countries (cover photo, how many towns
  and photos), then towns and cities, each showing its country. A country opens its towns and all
  its photos. Towns with the same name in different countries are no longer merged. Country names
  are in your own language. Search finds countries too ("Albania", "United States").
- **Favorites.** A heart in the photo viewer (or press F) and **Favorite** in the selection bar,
  and a **Favorites** page. These are Nextcloud's own stars, so they're the same in Files and in
  the phone apps.
- **Duplicates.** A page listing photos and videos that are exact copies of each other, oldest copy
  first, with how much space the extra copies take. **Select extra copies** picks all but the
  oldest in each group; delete them to the Nextcloud trash.
- Deleting from the web app unstars files first: on Nextcloud 35 a starred file in the trash
  breaks favorites lists in Files and the phone apps.
- **Search reads less.** Matching by file or folder name now only looks at photos and videos, using
  the same file-type index as the timeline, instead of every file the user has. Same results.

## 1.20.0-beta.2 - 2026-12-13
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Countries for places.** Photos with a location now also carry their country (two-letter code,
  e.g. `US`, from the same offline place list), in the phone feed and the library API, so the
  apps can group places by country.
- Phones re-read their photo list once after this update, to pick up the countries.

## 1.20.0-beta.1 - 2026-12-13
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Less work for the database.** Finding a user's photos and videos now uses Nextcloud's own
  file-type index, so the database reads only photos and videos instead of every file the user
  has. This speeds up building the timeline, the phone feed, hashing, Live Photo matching and
  the other background jobs.
- **A user's timeline is rebuilt only when their own files change.** Before, any user's upload
  made every user's saved timeline, places and map rebuild on their next visit.
- Nothing changes in what you see, and no database changes are needed.

## 1.19.0-beta.14 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- New screenshots of the web app and admin page, and the README, app description and API notes
  brought up to date with everything in the betas so far. No change to how the app works.

## 1.19.0-beta.13 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- App icon: the petals are now separated by thin gaps where they overlap, like the colour logo.
  Nextcloud's app menu draws icons in one colour, so the grey shades alone didn't show there.

## 1.19.0-beta.12 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- The app icon in Nextcloud's top bar and app menu now looks like the colour logo: six overlapping
  petals, each its own shade, so you can see where they cross.

## 1.19.0-beta.11 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Memories** above the timeline, the same as the phone apps: **On this day** (today's date exactly
  one year ago) and one card for this month in each of the last 3 years ("December 2025 · 1 year ago").
  A card opens its photos as a grid; a memory with no photos isn't shown.

## 1.19.0-beta.10 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- Fixed the map opening blank (no pins, no count) and showing "null" on the **Show photos** button.
- The year bar on the right no longer shows over the map while the photo list is hidden.
- Zoom buttons moved to the bottom right, clear of the menu button on phones.

## 1.19.0-beta.9 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **The map fills the page.** The photo list beside it is hidden by default; the **Show photos**
  button on the map (with how many photos are in view) opens it, and **Hide photos** closes it.
  The browser remembers the choice. Clicking a pin up close still opens the photo, and you can
  swipe through the photos in view, with or without the list.

## 1.19.0-beta.8 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Merge people.** On People, **Merge people** lets you pick everyone who is the same person
  and choose who to keep; on a person's page, **Merge with…** adds others to them. Their faces
  move to the person you keep and the empty people are removed, in Recognize itself, so the
  Photos app shows the same. A person without a name takes the merged person's name.
- **Choose a person's face photo:** click their picture (or **Change face photo**) and pick any
  of their faces. NextSync remembers the choice for you.
- **Not this person:** select photos on a person's page to take that person's face out of them
  (Recognize may group the face again later).
- Two people can't have the same name (as in Recognize); NextSync suggests merging instead.

## 1.19.0-beta.7 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Dark map with a dark theme.** When Nextcloud is dark (including "follow system" on a dark
  device), the map pictures are darkened in the browser; with a light theme they stay as they
  are. Photo pins keep their colours. It switches straight away when the theme changes. Nothing
  extra is downloaded: map servers only offer light pictures.
- **Shrink the side bar to icons:** the arrow next to the logo hides the names and leaves the
  logo and icons; hovering an icon (or moving to it with the keyboard) shows its name. The search
  icon opens the bar again with the cursor in the search box. The choice is remembered in the
  browser. Phones keep the slide-out menu.

## 1.19.0-beta.6 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Map pictures from OpenStreetMap were blocked** ("App is not following the tile usage policy").
  OpenStreetMap needs to know which site is asking, and the map sent nothing (Nextcloud's
  default). It now sends this server's address, without the page path.

## 1.19.0-beta.5 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **New map:** a street map on the left, and on the right the photos in the area you're looking
  at, by date, updating as you pan and zoom.
  - Photos are grouped into pins with a thumbnail and a count; the groups get smaller as you
    zoom in.
  - Clicking a group zooms in; at street level, clicking opens the photo.
  - The map opens where your newest photo was taken, and remembers its position in the address.
- **Map pictures** (streets, parks, place names) come from OpenStreetMap by default: each
  browser loads them from openstreetmap.org, which sees its address and the area shown, never
  the photos. On the admin page (**Server setup → Map**) you can use your own tile server
  instead, or **Outline only**, so nothing is loaded from elsewhere.
- API: `map/clusters?bounds=&zoom=`, `map/start`, and the `bounds:` view (docs/API.md).
- Leaflet 1.9.4 (BSD-2-Clause) included for the map.

## 1.19.0-beta.4 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Admin page rebuilt around tabs:** Overview, Indexing, Library, Users and Server setup.
  Details are on their own tab instead of one long page.
  - **Overview:** what's running now, how far indexing is (fingerprinted, date and place read,
    with a place), the totals, and up to 5 **recommendations** that link to Server setup.
  - **Indexing:** activity, run history, recent files, duplicates, unreadable files, and the
    maintenance buttons.
  - **Library:** where and when, and the place list.
  - **Server setup:** checks grouped as Speed, Thumbnails, Video playback and Apps, each with
    what to do and a command to copy. A badge on the tab shows how many need attention.
- **New checks:**
  - Speed: HTTPS, HTTP/2 (thumbnails load in parallel), the database (SQLite, MySQL/MariaDB
    buffer size), PHP-FPM hitting its process limit, OPcache, and the PHP memory limit.
  - Thumbnails: preview memory, the largest preview size, and Imagick in the web server's PHP.
  - Apps: Photos and Preview Generator.
- **Real thumbnail test:** a HEIC photo and a video from the library are turned into thumbnails
  through Nextcloud's own preview code, in the web server's PHP. This shows problems the command
  line can't, such as a PHP-FPM that can't read HEIC. **Check again** reruns it.

## 1.19.0-beta.3 - 2026-12-12
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Albums are the Photos app's albums.** NextSync shows the same albums as Nextcloud's Photos
  app: yours and those shared with you (directly or through a group). Creating, renaming,
  deleting, adding and removing photos, sharing with people or groups and public links all go
  through the Photos app's own album API, so both apps always show the same thing. People an
  album is shared with can add their own photos, as in Photos.
  - Albums made in NextSync's earlier betas move into the Photos app on upgrade, with their
    photos, shares and public link (the same link keeps working, in both apps).
  - Without the Photos app, NextSync keeps its own albums as before.
- **Timeline** is now at the top of the side bar, followed by the new **Places**: every town and
  city your photos were taken in, with a cover and count; click one to see its photos (and
  **On the map**).
- **Search** at the top of the side bar: suggestions as you type (places, people, things,
  albums), and Enter shows every photo whose file or folder name, place, person, tag or album
  matches.
- **Filters** on the Timeline, Places, Videos, Archive and search: All, Photos, Videos, Live
  Photos, With a place, No place, Changed, and a year menu.
- **A fresher look:** brand and search in the side bar, sticky filter bar, larger titles,
  rounded tiles and cards, places with their name on the picture.

## 1.19.0-beta.2 - 2026-12-11
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **Admin page: new "Web app and server" section.** Checks what the web app needs on this
  server, each with what to do when it's missing:
  - video conversion: ffmpeg found, its version, how many converted copies are stored
  - thumbnails for photos, iPhone HEIC photos and videos
  - the memory cache, Recognize (faces and objects on, people found) and PHP
- **Video conversion settings on the admin page:** turn it on or off, set the space for converted
  copies, set ffmpeg's path (or leave it to be found automatically), and delete the stored copies.
- **Web app use** on the admin page: albums, photos in albums, shared albums, public links, and
  corrected and archived photos.
- ffmpeg is now only looked for in the usual places and in `nextsync.ffmpeg`.
- README: how to use the web app, what it needs, and installing betas.

## 1.19.0-beta.1 - 2026-12-11
Beta: for testing. Back up first; Nextcloud can't go back to an older version.

- **A NextSync web app** in Nextcloud's top bar, for every user. Everything the app did before
  stays as it was.
  - **Photos:** all your photos and videos by date taken, newest first, grouped by day and month,
    with a year bar down the right edge to jump anywhere. Live Photos show as one item. Also
    **Videos** and **Archive** views.
  - **Viewer:** full screen, arrow keys or swipe, click to see full size, details (date, place,
    size, folder, people), Live Photo playback, download.
  - **Select** photos (shift-click for a range, or a whole day) to add them to an album, change
    their date or place, archive, download or delete them.
  - **Albums:** create, rename, choose the cover, add and remove photos. **Share** an album with
    people on your Nextcloud (they can look and download) or with a **public link** (no sign-in;
    the page doesn't show where photos were taken).
  - **Map:** where your photos were taken, grouped by area; click to zoom in or see the photos.
    Drawn from the outlines that ship with the app, so no map service is used.
  - **People and Things:** faces and tags from Nextcloud's Recognize app, if it's installed. Name
    the people you know.
  - **Folders:** browse photos the way they're stored.
  - **Change date and place:** set a date, shift by days, hours and minutes (camera clock off),
    set a place by clicking a map or typing coordinates, or remove it; undo back to the file's
    own values. NextSync keeps these corrections itself; files aren't rewritten.
  - **Archive:** keeps photos out of the timeline without deleting them.
  - Only each user's own folder, as before: no external storage, group folders or shares.
- **Smooth video playback is back** (removed in 1.18.0): videos play as a smaller stream
  (H.264, up to 1080p) in the web app and the phone apps. Needs ffmpeg on the server; turn it off
  with `occ config:app:set nextsync video_transcode --value=no`, size budget
  `occ config:app:set nextsync video_cache_gb --value=20`.
- **Phone apps:** the media feed now sends corrected dates and places, and a new `archived` field.
  New capabilities `library` and `albums`; new endpoints in docs/API.md (Library, Albums).
- Video thumbnails come from Nextcloud's previews: turn on its movie previews
  (`OC\Preview\Movie` in `enabledPreviewProviders`) to see them.
- New tables `nextsync_edits`, `nextsync_albums`, `nextsync_album_files`, `nextsync_album_shares`.
  Albums and edits of deleted files are cleaned up daily; a deleted user's albums go with them.

## 1.18.0 - 2026-12-11
- **Video conversion removed.** The smaller video streams added in 1.17.0 are gone: phones play
  the original videos, as before 1.17.0. The `video-transcode` capability and the video stream
  addresses are removed.
- The update cleans up after it: it deletes the converted video copies in the app's data folder,
  the daily video cache job and the `video_transcode` / `video_cache_gb` settings.

## 1.17.1 - 2026-12-11
- Wording: the App Store description, README and code no longer compare NextSync to other apps.

## 1.17.0 - 2026-12-11
- **Smooth video playback on the phones:** when a phone plays a video, the server
  turns it into a smaller HLS stream (H.264, at most 1080p, about 5 Mbit/s) with ffmpeg. Playback
  starts once the first few seconds are ready, instead of stuttering through the full-size
  original on slower connections.
  - Needs **ffmpeg** on the server (found in the usual places, or set
    `occ config:system:set nextsync.ffmpeg --value=/path/to/ffmpeg`). Without it, phones play the
    original as before.
  - At most 2 videos are converted at once, at low priority. Copies are reused and kept within
    20 GB by default (`occ config:app:set nextsync video_cache_gb --value=40`), oldest-watched
    removed first, by a daily job.
  - Turn it off with `occ config:app:set nextsync video_transcode --value=no`.
  - New capability `video-transcode`; new endpoints `/index.php/apps/nextsync/video/{fileId}/index.m3u8`
    and its segments. Only the signed-in user's own videos.

## 1.16.0 - 2026-12-08
- **Now needs Nextcloud 34 or 35.** Servers on older versions keep the version they have.
- The admin page's user section is now a compact **Users** list for servers with many accounts:
  - search by name, user id, email, group, role or organisation
  - filter chips with counts: Needs attention (phone waiting, unreadable files, almost out of
    space, or disabled with photos), Ready, Indexing, Phone waiting, Never signed in, Disabled
  - sort by user, backup readiness, photos, storage or last login; 25 per page
  - a side panel with the selected user's profile, groups and statistics, including unreadable
    files
  - **Export CSV** of the list as filtered and sorted
- The user list loads separately from the status and is cached for a minute, so the page stays
  fast with thousands of accounts. It refreshes every minute and after "Hash now".

## 1.15.3 - 2026-12-08
- New icon: the NextSync flower from the phone apps. Full colour next to the heading on the admin
  page; a single-colour outline in the settings sidebar and on the Apps page, where Nextcloud
  recolours it to match the theme. (The light and dark icons were also the wrong way round.)
- The admin page heading now says **NextSync**.

## 1.15.2 - 2026-12-08
- App Store: three smaller screenshots (overview, where and when, per user) with thumbnails, in
  place of one very large full-page screenshot.

## 1.15.1 - 2026-12-08
- Renamed to **NextSync** (was "NextSync Hashes") in the App Store, the Apps page and the docs.
  The app id stays `nextsync`, so existing installs update as usual.

## 1.15.0 - 2026-12-08
- Live Photos show as one item in Nextcloud Files and Photos on the web: the server now tags each
  pair (a photo and a video with the same name in the same folder, `IMG_1234.HEIC` +
  `IMG_1234.MOV` or `IMG_1234_HEVC.MOV`) with Nextcloud's own `files-live-photo` metadata, the
  same tag Nextcloud's phone apps write. New uploads are tagged right after they're fingerprinted;
  pairs already on the server are tagged by a one-time background pass (or right away with
  `occ nextsync:delta`). Only users' own photos and videos; a file that already has a tag is left
  alone.
- New capability `live-photo-tagging`: the NextSync phone apps skip their own Live Photo tagging
  when the server does it.

## 1.14.0 - 2026-12-07
- Per user on the admin page is now a card for each account, with the details from Nextcloud's
  Users page and profile: profile picture, display name, user id, email, role and organisation,
  groups, storage used and quota, and last login (plus the user backend when it isn't the local
  database). Each card also shows backup readiness, photos, videos, media size, duplicates, and
  how many have a location and a date taken. Disabled accounts are dimmed.
- Works on narrow screens: cards stack in one column.

## 1.13.3 - 2026-12-03
- Ready for the Nextcloud App Store: licence `AGPL-3.0-or-later` with a `LICENSE` file, new
  store description and summary, website, bug tracker and repository links, and a screenshot.
  `info.xml` validates against the store's schema.
- `scripts/build-zip.sh` also builds `nextsync-<version>.tar.gz`, the store's release archive.

## 1.13.2 - 2026-12-01
- `occ nextsync:full` (all users, no `--limit`) now drives the admin page's "Check everything":
  it continues a check already in progress from where it is, or starts one, saves its place as it
  goes, and marks it finished at the end. Before, the occ run did the same work but the page kept
  showing the check where it was. `--user` runs don't touch the page's check.

## 1.13.1 - 2026-12-01
- Fixed: Nextcloud logged "Value type is set to zero (0) in database" for `activity_now` when cron
  and an upload were hashing at the same time. The "running now" status is now blanked at the end
  of a run instead of deleted, so the row is never deleted and re-created under another writer.
  Harmless before (nothing was lost); now it's quiet.

## 1.13.0 - 2026-11-27
- Media feed items have `blurhash`: Nextcloud's own value (files metadata key `blurhash`, read
  through `IFilesMetadataManager`), never computed by NextSync. `null` for videos and for images
  Nextcloud hasn't made one for yet.
- When Nextcloud makes or changes a photo's blurhash, the item goes through the feed again
  (listener on Nextcloud's metadata events, after Nextcloud's own blurhash step).
- One-time pass after the upgrade: existing images that already have a blurhash come through the
  feed as changes. Runs in the background job (30 s per run) or all at once with
  `occ nextsync:delta`.
- Photos uploaded before Nextcloud 28 have no blurhash until Nextcloud makes one:
  `occ files:scan --all --generate-metadata`.

## 1.12.0 - 2026-11-26
Backup requires the server app, part 1 (server). See `claude/backup-requires-server-app.md`.
- New `GET /api/v1/index`: the signed-in user's fingerprinting progress
  (`total`, `hashed`, `pending`, `failed`, `complete`, `updated`), counting the same files the
  check can return. Failed files don't block `complete`. Cached up to 60 s.
- Capability: `"index": 1` in the `nextsync` block.
- A user whose phone asks for index progress while files are pending goes to the front of the hash
  queue (background job and "Hash now"), oldest waiting first; they leave the line when done.
- Admin page: per-user **Indexed for backup** progress, files left, and "phone waiting, going first".

## 1.11.3 - 2026-11-26
- Per user table lists every Nextcloud account, enabled or disabled, including users with no
  photos or videos yet (new accounts, or after their files were moved to someone else). A new
  Status column shows Enabled, Disabled, or Deleted (hashes left from an account that no longer
  exists). Display names are shown next to user ids.

## 1.11.2 - 2026-11-26
- Fixed: files moved to another user with the same file id (`occ files:transfer-ownership`, or a
  move that Nextcloud keeps the id for) stayed filed under the old owner. Delta now finds them,
  files them under the new owner, sends a delete to the old owner's phones and an add to the new
  owner's. Delta reports these as "moved".

## 1.11.1 - 2026-11-25
- Fixed: "Update place list" did nothing when clicked. The button shared its id with the
  Top places list, so the click was wired to the list instead.
- While it runs, the button shows "Updating… N s" and a status line under the buttons says what is
  happening; when it finishes, the line turns green (or red, with the reason) and a Nextcloud
  notification pops up. If it fails, the current list stays in use.
- The download gives up after 20 seconds if the server cannot connect, instead of hanging.

## 1.11.0 - 2026-11-25
- **Update place list** button on the admin page (Maintenance). It downloads the latest public
  GeoNames town list (cities.json, about 17 MB) and rebuilds the offline place list on the server.
  That download is the only network request the app makes, and nothing is sent: place lookups stay
  on the server.
- The updated list is kept in the app's folder in Nextcloud's data directory
  (`appdata_<instanceid>/nextsync/places`), so it survives app upgrades. The newer of that list and
  the one shipped with the app is used. The page shows the list's size and date.
- After an update, place counts on the admin page are recounted. Phones get new place names for
  files as they change; existing names are not re-sent.

## 1.10.1 - 2026-11-25
- Fixed: the admin page's progress bar counted files waiting for a location/size read twice
  (once as hashed, once as waiting), so after upgrading to 1.10.0 it showed about twice the real
  number of files. It now counts each file once: "X% up to date, N of TOTAL waiting".

## 1.10.0 - 2026-11-25
- **NextSync reads everything itself.** It no longer uses the Photos app's data: location, date
  taken, size, place name and Live Photo pairing all come from NextSync's own reading of the files,
  so the results are the same whether or not the Photos app is installed or has finished its pass.
  - **Width and height** of photos (JPEG, PNG, GIF, WebP, TIFF, HEIC/AVIF) and videos, as shown:
    portrait photos and videos are reported portrait.
  - **Place names**: the nearest town or city within 50 km, found offline in a built-in list of
    every place with more than 1,000 people (GeoNames, CC BY 4.0).
  - **Live Photo pairs**: a photo and a video in the same folder with the same base name
    (`IMG_1234.HEIC` + `IMG_1234.MOV`, also `IMG_1234_HEVC.MOV`). When one half is added, moved or
    deleted, the other half also comes through as a change.
- After upgrading, every photo and video is read once more to get its size (only the start of a
  photo, or a video's metadata box). Photos usually need only the first 256 KB.
- Admin page and `occ nextsync:status`: "With a location" / "No location" and "With a date taken" /
  "File time only", without the Nextcloud/NextSync split. Credit line for GeoNames.

## 1.9.0 - 2026-11-25
- **Videos get their location and date taken.** NextSync reads the metadata phones store in MP4
  and QuickTime videos (.mov, .mp4, .m4v, .3gp):
  - iPhone: `com.apple.quicktime.location.ISO6709` and `creationdate` (with time zone);
  - Android and older iPhones: `©xyz`;
  - other cameras and apps: 3GPP `loci`;
  - date fallback: the video's recorded creation time.
  Only the video's metadata box is read, not the video itself, whether it sits at the start or
  the end of the file.
- After upgrading, every already-hashed video is read once in the background (or with
  `occ nextsync:delta`). Each video found with a location or date reaches phones as a change.
- "No location" reasons: videos waiting to be read count as "not read yet"; "Videos with no GPS
  recorded" now means videos that were read and really have none.
- The legend says "Read by NextSync" (photos and videos) instead of "From EXIF (NextSync)".

## 1.8.7 - 2026-11-24
- "No location" is explained. Each file without a location is counted under one reason:
  - videos (GPS isn't read from video files);
  - photos whose EXIF hasn't been read yet;
  - photos taken with location off (camera date, no GPS);
  - images with no camera data at all (screenshots, saved or edited images).
- `occ nextsync:status --location` shows these reasons, the file types, and a random sample with an
  `exiftool` command for each file so it can be checked by hand.
- Admin page: "Why some have no location" under the Location bar.

## 1.8.6 - 2026-11-24
- Fixed: the admin page failed to load in 1.8.5 (an apostrophe broke a text string in the
  page template).
- The build script checks every PHP file (templates included) and the admin page script for
  syntax errors, and refuses to build if any fails.

## 1.8.5 - 2026-11-24
- Only users' own folders are handled: photos and videos in each user's home storage (their
  `files/`). External storage, group folders and other shared storage are left out of hashing,
  EXIF reading, statistics, the media feed and the duplicate check.
- A file shared with someone is handled once, as its owner's file, including when the other
  person uploads into the shared folder.
- On upgrade, stored hashes of files outside users' own folders are removed.

## 1.8.4 - 2026-11-24
- Files that couldn't be hashed now say where they are and why:
  - the user and path in their files (or the storage, for files with no owner);
  - the full path on the server's disk;
  - the reason: the read error message, or "not reachable" when no user can open the file.
- `occ nextsync:status --failed` lists them.
- Admin page: the "Could not read" number opens the list, which shows the same details.
- The count only includes files that still exist, and no longer includes non-photo files that
  were skipped (previews and similar).
- Failures recorded by earlier versions had no reason. They're cleared on upgrade and tried again.

## 1.8.3 - 2026-11-24
- Removed `occ nextsync:hash`; use `occ nextsync:delta` or `occ nextsync:full`.

## 1.8.2 - 2026-11-24
- Simpler commands: `occ nextsync:delta` (new and changed files) and `occ nextsync:full` (re-read
  and verify everything). `nextsync:incremental` and the `--reset` option are removed: `delta`
  covers incremental, and `full` corrects wrong hashes without wiping them, so phones keep matching
  and only get changes for files that actually changed.
- Admin page: "Rehash everything" is now **Check everything**. It runs a full check in batches with
  progress in the status bar, can be stopped, and continues with the background job if you leave
  the page. Stored hashes stay in use the whole time.
- `occ nextsync:status` shows a running or last full check.

## 1.8.1 - 2026-11-24
- Shortcut commands: `occ nextsync:delta`, `occ nextsync:incremental` and `occ nextsync:full`
  (same as `nextsync:hash --mode=...`). All take `--user`, `--dry-run` and `--limit`.

## 1.8.0 - 2026-11-24
- `occ nextsync:hash --mode=...`:
  - `delta` (default, same as the background job): new files, files changed since they were
    hashed, unconfirmed upload fingerprints and images whose EXIF hasn't been read; also removes
    hashes of deleted files.
  - `incremental`: only files that have never been hashed. The quickest.
  - `full`: re-reads every photo and video and corrects anything that differs. Stored hashes are
    kept while it runs, so phones only get changes for files that actually changed. The summary
    shows how many hashes were corrected.
- `--user=<uid>` limits a run to one user's own files; `--dry-run` shows how many files each mode
  would process.
- Runs show the file count, time and speed; the run history names the mode.

## 1.7.0 - 2026-11-24
- Admin page redesigned: status strip, one row of library figures, and a new "Where and when"
  section, plus per-user, activity and maintenance sections.
- Location statistics:
  - a map of where photos were taken, with "Your photos" (zoomed) and "Whole world" views;
  - how many photos have a location and a date taken, and whether each came from Nextcloud or
    from NextSync's EXIF read;
  - top places and photos by year;
  - location and date coverage per user.
  Computed in one pass and cached for 10 minutes; "Refresh" recomputes.
- `occ nextsync:status` prints a location summary line.
- Map outlines: Natural Earth 1:110m land (public domain).

## 1.6.0 - 2026-11-24
- While hashing, images' EXIF GPS position and date taken are read and stored with the hash.
  JPEG and TIFF are read directly; HEIC/HEIF, PNG, WebP and other containers by finding their
  embedded EXIF block. The date uses the EXIF time-zone offset when present, else UTC.
- Media feed: `lat`/`lon` and `taken` fall back to these values when Nextcloud's `photos-gps` /
  `photos-original_date_time` is missing. Also used when `photos-original_date_time` equals the
  file's mtime, which is what the Photos app stores when it couldn't read a date (e.g. HEIC).
- A change-log entry is written when EXIF GPS or date is first found for a file, so phones get it
  with the next feed refresh.
- After upgrading, images that were already hashed get a one-time EXIF read by the background job
  (only the start of each file is read; hashes are not recomputed). `occ nextsync:status` shows how
  many are waiting.

## 1.5.0 - 2026-11-24
- **Media feed** (`GET /ocs/v2.php/apps/nextsync/api/v1/media`): one paged, per-user feed of a
  user's photos and videos under a root folder. The first sync is a snapshot (ordered by fileId);
  after that, a cursor returns only what changed. Each item has the path, size, mtime, etag, mime,
  sha1, and Nextcloud's metadata: date taken, GPS, place, width/height, and Live Photo partner.
  Implements sections 1 and 2 of the "NextSync media feed - API contract (v1)".
- Capability: `nextsync.feed = {version: 1, page-max: 5000, retention-days: 30}`.
- New change log fed by the file listener: adds, changes, moves and renames (including whole
  folders), copies, deletes (tombstones), trash restores, and fingerprints arriving or being
  corrected. Entries older than 30 days are pruned daily; older cursors get `reset: true`.
- Incoming shares, group folders and external storage under the root are listed in `mounts`
  (not expanded in v1).
- Admin page and `occ nextsync:status` show the size of the change log.
- The hash check API is unchanged.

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
