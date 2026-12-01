#!/usr/bin/env python3
"""Build ledger/app.html (the screens served after sign-in) from the claude.ai ledger page.

    python3 auragrandstay-site/ledger/build_app.py

Source: stay-ledger/stay-ledger.html. The build swaps the claude.ai database for this server's
api.php, adds a city switcher, the signed-in person and sign-out, a People tab for the owner,
and hides editing for view-only people.
"""
import pathlib, sys

HERE = pathlib.Path(__file__).resolve().parent
SRC = HERE.parent.parent / "stay-ledger" / "stay-ledger.html"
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
r('</style>\n\n<header class="top">', '''.who{display:flex;align-items:center;gap:8px;font-size:13px}
.who select{width:auto;min-width:0;padding:5px 8px}
.who form{margin:0}
.who button{padding:5px 10px;font-size:13px}
.role-pill{font-size:11px;text-transform:uppercase;letter-spacing:.06em;padding:2px 8px;border-radius:99px;background:var(--sunk);color:var(--muted)}
.viewonly #addBk,.viewonly form#expForm,.viewonly form#unitForm,.viewonly form#commForm button,.viewonly form#feedForm,
.viewonly [data-delexp],.viewonly [data-delunit],.viewonly [data-delfeed],.viewonly #clearEx,.viewonly #bkForm button[type=submit],
.viewonly #bkDel,.viewonly a[href="#import"]{display:none!important}
.people-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}
.chk{display:flex;align-items:center;gap:6px;font-size:14px}
.chk input{width:auto}
</style>
</head>
<body>
<!--CTX-->

<header class="top">''')
r('<div class="brand"><i></i>Stay Ledger · Madurai</div>',
  '<div class="brand"><i></i>Aura Grand Stay · Ledger</div>\n'
  '      <div class="who"><select id="citySel" aria-label="City"></select><span id="whoName"></span><span class="role-pill" id="whoRole"></span>'
  '<form method="post" action="./"><input type="hidden" name="form" value="logout"><input type="hidden" name="csrf" id="logoutCsrf"><button type="submit">Sign out</button></form></div>')
r('      <a href="#setup">Units &amp; channels</a>\n',
  '      <a href="#setup">Units &amp; channels</a>\n      <a href="#people" id="peopleTab" hidden>People</a>\n')
s = s.rstrip() + "\n</body>\n</html>\n"

# ---- data layer: this server instead of claude.ai ----------------------------
r('const DEMO = false; // the demo copy of this page sets true: all rows are sample data',
  r'''const DEMO = false;
const CTX = window.CTX || {name:"", role:"viewer", cities:[], csrf:""};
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
  if(!CITY){ clearTimeout(timer); S.err = "Your account has no city yet. Ask the owner to give you access to Madurai or Chennai."; render(); return; }
  const db = makeApiDb();''')

# ---- PDF: a normal browser download on our own site --------------------------
r('''  let dl = null; try { dl = await window.claude?.use?.("downloads"); } catch(e){}''',
  '''  const dl = { save: async ({filename, data}) => { const url = URL.createObjectURL(new Blob([data], {type:"application/pdf"}));
    const a = document.createElement("a"); a.href = url; a.download = filename; document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(url), 10000); } };''')
r('return {doc, filename:(DEMO?"stay-ledger-demo-":"stay-ledger-")+monthStart().slice(0,7)+".pdf"};',
  'return {doc, filename:"aura-grand-stay-"+CITY.toLowerCase()+"-ledger-"+monthStart().slice(0,7)+".pdf"};')

# ---- views: People (owner) ------------------------------------------------
r('view = ["overview","calendar","bookings","daily","expenses","sync","import","setup"].includes(h) ? h : "overview";',
  'view = ["overview","calendar","bookings","daily","expenses","sync","import","setup"].concat(CTX.role==="owner"?["people"]:[]).includes(h) ? h : "overview";')
