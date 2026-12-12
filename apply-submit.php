<?php
declare(strict_types=1);
/**
 * Handles the online application form (apply.html).
 * Saves a printable copy under data/applications/ and emails it to the admissions inbox.
 */
date_default_timezone_set('Asia/Kolkata');
$config = require __DIR__ . '/config.php';
header('X-Robots-Tag: noindex, nofollow');

const HELP_LINE = 'Please call +91 94776 74220.';

function reply(bool $ok, string $error = '', int $code = 200, string $ref = ''): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => $ok, 'error' => $error, 'ref' => $ref]);
    exit;
}

/** Trimmed, length-capped text from a submitted value. Arrays and bad input become ''. */
function text($v, int $max = 100): string
{
    if (!is_string($v)) return '';
    $v = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

function field(string $key, int $max = 100): string
{
    return text($_POST[$key] ?? '', $max);
}

function h(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function nice_date(string $v): string
{
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d ? $d->format('d/m/Y') : $v;
}

/* ---------------------------------------------------------------- request checks */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reply(false, 'Invalid request.', 405);

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]) {
    reply(false, 'Invalid request.', 403);
}
// PHP empties $_POST when the upload is larger than post_max_size.
if (!$_POST) reply(false, 'The upload was too large. Please use a smaller photograph.', 413);
if (!empty($_POST['hp_field'])) reply(false, 'Could not submit. ' . HELP_LINE, 400);

/* ---------------------------------------------------------------- validate */

$required = [
    'name' => 'Student’s Name', 'gender' => 'Gender', 'dob' => 'Date of Birth', 'marital_status' => 'Marital Status',
    'nationality' => 'Nationality', 'father_name' => 'Father’s Name', 'mother_name' => 'Mother’s Name',
    'c_address' => 'Correspondence Address', 'c_city' => 'City', 'c_state' => 'State', 'c_pin' => 'Pin',
    'c_mobile' => 'Mobile', 'email' => 'E-mail Id', 'programme' => 'Programme', 'has_work' => 'Work experience',
    'has_passport' => 'Passport', 'student_place' => 'Applicant’s place',
    'student_date' => 'Applicant’s date',
    'parent_place' => 'Parent’s place', 'parent_date' => 'Parent’s date',
];
foreach ($required as $key => $label) {
    if (field($key) === '') reply(false, 'Please fill in: ' . $label, 422);
}
if (!preg_match('/^(\d{2})(\d{2})(\d{4})$/', field('dob'), $dob) || !checkdate((int)$dob[2], (int)$dob[1], (int)$dob[3])) {
    reply(false, 'Enter date of birth as DDMMYYYY.', 422);
}
if (!filter_var(field('email', 150), FILTER_VALIDATE_EMAIL)) reply(false, 'Enter a valid email address.', 422);
if (!preg_match('/^[6-9]\d{9}$/', field('c_mobile'))) reply(false, 'Enter a valid 10-digit mobile number.', 422);
if (!preg_match('/^\d{6}$/', field('c_pin'))) reply(false, 'Pin must be 6 digits.', 422);
$aadhaar = field('aadhaar1', 4) . field('aadhaar2', 4) . field('aadhaar3', 4);
if ($aadhaar !== '' && !preg_match('/^\d{12}$/', $aadhaar)) reply(false, 'Aadhaar number must be 12 digits.', 422);
if (!in_array(field('programme'), ['PGDM (Approved by AICTE)', 'MBA (Bengaluru City University)'], true)) {
    reply(false, 'Please select a programme.', 422);
}
if (empty($_POST['agree_student']) || empty($_POST['agree_parent'])) reply(false, 'Both declarations must be accepted.', 422);

$same = !empty($_POST['same_address']);
if (!$same && (field('p_address', 150) === '' || field('p_city') === '' || field('p_state') === '' || field('p_pin') === '')) {
    reply(false, 'Please fill in the permanent address.', 422);
}

$academic = is_array($_POST['academic'] ?? null) ? $_POST['academic'] : [];
foreach (['x' => 'X', 'xii' => 'XII'] as $key => $label) {
    foreach (['marks', 'year', 'institution', 'board'] as $col) {
        if (text($academic[$key][$col] ?? '') === '') reply(false, "Please complete the $label row in the academic record.", 422);
    }
}
$hasWork = field('has_work') === 'Yes';
$hasPassport = field('has_passport') === 'Yes';
if ($hasWork && (int)field('work_months') < 1) reply(false, 'Please enter your total work experience in months.', 422);
if ($hasPassport && field('passport_no') === '') reply(false, 'Please enter your passport number.', 422);

