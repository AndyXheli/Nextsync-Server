#!/usr/bin/env python3
"""Build data/places.tsv + data/places-index.json from GeoNames cities (cities.json, CC BY 4.0).

usage: scripts/build-places.py cities.json
  cities.json: https://raw.githubusercontent.com/lutangar/cities.json/master/cities.json
  (GeoNames cities with population > 1000)

places.tsv rows are grouped by 1-degree map square; the index maps "lat,lon" squares to
[byte offset, byte length], so a lookup only reads the squares around a point.
"""
import json, math, sys, os, time

src = json.load(open(sys.argv[1], encoding='utf-8'))
cells = {}
for c in src:
    try:
        lat, lon = float(c['lat']), float(c['lng'])
    except (KeyError, ValueError):
        continue
    name = c['name'].replace('\t', ' ').replace('\n', ' ').strip()
    if not name:
        continue
    key = f"{math.floor(lat)},{math.floor(lon)}"
    cells.setdefault(key, []).append(f"{lat:.4f}\t{lon:.4f}\t{name}\t{c.get('country', '')}\n")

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
    json.dump({'count': sum(len(v) for v in cells.values()), 'built': int(time.time()),
               'source': 'https://raw.githubusercontent.com/lutangar/cities.json/master/cities.json'}, f)
print(f"{sum(len(v) for v in cells.values())} places in {len(cells)} squares, {offset} bytes")
