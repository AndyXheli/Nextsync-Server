# Releasing

## One-time setup

1. Create the signing key and certificate request (keep `nextsync.key` private and backed up):

   ```bash
   mkdir -p ~/.nextcloud/certificates && cd ~/.nextcloud/certificates
   openssl req -nodes -newkey rsa:4096 -keyout nextsync.key -out nextsync.csr -subj "/CN=nextsync"
   ```

2. Request the certificate with a pull request to
   [nextcloud/app-certificate-requests](https://github.com/nextcloud/app-certificate-requests)
   adding `nextsync/nextsync.csr`. Follow that repo's README and PR template. Save the certificate
   they post as `~/.nextcloud/certificates/nextsync.crt`.

3. Register the app at <https://apps.nextcloud.com/developer/apps/new> with the certificate and
   this signature:

   ```bash
   printf "nextsync" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/nextsync.key | openssl base64
   ```

## Each release

1. Bump `<version>` in `appinfo/info.xml` and add a matching `## x.y.z - date` entry at the top of
   `CHANGELOG.md`. The App Store shows that entry as the release notes.
2. Open a pull request and merge it. On `main`, GitHub Actions checks every PHP and JS file, builds
   `nextsync-<version>.zip` and `nextsync-<version>.tar.gz`, tags `v<version>` and publishes a
   GitHub release with both attached and the CHANGELOG entry as its notes. Its App Store download
   URL is
   `https://github.com/AndyXheli/Nextsync-Server/releases/download/v<version>/nextsync-<version>.tar.gz`.

   To build by hand instead, run `scripts/build-zip.sh`; the files land in `build/`.
3. **App Store (automatic):** after the GitHub release, the `appstore` job signs that `.tar.gz`
   and uploads it to apps.nextcloud.com. It needs two secrets in the GitHub environment
   `appstore` (Settings → Environments → appstore; limit it to the `main` and `beta` branches):
   - `APPSTORE_TOKEN`: your API token from <https://apps.nextcloud.com/account/token>
   - `APP_PRIVATE_KEY`: the whole of `~/.nextcloud/certificates/nextsync.key`

   Without them the job only prints a notice.

   Betas (pre-release versions on `beta`) are uploaded the same way. They are not marked
   *nightly*: the `-beta.N` in the version is what makes the store treat them as pre-releases,
   and only servers on Nextcloud's **beta** (or daily/git) update channel are offered them.
   Servers on the stable channel only ever get plain versions.

   **By hand instead** (or if the job fails): download the `.tar.gz` from the GitHub release,
   sign it

   ```bash
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/nextsync.key nextsync-<version>.tar.gz | openssl base64
   ```

   and upload at <https://apps.nextcloud.com/developer/apps/releases/new> with the download URL and
   signature. Leave **Nightly** unchecked.

## Beta releases

Try changes on the `beta` branch before they reach `main`.

1. Branch from `beta` and open pull requests into `beta` (not `main`).
2. Changes don't change the version: each pull request adds its notes under `## Unreleased` at
   the top of the CHANGELOG, so merging it builds nothing. To build a beta, open one pull request
   that sets the next pre-release version in `appinfo/info.xml` and renames `## Unreleased` to it:
   `1.19.0-beta.1`, `1.19.0-beta.2`, then `1.19.0-rc.1` when it's nearly done. CI refuses a plain
   version on `beta`.
3. Each merge into `beta` with a new version publishes a GitHub **Pre-release**
   (`v1.19.0-beta.1`) with the zip and tar.gz. It isn't marked Latest. It's also uploaded to the
   App Store as a pre-release, for servers on Nextcloud's beta update channel. Or install it by
   hand with the commands in its release notes.
4. When the beta is good: branch from `beta`, set the plain version (`1.19.0`) and a `## 1.19.0`
   CHANGELOG entry, then open a pull request from that branch into `main`. CI refuses a pre-release version on
   `main`.

Nextcloud upgrades in order: 1.18.0 → 1.19.0-beta.1 → 1.19.0-beta.2 → 1.19.0-rc.1 → 1.19.0. It
can't go back to an older version, so back up the server before installing a beta.

`appinfo/info.xml` must pass the App Store's schema. The store rejects a release whose version is
already published, so every upload needs a new version number.

## Place list

`data/places.tsv` and `data/places-index.json` ship with the app, built from GeoNames
`cities1000.zip` without parts of cities (neighborhoods). To refresh them: make a branch from beta,
run **Actions → Place list → Run workflow** on it (it downloads GeoNames, rebuilds and commits the
files), then open a pull request into beta. By hand:

```bash
curl -fsSLO https://download.geonames.org/export/dump/cities1000.zip
python3 scripts/build-places.py cities1000.zip
```

Admins can also refresh the list on a running server with **Update place list** on the admin page;
that copy is kept in Nextcloud's data folder and survives app updates.
