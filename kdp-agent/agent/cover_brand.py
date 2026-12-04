"""Doodle Sprout series cover: navy brand banner, chunky outlined title, starburst badges,
full-bleed art, and a back cover with tilted sample pages. Used when book.yaml has cover.style: brand."""
import html
import math
import os

from PIL import Image

from .layout import ASSETS, BLEED, SPINE_IN_PER_PAGE

NAVY, YELLOW, GREEN, ORANGE, PINK, SKY = "#1B2A4A", "#FFC93C", "#3BB273", "#FF7A3D", "#FF5D8F", "#4CC9F0"


def _e(s):
    return html.escape(str(s or ""))


def _font_css():
    a = os.path.abspath(ASSETS)
    faces = [("Luckiest", 400, "luckiest-guy"), ("Baloo", 800, "baloo2-800"), ("Baloo", 700, "baloo2-700")]
    return "".join(
        f"@font-face{{font-family:{n};font-weight:{w};src:url(file://{a}/{f}.woff2)}}" for n, w, f in faces
    )


def _logo_svg():
    with open(os.path.join(ASSETS, "brand", "logo.svg")) as f:
        return f.read()


def _burst(color, text_lines, size_in):
    pts, n = [], 18
    for i in range(n * 2):
        r = 50 if i % 2 == 0 else 42
        a = math.pi * i / n - math.pi / 2
        pts.append(f"{50 + r * math.cos(a):.1f},{50 + r * math.sin(a):.1f}")
    lines = "".join(
        f'<text x="50" y="{50 + (i - (len(text_lines) - 1) / 2) * 15 + 5:.1f}" text-anchor="middle" '
        f'font-family="Baloo" font-weight="800" font-size="{15 if len(t) <= 5 else 12 if len(t) <= 7 else 10}" fill="#fff">{_e(t)}</text>'
        for i, t in enumerate(text_lines)
    )
    return (
        f'<svg viewBox="0 0 100 100" style="width:{size_in}in;height:{size_in}in;filter:drop-shadow(0 .04in 0 {NAVY})">'
        f'<polygon points="{" ".join(pts)}" fill="{color}" stroke="{NAVY}" stroke-width="3" stroke-linejoin="round"/>'
        f'<circle cx="50" cy="50" r="33" fill="none" stroke="#fff" stroke-width="1.5" stroke-dasharray="3 3"/>'
        f"{lines}</svg>"
    )


def _title_svg(arc, lines, fill, width_in):
    """Arched small line plus big outlined lines, each with a hard navy drop shadow."""
    W = 1000
    parts, y = [], 0
    if arc:
        y = 150
        parts.append(
            f'<path id="arc" d="M120,{y} Q500,{y - 95} 880,{y}" fill="none"/>'
            f'<text font-family="Luckiest" font-size="78" fill="{NAVY}" stroke="{NAVY}" stroke-width="18" '
            f'stroke-linejoin="round" transform="translate(0,8)"><textPath href="#arc" startOffset="50%" '
            f'text-anchor="middle">{_e(arc)}</textPath></text>'
            f'<text font-family="Luckiest" font-size="78" fill="#fff" stroke="{NAVY}" stroke-width="16" '
            f'paint-order="stroke" stroke-linejoin="round"><textPath href="#arc" startOffset="50%" '
            f'text-anchor="middle">{_e(arc)}</textPath></text>'
        )
    for line in lines:
        size = min(190, int(930 / (max(1, len(line)) * 0.64)))
        y += int(size * 0.98) + (10 if y else 0)
        fit = f' textLength="930" lengthAdjust="spacingAndGlyphs"' if len(line) * size * 0.64 > 930 else ""
        common = f'x="500" text-anchor="middle" font-family="Luckiest" font-size="{size}"{fit}'
        parts.append(
            f'<text {common} y="{y + 12}" fill="{NAVY}" stroke="{NAVY}" stroke-width="26" stroke-linejoin="round">{_e(line)}</text>'
            f'<text {common} y="{y}" fill="{fill}" stroke="{NAVY}" stroke-width="22" paint-order="stroke" '
            f'stroke-linejoin="round">{_e(line)}</text>'
            f'<text {common} y="{y}" fill="none" stroke="#fff" stroke-width="3" stroke-opacity=".55" '
            f'transform="translate(-3,-4)">{_e(line)}</text>'
        )
    H = y + 30
    return (
        f'<svg viewBox="0 0 {W} {H}" style="width:{width_in}in;height:{width_in * H / W:.3f}in;overflow:visible">'
        f'{"".join(parts)}</svg>'
    )


