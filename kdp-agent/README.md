# Coloring book pipeline

One command takes a book from plan to upload-ready files:

1. **Plan:** Claude writes the page plan (`plan.json`) from the brief in `book.yaml`. Book 1's plan is already written.
2. **Art:** OpenAI's image model (`gpt-image-2`, the model behind ChatGPT images) draws each page. Claude checks every image against the book's checklist, and a rejected image is redrawn with Claude's fix instructions, up to 3 tries.
3. **Layout:** clean-up to pure black and white at 300 dpi, labels, counting grids, front pages and blank backs, rendered to a print-ready `interior.pdf`.
4. **Cover:** cover art, checked by Claude, then a full wraparound `cover.pdf` sized for the page count.
5. **Listing:** Claude writes the description, 7 keywords and categories (`listing.md`).

Uploading to KDP and pressing Publish stay manual: KDP has no API for this, and a person should check the printed proof first.

## Books

| Folder | Book | Ages | Plan |
| --- | --- | --- | --- |
| `books/trucks-2-5` | Count & Color Construction Trucks | 2-5 | Written (50 pages); page 1 already approved |
| `books/machines-5-9` | Mighty Machines at Work | 5-9 | Claude writes it on the first run |

Each book is configured in its `book.yaml`: title, art style prompt, review checklist, cover text and image settings. Edit that file to change the book; no code changes needed.

## Setup

```bash
pip install -r requirements.txt
npm install
npx playwright install chromium
```

```bash
export ANTHROPIC_API_KEY=...   # console.anthropic.com
export OPENAI_API_KEY=...      # platform.openai.com
```

## Run

Start with a few pages and look at them before making the whole book:

```bash
python -m agent.run books/trucks-2-5 --steps art --pages 2-4
```

Then the rest:

```bash
python -m agent.run books/trucks-2-5
```

For the ages 5-9 book, make the plan first and read it before any art is made:

```bash
python -m agent.run books/machines-5-9 --steps plan
```

```bash
python -m agent.run books/machines-5-9 --steps art --pages 1-3
```

```bash
python -m agent.run books/machines-5-9
```

Test the layout without spending anything (placeholder drawings, no API calls):

```bash
python -m agent.run books/trucks-2-5 --dry-run
```

Every step skips finished work, so re-running after an error continues where it stopped.

## Where things land

| Path | What |
| --- | --- |
| `art/final/` | Approved pages. Delete one to have it redrawn. |
| `art/needs-review/` | Pages that failed 3 checks; used in the PDF but look at them yourself |
| `art/raw/` and `art/log.jsonl` | Every attempt and Claude's verdict on it |
| `output/interior.pdf`, `output/cover.pdf` | Files to upload to KDP |
| `output/previews/` | One PNG per interior page |
| `output/listing.md` | Description, keywords, categories |

## Before you publish

- Set your pen name in `book.yaml` (`author`).
- Flip through `output/previews/` and check `art/needs-review/`.
- Check the fun facts in the ages 5-9 book yourself; Claude is told to stick to well-known facts, but a person should confirm them.
- Upload, fix any KDP previewer warnings, order a printed proof, then publish.

## Cost

Each image is billed by OpenAI and each review by Anthropic. Expect roughly 50-80 images per book including redraws; check current per-image prices on OpenAI's pricing page. The Claude reviews are a small share of the total.
