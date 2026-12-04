"""Builds the print-ready interior and cover as HTML, rendered to PDF by render.js."""
import html
import math
import os

from PIL import Image

ASSETS = os.path.join(os.path.dirname(__file__), "..", "assets")
SPINE_IN_PER_PAGE = {"white": 0.002252, "cream": 0.0025}  # KDP paperback paper thickness
BLEED = 0.125


def _font_css():
    a = os.path.abspath(ASSETS)
    return (
        f"@font-face{{font-family:Fredoka;font-weight:600;src:url(file://{a}/fredoka-600.woff2)}}"
        f"@font-face{{font-family:Fredoka;font-weight:400;src:url(file://{a}/fredoka-400.woff2)}}"
    )


def _esc(s):
    return html.escape(s or "")


def _outline_text(lines, width_in, height_in, view_w=1136, view_h=260):
    """Outlined (colorable) letters as SVG. lines = [(x, y, size, text), ...]."""
    texts = "".join(
        f'<text x="{x}" y="{y}" font-size="{size}">{_esc(t)}</text>' for x, y, size, t in lines
    )
    return (
        f'<svg class="label" style="width:{width_in}in;height:{height_in}in" viewBox="0 0 {view_w} {view_h}">'
        f'<g fill="#fff" stroke="#000" stroke-width="12" paint-order="stroke" stroke-linejoin="round" '
        f'font-family="Fredoka" font-weight="600" style="letter-spacing:18px;font-kerning:none">{texts}</g></svg>'
    )


def _label(page, inner_w):
    if page["numeral"]:
        x = 230 if len(page["numeral"]) == 1 else 455
        avail = 1136 - x - 15
        # Approximate rendered width per character (capitals / lower case) plus the 18px letter spacing.
        title_size = min(130, (avail / max(1, len(page["title"])) - 18) / 0.74)
        sub_size = min(105, (avail / max(1, len(page["subtitle"])) - 18) / 0.62)
        return _outline_text(
            [
                (20, 235, 300, page["numeral"]),
                (x, 125, round(title_size), page["title"]),
                (x + 3, 240, round(sub_size), page["subtitle"]),
            ],
            inner_w,
            inner_w * 260 / 1136,
        )
    # Single centred word: shrink the font for long names so it always fits.
    title = page["title"]
    words = title.split()
    if len(title) > page.get("wrap_at", 12) and len(words) > 1:
        # Two lines, split where the halves are most even.
        cut = min(range(1, len(words)),
                  key=lambda i: abs(len(" ".join(words[:i])) - len(" ".join(words[i:]))))
        lines = [" ".join(words[:cut]), " ".join(words[cut:])]
        size = min(125, int(1080 / max(len(s) for s in lines) / 0.72))
        first = int(size * 0.85) + 10
        ys = [first, first + int(size * 1.18)]
        view_h = ys[1] + 20
    else:
        lines = [title]
        size = min(170, int(1080 / max(1, len(title)) / 0.72))
        ys, view_h = [160], 200
    stroke = max(6, round(size * 0.075))
    spacing = max(6, round(size * 0.07))
    texts = "".join(
        f'<text x="568" y="{y}" font-size="{size}" text-anchor="middle">{_esc(s)}</text>'
        for s, y in zip(lines, ys)
    )
    return (
        f'<svg class="label" style="width:{inner_w}in;height:{1.35 * view_h / 200:.2f}in" '
        f'viewBox="0 0 1136 {view_h}">'
        f'<g fill="#fff" stroke="#000" stroke-width="{stroke}" paint-order="stroke" stroke-linejoin="round" '
        f'font-family="Fredoka" font-weight="600" style="letter-spacing:{spacing}px;font-kerning:none">'
        f'{texts}</g></svg>'
    )


def _grid(n, aspect, art_w, art_h, gap_x=0.3, gap_y=0.35, max_w=5.8):
    """Pick the column count that makes each copy biggest for this object's shape (width / height)."""
    best = None
    for per_row in range(1, n + 1):
        rows = math.ceil(n / per_row)
        cell_w = (art_w - gap_x * (per_row - 1)) / per_row
        cell_h = (art_h - gap_y * (rows - 1)) / rows
        obj_w = min(cell_w, cell_h * aspect, max_w)
        if best is None or obj_w > best[0] + 1e-6:
            best = (obj_w, rows)
    obj_w, rows = best
    base, extra = divmod(n, rows)
    return obj_w, [base + (1 if i < extra else 0) for i in range(rows)]


