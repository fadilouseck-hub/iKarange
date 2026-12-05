<?php
/**
 * Website brands: the Assur Plus entry point (legacy/assurplus/index.php, document root of assurplus.mcedge.sn) next to
 * the I'KARANGE site. Local only (the LOCAL database of dev/serve.sh, never production).
 *
 *   php dev/test-brands.php [--port=8093] [--keep]
 *   php dev/test-brands.php --cleanup   (removes what an interrupted or --keep run left: organizations "test-br-%")
 *
 * Starts two built-in servers with the environment of dev/serve.sh: the I'KARANGE site (port) and the Assur Plus
 * entry point (port + 1), then checks the brand of the pages, the static files served by the entry point and that
 * nothing else of the site is reachable through it (.env, config, sources, traversal).
 *
 * Business vocabulary (term(), config/brands.php): every term used by the code exists; in a TEMPORARY fictional
 * organization ("Test BR … (fictif)", slug test-br-…: two policyholders, members, an invoice, two staff accounts with a
 * random password that is never printed), the policyholders page, menu, dashboard, access profile editor, messages,
 * CSV template and import, printed statement and assistant say "Entreprise" on I'KARANGE and "Souscripteur" on Assur
 * Plus; the "Bénéficiaires" button of each policyholder (member count, hidden without the "adherents" permission) and
 * the Adhérents page filtered by ?entreprise_id= (organization scoping). The organization and everything in it is
 * removed at the end unless --keep is given.
 */

$repo = dirname(__DIR__);
$port = 8093;
foreach ($argv as $arg) {
    if (preg_match('/^--port=(\d+)$/', $arg, $m)) $port = (int)$m[1];
}
$keep = in_array('--keep', $argv, true);

/** Local database of dev/serve.sh (the same one the test servers use); refuses any non-local host. */
function localDb(string $repo): PDO
{
    $cfg = [];
    foreach (file("$repo/dev/serve.sh", FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (!str_starts_with(trim($line), 'export ')) continue;
        preg_match_all('/\b(DB_HOST|DB_PORT|DB_NAME|DB_USER|DB_PASS)=("[^"]*"|\'[^\']*\'|\S*)/', $line, $m, PREG_SET_ORDER);
        foreach ($m as [, $k, $v]) $cfg[$k] = trim($v, "\"'");
    }
    if (!in_array($cfg['DB_HOST'] ?? '', ['127.0.0.1', 'localhost'], true)) {
        fwrite(STDERR, "Refusing to run against a non-local database.\n");
        exit(1);
    }
    return new PDO("mysql:host={$cfg['DB_HOST']};port=" . ($cfg['DB_PORT'] ?? '3306') . ";dbname={$cfg['DB_NAME']};charset=utf8mb4",
        $cfg['DB_USER'] ?? '', $cfg['DB_PASS'] ?? '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
}

/** Removes the fictional organizations of this test (slug test-br-…) and every row in them. */
function cleanupVocabularyOrgs(PDO $pdo, ?array $orgIds = null): int
{
    if ($orgIds === null) {
        $orgIds = $pdo->query("SELECT id FROM organizations WHERE slug LIKE 'test-br-%' AND (name LIKE 'Test BR %' OR (slug LIKE 'test-br-%-ik' AND name = 'I''KARANGE'))")->fetchAll(PDO::FETCH_COLUMN);
    }
    $orgIds = array_values(array_filter(array_map('intval', $orgIds)));
    if (!$orgIds) return 0;
    $in = implode(',', $orgIds);
    foreach (["DELETE FROM factures_entreprises WHERE org_id IN ($in)", "DELETE FROM adherents WHERE org_id IN ($in)",
                 "DELETE FROM baremes WHERE org_id IN ($in)", "DELETE FROM entreprises WHERE org_id IN ($in)",
                 "DELETE FROM access_audit WHERE org_id IN ($in)", "DELETE FROM users WHERE org_id IN ($in)",
                 "DELETE FROM access_profiles WHERE org_id IN ($in)", "DELETE FROM organizations WHERE id IN ($in)"] as $sql) {
        $pdo->exec($sql);
    }
    return count($orgIds);
}

if (in_array('--cleanup', $argv, true)) {
    $n = cleanupVocabularyOrgs(localDb($repo));
    echo "Removed $n test organization(s).\n";
    exit(0);
}
$ikUrl = "http://127.0.0.1:$port";
$apUrl = 'http://127.0.0.1:' . ($port + 1);

$pass = 0;
$fail = 0;
function check(bool $ok, string $label): bool
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ✓ ' : '  ✗ ') . $label . "\n";
    return $ok;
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

/**
 * Browser-like request with a cookie jar (shared by both servers: same host, same session store) and the CSRF token.
 * $body: array → JSON, string → raw; $files: multipart fields (CURLFile). Returns [status, json, body].
 */
function req(string $method, string $url, string $jar, mixed $body = null, string $csrf = '', array $files = []): array
{
    $ch = curl_init($url);
    $h = ['Accept: application/json'];
    if ($csrf !== '') $h[] = 'X-CSRF-TOKEN: ' . $csrf;
    if ($files) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $files);
    } elseif (is_array($body)) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        $h[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
    $response = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch); // writes the cookie jar
    return [$status, json_decode($response, true), $response];
}

