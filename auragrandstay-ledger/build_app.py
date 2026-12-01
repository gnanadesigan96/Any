#!/usr/bin/env python3
"""Build app.html (the ledger screens served after sign-in) from the claude.ai ledger page.

    python3 auragrandstay-ledger/build_app.py

Source: stay-ledger/stay-ledger.html. The build swaps the claude.ai database for this server's
api.php, adds a city switcher, the signed-in person, Admin / Change PIN / Sign out, and hides
what each role may not change. The server enforces the same rules on every request.
"""
import pathlib, sys

HERE = pathlib.Path(__file__).resolve().parent
SRC = HERE.parent / "stay-ledger" / "stay-ledger.html"
s = SRC.read_text()

def r(old, new, count=1):
    global s
    n = s.count(old)
    if n != count:
        sys.exit(f"build_app: expected {count}x, found {n}x: {old[:80]!r}")
    s = s.replace(old, new)

# ---- page shell -------------------------------------------------------------
r('<title>Stay Ledger Madurai</title>\n<meta name="claude:viewport-fit-sides" content="cover">',
  '<!doctype html>\n<html lang="en">\n<head>\n<meta charset="utf-8">\n'
  '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">\n'
  '<meta name="robots" content="noindex,nofollow">\n<title>Aura Grand Stay Ledger</title>')
r('<style>\n', '<style>\nbody{margin:0}\n')
r('</style>\n\n<header class="top">', """.who{display:flex;flex-wrap:wrap;align-items:center;gap:8px;font-size:13px}
.who select{width:auto;min-width:0;padding:5px 8px}
.who form{margin:0}
.who button{padding:5px 10px;font-size:13px}
.who a{font-size:13px;color:var(--ink2)}
.role-pill{font-size:11px;text-transform:uppercase;letter-spacing:.06em;padding:2px 8px;border-radius:99px;background:var(--sunk);color:var(--muted)}
/* managers: no property, rate, calendar or import changes */
.not-admin form#unitForm,.not-admin form#commForm button,.not-admin form#feedForm,.not-admin [data-delunit],
.not-admin [data-delfeed],.not-admin #clearEx,.not-admin a[href="#import"],.not-admin a[href="#sync"]{display:none!important}
.not-admin form#commForm input{pointer-events:none;opacity:.7}
/* viewers: look only */
.viewonly #addBk,.viewonly form#expForm,.viewonly [data-delexp],.viewonly #bkForm button[type=submit],.viewonly #bkDel{display:none!important}
</style>
</head>
<body>
<!--CTX-->

<header class="top">""")
r('<div class="brand"><i></i>Stay Ledger · Madurai</div>',
  '<div class="brand"><i></i>Aura Grand Stay · Ledger</div>\n'
  '      <div class="who"><select id="citySel" aria-label="City"></select><span id="whoName"></span><span class="role-pill" id="whoRole"></span>'
  '<a href="admin.php" id="adminLink" hidden>Admin</a><a href="./?p=change">Change PIN</a>'
  '<form method="post" action="./"><input type="hidden" name="form" value="logout"><input type="hidden" name="csrf" id="logoutCsrf"><button type="submit">Sign out</button></form></div>')
s = s.rstrip() + "\n</body>\n</html>\n"

