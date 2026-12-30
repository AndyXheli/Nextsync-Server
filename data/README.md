# Place names

`places.tsv` and `places-index.json` hold every town and city with more than 1,000 people
(about 172,000 places), used to name where photos were taken, offline.

Data: [GeoNames](https://www.geonames.org), licensed
[CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Built from GeoNames
[cities1000.zip](https://download.geonames.org/export/dump/cities1000.zip) with
`scripts/build-places.py` (the **Place list** GitHub workflow runs it). Parts of cities
(neighborhoods) and places that no longer exist are left out, so photos are named after their town
or city.
`places-meta.json` records the place count and build time; the app uses whichever list is newer: this one or one downloaded with "Update place list" on the admin page.