r('import:vImport, setup:vSetup}[view])();', 'import:vImport, setup:vSetup, people:vPeople}[view])();')
r('// ---------- bindings ----------', r'''// ---------- people (owner only) ----------
let people = null, peopleErr = null, editingPerson = null;
async function loadPeople(){ try { people = (await api("users")).users; peopleErr = null; } catch(e){ peopleErr = e.message || e.code; } render(); }
function vPeople(){
  if(people === null && !peopleErr){ loadPeople(); return `<div class="empty">Loading people…</div>`; }
  if(peopleErr) return `<div class="panel warnbox">${esc(peopleErr)}</div>`;
  const p = editingPerson ? people.find(x => x.id === editingPerson) : null;
  const roleLabel = {owner:"Owner · everything", editor:"Can view and add entries", viewer:"View only"};
  const rows = people.map(x => `<tr><td><b>${esc(x.name)}</b>${x.me?' <span class="muted small">(you)</span>':""}</td><td>${x.cities.map(esc).join(", ")}</td><td>${esc(roleLabel[x.role]||x.role)}</td>
    <td class="small muted">${x.last_login? new Date(x.last_login*1000).toLocaleString("en-IN",{dateStyle:"medium",timeStyle:"short"}) : "Never"}${x.locked_until*1000>Date.now()?' · <span style="color:var(--bad)">locked</span>':""}</td>
    <td><button class="icon" data-editp="${x.id}">Edit</button> ${x.me?"":`<button class="icon danger" data-delp="${x.id}">Remove</button>`}</td></tr>`).join("");
  return `<section class="sec"><div class="sechead"><h2>People</h2><span class="small muted">Each person signs in at this page with their name and PIN.</span></div>
  <div class="tbl"><table><thead><tr><th>Name</th><th>Cities</th><th>Access</th><th>Last sign-in</th><th></th></tr></thead><tbody>${rows}</tbody></table></div></section>
  <section class="panel sec"><h3>${p ? "Edit " + esc(p.name) : "Add a person"}</h3>
  <form id="personForm" class="form">
    <label class="f">Name<input id="pName" required maxlength="60" value="${esc(p?p.name:"")}"></label>
    <label class="f">${p ? "New PIN (leave empty to keep)" : "PIN (4–8 digits)"}<input id="pPin" inputmode="numeric" pattern="\\d{4,8}" maxlength="8" ${p?"":"required"}></label>
    <label class="f">Access<select id="pRole">${["editor","viewer","owner"].map(r=>`<option value="${r}"${(p?p.role:"editor")===r?" selected":""}>${roleLabel[r]}</option>`).join("")}</select></label>
    <div class="f wide"><span class="small muted">Cities</span><div class="row">${["Madurai","Chennai"].map(c=>`<label class="chk"><input type="checkbox" class="pCity" value="${c}"${(p?p.cities.includes(c):true)?" checked":""}>${c}</label>`).join("")}</div></div>
    <div class="wide row"><button class="pri" type="submit">${p ? "Save changes" : "Add person"}</button>${p?'<button type="button" id="pCancel">Cancel</button>':""}
      <span class="small muted">Share the name and PIN with them privately. Five wrong PINs lock that name for 15 minutes.</span></div>
  </form></section>`;
}
function bindPeople(){
  document.querySelectorAll("[data-editp]").forEach(b => b.onclick = () => { editingPerson = +b.dataset.editp; render(); });
  document.querySelectorAll("[data-delp]").forEach(b => { let armed = false; b.onclick = async () => {
    if(!armed){ armed = true; b.textContent = "Confirm"; return; }
    try { await api("user_delete", {}, {id:+b.dataset.delp}); toast("Removed"); people = null; render(); } catch(e){ toast(e.message||e.code); } }; });
  const c = $("#pCancel"); if(c) c.onclick = () => { editingPerson = null; render(); };
  if(!$("#personForm")) return;
  $("#personForm").addEventListener("submit", async e => {
    e.preventDefault();
    const body = {id: editingPerson || 0, name: $("#pName").value.trim(), pin: $("#pPin").value.trim(), role: $("#pRole").value,
      cities: [...document.querySelectorAll(".pCity:checked")].map(x => x.value)};
    try { await api("user_save", {}, body); toast(editingPerson ? "Saved" : "Person added"); editingPerson = null; people = null; render(); }
    catch(err){ toast(err.message || err.code); }
  });
}

// ---------- bindings ----------''')
r('function bind(){\n', 'function bind(){\n  if(view==="people") bindPeople();\n')

# ---- header: city, person, sign out ---------------------------------------
r('if(DEMO){ document.getElementById("demoRibbon").hidden = false;',
  r'''(() => {
  const sel = document.getElementById("citySel");
  CTX.cities.forEach(c => { const o = document.createElement("option"); o.value = c; o.textContent = c; if(c === CITY) o.selected = true; sel.appendChild(o); });
  if(CTX.cities.length < 2) sel.disabled = true;
  sel.onchange = () => { try { localStorage.setItem("ags-city", sel.value); } catch(e){} location.reload(); };
  document.getElementById("whoName").textContent = CTX.name;
  document.getElementById("whoRole").textContent = {owner:"Owner", editor:"Can edit", viewer:"View only"}[CTX.role] || CTX.role;
  document.getElementById("logoutCsrf").value = CTX.csrf;
  if(CTX.role === "owner") document.getElementById("peopleTab").hidden = false;
  if(CTX.role === "viewer") document.body.classList.add("viewonly");
  document.title = "Ledger · " + (CITY || "") + " · Aura Grand Stay";
})();
if(DEMO){ document.getElementById("demoRibbon").hidden = false;''')

out = HERE / "app.html"
out.write_text(s)
print(f"wrote {out} ({len(s)} bytes)")
