#!/usr/bin/env python3
"""Make new ledger PIN hashes for index.html.

Usage:  python3 set_pins.py MASTER MADURAI CHENNAI     e.g.  python3 set_pins.py 4821 3307 9150
Paste the printed lines over the `ledger:` block in index.html (inside SITE).
"""
import hashlib, sys
if len(sys.argv) != 4 or not all(p.isdigit() and len(p) == 4 for p in sys.argv[1:]) or len(set(sys.argv[1:])) != 3:
    sys.exit("Give three different 4-digit PINs: master, madurai, chennai")
h = lambda p: hashlib.sha256(("auragrandstay:" + p).encode()).hexdigest()
m, md, ch = sys.argv[1:]
print("  ledger: {")
print(f'    master:  {{ hash:"{h(m)}", cities:["Madurai","Chennai"] }},')
print(f'    madurai: {{ hash:"{h(md)}", cities:["Madurai"] }},')
print(f'    chennai: {{ hash:"{h(ch)}", cities:["Chennai"] }},')
print("  },")
