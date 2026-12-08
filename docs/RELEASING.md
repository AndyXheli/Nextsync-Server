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
3. **App Store:** if the `appstore` environment has its secrets (below), the `appstore` job signs
   that `.tar.gz` and uploads it to the App Store right after the release. Check the job's log for
   "Published NextSync x.y.z on the App Store."

   Without the secrets, upload by hand: download the `.tar.gz`, sign it

   ```bash
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/nextsync.key nextsync-<version>.tar.gz | openssl base64
   ```

   and upload at <https://apps.nextcloud.com/developer/apps/releases/new> with the download URL and
   signature. Leave **Nightly** unchecked.

### Automatic App Store upload (one-time setup)

In the repo's **Settings → Environments**, create an environment named `appstore`:

- **Deployment branches and tags:** *Selected branches and tags* → add `main`. Only workflows
  running on `main` can then use its secrets; pull request runs can't.
- **Environment secrets:**
  - `APPSTORE_TOKEN`: your API token from <https://apps.nextcloud.com/account/token>
  - `APP_PRIVATE_KEY`: the whole contents of `~/.nextcloud/certificates/nextsync.key`, including
    the `BEGIN` and `END` lines

GitHub never shows a secret again after it's saved. To stop automatic uploads, delete the secrets.
If the key is ever exposed, request a new certificate from Nextcloud.

`appinfo/info.xml` must pass the App Store's schema. The store rejects a release whose version is
already published, so every upload needs a new version number.

## Place list

`data/places.tsv` and `data/places-index.json` ship with the app. To rebuild them from a fresh
GeoNames-based `cities.json`:

```bash
python3 scripts/build-places.py cities.json
```

Admins can also refresh the list on a running server with **Update place list** on the admin page;
that copy is kept in Nextcloud's data folder and survives app updates.