$types = [IMAGETYPE_JPEG => ['jpg', 'image/jpeg'], IMAGETYPE_PNG => ['png', 'image/png']];
$uploads = [
    'photo'        => ['photograph', '', 3],
    'student_sign' => ['applicant’s signature', '-applicant-signature', 1],
    'parent_sign'  => ['parent/guardian signature', '-parent-signature', 1],
];
$images = [];
foreach ($uploads as $key => [$label, $suffix, $maxMb]) {
    $file = $_FILES[$key] ?? null;
    if (!$file || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        reply(false, "Please upload the $label.", 422);
    }
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !isset($types[$info[2]]) || $file['size'] > $maxMb * 1024 * 1024) {
        reply(false, "The $label must be a JPG or PNG image under $maxMb MB.", 422);
    }
    $images[$key] = [
        'suffix' => $suffix,
        'ext'    => $types[$info[2]][0],
        'mime'   => $types[$info[2]][1],
        'data'   => (string)file_get_contents($file['tmp_name']),
    ];
}

/* ---------------------------------------------------------------- rate limit (valid submissions only) */

$appsDir = getenv('IIBS_APPS_DIR') ?: __DIR__ . '/data/applications';
$rateDir = $appsDir . '/.rate';
if (!is_dir($rateDir)) @mkdir($rateDir, 0750, true);
$rateFile = $rateDir . '/' . md5((string)($_SERVER['REMOTE_ADDR'] ?? '')) . '.json';
$now = time();
$hits = is_file($rateFile) ? (array)json_decode((string)file_get_contents($rateFile), true) : [];
$hits = array_values(array_filter($hits, static fn($t) => is_int($t) && $t > $now - 3600));
// Generous, because students at one college or cyber cafe share an address.
if (count($hits) >= 20) reply(false, 'Too many submissions from this network. Try again later. ' . HELP_LINE, 429);

/* ---------------------------------------------------------------- build the document */

$ref = 'IIBS-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

function section(string $title): string
{
    return '<h3 style="margin:22px 0 8px;font-size:14px;color:#fff;background:#00a8e8;display:inline-block;padding:4px 10px;border-radius:4px">' . h($title) . '</h3>';
}

function pairs(array $rows): string
{
    $out = '<table width="100%" cellpadding="6" cellspacing="0" style="border-collapse:collapse;font-size:13px">';
    foreach ($rows as $k => $v) {
        $out .= '<tr><td style="border:1px solid #dbe2ee;width:38%;color:#56637f">' . h($k) . '</td>'
              . '<td style="border:1px solid #dbe2ee;font-weight:bold">' . ($v === '' ? '&ndash;' : h($v)) . '</td></tr>';
    }
    return $out . '</table>';
}

function grid(array $head, array $rows): string
{
    $out = '<table width="100%" cellpadding="5" cellspacing="0" style="border-collapse:collapse;font-size:12px"><tr>';
    foreach ($head as $c) $out .= '<th style="border:1px solid #9cb6cc;background:#bfe6f8;text-align:left">' . h($c) . '</th>';
    $out .= '</tr>';
    foreach ($rows as $r) {
        $out .= '<tr>';
        foreach ($r as $c) $out .= '<td style="border:1px solid #9cb6cc">' . ($c === '' ? '&nbsp;' : h($c)) . '</td>';
        $out .= '</tr>';
    }
    return $out . '</table>';
}

/** Signature picture; document_html() swaps the marker for the real image source. */
function signature(string $label, string $key): string
{
    return '<div style="display:inline-block;margin:14px 24px 0 0;text-align:center;font-size:12px;color:#56637f">'
         . '<img src="<!--' . $key . '-->" width="240" alt="' . h($label) . '" style="display:block;border:1px solid #dbe2ee;margin-bottom:4px">'
         . h($label) . '</div>';
}

function address(string $p): array
{
    $std = field($p . '_std');
    return [
        'Address' => trim(field($p . '_address', 150) . ' ' . field($p . '_address2', 150)),
        'City' => field($p . '_city'),
        'State' => field($p . '_state'),
        'Pin' => field($p . '_pin'),
        'Phone' => trim(($std !== '' ? $std . ' - ' : '') . field($p . '_phone')),
        'Mobile' => field($p . '_mobile'),
    ];
}

$academicRows = [];
foreach (['x' => 'X', 'xii' => 'XII', 'grad' => 'Graduation', 'pg' => 'Post Graduation', 'others' => 'Others'] as $key => $label) {
    $row = [$label];
    foreach (['marks', 'year', 'stream', 'institution', 'board'] as $col) $row[] = text($academic[$key][$col] ?? '');
    $academicRows[] = $row;
}

