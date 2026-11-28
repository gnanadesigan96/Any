# Stay Ledger

Booking dashboard for the service apartments (Airbnb, Booking.com, Agoda, MaduraiHotels.net, direct).

- `stay-ledger.html` – source of the published claude.ai artifact page (data lives in the artifact's database).
- `ical_sync.py` – fetches each listing's iCal export link and prepares the database writes. Run by a Claude scheduled task:

```
python3 ical_sync.py --sync sync.json --versions versions.json --schedule "Every 3 hours" --out writes.json
```

`sync.json` is the page's `config/sync` document; `writes.json` is applied with an ArtifactData batch.
