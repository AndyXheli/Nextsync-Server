#!/usr/bin/env bash
# Builds build/nextsync-<version>.zip with a top-level nextsync/ folder, ready to unzip into
# /var/www/nextcloud/apps/ (or custom_apps/).
set -euo pipefail
cd "$(dirname "$0")/.."
version=$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' appinfo/info.xml)
rm -rf build && mkdir -p build/nextsync
cp -r appinfo lib templates js css img README.md CHANGELOG.md build/nextsync/
(cd build && zip -qr "nextsync-$version.zip" nextsync)
echo "build/nextsync-$version.zip"