$tests = is_array($_POST['tests'] ?? null) ? $_POST['tests'] : [];
$testRows = [];
foreach (['cat' => 'CAT', 'xat' => 'XAT', 'mat' => 'MAT', 'atma' => 'ATMA', 'cmat' => 'CMAT', 'other' => 'Other Test Exam'] as $key => $label) {
    $testRows[] = [$label, text($tests[$key]['score'] ?? ''), text($tests[$key]['reg'] ?? ''), nice_date(text($tests[$key]['date'] ?? ''))];
}

$work = $hasWork && is_array($_POST['work'] ?? null) ? $_POST['work'] : [];
$workRows = [];
for ($i = 0; $i < 4; $i++) {
    $row = [];
    foreach (['organisation', 'designation', 'from', 'to'] as $col) $row[] = text($work[$i][$col] ?? '');
    if (implode('', $row) !== '') $workRows[] = $row;
}

$sources = is_array($_POST['sources'] ?? null) ? array_filter(array_map('text', $_POST['sources'])) : [];

$name = field('name');
$programme = field('programme');
$permanent = $same ? array_merge(address('c'), ['Mobile' => field('c_mobile')]) : address('p');

$body = pairs([
        'Reference No.' => $ref,
        'Submitted on' => date('d M Y, h:i A') . ' IST',
        'Programme applied for' => $programme,
    ])
    . section('Personal Information')
    . pairs([
        'Student’s Name' => $name,
        'Gender' => field('gender'),
        'Date of Birth' => $dob[1] . '/' . $dob[2] . '/' . $dob[3],
        'Marital Status' => field('marital_status'),
        'Place of Birth' => field('birth_place'),
        'Nationality' => field('nationality'),
        'Religion' => field('religion'),
        'Father’s Name' => field('father_name'),
        'Father’s Occupation' => field('father_occupation'),
        'Mother’s Name' => field('mother_name'),
        'Mother’s Occupation' => field('mother_occupation'),
        'Medical Disability' => field('disability', 150),
        'Blood Group' => field('blood_group'),
        'Aadhaar Card No.' => trim(chunk_split($aadhaar, 4, ' ')),
        'Father’s Gross Annual Income' => field('income'),
    ])
    . section('Correspondence Address')
    . pairs(array_merge(address('c'), ['E-mail Id' => field('email', 150), 'Alternate Mobile' => field('alt_mobile')]))
    . section('Permanent Address' . ($same ? ' (same as correspondence)' : ''))
    . pairs($permanent)
    . section('Academic Record')
    . grid(['Examination', 'Marks', 'Year', 'Stream', 'Institution', 'Board/University'], $academicRows)
    . pairs(['Final exam appearing (month / year)' => trim(field('final_month') . ' ' . field('final_year'))])
    . section('Entrance Test Details')
    . grid(['Examination', 'Score', 'Registration No.', 'Date Taken'], $testRows)
    . pairs(['Other test (specified)' => field('other_test')])
    . section('Work Experience')
    . pairs(['Work experience' => $hasWork ? 'Yes, ' . (int)field('work_months') . ' months' : 'No'])
    . ($workRows ? grid(['Organisation', 'Designation', 'From', 'To'], $workRows) : '')
    . section('Passport')
    . pairs($hasPassport
        ? ['Passport No.' => field('passport_no'), 'Year of expiry' => field('passport_expiry'), 'Issued at' => field('passport_place')]
        : ['Passport' => 'No'])
    . section('Activities and Achievements')
    . pairs([
        'Extra curricular activities and interests' => field('activities', 600),
        'Academic achievements' => field('academic_achievements', 600),
        'Non academic achievements' => field('other_achievements', 600),
        'Came to know through' => implode(', ', $sources),
        'Others (specified)' => field('source_other'),
        'Preference of GD & PI Centre' => field('gdpi_centre'),
    ])
    . section('Declarations')
    . '<p style="font-size:12px;color:#56637f">The applicant and the parent/guardian each ticked their declaration and the terms and conditions, and uploaded an image of their signature.</p>'
    . pairs([
        'Applicant’s place and date' => field('student_place') . ', ' . nice_date(field('student_date')),
        'Parent’s place and date' => field('parent_place') . ', ' . nice_date(field('parent_date')),
    ])
    . signature('Signature of the applicant', 'student_sign')
    . signature('Parent/Guardian signature', 'parent_sign')
    . section('For office use only')
    . '<p style="font-size:13px;line-height:2.4">Date of Receipt ______________ &nbsp; Receipt No ______________ &nbsp; Acknowledgment sent on ______________<br>'
    . 'Documents Missing 1 ____________ 2 ____________ 3 ____________ 4 ____________<br>'
    . 'Application verified by ______________________ &nbsp; Date ______________<br>'
    . 'Test Score ______________ &nbsp; Prescribed Fees ______________<br>'
    . 'Selected / Not Selected ______________ &nbsp; Decision notified on ______________<br><br>Director’s Signature</p>';

