"""Image clean-up: pure black-and-white line art, trimmed and sized for 300 dpi print."""
from PIL import Image, ImageDraw, ImageFilter, ImageOps


def clean_line_art(src, dst, target_width_px):
    """Threshold to pure black/white, trim empty margins, upscale smoothly, re-threshold."""
    gray = Image.open(src).convert("L")
    bw = gray.point(lambda v: 0 if v < 140 else 255)
    bbox = ImageOps.invert(bw).getbbox()
    if bbox is None:
        raise ValueError(f"{src} is blank")
    crop = gray.crop(bbox)
    scale = target_width_px / crop.width
    size = (round(crop.width * scale), round(crop.height * scale))
    up = crop.resize(size, Image.LANCZOS)
    if scale > 1.2:
        up = up.filter(ImageFilter.GaussianBlur(min(1.5, scale * 0.6)))
    up.point(lambda v: 0 if v < 128 else 255).convert("1").save(dst, dpi=(300, 300))
    return dst


def gray_fraction(path):
    """Share of pixels that are neither near-white nor near-black (shading the reviewer should catch)."""
    img = Image.open(path).convert("L")
    img.thumbnail((600, 600))
    hist = img.histogram()
    mid = sum(hist[60:200])
    return mid / max(1, sum(hist))


def placeholder_art(dst, page, size=(1632, 2112)):
    """Stand-in line drawing for --dry-run, so layout can be tested without API calls."""
    img = Image.new("L", size, 255)
    d = ImageDraw.Draw(img)
    w, h = size
    if page["kind"] == "counting" and page["count"] > 1:
        d.rounded_rectangle([w * 0.2, h * 0.3, w * 0.8, h * 0.75], radius=80, outline=0, width=22)
        d.ellipse([w * 0.38, h * 0.42, w * 0.62, h * 0.6], outline=0, width=22)
    else:
        d.rounded_rectangle([w * 0.08, h * 0.3, w * 0.7, h * 0.7], radius=60, outline=0, width=22)
        d.rounded_rectangle([w * 0.55, h * 0.4, w * 0.92, h * 0.7], radius=40, outline=0, width=22)
        for cx in (0.25, 0.5, 0.78):
            d.ellipse([w * (cx - 0.09), h * 0.66, w * (cx + 0.09), h * 0.8], outline=0, width=22)
        d.line([w * 0.02, h * 0.8, w * 0.98, h * 0.8], fill=0, width=22)
    img.save(dst)
    return dst
