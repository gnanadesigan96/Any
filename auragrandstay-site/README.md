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

## Put it live on Hostinger
1. Buy a plan (Single is enough) and connect **auragrandstay.in** in hPanel → Domains.
2. hPanel → **Files → File Manager** → open `public_html` and upload everything inside this
   `auragrandstay-site` folder (index.html and images/). Don't upload README.md.
3. Turn on the free SSL certificate in hPanel → Security → SSL (the ledger only works over HTTPS).

## Ledger
The booking ledger is a separate site (ledger.auragrandstay.in): see `../auragrandstay-ledger/README.md`.

## Free alternative for the website only
Netlify / Cloudflare Pages can host the website for free (drag this folder in and add the domain),
but they can't run the ledger, which needs PHP + MySQL.
