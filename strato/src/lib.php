<?php
/* Rydercup Gernsheim – gemeinsame Funktionen für api.php, blob.php und install.php
   Läuft auf PHP 7.4+ mit MySQL 8 (Strato Webspace). Zum lokalen Testen auch mit SQLite. */
declare(strict_types=1);

const RC_COLLS = ['config', 'players', 'lineup', 'scores', 'claims', 'roles', 'contacts', 'budget', 'archive', 'photos'];
const RC_PUBLIC_READ = ['config', 'players', 'lineup', 'scores', 'claims', 'roles', 'archive'];
const RC_MAX_DOC = 262144;          // 256 KB je Datensatz
const RC_MAX_ASSET = 3145728;       // 3 MB je Logo oder Foto (die App verkleinert Fotos vorher)
const RC_MAX_PHOTOS = 300;          // höchstens so viele Fotos je Konto (Admins unbegrenzt)

function rc_config(): ?array {
  $f = __DIR__ . '/config.php';
  if (!is_file($f)) return null;
  $c = require $f;
  return is_array($c) ? $c : null;
}

function rc_pdo(array $c): PDO {
  if (($c['driver'] ?? 'mysql') === 'sqlite') {
    $pdo = new PDO('sqlite:' . $c['sqlite'], null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
  } else {
    $dsn = 'mysql:host=' . $c['host'] . ';dbname=' . $c['name'] . ';charset=utf8mb4';
    if (!empty($c['port'])) $dsn .= ';port=' . (int)$c['port'];
    $pdo = new PDO($dsn, $c['user'], $c['pass'], [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_EMULATE_PREPARES => false,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
  }
  $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
  return $pdo;
}

function rc_is_sqlite(PDO $pdo): bool { return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; }

/* ---------- Tabellen ---------- */
function rc_schema(PDO $pdo, string $p): void {
  if (rc_is_sqlite($pdo)) {
    $q = [
      "CREATE TABLE IF NOT EXISTS {$p}users (id TEXT PRIMARY KEY, email TEXT UNIQUE NOT NULL, name TEXT NOT NULL, pw TEXT NOT NULL, is_owner INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, last_login INTEGER)",
      "CREATE TABLE IF NOT EXISTS {$p}docs (coll TEXT NOT NULL, id TEXT NOT NULL, data TEXT, rev INTEGER NOT NULL, deleted INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (coll, id))",
      "CREATE INDEX IF NOT EXISTS {$p}docs_rev ON {$p}docs (rev)",
      "CREATE TABLE IF NOT EXISTS {$p}meta (k TEXT PRIMARY KEY, v TEXT)",
      "CREATE TABLE IF NOT EXISTS {$p}assets (id TEXT PRIMARY KEY, mime TEXT NOT NULL, data BLOB NOT NULL, created INTEGER NOT NULL, owner TEXT)",
      "CREATE TABLE IF NOT EXISTS {$p}fails (ip TEXT NOT NULL, at INTEGER NOT NULL)",
    ];
  } else {
    $e = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $q = [
      "CREATE TABLE IF NOT EXISTS {$p}users (id VARCHAR(24) NOT NULL PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE, name VARCHAR(120) NOT NULL, pw VARCHAR(255) NOT NULL, is_owner TINYINT NOT NULL DEFAULT 0, created INT NOT NULL, last_login INT NULL) $e",
      "CREATE TABLE IF NOT EXISTS {$p}docs (coll VARCHAR(32) NOT NULL, id VARCHAR(64) NOT NULL, data MEDIUMTEXT NULL, rev BIGINT NOT NULL, deleted TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (coll, id), KEY rev_idx (rev)) $e",
      "CREATE TABLE IF NOT EXISTS {$p}meta (k VARCHAR(32) NOT NULL PRIMARY KEY, v TEXT NULL) $e",
      "CREATE TABLE IF NOT EXISTS {$p}assets (id VARCHAR(40) NOT NULL PRIMARY KEY, mime VARCHAR(64) NOT NULL, data MEDIUMBLOB NOT NULL, created INT NOT NULL, owner VARCHAR(24) NULL) $e",
      "CREATE TABLE IF NOT EXISTS {$p}fails (ip VARCHAR(64) NOT NULL, at INT NOT NULL, KEY ip_at (ip, at)) $e",
    ];
  }
  foreach ($q as $s) $pdo->exec($s);
  rc_meta_init($pdo, $p, 'rev', '0');
}

function rc_meta_init(PDO $pdo, string $p, string $k, string $v): void {
  $ins = rc_is_sqlite($pdo) ? "INSERT OR IGNORE INTO {$p}meta (k, v) VALUES (?, ?)" : "INSERT IGNORE INTO {$p}meta (k, v) VALUES (?, ?)";
  $pdo->prepare($ins)->execute([$k, $v]);
}
function rc_meta_get(PDO $pdo, string $p, string $k, ?string $def = null): ?string {
  $st = $pdo->prepare("SELECT v FROM {$p}meta WHERE k = ?"); $st->execute([$k]);
  $v = $st->fetchColumn(); return $v === false ? $def : (string)$v;
}
function rc_meta_set(PDO $pdo, string $p, string $k, string $v): void {
  $s = rc_is_sqlite($pdo) ? "INSERT INTO {$p}meta (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v"
                          : "INSERT INTO {$p}meta (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)";
  $pdo->prepare($s)->execute([$k, $v]);
}

/* ---------- Datensätze ---------- */
function rc_valid_id(string $id): bool { return (bool)preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id); }

/* Schreibt einen Datensatz (null = löschen). Die Revisionsnummer wird über eine gesperrte Zählerzeile vergeben,
   damit Änderungen in genau der Reihenfolge ihrer Nummern sichtbar werden (wichtig für das Live-Abrufen). */
/* $data ist ein Objekt (stdClass, damit leere Objekte {} als {} gespeichert bleiben), ein Array oder null */
function rc_write(PDO $pdo, string $p, string $coll, string $id, $data): int {
  $json = $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
  if ($json !== null && strlen($json) > RC_MAX_DOC) throw new RuntimeException('too_large');
  $pdo->beginTransaction();
  try {
    $pdo->exec("UPDATE {$p}meta SET v = CAST(v AS " . (rc_is_sqlite($pdo) ? 'INTEGER' : 'UNSIGNED') . ") + 1 WHERE k = 'rev'");
    $rev = (int)rc_meta_get($pdo, $p, 'rev', '0');
    if (rc_is_sqlite($pdo)) {
      $s = "INSERT INTO {$p}docs (coll, id, data, rev, deleted) VALUES (?, ?, ?, ?, ?) ON CONFLICT(coll, id) DO UPDATE SET data = excluded.data, rev = excluded.rev, deleted = excluded.deleted";
    } else {
      $s = "INSERT INTO {$p}docs (coll, id, data, rev, deleted) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE data = VALUES(data), rev = VALUES(rev), deleted = VALUES(deleted)";
    }
    $pdo->prepare($s)->execute([$coll, $id, $json, $rev, $data === null ? 1 : 0]);
    $pdo->commit();
    return $rev;
  } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}

function rc_get(PDO $pdo, string $p, string $coll, string $id): ?array {
  $st = $pdo->prepare("SELECT data FROM {$p}docs WHERE coll = ? AND id = ? AND deleted = 0");
  $st->execute([$coll, $id]); $v = $st->fetchColumn();
  if ($v === false || $v === null) return null;
  $d = json_decode((string)$v, true); return is_array($d) ? $d : null;
}

/* ---------- Rollen (gleiche Logik wie in der App) ---------- */
function rc_norm_name(string $s): string {
  $s = mb_strtolower($s, 'UTF-8');
  $s = strtr($s, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'é' => 'e', 'è' => 'e', 'à' => 'a', 'á' => 'a', 'ç' => 'c', 'ñ' => 'n']);
  return trim(preg_replace('/\s+/u', ' ', $s));
}
/* 0 = Gast, 1 = Spieler, 2 = Scorer, 3 = Admin */
function rc_role(PDO $pdo, string $p, ?array $u): int {
  if (!$u) return 0;
  if (!empty($u['is_owner'])) return 3;
  $claim = rc_get($pdo, $p, 'claims', $u['id']);
  $pid = $claim && isset($claim['pid']) ? (string)$claim['pid'] : '';
  if ($pid === '' || !rc_valid_id($pid)) return 1;
  $pl = rc_get($pdo, $p, 'players', $pid);
  if (!$pl) return 1;
  $want = rc_norm_name((string)($pl['name'] ?? '')) === 'jacques casez' ? 3 : max(1, (int)($pl['role'] ?? 1));
  if ($want === 1) return 1;
  $ap = rc_get($pdo, $p, 'roles', $u['id']);
  $apr = ($ap && (string)($ap['pid'] ?? '') === $pid) ? (int)($ap['role'] ?? 1) : 0;
  return max(1, min($want, $apr));
}
/* Galerie (photos) sehen nur angemeldete Konten, Kontaktdaten und Budget nur Admins */
function rc_readable(int $role): array { return $role >= 3 ? RC_COLLS : ($role >= 1 ? array_merge(RC_PUBLIC_READ, ['photos']) : RC_PUBLIC_READ); }

/* Schreibregeln je Sammlung (der Server prüft sie, die App blendet zusätzlich Bedienelemente aus) */
function rc_can_write(int $role, ?array $u, string $coll, string $id, ?PDO $pdo = null, string $p = 'rc_'): bool {
  if (!$u) return false;
  $owner = !empty($u['is_owner']);
  switch ($coll) {
    case 'config': case 'players': case 'lineup': case 'contacts': case 'archive': return $role >= 3;
    case 'scores':
      if ($role >= 3) return true;
      if ($role < 2 || !$pdo) return false;
      // Scorer: nur Matches des eigenen Flights (Vierer am<f>, Einzel pm<f>a/pm<f>b; der Scorer steht in am<f> bzw. pm<f>a)
      if (!preg_match('/^(am\d+|pm\d+)[ab]?$/', $id, $m)) return false;
      $flightDoc = strpos($m[1], 'pm') === 0 ? $m[1] . 'a' : $m[1];
      $lu = rc_get($pdo, $p, 'lineup', $flightDoc);
      $claim = rc_get($pdo, $p, 'claims', $u['id']);
      return $lu && $claim && !empty($lu['scorer']) && (string)$lu['scorer'] === (string)($claim['pid'] ?? '');
    case 'claims': return $id === $u['id'] || $owner;
    case 'roles': case 'budget': return $owner;
    case 'photos':
      // Fotos: jedes angemeldete Konto darf hochladen; ändern/löschen nur eigene Fotos (Admins alle)
      if ($role >= 3) return true;
      if ($role < 1 || !$pdo) return false;
      $ex = rc_get($pdo, $p, 'photos', $id);
      return !$ex || (string)($ex['uid'] ?? '') === (string)$u['id'];
  }
  return false;
}

/* ---------- Konten ---------- */
function rc_new_id(int $bytes = 9): string { return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', 'Az'), '='); }
function rc_user_by_id(PDO $pdo, string $p, string $id): ?array {
  $st = $pdo->prepare("SELECT id, email, name, pw, is_owner, created, last_login FROM {$p}users WHERE id = ?"); $st->execute([$id]);
  $u = $st->fetch(); return $u ?: null;
}
function rc_user_by_email(PDO $pdo, string $p, string $email): ?array {
  $st = $pdo->prepare("SELECT id, email, name, pw, is_owner, created, last_login FROM {$p}users WHERE email = ?"); $st->execute([rc_norm_email($email)]);
  $u = $st->fetch(); return $u ?: null;
}
function rc_norm_email(string $e): string { return mb_strtolower(trim($e), 'UTF-8'); }
function rc_create_user(PDO $pdo, string $p, string $name, string $email, string $pw, bool $owner = false): string {
  $id = rc_new_id();
  $pdo->prepare("INSERT INTO {$p}users (id, email, name, pw, is_owner, created) VALUES (?, ?, ?, ?, ?, ?)")
      ->execute([$id, rc_norm_email($email), trim($name), password_hash($pw, PASSWORD_DEFAULT), $owner ? 1 : 0, time()]);
  return $id;
}
function rc_pw_ok(string $pw): ?string {
  if (mb_strlen($pw, 'UTF-8') < 8) return 'Das Kennwort braucht mindestens 8 Zeichen.';
  if (mb_strlen($pw, 'UTF-8') > 200) return 'Das Kennwort ist zu lang.';
  return null;
}

/* ---------- Sitzung ---------- */
function rc_https(): bool {
  return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
}
function rc_session_start(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  session_name('RCSESS');
  session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 60, 'path' => rc_base_path(), 'secure' => rc_https(), 'httponly' => true, 'samesite' => 'Lax']);
  ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 60));
  ini_set('session.use_strict_mode', '1');
  session_start();
}
function rc_base_path(): string {
  $d = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
  return $d === '' || $d === '.' ? '/' : rtrim($d, '/') . '/';
}
function rc_client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '?'), 0, 64); }