/** @param array<string,string> $src image source for 'photo', 'student_sign' and 'parent_sign' */
function document_html(string $body, array $src): string
{
    // Typed text is HTML-escaped, so it can never contain these markers.
    foreach (['student_sign', 'parent_sign'] as $key) $body = str_replace('<!--' . $key . '-->', $src[$key], $body);
    return '<!doctype html><html><head><meta charset="utf-8"><title>IIBS Application</title></head>'
        . '<body style="margin:0;padding:16px;background:#fff;color:#14203b;font-family:Segoe UI,Arial,sans-serif">'
        . '<div style="max-width:720px;margin:0 auto">'
        . '<table width="100%"><tr><td><h2 style="margin:0;color:#0a2a66">International Institute of Business Studies</h2>'
        . '<div style="font-size:16px;color:#00a8e8;font-weight:bold">Online Application Form &middot; Bengaluru</div></td>'
        . '<td align="right" width="130"><img src="' . $src['photo'] . '" width="120" alt="Applicant photograph" style="border:1px solid #999"></td></tr></table>'
        . '<div style="height:12px"></div>' . $body . '</div></body></html>';
}

/* ---------------------------------------------------------------- save a copy, then email it */

$saved = (is_dir($appsDir) || @mkdir($appsDir, 0750, true));
if ($saved) {
    // Applications hold ID numbers, so block web access even if data/.htaccess is missing on the server.
    if (!is_file($appsDir . '/.htaccess')) @file_put_contents($appsDir . '/.htaccess', "Require all denied\n");
    $names = [];
    foreach ($images as $key => $img) {
        $names[$key] = $ref . $img['suffix'] . '.' . $img['ext'];
        $saved = $saved && @file_put_contents($appsDir . '/' . $names[$key], $img['data']) !== false;
    }
    $saved = $saved && @file_put_contents($appsDir . '/' . $ref . '.html', document_html($body, $names)) !== false;
}

function send_application(array $config, string $body, string $ref, string $name, string $programme, array $images): bool
{
    if ($config['smtp_user'] === '' || $config['apply_to'] === '') return false;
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
        $mail->Timeout = 20;
        $mail->setFrom($config['mail_from'], 'IIBS Online Applications');
        foreach (array_filter(array_map('trim', explode(',', $config['apply_to']))) as $to) $mail->addAddress($to);
        $mail->addReplyTo(field('email', 150), $name);

        $cid = $inline = [];
        foreach ($images as $key => $img) {
            $file = $ref . $img['suffix'] . '.' . $img['ext'];
            $mail->addStringEmbeddedImage($img['data'], $key, $file, 'base64', $img['mime']);
            $mail->addStringAttachment($img['data'], $file, 'base64', $img['mime']);
            $cid[$key] = 'cid:' . $key;
            $inline[$key] = 'data:' . $img['mime'] . ';base64,' . base64_encode($img['data']);
        }
        // A self-contained copy that can be opened and printed.
        $mail->addStringAttachment(document_html($body, $inline), $ref . '.html', 'base64', 'text/html');

        $mail->Subject = 'New application: ' . $name . ' – ' . $programme . ' (' . $ref . ')';
        $mail->isHTML(true);
        $mail->Body = document_html($body, $cid);
        $mail->AltBody = "New application $ref\nName: $name\nProgramme: $programme\nMobile: " . field('c_mobile')
                       . "\nEmail: " . field('email', 150) . "\nThe full form is in the attached HTML file.";
        $mail->send();
        return true;
    } catch (Throwable $e) {
        error_log('IIBS application mail failed (' . $ref . '): ' . $e->getMessage());
        return false;
    }
}

$sent = send_application($config, $body, $ref, $name, $programme, $images);
if (!$sent) error_log('IIBS application ' . $ref . ($saved ? ' saved but not emailed' : ' lost: not saved or emailed'));
if (!$saved && !$sent) reply(false, 'Could not submit your application. ' . HELP_LINE, 500);

$hits[] = $now;
@file_put_contents($rateFile, json_encode($hits), LOCK_EX);
reply(true, '', 200, $ref);
