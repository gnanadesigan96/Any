"""Runs the whole book pipeline: plan -> art (generate + Claude review + retry) -> interior -> cover -> listing.

    python -m agent.run books/trucks-2-5                      # every step
    python -m agent.run books/trucks-2-5 --steps art --pages 1-3
    python -m agent.run books/trucks-2-5 --dry-run            # no API calls, placeholder art

Each step skips work that is already done, so the command can be re-run after a failure.
"""
import argparse
import json
import os
import shutil
import subprocess
import sys
import time

import yaml

from . import imaging, layout

HERE = os.path.dirname(os.path.abspath(__file__))
RENDER_JS = os.path.join(HERE, "render.js")
ALL_STEPS = ["plan", "art", "layout", "cover", "listing"]


# ---------------------------------------------------------------- helpers

class Book:
    def __init__(self, path, dry_run):
        self.dir = os.path.abspath(path)
        with open(os.path.join(self.dir, "book.yaml")) as f:
            self.cfg = yaml.safe_load(f)
        self.dry = dry_run
        for sub in ("art/raw", "art/final", "art/needs-review", "art/dry-run", "cover", "output/previews"):
            os.makedirs(os.path.join(self.dir, sub), exist_ok=True)

    def p(self, *parts):
        return os.path.join(self.dir, *parts)

    @property
    def plan_path(self):
        return self.p("plan.json")

    def pages(self):
        with open(self.plan_path) as f:
            return json.load(f)["pages"]

    def final(self, n):
        return self.p("art", "final", f"page-{n:02d}.png")

    def flagged(self, n):
        return self.p("art", "needs-review", f"page-{n:02d}.png")

    def placeholder(self, n):
        return self.p("art", "dry-run", f"page-{n:02d}.png")

    def art_for(self, page):
        paths = [self.final(page["number"]), self.flagged(page["number"])]
        if self.dry:
            paths.append(self.placeholder(page["number"]))
        for path in paths:
            if os.path.exists(path):
                return path
        return None

    def brief(self):
        return f"{self.cfg['brief'].strip()}\n\nNumber of designs: {self.cfg['designs']}"

    def log(self, record):
        record["time"] = time.strftime("%Y-%m-%d %H:%M:%S")
        with open(self.p("art", "log.jsonl"), "a") as f:
            f.write(json.dumps(record) + "\n")


def parse_pages(spec, total):
    if not spec:
        return set(range(1, total + 1))
    chosen = set()
    for part in spec.split(","):
        if "-" in part:
            a, b = part.split("-")
            chosen.update(range(int(a), int(b) + 1))
        else:
            chosen.add(int(part))
    return chosen


def render(html_doc, html_path, pdf_path, w, h, preview_dir=None, selector=None):
    with open(html_path, "w") as f:
        f.write(html_doc)
    cmd = ["node", RENDER_JS, html_path, pdf_path, str(w), str(h)]
    if preview_dir:
        cmd += [preview_dir, selector or ""]
    subprocess.run(cmd, check=True)


# ---------------------------------------------------------------- steps

def step_plan(book, replan):
    if os.path.exists(book.plan_path) and not replan:
        print(f"plan: using existing {book.plan_path}")
        return
    if book.dry:
        sys.exit("plan: no plan.json yet and --dry-run makes no API calls. Run without --dry-run.")
    from . import claude_steps

    print("plan: Claude is writing the page plan...")
    pages = claude_steps.plan_book(book.brief())
    with open(book.plan_path, "w") as f:
        json.dump({"pages": pages}, f, indent=2, ensure_ascii=False)
    print(f"plan: wrote {len(pages)} pages to {book.plan_path}. Read it before making art.")


def _prompt(book, page, fix):
    c = book.cfg
    if page["kind"] == "counting" and page["count"] > 1:
        text = f"{c['object_style'].strip()}\nObject: {page['scene']}"
    else:
        text = f"{c['style'].strip()}\nScene: {page['scene']}"
    if fix:
        text += f"\nImportant corrections from the last attempt: {fix}"
    return text


