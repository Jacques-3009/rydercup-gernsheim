// Baut die Strato-Version der Rydercup-App:  node strato/build.js
// Ergebnis: strato/upload/ (Dateien für den Webspace, per FTP in den App-Ordner)
// Optional: strato/install-defaults.json ({"DB_HOST": "...", "DB_NAME": "...", "DB_USER": "..."}) füllt das
// Installationsformular vor. Diese Datei und die Ausgaben werden nicht ins Git-Repository übernommen.
"use strict";
const fs = require("fs"), path = require("path");
// optional: anderer Ausgabeordner als erstes Argument (z. B. zum Testen)
const root = path.resolve(__dirname, ".."), src = path.join(__dirname, "src"), out = process.argv[2] ? path.resolve(process.argv[2]) : path.join(__dirname, "upload");

// Ausgabeordner nicht löschen (auf dem Netzlaufwerk ist er oft in FileZilla/Explorer geöffnet), nur seine Dateien ersetzen
fs.mkdirSync(out, {recursive: true});
for (const f of fs.readdirSync(out)) fs.rmSync(path.join(out, f), {recursive: true, force: true});

// 1) App-Seite aus der claude.ai-Version ableiten
let html = fs.readFileSync(path.join(root, "rydercup-gernsheim.html"), "utf8");
const swaps = [
  // claude.ai ergänzt das Seitengerüst selbst; auf dem eigenen Server braucht die Seite es ausdrücklich (sonst 980 px breit auf dem Handy)
  ['<title>Rydercup Gernsheim</title>\n<meta name="claude:viewport-fit-sides" content="cover">',
   '<!doctype html>\n<html lang="de">\n<head>\n<meta charset="utf-8">\n<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">\n<meta name="theme-color" content="#0b1a21">\n<title>Rydercup Gernsheim</title>\n' +
   '<link rel="icon" href="favicon.ico" sizes="any">\n<link rel="icon" type="image/png" sizes="192x192" href="icon-192.png">\n<link rel="apple-touch-icon" href="apple-touch-icon.png">\n<link rel="manifest" href="manifest.webmanifest">\n' +
   '<meta name="apple-mobile-web-app-title" content="Rydercup">\n<meta name="application-name" content="Rydercup Gernsheim">\n<meta name="mobile-web-app-capable" content="yes">\n<meta name="apple-mobile-web-app-capable" content="yes">'],
  ['<script>\n"use strict";', '<script src="rc-runtime.js"></script>\n<script>\n"use strict";'],
  ["zum Scoren bitte bei claude.ai anmelden.", "zum Scoren bitte oben rechts anmelden (oder registrieren)."],
  [" Wichtig: Scorer und Admins brauchen beim Teilen der App mindestens Bearbeitungsrechte („Kann verwenden“), Spieler reicht Ansehen.",
   " Jeder braucht dafür ein eigenes Konto (oben „Registrieren“); Konten und Kennwörter verwaltest du oben unter „Konten“."],
];
html = html.replace(/\r\n/g, "\n");
for (const [a, b] of swaps) {
  if (!html.includes(a)) throw new Error("Textstelle nicht gefunden: " + a.slice(0, 60));
  html = html.split(a).join(b);
}
const blobs = html.split("/_blob/").length - 1;
if (blobs < 3) throw new Error("Logo-Pfade nicht gefunden");
html = html.split("/_blob/").join("blob.php?id=");
fs.writeFileSync(path.join(out, "index.html"), html);

// 2) Server-Dateien kopieren, Installationsformular vorbelegen
let defs = {};
try { defs = JSON.parse(fs.readFileSync(path.join(__dirname, "install-defaults.json"), "utf8")); } catch (e) {}
const phpStr = s => String(s).replace(/\\/g, "\\\\").replace(/'/g, "\\'");
for (const f of fs.readdirSync(src)) {
  let t = fs.readFileSync(path.join(src, f));
  if (f === "install.php") {
    t = t.toString("utf8");
    for (const k of ["DB_HOST", "DB_NAME", "DB_USER"]) if (defs[k]) t = t.split("'{{" + k + "}}'").join("'" + phpStr(defs[k]) + "'");
  }
  fs.writeFileSync(path.join(out, f), t);
}
console.log("Gebaut:", fs.readdirSync(out).join(", "), "| Logo-Pfade ersetzt:", blobs, "| Vorbelegung:", Object.keys(defs).join(", ") || "keine");
