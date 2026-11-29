<?php
/* Rydercup Gernsheim – Daten-Schnittstelle für die App (JSON) */
declare(strict_types=1);
require __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a + ['ok' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
function fail(string $code, string $msg, int $http = 400): void { http_response_code($http); echo json_encode(['ok' => false, 'code' => $code, 'error' => $msg], JSON_UNESCAPED_UNICODE); exit; }
function body(): array {
  $raw = file_get_contents('php://input');
  $d = json_decode($raw === false ? '' : $raw, true);
  return is_array($d) ? $d : [];
}
/* Datensatz aus dem Anfrage-Körper als Objekt lesen – sonst würde PHP leere Objekte {} zu Listen [] machen */
function body_doc() {
  $raw = file_get_contents('php://input');
  $o = json_decode($raw === false ? '' : $raw);
  return is_object($o) && isset($o->d) && is_object($o->d) ? $o->d : null;
}

$cfg = rc_config();
if (!$cfg) fail('not_installed', 'Die App ist noch nicht installiert. Bitte install.php aufrufen.', 503);
try { $pdo = rc_pdo($cfg); } catch (Throwable $e) { fail('unavailable', 'Die Datenbank ist gerade nicht erreichbar.', 503); }
$P = $cfg['prefix'] ?? 'rc_';

$a = (string)($_GET['a'] ?? '');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
// Schutz gegen Fremd-Formulare (CSRF): Schreibzugriffe nur mit eigenem Kopfzeilen-Feld, das fremde Seiten nicht setzen können
if ($post && ($_SERVER['HTTP_X_RC'] ?? '') !== '1') fail('forbidden', 'Ungültige Anfrage.', 403);

// Gäste (ohne Sitzungs-Cookie) bekommen keine Sitzung – das spart Sitzungsdateien beim Live-Abrufen
if (isset($_COOKIE['RCSESS']) || in_array($a, ['login', 'register'], true)) rc_session_start();
$uid = isset($_SESSION['uid']) ? (string)$_SESSION['uid'] : '';
$me = $uid !== '' ? rc_user_by_id($pdo, $P, $uid) : null;
if ($uid !== '' && !$me) { $_SESSION = []; $uid = ''; }
// Sitzung nicht für die Dauer der Anfrage sperren (parallele Abrufe), außer bei Aktionen, die die Sitzung ändern
if (session_status() === PHP_SESSION_ACTIVE && !in_array($a, ['login', 'register', 'logout'], true)) session_write_close();

$pub = function (?array $u): ?array { return $u ? ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'owner' => (bool)$u['is_owner']] : null; };