def _checklist(book, page):
    extra = ""
    if page["kind"] == "counting" and page["count"] > 1:
        extra = "\n- Shows exactly ONE object, centered, and nothing else (no ground, no background)."
    return book.cfg["review_checklist"].strip() + extra


def step_art(book, page_numbers, max_attempts, skip_review=False):
    img_cfg = book.cfg["image"]
    pages = [p for p in book.pages() if p["number"] in page_numbers]
    for page in pages:
        n = page["number"]
        if os.path.exists(book.final(n)):
            continue
        single_obj = page["kind"] == "counting" and page["count"] > 1
        width_px = 1200 if single_obj else 2250
        if book.dry:
            # Placeholders live in art/dry-run so a later real run still makes every page.
            raw = book.p("art", "dry-run", f"page-{n:02d}-raw.png")
            imaging.placeholder_art(raw, page)
            imaging.clean_line_art(raw, book.placeholder(n), width_px)
            continue

        from . import image_gen

        reference = None
        ref_page = img_cfg.get("style_reference_page")
        if ref_page and n != ref_page and os.path.exists(book.final(ref_page)) and not single_obj:
            reference = book.final(ref_page)

        fix, clean = "", None
        for attempt in range(1, max_attempts + 1):
            raw = book.p("art", "raw", f"page-{n:02d}-a{attempt}.png")
            clean = book.p("art", "raw", f"page-{n:02d}-a{attempt}-clean.png")
            print(f"art: page {n} attempt {attempt}: generating...")
            image_gen.generate(
                _prompt(book, page, fix), raw, img_cfg["model"], img_cfg["size"], img_cfg["quality"], reference
            )
            imaging.clean_line_art(raw, clean, width_px)
            if skip_review:
                # No automated check: park the page for a person to approve.
                shutil.copy(clean, book.flagged(n))
                print(f"art: page {n} drawn, unreviewed; saved to art/needs-review")
                break
            from . import claude_steps

            verdict = claude_steps.review_image(raw, page, _checklist(book, page))
            book.log({"page": n, "attempt": attempt, **verdict})
            if verdict["passes"]:
                shutil.copy(clean, book.final(n))
                print(f"art: page {n} approved")
                break
            fix = verdict["fix_instructions"]
            print(f"art: page {n} rejected: {'; '.join(verdict['issues'])}")
        else:
            if skip_review:
                continue
            shutil.copy(clean, book.flagged(n))
            print(f"art: page {n} still failing after {max_attempts} attempts; saved to art/needs-review")


def step_layout(book):
    pages = book.pages()
    first = book.art_for(pages[0])
    doc, count = layout.interior_html(book.cfg, pages, book.art_for, belongs_art=first)
    w, h = book.cfg["trim"]["width_in"], book.cfg["trim"]["height_in"]
    prev = book.p("output", "previews")
    render(doc, book.p("output", "interior.html"), book.p("output", "interior.pdf"), w, h, prev, ".page")
    missing = [p["number"] for p in pages if not book.art_for(p)]
    flagged = [p["number"] for p in pages if os.path.exists(book.flagged(p["number"]))]
    with open(book.p("output", "page_count.txt"), "w") as f:
        f.write(str(count))
    print(f"layout: output/interior.pdf, {count} pages. Missing art: {missing or 'none'}. "
          f"Needs your review: {flagged or 'none'}")


