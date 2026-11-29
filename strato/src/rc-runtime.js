/* Rydercup Gernsheim – Laufzeit für den eigenen Webserver (Strato)
   Stellt der App dieselbe Schnittstelle bereit wie claude.ai (window.claude.use("db" | "user" | "assets")),
   aber mit eigener MySQL-Datenbank über api.php. Live-Aktualisierung per Abruf alle paar Sekunden.
   Dazu: Anmelde-Leiste ganz oben (Anmelden, Registrieren, Kennwort ändern, Konten verwalten, Abmelden). */
(function () {
  "use strict";
  const API = "api.php";
  const POLL_MS = 3000, POLL_HIDDEN_MS = 15000;

  async function call(a, body, raw) {
    const url = API + "?a=" + a;
    const opt = body === undefined
      ? {credentials: "same-origin", cache: "no-store", headers: {"X-RC": "1"}}
      : {method: "POST", credentials: "same-origin", cache: "no-store",
         headers: {"X-RC": "1", "Content-Type": raw ? (body.type || "application/octet-stream") : "application/json"},
         body: raw ? body : JSON.stringify(body)};
    let r, j = null;
    try { r = await fetch(url, opt); } catch (e) { const er = new Error("Keine Verbindung zum Server."); er.code = "unavailable"; throw er; }
    try { j = await r.json(); } catch (e) {}
    if (!r.ok || !j || j.ok === false) {
      const er = new Error((j && j.error) || ("Serverfehler " + r.status)); er.code = (j && j.code) || "unavailable"; throw er;
    }
    return j;
  }

  /* ---------- Sitzung ---------- */
  const session = call("me").catch(e => ({error: e}));

  /* ---------- Datenbank mit Live-Abruf ---------- */
  const cache = {};               // coll -> Map(id -> data)
  let rev = 0, perm = "", readable = null, firstDone = false, timer = null, busy = false;
  const listeners = new Set();
  const pending = {};             // "coll/id" -> Anzahl laufender Schreibvorgänge
  const copy = o => o == null ? o : JSON.parse(JSON.stringify(o));
  const coll = c => cache[c] || (cache[c] = new Map());

  function collSnap(c) {
    const docs = [...coll(c).entries()].map(([id, d]) => ({id, exists: true, data: () => copy(d)}));
    return {docs, size: docs.length, empty: !docs.length, metadata: {fromCache: false, hasPendingWrites: false}, forEach: f => docs.forEach(f)};
  }
  function docSnap(c, id) {
    const d = coll(c).get(id);
    return {id, exists: d !== undefined, data: () => copy(d), metadata: {fromCache: false, hasPendingWrites: false}};
  }
  function fire(l) {
    if (readable && !readable.includes(l.c)) {
      if (!l.denied) { l.denied = true; if (l.err) { const e = new Error("Keine Leserechte."); e.code = "permission_denied"; try { l.err(e); } catch (x) { console.error(x); } } }
      return;
    }
    l.denied = false;
    try { l.cb(l.id === undefined ? collSnap(l.c) : docSnap(l.c, l.id)); } catch (x) { console.error(x); }
  }
  function notify(changed) {
    for (const l of listeners) if (changed === true || changed.has(l.c)) fire(l);
  }
  async function poll() {
    clearTimeout(timer); timer = null;
    if (busy) return; busy = true;
    try {
      const j = await call("poll&since=" + rev + "&perm=" + encodeURIComponent(perm));
      const changed = new Set();
      if (j.reset) { for (const c of Object.keys(cache)) { if (coll(c).size) changed.add(c); cache[c] = new Map(); } }
      const permChanged = j.perm !== perm;
      perm = j.perm; readable = j.read;
      for (const x of j.docs) {
        if (pending[x.c + "/" + x.i]) continue;      // eigener Schreibvorgang läuft noch – dessen Antwort gilt
        if (x.d == null) coll(x.c).delete(x.i); else coll(x.c).set(x.i, x.d);
        changed.add(x.c);
      }
      rev = j.rev;
      if (!firstDone || permChanged) { firstDone = true; notify(true); } else if (changed.size) notify(changed);
      setStatus(true);
    } catch (e) {
      setStatus(false, e);
    } finally {
      busy = false;
      timer = setTimeout(poll, document.hidden ? POLL_HIDDEN_MS : POLL_MS);
    }
  }
  document.addEventListener("visibilitychange", () => { if (!document.hidden) poll(); });

  function listen(l) {
    listeners.add(l);
    if (firstDone) Promise.resolve().then(() => { if (listeners.has(l)) fire(l); });
    return () => listeners.delete(l);
  }
  async function write(c, id, data) {
    const k = c + "/" + id;
    pending[k] = (pending[k] || 0) + 1;
    try {
      const j = await call(data == null ? "del" : "set", data == null ? {c, i: id} : {c, i: id, d: data});
      if (data == null) coll(c).delete(id); else coll(c).set(id, j.d != null ? j.d : copy(data));
    } finally {
      if (!--pending[k]) delete pending[k];
      clearTimeout(timer); timer = setTimeout(poll, 250);
    }
  }
  function docRef(c, id) {
    return {
      id,
      set: d => write(c, id, copy(d)),
      update: d => write(c, id, {...(copy(coll(c).get(id)) || {}), ...copy(d)}),
      delete: () => write(c, id, null),
      get: async () => docSnap(c, id),
      onSnapshot: (cb, err) => listen({c, id, cb, err})
    };
  }
  const db = {
    collection: c => ({doc: id => docRef(c, id), onSnapshot: (cb, err) => listen({c, cb, err}), get: async () => collSnap(c)}),
    doc: path => { const [c, id] = String(path).split("/"); return docRef(c, id); }
  };

  /* ---------- Benutzer und Dateien ---------- */
  let me = null;
  const user = {
    id: async () => me ? me.id : null,
    isOwner: async () => !!(me && me.owner),
    can: async p => p === "data.write" ? !!me : true,
    profiles: async ids => (await call("profiles", {ids})).profiles || {}
  };
  const assets = {
    upload: async (blob, kind) => { const j = await call("upload" + (kind === "photo" ? "&k=photo" : ""), blob, true); return {id: j.id, url: j.url}; },
    remove: async id => call("assetdel", {id})
  };

  window.claude = {
    use: async name => {
      const s = await session;
      if (s.error) { showProblem(s.error); throw s.error; }
      me = s.user; renderBar(s);
      if (name === "db") { if (!timer && !busy && !firstDone) poll(); return db; }
      if (name === "user") return user;
      if (name === "assets") return assets;
      throw new Error("Unbekannte Funktion: " + name);
    }
  };

  /* ---------- Anmelde-Leiste und Dialoge ---------- */
  const css = `
  .rc-acct{background:#0b1a21;color:#c9d6db;font:600 13px/1.2 "Source Sans 3","Segoe UI",Arial,sans-serif;border-bottom:1px solid #24414d}
  .rc-acct .in{max-width:1100px;margin:0 auto;padding:6px 16px;display:flex;gap:8px;align-items:center;justify-content:flex-end;flex-wrap:wrap}
  .rc-acct .rc-who{margin-right:auto;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .rc-acct .rc-who b{color:#fff}
  .rc-acct button{background:transparent;color:#fff;border:1px solid #b8913a;border-radius:999px;padding:5px 12px;font:inherit;cursor:pointer}
  .rc-acct button.pri{background:#b8913a;color:#1b1b1b}
  .rc-acct button:hover{background:#24414d}.rc-acct button.pri:hover{background:#d0a748}
  .rc-acct .dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:#7fae2a;margin-right:6px;vertical-align:1px}
  .rc-acct .dot.off{background:#d7191c}
  dialog.rc-dlg{border:0;border-radius:12px;padding:0;width:min(440px,calc(100vw - 32px));color:#15262b;background:#fff;box-shadow:0 20px 60px rgba(0,0,0,.35)}
  dialog.rc-dlg.wide{width:min(760px,calc(100vw - 32px))}
  dialog.rc-dlg::backdrop{background:rgba(11,26,33,.6)}
  .rc-dlg form,.rc-dlg .body{padding:18px 20px 20px;display:flex;flex-direction:column;gap:12px;font:15px/1.4 "Source Sans 3","Segoe UI",Arial,sans-serif}
  .rc-dlg h2{margin:0;font:800 22px/1 "Barlow Condensed","Arial Narrow",Arial,sans-serif;text-transform:uppercase;letter-spacing:.02em;color:#0b1a21;border-left:5px solid #b8913a;padding-left:10px}
  .rc-dlg label{display:flex;flex-direction:column;gap:4px;font-weight:600}
  .rc-dlg label small{font-weight:400;color:#5b6d70}
  .rc-dlg input{padding:9px 10px;border:1px solid #b9c6c4;border-radius:6px;font:inherit}
  .rc-dlg .acts{display:flex;gap:8px;justify-content:flex-end;flex-wrap:wrap;margin-top:4px}
  .rc-dlg .acts button,.rc-dlg .mini{border:1px solid #142b36;background:#fff;color:#142b36;border-radius:8px;padding:9px 16px;font:700 15px/1 inherit;font-family:inherit;cursor:pointer}
  .rc-dlg .acts button.pri{background:#142b36;color:#fff}
  .rc-dlg .mini{padding:5px 10px;font-size:13px}
  .rc-dlg .mini.del{border-color:#b3261e;color:#b3261e}
  .rc-dlg .msg{color:#b3261e;font-weight:600;min-height:1em}
  .rc-dlg .msg.ok{color:#3d7a12}
  .rc-dlg .link{background:none;border:0;padding:0;color:#24566b;text-decoration:underline;cursor:pointer;font:inherit;align-self:flex-start}
  .rc-dlg .tblw{overflow-x:auto}
  .rc-dlg table{border-collapse:collapse;width:100%;font-size:14px}
  .rc-dlg th{background:#142b36;color:#dbe8ee;text-align:left;padding:6px 8px;font-size:12px;text-transform:uppercase;letter-spacing:.06em}
  .rc-dlg td{border-bottom:1px solid #d5dedc;padding:6px 8px;vertical-align:middle}
  .rc-dlg .muted{color:#5b6d70;font-size:13px}
  .rc-dlg .row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
  .rc-problem{max-width:1100px;margin:12px auto;padding:12px 16px;background:#fdecea;border:1px solid #b3261e;color:#7a1a14;border-radius:8px;font:600 15px/1.4 "Segoe UI",Arial,sans-serif}
  `;
  const esc = s => String(s == null ? "" : s).replace(/[&<>"']/g, c => ({"&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;"}[c]));
  let bar = null, sess = null;
  function ensureDom() {
    if (bar) return;
    const st = document.createElement("style"); st.textContent = css; document.head.appendChild(st);
    bar = document.createElement("div"); bar.className = "rc-acct"; bar.setAttribute("role", "region"); bar.setAttribute("aria-label", "Konto");
    document.body.insertBefore(bar, document.body.firstChild);
    bar.addEventListener("click", e => {
      const b = e.target.closest("button[data-rc]"); if (!b) return;
      ({login: dlgLogin, register: dlgRegister, pw: dlgChangePw, users: dlgUsers, logout: doLogout})[b.dataset.rc]();
    });
  }
  let online = true;
  function setStatus(ok) { if (online === ok) return; online = ok; if (sess) renderBar(sess); }
  function renderBar(s) {
    sess = s;
    const go = () => {
      ensureDom();
      const u = s.user;
      const st = `<span class="dot${online ? "" : " off"}" title="${online ? "Live verbunden" : "Keine Verbindung – es wird weiter versucht"}"></span>`;
      bar.innerHTML = `<div class="in">${u
        ? `<span class="rc-who">${st}Angemeldet: <b>${esc(u.name)}</b>${u.owner ? " · Haupt-Admin" : ""}</span>
           ${u.owner ? `<button data-rc="users">Konten</button>` : ""}<button data-rc="pw">Kennwort</button><button data-rc="logout">Abmelden</button>`
        : `<span class="rc-who">${st}Gast – Live-Stand ansehen</span>
           ${s.reg && s.reg.open ? `<button data-rc="register">Registrieren</button>` : ""}<button class="pri" data-rc="login">Anmelden</button>`}</div>`;
    };
    if (document.body) go(); else document.addEventListener("DOMContentLoaded", go, {once: true});
  }
  function showProblem(e) {
    const go = () => {
      ensureDom();
      const box = document.createElement("div"); box.className = "rc-problem";
      box.innerHTML = e.code === "not_installed"
        ? `Die App ist auf diesem Server noch nicht eingerichtet. Bitte zuerst <a href="install.php">install.php</a> aufrufen.`
        : `Der Server ist gerade nicht erreichbar (${esc(e.message)}). Bitte die Seite in einem Moment neu laden.`;
      bar.after(box);
    };
    if (document.body) go(); else document.addEventListener("DOMContentLoaded", go, {once: true});
  }

  function dialog(html, wide) {
    const d = document.createElement("dialog"); d.className = "rc-dlg" + (wide ? " wide" : "");
    d.innerHTML = html; document.body.appendChild(d);
    d.addEventListener("close", () => d.remove());
    d.addEventListener("click", e => { if (e.target === d) d.close(); if (e.target.closest("[data-close]")) d.close(); });
    d.showModal();
    const f = d.querySelector("input"); if (f) f.focus();
    return d;
  }
  function formDialog(html, onSubmit) {
    const d = dialog(`<form novalidate>${html}<div class="msg" role="alert"></div><div class="acts"><button type="button" data-close>Abbrechen</button><button type="submit" class="pri">OK</button></div></form>`);
    const f = d.querySelector("form"), msg = d.querySelector(".msg"), ok = d.querySelector("button[type=submit]");
    f.addEventListener("submit", async e => {
      e.preventDefault(); msg.textContent = ""; msg.className = "msg"; ok.disabled = true;
      try { await onSubmit(Object.fromEntries(new FormData(f).entries()), d, msg); }
      catch (er) { msg.textContent = er.message || "Fehler"; }
      finally { ok.disabled = false; }
    });
    return d;
  }
  function dlgLogin() {
    const d = formDialog(`<h2>Anmelden</h2>
      <label>E-Mail-Adresse<input type="email" name="email" autocomplete="username" required></label>
      <label>Kennwort<input type="password" name="pw" autocomplete="current-password" required></label>
      <span class="muted">Kennwort vergessen? Jacques Casez kann dir ein neues Kennwort setzen.</span>
      ${sess && sess.reg && sess.reg.open ? `<button type="button" class="link" data-reg>Noch kein Konto? Jetzt registrieren</button>` : ""}`,
      async v => { await call("login", {email: v.email, pw: v.pw}); location.reload(); });
    d.querySelector("button[type=submit]").textContent = "Anmelden";
    const r = d.querySelector("[data-reg]"); if (r) r.addEventListener("click", () => { d.close(); dlgRegister(); });
  }
  function dlgRegister() {
    const needCode = sess && sess.reg && sess.reg.code;
    const d = formDialog(`<h2>Konto anlegen</h2>
      <label>Vor- und Nachname<small>So, wie du im Kader stehst.</small><input name="name" autocomplete="name" required></label>
      <label>E-Mail-Adresse<input type="email" name="email" autocomplete="username" required></label>
      <label>Kennwort<small>Mindestens 8 Zeichen.</small><input type="password" name="pw" autocomplete="new-password" minlength="8" required></label>
      <label>Kennwort wiederholen<input type="password" name="pw2" autocomplete="new-password" minlength="8" required></label>
      ${needCode ? `<label>Einladungscode<small>Bekommst du von Jacques Casez oder deinem Team-Captain.</small><input name="code" autocomplete="off" required></label>` : ""}`,
      async v => {
        if (v.pw !== v.pw2) throw new Error("Die beiden Kennwörter stimmen nicht überein.");
        await call("register", {name: v.name, email: v.email, pw: v.pw, code: v.code || ""}); location.reload();
      });
    d.querySelector("button[type=submit]").textContent = "Konto anlegen";
  }
  function dlgChangePw() {
    formDialog(`<h2>Kennwort ändern</h2>
      <label>Bisheriges Kennwort<input type="password" name="old" autocomplete="current-password" required></label>
      <label>Neues Kennwort<small>Mindestens 8 Zeichen.</small><input type="password" name="pw" autocomplete="new-password" minlength="8" required></label>
      <label>Neues Kennwort wiederholen<input type="password" name="pw2" autocomplete="new-password" minlength="8" required></label>`,
      async (v, d, msg) => {
        if (v.pw !== v.pw2) throw new Error("Die beiden Kennwörter stimmen nicht überein.");
        await call("changepw", {old: v.old, pw: v.pw}); msg.className = "msg ok"; msg.textContent = "Kennwort geändert."; setTimeout(() => d.close(), 1200);
      });
  }
  async function doLogout() { try { await call("logout", {}); } catch (e) {} location.reload(); }

  async function dlgUsers() {
    const d = dialog(`<div class="body"><h2>Konten</h2><div class="cnt muted">Wird geladen …</div><div class="acts"><button type="button" data-close>Schließen</button></div></div>`, true);
    const box = d.querySelector(".cnt");
    const fmt = t => t ? new Date(t * 1000).toLocaleDateString("de-DE", {day: "2-digit", month: "2-digit", year: "numeric"}) : "–";
    async function load() {
      let j; try { j = await call("users"); } catch (e) { box.textContent = e.message; return; }
      const players = coll("players");
      box.className = "cnt";
      box.innerHTML = `
        <div class="tblw"><table><thead><tr><th>Name</th><th>E-Mail</th><th>Spieler</th><th>Zuletzt</th><th></th></tr></thead><tbody>
        ${j.users.map(u => `<tr><td>${esc(u.name)}${u.owner ? " <span class='muted'>(Haupt-Admin)</span>" : ""}</td><td>${esc(u.email)}</td>
          <td>${u.pid && players.get(u.pid) ? esc(players.get(u.pid).name) : "<span class='muted'>–</span>"}</td><td>${fmt(u.last)}</td>
          <td><div class="row"><button class="mini" data-pw="${esc(u.id)}" data-n="${esc(u.name)}">Kennwort setzen</button>${u.owner ? "" : `<button class="mini del" data-del="${esc(u.id)}" data-n="${esc(u.name)}">Löschen</button>`}</div></td></tr>`).join("")}
        </tbody></table></div>
        <p class="muted">Spieler legen ihr Konto selbst über „Registrieren“ an und wählen danach in der App ihren Namen. Scorer- und Admin-Rechte bestätigst du wie gewohnt im Reiter „Rollen“.</p>
        <form class="regf"><h2 style="font-size:18px">Registrierung</h2>
          <label style="flex-direction:row;align-items:center;gap:8px"><input type="checkbox" name="open" ${j.reg.open ? "checked" : ""}> Neue Konten erlauben</label>
          <label>Einladungscode<small>Leer = ohne Code.</small><input name="code" value="${esc(j.reg.code)}" autocomplete="off"></label>
          <div class="row"><button class="mini" type="submit">Speichern</button><span class="regmsg muted"></span></div></form>
        <h2 style="font-size:18px">Datensicherung</h2>
        <div class="row"><a class="mini" href="api.php?a=export" download style="text-decoration:none">Alle Daten herunterladen (JSON, ohne Galerie-Fotos)</a>
          <a class="mini" href="api.php?a=export&amp;photos=1" download style="text-decoration:none">mit Galerie-Fotos</a></div>`;
      box.querySelector(".regf").addEventListener("submit", async e => {
        e.preventDefault(); const f = e.target; const m = box.querySelector(".regmsg");
        try { await call("regcfg", {open: f.open.checked, code: f.code.value}); m.textContent = "Gespeichert."; if (sess) { sess.reg = {open: f.open.checked, code: !!f.code.value.trim()}; renderBar(sess); } }
        catch (er) { m.textContent = er.message; }
      });
    }
    box.addEventListener("click", async e => {
      const pw = e.target.closest("[data-pw]"), del = e.target.closest("[data-del]");
      if (pw) {
        formDialog(`<h2>Kennwort setzen</h2><p class="muted" style="margin:0">Neues Kennwort für <b>${esc(pw.dataset.n)}</b>. Teile es der Person persönlich mit; sie kann es danach selbst ändern.</p>
          <label>Neues Kennwort<small>Mindestens 8 Zeichen.</small><input type="text" name="pw" autocomplete="off" minlength="8" required></label>`,
          async (v, dd, msg) => { await call("userpw", {id: pw.dataset.pw, pw: v.pw}); msg.className = "msg ok"; msg.textContent = "Kennwort gesetzt."; setTimeout(() => dd.close(), 1200); });
      }
      if (del) {
        if (!confirm(`Konto von ${del.dataset.n} endgültig löschen? Die Zuordnung zum Spieler wird gelöst; der Spieler im Kader bleibt erhalten.`)) return;
        try { await call("userdel", {id: del.dataset.del}); load(); } catch (er) { alert(er.message); }
      }
    });
    load();
  }
})();
