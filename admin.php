<?php
declare(strict_types=1);
/**
 * Lead viewer. Open /admin.php and sign in with ADMIN_PASSWORD from .env.
 * Shows every captured lead (complete + partial), with filters, search and CSV download.
 * Disabled automatically when ADMIN_PASSWORD is empty.
 */
date_default_timezone_set('Asia/Kolkata');
$config = require __DIR__ . '/config.php';
$pw = (string)$config['admin_password'];

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
if ($pw === '') { http_response_code(404); exit('Not found'); }

$https = !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
// Signed out automatically after 30 minutes without activity
if (!empty($_SESSION['ok'])) {
    if (time() - (int)($_SESSION['seen'] ?? 0) > 1800) $_SESSION = [];
    else $_SESSION['seen'] = time();
}
$h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

if (isset($_GET['logout'])) { $_SESSION = []; session_destroy(); header('Location: admin.php'); exit; }

$error = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['password'])) {
    // 5 wrong passwords from one connection locks sign-in for 15 minutes
    $dir = __DIR__ . '/data/.rate';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $fh = @fopen($dir . '/admin-' . md5((string)($_SERVER['REMOTE_ADDR'] ?? '')) . '.json', 'c+');
    if ($fh) flock($fh, LOCK_EX);   // one guess at a time, so parallel requests get no extra tries
    $fails = $fh ? array_values(array_filter((array)json_decode((string)stream_get_contents($fh), true),
        static fn($t) => is_int($t) && $t > time() - 900)) : [];
    if (count($fails) >= 5) {
        http_response_code(429);
        $error = 'Too many wrong passwords. Try again in 15 minutes.';
    } elseif (hash_equals($pw, (string)$_POST['password'])) {
        if ($fh) ftruncate($fh, 0);
        session_regenerate_id(true);
        $_SESSION = ['ok' => true, 'seen' => time()];
        header('Location: admin.php');
        exit;
    } else {
        $fails[] = time();
        if ($fh) { ftruncate($fh, 0); rewind($fh); fwrite($fh, (string)json_encode($fails)); fflush($fh); }
        sleep(2);   // slow down guessing
        $error = 'Wrong password.';
    }
    if ($fh) { flock($fh, LOCK_UN); fclose($fh); }
}

