# auragrandstay.in

Static website for Aura Grand Stay (2 homes in Madurai, 1 apartment in Chennai). No server, no database, no build step.

## Edit your details
Open `index.html` and change the `SITE` block near the bottom:
- `phone`, `whatsapp` (digits only, with 91), `email`
- each home's name, text, specs, price and Airbnb link
- `amenities` and `rules` – make sure every line is true for your homes

## Replace the sample pictures
Put your photos in `images/` (JPG is fine), then point each home's `img` / `thumbs` at them,
e.g. `img:"images/madurai-1-front.jpg"`. Landscape photos around 1600×1000 px look best.
Delete the `<span class="sample">` badges once real photos are in.

## Change the ledger PINs
`python3 set_pins.py MASTER MADURAI CHENNAI` and paste the output over the `ledger:` block.
The PIN only reveals the links; each ledger is a private claude.ai page that also needs your sign-in.

## Put it live for free (Netlify)
1. Sign up at netlify.com → **Add new site → Deploy manually**, drag this `auragrandstay-site` folder in.
   (Or **Import from Git**, pick this repo, set *Base directory* to `auragrandstay-site`, no build command.)
2. **Domain management → Add a domain** → `auragrandstay.in`.
3. At your domain registrar, set the DNS records Netlify shows (usually an `A` record for `auragrandstay.in`
   to Netlify's load balancer IP, and a `CNAME` for `www` to `<your-site>.netlify.app`).
4. Netlify issues the free HTTPS certificate automatically (needed for the PIN pad).

Cloudflare Pages and GitHub Pages work the same way if you prefer them.