/** HTML page through the jar (no Accept: application/json, so pages render). [status, body] */
function page(string $url, string $jar): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30]);
    $response = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    return [$status, $response];
}

/** A JavaScript string as the pages print it inside an attribute: e(termJs(...)). */
function e2(string $text): string
{
    return htmlspecialchars(json_encode($text, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrfOf(string $html): string
{
    return preg_match('/<meta name="csrf-token" content="([^"]+)"/', $html, $m) ? $m[1] : '';
}

/** Text a person reads: no scripts, styles or comments; with placeholder / title / aria-label / alt values. */
function visibleText(string $html): string
{
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>|<!--.*?-->#si', ' ', $html);
    preg_match_all('#\s(?:placeholder|title|aria-label|alt)="([^"]*)"#i', $html, $attrs);
    $text = preg_replace('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', ' ', $html) . ' ' . implode(' ', $attrs[1]); // quoted ">" kept inside the tag
    return preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/** Label of a menu entry (sidebar) by its href, null when absent. */
function menuLabel(string $html, string $href): ?string
{
    if (!preg_match('#<ul class="ik-nav">(.*?)</ul>#s', $html, $nav)) return null;
    return preg_match('#<a href="' . preg_quote($href, '#') . '">\s*<i[^>]*></i>\s*<span>([^<]*)</span>#', $nav[1], $m)
        ? html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
}

/**
 * Syntax of a page's inline scripts and of its Alpine expressions (x-text, :title, :aria-label, :href, x-show) with
 * node --check: the brand terms are injected into them. [] when node is missing (skipped), else error messages.
 */
function scriptErrors(string $html, string $dir, string $name): ?array
{
    $node = trim((string)shell_exec('command -v node 2>/dev/null'));
    if ($node === '') return null;
    preg_match_all('#<script>(.*?)</script>#s', $html, $scripts);
    preg_match_all('#\s(?:x-text|:title|:aria-label|:href|x-show)="([^"]*)"#', $html, $exprs);
    $files = [];
    foreach ($scripts[1] as $i => $js) $files["script $i"] = $js;
    $files['alpine expressions'] = implode("\n", array_map(fn($x) => '(function () { return (' . html_entity_decode($x, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '); });', $exprs[1]));
    $bad = [];
    foreach ($files as $label => $js) {
        $file = "$dir/" . $name . '-' . md5($label) . '.js';
        file_put_contents($file, $js);
        $out = [];
        exec(escapeshellarg($node) . ' --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
        @unlink($file);
        if ($code !== 0) $bad[] = "$label: " . implode(' ', array_slice($out, 0, 4));
    }
    return $bad;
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

echo "Brand of the mobile API, the Wallet card, e-mails and PDFs\n";
/** Runs $code after the bootstrap in a fresh PHP process (REQUEST_URI = $uri, APP_BRAND env = $envBrand): JSON result. */
$brandProbe = function (string $uri, string $envBrand = '') use ($repo): array {
    $code = '$_SERVER["REQUEST_URI"] = ' . var_export($uri, true) . '; require "src/bootstrap.php";'
        . ' require_once "src/core/Mailer.php"; require_once "src/core/AppleWallet.php"; require_once "src/core/Pdf.php";'
        . ' $m = new ReflectionMethod(AppleWallet::class, "buildPassJson"); $m->setAccessible(true);'
        . ' $pass = json_decode($m->invoke(new AppleWallet(), ["id" => 1, "nom" => "TEST", "prenom" => "Fictif", "matricule" => "T-1", "org_name" => "I\'KARANGE"]), true);'
        . ' $back = array_column($pass["generic"]["backFields"] ?? [], "value", "key");'
        . ' $pdf = new Pdf("Test"); $pdf->text("x"); preg_match("/\\/Producer \\(([^)]*)\\)/", $pdf->output(), $pm);'
        . ' echo json_encode(["brand" => brand("name"), "org" => orgDisplayName("I\'KARANGE"), "other" => orgDisplayName("Mutuelle Test"),'
        . ' "mailer" => Mailer::mailerName(), "walletOrg" => $pass["organizationName"] ?? null, "walletDesc" => $pass["description"] ?? null,'
        . ' "walletLogo" => $pass["logoText"] ?? null, "walletBack" => $back["org"] ?? null, "serial" => $pass["serialNumber"] ?? null, "pdf" => $pm[1] ?? null]);';
    $env = ['PATH' => getenv('PATH') ?: '/usr/bin:/bin'] + ($envBrand !== '' ? ['APP_BRAND' => $envBrand] : []);
    $proc = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, "$repo/legacy/ikarange", $env);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); proc_close($proc);
    return json_decode((string)$out, true) ?: ['error' => trim($err . ' ' . $out)];
};
$mob = $brandProbe('/api/mobile/v1/me');
check(($mob['brand'] ?? '') === 'Assur Plus', 'mobile API (/api/mobile/…, called on the I\'KARANGE address): brand Assur Plus' . (isset($mob['error']) ? ': ' . $mob['error'] : ''));
check(($mob['org'] ?? '') === 'Assur Plus' && ($mob['other'] ?? '') === 'Mutuelle Test', 'mobile API: the platform\'s organization "I\'KARANGE" is named Assur Plus (insurerName / productName); other organizations keep their name');
check(($mob['walletOrg'] ?? '') === 'Assur Plus' && ($mob['walletDesc'] ?? '') === "Carte d'adhérent Assur Plus" && ($mob['walletLogo'] ?? '') === 'Assur Plus'
    && str_starts_with((string)($mob['walletBack'] ?? ''), 'Assur Plus'), 'Wallet card from the mobile API: organization, description, logo text and back field "Assur Plus"');
check(str_starts_with((string)($mob['serial'] ?? ''), 'IKARANGE-1-'), 'Wallet serial number keeps its prefix (passes already in Wallet stay the same pass)');
check(($mob['mailer'] ?? '') === 'Assur Plus' && ($mob['pdf'] ?? '') === 'Assur Plus', 'mobile API: X-Mailer and PDF producer "Assur Plus"');
$ap = $brandProbe('/souscriptions', 'assurplus');
check(($ap['walletOrg'] ?? '') === 'Assur Plus' && ($ap['mailer'] ?? '') === 'Assur Plus' && ($ap['pdf'] ?? '') === 'Assur Plus', 'Assur Plus site: Wallet card, X-Mailer and PDF producer "Assur Plus"');
$ik = $brandProbe('/souscriptions');
check(($ik['brand'] ?? '') === "I'KARANGE" && ($ik['org'] ?? '') === "I'KARANGE" && ($ik['walletOrg'] ?? '') === "I'KARANGE"
    && ($ik['mailer'] ?? '') === "I'KARANGE" && ($ik['pdf'] ?? '') === "I'KARANGE", 'I\'KARANGE site: everything stays I\'KARANGE');

echo "Business vocabulary: Entreprise (I'KARANGE) / Souscripteur (Assur Plus)\n";
$brands = require "$repo/legacy/ikarange/config/brands.php";
[$ikTerms, $apTerms] = [$brands['ikarange']['terms'] ?? [], $brands['assurplus']['terms'] ?? []];
check(($ikTerms['entreprises'] ?? '') === 'Entreprises' && ($apTerms['entreprises'] ?? '') === 'Souscripteurs'
    && ($ikTerms['factures_entreprises'] ?? '') === 'Factures entreprises' && ($apTerms['factures_entreprises'] ?? '') === 'Factures souscripteurs',
    'terms: "Entreprises" on I\'KARANGE, "Souscripteurs" on Assur Plus');
$missing = array_keys(array_diff_key($apTerms, $ikTerms));
check(!$missing, 'every Assur Plus term has its I\'KARANGE value (fallback)' . ($missing ? ': ' . implode(', ', $missing) : ''));
$used = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$repo/legacy/ikarange/src", FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    if ($file->getExtension() !== 'php') continue;
    preg_match_all("/\\bterm(?:Js)?\\('([A-Za-z_]+)'\\)/", (string)file_get_contents($file->getPathname()), $m);
    foreach ($m[1] as $key) $used[$key] = true;
}
$unknown = array_keys(array_diff_key($used, $ikTerms));
check(count($used) >= 20 && !$unknown, count($used) . ' term keys used by the code, all defined' . ($unknown ? ': unknown ' . implode(', ', $unknown) : ''));

$pdo = null;
$orgIds = [];
$scratch = sys_get_temp_dir() . '/ikarange-test-brands-' . getmypid();
@mkdir($scratch, 0700, true);
try {
    $pdo = localDb($repo);
    $stamp = date('His') . bin2hex(random_bytes(2));
    $insert = function (string $sql, array $params) use ($pdo): int {
        $pdo->prepare($sql)->execute($params);
        return (int)$pdo->lastInsertId();
    };
    // Two fictional organizations: ours, and another one whose policyholder must stay invisible
    foreach (['' => 'main', '-autre' => 'other'] as $suffix => $k) {
        $orgIds[$k] = $insert('INSERT INTO organizations (name, slug, is_active) VALUES (?, ?, 1)', ["Test BR $stamp$suffix (fictif)", "test-br-$stamp$suffix"]);
    }
    // Policyholder names start with a 3-letter prefix no member uses (the import derives matricules from it)
    $prefix = 'ZBR';
    $free = $pdo->prepare('SELECT COUNT(*) FROM adherents WHERE matricule LIKE ?');
    for ($i = 0; $i < 50; $i++) {
        $free->execute([$prefix . '-%']);
        if ((int)$free->fetchColumn() === 0) break;
        $prefix = 'Z' . chr(65 + random_int(0, 25)) . chr(65 + random_int(0, 25));
    }
    $entA = "$prefix Souscripteur A $stamp (fictif)";
    $entB = "$prefix Souscripteur B $stamp (fictif)";
    $ent = [
        'a' => $insert('INSERT INTO entreprises (org_id, raison_sociale, statut) VALUES (?, ?, ?)', [$orgIds['main'], $entA, 'actif']),
        'b' => $insert('INSERT INTO entreprises (org_id, raison_sociale, statut) VALUES (?, ?, ?)', [$orgIds['main'], $entB, 'actif']),
        'other' => $insert('INSERT INTO entreprises (org_id, raison_sociale, statut) VALUES (?, ?, ?)', [$orgIds['other'], "$prefix Autre org $stamp (fictif)", 'actif']),
    ];
    $member = $pdo->prepare('INSERT INTO adherents (org_id, entreprise_id, nom, prenom, matricule, statut) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ([['a', 1], ['a', 2], ['b', 3], ['other', 4]] as [$e, $n]) {
        // Matricules outside "$prefix-…": the import numbers its own matricules "$prefix-001", "$prefix-002"…
        $member->execute([$e === 'other' ? $orgIds['other'] : $orgIds['main'], $ent[$e], 'TESTBR', "Membre$n", "BR-T$n-$stamp", 'actif']);
    }
    $invoiceId = $insert("INSERT INTO factures_entreprises (org_id, numero, entreprise_id, montant_total, montant_paye, date_facture, statut) VALUES (?, ?, ?, 1000, 0, CURDATE(), 'en_attente')",
        [$orgIds['main'], "FENT-BR-$stamp", $ent['a']]);
    $password = bin2hex(random_bytes(12));
    $profileId = $insert('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, 1)',
        [$orgIds['main'], "Test BR sans adhérents $stamp", 'Profil de test (fictif)', json_encode(['dashboard', 'entreprises'])]);
    $staff = $pdo->prepare('INSERT INTO users (org_id, login, password_hash, full_name, email, role, profile_id, is_active, is_super) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0)');
    $staff->execute([$orgIds['main'], "br.admin.$stamp", password_hash($password, PASSWORD_DEFAULT), 'Test BR administrateur (fictif)', "br.admin.$stamp@example.test", 'administrateur', null]);
    $staff->execute([$orgIds['main'], "br.limited.$stamp", password_hash($password, PASSWORD_DEFAULT), 'Test BR gestionnaire (fictif)', "br.limited.$stamp@example.test", 'gestionnaire', $profileId]);

    /** Signs in through the I'KARANGE login page + POST /api/login: [jar, csrf] (the jar also works on Assur Plus). */
    $signIn = function (string $login) use ($ikUrl, $password, $scratch): array {
        $jar = "$scratch/jar-" . bin2hex(random_bytes(4)) . '.txt';
        [, $html] = page("$ikUrl/login", $jar);
        [$st] = req('POST', "$ikUrl/api/login", $jar, ['login' => $login, 'password' => $password], csrfOf($html));
        [, $home] = page("$ikUrl/", $jar);
        return [$st === 200 ? $jar : null, csrfOf($home)];
    };
    [$jar, $csrf] = $signIn("br.admin.$stamp");
    check($jar !== null && $csrf !== '', 'fictional administrator signed in through the login API');
    if ($jar === null) throw new RuntimeException('login failed');

    // Policyholders page and menu, both brands
    foreach ([[$ikUrl, 'ik'], [$apUrl, 'ap']] as [$url, $b]) {
        $t = $b === 'ik' ? $ikTerms : $apTerms + $ikTerms;
        $brandName = $b === 'ik' ? 'I&#039;KARANGE' : 'Assur Plus';
        $label = $b === 'ik' ? "I'KARANGE" : 'Assur Plus';
        [$st, $html] = page("$url/entreprises", $jar);
        $text = visibleText($html);
        check($st === 200 && str_contains($html, '<title>' . $t['entreprises'] . " – $brandName</title>")
            && str_contains($html, '<h1 class="d-none d-md-block">' . $t['entreprises'] . '</h1>'), "$label /entreprises: title and heading \"{$t['entreprises']}\" ($st)");
        check(substr_count($html, 'class="ent-members-btn"') === 3 && str_contains($html, "encodeURIComponent(editRow.id)") && str_contains($html, "encodeURIComponent(baremeEntreprise.id)"),
            "$label /entreprises: \"{$t['beneficiaires']}\" button on each row and in the heading of the policyholder's edit and barème windows");
        check(menuLabel($html, '/entreprises') === $t['entreprises'] && menuLabel($html, '/factures-entreprises') === $t['factures_entreprises']
            && menuLabel($html, '/adherents') === 'Adhérents',
            "$label menu: \"{$t['entreprises']}\", \"{$t['factures_entreprises']}\", \"Adhérents\" (" . menuLabel($html, '/entreprises') . ')');
        check(str_contains($text, $t['nouvelle_entreprise']) && str_contains($text, $t['aucune_entreprise_trouvee'])
            && str_contains($text, 'Rechercher ' . $t['une_entreprise'] . '...') && str_contains($html, e2($t['modifier_entreprise'])),
            "$label /entreprises: \"{$t['nouvelle_entreprise']}\", empty state, search placeholder, edit title");
        if ($b === 'ap') {
            check(!preg_match('/\bentreprises?\b/iu', $text, $m), 'Assur Plus /entreprises: the word "entreprise" appears nowhere in the visible text' . ($m ? ' (' . $m[0] . ')' : ''));
            check(str_contains($html, '"loadError":"Erreur chargement des souscripteurs"') && str_contains($html, '"deleteAsk":"Supprimer le souscripteur"')
                && str_contains($html, '"created":"Souscripteur créé"'), 'Assur Plus /entreprises: toasts and delete confirmation in the masculine');
        } else {
            check(!preg_match('/\bsouscripteurs?\b/iu', $text, $m), 'I\'KARANGE /entreprises: no "souscripteur" in the visible text' . ($m ? ' (' . $m[0] . ')' : ''));
        }
        check(str_contains($html, 'class="ent-members-btn"') && str_contains($html, "'/adherents?entreprise_id=' + encodeURIComponent(row.id)")
            && str_contains($text, 'Bénéficiaires'), "$label /entreprises: \"Bénéficiaires\" button to /adherents?entreprise_id=ID on each row");
        $errs = scriptErrors($html, $scratch, "entreprises-$b");
        if ($errs === null) echo "  - skip script syntax ($label /entreprises): node not found\n";
        else check(!$errs, "$label /entreprises: inline scripts and Alpine expressions parse (node --check)" . ($errs ? ': ' . implode(' | ', $errs) : ''));

        [$st, $html] = page("$url/", $jar);
        $text = visibleText($html);
        check($st === 200 && str_contains($text, $t['entreprises_actives']), "$label dashboard: \"{$t['entreprises_actives']}\"");
        [$st, $html] = page("$url/gestion-acces", $jar);
        check($st === 200 && str_contains($html, '"short":"' . $t['entreprises'] . '"') && str_contains($html, '"short":"' . $t['factures_entreprises'] . '"'),
            "$label access profile editor: modules \"{$t['entreprises']}\" and \"{$t['factures_entreprises']}\"");

        // Adhérents page filtered by policyholder: chip, label, preselection code
        [$st, $html] = page("$url/adherents?entreprise_id={$ent['a']}", $jar);
        $text = visibleText($html);
        check($st === 200 && str_contains($html, 'data-adh-filter') && str_contains($text, $t['entreprise'] . ' :')
            && str_contains($text, 'pour ' . $t['cette_entreprise']) && str_contains($html, "params.push('entreprise_id=' + encodeURIComponent(this.entrepriseId))"),
            "$label /adherents?entreprise_id=: filter chip \"{$t['entreprise']} : …\" and the filtered load");
        $errs = scriptErrors($html, $scratch, "adherents-$b");
        if ($errs !== null) check(!$errs, "$label /adherents: inline scripts and Alpine expressions parse (node --check)" . ($errs ? ': ' . implode(' | ', $errs) : ''));

        // Messages of the API, CSV template, printed statement, assistant
        [$st, $j] = req('POST', "$url/api/adherents", $jar, ['nom' => 'TESTBR', 'prenom' => 'Sans souscripteur'], $csrf);
        check($st === 422 && ($j['error'] ?? '') === $t['entreprise_requise'], "$label create a member without policyholder → 422 \"{$t['entreprise_requise']}\"");
        [$st, $j] = req('POST', "$url/api/adherents", $jar, ['nom' => 'TESTBR', 'prenom' => 'Autre org', 'entreprise_id' => $ent['other']], $csrf);
        check($st === 404 && ($j['error'] ?? '') === $t['entreprise_introuvable'], "$label policyholder of another organization → 404 \"{$t['entreprise_introuvable']}\"");
        [$st, , $csv] = req('GET', "$url/api/adherents/template", $jar);
        check($st === 200 && str_contains($csv, 'Nom;Prenom;' . $t['entreprise'] . ';Sexe') && str_contains($csv, '--- ' . $t['entreprises'] . ' disponibles ---'),
            "$label CSV template: column \"{$t['entreprise']}\"");
        [$st, $html] = page("$url/api/factures-entreprises/$invoiceId/etat", $jar);
        $doc = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $upper = mb_strtoupper($t['entreprise'], 'UTF-8');
        check($st === 200 && str_contains($doc, "ÉTAT DE FACTURATION $upper") && str_contains($doc, "<h3>$upper</h3>")
            && str_contains($doc, 'Signature & cachet ' . $t['entreprise'] . ':') && str_contains($doc, 'Signature & cachet ' . $t['payeur'] . ':'),
            "$label company statement: \"ÉTAT DE FACTURATION $upper\", signatures \"{$t['entreprise']}\" and \"{$t['payeur']}\"");
        check(str_contains($doc, $t['part_payeur']) && str_contains($doc, 'Part prise en charge (' . $t['payeur'] . '):')
            && ($b === 'ik' || !str_contains($doc, 'IPM')), "$label company statement: \"{$t['part_payeur']}\", \"Part prise en charge ({$t['payeur']})\"" . ($b === 'ik' ? '' : ', no "IPM"'));
        [$st, $html] = page("$url/", $jar);
        $text = visibleText($html);
        check($st === 200 && str_contains($text, $t['depenses_payeur']) && ($b === 'ik' || !str_contains($text, 'IPM')),
            "$label dashboard: \"{$t['depenses_payeur']}\"" . ($b === 'ik' ? '' : ', no "IPM"'));
        [$st, $html] = page("$url/api/factures-entreprises/etat-global?ids=$invoiceId", $jar);
        $doc = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        check($st === 200 && str_contains($doc, '1 ' . $t['entreprise_min'] . '(s)') && str_contains($doc, "ÉTAT DE FACTURATION $upper"),
            "$label global company statement: \"1 {$t['entreprise_min']}(s)\"");
        foreach (['combien de souscripteurs', "combien d'entreprises"] as $q) {
            [$st, $j] = req('POST', "$url/api/assistant", $jar, ['query' => $q], $csrf);
            check(($j['type'] ?? '') === 'count' && ($j['value'] ?? null) === 2 && ($j['message'] ?? '') === 'Vous avez 2 ' . $t['entreprises_min'] . '.',
                "$label assistant \"$q\" → \"Vous avez 2 {$t['entreprises_min']}.\"" . (($j['message'] ?? '') !== '' ? '' : " (HTTP $st)"));
        }
        [$st, $j] = req('POST', "$url/api/assistant", $jar, ['query' => mb_strtolower($t['entreprises_actives'])], $csrf);
        check(($j['type'] ?? '') === 'status' && ($j['value'] ?? null) === 2 && ($j['link'] ?? '') === '/entreprises',
            "$label assistant \"{$t['entreprises_actives']}\" → 2 (statut actif)");
        [$st, $j] = req('POST', "$url/api/assistant", $jar, ['query' => 'page factures souscripteurs'], $csrf);
        check(($j['link'] ?? '') === '/factures-entreprises' && ($j['linkLabel'] ?? '') === $t['factures_entreprises'],
            "$label assistant \"page factures souscripteurs\" → /factures-entreprises \"{$t['factures_entreprises']}\"");
        [$st, $j] = req('POST', "$url/api/assistant", $jar, ['query' => 'page souscripteurs'], $csrf);
        check(($j['link'] ?? '') === '/entreprises' && ($j['linkLabel'] ?? '') === $t['entreprises'], "$label assistant \"page souscripteurs\" → /entreprises");
    }

    // Import: a file made from either template imports on either brand ("Entreprise" or "Souscripteur" column)
    $csvFile = function (string $header, string $entName, string $first) use ($scratch): CURLFile {
        $path = "$scratch/import-" . bin2hex(random_bytes(3)) . '.csv';
        file_put_contents($path, "\xEF\xBB\xBFNom;Prenom;$header;Sexe;Date de naissance;Telephone;Categorie;Plafond annuel;Date adhesion;Statut\n"
            . "TESTBR;$first;$entName;feminin;1990-01-01;;titulaire;0;2025-01-01;actif\n"
            . "TESTBR;Inconnu;Souscripteur inconnu $first (fictif);masculin;;;titulaire;0;;actif\n");
        return new CURLFile($path, 'text/csv', 'import.csv');
    };
    [$st, $j] = req('POST', "$ikUrl/api/adherents/import", $jar, null, $csrf, ['file' => $csvFile('Souscripteur', $entA, 'ImportIK')]);
    check($st === 200 && ($j['created'] ?? null) === 1 && ($j['skipped'] ?? null) === 1
        && in_array("Ligne 2 : Entreprise 'Souscripteur inconnu ImportIK (fictif)' introuvable", $j['errors'] ?? [], true),
        'I\'KARANGE import of a file with the "Souscripteur" column: 1 created, unknown one reported "Entreprise … introuvable"'
        . " (HTTP $st, created " . json_encode($j['created'] ?? null) . ', ' . json_encode($j['errors'] ?? $j['error'] ?? null, JSON_UNESCAPED_UNICODE) . ')');
    [$st, $j] = req('POST', "$apUrl/api/adherents/import", $jar, null, $csrf, ['file' => $csvFile('Entreprise', $entB, 'ImportAP')]);
    check($st === 200 && ($j['created'] ?? null) === 1 && ($j['skipped'] ?? null) === 1
        && in_array("Ligne 2 : Souscripteur 'Souscripteur inconnu ImportAP (fictif)' introuvable", $j['errors'] ?? [], true),
        'Assur Plus import of a file with the "Entreprise" column: 1 created, unknown one reported "Souscripteur … introuvable"'
        . " (HTTP $st, created " . json_encode($j['created'] ?? null) . ', ' . json_encode($j['errors'] ?? $j['error'] ?? null, JSON_UNESCAPED_UNICODE) . ')');

    // Member counts of the list API and the filter of /api/adherents (organization-scoped)
    [$st, $j] = req('GET', "$apUrl/api/entreprises", $jar);
    $counts = [];
    foreach ($j['data'] ?? [] as $row) $counts[(int)$row['id']] = $row['nb_adherents'] ?? null;
    check($st === 200 && $counts === [$ent['a'] => 3, $ent['b'] => 2], 'GET /api/entreprises: nb_adherents per policyholder (3 and 2, integers), nothing of the other organization');
    $members = function (string $query) use ($apUrl, $jar): array {
        [$st, $j] = req('GET', "$apUrl/api/adherents$query", $jar);
        return [$st, (int)($j['total'] ?? -1), array_values(array_unique(array_map(fn($r) => (int)$r['entreprise_id'], $j['data'] ?? [])))];
    };
    check($members("?entreprise_id={$ent['a']}") === [200, 3, [$ent['a']]], '/api/adherents?entreprise_id=A: its 3 members only');
    check($members("?entreprise_id={$ent['b']}&search=ImportAP") === [200, 1, [$ent['b']]], '/api/adherents?entreprise_id=B&search=: filter and search combined');
    check($members("?entreprise_id={$ent['other']}") === [200, 0, []], '/api/adherents?entreprise_id= of another organization: nothing');
    [$st, $total] = $members('');
    check($st === 200 && $total === 5, '/api/adherents without filter: the 5 members of the organization');

    // Without the "adherents" permission: no button (the Adhérents page is not in the menu either)
    [$limitedJar] = $signIn("br.limited.$stamp");
    if (check($limitedJar !== null, 'fictional gestionnaire without "adherents" signed in')) {
        [$st, $html] = page("$apUrl/entreprises", $limitedJar);
        check($st === 200 && !str_contains($html, 'class="ent-members-btn"') && menuLabel($html, '/adherents') === null,
            'without the "adherents" permission: no "Bénéficiaires" button, no Adhérents menu entry');
    }

    // The platform's own organization is named "I'KARANGE" in the shared database: on Assur Plus the super
    // administrator's organization switcher (top bar, e.g. above the Souscriptions sub-navigation) shows the brand
    echo "Organization name of the platform: I'KARANGE / Assur Plus\n";
    $orgIds['ik'] = $insert('INSERT INTO organizations (name, slug, is_active) VALUES (?, ?, 1)', ["I'KARANGE", "test-br-$stamp-ik"]);
    $pdo->prepare('INSERT INTO users (org_id, login, password_hash, full_name, email, role, profile_id, is_active, is_super) VALUES (?, ?, ?, ?, ?, ?, NULL, 1, 1)')
        ->execute([$orgIds['ik'], "br.super.$stamp", password_hash($password, PASSWORD_DEFAULT), 'Test BR super administrateur (fictif)', "br.super.$stamp@example.test", 'administrateur']);
    [$superJar] = $signIn("br.super.$stamp");
    check($superJar !== null, 'fictional super administrator signed in');
    foreach (['/souscriptions', '/baremes-cotation', '/ajustement-annuel', '/'] as $path) {
        [$st, $html] = page($apUrl . $path, (string)$superJar);
        check($st === 200 && str_contains($html, '<span>Assur Plus</span>') && !str_contains($html, 'KARANG'),
            "Assur Plus $path: the organization switcher shows \"Assur Plus\", no I'KARANGE anywhere ($st)");
    }
    [$st, $html] = page("$ikUrl/souscriptions", (string)$superJar);
    check($st === 200 && str_contains($html, '<span>I&#039;KARANGE</span>'), "I'KARANGE /souscriptions: the organization switcher keeps \"I'KARANGE\" ($st)");
} catch (Throwable $e) {
    check(false, 'vocabulary checks: ' . $e->getMessage());
} finally {
    if ($pdo && $orgIds) {
        if ($keep) {
            echo "  (kept the test organizations " . implode(', ', $orgIds) . ": php dev/test-brands.php --cleanup)\n";
        } else {
            try {
                cleanupVocabularyOrgs($pdo, array_values($orgIds));
                $left = $pdo->query('SELECT COUNT(*) FROM organizations WHERE id IN (' . implode(',', array_map('intval', $orgIds)) . ')')->fetchColumn();
                check((int)$left === 0, 'test organizations and everything in them removed');
            } catch (Throwable $e) {
                check(false, 'cleanup of the test organizations: ' . $e->getMessage() . ' (php dev/test-brands.php --cleanup)');
            }
        }
    }
    foreach (glob("$scratch/*") ?: [] as $f) @unlink($f);
    @rmdir($scratch);
}

$errors = is_file($log) ? preg_grep('/(Fatal|Warning|Parse error|Deprecated)/', file($log)) : [];
check(!$errors, 'no PHP error in the server log' . ($errors ? ': ' . trim(reset($errors)) : ''));
@unlink($log);

echo "\n" . ($fail ? 'FAIL' : 'PASS') . ": $pass check(s) passed, $fail failed\n";
exit($fail ? 1 : 0);
