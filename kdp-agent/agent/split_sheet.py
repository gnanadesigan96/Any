"""Cut a ChatGPT "sticker sheet" into one image per page.

    python -m agent.split_sheet books/trucks-2-5 sheet.png --pages 5-13

Objects are found as separate blobs of ink, read row by row (top to bottom, left to right), and
assigned to the pages in order. Each is cleaned to print quality and saved as art/final/page-NN.png.
"""
import argparse
import os
import tempfile

import numpy as np
from PIL import Image, ImageFilter

from . import imaging
from .run import Book, parse_pages

SCALE = 4  # work on a 1/4-size mask for speed


def find_objects(path, min_area_frac=0.004, gap_px=12):
    gray = Image.open(path).convert("L")
    ink = gray.point(lambda v: 255 if v < 140 else 0)
    small = ink.resize((max(1, ink.width // SCALE), max(1, ink.height // SCALE)), Image.BOX)
    small = small.point(lambda v: 255 if v > 0 else 0)
    k = 2 * (gap_px // SCALE // 2) + 1
    grown = np.array(small.filter(ImageFilter.MaxFilter(k))) > 0

    labels = np.zeros(grown.shape, dtype=np.int32)
    boxes, current = [], 0
    h, w = grown.shape
    for y0, x0 in zip(*np.nonzero(grown)):
        if labels[y0, x0]:
            continue
        current += 1
        stack = [(y0, x0)]
        labels[y0, x0] = current
        ys, xs = [y0], [x0]
        while stack:
            y, x = stack.pop()
            for ny, nx in ((y + 1, x), (y - 1, x), (y, x + 1), (y, x - 1)):
                if 0 <= ny < h and 0 <= nx < w and grown[ny, nx] and not labels[ny, nx]:
                    labels[ny, nx] = current
                    stack.append((ny, nx))
                    ys.append(ny)
                    xs.append(nx)
        boxes.append((min(xs) * SCALE, min(ys) * SCALE, (max(xs) + 1) * SCALE, (max(ys) + 1) * SCALE))

    # Parts drawn inside another object (a tire's hub, a window) are their own blobs: fold them in.
    merged = True
    while merged:
        merged = False
        for i in range(len(boxes)):
            for j in range(i + 1, len(boxes)):
                a, b = boxes[i], boxes[j]
                if a[0] < b[2] and b[0] < a[2] and a[1] < b[3] and b[1] < a[3]:
                    boxes[i] = (min(a[0], b[0]), min(a[1], b[1]), max(a[2], b[2]), max(a[3], b[3]))
                    del boxes[j]
                    merged = True
                    break
            if merged:
                break

    area = gray.width * gray.height
    boxes = [b for b in boxes if (b[2] - b[0]) * (b[3] - b[1]) >= min_area_frac * area]

    # Read in rows: a new row starts when an object's top is below the current row's middle.
    boxes.sort(key=lambda b: (b[1] + b[3]) / 2)
    rows, row = [], []
    for b in boxes:
        if row and (b[1] + b[3]) / 2 > max(r[3] for r in row):
            rows.append(row)
            row = []
        row.append(b)
    if row:
        rows.append(row)
    ordered = [b for r in rows for b in sorted(r, key=lambda b: b[0])]
    return gray, ordered


def find_bands(path, expected, min_gap_px=12):
    """Split a sheet of stacked scenes at the widest empty horizontal gaps (keeps loose parts with
    their scene, e.g. a dirt pile next to an excavator)."""
    gray = Image.open(path).convert("L")
    ink = np.array(gray) < 140
    rows_with_ink = ink.any(axis=1)
    gaps, start = [], None
    for y, has in enumerate(rows_with_ink):
        if not has and start is None:
            start = y
        elif has and start is not None:
            gaps.append((y - start, start, y))
            start = None
    first = int(np.argmax(rows_with_ink))
    last = len(rows_with_ink) - int(np.argmax(rows_with_ink[::-1]))
    inner = sorted(g for g in gaps if g[1] > first and g[2] < last and g[0] >= min_gap_px)
    cuts = sorted((s + e) // 2 for _, s, e in inner[-(expected - 1):]) if expected > 1 else []
    if len(cuts) != expected - 1:
        raise SystemExit(f"Could not find {expected - 1} clear gap(s) between scenes; check the sheet.")
    edges = [first] + cuts + [last]
    boxes = []
    for top, bottom in zip(edges, edges[1:]):
        band = ink[top:bottom]
        cols = np.nonzero(band.any(axis=0))[0]
        boxes.append((int(cols[0]), top, int(cols[-1]) + 1, bottom))
    return gray, boxes


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("book_dir")
    ap.add_argument("sheet")
    ap.add_argument("--pages", required=True, help="pages in reading order, e.g. 5-13")
    ap.add_argument("--width", type=int, default=1200, help="output width in pixels")
    ap.add_argument("--bands", action="store_true",
                    help="sheet of scenes stacked top to bottom: cut at the empty gaps between them")
    args = ap.parse_args()

    book = Book(args.book_dir, dry_run=False)
    pages = sorted(parse_pages(args.pages, 0))
    if args.bands:
        gray, boxes = find_bands(args.sheet, len(pages))
    else:
        gray, boxes = find_objects(args.sheet)
    if len(boxes) != len(pages):
        raise SystemExit(f"Found {len(boxes)} objects but {len(pages)} pages were given; check the sheet.")
    with tempfile.TemporaryDirectory() as tmp:
        for n, box in zip(pages, boxes):
            crop = os.path.join(tmp, f"{n}.png")
            gray.crop(box).save(crop)
            imaging.clean_line_art(crop, book.final(n), args.width)
            print(f"page {n}: {box[2] - box[0]}x{box[3] - box[1]} px -> art/final/page-{n:02d}.png")


if __name__ == "__main__":
    main()
