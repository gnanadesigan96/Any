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
   `auragrandstay-site` folder (index.html, images/, ledger/). Don't upload README.md or build_app.py.
3. Turn on the free SSL certificate in hPanel → Security → SSL (the ledger only works over HTTPS).

## Ledger (auragrandstay.in/ledger)
A private booking ledger with its own sign-in: each person gets a name + PIN, access to
Madurai, Chennai or both, and either "can view and add entries" or "view only". The owner manages
people from the **People** tab. Wrong PINs lock a name for 15 minutes.

One-time setup:
1. hPanel → **Databases → MySQL Databases**: create a database and a user, note name, user and password.
2. In File Manager, inside `public_html/ledger/`, copy `config.sample.php` to `config.php` and fill in
   the database details, plus a long random `setup_key` and `sync_token`.
3. Open **https://auragrandstay.in/ledger/setup.php**, enter the setup key, your name and a PIN, and
   (optional) upload `madurai-ledger.json` / `chennai-ledger.json` to bring over the existing data.
4. **Delete `setup.php`** from the server, then sign in at https://auragrandstay.in/ledger/.

`app.html` is generated from `../stay-ledger/stay-ledger.html` by `python3 ledger/build_app.py`.
The daily booking sync can write through `api.php?action=sync_write&city=…` with the `sync_token`.

## Free alternative for the website only
Netlify / Cloudflare Pages can host the website for free (drag this folder in and add the domain),
but they can't run the ledger, which needs PHP + MySQL.
