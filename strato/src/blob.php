<?php
/* Rydercup Gernsheim – liefert hochgeladene Logos aus */
declare(strict_types=1);
require __DIR__ . '/lib.php';

$id = (string)($_GET['id'] ?? '');
$cfg = rc_config();
if (!$cfg || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)) { http_response_code(404); exit; }
try {
  $pdo = rc_pdo($cfg); $P = $cfg['prefix'] ?? 'rc_';
  $st = $pdo->prepare("SELECT mime, data FROM {$P}assets WHERE id = ?"); $st->execute([$id]);
  $r = $st->fetch();
} catch (Throwable $e) { http_response_code(503); exit; }
if (!$r) { http_response_code(404); exit; }
$data = is_resource($r['data']) ? stream_get_contents($r['data']) : (string)$r['data'];
header('Content-Type: ' . $r['mime']);
header('Content-Length: ' . strlen($data));
header('Cache-Control: public, max-age=31536000, immutable');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
echo $data;
