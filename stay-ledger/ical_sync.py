#!/usr/bin/env python3
"""Fetch Airbnb / Booking.com iCal calendars and prepare database writes for the Stay Ledger page.

Input  --sync      JSON of the page's config/sync document: {"feeds": [{"id", "channel", "unitId", "url"}]}
       --versions  optional JSON {"icalfeeds/<feedId>": version, "config/syncstatus": version}
                   (current document versions, so the writes are accepted as updates)
       --schedule  text shown on the page, e.g. "Every 3 hours"
Output --out       JSON list of ArtifactData batch writes (one per reachable feed + one status document)

Feeds that fail to download are reported in the status document and their previous data is left untouched.
Standard library only.
"""
import argparse
import datetime as dt
import hashlib
import json
import re
import sys
import urllib.request

UA = "Mozilla/5.0 (compatible; StayLedgerSync/1.0)"


def fetch(url, timeout=30):
    req = urllib.request.Request(url, headers={"User-Agent": UA, "Accept": "text/calendar,*/*"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return r.read().decode("utf-8", errors="replace")


def unfold(text):
    # RFC 5545: lines beginning with a space or tab continue the previous line.
    return re.sub(r"\r?\n[ \t]", "", text).splitlines()


def parse_date(value):
    m = re.match(r"(\d{4})(\d{2})(\d{2})", value.strip())
    return f"{m.group(1)}-{m.group(2)}-{m.group(3)}" if m else None


def unescape(v):
    return v.replace("\\n", "\n").replace("\\N", "\n").replace("\\,", ",").replace("\\;", ";").replace("\\\\", "\\")


def parse_ics(text):
    events, cur = [], None
    for line in unfold(text):
        if line == "BEGIN:VEVENT":
            cur = {}
        elif line == "END:VEVENT":
            if cur is not None:
                events.append(cur)
            cur = None
        elif cur is not None and ":" in line:
            key, _, val = line.partition(":")
            cur[key.split(";")[0].upper()] = unescape(val)
    return events


def to_stays(feed, events):
    stays = []
    channel = feed.get("channel", "")
    for e in events:
        summary = e.get("SUMMARY", "").strip()
        desc = e.get("DESCRIPTION", "")
        ci, co = parse_date(e.get("DTSTART", "")), parse_date(e.get("DTEND", ""))
        if not ci or not co or co <= ci:
            continue
        # Airbnb marks real reservations "Reserved"; "Airbnb (Not available)" is a host block or a
        # blocked buffer night, so it is skipped. Booking.com marks everything "CLOSED - Not available".
        if channel == "Airbnb" and "reserved" not in summary.lower():
            continue
        uid = e.get("UID") or f"{ci}-{co}-{summary}"
        stay = {
            "id": "ical-" + re.sub(r"[^A-Za-z0-9_-]", "_", feed["id"]) + "-" + hashlib.sha1(uid.encode()).hexdigest()[:12],
            "checkIn": ci,
            "checkOut": co,
            "summary": summary[:80],
        }
        link = re.search(r"https://\S+/reservations/details/([A-Z0-9]+)", desc)
        if link:
            stay["link"] = link.group(0)
            stay["ref"] = link.group(1)
        phone = re.search(r"Last 4 Digits\)?:\s*(\d{4})", desc)
        if phone:
            stay["phoneLast4"] = phone.group(1)
        stays.append(stay)
    stays.sort(key=lambda s: s["checkIn"])
    return stays


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--sync", required=True)
    ap.add_argument("--versions")
    ap.add_argument("--schedule", default="")
    ap.add_argument("--out", required=True)
    a = ap.parse_args()

    feeds = json.load(open(a.sync)).get("feeds", [])
    versions = json.load(open(a.versions)) if a.versions else {}
    now = dt.datetime.now(dt.timezone.utc).replace(microsecond=0).isoformat().replace("+00:00", "Z")

    writes, results = [], {}
    for f in feeds:
        if not f.get("id") or not str(f.get("url", "")).startswith("https://"):
            continue
        try:
            stays = to_stays(f, parse_ics(fetch(f["url"])))
        except Exception as exc:  # report, keep last good data
            results[f["id"]] = {"ok": False, "error": f"{type(exc).__name__}: {exc}"[:200]}
            print(f"FAIL {f.get('channel')} {f['id']}: {exc}", file=sys.stderr)
            continue
        w = {"op": "set", "collection": "icalfeeds", "doc_id": f["id"],
             "data": {"channel": f.get("channel", ""), "unitId": f.get("unitId", ""), "fetchedAt": now, "events": stays}}
        if versions.get(f"icalfeeds/{f['id']}"):
            w["if_version"] = versions[f"icalfeeds/{f['id']}"]
        writes.append(w)
        results[f["id"]] = {"ok": True, "events": len(stays)}
        print(f"OK   {f.get('channel')} {f['id']}: {len(stays)} stays")

    status = {"op": "set", "collection": "config", "doc_id": "syncstatus",
              "data": {"lastRun": now, "schedule": a.schedule, "feeds": results}}
    if versions.get("config/syncstatus"):
        status["if_version"] = versions["config/syncstatus"]
    writes.append(status)
    json.dump(writes, open(a.out, "w"), indent=1)
    print(f"Wrote {len(writes)} writes to {a.out}")


if __name__ == "__main__":
    main()
