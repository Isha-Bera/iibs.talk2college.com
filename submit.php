<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Kolkata');

$config = require __DIR__ . '/config.php';
require __DIR__ . '/brochure.php';
$isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';

/* ---------------------------------------------------------------- helpers */

function respond(bool $ok, string $error, bool $isAjax, int $code = 200): void
{
    if ($isAjax) {
        http_response_code($ok ? 200 : $code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'error' => $error]);
    } else {
        header('Location: ' . ($ok ? 'thank-you.html' : 'index.html?error=1#enquire'));
    }
    exit;
}

/** Answer the browser immediately, then keep running (geo lookup / email) in the background. */
function respond_then_continue(): void
{
    ignore_user_abort(true);
    $body = json_encode(['ok' => true, 'error' => '']);
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    while (ob_get_level() > 0) ob_end_flush();
    flush();
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
}

function clean(string $key, int $max = 200): string
{
    $v = trim((string)($_POST[$key] ?? ''));
    $v = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $v) ?? '';
    return mb_substr($v, 0, $max);
}

/** Simple per-IP hourly limit so bots cannot flood the inbox / CSV. Returns true when over the limit. */
function rate_limited(string $ip, int $limit): bool
{
    if ($ip === '' || $limit <= 0) return false;
    $dir = __DIR__ . '/data/.rate';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $f = $dir . '/' . md5($ip) . '.json';
    $now = time();
    $hits = [];
    if (is_file($f)) {
        $hits = array_values(array_filter((array)json_decode((string)@file_get_contents($f), true), static fn($x) => is_int($x) && $x > $now - 3600));
    }
    if (count($hits) >= $limit) return true;
    $hits[] = $now;
    @file_put_contents($f, json_encode($hits), LOCK_EX);
    return false;
}

function client_ip(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $k) {
        if (!empty($_SERVER[$k])) {
            $ip = trim(explode(',', (string)$_SERVER[$k])[0]);
            if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
        }
    }
    return '';
}

/** Approximate location + ISP from the visitor IP (public IPs only, 2.5s cap). */
function geo_lookup(string $ip): array
{
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return [];
    try {
        $ctx = stream_context_create(['http' => ['timeout' => 2.5, 'ignore_errors' => true]]);
        $raw = @file_get_contents('https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country,region,city,connection', false, $ctx);
        $j = $raw ? json_decode($raw, true) : null;
        if (!is_array($j) || empty($j['success'])) return [];
        return [
            'location' => implode(', ', array_filter([$j['city'] ?? '', $j['region'] ?? '', $j['country'] ?? ''])),
            'isp'      => (string)($j['connection']['isp'] ?? ($j['connection']['org'] ?? '')),
        ];
    } catch (Throwable $e) {
        return [];
    }
}

function ua_info(string $ua): array
{
    $device = preg_match('/iPad|Tablet/i', $ua) ? 'Tablet' : (preg_match('/Mobi|Android|iPhone/i', $ua) ? 'Mobile' : 'Desktop');
    $os = 'Unknown';
    foreach (['Windows' => 'Windows', 'Android' => 'Android', 'iPhone|iPad|iOS' => 'iOS', 'Mac OS X|Macintosh' => 'macOS', 'Linux' => 'Linux'] as $re => $name) {
        if (preg_match('/' . $re . '/i', $ua)) { $os = $name; break; }
    }
    $browser = 'Unknown';
    foreach (['Edg' => 'Edge', 'OPR|Opera' => 'Opera', 'SamsungBrowser' => 'Samsung Internet', 'Chrome|CriOS' => 'Chrome', 'Firefox|FxiOS' => 'Firefox', 'Safari' => 'Safari'] as $re => $name) {
        if (preg_match('/' . $re . '/i', $ua)) { $browser = $name; break; }
    }
    return ['device' => $device, 'os' => $os, 'browser' => $browser];
}

/* ---------------------------------------------------------------- request checks */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(false, 'Invalid request.', $isAjax, 405);
}

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $oh = parse_url($origin, PHP_URL_HOST);
    $hh = explode(':', $_SERVER['HTTP_HOST'] ?? '')[0];
    if ($oh !== $hh) respond(false, 'Invalid request.', $isAjax, 403);
}

// Honeypot: bots fill the hidden field. Pretend success.
if (!empty($_POST['website'])) respond(true, '', $isAjax);

