# Rydercup Gernsheim

App für den jährlichen Rydercup im GC Gernsheim (Parkland-Platz): **Team Germany gegen Team International**.

- **Live-App:** https://claude.ai/artifact/5mbAZB4iDfTkPnhkAWShki (claude.ai-Artefakt; Daten liegen in der Artefakt-Datenbank, nicht in diesem Repository)
- **Spieltag 2027:** Samstag, 18.09.2027 – vormittags Chapman-Vierer ab 08:20 Uhr (4 Flights), nachmittags Einzel ab 13:30 Uhr (4 Flights mit je 2 Matches)

## Dateien

| Datei | Inhalt |
|---|---|
| `rydercup-gernsheim.html` | Die App (eine Datei, wird als claude.ai-Artefakt veröffentlicht) |
| `anleitung/` | HTML-Vorlagen der Kurzanleitungen und gemeinsames `style.css` |
| `Rydercup-Kurzanleitung-Admins.pdf` | Kurzanleitung für Admins |
| `Rydercup-Kurzanleitung-Spieler-Scorer.pdf` | Kurzanleitung für Spieler und Scorer |

## Regeln in der App

- **Spielvorgabe (SVG)** automatisch aus dem HCPI: HCPI × Slope / 113 + (CR − Par), gerundet – Herren gelb: CR 68,9 · Slope 120 · Par 72.
- **Chapman-Vierer:** Team-Vorgabe = RUNDEN(SVG besserer HCPI × 0,6 + SVG schlechterer HCPI × 0,4; 0); die Differenz erhält das Team mit der höheren Vorgabe.
- **Einzel:** 100 % der Differenz der Spielvorgaben.
- Vorgabeschläge nach der Hcp-Reihenfolge der Scorekarte (Loch 1–18).
- Sieg 1 Punkt, geteilt ½ Punkt; bei Gleichstand gewinnt der Vorjahressieger im Stechen.
- Rollen: Spieler, Scorer (nur eigener Flight), Admin; Haupt-Admin ist der Besitzer der App (Jacques Casez).

## Strato-Version (eigener Webspace, PHP + MySQL)

Die gleiche App läuft auch ohne claude.ai auf einem eigenen Webspace. Dabei ersetzt `strato/src/rc-runtime.js` die claude.ai-Schnittstelle (`window.claude.use("db" | "user" | "assets")`) durch eine eigene PHP-API mit MySQL. Spieler melden sich mit E-Mail und Kennwort an, und die Live-Daten werden alle 3 Sekunden abgerufen.

| Datei | Inhalt |
|---|---|
| `strato/src/api.php` | JSON-API: Anmeldung, Registrierung (mit Einladungscode), Live-Abruf, Schreiben mit Rechteprüfung, Logos, Konten, Sicherung |
| `strato/src/lib.php` | Datenbank, Rollenlogik (wie in der App), Schreibregeln |
| `strato/src/install.php` | Einmaliger Installer: Tabellen, `config.php`, Haupt-Admin, Datenübernahme |
| `strato/src/blob.php` | Liefert die hochgeladenen Logos aus |
| `strato/src/rc-runtime.js` | Ersetzt die claude.ai-Laufzeit und enthält die Anmelde-Leiste |
| `strato/build.js` | Baut `strato/upload/` aus `rydercup-gernsheim.html` und `strato/src/` |
| `strato/anleitung-strato.html` | Installationsanleitung (PDF: `strato/Rydercup-Installation-Strato.pdf`) |

Paket bauen: `node strato/build.js`, danach den Inhalt von `strato/upload` hochladen (siehe Anleitung).

Nicht im Repository (siehe `.gitignore`):
- `strato/install-defaults.json`: Vorbelegung des Installers
- `strato/rydercup-daten.json`: Datenexport mit Kontaktdaten
- `strato/upload/`, `strato/dist/`, `strato/*.zip`: erzeugte Dateien

## PDFs neu erzeugen

Die HTML-Vorlagen in `anleitung/` mit Chrome (headless) drucken, z. B.:

```powershell
& "C:\Program Files\Google\Chrome\Application\chrome.exe" --headless=new --no-pdf-header-footer --virtual-time-budget=8000 --print-to-pdf="Rydercup-Kurzanleitung-Admins.pdf" "file:///<Pfad>/anleitung/anleitung-admins.html"
```
