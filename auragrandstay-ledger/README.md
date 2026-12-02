# Aura Grand Stay ledger · ledger.auragrandstay.in

Private booking ledger with its own sign-in, separate from the public website.

- **Sign-in:** username + 6-digit PIN. *Forgot PIN* emails a temporary PIN (valid 1 hour; the current PIN
  keeps working, so nobody can lock a person out); anyone signing in with a temporary PIN must choose their own. *Change PIN* asks for the current PIN.
  Five wrong PINs lock a username for 15 minutes; too many failures from one address are blocked too.
- **Roles:** Admin (everything), Manager (view + add/edit bookings and expenses), Viewer (view only).
- **Access:** all properties, whole cities, or single properties. The server only ever sends a person the
  properties they may see, and refuses changes outside them.
- **Admin area:** people & access, temporary PINs, mail sync (mailboxes + schedules), listing matching,
  emails needing review, email settings for PINs, activity log.
- **Mail sync:** reads Airbnb confirmation, cancellation and payout emails over IMAP (Gmail app password)
  on each mailbox's schedule, and updates bookings, the Airbnb fee and the 5% tax. Calendar (iCal) links
  refresh every 3 hours.

## Put it live on Hostinger (Premium plan)

1. **Subdomain:** hPanel → Domains → Subdomains → create `ledger` for auragrandstay.in. Note its folder.
2. **Upload:** File Manager → that folder → upload `auragrandstay-ledger-upload.zip` → Extract.
3. **Database:** hPanel → Databases → MySQL Databases → create a database + user.
4. **Config:** copy `config.sample.php` to `config.php` (or, safer, to `ledger-config.php` one folder *above*
   the subdomain folder) and fill in the database details and a long `setup_key`.
5. **SSL:** hPanel → Security → SSL → make sure the ledger subdomain has a certificate.
6. **Setup:** open `https://ledger.auragrandstay.in/setup.php`. If it shows a `secret_key` line, paste it into
   the config and reload. Enter the setup key, your name, username, email and PIN, and upload
   `madurai-ledger.json` to bring over the existing data.
7. **Delete `setup.php`** from the server, then sign in at `https://ledger.auragrandstay.in`.
8. **Scheduled sync:** hPanel → Advanced → Cron Jobs → every 15 minutes, command
   `/usr/bin/php /home/<your-user>/domains/auragrandstay.in/public_html/ledger/cron.php`
   (use the real path of the subdomain folder, shown in File Manager).
9. **Mail:** Admin → Mail sync → add the mailbox (Gmail app password) and pick a schedule; match each
   property to its Airbnb listing link.
10. **Email for PINs (free, Gmail):** on auragrandstay@gmail.com turn on 2-Step Verification, create an app password at
    myaccount.google.com/apppasswords, then Admin → Email for PINs: paste it (smtp.gmail.com, port 465, SSL are
    pre-filled) and send a test. Until then, temporary PINs are shown to the admin to pass on.

## Development

- `python3 auragrandstay-ledger/build_app.py` rebuilds `app.html` from `stay-ledger/stay-ledger.html`.
- `php auragrandstay-ledger/tests/run_tests.php` runs the tests (SQLite, sample emails in `tests/fixtures`).
