<?php
/**
 * Locked brochure downloads.
 * submit.php calls brochure_unlock() after a student submits the full form;
 * download.php only hands out a PDF when brochure_unlocked() is true.
 *
 * The PDFs live in data/brochures/ (the web server blocks that folder).
 * To add or replace one, just copy the PDF into it. The file name decides which
 * button it belongs to; if two files match, the newest one is used.
 */
declare(strict_types=1);

const BROCHURE_DIR  = __DIR__ . '/data/brochures';
const BROCHURE_DAYS = 30;   // how long a student stays unlocked after filling the form

/** key => [words the PDF's file name must contain, name the student's download is saved as] */
function brochure_docs(): array
{
    return [
        'brochure' => [['BROCHURE'],         'IIBS-Placement-Brochure-2027-29.pdf'],
        'nextgen'  => [['NEXTGEN'],          'IIBS-PGDM-NextGen-Fee-Structure-2027-29.pdf'],
        'mba'      => [['MBAPRIME', 'FEE'],  'IIBS-MBA-Prime-Fee-Structure-2027-29.pdf'],
        'pgdm'     => [['PGDMPRIME', 'FEE'], 'IIBS-PGDM-Prime-Fee-Structure-2027-29.pdf'],
    ];
}

/** Newest PDF whose name contains every word (spaces, dashes, underscores and case are ignored). */
function brochure_match(array $words): ?string
{
    $best = null;
    foreach (glob(BROCHURE_DIR . '/*') ?: [] as $path) {
        if (!preg_match('/\.pdf$/i', $path)) continue;
        $name = preg_replace('/[^A-Z0-9]/', '', strtoupper(basename($path))) ?? '';
        foreach ($words as $w) {
            if (strpos($name, $w) === false) continue 2;
        }
        if ($best === null || filemtime($path) > filemtime($best)) $best = $path;
    }
    return $best;
}

/** [file to send, name to save it as]. Until a programme's own PDF is added, the main brochure is sent. */
function brochure_file(string $key): ?array
{
    $docs = brochure_docs();
    foreach ([$key, 'brochure'] as $k) {
        $path = brochure_match($docs[$k][0]);
        if ($path !== null) return [$path, $docs[$k][1]];
    }
    return null;
}

/** Private random key used to sign the unlock cookie, so it cannot be faked. */
function brochure_secret(): string
{
    $f = __DIR__ . '/data/.download-key';
    if (!is_file($f)) {
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0750, true);
        @file_put_contents($f, bin2hex(random_bytes(32)), LOCK_EX);
    }
    return trim((string)@file_get_contents($f));
}

function brochure_cookie(string $name, string $value, int $expires, bool $httpOnly): void
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => $https, 'httponly' => $httpOnly, 'samesite' => 'Lax']);
}

function brochure_unlock(): void
{
    $secret = brochure_secret();
    if ($secret === '') return;
    $until = time() + BROCHURE_DAYS * 86400;
    brochure_cookie('iibs_dl', $until . '.' . hash_hmac('sha256', (string)$until, $secret), $until, true);
    brochure_cookie('iibs_unlocked', '1', $until, false);   // only tells the page's script not to ask again
}

function brochure_unlocked(): bool
{
    [$until, $sig] = array_pad(explode('.', (string)($_COOKIE['iibs_dl'] ?? ''), 2), 2, '');
    $secret = brochure_secret();
    return $secret !== '' && ctype_digit($until) && (int)$until > time()
        && hash_equals(hash_hmac('sha256', $until, $secret), $sig);
}
