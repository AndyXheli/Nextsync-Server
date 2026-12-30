#!/usr/bin/env python3
"""Build data/places.tsv + data/places-index.json from GeoNames cities1000 (CC BY 4.0).
usage: scripts/build-places.py cities1000.zip   (or the unzipped cities1000.txt)
  cities1000.zip: https://download.geonames.org/export/dump/cities1000.zip
  (every town and city with population > 1000)
Parts of a city (neighborhoods, feature code PPLX) and places that no longer exist are left out,
so a photo is named after its town or city. lib/Service/PlaceListService.php builds the same files
with the same rules (admin page "Update place list"); change both together.
places.tsv rows: lat, lon, name, country, population (bigger places reach further when naming a
photo, see lib/Service/PlaceFinder.php). Rows are grouped by 1-degree map square; the index maps "lat,lon" squares to
[byte offset, byte length], so a lookup only reads the squares around a point.
"""
import io, json, math, os, sys, time, zipfile

SOURCE = 'https://download.geonames.org/export/dump/cities1000.zip'
# Section of a city, historical, abandoned, destroyed, historical capital.
SKIP = {'PPLX', 'PPLH', 'PPLQ', 'PPLW', 'PPLCH'}


def lines(path):
    if path.endswith('.zip'):
        with zipfile.ZipFile(path) as z:
            with z.open('cities1000.txt') as f:
                yield from io.TextIOWrapper(f, encoding='utf-8')
    else:
        with open(path, encoding='utf-8') as f:
            yield from f


cells, skipped = {}, 0
for line in lines(sys.argv[1]):
    c = line.rstrip('\n').split('\t')
    if len(c) < 9:
        continue
    if c[7] in SKIP:
        skipped += 1
        continue
    try:
        lat, lon = float(c[4]), float(c[5])
    except ValueError:
        continue
    name = c[1].replace('\t', ' ').replace('\r', ' ').strip()
    if not name:
        continue
    key = f"{math.floor(lat)},{math.floor(lon)}"
    pop = int(c[14]) if len(c) > 14 and c[14].isdigit() else 0
    cells.setdefault(key, []).append(f"{lat:.4f}\t{lon:.4f}\t{name}\t{c[8]}\t{pop}\n")

count = sum(len(v) for v in cells.values())
if count < 50000:
    sys.exit(f"only {count} places; not writing")
out = os.path.join(os.path.dirname(__file__), '..', 'data')
index, offset = {}, 0
with open(os.path.join(out, 'places.tsv'), 'wb') as f:
    for key in sorted(cells):
        blob = ''.join(cells[key]).encode('utf-8')
        f.write(blob)
        index[key] = [offset, len(blob)]
        offset += len(blob)
with open(os.path.join(out, 'places-index.json'), 'w') as f:
    json.dump(index, f, separators=(',', ':'))
with open(os.path.join(out, 'places-meta.json'), 'w') as f:
    json.dump({'count': count, 'built': int(time.time()), 'source': SOURCE}, f)
print(f"{count} places in {len(cells)} squares ({skipped} parts of cities and former places left out), {offset} bytes")