def _art(page, img_path, art_w, art_h):
    src = f"file://{os.path.abspath(img_path)}" if img_path else ""
    if not img_path:
        return f'<div class="missing">MISSING ART: page {page["number"]}</div>'
    if page["kind"] == "counting" and page["count"] > 1:
        with Image.open(img_path) as im:
            aspect = im.width / im.height
        obj_w, rows = _grid(page["count"], aspect, art_w, art_h)
        obj_w *= 0.92
        row_html = "".join(
            '<div class="row">'
            + "".join(
                f'<img src="{src}" style="width:{obj_w:.3f}in;height:{obj_w / aspect:.3f}in">' for _ in range(k)
            )
            + "</div>"
            for k in rows
        )
        return f'<div class="grid">{row_html}</div>'
    return f'<img class="single" src="{src}" style="max-width:{art_w}in;max-height:{art_h}in">'


def interior_html(book, pages, art_for, belongs_art=None):
    w, h = book["trim"]["width_in"], book["trim"]["height_in"]
    m = 0.5
    inner_w = w - 2 * m
    has_facts = any(p["fact"] for p in pages)
    css = _font_css() + f"""
@page{{size:{w}in {h}in;margin:0}}*{{margin:0;padding:0;box-sizing:border-box}}
body{{background:#fff;font-family:Fredoka}}
.page{{width:{w}in;height:{h}in;padding:{m}in;page-break-after:always;overflow:hidden;
  display:flex;flex-direction:column;align-items:center}}
.label{{flex:none}}
.art{{flex:1;width:100%;display:flex;align-items:center;justify-content:center;min-height:0}}
.single{{object-fit:contain}}
.grid{{display:flex;flex-direction:column;gap:.3in;align-items:center}}
.row{{display:flex;gap:.25in}}.row img{{object-fit:contain}}
.fact{{flex:none;width:100%;border:3px solid #000;border-radius:.18in;padding:.14in .22in;
  font-weight:400;font-size:14pt;line-height:1.3;margin-top:.15in}}
.fact b{{font-weight:600}}
.missing{{border:4px dashed #000;padding:1in;font-size:24pt}}
.center{{justify-content:center;text-align:center}}
.title-main{{font-weight:600;font-size:40pt;line-height:1.1}}
.title-sub{{font-weight:400;font-size:16pt;margin-top:.3in;max-width:6in}}
.author{{font-weight:400;font-size:14pt;margin-top:.6in}}
.namebox{{width:6.5in;height:1.6in;border:5px solid #000;border-radius:.3in;margin:.4in 0}}
.swatches{{display:grid;grid-template-columns:repeat(5,1.1in);gap:.3in;margin-top:.5in}}
.swatches div{{width:1.1in;height:1.1in;border:5px solid #000;border-radius:50%}}
.note{{margin-top:auto;font-weight:400;font-size:12pt;text-align:center}}
.framed{{padding:{m - 0.1}in}}
.frame{{flex:1;width:100%;border:4px solid #000;border-radius:.35in;outline:1.5px solid #000;outline-offset:-.12in;
  padding:.28in .3in .22in;display:flex;flex-direction:column;align-items:center;position:relative}}
.story{{flex:none;font-family:Fredoka;font-weight:600;font-size:15pt;line-height:1.3;text-align:center;
  max-width:6.4in;margin-top:.12in}}
.dfact{{flex:none;width:100%;border:2.5px dashed #000;border-radius:.22in;padding:.2in .25in .14in;margin-top:.22in;
  font-weight:400;font-size:12pt;line-height:1.35;text-align:center;position:relative}}
.dfact .pill{{position:absolute;top:-.15in;left:50%;transform:translateX(-50%);background:#fff;border:2.5px solid #000;
  border-radius:.2in;padding:0 .14in;font-weight:600;font-size:10pt;letter-spacing:.12em}}
.pno{{position:absolute;bottom:-.17in;left:50%;transform:translateX(-50%);background:#fff;border:2px solid #000;
  border-radius:50%;width:.36in;height:.36in;font-size:10pt;font-weight:600;display:flex;align-items:center;justify-content:center}}
"""
    fact_h = 1.2 if has_facts else 0
    label_h = 1.75
    art_w, art_h = inner_w, h - 2 * m - label_h - fact_h - 0.2

    out = []
    for item in book.get("front_matter", []):
        if item == "title":
            out.append(
                f'<div class="page center"><div class="title-main">{_esc(book["title"])}</div>'
                f'<div class="title-sub">{_esc(book["subtitle"])}</div>'
                f'<div class="author">{_esc(book["author"])}</div></div>'
            )
        elif item == "belongs_to":
            pic = (
                f'<img src="file://{os.path.abspath(belongs_art)}" style="max-width:5in;max-height:4.5in">'
                if belongs_art
                else ""
            )
            out.append(
                '<div class="page center">'
                + _outline_text([(568, 190, 92, "This book belongs to")], inner_w, 1.4, view_h=260)
                .replace("<text ", '<text text-anchor="middle" ')
                + f'<div class="namebox"></div>{pic}</div>'
            )
        elif item == "test_colors":
            out.append(
                '<div class="page center">'
                + _outline_text([(568, 190, 110, "Test your colors")], inner_w, 1.4, view_h=260)
                .replace("<text ", '<text text-anchor="middle" ')
                + '<div class="swatches">' + "<div></div>" * 25 + "</div></div>"
            )
        else:  # blank
            out.append('<div class="page"></div>')

    for i, page in enumerate(pages):
        fact = (
            f'<div class="fact"><b>Fun fact:</b> {_esc(page["fact"])}</div>' if page["fact"] else ""
        )
        if page["kind"] == "letter":
            # Giant colorable "Aa", the character, then the word underneath.
            letter = _outline_text([(568, 330, 400, page["numeral"])], inner_w, 2.6, view_h=360).replace(
                "<text ", '<text text-anchor="middle" ')
            img = art_for(page)
            art = (f'<img class="single" src="file://{os.path.abspath(img)}" style="max-width:{art_w * 0.8}in;'
                   f'max-height:{art_h - 2.6}in">' if img else f'<div class="missing">MISSING ART: page {page["number"]}</div>')
            word = _label({**page, "numeral": "", "title": page["title"]}, inner_w)
            out.append(f'<div class="page">{letter}<div class="art">{art}</div>{word}</div>')
        elif page["kind"] == "caption":
            # Name on top, scene, then a short outlined caption under it ("takes a bubble bath").
            img = art_for(page)
            art = (f'<img class="single" src="file://{os.path.abspath(img)}" style="max-width:{art_w - 0.5}in;'
                   f'max-height:{art_h - (0.3 if book.get("premium") else 1.9)}in">' if img else f'<div class="missing">MISSING ART: page {page["number"]}</div>')
            if book.get("premium"):
                fact = (f'<div class="dfact"><span class="pill">DINO FACT</span>{_esc(page["fact"])}</div>'
                        if page["fact"] else "")
                out.append(
                    f'<div class="page framed"><div class="frame">{_label({**page, "wrap_at": 22}, inner_w - 0.5)}'
                    f'<div class="art">{art}</div><div class="story">{_esc(page["subtitle"])}</div>{fact}'
                    f'<div class="pno">{page["number"]}</div></div></div>')
            else:
                caption = _label({**page, "numeral": "", "title": page["subtitle"]}, inner_w * 0.85)
                out.append(f'<div class="page">{_label(page, inner_w)}<div class="art">{art}</div>{caption}</div>')
        else:
            out.append(
                f'<div class="page">{_label(page, inner_w)}'
                f'<div class="art">{_art(page, art_for(page), art_w, art_h)}</div>{fact}</div>'
            )
        last = i == len(pages) - 1
        note = f'<div class="note">{_esc(book.get("review_note", ""))}</div>' if last else ""
        out.append(f'<div class="page">{note}</div>')

    if len(out) % 2:
        out.append('<div class="page"></div>')
    doc = f'<!doctype html><html><head><meta charset="utf-8"><style>{css}</style></head><body>{"".join(out)}</body></html>'
    return doc, len(out)