if (empty($_SESSION['ok'])) {
    ?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow"><title>IIBS Leads – Sign in</title>
    <style>body{font-family:Segoe UI,Arial,sans-serif;background:#0a2a66;display:grid;place-items:center;min-height:100vh;margin:0}
    form{background:#fff;padding:28px;border-radius:16px;width:min(340px,90vw);box-shadow:0 20px 50px rgba(0,0,0,.35)}
    h1{margin:0 0 14px;font-size:20px;color:#0a2a66}input,button{width:100%;padding:12px;border-radius:10px;font:inherit;box-sizing:border-box}
    input{border:1.5px solid #cfd7e8;margin-bottom:10px}button{background:#f5a300;border:0;font-weight:700;cursor:pointer}.e{color:#c0262d;font-size:13px;margin:0 0 8px}</style></head>
    <body><form method="post"><h1>IIBS Leads</h1><?php if ($error) echo '<p class="e">' . $h($error) . '</p>'; ?>
    <input type="password" name="password" placeholder="Password" autofocus required><button>Sign in</button></form></body></html><?php
    exit;
}

/* ---------- load leads ---------- */
$file = $config['csv_file'];

if (isset($_GET['download']) && is_file($file)) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="iibs-leads-' . date('Ymd-His') . '.csv"');
    readfile($file);
    exit;
}

$rows = [];
if (is_file($file) && ($fh = fopen($file, 'rb'))) {
    $head = fgetcsv($fh);
    if (is_array($head)) {
        if (strncmp((string)$head[0], "\xEF\xBB\xBF", 3) === 0) $head[0] = substr((string)$head[0], 3);
        while (($r = fgetcsv($fh)) !== false) {
            if (count($r) === count($head)) $rows[] = array_combine($head, $r);
        }
    }
    fclose($fh);
}
$rows = array_reverse($rows);   // newest first

$completeIds = [];
foreach ($rows as $r) if (($r['status'] ?? '') === 'COMPLETE' && ($r['lead_id'] ?? '') !== '') $completeIds[$r['lead_id']] = true;

$show   = $_GET['show'] ?? 'open';      // open = complete + partial that never finished
$q      = trim((string)($_GET['q'] ?? ''));
$list   = [];
foreach ($rows as $r) {
    $isPartial = ($r['status'] ?? '') !== 'COMPLETE';
    $superseded = $isPartial && isset($completeIds[$r['lead_id'] ?? '']);
    if ($show === 'open' && $superseded) continue;
    if ($show === 'complete' && $isPartial) continue;
    if ($show === 'partial' && (!$isPartial || $superseded)) continue;
    if ($q !== '' && stripos(implode(' ', $r), $q) === false) continue;
    $list[] = $r;
}

$today = date('d M Y');
$stat = ['total' => 0, 'complete' => 0, 'partial' => 0, 'today' => 0];
foreach ($rows as $r) {
    $isPartial = ($r['status'] ?? '') !== 'COMPLETE';
    if ($isPartial && isset($completeIds[$r['lead_id'] ?? ''])) continue;
    $stat['total']++;
    $isPartial ? $stat['partial']++ : $stat['complete']++;
    if (strpos((string)($r['received_at'] ?? ''), $today) === 0) $stat['today']++;
}
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>IIBS Leads</title>
<style>
*{box-sizing:border-box}body{margin:0;font-family:Segoe UI,Arial,sans-serif;background:#eef2f9;color:#14203b;font-size:14px}
header{background:#0a2a66;color:#fff;padding:14px 20px;display:flex;gap:16px;align-items:center;flex-wrap:wrap}
header h1{margin:0;font-size:18px}header h1 span{color:#f5a300}header a{color:#fff;margin-left:auto;font-size:13px}
.wrap{max-width:1300px;margin:0 auto;padding:18px}
.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:12px;margin-bottom:16px}
.stat{background:#fff;border-radius:12px;padding:14px 16px;box-shadow:0 6px 18px -12px rgba(10,42,102,.4)}
.stat b{display:block;font-size:26px;color:#0a2a66}.stat span{color:#56637f;font-size:12px}
.bar{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
.bar a,.bar button{padding:8px 14px;border-radius:999px;border:1px solid #cfd7e8;background:#fff;text-decoration:none;color:#14203b;font:inherit;cursor:pointer}
.bar a.on{background:#0a2a66;color:#fff;border-color:#0a2a66}.bar form{margin-left:auto;display:flex;gap:6px}
.bar input{padding:8px 12px;border:1px solid #cfd7e8;border-radius:999px;font:inherit}
.tw{background:#fff;border-radius:14px;overflow-x:auto;box-shadow:0 6px 18px -12px rgba(10,42,102,.4)}
table{border-collapse:collapse;width:100%;min-width:1000px}th{background:#0a2a66;color:#fff;text-align:left;padding:10px 12px;font-size:12px;white-space:nowrap}
td{padding:10px 12px;border-bottom:1px solid #eef2f9;vertical-align:top}tr:hover td{background:#f7f9fd}
.pill{display:inline-block;padding:3px 9px;border-radius:999px;font-size:11px;font-weight:700}.ok{background:#dff5e8;color:#14804a}.pt{background:#fff1d1;color:#8a5a00}
.act a{display:inline-block;margin-right:6px;padding:4px 10px;border-radius:999px;color:#fff;text-decoration:none;font-size:12px;font-weight:600}
.act .c{background:#0a2a66}.act .w{background:#1fa855}small{color:#56637f}
@media(max-width:700px){.stats{grid-template-columns:1fr 1fr}}
</style></head><body>
<header><h1>IIBS <span>Leads</span></h1><a href="?download=1">⬇ Download CSV</a><a href="?logout=1" style="margin-left:0">Sign out</a></header>
<div class="wrap">
  <div class="stats">
    <div class="stat"><b><?= $stat['total'] ?></b><span>Total leads</span></div>
    <div class="stat"><b><?= $stat['complete'] ?></b><span>Complete enquiries</span></div>
    <div class="stat"><b><?= $stat['partial'] ?></b><span>Partial (call these!)</span></div>
    <div class="stat"><b><?= $stat['today'] ?></b><span>Today</span></div>
  </div>
  <div class="bar">
    <?php foreach (['open' => 'Needs follow-up', 'complete' => 'Complete only', 'partial' => 'Partial only', 'all' => 'Everything (incl. duplicates)'] as $k => $label): ?>
      <a class="<?= $show === $k ? 'on' : '' ?>" href="?show=<?= $k ?>&q=<?= urlencode($q) ?>"><?= $h($label) ?></a>
    <?php endforeach; ?>
    <form method="get"><input type="hidden" name="show" value="<?= $h($show) ?>"><input name="q" value="<?= $h($q) ?>" placeholder="Search name, phone, city…"><button>Search</button></form>
  </div>
  <div class="tw"><table>
    <thead><tr><th>Received</th><th>Status</th><th>Name</th><th>Contact</th><th>City</th><th>Program</th><th>Source / campaign</th><th>Location · device</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$list): ?><tr><td colspan="9" style="padding:30px;text-align:center;color:#56637f">No leads yet.</td></tr><?php endif; ?>
    <?php foreach ($list as $r): $partial = ($r['status'] ?? '') !== 'COMPLETE'; $ph = (string)($r['phone'] ?? ''); ?>
      <tr>
        <td><?= $h($r['received_at'] ?? '') ?><br><small>ID <?= $h($r['lead_id'] ?? '') ?></small></td>
        <td><span class="pill <?= $partial ? 'pt' : 'ok' ?>"><?= $partial ? 'PARTIAL' : 'COMPLETE' ?></span></td>
        <td><b><?= $h($r['name'] ?? '') ?></b></td>
        <td><?= $h($ph) ?><br><small><?= $h($r['email'] ?? '') ?></small></td>
        <td><?= $h($r['city'] ?? '') ?></td>
        <td><?= $h($r['program'] ?? '') ?></td>
        <td><?= $h($r['utm_source'] ?? '') ?> <?= $h($r['utm_medium'] ?? '') ?><br><small><?= $h($r['utm_campaign'] ?? '') ?> <?= $h($r['utm_term'] ?? '') ?></small></td>
        <td><?= $h($r['location'] ?? '') ?><br><small><?= $h(($r['device'] ?? '') . ' · ' . ($r['os'] ?? '') . ' · ' . ($r['browser'] ?? '')) ?> · <?= $h($r['ip'] ?? '') ?></small></td>
        <td class="act"><?php if ($ph !== ''): ?><a class="c" href="tel:+91<?= $h($ph) ?>">Call</a><a class="w" target="_blank" rel="noopener" href="https://wa.me/91<?= $h($ph) ?>">WhatsApp</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
</div></body></html>