try {
  switch ($a) {

    case 'me':
      $role = rc_role($pdo, $P, $me);
      out(['user' => $pub($me), 'role' => $role, 'reg' => ['open' => rc_meta_get($pdo, $P, 'reg_open', '1') === '1', 'code' => rc_meta_get($pdo, $P, 'reg_code', '') !== '']]);

    case 'poll':
      $role = rc_role($pdo, $P, $me);
      $read = rc_readable($role);
      $perm = implode(',', $read);
      $since = max(0, (int)($_GET['since'] ?? 0));
      $reset = false;
      if (($_GET['perm'] ?? '') !== $perm) { $since = 0; $reset = true; }
      $sq = rc_is_sqlite($pdo);
      if (!$sq) $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT'); else $pdo->beginTransaction();
      $rev = (int)rc_meta_get($pdo, $P, 'rev', '0');
      $in = implode(',', array_fill(0, count($read), '?'));
      $st = $pdo->prepare("SELECT coll, id, data, deleted FROM {$P}docs WHERE rev > ? AND rev <= ? AND coll IN ($in)" . ($since === 0 ? ' AND deleted = 0' : '') . ' ORDER BY rev');
      $st->execute(array_merge([$since, $rev], $read));
      $docs = [];
      foreach ($st as $r) {
        $d = $r['deleted'] ? null : json_decode((string)$r['data']);
        $docs[] = ['c' => $r['coll'], 'i' => $r['id'], 'd' => $d];
      }
      if ($sq) $pdo->commit(); else $pdo->exec('COMMIT');
      out(['rev' => $rev, 'perm' => $perm, 'read' => $read, 'reset' => $reset || $since === 0, 'docs' => $docs, 'role' => $role]);

    case 'set':
    case 'del':
      if (!$post) fail('bad_request', 'POST erwartet.', 405);
      if (!$me) fail('invalid_argument', 'Bitte zuerst anmelden.', 401);
      $b = body();
      $c = (string)($b['c'] ?? ''); $i = (string)($b['i'] ?? '');
      if (!in_array($c, RC_COLLS, true) || !rc_valid_id($i)) fail('bad_request', 'Ungültiger Datensatz.');
      $role = rc_role($pdo, $P, $me);
      if (!rc_can_write($role, $me, $c, $i, $pdo, $P)) fail('invalid_argument', 'Keine Schreibrechte für diese Änderung.', 403);
      $d = null;
      if ($a === 'set') {
        $d = body_doc();
        if ($d === null) fail('bad_request', 'Daten fehlen.');
        // Eigene Zuordnung: nur Spieler-ID und Zeitpunkt
        if ($c === 'claims' && !$me['is_owner']) $d = ['pid' => (string)($d->pid ?? ''), 'at' => (int)($d->at ?? time() * 1000)];
        // Fotos: Konto des Hochladenden festhalten (Admins dürfen fremde Fotos bearbeiten, ohne den Urheber zu ändern)
        if ($c === 'photos' && ($role < 3 || !isset($d->uid))) { $ex = rc_get($pdo, $P, 'photos', $i); $d->uid = $ex && isset($ex['uid']) ? (string)$ex['uid'] : $me['id']; }
      }
      $rev = rc_write($pdo, $P, $c, $i, $d);
      out(['rev' => $rev, 'd' => $d]);

    case 'upload':
      if (!$post) fail('bad_request', 'POST erwartet.', 405);
      if (!$me) fail('invalid_argument', 'Bitte zuerst anmelden.', 401);
      $urole = rc_role($pdo, $P, $me);
      // Logos: nur Admins; Fotos für die Galerie (?k=photo): jedes angemeldete Konto, mit Obergrenze je Konto
      if (($_GET['k'] ?? '') === 'photo') {
        if ($urole < 3) {
          $cn = $pdo->prepare("SELECT COUNT(*) FROM {$P}assets WHERE owner = ?"); $cn->execute([$me['id']]);
          if ((int)$cn->fetchColumn() >= RC_MAX_PHOTOS) fail('invalid_argument', 'Du hast bereits ' . RC_MAX_PHOTOS . ' Fotos hochgeladen.', 403);
        }
      } elseif ($urole < 3) fail('invalid_argument', 'Nur Admins können Logos hochladen.', 403);
      $raw = file_get_contents('php://input');
      if ($raw === false || $raw === '' || strlen($raw) > RC_MAX_ASSET) fail('bad_request', 'Die Datei ist leer oder größer als 3 MB.');
      $info = @getimagesizefromstring($raw);
      $ok = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
      if (!$info || !in_array($info['mime'], $ok, true)) fail('bad_request', 'Bitte ein Bild im Format PNG, JPG, WebP oder GIF hochladen.');
      $id = bin2hex(random_bytes(16));
      $st = $pdo->prepare("INSERT INTO {$P}assets (id, mime, data, created, owner) VALUES (?, ?, ?, ?, ?)");
      $st->bindValue(1, $id); $st->bindValue(2, $info['mime']); $st->bindValue(3, $raw, PDO::PARAM_LOB); $st->bindValue(4, time(), PDO::PARAM_INT); $st->bindValue(5, $me['id']);
      $st->execute();
      out(['id' => $id, 'url' => 'blob.php?id=' . $id]);

    /* Hochgeladene Datei löschen (Galerie): eigene Dateien oder als Admin */
    case 'assetdel':
      if (!$post) fail('bad_request', 'POST erwartet.', 405);
      if (!$me) fail('invalid_argument', 'Bitte zuerst anmelden.', 401);
      $id = (string)(body()['id'] ?? '');
      if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) fail('bad_request', 'Ungültige Datei.');
      $st = $pdo->prepare("SELECT owner FROM {$P}assets WHERE id = ?"); $st->execute([$id]); $ow = $st->fetchColumn();
      if ($ow === false) out(['deleted' => false]);
      if (rc_role($pdo, $P, $me) < 3 && (string)$ow !== (string)$me['id']) fail('invalid_argument', 'Nur eigene Fotos können gelöscht werden.', 403);
      // Logos, die noch in den Einstellungen stehen, nicht löschen
      $cf = rc_get($pdo, $P, 'config', 'main') ?? [];
      if (in_array($id, [(string)($cf['logo_g'] ?? ''), (string)($cf['logo_i'] ?? '')], true)) out(['deleted' => false]);
      $pdo->prepare("DELETE FROM {$P}assets WHERE id = ?")->execute([$id]);
      out(['deleted' => true]);

    /* ---------- Konto ---------- */
    case 'login':
      if (!$post) fail('bad_request', 'POST erwartet.', 405);
      $b = body();
      $ip = rc_client_ip(); $now = time();
      $pdo->prepare("DELETE FROM {$P}fails WHERE at < ?")->execute([$now - 86400]);
      $st = $pdo->prepare("SELECT COUNT(*) FROM {$P}fails WHERE ip = ? AND at > ?"); $st->execute([$ip, $now - 900]);
      if ((int)$st->fetchColumn() >= 10) fail('rate_limited', 'Zu viele Fehlversuche. Bitte in 15 Minuten erneut versuchen.', 429);
      $u = rc_user_by_email($pdo, $P, (string)($b['email'] ?? ''));
      if (!$u || !password_verify((string)($b['pw'] ?? ''), $u['pw'])) {
        $pdo->prepare("INSERT INTO {$P}fails (ip, at) VALUES (?, ?)")->execute([$ip, $now]);
        usleep(400000);
        fail('bad_login', 'E-Mail-Adresse oder Kennwort stimmen nicht.', 401);
      }
      if (password_needs_rehash($u['pw'], PASSWORD_DEFAULT)) $pdo->prepare("UPDATE {$P}users SET pw = ? WHERE id = ?")->execute([password_hash((string)$b['pw'], PASSWORD_DEFAULT), $u['id']]);
      $pdo->prepare("UPDATE {$P}users SET last_login = ? WHERE id = ?")->execute([$now, $u['id']]);
      session_regenerate_id(true); $_SESSION['uid'] = $u['id'];
      out(['user' => $pub($u)]);

    case 'register':
      if (!$post) fail('bad_request', 'POST erwartet.', 405);
      if (rc_meta_get($pdo, $P, 'reg_open', '1') !== '1') fail('closed', 'Die Registrierung ist geschlossen. Bitte Jacques Casez ansprechen.', 403);
      $b = body();
      $code = rc_meta_get($pdo, $P, 'reg_code', '');
      if ($code !== '' && !hash_equals(mb_strtolower(trim($code)), mb_strtolower(trim((string)($b['code'] ?? ''))))) fail('bad_code', 'Der Einladungscode stimmt nicht.', 403);
      $name = trim((string)($b['name'] ?? '')); $email = rc_norm_email((string)($b['email'] ?? '')); $pw = (string)($b['pw'] ?? '');
      if ($name === '' || mb_strlen($name) > 120) fail('bad_request', 'Bitte den Namen angeben.');
      if (!filter_var($email, FILTER_VALIDATE_EMAIL)) fail('bad_request', 'Bitte eine gültige E-Mail-Adresse angeben.');
      if ($m = rc_pw_ok($pw)) fail('bad_request', $m);
      if (rc_user_by_email($pdo, $P, $email)) fail('exists', 'Zu dieser E-Mail-Adresse gibt es schon ein Konto. Bitte anmelden.', 409);
      $id = rc_create_user($pdo, $P, $name, $email, $pw);
      session_regenerate_id(true); $_SESSION['uid'] = $id;
      out(['user' => $pub(rc_user_by_id($pdo, $P, $id))]);

    case 'logout':
      if (!$post) fail('bad_request', 'POST erwartet.', 405);
      if (session_status() === PHP_SESSION_ACTIVE) { $_SESSION = []; session_destroy(); }
      setcookie('RCSESS', '', ['expires' => time() - 3600, 'path' => rc_base_path(), 'secure' => rc_https(), 'httponly' => true, 'samesite' => 'Lax']);
      out([]);

    case 'changepw':
      if (!$post || !$me) fail('invalid_argument', 'Bitte zuerst anmelden.', 401);
      $b = body();
      if (!password_verify((string)($b['old'] ?? ''), $me['pw'])) fail('bad_login', 'Das bisherige Kennwort stimmt nicht.', 403);
      if ($m = rc_pw_ok((string)($b['pw'] ?? ''))) fail('bad_request', $m);
      $pdo->prepare("UPDATE {$P}users SET pw = ? WHERE id = ?")->execute([password_hash((string)$b['pw'], PASSWORD_DEFAULT), $me['id']]);
      out([]);

    case 'profiles':
      if (!$post || !$me || !$me['is_owner']) fail('invalid_argument', 'Nur für den Haupt-Admin.', 403);
      $ids = array_values(array_filter((array)(body()['ids'] ?? []), function ($x) { return is_string($x) && rc_valid_id($x); }));
      $res = [];
      if ($ids) {
        $st = $pdo->prepare("SELECT id, name, email FROM {$P}users WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        foreach ($st as $r) $res[$r['id']] = ['name' => $r['name'] . ' (' . $r['email'] . ')'];
      }
      out(['profiles' => $res]);

    /* ---------- Kontenverwaltung (nur Haupt-Admin) ---------- */
    case 'users':
      if (!$me || !$me['is_owner']) fail('invalid_argument', 'Nur für den Haupt-Admin.', 403);
      $list = [];
      foreach ($pdo->query("SELECT id, name, email, is_owner, created, last_login FROM {$P}users ORDER BY name") as $r) {
        $cl = rc_get($pdo, $P, 'claims', $r['id']);
        $list[] = ['id' => $r['id'], 'name' => $r['name'], 'email' => $r['email'], 'owner' => (bool)$r['is_owner'], 'created' => (int)$r['created'], 'last' => $r['last_login'] ? (int)$r['last_login'] : null, 'pid' => $cl['pid'] ?? null];
      }
      out(['users' => $list, 'reg' => ['open' => rc_meta_get($pdo, $P, 'reg_open', '1') === '1', 'code' => rc_meta_get($pdo, $P, 'reg_code', '')]]);

    case 'userpw':
      if (!$post || !$me || !$me['is_owner']) fail('invalid_argument', 'Nur für den Haupt-Admin.', 403);
      $b = body(); $u = rc_user_by_id($pdo, $P, (string)($b['id'] ?? ''));
      if (!$u) fail('bad_request', 'Konto nicht gefunden.', 404);
      if ($m = rc_pw_ok((string)($b['pw'] ?? ''))) fail('bad_request', $m);
      $pdo->prepare("UPDATE {$P}users SET pw = ? WHERE id = ?")->execute([password_hash((string)$b['pw'], PASSWORD_DEFAULT), $u['id']]);
      out([]);

    case 'userdel':
      if (!$post || !$me || !$me['is_owner']) fail('invalid_argument', 'Nur für den Haupt-Admin.', 403);
      $b = body(); $u = rc_user_by_id($pdo, $P, (string)($b['id'] ?? ''));
      if (!$u) fail('bad_request', 'Konto nicht gefunden.', 404);
      if ($u['is_owner']) fail('bad_request', 'Das Konto des Haupt-Admins kann nicht gelöscht werden.');
      $pdo->prepare("DELETE FROM {$P}users WHERE id = ?")->execute([$u['id']]);
      if (rc_get($pdo, $P, 'claims', $u['id'])) rc_write($pdo, $P, 'claims', $u['id'], null);
      if (rc_get($pdo, $P, 'roles', $u['id'])) rc_write($pdo, $P, 'roles', $u['id'], null);
      out([]);

    case 'regcfg':
      if (!$post || !$me || !$me['is_owner']) fail('invalid_argument', 'Nur für den Haupt-Admin.', 403);
      $b = body();
      rc_meta_set($pdo, $P, 'reg_open', !empty($b['open']) ? '1' : '0');
      rc_meta_set($pdo, $P, 'reg_code', mb_substr(trim((string)($b['code'] ?? '')), 0, 60));
      out([]);

    /* Sicherung aller Daten als JSON (nur Haupt-Admin) */
    case 'export':
      if (!$me || !$me['is_owner']) fail('invalid_argument', 'Nur für den Haupt-Admin.', 403);
      $data = [];
      foreach ($pdo->query("SELECT coll, id, data FROM {$P}docs WHERE deleted = 0 ORDER BY coll, id") as $r) $data[$r['coll']][$r['id']] = json_decode((string)$r['data']);
      // Fotos der Galerie nur mit ?photos=1 (sonst würde die Sicherung sehr groß)
      $skip = [];
      if (empty($_GET['photos'])) foreach ((array)($data['photos'] ?? []) as $ph) if (is_object($ph) && isset($ph->a)) $skip[(string)$ph->a] = true;
      $assets = [];
      foreach ($pdo->query("SELECT id, mime, data FROM {$P}assets") as $r) if (!isset($skip[$r['id']])) $assets[$r['id']] = ['mime' => $r['mime'], 'b64' => base64_encode(is_resource($r['data']) ? stream_get_contents($r['data']) : (string)$r['data'])];
      header('Content-Disposition: attachment; filename="rydercup-sicherung-' . date('Y-m-d') . '.json"');
      echo json_encode(['format' => 'rydercup-1', 'exported' => date('c'), 'data' => $data, 'assets' => $assets], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
      exit;
  }
  fail('bad_request', 'Unbekannte Aktion.', 404);
} catch (Throwable $e) {
  if ($pdo->inTransaction()) $pdo->rollBack();
  error_log('Rydercup API: ' . $e->getMessage());
  if ($e->getMessage() === 'too_large') fail('bad_request', 'Der Datensatz ist zu groß.');
  fail('unavailable', 'Interner Fehler – bitte erneut versuchen.', 500);
}
