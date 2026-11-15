<?php
/**
 * Website brands: the Assur Plus entry point (legacy/assurplus/index.php, document root of assurplus.mcedge.sn) next to
 * the I'KARANGE site. Local only, read-only (no database write).
 *
 *   php dev/test-brands.php [--port=8093]
 *
 * Starts two built-in servers with the environment of dev/serve.sh: the I'KARANGE site (port) and the Assur Plus
 * entry point (port + 1), then checks the brand of the pages, the static files served by the entry point and that
 * nothing else of the site is reachable through it (.env, config, sources, traversal).
 */

$repo = dirname(__DIR__);
$port = 8093;
foreach ($argv as $arg) {
    if (preg_match('/^--port=(\d+)$/', $arg, $m)) $port = (int)$m[1];
}
$ikUrl = "http://127.0.0.1:$port";
$apUrl = 'http://127.0.0.1:' . ($port + 1);

$pass = 0;
$fail = 0;
function check(bool $ok, string $label): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . "\n";
}

/** [status, content-type, body] — no redirect following, raw path (no normalisation). */
function get(string $url, array $headers = []): array
{
    $ctx = stream_context_create(['http' => [
        'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 10,
        'header' => implode("\r\n", $headers),
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    $type = '';
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $status = (int)$m[1];
        if (stripos($h, 'Content-Type:') === 0) $type = trim(substr($h, 13));
    }
    return [$status, $type, (string)$body];
}

$env = 'eval "$(grep "^export" dev/serve.sh)"';
$servers = [];
$log = sys_get_temp_dir() . '/ikarange-test-brands-' . getmypid() . '.log';
foreach ([
    [$port, "php -S 127.0.0.1:$port -t legacy/ikarange/public dev/router.php"],
    [$port + 1, 'php -S 127.0.0.1:' . ($port + 1) . ' legacy/assurplus/index.php'],
] as [$p, $cmd]) {
    $servers[] = proc_open(['bash', '-c', "$env; export APP_URL=http://127.0.0.1:$p/; exec $cmd"], [
        0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a'],
    ], $pipes, $repo);
}
register_shutdown_function(function () use (&$servers) {
    foreach ($servers as $s) { proc_terminate($s); proc_close($s); }
});
foreach ([$ikUrl, $apUrl] as $u) {
    for ($i = 0; $i < 50 && get("$u/login")[0] === 0; $i++) usleep(100000);
}

echo "I'KARANGE ($ikUrl)\n";
[$st, , $body] = get("$ikUrl/login");
check($st === 200, "/login → 200 ($st)");
check(str_contains($body, '<title>Connexion – I&#039;KARANGE</title>'), 'title I\'KARANGE');
check(str_contains($body, 'src="/images/logo-full.png"'), 'I\'KARANGE logo');
check(str_contains($body, "I'KARANG&Eacute;</h2>"), 'name under the logo');
check(str_contains($body, 'href="/manifest.json"') && str_contains($body, 'content="#2dd4a8"'), 'manifest and theme colour');
check(!str_contains($body, 'assurplus/') && !str_contains($body, '--sidebar-bg: #003D2E'), 'nothing of the Assur Plus brand');

echo "Assur Plus ($apUrl)\n";
[$st, , $body] = get("$apUrl/login");
check($st === 200, "/login → 200 ($st)");
check(str_contains($body, '<title>Connexion – Assur Plus</title>'), 'title Assur Plus');
check(str_contains($body, 'src="/images/assurplus/logo.svg"'), 'Assur Plus logo');
check(!str_contains($body, '</h2>') || !str_contains($body, "KARANG"), 'no I\'KARANGE name on the login page');
check(str_contains($body, 'href="/manifest-assurplus.json"') && str_contains($body, 'content="#00C896"'), 'manifest and theme colour');
check(str_contains($body, '--sidebar-bg: #003D2E'), 'Assur Plus colours');
check(!str_contains($body, 'KARANG'), 'no I\'KARANGE text at all');
[$st] = get("$apUrl/tiers-payant");
check($st === 302, "/tiers-payant without a session → 302 ($st)");
[$st] = get("$apUrl/api/mobile/v1/me", ['Accept: application/json']);
check($st === 401, "/api/mobile/v1/me without a token → 401 ($st)");
[$st, , $body] = get("$apUrl/assurplus/confidentialite");
check($st === 200, "/assurplus/confidentialite → 200 ($st)");

echo "Static files through the Assur Plus entry point\n";
$public = "$repo/legacy/ikarange/public";
foreach ([
    '/images/assurplus/logo.svg' => 'image/svg+xml',
    '/images/assurplus/icon.svg' => 'image/svg+xml',
    '/images/assurplus/icon-192.png' => 'image/png',
    '/images/assurplus/icon-512.png' => 'image/png',
    '/images/logo-icon.png' => 'image/png',
] as $path => $type) {
    [$st, $ct, $body] = get($apUrl . $path);
    check($st === 200 && str_starts_with($ct, $type) && $body === file_get_contents($public . $path), "$path → 200 $type, same bytes");
}
[$st, $ct, $body] = get("$apUrl/manifest-assurplus.json");
$manifest = json_decode($body, true);
check($st === 200 && str_starts_with($ct, 'application/json') && is_array($manifest), '/manifest-assurplus.json → 200 JSON');
foreach ($manifest['icons'] ?? [] as $icon) {
    check(is_file($public . $icon['src']), "manifest icon {$icon['src']} exists");
}
$mtime = gmdate('D, d M Y H:i:s', filemtime("$public/images/assurplus/logo.svg") + 60) . ' GMT';
[$st] = get("$apUrl/images/assurplus/logo.svg", ["If-Modified-Since: $mtime"]);
check($st === 304, "If-Modified-Since → 304 ($st)");

echo "Nothing else reachable through the Assur Plus entry point\n";
foreach ([
    '/.env', '/../ikarange/.env', '/images/../../.env', '/images/%2e%2e/%2e%2e/.env', '/images/..%2f..%2f.env',
    '/config/app.php', '/config/brands.php', '/config/subscription/formulas.local.json',
    '/config/subscription/matrix.local.json', '/config/subscription/questionnaire.json',
    '/src/bootstrap.php', '/public/index.php', '/index.php', '/.htaccess', '/images/assurplus/',
    '/fadpaydikarangex_mysql_db.sql', '/storage/mail/x.eml', '/images/.hidden.png',
] as $path) {
    [$st, $ct, $body] = get($apUrl . $path);
    $leak = str_contains($body, 'DB_PASS') || str_contains($body, '<?php') || str_contains($body, '"formulas"');
    check(in_array($st, [404, 400], true) && !$leak, "$path → $st, no file content");
}

$errors = is_file($log) ? preg_grep('/(Fatal|Warning|Parse error|Deprecated)/', file($log)) : [];
check(!$errors, 'no PHP error in the server log' . ($errors ? ': ' . trim(reset($errors)) : ''));
@unlink($log);

echo "\n" . ($fail ? 'FAIL' : 'PASS') . ": $pass check(s) passed, $fail failed\n";
exit($fail ? 1 : 0);
