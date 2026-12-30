# Third-party notices

NextSync itself is licensed under the AGPL-3.0-or-later (see `LICENSE`). It includes or uses the
following, each under its own licence.

## Code shipped with the app

| Part | Used for | Licence | Copy of the licence |
|---|---|---|---|
| [Leaflet](https://leafletjs.com) 1.9.4 | Maps in the web app | BSD 2-Clause, © Volodymyr Agafonkin, © CloudMade | `js/vendor/leaflet.LICENSE` |
| [hls.js](https://github.com/video-dev/hls.js) 1.7.5 | Video playback in the web app | Apache License 2.0, © Dailymotion | `js/vendor/hls.LICENSE` |
| [qrcode-generator](https://github.com/kazuhikoarase/qrcode-generator) 2.0.4 | QR codes for the phone apps (web app and admin page) | MIT, © Kazuhiko Arase | `js/vendor/qrcode.LICENSE` |

## Data

| Data | Used for | Licence |
|---|---|---|
| [GeoNames](https://www.geonames.org) towns and cities ([cities1000](https://download.geonames.org/export/dump/)) | Naming where photos were taken, offline (`data/places.tsv`, `data/places-index.json`) | [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Changed: trimmed to name, country and coordinates, parts of cities and former places left out, and indexed for search. Credited on the Places page and the admin page. |
| [Natural Earth](https://www.naturalearthdata.com) 1:110m land | The outline map (`js/world.js`) | Public domain. Credited on the map. |

## Online services (only when the admin turns them on)

| Service | Used for | Terms |
|---|---|---|
| OpenStreetMap tiles (tile.openstreetmap.org) | The map pictures, when the admin picks OpenStreetMap | Map data © OpenStreetMap contributors, [ODbL](https://opendatacommons.org/licenses/odbl/); [tile usage policy](https://operations.osmfoundation.org/policies/tiles/). Credited on the map. |
| Nominatim (nominatim.openstreetmap.org) | Street-address search in Change place | © OpenStreetMap contributors, ODbL; [usage policy](https://operations.osmfoundation.org/policies/nominatim/). Searches only when the user asks; credited under the results. |

## Trademarks

Nextcloud is a registered trademark of Nextcloud GmbH. NextSync is an independent app and isn't
made or endorsed by Nextcloud GmbH. QR Code is a registered trademark of DENSO WAVE INCORPORATED.
Other names are trademarks of their owners.