def step_cover(book):
    c = book.cfg
    front = book.p("cover", "front-art-dry-run.png" if book.dry else "front-art.png")
    if not os.path.exists(front):
        if book.dry:
            from PIL import Image, ImageDraw

            img = Image.new("RGB", (1696, 2192), (170, 215, 245))
            d = ImageDraw.Draw(img)
            d.rectangle([0, 1650, 1696, 2192], fill=(120, 190, 90))
            d.rounded_rectangle([400, 1000, 1300, 1700], radius=80, fill=(255, 200, 40), outline=(30, 30, 30), width=16)
            img.save(front)
        else:
            from . import claude_steps, image_gen

            fix = ""
            for attempt in range(1, 4):
                prompt = c["cover_prompt"].strip() + (f"\nCorrections: {fix}" if fix else "")
                image_gen.generate(prompt, front, c["image"]["model"], "1696x2192", c["image"]["quality"])
                verdict = claude_steps.review_image(
                    front,
                    {"number": 0, "kind": "cover", "scene": c["cover_prompt"]},
                    c["cover_checklist"],
                )
                if verdict["passes"]:
                    break
                fix = verdict["fix_instructions"]
                print(f"cover: art rejected: {'; '.join(verdict['issues'])}")
    pages = book.pages()
    with open(book.p("output", "page_count.txt")) as f:
        count = int(f.read())
    finals = [book.art_for(p) for p in pages if book.art_for(p)]
    chosen = c["cover"].get("sample_pages")
    if chosen:
        picks = [book.art_for(p) for p in pages if p["number"] in chosen and book.art_for(p)]
    else:
        picks = [finals[i] for i in (0, len(finals) // 2, len(finals) - 1)] if len(finals) >= 3 else finals
    if c["cover"].get("style") == "brand":
        from . import cover_brand

        doc, w, h, spine = cover_brand.cover_html(c, count, front, picks)
    else:
        doc, w, h, spine = layout.cover_html(c, count, front, picks)
    render(doc, book.p("output", "cover.html"), book.p("output", "cover.pdf"), w, h, book.p("output"))
    print(f"cover: output/cover.pdf ({w:.3f} x {h:.3f} in, spine {spine:.3f} in for {count} pages)")


def step_listing(book):
    out = book.p("output", "listing.md")
    if book.dry:
        listing = {"title": book.cfg["title"], "subtitle": book.cfg["subtitle"],
                   "description": "(dry run)", "keywords": [], "categories": []}
    else:
        from . import claude_steps

        listing = claude_steps.write_listing(book.brief(), book.pages())
    lines = [f"# {listing['title']}", "", f"**Subtitle:** {listing['subtitle']}", "",
             "## Description", "", listing["description"], "", "## Keywords (one per KDP box)", ""]
    lines += [f"{i}. {k}" for i, k in enumerate(listing["keywords"], 1)]
    lines += ["", "## Categories", ""] + [f"- {cat}" for cat in listing["categories"]]
    lines += ["", f"**Reading age:** {book.cfg['age']}", "",
              "**AI disclosure:** answer Yes for AI-generated images when KDP asks."]
    with open(out, "w") as f:
        f.write("\n".join(lines) + "\n")
    print("listing: output/listing.md")


# ---------------------------------------------------------------- main

def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("book_dir")
    ap.add_argument("--steps", default=",".join(ALL_STEPS))
    ap.add_argument("--pages", help="for the art step, e.g. 1-3,7")
    ap.add_argument("--max-attempts", type=int, default=3)
    ap.add_argument("--replan", action="store_true", help="ask Claude for a new plan.json")
    ap.add_argument("--dry-run", action="store_true", help="no API calls; placeholder art")
    ap.add_argument("--skip-review", action="store_true",
                    help="draw without Claude's check; pages go to art/needs-review for a person")
    args = ap.parse_args()

    book = Book(args.book_dir, args.dry_run)
    steps = args.steps.split(",")
    if "plan" in steps:
        step_plan(book, args.replan)
    if "art" in steps:
        step_art(book, parse_pages(args.pages, len(book.pages())), args.max_attempts, args.skip_review)
    if "layout" in steps:
        step_layout(book)
    if "cover" in steps:
        step_cover(book)
    if "listing" in steps:
        step_listing(book)


if __name__ == "__main__":
    main()
