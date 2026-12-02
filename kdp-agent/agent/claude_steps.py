"""Claude's jobs in the pipeline: plan the book, review each image, write the listing.

Uses the Anthropic SDK. Credentials come from ANTHROPIC_API_KEY (or an `ant auth login` profile).
"""
import base64
import io
import json

import anthropic
from PIL import Image

MODEL = "claude-opus-5-5"
# If a request is declined by a safety classifier, the API retries it on a fallback model.
FALLBACK_BETA = "server-side-fallback-2026-07-01"

_client = None


def _get_client():
    global _client
    if _client is None:
        _client = anthropic.Anthropic()
    return _client


def _json_call(system, content, schema, effort="high", max_tokens=32000):
    """One Claude request whose reply is JSON matching `schema`."""
    with _get_client().beta.messages.stream(
        model=MODEL,
        max_tokens=max_tokens,
        betas=[FALLBACK_BETA],
        fallbacks="default",
        system=system,
        output_config={"effort": effort, "format": {"type": "json_schema", "schema": schema}},
        messages=[{"role": "user", "content": content}],
    ) as stream:
        response = stream.get_final_message()
    if response.stop_reason == "refusal":
        raise RuntimeError(f"Claude declined the request (request id {response._request_id})")
    if response.stop_reason == "max_tokens":
        raise RuntimeError("Claude's reply was cut off; raise max_tokens")
    text = next(b.text for b in response.content if b.type == "text")
    return json.loads(text)


# ---------------------------------------------------------------- plan

PAGE_SCHEMA = {
    "type": "object",
    "properties": {
        "number": {"type": "integer"},
        "kind": {"type": "string", "enum": ["counting", "vehicle", "scene"]},
        "numeral": {"type": "string"},
        "title": {"type": "string"},
        "subtitle": {"type": "string"},
        "count": {"type": "integer"},
        "scene": {"type": "string"},
        "fact": {"type": "string"},
    },
    "required": ["number", "kind", "numeral", "title", "subtitle", "count", "scene", "fact"],
    "additionalProperties": False,
}
PLAN_SCHEMA = {
    "type": "object",
    "properties": {"pages": {"type": "array", "items": PAGE_SCHEMA}},
    "required": ["pages"],
    "additionalProperties": False,
}

PLAN_SYSTEM = """You plan the interior of a children's coloring book sold on Amazon KDP.
Return one entry per coloring design, numbered from 1, exactly as many as the brief asks for.

Field rules:
- kind "counting": a page that teaches a number. `count` is how many identical objects appear,
  `numeral` is the digit as text, `title` the number word in capitals, `subtitle` the plural object name.
  `scene` describes ONE object only (the layout copies it `count` times), except when count is 1.
- kind "vehicle": one vehicle doing its job. `title` is its name in capitals; numeral, subtitle empty; count 1.
- kind "scene": a fuller, more detailed scene. `title` is the main machine or place in capitals; count 1.
- `scene` is a short visual description for an image model: what is drawn, the action, the view.
  Never ask for text, letters or numbers inside the drawing.
- `fact` is empty unless the brief asks for facts. When it does, write one or two short sentences a
  child can read with an adult, about how the machine works. Use only well-established general facts;
  avoid exact figures unless they are widely documented, and never invent records or brand claims.
- Never use brand names, trademarks or characters from existing media.
- Vary the machines and actions; do not repeat the same scene twice."""


def plan_book(brief_text):
    data = _json_call(PLAN_SYSTEM, brief_text, PLAN_SCHEMA, effort="high")
    return data["pages"]


# ---------------------------------------------------------------- review

REVIEW_SCHEMA = {
    "type": "object",
    "properties": {
        "passes": {"type": "boolean"},
        "issues": {"type": "array", "items": {"type": "string"}},
        "fix_instructions": {"type": "string"},
    },
    "required": ["passes", "issues", "fix_instructions"],
    "additionalProperties": False,
}

REVIEW_SYSTEM = """You are the quality checker for a printed children's coloring book.
Judge the image strictly against the checklist you are given. Pass it only if a parent would be happy
to find it in a book they paid for. When it fails, `fix_instructions` must be a short instruction an
image model can follow to fix every issue (for example: "Make all outlines thicker and remove the gray
shading on the tracks."). When it passes, leave `issues` empty and `fix_instructions` empty."""


def _image_block(path, max_side=1568):
    img = Image.open(path).convert("RGB")
    img.thumbnail((max_side, max_side))
    buf = io.BytesIO()
    img.save(buf, format="PNG")
    data = base64.standard_b64encode(buf.getvalue()).decode("utf-8")
    return {"type": "image", "source": {"type": "base64", "media_type": "image/png", "data": data}}


def review_image(path, page, checklist):
    what = page["scene"]
    content = [
        _image_block(path),
        {
            "type": "text",
            "text": (
                f"This image should show: {what}\n"
                f"It is for page {page['number']} ({page['kind']} page).\n\n"
                f"Checklist:\n{checklist}"
            ),
        },
    ]
    return _json_call(REVIEW_SYSTEM, content, REVIEW_SCHEMA, effort="medium", max_tokens=16000)


# ---------------------------------------------------------------- listing

LISTING_SCHEMA = {
    "type": "object",
    "properties": {
        "title": {"type": "string"},
        "subtitle": {"type": "string"},
        "description": {"type": "string"},
        "keywords": {"type": "array", "items": {"type": "string"}},
        "categories": {"type": "array", "items": {"type": "string"}},
    },
    "required": ["title", "subtitle", "description", "keywords", "categories"],
    "additionalProperties": False,
}

LISTING_SYSTEM = """You write Amazon KDP listings for children's coloring books.
- Keep the title and subtitle given in the brief unless they break KDP rules.
- description: plain text, under 1,500 characters, a hook line, a short paragraph, a bulleted list of
  what is inside (use "- " bullets), and a closing line. No claims about bestseller status, awards or
  reviews, and no brand names.
- keywords: exactly 7 phrases of at most 50 characters each that parents would type, not repeating the
  title, with no brand names or other authors.
- categories: 3 KDP category paths, written like "Juvenile Nonfiction > Activity Books > Coloring"."""


def write_listing(brief_text, pages):
    summary = "\n".join(f"{p['number']}. {p['title']} {p['subtitle']}".strip() for p in pages)
    content = f"{brief_text}\n\nPages in the book:\n{summary}"
    return _json_call(LISTING_SYSTEM, content, LISTING_SCHEMA, effort="medium", max_tokens=16000)