// client_ip() can come from a header that a bot is able to fake, so the real connection is capped too.
if (rate_limited(client_ip(), (int)$config['rate_limit'])
    || rate_limited('conn:' . ($_SERVER['REMOTE_ADDR'] ?? ''), (int)$config['rate_limit'] * 20)) {
    respond(false, 'Too many requests. Please call +91 94776 74220.', $isAjax, 429);
}

$partial = ($_POST['partial'] ?? '') === '1';

$data = [
    'name'    => clean('name', 100),
    'phone'   => preg_replace('/\D/', '', clean('phone', 20)) ?? '',
    'email'   => clean('email', 150),
    'city'    => clean('city', 80),
    'program' => clean('program', 80),
];

if ((int)($_POST['ts'] ?? 0) < (int)$config['min_seconds']) {
    respond(false, 'Please take a moment to fill in the form, then try again.', $isAjax, 400);
}
if (mb_strlen($data['name']) < 2) respond(false, 'Please enter your full name.', $isAjax, 422);
if (!preg_match('/^[6-9]\d{9}$/', $data['phone'])) respond(false, 'Enter a valid 10-digit Indian mobile number.', $isAjax, 422);
if (empty($_POST['consent'])) respond(false, 'Please accept the consent to continue.', $isAjax, 422);
if (!$partial) {
    if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) respond(false, 'Enter a valid email address.', $isAjax, 422);
    if (mb_strlen($data['city']) < 2) respond(false, 'Please enter your city.', $isAjax, 422);
    if ($data['program'] === '') respond(false, 'Please select a program.', $isAjax, 422);
} elseif ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
    $data['email'] = '';
}

/* ---------------------------------------------------------------- build the lead record */