def cover_html(book, page_count, front_art, sample_arts):
    c = book["cover"]
    w, h = book["trim"]["width_in"], book["trim"]["height_in"]
    spine = page_count * SPINE_IN_PER_PAGE[book.get("paper", "white")]
    full_w, full_h = 2 * w + spine + 2 * BLEED, h + 2 * BLEED
    panel_w = w + BLEED
    safe = BLEED + 0.375
    banner_h = BLEED + 1.0
    strip_h = BLEED + 0.8
    accent = c.get("accent", YELLOW)

    with Image.open(front_art) as im:
        aspect = im.width / im.height
        sky = "#%02x%02x%02x" % im.convert("RGB").getpixel((im.width // 2, 2))
    art_h = full_h - banner_h - strip_h
    if aspect > panel_w / art_h:
        art_css = f"position:absolute;left:0;bottom:{strip_h}in;width:100%"
    else:
        art_css = f"position:absolute;left:0;top:{banner_h}in;width:100%;height:{art_h}in;object-fit:cover;object-position:{c.get('art_position', 'center bottom')}"

    title = _title_svg(c.get("title_arc"), c.get("title_lines", [book["title"]]), c.get("title_fill", YELLOW),
                       w - c.get("title_inset_in", 0.9))
    badges = "".join(
        f'<div class="badge" style="{b.get("pos", "")}">{_burst(b.get("color", PINK), b["text"], b.get("size", 1.45))}</div>'
        for b in c.get("badges", [])
    )
    strip_bg = (
        f"repeating-linear-gradient(45deg,{NAVY} 0 .22in,{YELLOW} .22in .44in)" if c.get("strip_style") == "hazard"
        else c.get("strip_color", GREEN)
    )
    samples = "".join(
        f'<img src="file://{os.path.abspath(p)}" style="transform:rotate({r}deg)">'
        for p, r in zip(sample_arts[:3], (-4, 2, -2))
    )
    bullets = "".join(f"<li>{_e(b)}</li>" for b in c.get("back_bullets", []))
    logo = _logo_svg()
    book_no = c.get("book_number")
    css = _font_css() + f"""
@page{{size:{full_w}in {full_h}in;margin:0}}*{{margin:0;padding:0;box-sizing:border-box}}
body{{width:{full_w}in;height:{full_h}in;position:relative;font-family:Baloo;overflow:hidden;background:{c.get("back_color", SKY)}}}
.front{{position:absolute;top:0;right:0;width:{panel_w}in;height:{full_h}in;overflow:hidden;background:{sky}}}
.front .art{{{art_css}}}
.banner{{position:absolute;top:0;left:0;right:0;height:{banner_h}in;background:{NAVY};
  padding:{BLEED}in {safe}in 0 .4in;display:flex;align-items:center;gap:.16in;border-bottom:.06in solid {accent}}}
.banner .logo{{width:.78in;height:.78in;background:#fff;border-radius:50%;padding:.06in;flex:none}}
.banner .logo svg{{width:100%;height:100%}}
.banner .name{{font-family:Luckiest;font-size:25pt;color:{YELLOW};line-height:1;letter-spacing:.02em}}
.banner .tag{{font-weight:700;font-size:10pt;color:#fff;letter-spacing:.18em;margin-top:.04in}}
.banner .no{{margin-left:auto;background:{accent};color:{NAVY};font-weight:800;font-size:11pt;
  padding:.04in .16in;border-radius:.2in;letter-spacing:.08em}}
.title{{position:absolute;top:{banner_h + 0.18}in;left:0;right:{BLEED}in;display:flex;justify-content:center}}
.badge{{position:absolute}}
.strip{{position:absolute;left:0;right:0;bottom:0;height:{strip_h}in;padding-bottom:{BLEED}in;background:{strip_bg};
  display:flex;align-items:center;justify-content:center;border-top:.06in solid {NAVY}}}
.strip span{{background:{NAVY};color:#fff;padding:.05in .26in;border-radius:.25in;font-weight:800;font-size:13pt;
  letter-spacing:.04em;border:.03in solid #fff}}
.back{{position:absolute;top:0;left:0;width:{w + BLEED}in;height:{full_h}in;padding:{safe}in .45in {safe}in {safe}in}}
.back h3{{font-family:Luckiest;font-size:30pt;text-transform:uppercase;color:#fff;-webkit-text-stroke:.07in {NAVY};paint-order:stroke fill;
  line-height:1.05;margin-bottom:.18in;text-shadow:0 .05in 0 {NAVY}}}
.card{{background:#fff;border-radius:.22in;padding:.22in .26in;border:.04in solid {NAVY};
  box-shadow:0 .06in 0 {NAVY};font-size:13.5pt;line-height:1.35;color:{NAVY};font-weight:700}}
.samples{{display:flex;justify-content:center;gap:.22in;margin:.32in 0 .3in}}
.samples img{{width:2.15in;height:2.8in;object-fit:contain;background:#fff;border:.05in solid #fff;
  border-radius:.08in;box-shadow:0 .05in .12in rgba(0,0,0,.25);padding:.06in}}
.back ul{{list-style:none;width:4.7in}}
.back li{{padding-left:.36in;position:relative;margin:.04in 0}}
.back li:before{{content:"\\2714";position:absolute;left:0;top:0;color:{GREEN};font-size:15pt}}
.brandline{{position:absolute;left:{safe}in;bottom:{safe}in;display:flex;align-items:center;gap:.12in}}
.brandline .logo{{width:.7in;height:.7in;background:#fff;border-radius:50%;padding:.05in;border:.03in solid {NAVY}}}
.brandline .logo svg{{width:100%;height:100%}}
.brandline .name{{font-family:Luckiest;font-size:19pt;color:{NAVY};line-height:1}}
.brandline .tag{{font-weight:700;font-size:9pt;color:{NAVY};letter-spacing:.16em}}
.barcode{{position:absolute;right:.45in;bottom:{safe}in;width:2in;height:1.2in;background:#fff}}
"""
    body = (
        f'<div class="back"><h3>{_e(c.get("back_headline", ""))}</h3>'
        f'<div class="card">{_e(c.get("back_blurb", ""))}</div>'
        f'<div class="samples">{samples}</div>'
        f'{"<div class=card><ul>" + bullets + "</ul></div>" if bullets else ""}'
        f'<div class="brandline"><div class="logo">{logo}</div><div><div class="name">DOODLE SPROUT</div>'
        f'<div class="tag">{_e(c.get("series", "LEARN &amp; COLOR SERIES"))}</div></div></div>'
        f'<div class="barcode"></div></div>'
        f'<div class="front"><img class="art" src="file://{os.path.abspath(front_art)}">'
        f'<div class="banner"><div class="logo">{logo}</div><div><div class="name">DOODLE SPROUT</div>'
        f'<div class="tag">{_e(c.get("series", "LEARN & COLOR SERIES"))}</div></div>'
        f'{f"<div class=no>BOOK {book_no}</div>" if book_no else ""}</div>'
        f'<div class="title">{title}</div>{badges}'
        f'<div class="strip"><span>{_e(c.get("strip", ""))}</span></div></div>'
    )
    doc = f'<!doctype html><html><head><meta charset="utf-8"><style>{css}</style></head><body>{body}</body></html>'
    return doc, full_w, full_h, spine
