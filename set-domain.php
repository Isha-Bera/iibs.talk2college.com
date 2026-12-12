<?php
// Usage (command line):  php set-domain.php yourdomain.com
// Replaces YOUR-DOMAIN.com with your real domain in every page, the sitemap and robots.txt.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$domain = $argv[1] ?? '';
$domain = preg_replace('#^https?://#i', '', trim($domain));
$domain = rtrim($domain, '/');
if (!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $domain)) {
    fwrite(STDERR, "Usage: php set-domain.php yourdomain.com\n");
    exit(1);
}
$n = 0;
foreach (['index.html', 'thank-you.html', 'privacy.html', 'robots.txt', 'sitemap.xml'] as $f) {
    $p = __DIR__ . '/' . $f;
    if (!is_file($p)) continue;
    $s = file_get_contents($p);
    $c = substr_count($s, 'YOUR-DOMAIN.com');
    if ($c) { file_put_contents($p, str_replace('YOUR-DOMAIN.com', $domain, $s)); $n += $c; echo "$f: $c replaced\n"; }
}
echo "Done - $n replacements. Domain set to https://$domain/\n";
