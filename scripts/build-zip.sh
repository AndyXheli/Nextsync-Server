#!/usr/bin/env bash
# Builds build/nextsync-<version>.zip with a top-level nextsync/ folder, ready to unzip into
# /var/www/nextcloud/apps/ (or custom_apps/).
set -euo pipefail
cd "$(dirname "$0")/.."
# Refuse to build if any PHP file (templates included) or the admin script has a syntax error.
fail=0
while IFS= read -r -d '' f; do
    php -l "$f" >/dev/null 2>&1 || { php -l "$f"; fail=1; }
done < <(find appinfo lib templates -name '*.php' -print0)
if command -v node >/dev/null; then node --check js/admin.js || fail=1; fi
[ "$fail" -eq 0 ] || { echo "Syntax errors found; not building." >&2; exit 1; }

version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
rm -rf build && mkdir -p build/nextsync
cp -r appinfo lib templates js css img data README.md CHANGELOG.md build/nextsync/
(cd build && zip -qr "nextsync-$version.zip" nextsync)
echo "build/nextsync-$version.zip"
