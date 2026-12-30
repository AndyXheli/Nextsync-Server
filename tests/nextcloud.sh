#!/usr/bin/env bash
# Tests NextSync on a real Nextcloud: tests/nextcloud.sh <major> [sqlite|mysql]
#
# 1. Downloads the newest Nextcloud <major> and installs it.
# 2. Installs the newest published NextSync (when GH_TOKEN and REPO are set) and adds a user with a
#    few photos, a copy of one of them and, if ffmpeg is there, a video.
# 3. Upgrades to this build (scripts/build-zip.sh), the same way the App Store would.
# 4. Runs the occ commands and background jobs, then calls the app's endpoints as the user and as
#    the admin and checks the answers.
# 5. Fails if Nextcloud logged any error from NextSync.
#
# Used by CI (.github/workflows/ci.yml). Needs php with Nextcloud's extensions (gd included), curl,
# jq and ffmpeg (optional); for mysql, a MariaDB on 127.0.0.1:3306 with root password "root".
set -euo pipefail
major=$1
db=${2:-sqlite}
repo=$(cd "$(dirname "$0")/.." && pwd)
work=${WORK:-$(mktemp -d)}
nc=$work/nextcloud
data=$work/data
pass='Test-pass-12345'
url=http://127.0.0.1:8080

fail() { echo "::error::$*"; [ -f "$data/nextcloud.log" ] && tail -n 20 "$data/nextcloud.log"; exit 1; }
occ() { php "$nc/occ" --no-interaction "$@"; }
section() { echo; echo "== $*"; }

section "Nextcloud $major ($db)"
curl -fsSL --retry 3 "https://download.nextcloud.com/server/releases/latest-$major.tar.bz2" | tar -xj -C "$work"
if [ "$db" = mysql ]; then
    occ maintenance:install --database mysql --database-host 127.0.0.1 --database-name nextcloud \
        --database-user root --database-pass root --admin-user admin --admin-pass "$pass" --data-dir "$data"
else
    occ maintenance:install --database sqlite --admin-user admin --admin-pass "$pass" --data-dir "$data"
fi
occ config:system:set trusted_domains 1 --value=127.0.0.1
# No App Store: otherwise "occ upgrade" swaps in the store's newest NextSync instead of the build under test.
occ config:system:set appstoreenabled --value=false --type=boolean
occ background:cron
occ status

section "Newest published NextSync"
version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$repo/appinfo/info.xml")
prev=''
if [ -n "${GH_TOKEN:-}" ] && [ -n "${REPO:-}" ]; then
    # The newest release older than this build, so the upgrade step really upgrades (just after a release,
    # beta's version can still be below the released one: 1.22.6-beta.2 sorts before 1.22.6).
    asset=$(gh api "repos/$REPO/releases?per_page=30" --jq '.[] | [.tag_name, ([.assets[] | select(.name | endswith(".tar.gz")) | .browser_download_url][0] // "")] | @tsv' \
        | while IFS=$'\t' read -r tag url; do
            [ -n "$url" ] || continue
            if php -r 'exit(version_compare($argv[1], $argv[2], "<") ? 0 : 1);' "${tag#v}" "$version"; then
                echo "$url"
                break
            fi
        done)
    if [ -n "$asset" ]; then
        curl -fsSL --retry 3 "$asset" | tar -xz -C "$nc/apps"
        # --force: the published version may not list this Nextcloud yet (a new major being tested).
        occ app:enable --force nextsync
        prev=$(occ app:list --output=json | jq -r '.enabled.nextsync')
        echo "Installed $prev from $asset"
    fi
fi
[ -n "$prev" ] || echo "No published version used; installing this build fresh."

section "User alice with photos"
occ config:system:set skeletondirectory --value=''   # no sample files in new accounts
OC_PASS=$pass occ user:add --password-from-env alice
occ files:scan alice > /dev/null   # sets up alice's home folder
photos=$data/alice/files/Photos
mkdir -p "$photos/Trip" "$data/alice/files/Documents"
# image <file> <width> <height> <seed>: a different picture for each seed, drawn with PHP's GD.
image() {
    php -r '[, $f, $w, $h, $seed] = $argv; mt_srand((int)$seed); $im = imagecreatetruecolor((int)$w, (int)$h);
        for ($i = 0; $i < 40; $i++) { imagefilledellipse($im, mt_rand(0, $w), mt_rand(0, $h), mt_rand(20, 300), mt_rand(20, 300),
            imagecolorallocate($im, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255))); }
        str_ends_with($f, ".png") ? imagepng($im, $f) : imagejpeg($im, $f, 85);' "$@"
}
image "$photos/Trip/sea.jpg" 640 480 1
image "$photos/Trip/rocks.jpg" 640 480 2
image "$photos/sunset.png" 480 640 3
cp "$photos/Trip/sea.jpg" "$photos/sea copy.jpg"
touch -d '2025-07-04 12:00' "$photos/Trip/sea.jpg" "$photos/sea copy.jpg"
touch -d '2024-01-15 09:30' "$photos/Trip/rocks.jpg"
echo 'not a photo' > "$data/alice/files/Documents/notes.txt"
media=4
if command -v ffmpeg >/dev/null; then
    ffmpeg -loglevel error -f lavfi -i testsrc=duration=2:size=320x240:rate=15 -pix_fmt yuv420p "$photos/clip.mp4"
    media=5
