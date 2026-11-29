<?php
/* Rydercup Gernsheim – Erstinstallation auf dem Strato-Webspace
   Legt die Tabellen an, schreibt config.php, erstellt das Konto des Haupt-Admins und übernimmt auf Wunsch eine Datensicherung.
   Nach erfolgreicher Installation löscht sich diese Datei selbst (sonst bitte per FTP löschen). */
declare(strict_types=1);
require __DIR__ . '/lib.php';
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

$h = function ($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
$installed = is_file(__DIR__ . '/config.php') && is_file(__DIR__ . '/install.lock');
$errors = []; $done = null;
$v = [
  'db_host' => '{{DB_HOST}}', 'db_name' => '{{DB_NAME}}', 'db_user' => '{{DB_USER}}', 'prefix' => 'rc_',
  'name' => 'Jacques Casez', 'email' => '', 'reg_code' => 'Gernsheim' . random_int(1000, 9999),
];
foreach ($v as $k => $x) if (strpos($x, '{{') === 0) $v[$k] = '';

if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
  foreach (['db_host', 'db_name', 'db_user', 'prefix', 'name', 'email', 'reg_code'] as $k) $v[$k] = trim((string)($_POST[$k] ?? ''));
  $dbPass = (string)($_POST['db_pass'] ?? '');
  $pw = (string)($_POST['pw'] ?? ''); $pw2 = (string)($_POST['pw2'] ?? '');
  if ($v['db_host'] === '' || $v['db_name'] === '' || $v['db_user'] === '') $errors[] = 'Bitte Datenbank-Server, Datenbankname und Benutzername angeben.';
  if (!preg_match('/^[a-z][a-z0-9_]{0,15}$/', $v['prefix'])) $errors[] = 'Das Tabellen-Präfix darf nur Kleinbuchstaben, Ziffern und _ enthalten (z. B. rc_).';
  if ($v['name'] === '') $errors[] = 'Bitte den Namen des Haupt-Admins angeben.';
  if (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Bitte eine gültige E-Mail-Adresse für den Haupt-Admin angeben.';
  if ($m = rc_pw_ok($pw)) $errors[] = $m;
  elseif ($pw !== $pw2) $errors[] = 'Die beiden Admin-Kennwörter stimmen nicht überein.';

  $import = null;
  if (!$errors && !empty($_FILES['import']['tmp_name']) && is_uploaded_file($_FILES['import']['tmp_name'])) {
    // als Objekte lesen, damit leere Objekte {} erhalten bleiben
    $import = json_decode((string)file_get_contents($_FILES['import']['tmp_name']));
    if (!is_object($import) || !isset($import->data) || !is_object($import->data)) { $errors[] = 'Die Datensicherung ist keine gültige Rydercup-Datei.'; $import = null; }
  }

  if (!$errors) {
    $cfg = ['driver' => 'mysql', 'host' => $v['db_host'], 'name' => $v['db_name'], 'user' => $v['db_user'], 'pass' => $dbPass, 'prefix' => $v['prefix']];
    try { $pdo = rc_pdo($cfg); }
    catch (Throwable $e) { $errors[] = 'Keine Verbindung zur Datenbank. Bitte Server, Datenbankname, Benutzername und Datenbank-Kennwort prüfen. (' . $e->getCode() . ')'; }
  }
  if (!$errors) {
    try {
      $P = $v['prefix'];
      rc_schema($pdo, $P);
      $n = (int)$pdo->query("SELECT COUNT(*) FROM {$P}users")->fetchColumn();
      if ($n > 0) throw new RuntimeException('In dieser Datenbank ist die App mit dem Präfix „' . $P . '“ bereits installiert. Bitte ein anderes Präfix wählen oder die vorhandenen Tabellen in phpMyAdmin löschen.');
      rc_create_user($pdo, $P, $v['name'], $v['email'], $pw, true);
      rc_meta_set($pdo, $P, 'reg_open', '1');
      rc_meta_set($pdo, $P, 'reg_code', mb_substr($v['reg_code'], 0, 60));
      $counts = [];
      if ($import) {
        // Konto-Zuordnungen (claims/roles) gehören zu den alten claude.ai-Konten und werden nicht übernommen
        foreach (['config', 'players', 'lineup', 'scores', 'contacts', 'budget', 'archive', 'photos'] as $c) {
          foreach ((array)($import->data->{$c} ?? []) as $id => $doc) {
            if (!is_object($doc) || !rc_valid_id((string)$id)) continue;
            rc_write($pdo, $P, $c, (string)$id, $doc); $counts[$c] = ($counts[$c] ?? 0) + 1;
          }
        }
        foreach ((array)($import->assets ?? []) as $id => $as) {
          if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string)$id) || !is_object($as)) continue;
          $raw = base64_decode((string)($as->b64 ?? ''), true); $info = $raw ? @getimagesizefromstring($raw) : false;
          if (!$info || !in_array($info['mime'], ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) continue;
          $st = $pdo->prepare("INSERT INTO {$P}assets (id, mime, data, created, owner) VALUES (?, ?, ?, ?, NULL)");
          $st->bindValue(1, (string)$id); $st->bindValue(2, $info['mime']); $st->bindValue(3, $raw, PDO::PARAM_LOB); $st->bindValue(4, time(), PDO::PARAM_INT);
          $st->execute(); $counts['logos'] = ($counts['logos'] ?? 0) + 1;
        }
      }
      $php = "<?php\n// Rydercup Gernsheim – Zugangsdaten (von install.php erzeugt, nicht weitergeben)\nreturn " . var_export($cfg, true) . ";\n";
      if (@file_put_contents(__DIR__ . '/config.php', $php, LOCK_EX) === false) throw new RuntimeException('config.php konnte nicht geschrieben werden. Bitte im Strato-Webspace Schreibrechte für den App-Ordner prüfen.');
      @chmod(__DIR__ . '/config.php', 0600);
      file_put_contents(__DIR__ . '/install.lock', date('c'));
      $selfDeleted = @unlink(__FILE__);
      $done = ['counts' => $counts, 'deleted' => $selfDeleted];
    } catch (Throwable $e) {
      $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Fehler beim Einrichten der Datenbank: ' . $e->getMessage();
    }
  }
}
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rydercup installieren</title>
<style>
:root{--head:#142b36;--deep:#0b1a21;--gold:#b8913a;--ger:#24566b;--bg:#eef2f1;--line:#d5dedc;--ink:#15262b;--muted:#5b6d70;--red:#b3261e;--good:#3d7a12}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.45 "Segoe UI",Arial,sans-serif}
header{background:radial-gradient(120% 160% at 50% 0%,#24566b 0%,var(--head) 50%,var(--deep) 100%);color:#fff;border-bottom:3px solid var(--gold);padding:22px 16px}
header div{max-width:720px;margin:0 auto}
h1{margin:0;font-size:28px;letter-spacing:.02em;text-transform:uppercase}
header p{margin:4px 0 0;color:var(--gold);font-weight:700}
main{max-width:720px;margin:0 auto;padding:16px}
fieldset{background:#fff;border:1px solid var(--line);border-radius:10px;padding:14px 16px 6px;margin:0 0 14px}
legend{font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:var(--ger);padding:0 6px}
label{display:block;font-weight:600;margin:0 0 10px}
label small{display:block;font-weight:400;color:var(--muted)}
input{display:block;width:100%;margin-top:4px;padding:9px 10px;border:1px solid #b9c6c4;border-radius:6px;font:inherit}
.row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
@media (max-width:560px){.row{grid-template-columns:1fr}}
button{background:var(--head);color:#fff;border:0;border-radius:8px;padding:12px 20px;font:700 16px/1 inherit;font-family:inherit;cursor:pointer;border-bottom:3px solid var(--gold)}
.err{background:#fdecea;border:1px solid var(--red);color:var(--red);border-radius:8px;padding:10px 14px;margin:0 0 14px}
.ok{background:#eef7e6;border:1px solid var(--good);border-radius:8px;padding:12px 16px;margin:0 0 14px}
a.btn{display:inline-block;background:var(--head);color:#fff;text-decoration:none;border-radius:8px;padding:12px 20px;font-weight:700;border-bottom:3px solid var(--gold)}
.muted{color:var(--muted);font-size:14px}
</style>
</head>
<body>
<header><div><h1>Rydercup installieren</h1><p>GC Gernsheim · Team Germany vs Team International</p></div></header>
<main>
<?php if ($installed && !$done): ?>
  <div class="ok"><b>Die App ist bereits installiert.</b> Aus Sicherheitsgründen bitte <code>install.php</code> per FTP vom Server löschen.</div>
  <p><a class="btn" href="./">Zur App</a></p>
<?php elseif ($done): ?>
  <div class="ok"><b>Fertig – die App ist installiert.</b><br>
    Melde dich in der App oben rechts mit deiner E-Mail-Adresse und deinem Admin-Kennwort an.
    <?php if ($done['counts']): ?><br>Übernommen: <?php
      $lbl = ['config' => 'Einstellungen', 'players' => 'Spieler', 'lineup' => 'Aufstellungen', 'scores' => 'Ergebnisse', 'contacts' => 'Kontakte', 'budget' => 'Budget-Jahre', 'logos' => 'Logos'];
      echo $h(implode(' · ', array_map(function ($k, $n) use ($lbl) { return $n . ' ' . ($lbl[$k] ?? $k); }, array_keys($done['counts']), $done['counts'])));
    ?><?php endif; ?>
  </div>
  <?php if (!$done['deleted']): ?><div class="err">Die Datei <code>install.php</code> konnte sich nicht selbst löschen. Bitte jetzt per FTP vom Server löschen.</div><?php endif; ?>
  <p><a class="btn" href="./">Zur App</a></p>
<?php else: ?>
  <p>Diese Seite richtet die App einmalig ein. Die Angaben zur Datenbank findest du im Strato-Kundenbereich unter <b>Datenbanken und Webspace → Datenbanken verwalten</b>.</p>
  <?php if ($errors): ?><div class="err"><?php foreach ($errors as $e) echo '<div>' . $h($e) . '</div>'; ?></div><?php endif; ?>
  <form method="post" enctype="multipart/form-data" autocomplete="off">
    <fieldset><legend>1 · MySQL-Datenbank</legend>
      <label>Datenbank-Server<input name="db_host" required value="<?= $h($v['db_host']) ?>" placeholder="database-….webspace-host.com"></label>
      <div class="row">
        <label>Datenbankname<input name="db_name" required value="<?= $h($v['db_name']) ?>" placeholder="dbs…"></label>
        <label>Benutzername<input name="db_user" required value="<?= $h($v['db_user']) ?>" placeholder="dbu…"></label>
      </div>
      <label>Datenbank-Kennwort<small>Das Kennwort, das du bei Strato für diese Datenbank festgelegt hast.</small><input type="password" name="db_pass" required autocomplete="new-password"></label>
      <label>Tabellen-Präfix<small>Normalerweise so lassen.</small><input name="prefix" required value="<?= $h($v['prefix']) ?>"></label>
    </fieldset>
    <fieldset><legend>2 · Haupt-Admin</legend>
      <div class="row">
        <label>Name<input name="name" required value="<?= $h($v['name']) ?>"></label>
        <label>E-Mail-Adresse<small>Damit meldest du dich in der App an.</small><input type="email" name="email" required value="<?= $h($v['email']) ?>"></label>
      </div>
      <div class="row">
        <label>Admin-Kennwort<small>Neu festlegen, mindestens 8 Zeichen. Nicht das Datenbank-Kennwort verwenden.</small><input type="password" name="pw" required minlength="8" autocomplete="new-password"></label>
        <label>Admin-Kennwort wiederholen<small>&nbsp;</small><input type="password" name="pw2" required minlength="8" autocomplete="new-password"></label>
      </div>
    </fieldset>
    <fieldset><legend>3 · Registrierung der Spieler</legend>
      <label>Einladungscode<small>Spieler brauchen diesen Code, um sich ein Konto anzulegen. Leer lassen = jeder kann sich registrieren. Später in der App änderbar.</small><input name="reg_code" value="<?= $h($v['reg_code']) ?>"></label>
    </fieldset>
    <fieldset><legend>4 · Daten übernehmen (optional)</legend>
      <label>Datensicherung (rydercup-daten.json)<small>Übernimmt Spieler, Aufstellungen, Ergebnisse, Einstellungen, Kontakte, Budget und Logos aus der bisherigen App. Die Datei wird nur gelesen und nicht auf dem Server gespeichert.</small><input type="file" name="import" accept=".json,application/json"></label>
    </fieldset>
    <p><button type="submit">App installieren</button></p>
    <p class="muted">Die Datenbank-Zugangsdaten werden in <code>config.php</code> auf deinem Webspace gespeichert; diese Datei ist für Besucher gesperrt.</p>
  </form>
<?php endif; ?>
</main>
</body>
</html>