$ip  = client_ip();
$geo = geo_lookup($ip);
$ua  = ua_info((string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
$lang = mb_substr(explode(',', (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''))[0], 0, 20);

$lead = array_merge($data, [
    'received_at'  => date('d M Y, h:i:s A') . ' IST',
    'status'       => $partial ? 'PARTIAL (step 1)' : 'COMPLETE',
    'lead_id'      => preg_replace('/[^A-Za-z0-9]/', '', clean('lead_id', 24)) ?: '',
    'gclid'        => clean('gclid', 200),
    'gbraid'       => clean('gbraid', 200),
    'wbraid'       => clean('wbraid', 200),
    'utm_source'   => clean('utm_source', 100),
    'utm_medium'   => clean('utm_medium', 100),
    'utm_campaign' => clean('utm_campaign', 150),
    'utm_term'     => clean('utm_term', 150),
    'utm_content'  => clean('utm_content', 150),
    'page_url'     => clean('page_url', 400),
    'referrer'     => clean('referrer', 300),
    'ip'           => $ip,
    'location'     => $geo['location'] ?? '',
    'isp'          => $geo['isp'] ?? '',
    'device'       => $ua['device'],
    'os'           => $ua['os'],
    'browser'      => $ua['browser'],
    'language'     => $lang,
    'time_on_page' => max(0, (int)($_POST['ts'] ?? 0)) . 's',
]);

/* ---------------------------------------------------------------- save to CSV (backup) */

$file = $config['csv_file'];
$dir = dirname($file);
if (!is_dir($dir)) @mkdir($dir, 0750, true);
$isNew = !file_exists($file) || filesize($file) === 0;
if (!$isNew && ($hf = @fopen($file, 'rb'))) {
    $head = fgetcsv($hf);
    fclose($hf);
    if (is_array($head)) {
        if (strncmp((string)$head[0], "\xEF\xBB\xBF", 3) === 0) $head[0] = substr((string)$head[0], 3);   // strip UTF-8 BOM
        if ($head !== array_keys($lead)) {
            @rename($file, preg_replace('/\.csv$/', '', $file) . '-' . date('Ymd-His') . '-old-format.csv');
            $isNew = true;
        }
    }
}
$safe = array_map(static function ($v) {
    $v = (string)$v;
    return preg_match('/^[=+\-@]/', $v) ? "'" . $v : $v; // spreadsheet formula-injection guard
}, array_values($lead));

$saved = false;
if ($fh = @fopen($file, 'ab')) {
    if (flock($fh, LOCK_EX)) {
        if ($isNew) {
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, array_keys($lead));
        }
        $saved = fputcsv($fh, $safe) !== false;
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
}

/* ---------------------------------------------------------------- designed notification email */

function build_email(array $L, bool $partial): string
{
    $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $accent = $partial ? '#f5a300' : '#14804a';
    $pill   = $partial ? 'PARTIAL LEAD · STEP 1' : 'COMPLETE ENQUIRY';
    $intro  = $partial
        ? 'This student shared their name and mobile but has not finished the form yet. Call quickly while interest is high.'
        : 'A new student has completed the enquiry form.';
    $wa = 'https://wa.me/91' . $L['phone'];

    $section = static function (string $title, array $rows) use ($h): string {
        $out = '<tr><td style="padding:18px 28px 6px"><div style="font-size:11px;font-weight:bold;letter-spacing:1.4px;color:#56637f;text-transform:uppercase">'
             . $h($title) . '</div></td></tr><tr><td style="padding:0 28px"><table width="100%" cellpadding="0" cellspacing="0" style="border:1px solid #e2e8f3;border-radius:10px;border-collapse:separate;overflow:hidden">';
        $i = 0;
        foreach ($rows as $k => $v) {
            if ($v === '' || $v === null) continue;
            $bg = $i++ % 2 ? '#ffffff' : '#f7f9fd';
            $out .= '<tr><td style="padding:9px 14px;width:34%;background:' . $bg . ';font-size:13px;color:#56637f;border-bottom:1px solid #eef2f9">' . $h($k)
                  . '</td><td style="padding:9px 14px;background:' . $bg . ';font-size:13.5px;color:#14203b;font-weight:600;border-bottom:1px solid #eef2f9;word-break:break-word">' . $v . '</td></tr>';
        }
        return $out . '</table></td></tr>';
    };

    $btn = static fn(string $href, string $label, string $bg, string $fg = '#ffffff') =>
        '<a href="' . $href . '" style="display:inline-block;background:' . $bg . ';color:' . $fg . ';text-decoration:none;font-weight:bold;font-size:14px;padding:11px 20px;border-radius:999px;margin:4px 6px 4px 0">' . $label . '</a>';

    $student = [
        'Name'    => $h($L['name']),
        'Mobile'  => '<a href="tel:+91' . $h($L['phone']) . '" style="color:#1746a8;text-decoration:none">+91 ' . $h($L['phone']) . '</a>',
        'Email'   => $L['email'] !== '' ? '<a href="mailto:' . $h($L['email']) . '" style="color:#1746a8;text-decoration:none">' . $h($L['email']) . '</a>' : '',
        'City'    => $h($L['city']),
        'Program' => $h($L['program']),
    ];
    $campaign = [
        'Source'          => $h($L['utm_source']),
        'Medium'          => $h($L['utm_medium']),
        'Campaign'        => $h($L['utm_campaign']),
        'Keyword'         => $h($L['utm_term']),
        'Ad content'      => $h($L['utm_content']),
        'Google click ID' => $h($L['gclid'] ?: ($L['gbraid'] ?: $L['wbraid'])),
        'Landing page'    => $h($L['page_url']),
        'Referrer'        => $h($L['referrer']),
    ];
    $visitor = [
        'IP address'  => $h($L['ip']),
        'Location'    => $h($L['location']),
        'Network/ISP' => $h($L['isp']),
        'Device'      => $h($L['device'] . ' · ' . $L['os'] . ' · ' . $L['browser']),
        'Language'    => $h($L['language']),
        'Time on page before submit' => $h($L['time_on_page']),
        'Received'    => $h($L['received_at']),
        'Lead ID'     => $h($L['lead_id']),
    ];

    return '<!doctype html><html><body style="margin:0;padding:0;background:#eef2f9">'
        . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#eef2f9;padding:24px 10px"><tr><td align="center">'
        . '<table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:16px;overflow:hidden;font-family:Segoe UI,Arial,sans-serif;box-shadow:0 8px 30px rgba(10,42,102,.12)">'
        // header
        . '<tr><td style="background:#0a2a66;padding:22px 28px"><table width="100%" cellpadding="0" cellspacing="0"><tr>'
        . '<td style="color:#ffffff;font-size:18px;font-weight:bold">IIBS <span style="color:#f5a300">Admissions</span> · Lead Alert</td>'
        . '<td align="right"><span style="background:' . $accent . ';color:' . ($partial ? '#1b1500' : '#ffffff') . ';font-size:11px;font-weight:bold;letter-spacing:1px;padding:6px 12px;border-radius:999px">' . $pill . '</span></td>'
        . '</tr></table></td></tr>'
        . '<tr><td style="height:4px;background:#f5a300;line-height:4px;font-size:0">&nbsp;</td></tr>'
        // hero
        . '<tr><td style="padding:26px 28px 6px"><div style="font-size:24px;font-weight:bold;color:#0a2a66;line-height:1.2">' . $h($L['name']) . '</div>'
        . '<div style="font-size:14px;color:#56637f;margin-top:4px">' . $h($L['program'] ?: 'Program not selected yet') . ($L['city'] ? ' · ' . $h($L['city']) : '') . '</div>'
        . '<div style="font-size:13.5px;color:#14203b;margin:14px 0 14px;line-height:1.5">' . $h($intro) . '</div>'
        . $btn('tel:+91' . $L['phone'], 'Call ' . $h($L['phone']), '#0a2a66')
        . $btn($wa, 'WhatsApp', '#1fa855')
        . ($L['email'] !== '' ? $btn('mailto:' . $h($L['email']), 'Email', '#f5a300', '#1b1500') : '')
        . '</td></tr>'
        . $section('Student details', $student)
        . $section('Campaign & source', $campaign)
        . $section('Visitor tracking', $visitor)
        . '<tr><td style="padding:22px 28px 26px;font-size:11.5px;color:#8b98bd;line-height:1.5">Location is approximate and derived from the visitor\'s IP address. Reply to this email to write to the student directly.</td></tr>'
        . '</table></td></tr></table></body></html>';
}

function send_lead_mail(array $config, array $lead, bool $partial): bool
{
    if ($config['smtp_user'] === '' || $config['notify_to'] === '') return false;
    require_once __DIR__ . '/vendor/autoload.php';
    try {
        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        $mail->isSMTP();
        $mail->Host       = $config['smtp_host'];
        $mail->Port       = $config['smtp_port'];
        $mail->SMTPAuth   = true;
        $mail->Username   = $config['smtp_user'];
        $mail->Password   = $config['smtp_pass'];
        $mail->SMTPSecure = $config['smtp_port'] === 465
            ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = 'UTF-8';
        $mail->Timeout = 12;
        $mail->setFrom($config['mail_from'], $config['mail_name']);
        foreach (array_filter(array_map('trim', explode(',', $config['notify_to']))) as $to) $mail->addAddress($to);
        if ($lead['email'] !== '') $mail->addReplyTo($lead['email'], $lead['name']);

        $mail->Subject = $partial
            ? '⚠️ Partial lead: ' . $lead['name'] . ' – ' . $lead['phone']
            : '✅ New enquiry: ' . $lead['name'] . ' – ' . ($lead['program'] ?: 'IIBS');
        $mail->isHTML(true);
        $mail->Body = build_email($lead, $partial);
        $mail->AltBody = "{$lead['status']}\nName: {$lead['name']}\nMobile: {$lead['phone']}\nEmail: {$lead['email']}\nCity: {$lead['city']}\n"
                       . "Program: {$lead['program']}\nIP: {$lead['ip']} ({$lead['location']})\nSource: {$lead['utm_source']} / {$lead['utm_campaign']}\nReceived: {$lead['received_at']}";
        $mail->send();
        return true;
    } catch (Throwable $e) {
        error_log('IIBS lead mail failed: ' . $e->getMessage());
        return false;
    }
}

/* ---------------------------------------------------------------- finish */

if (!$saved) {
    // CSV backup failed: the email is the only record, so send it before answering.
    if (!send_lead_mail($config, $lead, $partial)) {
        error_log('IIBS lead capture failed for ' . $lead['phone']);
        respond(false, 'Could not save your details. Please call +91 94776 74220.', $isAjax, 500);
    }
    if (!$partial) brochure_unlock();
    respond(true, '', $isAjax);
}

// The full form is filled in: this visitor may now download the brochures
if (!$partial) brochure_unlock();

if ($isAjax) {
    respond_then_continue();      // visitor gets an instant response...
    send_lead_mail($config, $lead, $partial); // ...email is sent afterwards
    exit;
}
send_lead_mail($config, $lead, $partial);
respond(true, '', $isAjax);
