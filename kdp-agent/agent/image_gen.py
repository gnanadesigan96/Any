"""Image generation with OpenAI's image models (the same models ChatGPT uses).

Credentials come from OPENAI_API_KEY.
"""
import base64

from openai import OpenAI

_client = None


def _get_client():
    global _client
    if _client is None:
        _client = OpenAI()
    return _client


def generate(prompt, out_path, model, size, quality, reference=None):
    """Create one image and save it as PNG.

    With `reference` (path to an approved page), the image is made as an edit of that page so it
    keeps the same line weight and character style.
    """
    client = _get_client()
    if reference:
        with open(reference, "rb") as ref:
            result = client.images.edit(
                model=model, image=[ref], prompt=prompt, size=size, quality=quality, n=1
            )
    else:
        result = client.images.generate(model=model, prompt=prompt, size=size, quality=quality, n=1)
    with open(out_path, "wb") as f:
        f.write(base64.b64decode(result.data[0].b64_json))
    return out_path