def cover_html(book, page_count, front_art, sample_arts):
    w, h = book["trim"]["width_in"], book["trim"]["height_in"]
    spine = page_count * SPINE_IN_PER_PAGE[book.get("paper", "white")]
    full_w, full_h = 2 * w + spine + 2 * BLEED, h + 2 * BLEED
    c = book["cover"]
    safe = BLEED + 0.375
    strip_h = 0.85 + BLEED
    panel_w = w + BLEED
    # Fit the art to the panel width, sitting on the bottom strip; if it is wider than the panel's
    # shape, the space above it is filled with the art's own sky colour instead of cropping the sides.
    with Image.open(front_art) as im:
        art_aspect = im.width / im.height
        sky = "#%02x%02x%02x" % im.convert("RGB").getpixel((im.width // 2, 2))
    if art_aspect > panel_w / (full_h - strip_h):
        art_css = f"position:absolute;left:0;bottom:{strip_h}in;width:100%;height:auto"
    else:
        art_css = "width:100%;height:100%;object-fit:cover"
    badges = "".join(f'<div class="badge">{_esc(b)}</div>' for b in c.get("badges", []))
    items = c.get("back_bullets", [])
    bullets = "<ul>" + "".join(f"<li>{_esc(i)}</li>" for i in items) + "</ul>" if items else ""
    samples = "".join(
        f'<img src="file://{os.path.abspath(p)}">' for p in sample_arts[:3]
    )
    css = _font_css() + f"""
@page{{size:{full_w}in {full_h}in;margin:0}}*{{margin:0;padding:0;box-sizing:border-box}}
body{{width:{full_w}in;height:{full_h}in;position:relative;font-family:Fredoka;background:{c.get("back_color", "#ffd23f")}}}
.front{{position:absolute;top:0;right:0;width:{panel_w}in;height:{full_h}in;overflow:hidden;background:{sky}}}
.front img.bg{{{art_css}}}
.title{{position:absolute;left:{0.375}in;right:{safe}in;top:{safe}in;text-align:center;color:#fff;
  -webkit-text-stroke:.09in #1b2a4a;paint-order:stroke fill;font-weight:600;line-height:1.02}}
.title .small{{font-size:34pt;display:block}}.title .big{{font-size:58pt;display:block}}
.title .by{{font-size:18pt;display:block;margin-top:.12in;-webkit-text-stroke:.05in #1b2a4a}}
.badges{{position:absolute;left:{0.375}in;right:{safe}in;top:{c.get("badges_top_in", 3.25)}in;display:flex;
  justify-content:center;gap:.35in}}
.badge{{width:1.25in;height:1.25in;border-radius:50%;background:#e63946;color:#fff;border:.07in solid #fff;
  display:flex;align-items:center;justify-content:center;text-align:center;font-weight:600;font-size:14pt;line-height:1.05;padding:.08in}}
.strip{{position:absolute;left:0;right:0;bottom:0;height:{0.85 + BLEED}in;padding-bottom:{BLEED}in;
  background:repeating-linear-gradient(45deg,#111 0 .25in,#ffd23f .25in .5in);display:flex;align-items:center;justify-content:center}}
.strip span{{background:#fff;padding:.06in .25in;border-radius:.15in;font-weight:600;font-size:15pt}}
.back{{position:absolute;top:0;left:0;width:{w + BLEED}in;height:{full_h}in;padding:{safe}in {0.375}in {safe}in {safe}in}}
.back .blurb{{font-size:15pt;font-weight:400;line-height:1.35;background:#fff;border-radius:.2in;padding:.25in}}
.back .blurb b{{font-weight:600;font-size:20pt;display:block;margin-bottom:.1in}}
.back .samples{{display:flex;gap:.2in;margin-top:.35in}}
.back .samples img{{width:2.3in;height:3in;object-fit:contain;background:#fff;border:.04in solid #111;border-radius:.1in;padding:.08in}}
.back ul{{margin-top:.35in;background:#fff;border-radius:.2in;padding:.25in .25in .25in .55in;
  font-size:15pt;font-weight:400;line-height:1.6;width:4.6in}}
.barcode{{position:absolute;right:{0.375}in;bottom:{safe}in;width:2in;height:1.2in;background:#fff}}
"""
    body = (
        f'<div class="back"><div class="blurb"><b>{_esc(c.get("back_headline", ""))}</b>{_esc(c.get("back_blurb", ""))}</div>'
        f'<div class="samples">{samples}</div>{bullets}<div class="barcode"></div></div>'
        f'<div class="front"><img class="bg" src="file://{os.path.abspath(front_art)}">'
        f'<div class="title"><span class="small">{_esc(c.get("title_small", ""))}</span>'
        f'<span class="big">{_esc(c.get("title_big", book["title"]))}</span>'
        f'<span class="by">by {_esc(book["author"])}</span></div>'
        f'<div class="badges">{badges}</div><div class="strip"><span>{_esc(c.get("strip", ""))}</span></div></div>'
    )
    doc = f'<!doctype html><html><head><meta charset="utf-8"><style>{css}</style></head><body>{body}</body></html>'
    return doc, full_w, full_h, spine
