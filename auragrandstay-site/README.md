# auragrandstay.in

Static website for Aura Grand Stay (2 homes in Madurai, 1 apartment in Chennai). No server, no database, no build step.

## Edit your details
Open `index.html` and change the `SITE` block near the bottom:
- `phone`, `whatsapp` (digits only, with 91), `email`
- each home's name, text, specs, price and Airbnb link
- `amenities` and `rules` – make sure every line is true for your homes

## Photos
Madurai photos live in `images/madurai-1/` and `images/madurai-2/` (`01.jpg` = cover, `01-thumb.jpg` = small version).
To add or reorder, edit each home's `photos` list in `SITE`: `["madurai-1/04","Bedroom 1"]`.
For Chennai, add `images/chennai-1/01.jpg …` plus `-thumb.jpg` versions, set its `photos` list,
and remove `sample:true` from the Chennai home.

## Put it live for free (Netlify)
1. Sign up at netlify.com → **Add new site → Deploy manually**, drag this `auragrandstay-site` folder in.
   (Or **Import from Git**, pick this repo, set *Base directory* to `auragrandstay-site`, no build command.)
2. **Domain management → Add a domain** → `auragrandstay.in`.
3. At your domain registrar, set the DNS records Netlify shows (usually an `A` record for `auragrandstay.in`
   to Netlify's load balancer IP, and a `CNAME` for `www` to `<your-site>.netlify.app`).
4. Netlify issues the free HTTPS certificate automatically (needed for the PIN pad).

Cloudflare Pages and GitHub Pages work the same way if you prefer them.