# ---- data layer: this server instead of claude.ai ----------------------------
r('const DEMO = false; // the demo copy of this page sets true: all rows are sample data',
  r'''const DEMO = false;
const CTX = window.CTX || {name:"", role:"viewer", cities:[], scope:{}, csrf:""};
const CITY = (() => { let c = null; try { c = localStorage.getItem("ags-city"); } catch(e){} return CTX.cities.includes(c) ? c : CTX.cities[0]; })();
async function api(action, params, body){
  const q = new URLSearchParams(Object.assign({action, city: CITY}, params||{}));
  const res = await fetch("api.php?" + q, {method: body ? "POST" : "GET", credentials: "same-origin",
    headers: body ? {"Content-Type":"application/json", "X-CSRF": CTX.csrf} : {}, body: body ? JSON.stringify(body) : undefined});
  if(res.status === 401){ location.reload(); throw {code:"unauthenticated", message:"Please sign in again"}; }
  const j = await res.json().catch(() => ({}));
  if(!res.ok) throw {code: j.code || ("http_" + res.status), message: j.error || res.statusText};
  return j;
}
// Same shape as the claude.ai database the screens were written for: collections, docs, live snapshots (polled).
function makeApiDb(){
  const subs = {coll:{}, doc:{}}; let cache = null, rev = -1, inflight = null;
  const snap = (id, data) => ({id, exists: data != null, data: () => data == null ? undefined : data, metadata:{fromCache:false, hasPendingWrites:false}});
  const docData = (c, id) => { const d = (cache[c]||[]).find(x => x.id === id); return d ? d.data : null; };
  function emit(){
    for(const [c, fns] of Object.entries(subs.coll)){ const docs = (cache[c]||[]).map(d => snap(d.id, d.data)); fns.forEach(f => f.next({docs, size:docs.length, empty:!docs.length, docChanges:()=>[], metadata:{}})); }
    for(const [k, fns] of Object.entries(subs.doc)){ const [c, id] = k.split("/"); fns.forEach(f => f.next(snap(id, docData(c, id)))); }
  }
  function refresh(force){
    if(inflight) return inflight;
    inflight = (async () => {
      try {
        if(!force && cache){ const r = await api("rev"); if(r.rev === rev) return; }
        const r = await api("all"); cache = r.docs; rev = r.rev; emit();
      } catch(e){ if(!cache) [...Object.values(subs.coll), ...Object.values(subs.doc)].forEach(fns => fns.forEach(f => f.error && f.error(e))); }
      finally { inflight = null; }
    })();
    return inflight;
  }
  setInterval(() => { if(document.visibilityState === "visible") refresh(false); }, 20000);
  document.addEventListener("visibilitychange", () => { if(document.visibilityState === "visible") refresh(false); });
  const write = async (op, c, id, data) => { await api(op, {}, {coll:c, id, data}); await refresh(true); };
  const docRef = (c, id) => ({ id,
    get: async () => { if(!cache) await refresh(true); return snap(id, docData(c, id)); },
    set: d => write("set", c, id, d), update: d => write("update", c, id, d), delete: () => write("delete", c, id),
    onSnapshot(next, error){ (subs.doc[c+"/"+id] ||= []).push({next, error}); cache ? next(snap(id, docData(c, id))) : refresh(true); return () => {}; } });
  const newId = () => "d" + Date.now().toString(36) + Math.random().toString(36).slice(2, 6);
  return {
    collection: c => ({ path:c, doc: id => docRef(c, id || newId()),
      add: async d => { const ref = docRef(c, newId()); await ref.set(d); return ref; },
      onSnapshot(next, error){ (subs.coll[c] ||= []).push({next, error}); if(cache) emit(); else refresh(true); return () => {}; } }),
    doc: p => { const [c, id] = p.split("/"); return docRef(c, id); },
  };
}''')
r('''  const timer = setTimeout(()=>{ if(!S.db){ S.err="The booking store did not answer. Check that you are signed in to claude.ai, then reopen this page."; render(); }},10000);
  let db = null;
  try { db = await window.claude?.use?.("db"); } catch(e){}
  if(!db){ clearTimeout(timer); S.err = "Sign in to claude.ai to load and save bookings. Nothing is stored in this browser."; render(); return; }''',
  '''  const timer = setTimeout(()=>{ if(!S.ready.b){ S.err="The ledger server did not answer. Check your connection and reload the page."; render(); }},15000);
  if(!CITY){ clearTimeout(timer); S.err = "Your account has no city yet. Ask your admin to give you access to Madurai or Chennai."; render(); return; }
  const db = makeApiDb();''')

# ---- PDF: a normal browser download on our own site --------------------------
r('''  let dl = null; try { dl = await window.claude?.use?.("downloads"); } catch(e){}''',
  '''  const dl = { save: async ({filename, data}) => { const url = URL.createObjectURL(new Blob([data], {type:"application/pdf"}));
    const a = document.createElement("a"); a.href = url; a.download = filename; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 10000); } };''')
r('return {doc, filename:(DEMO?"stay-ledger-demo-":"stay-ledger-")+monthStart().slice(0,7)+".pdf"};',
  'return {doc, filename:"aura-grand-stay-"+CITY.toLowerCase()+"-ledger-"+monthStart().slice(0,7)+".pdf"};')


# ---- header: city, person, links --------------------------------------------
r('if(DEMO){ document.getElementById("demoRibbon").hidden = false;',
  r"""(() => {
  const sel = document.getElementById("citySel");
  CTX.cities.forEach(c => { const o = document.createElement("option"); o.value = c; o.textContent = c; if(c === CITY) o.selected = true; sel.appendChild(o); });
  if(CTX.cities.length < 2) sel.disabled = true;
  sel.onchange = () => { try { localStorage.setItem("ags-city", sel.value); } catch(e){} location.reload(); };
  document.getElementById("whoName").textContent = CTX.name;
  document.getElementById("whoRole").textContent = {admin:"Admin", manager:"Manager", viewer:"View only"}[CTX.role] || CTX.role;
  document.getElementById("logoutCsrf").value = CTX.csrf;
  if(CTX.role === "admin") document.getElementById("adminLink").hidden = false; else document.body.classList.add("not-admin");
  if(CTX.role === "viewer") document.body.classList.add("viewonly");
  const sc = CTX.scope && CTX.scope[CITY];
  if(Array.isArray(sc)) document.getElementById("whoName").title = "You can see: " + sc.join(", ");
  if(CTX.flash) setTimeout(() => toast(CTX.flash), 300);
  document.title = "Ledger · " + (CITY || "") + " · Aura Grand Stay";
})();
if(DEMO){ document.getElementById("demoRibbon").hidden = false;""")
r('${st?.lastRun?"Claude scheduled task":"runs as a Claude scheduled task"}', '${st?.lastRun?"server sync":"refreshes every 3 hours on the server"}')

out = HERE / "app.html"
out.write_text(s)
print(f"wrote {out} ({len(s)} bytes)")