fi
occ files:scan alice

section "Install this build"
(cd "$repo" && scripts/build-zip.sh)
rm -rf "$nc/apps/nextsync"
tar -xzf "$repo/build/nextsync-$version.tar.gz" -C "$nc/apps"
if [ -n "$prev" ]; then
    occ upgrade
else
    occ app:enable nextsync
fi
now=$(occ app:list --output=json | jq -r '.enabled.nextsync // empty')
[ "$now" = "$version" ] || fail "NextSync $version isn't enabled after the install (enabled: '${now:-none}')"
echo "NextSync $prev -> $now"

section "occ commands and background jobs"
occ nextsync:delta
occ nextsync:status
occ nextsync:library alice
php "$nc/cron.php"
php "$nc/cron.php"

section "Endpoints"
# Several workers: some admin checks call the server back while answering a request.
PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t "$nc" >"$work/php.log" 2>&1 &
server=$!
trap 'kill $server 2>/dev/null || true' EXIT
for _ in $(seq 30); do curl -s -o /dev/null "$url/status.php" && break; sleep 1; done

out=$work/out.json
# call <user> <method> <path> <expected HTTP code> [json body]
call() {
    local args=(-s --max-time 120 -o "$out" -w '%{http_code}' -u "$1:$pass" -X "$2" -H 'OCS-APIRequest: true' -H 'Accept: application/json')
    [ $# -ge 5 ] && args+=(-H 'Content-Type: application/json' --data "$5")
    local code
    code=$(curl "${args[@]}" "$url$3")
    if [ "$code" != "$4" ]; then
        head -c 1500 "$out"; echo
        fail "$2 $3 as $1: HTTP $code, expected $4"
    fi
    echo "ok  $2 $3 as $1 ($code)"
}
api() { call "$1" "$2" "/ocs/v2.php/apps/nextsync/api/v1/$3" 200 "${@:4}"; }
expect() { jq -e "$1" "$out" >/dev/null || { jq -c . "$out" | head -c 1500; echo; fail "$2"; }; }

api alice GET status
expect '.ocs.data.enabled == true' 'status: not enabled'
api alice GET index
sha=$(sha1sum "$photos/Trip/sea.jpg" | cut -d' ' -f1)
api alice POST check "{\"checksums\":[\"$sha\",\"0000000000000000000000000000000000000000\"]}"
expect ".ocs.data.found[\"$sha\"] | length == 2" 'check: the photo and its copy should both be found by their SHA-1'
expect '.ocs.data.found | length == 1' 'check: an unknown SHA-1 was reported as found'
api alice GET media
expect ".ocs.data.items | length == $media" "media feed: expected $media items"
api alice GET 'photos/days'
expect ".ocs.data.total == $media" "days: expected $media photos and videos"
api alice GET 'photos/days?filter=screenshots'
expect '.ocs.data.total == 0' 'days: test photos are not screenshots'
api alice GET photos
api alice GET duplicates
expect '.ocs.data.groups | length == 1' 'duplicates: expected one group (the photo and its copy)'
api alice GET folders
api alice GET albums
api alice GET tags
api alice GET places
api alice GET 'places/search?q=par'
api alice GET 'settings/timeline'
api alice GET 'memories?tz=America/Chicago'
expect '.ocs.data.memories | type == "array"' 'memories: no list'
api alice GET 'memories/years'
api alice GET 'memories/trips'
api alice GET 'memories/page?tz=America/Chicago'
expect '.ocs.data.shelves | type == "array"' 'memories page: no shelves'
api alice GET 'photos?view=trip:1999-01-01'
call alice GET '/ocs/v2.php/apps/nextsync/api/v1/memories/trip/1999-01-01' 404
api alice GET 'search?q=sea'
api alice GET 'map/clusters?bounds=-90,90,-180,180&zoom=2'
api alice GET map

call alice GET /index.php/apps/nextsync/ 200
call admin GET /index.php/settings/admin/nextsync 200
call admin GET /index.php/apps/nextsync/admin/status 200
call admin GET /index.php/apps/nextsync/admin/users 200
call admin GET '/index.php/apps/nextsync/admin/setup?test=1' 200
expect '.checks.library.items >= 1' 'admin setup: the library check found no photos'
call alice GET /index.php/apps/nextsync/admin/status 403

section "Nextcloud log"
errors=$(grep -i nextsync "$data/nextcloud.log" 2>/dev/null | jq -c 'select(.level >= 3) | {app, message, exception: (.exception.Message? // null)}' || true)
if [ -n "$errors" ]; then
    echo "$errors"
    fail "Nextcloud logged errors from NextSync"
fi
grep -i 'nextsync' "$work/php.log" | grep -iE 'fatal|warning|deprecated' && fail 'PHP printed warnings from NextSync'
echo "No errors from NextSync."
section "Passed: NextSync $version on Nextcloud $major ($db)"
