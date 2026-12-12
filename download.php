<?php
/** Sends a brochure PDF, but only to a visitor who has submitted the enquiry form. */
declare(strict_types=1);
require __DIR__ . '/brochure.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: private, no-store');

$doc = is_string($_GET['doc'] ?? null) ? $_GET['doc'] : '';
$docs = brochure_docs();
if (!isset($docs[$doc])) {
    http_response_code(404);
    exit('File not found.');
}

// Form not filled yet: send the visitor to it
if (!brochure_unlocked()) {
    if (isset($_COOKIE['iibs_unlocked'])) brochure_cookie('iibs_unlocked', '', 1, false);
    header('Location: index.html?doc=' . $doc . '#enquire');
    exit;
}

$file = brochure_file($doc);
if ($file === null) {
    http_response_code(404);
    exit('This PDF is being updated. Please call +91 94776 74220 and we will send it to you.');
}
[$path, $saveAs] = $file;

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $saveAs . '"');
header('Content-Length: ' . filesize($path));
while (ob_get_level() > 0) ob_end_clean();
readfile($path);
