"""Blur the photos in NextSync's screenshots; the interface around them stays sharp.

Usage: python3 scripts/blur-screenshots.py <in.png> <out.png> <tiles|places|map|viewer>
  tiles: photo tiles (timeline, albums)   places: place cards, names stay sharp
  map: tiles plus photo markers on a map  viewer: the whole photo in the viewer
Then make the thumbnail: the same picture scaled to 720 px wide, in screenshots/thumbs/.
Needs opencv-python and numpy."""
import sys, cv2, numpy as np

R = 22  # blur strength (radius in pixels)

def blur(img, x, y, w, h, keep_white=None, mask=None, light=225):
    roi = img[y:y+h, x:x+w].copy()
    k = R * 2 + 1
    b = cv2.GaussianBlur(cv2.GaussianBlur(roi, (k, k), 0), (k, k), 0)
    if keep_white is not None:          # text drawn over the photo (place names, arrows) stays sharp
        y0 = int(h * keep_white)
        white = (roi[y0:] > light).all(axis=2).astype(np.uint8)
        white = cv2.dilate(white, np.ones((3, 3), np.uint8)).astype(bool)
        b[y0:][white] = roi[y0:][white]
    if mask is not None:                # only inside the tile's own shape (rounded corners stay clean)
        b[~mask] = roi[~mask]
    img[y:y+h, x:x+w] = b

def tiles(bgr):
    h, w = bgr.shape[:2]
    notbg = (bgr.min(axis=2) < 238).astype(np.uint8)   # the 1-2 px white gaps between tiles count as page
    notbg[:40, :] = 0; notbg[:, :215] = 0; notbg[h-6:, :] = 0; notbg[:, w-22:] = 0
    n, lab, st, _ = cv2.connectedComponentsWithStats(notbg, 4)
    out = []
    for i in range(1, n):
        x, y, bw, bh, area = st[i]
        if 60 <= bw <= 420 and 60 <= bh <= 420 and area > 0.6 * bw * bh:
            m = (lab[y:y+bh, x:x+bw] == i).astype(np.uint8)
            # White parts of the photo itself are holes in the mask: fill everything the page can't reach.
            pad = cv2.copyMakeBorder(1 - m, 1, 1, 1, 1, cv2.BORDER_CONSTANT, value=1)
            ff = np.zeros((bh + 4, bw + 4), np.uint8)
            cv2.floodFill(pad, ff, (0, 0), 2)
            out.append((x, y, bw, bh, pad[1:-1, 1:-1] != 2))
    return out

def fill(m):
    """The mask with its holes filled (light parts of a photo are inside it, not page)."""
    h, w = m.shape
    pad = cv2.copyMakeBorder(1 - m, 1, 1, 1, 1, cv2.BORDER_CONSTANT, value=1)
    cv2.floodFill(pad, np.zeros((h + 4, w + 4), np.uint8), (0, 0), 2)
    return pad[1:-1, 1:-1] != 2

def markers(bgr):
    # Photo markers on the map: small dark squares (map tiles have no dark areas).
    dark = (bgr.astype(int).sum(axis=2) < 200).astype(np.uint8)
    dark[:40, :] = 0; dark[:, :215] = 0
    n, lab, st, _ = cv2.connectedComponentsWithStats(dark, 8)
    out = []
    for i in range(1, n):
        x, y, w, h, _ = st[i]
        if 20 <= w <= 70 and 20 <= h <= 70:
            out.append((x, y, w, h, fill((lab[y:y+h, x:x+w] == i).astype(np.uint8))))
    return out

src, dst, kind = sys.argv[1], sys.argv[2], sys.argv[3]
img = cv2.imread(src, cv2.IMREAD_UNCHANGED)
bgr = np.ascontiguousarray(img[:, :, :3])
found = 0
if kind == 'viewer':
    h, w = bgr.shape[:2]
    blur(bgr, 0, 52, w, h - 52, keep_white=0.0); found = 1
else:
    boxes = tiles(bgr)
    marks = markers(bgr) if kind == 'map' else []
    inside = lambda m, b: b[0] <= m[0] and b[1] <= m[1] and m[0] + m[2] <= b[0] + b[2] and m[1] + m[3] <= b[1] + b[3]
    marks = [m for m in marks if not any(inside(m[:4], b) for b in boxes)]   # dark bits inside photo tiles aren't markers
    for (x, y, w, h, mask) in boxes:
        blur(bgr, x, y, w, h, keep_white=0.7 if kind == 'places' else None, mask=mask, light=175); found += 1
    for (x, y, w, h, mask) in marks:
        blur(bgr, x, y, w, h, mask=mask); found += 1
img[:, :, :3] = bgr
cv2.imwrite(dst, img)
print(src.split('/')[-1], found, 'blurred')
