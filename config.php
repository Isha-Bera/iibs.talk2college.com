<?php
// Loads settings from .env (never commit or expose that file).
$env = [];
$file = __DIR__ . '/.env';
if (is_readable($file)) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
        [$k, $v] = explode('=', $line, 2);
        $env[trim($k)] = trim(trim($v), "\"'");
    }
}

return [
    'smtp_host'   => $env['MAIL_HOST'] ?? 'smtp.gmail.com',
    'smtp_port'   => (int)($env['MAIL_PORT'] ?? 587),
    'smtp_user'   => getenv('IIBS_NO_MAIL') ? '' : ($env['MAIL_USERNAME'] ?? 'chanchalghosh123@gmail.com'),   // IIBS_NO_MAIL=1 disables email (testing)
    'smtp_pass'   => $env['MAIL_PASSWORD'] ?? '',   // set it in .env, never here
    'mail_from'   => $env['MAIL_FROM_EMAIL'] ?? ($env['MAIL_USERNAME'] ?? 'chanchalghosh123@gmail.com'),
    'mail_name'   => $env['MAIL_FROM_NAME'] ?? 'IIBS Admissions Leads',
    'notify_to'   => $env['MAIL_RECIPIENT'] ?? 'chanchalghosh123@gmail.com',
    // Where online application forms (apply.html) are emailed; defaults to the lead inbox
    'apply_to'    => ($env['APPLICATION_RECIPIENT'] ?? '') ?: ($env['MAIL_RECIPIENT'] ?? 'chanchalghosh123@gmail.com'),
    // A backup copy of every lead is always saved here (blocked from web access)
    'csv_file'    => getenv('IIBS_LEADS_FILE') ?: (__DIR__ . '/data/leads.csv'),
    // Minimum seconds between page load and submit (bot filter)
    'min_seconds' => 3,
    // Spam guard: max form submissions per IP per hour
    'rate_limit'  => 12,
    // Password for admin.php (lead viewer). Leave empty to disable admin.php.
    'admin_password' => $env['ADMIN_PASSWORD'] ?? '',
];
