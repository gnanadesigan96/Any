"""Split a sheet of side-by-side bordered panels into pages, dropping each panel's border.

    python -m agent.split_panels books/dino-days sheet.png --pages 2,3
"""
import argparse
import os
import tempfile

import numpy as np
from PIL import Image

from . import imaging
from .run import Book, parse_pages


def panels(gray, count):
    ink = np.array(gray) < 140
    cols = ink.sum(axis=0)
    w = ink.shape[1]
    cuts = []
    for k in range(1, count):
        centre = w * k // count
        lo, hi = centre - w // 10, centre + w // 10
        window = cols[lo:hi]
        empty = np.nonzero(window <= window.min() + 1)[0]
        cuts.append(lo + int(np.median(empty)))
    edges = [0] + cuts + [w]
    return [(a, b) for a, b in zip(edges, edges[1:])]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("book_dir")
    ap.add_argument("sheet")
    ap.add_argument("--pages", required=True)
    ap.add_argument("--inset", type=int, default=16, help="pixels trimmed inside each border")
    ap.add_argument("--width", type=int, default=2100)
    args = ap.parse_args()
    book = Book(args.book_dir, dry_run=False)
    pages = sorted(parse_pages(args.pages, 0))
    gray = Image.open(args.sheet).convert("L")
    with tempfile.TemporaryDirectory() as tmp:
        for n, (a, b) in zip(pages, panels(gray, len(pages))):
            part = gray.crop((a, 0, b, gray.height))
            ink = np.array(part) < 140
            ys, xs = np.nonzero(ink)
            box = (xs.min() + args.inset, ys.min() + args.inset, xs.max() - args.inset, ys.max() - args.inset)
            src = os.path.join(tmp, f"{n}.png")
            part.crop(box).save(src)
            imaging.clean_line_art(src, book.final(n), args.width)
            print(f"page {n}: panel {b - a}px wide -> art/final/page-{n:02d}.png")


if __name__ == "__main__":
    main()
