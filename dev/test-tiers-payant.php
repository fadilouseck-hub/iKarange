<?php
/**
 * Test of the Tiers payant (provider portal) and its catalogues against a LOCAL server and the LOCAL MySQL copy — never
 * production. Every record lives in two FICTIONAL organizations created for the run ("Test TP … (fictif)", slug
 * test-tp-…): fictional companies, members, providers, staff and acts with made-up tariffs; the real organizations are
 * never touched (checked at the end).
 *
 *   php dev/test-tiers-payant.php [--keep] [--port=8492]
 *   php dev/test-tiers-payant.php --cleanup   (removes the organizations an interrupted or --keep run left, with all
 *                                              their rows: found by slug "test-tp-%" and name "Test TP %")
 *
 * 1. rules without the server: ActesMedicaux (tariff cells, types, rows of a file, errors without the tariff),
 *    TiersPayant (date of care, tariff policy, observation flags);
 * 2. starts `php -S 127.0.0.1:<port>` (4 workers) with the environment of dev/serve.sh; ports P..P+4 are reserved for
 *    this suite (8492-8496);
 * 3. signs in through the real login API: staff of the fictional organization (administrator, a gestionnaire with
 *    "pec" only, one with neither), portal accounts of fictional providers (clinics, a pharmacy, a suspended clinic, a
 *    clinic of the other organization) and a member (web member portal);
 * 4. nomenclature des actes (B1): page and API guards, CRUD, import Excel + CSV (preview writes nothing, apply, upsert by
 *    code, row errors that never echo a tariff, all or nothing, deactivation of the acts absent from the file), export
 *    and template; provider endpoint GET /api/tiers-payant/actes (organization scoping, active acts, sub-types);
 *    prises en charge with an act (snapshot, tariff flag, type / org / active checks, date of care), exact preview
 *    GET /api/tiers-payant/lookup = stored shares (annual limit of the year of the date of care, per-year and per-event
 *    act ceilings), provider session checks (deactivated account, suspended provider), receipt / history / billing /
 *    member portal / back-office displays, back-office prise en charge form with an act;
 *    "Mes factures" (B4): submission through the portal, then GET /api/tiers-payant/factures (status labels, paid /
 *    remaining after staff record payments, payment date, rows saved "Payée" with 0, documents and their owner check,
 *    no staff notes, ?statut filter, summary, provider / organization scoping, deactivated account), the portal tab,
 *    its inline scripts (node --check when node is installed) and the Assur Plus wording (second server on port P+4);
 *    médicaments and ordonnances (B2): catalogue rules, page and API guards, CRUD, import Excel + CSV (generated codes
 *    MED-00001…, upsert by code or by name / dosage / form / packaging, errors that never echo a price, all or nothing),
 *    export and template, provider autocomplete; prescription by clinics / hospitals / dentists only (numero ORD-XXXXXX,
 *    validity ORDONNANCE_VALIDITE_JOURS, price snapshot, line checks), print, cancel rules; pharmacy lookup by numero
 *    (organization scoping, typing tolerance, throttle), partial and full dispensing (one prise en charge per dispensing,
 *    shares = the lookup preview, price flags), two pharmacies dispensing the last box at the same time (exactly one
 *    wins), expired / cancelled / inactive member; member portal "Mes ordonnances", back-office /ordonnances, the
 *    ordonnance numero on prise en charge displays;
 *    téléconsultations (B3): rules (window, actions, signalling payloads, external link, ICE servers from the environment),
 *    scheduling by clinics / hospitals only (numero TLC-XXXXXX, join token, checks), provider list scoping, the public link
 *    /visio/<token> (before / during / after the window, no medical data, headers, Assur Plus brand on port P+4), signalling
 *    (who reads and writes what, strict roles, size 413, rate 429, CSRF, origin, purge at the end), compte rendu, ONE prise
 *    en charge (shares = preview, two accounts at the same moment), ordonnance linked, cancel / absent / expired, suspended
 *    provider, member portal "Mes téléconsultations", back-office /teleconsultations, portal pages and node --check;
 * 5. removes both organizations and everything in them (and the document files the portal stored) unless --keep is
 *    given; checks the server log.
 *
 * Fixtures are in $fx, sessions in $s (B3 adds $s['cliniqueB'], a second account of clinic A).
 * Exit code 0 when every check passes.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

$repo = dirname(__DIR__);
$site = $repo . '/legacy/ikarange';
$keep = in_array('--keep', $argv, true);
$port = 8492;
foreach ($argv as $arg) if (preg_match('/^--port=(\d{2,5})$/', $arg, $m)) $port = (int)$m[1];
$base = "http://127.0.0.1:$port";

$env = [
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_NAME' => 'fadpaydikarangex', 'DB_USER' => 'ikarange', 'DB_PASS' => 'ikarange_local',
    'APP_URL' => $base, 'SESSION_SECURE' => 'false', 'MAIL_TRANSPORT' => 'log',
    'MOBILE_SECRET' => 'dev-only-mobile-secret-0123456789abcdef0123456789abcdef',
    'SUBSCRIPTION_AI_REVIEW' => 'off',
    'TP_DEPASSEMENT_TARIF' => 'signaler',
    'ORDONNANCE_VALIDITE_JOURS' => '60', // not the default (90): the server must use the setting
    // Teleconsultation ICE servers: default STUN (unset), a FICTIONAL TURN server and credentials (the server hands them over).
    'TELECONSULT_TURN_URL' => 'turn:turn.example.test:3478?transport=udp', 'TELECONSULT_TURN_USER' => 'utilisateur-fictif', 'TELECONSULT_TURN_PASS' => 'secret-fictif',
];
foreach ($env as $key => $value) putenv("$key=$value");
date_default_timezone_set('Africa/Dakar');
if (!in_array($env['DB_HOST'], ['127.0.0.1', 'localhost'], true)) {
    fwrite(STDERR, "Refusing to run against a non-local database.\n");
    exit(1);
}

// ── Output and checks ───────────────────────────────────

$passed = 0;
$failures = [];
function step(string $title): void { echo "\n== $title\n"; }
function ok(bool $condition, string $label, string $detail = ''): bool
{
    global $passed, $failures;
    if ($condition) {
        $passed++;
        echo "  ok   $label\n";
    } else {
        $failures[] = $label . ($detail !== '' ? " — $detail" : '');
        echo "  FAIL $label" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
    return $condition;
}
function fatal(string $message): never
{
    global $failures;
    $failures[] = $message;
    throw new RuntimeException($message);
}
/** Short description of a response for failure messages (status + error). */
function why(array $r): string
{
    $error = is_array($r['json'] ?? null) ? ($r['json']['error'] ?? null) : null;
    return 'HTTP ' . $r['status'] . (is_string($error) ? ' ' . $error : '');
}

// ── HTTP ────────────────────────────────────────────────

/**
 * @param array $opts jar (cookie file), csrf (header value), headers, multipart (CURLOPT_POSTFIELDS array)
 * @return array{status:int, json:mixed, body:string, headers:array<string,string>}
 */
function http(string $method, string $path, mixed $body = null, array $opts = []): array
{
    global $base;
    $url = str_starts_with($path, 'http') ? $path : $base . $path;
    $ch = curl_init($url);
    $h = array_merge(['Accept-Language: fr'], $opts['headers'] ?? []);
    if (!empty($opts['csrf'])) $h[] = 'X-CSRF-TOKEN: ' . $opts['csrf'];
    if (!empty($opts['jar'])) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $opts['jar']);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $opts['jar']);
    }
    if (isset($opts['multipart'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['multipart']);
    } elseif ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        $h[] = 'Content-Type: application/json';
    }
    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$responseHeaders) {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $response = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch); // writes the cookie jar
    $response = $response === false ? '' : (string)$response;
    return ['status' => $status, 'json' => json_decode($response, true), 'body' => $response, 'headers' => $responseHeaders];
}

/**
 * Several requests at the same time (curl_multi): [[Session, method, path, body], …] → responses in the same order
 * ({status, json, body}). Each session has its own cookie jar, so PHP's session lock does not serialize them.
 */
function httpParallel(array $requests): array
{
    global $base;
    $mh = curl_multi_init();
    $handles = [];
    foreach ($requests as $i => [$sess, $method, $path, $body]) {
        $ch = curl_init($base . $path);
        $h = ['Accept-Language: fr', 'Accept: application/json', 'Content-Type: application/json', 'X-CSRF-TOKEN: ' . $sess->csrf];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 60,
            CURLOPT_COOKIEFILE => $sess->jar, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[$i] = $ch;
    }
    do {
        $status = curl_multi_exec($mh, $running);
        if ($running) curl_multi_select($mh, 1.0);
    } while ($running && $status === CURLM_OK);
    $out = [];
    foreach ($handles as $i => $ch) {
        $response = (string)curl_multi_getcontent($ch);
        $out[$i] = ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($response, true), 'body' => $response];
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

// ── Local servers ───────────────────────────────────────

/** True when something already listens on the port (an old server would answer instead of the one under test). */
function portBusy(int $port): bool
{
    $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.3);
    if ($socket === false) return false;
    fclose($socket);
    return true;
}

/**
 * Starts `php -S 127.0.0.1:<port>` with this suite's environment, or stops the run when the port is taken.
 * @param list<string> $target the document root options and router script, e.g. ['-t', $public, $router]
 * @return resource
 */
function startServer(int $port, array $target, string $log, array $extraEnv = [])
{
    global $repo, $env;
    if (portBusy($port)) fatal("port $port is already in use (a server left by an earlier run?): stop it first");
    $command = array_merge(['php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=-1', '-S', "127.0.0.1:$port"], $target);
    $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, $repo,
        array_merge(getenv(), $env, $extraEnv));
    if (!is_resource($proc)) fatal('cannot start php -S');
    return $proc;
}

/** Stops a server started by startServer() with its workers (PHP_CLI_SERVER_WORKERS): they outlive a SIGTERM to the master. */
function stopServer(mixed $proc): void
{
    if (!is_resource($proc)) return;
    $pid = (int)(proc_get_status($proc)['pid'] ?? 0);
    $workers = [];
    if ($pid > 0) exec('pgrep -P ' . $pid . ' 2>/dev/null', $workers);
    proc_terminate($proc);
    foreach ($workers as $worker) {
        if (ctype_digit(trim($worker))) {
            function_exists('posix_kill') ? @posix_kill((int)$worker, SIGTERM) : exec('kill ' . (int)$worker . ' 2>/dev/null');
        }
    }
    proc_close($proc);
}

/** A signed-in browser session (cookie jar + CSRF token of the session): staff, provider or member. */
final class Session
{
    public string $csrf = '';
    public function __construct(public string $jar) {}

    public function get(string $path): array { return http('GET', $path, null, ['jar' => $this->jar, 'headers' => ['Accept: application/json']]); }
    public function page(string $path): array { return http('GET', $path, null, ['jar' => $this->jar]); }
    public function post(string $path, mixed $body = [], bool $csrf = true): array
    {
        return http('POST', $path, $body, ['jar' => $this->jar, 'csrf' => $csrf ? $this->csrf : null, 'headers' => ['Accept: application/json']]);
    }
    public function delete(string $path): array { return http('DELETE', $path, null, ['jar' => $this->jar, 'csrf' => $this->csrf, 'headers' => ['Accept: application/json']]); }
    public function upload(string $path, array $fields, bool $csrf = true): array
    {
        return http('POST', $path, null, ['jar' => $this->jar, 'csrf' => $csrf ? $this->csrf : null, 'multipart' => $fields, 'headers' => ['Accept: application/json']]);
    }
    public function refreshCsrf(string $path): void
    {
        $r = $this->page($path);
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $r['body'], $m)) $this->csrf = $m[1];
    }
}

/** Signs in through the login page and POST /api/login (staff, provider or member). Null when refused. */
function login(string $login, string $password, string $landing): ?Session
{
    global $scratch;
    $s = new Session($scratch . '/jar-' . bin2hex(random_bytes(4)) . '.txt');
    $s->refreshCsrf('/login');
    if ($s->csrf === '') fatal('no CSRF token on /login');
    $r = http('POST', '/api/login', ['login' => $login, 'password' => $password], ['jar' => $s->jar, 'csrf' => $s->csrf, 'headers' => ['Accept: application/json']]);
    if ($r['status'] !== 200) return null;
    $s->refreshCsrf($landing);
    return $s;
}

/** A file to upload (CURLFile) with the given content. */
function upload(string $name, string $content, string $mime): CURLFile
{
    global $scratch;
    $path = $scratch . '/' . bin2hex(random_bytes(4)) . '-' . $name;
    file_put_contents($path, $content);
    return new CURLFile($path, $mime, $name);
}

/** Every spelling of an amount (plain, thousands separators). */
function amountSpellings(int $amount): array
{
    $out = [(string)$amount];
    foreach ([' ', '.', ',', "\u{00A0}", "\u{202F}"] as $sep) $out[] = number_format($amount, 0, ',', $sep);
    return array_values(array_unique($out));
}

// ── Fixtures ────────────────────────────────────────────

/** Organizations of this suite (fictional): [id] by marker. */
function testOrgIds(PDO $pdo): array
{
    return array_map('intval', $pdo->query("SELECT id FROM organizations WHERE slug LIKE 'test-tp-%' AND name LIKE 'Test TP %'")->fetchAll(PDO::FETCH_COLUMN));
}

/** Removes the fictional organizations and every row in them (children first). */
function cleanupOrgs(PDO $pdo, array $orgIds): void
{
    if (!$orgIds) return;
    $in = implode(',', array_map('intval', $orgIds));
    // Files of the invoice documents the portal stored (storage/uploads/<chemin>), before their rows go.
    $uploads = realpath(dirname(__DIR__) . '/legacy/ikarange/storage/uploads');
    try {
        $paths = $pdo->query("SELECT fd.chemin FROM facture_prestataire_documents fd JOIN factures_prestataires f ON f.id = fd.facture_id WHERE f.org_id IN ($in)")
            ->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        $paths = [];
    }
    foreach ($paths as $rel) {
        $file = $uploads !== false ? realpath($uploads . '/' . $rel) : false;
        if ($file !== false && str_starts_with($file, $uploads . DIRECTORY_SEPARATOR) && is_file($file)) @unlink($file);
    }
    $tables = [
        // B2 / B3 tables (012): rows of the test organizations
        "DELETE d FROM ordonnance_delivrances d JOIN ordonnances o ON o.id = d.ordonnance_id WHERE o.org_id IN ($in)",
        "DELETE l FROM ordonnance_lignes l JOIN ordonnances o ON o.id = l.ordonnance_id WHERE o.org_id IN ($in)",
        "DELETE FROM ordonnances WHERE org_id IN ($in)",
        "DELETE s FROM teleconsultation_signaux s JOIN teleconsultations t ON t.id = s.teleconsultation_id WHERE t.org_id IN ($in)",
        "DELETE FROM teleconsultations WHERE org_id IN ($in)",
        "DELETE FROM medicaments WHERE org_id IN ($in)",
        // B1 and the legacy tables
        "DELETE fd FROM facture_prestataire_documents fd JOIN factures_prestataires f ON f.id = fd.facture_id WHERE f.org_id IN ($in)",
        "DELETE FROM factures_prestataires WHERE org_id IN ($in)",
        "DELETE FROM factures_entreprises WHERE org_id IN ($in)",
        "DELETE FROM prises_en_charge WHERE org_id IN ($in)",
        "DELETE FROM actes_medicaux WHERE org_id IN ($in)",
        "DELETE FROM baremes WHERE org_id IN ($in)",
        "DELETE FROM remboursements WHERE org_id IN ($in)",
        "DELETE FROM primes WHERE org_id IN ($in)",
        "DELETE FROM adherents WHERE org_id IN ($in)",
        "DELETE FROM entreprises WHERE org_id IN ($in)",
        "DELETE FROM utilisateurs_prestataires WHERE org_id IN ($in)",
        "DELETE FROM prestataires WHERE org_id IN ($in)",
        "DELETE FROM access_audit WHERE org_id IN ($in)",
        "DELETE FROM platform_settings WHERE org_id IN ($in)",
        "DELETE FROM users WHERE org_id IN ($in)",
        "DELETE FROM access_profiles WHERE org_id IN ($in)",
        "DELETE FROM compagnies_assurance WHERE org_id IN ($in)",
        "DELETE FROM organizations WHERE id IN ($in)",
    ];
    foreach ($tables as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e; // table absent (older schema): nothing to remove
        }
    }
}

require_once $site . '/src/core/Spreadsheet.php';
require_once $site . '/src/core/TiersPayant.php';
require_once $site . '/src/core/ActesMedicaux.php';
require_once $site . '/src/core/Medicaments.php';
require_once $site . '/src/core/Ordonnances.php';
require_once $site . '/src/core/Teleconsultations.php';

$pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);

if (function_exists('pcntl_signal')) pcntl_signal(SIGPIPE, SIG_IGN);

if (in_array('--cleanup', $argv, true)) {
    $ids = testOrgIds($pdo);
    cleanupOrgs($pdo, $ids);
    echo 'test organizations removed: ' . count($ids) . "\n";
    exit(0);
}

$scratch = sys_get_temp_dir() . '/ikarange-test-tiers-payant-' . getmypid();
@mkdir($scratch, 0700, true);
$serverLog = $scratch . '/server.log';
$server = null;
$stamp = date('YmdHis') . bin2hex(random_bytes(2));
$fx = ['orgs' => []];
$s = [];

/** Rows of other organizations, compared before / after (nothing outside the test organizations may change). */
$footprint = function () use ($pdo, &$fx): array {
    $in = $fx['orgs'] ? implode(',', array_map('intval', $fx['orgs'])) : '0';
    $out = [];
    foreach (['actes_medicaux', 'medicaments', 'ordonnances', 'teleconsultations', 'prises_en_charge', 'adherents', 'prestataires', 'utilisateurs_prestataires', 'users'] as $t) {
        $out[$t] = (string)$pdo->query("SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(id), 0), ':', COALESCE(MAX(updated_at), '')) FROM $t WHERE org_id NOT IN ($in)")->fetchColumn();
    }
    return $out;
};

try {
    // ── 1. Rules without the server ─────────────────────
    step('Rules: tariff cells, types, file rows (ActesMedicaux), date of care and tariff policy (TiersPayant)');
    $cases = ['' => 0, '0' => 0, '12500' => 12500, '12 500' => 12500, "12\u{00A0}500" => 12500, "12\u{202F}500 F" => 12500, '12.500' => 12500,
        '1,234,567' => 1234567, '12500,00' => 12500, '12500.0' => 12500, '12 500 FCFA' => 12500, '7500 F CFA' => 7500, '3 000 XOF' => 3000,
        '12,5' => null, '12.55' => null, '-500' => null, 'dix' => null, '1.2.3' => null, '12 500,50' => null, '1e5' => null, '9999999999999' => null];
    $wrong = [];
    foreach ($cases as $in => $expected) if (ActesMedicaux::parseMontant((string)$in) !== $expected) $wrong[] = var_export((string)$in, true);
    ok(!$wrong, 'parseMontant: whole FCFA with spaces / thousands separators / "F", "FCFA"; decimals, negatives and text refused', implode(' ', $wrong));
    $types = ['Consultation' => ['consultation', ''], 'consultations' => ['consultation', ''], 'ANALYSES' => ['analyse', ''], 'Maternité' => ['maternite', ''],
        'maternite' => ['maternite', ''], 'Accouchement simple' => ['maternite', 'maternite_simple'], 'imagérie' => ['imagerie', ''], 'Radiologie' => null, '' => null];
    $wrong = [];
    foreach ($types as $in => $expected) if (ActesMedicaux::typeFromCell((string)$in) !== $expected) $wrong[] = (string)$in;
    ok(!$wrong, "typeFromCell: key, label, plural, accents and case; a maternité sub-type sets the type", implode(' ', $wrong));
    $rows = [
        ['Nomenclature fictive (test)'],
        [],
        ['Réf', 'Désignation', 'Type', 'Sous type acte', 'Prix', 'Actif'],
        ['TC-1', 'Consultation fictive', 'consultation', '', '11 111', 'Oui'],
        ['TC-2', 'Analyse fictive', 'Analyses', '', '2.222', ''],
        ['', 'Sans code', 'Consultation', '', '100', ''],
        ['TC-3', 'Tarif décimal', 'Consultation', '', '33,5', ''],
        ['TC-4', 'Type inconnu', 'Radiologie', '', '100', ''],
        ['tc-1', 'Doublon', 'Consultation', '', '100', ''],
        ['TC-5', 'Sous-type hors maternité', 'Consultation', 'Accouchement simple', '100', ''],
        ['TC-6', '', 'Consultation', '', '100', ''],
        ['TC-7', 'Actif invalide', 'Consultation', '', '100', 'peut-être'],
        ['TC 8/b', 'Accouchement fictif', 'Maternité', 'chirurgical', '', 'non'],
        ['TC-É', 'Code accentué', 'Consultation', '', '100', ''],
    ];
    $parsed = ActesMedicaux::fromRows($rows);
    $codes = array_column($parsed['records'], 'code');
    ok($codes === ['TC-1', 'TC-2', 'TC 8/b'] && $parsed['records'][1]['montant'] === 2222 && $parsed['records'][2]['sous_type_acte'] === 'maternite_chirurgicale'
        && $parsed['records'][2]['is_active'] === false && $parsed['records'][2]['montant'] === 0 && $parsed['records'][0]['is_active'] === true
        && $parsed['records'][1]['is_active'] === null && $parsed['headerLine'] === 3,
        'fromRows: header found under a title (aliases Réf / Désignation / Type / Prix), valid rows kept with their values', json_encode($codes));
    $errorLines = array_map(fn($e) => (int)preg_replace('/^Ligne (\d+).*$/s', '$1', $e), $parsed['errors']);
    ok($errorLines === [6, 7, 8, 9, 10, 11, 12, 14], 'fromRows: one error per bad row with its line (missing code, decimal tariff, unknown type, duplicate code, sub-type outside maternité, missing label, bad Actif, accented code)', json_encode($parsed['errors'], JSON_UNESCAPED_UNICODE));
    ok(!array_filter($parsed['errors'], fn($e) => str_contains($e, '33,5') || str_contains($e, '33.5') || str_contains($e, 'peut-être') || str_contains($e, 'Radiologie')),
        'row errors never echo the cell value (tariff, flag, type)');
    ok(str_contains($parsed['errors'][3], 'ligne 4'), 'duplicate code (case ignored) names the first line');
    try {
        ActesMedicaux::fromRows([['Code', 'Libellé'], ['X', 'Y']]);
        ok(false, 'fromRows refuses a file without the Type / Tarif columns');
    } catch (InvalidArgumentException $e) {
        ok(str_contains($e->getMessage(), 'Ligne d\'en-tête introuvable') && str_contains($e->getMessage(), 'Tarif'), 'fromRows refuses a file without the Type / Tarif columns (clear message)');
    }
    $today = date('Y-m-d');
    ok(TiersPayant::dateSoinsError($today) === null && TiersPayant::dateSoinsError('2025-01-31') === null
        && TiersPayant::dateSoinsError(date('Y-m-d', strtotime('+1 day'))) !== null && TiersPayant::dateSoinsError('2026-02-30') !== null
        && TiersPayant::dateSoinsError('16/11/2026') !== null && TiersPayant::dateSoinsError('') !== null,
        'dateSoinsError: Y-m-d, a real date, not after today');
    $acte = ['code' => 'TC-1', 'montant' => 10000];
    $flag = TiersPayant::tariffCheck($acte, 12000, 'signaler');
    $cap = TiersPayant::tariffCheck($acte, 12000, 'plafonner');
    $refuse = TiersPayant::tariffCheck($acte, 12000, 'refuser');
    ok($flag['montant'] === 12000 && str_starts_with((string)$flag['flag'], TiersPayant::FLAG_TARIF) && $flag['error'] === null
        && $cap['montant'] === 10000 && $cap['flag'] !== null && $refuse['error'] !== null
        && TiersPayant::tariffCheck($acte, 10000, 'refuser') === ['montant' => 10000, 'flag' => null, 'error' => null]
        && TiersPayant::tariffCheck(['code' => 'X', 'montant' => 0], 99999, 'refuser')['error'] === null
        && TiersPayant::tariffCheck(null, 99999, 'refuser')['error'] === null,
        'tariffCheck: above the tariff → flagged (default) / capped / refused; at the tariff, without tariff or without act: nothing');
    ok(TiersPayant::tariffPolicy() === 'signaler', 'tariff policy of this run: signaler (TP_DEPASSEMENT_TARIF)');
    ok(TiersPayant::withFlag('Note', 'F') === "F\nNote" && TiersPayant::withFlag("F\nNote", 'F') === "F\nNote" && TiersPayant::withFlag('', 'F') === 'F'
        && TiersPayant::withFlag('Note', null) === 'Note', 'withFlag: flag on the first line, never twice');

    // ── 2. Fictional organizations and server ───────────
    step('Fictional organizations, local server, sessions');
    $footprintBefore = $footprint(); // own name: $before is reused by the import checks
    $insert = function (string $sql, array $params) use ($pdo): int {
        $pdo->prepare($sql)->execute($params);
        return (int)$pdo->lastInsertId();
    };
    $password = bin2hex(random_bytes(12));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    foreach (['a' => '', 'b' => '-b'] as $k => $suffix) {
        $fx['orgs'][$k] = $insert('INSERT INTO organizations (name, slug, is_active) VALUES (?, ?, 1)', ["Test TP $stamp$suffix (fictif)", "test-tp-$stamp$suffix"]);
    }
    [$oa, $ob] = [$fx['orgs']['a'], $fx['orgs']['b']];
    $fx['entreprises'] = [
        'e1' => $insert('INSERT INTO entreprises (org_id, raison_sociale, taux_prise_en_charge) VALUES (?, ?, 80)', [$oa, "Test TP entreprise barème $stamp (fictif)"]),
        'e2' => $insert('INSERT INTO entreprises (org_id, raison_sociale, taux_prise_en_charge) VALUES (?, ?, 80)', [$oa, "Test TP entreprise sans barème $stamp (fictif)"]),
        'e3' => $insert('INSERT INTO entreprises (org_id, raison_sociale) VALUES (?, ?)', [$ob, "Test TP entreprise autre org $stamp (fictif)"]),
    ];
    $member = fn(int $org, string $ent, string $n, int $plafond, string $statut = 'actif') => $insert(
        'INSERT INTO adherents (org_id, entreprise_id, nom, prenom, matricule, plafond_annuel, statut, date_adhesion) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
        [$org, $fx['entreprises'][$ent], 'TESTTP', "Membre$n", "TP-$n-$stamp", $plafond, $statut, '2020-01-01']);
    $fx['adherents'] = [
        'm1' => $member($oa, 'e1', '1', 100000),   // annual limit, company with a barème
        'm2' => $member($oa, 'e1', '2', 0),        // no annual limit, company with a barème
        'm3' => $member($oa, 'e1', '3', 0, 'inactif'),
        'm4' => $member($oa, 'e2', '4', 0),        // company without barème: portal default rate
        'm5' => $member($ob, 'e3', '5', 0),        // other organization
    ];
    // Fictional barème of company e1: consultation 80 % with 30 000 per year, analyse 90 % with 5 000 per act.
    $pdo->prepare("INSERT INTO baremes (org_id, entreprise_id, type_acte, libelle, taux_couverture, plafond_acte, periode_plafond) VALUES
        (?, ?, 'consultation', 'Consultations (test TP)', 80, 30000, 'par_an'), (?, ?, 'analyse', 'Analyses (test TP)', 90, 5000, 'par_evenement')")
        ->execute([$oa, $fx['entreprises']['e1'], $oa, $fx['entreprises']['e1']]);
    $provider = fn(int $org, string $n, string $type, string $statut = 'agree') => $insert(
        'INSERT INTO prestataires (org_id, nom, type, statut, ville) VALUES (?, ?, ?, ?, ?)', [$org, "Test TP $n $stamp (fictif)", $type, $statut, 'Dakar']);
    $fx['prestataires'] = [
        'clinique' => $provider($oa, 'clinique A', 'clinique'),
        'clinique2' => $provider($oa, 'clinique B', 'clinique'),
        'pharmacie' => $provider($oa, 'pharmacie', 'pharmacie'),
        'hopital' => $provider($oa, 'hôpital', 'hopital'),
        'dentiste' => $provider($oa, 'dentiste', 'dentiste'),
        'suspendu' => $provider($oa, 'clinique suspendue', 'clinique', 'suspendu'),
        'autreorg' => $provider($ob, 'clinique autre org', 'clinique'),
    ];
    $fx['logins'] = [];
    foreach ($fx['prestataires'] as $k => $pid) {
        $org = $k === 'autreorg' ? $ob : $oa;
        $fx['logins'][$k] = "tp.presta.$k.$stamp";
        $fx['portal'][$k] = $insert('INSERT INTO utilisateurs_prestataires (org_id, prestataire_id, login, password_hash, nom_complet, is_active) VALUES (?, ?, ?, ?, ?, 1)',
            [$org, $pid, $fx['logins'][$k], $hash, "Agent $k (fictif)"]);
    }
    $profile = fn(string $name, array $keys) => $insert('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, 1)',
        [$oa, "Test TP $name $stamp", 'Profil temporaire (test tiers payant)', json_encode($keys)]);
    $staff = fn(string $login, string $role, ?int $profileId) => $insert(
        'INSERT INTO users (org_id, login, password_hash, full_name, email, role, profile_id, is_active, is_super) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0)',
        [$oa, $login, $hash, "Test TP $login", "$login@example.test", $role, $profileId]);
    $staff("tp.admin.$stamp", 'administrateur', null);
    $staff("tp.pec.$stamp", 'gestionnaire', $profile('pec', ['dashboard', 'pec']));
    $staff("tp.none.$stamp", 'gestionnaire', $profile('aucun', ['dashboard']));
    // Member portal account of m1.
    $pdo->prepare('UPDATE adherents SET login = ?, password_hash = ? WHERE id = ?')->execute(["tp.membre.$stamp", $hash, $fx['adherents']['m1']]);
    ok(count($fx['orgs']) === 2 && count($fx['prestataires']) === 7, 'fictional organizations, companies, members, providers, staff and accounts created');

    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1', '::1')")->execute();
    $server = startServer($port, ['-t', "$site/public", "$repo/dev/router.php"], $serverLog, ['PHP_CLI_SERVER_WORKERS' => '4']);
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100000);
        $up = http('GET', '/api/actes', null, ['headers' => ['Accept: application/json']])['status'] === 401;
    }
    ok($up, "server answers on port $port");

    $s['admin'] = login("tp.admin.$stamp", $password, '/');
    $s['pecOnly'] = login("tp.pec.$stamp", $password, '/');
    $s['none'] = login("tp.none.$stamp", $password, '/');
    foreach (array_keys($fx['prestataires']) as $k) $s[$k] = login($fx['logins'][$k], $password, '/tiers-payant');
    $s['membre'] = login("tp.membre.$stamp", $password, '/portail-adherent');
    $missing = array_keys(array_filter($s, fn($x) => $x === null || $x->csrf === ''));
    ok(!$missing, 'signed in through POST /api/login: staff (administrator, "pec" only, no module), 7 provider accounts, 1 member', implode(', ', $missing));
    if ($missing) fatal('sessions missing');

    // ── 3. Nomenclature: guards ──────────────────────────
    step('Nomenclature des actes: page and API guards');
    $r = http('GET', '/api/actes', null, ['headers' => ['Accept: application/json']]);
    ok($r['status'] === 401, 'API without a session → 401', why($r));
    $r = http('GET', '/nomenclature-actes');
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/login', 'page without a session → /login');
    $r = $s['none']->page('/nomenclature-actes');
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/', 'page without the "nomenclature" permission → dashboard');
    foreach (['/api/actes', '/api/actes?usage=pec', '/api/actes/export?format=csv'] as $path) {
        $r = $s['none']->get($path);
        ok($r['status'] === 403, "$path without permission → 403", why($r));
    }
    $r = $s['pecOnly']->get('/api/actes');
    ok($r['status'] === 403, '"pec" only: management list → 403', why($r));
    $r = $s['pecOnly']->get('/api/actes?usage=pec&type_acte=consultation');
    ok($r['status'] === 200 && ($r['json']['data'] ?? null) === [], '"pec" only: active acts for the prise en charge form → 200 (empty catalogue)', why($r));
    $r = $s['pecOnly']->post('/api/actes', ['code' => 'X', 'libelle' => 'Y', 'type_acte' => 'consultation', 'montant' => '1']);
    ok($r['status'] === 403, '"pec" only: create → 403', why($r));
    $r = $s['clinique']->get('/api/actes');
    ok($r['status'] === 401, 'provider session: back-office API → 401', why($r));
    $r = $s['admin']->page('/nomenclature-actes');
    ok($r['status'] === 200 && str_contains($r['body'], 'nomenclaturePage()') && str_contains($r['body'], 'Importer un fichier Excel/CSV')
        && str_contains($r['body'], 'T&eacute;l&eacute;charger le mod&egrave;le'), 'administrator: page renders (import, template)', 'HTTP ' . $r['status']);
    $r = $s['admin']->page('/');
    ok(str_contains($r['body'], 'href="/nomenclature-actes"'), 'menu shows "Nomenclature des actes" to the administrator');
    $r = $s['none']->page('/');
    ok(!str_contains($r['body'], 'href="/nomenclature-actes"'), 'menu hides it without the permission');
    $r = $s['admin']->get('/api/actes');
    ok($r['status'] === 200 && ($r['json']['compteurs']['total'] ?? -1) === 0, 'empty catalogue of the fictional organization', why($r));

    // ── 4. CRUD ──────────────────────────────────────────
    step('Nomenclature: add, edit, activate / deactivate, delete');
    $acts = [];
    $r = $s['admin']->post('/api/actes', ['code' => 'TPC-01', 'libelle' => 'Consultation généraliste (fictif)', 'type_acte' => 'consultation', 'montant' => '10000']);
    $acts['c1'] = (int)($r['json']['id'] ?? 0);
    ok($r['status'] === 201 && $acts['c1'] > 0, 'add an act', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'tpc-01', 'libelle' => 'Doublon', 'type_acte' => 'consultation', 'montant' => '1']);
    ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), 'existe déjà'), 'same code (case ignored) → 422', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPC-02', 'libelle' => 'Tarif décimal', 'type_acte' => 'consultation', 'montant' => '12,5']);
    ok($r['status'] === 422, 'decimal tariff → 422', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPC-02', 'libelle' => 'X', 'type_acte' => 'consultation', 'sous_type_acte' => 'maternite_simple', 'montant' => '1']);
    ok($r['status'] === 422, 'sub-type on a consultation → 422', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPC-02', 'libelle' => 'X', 'type_acte' => 'radiologie', 'montant' => '1']);
    ok($r['status'] === 422, 'unknown type → 422', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPC-02', 'libelle' => 'Consultation spécialiste (fictif)', 'type_acte' => 'consultation', 'montant' => 15000], false);
    ok($r['status'] === 403, 'without the CSRF token → 403', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPC-02', 'libelle' => 'Consultation spécialiste (fictif)', 'type_acte' => 'consultation', 'montant' => 15000]);
    $acts['c2'] = (int)($r['json']['id'] ?? 0);
    ok($r['status'] === 201, 'tariff sent as a number', why($r));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPM-01', 'libelle' => 'Accouchement simple (fictif)', 'type_acte' => 'maternite', 'sous_type_acte' => 'maternite_simple', 'montant' => '150000']);
    $acts['m1'] = (int)($r['json']['id'] ?? 0);
    $r2 = $s['admin']->post('/api/actes', ['code' => 'TPM-02', 'libelle' => 'Échographie obstétricale (fictif)', 'type_acte' => 'maternite', 'montant' => '20000']);
    $acts['m2'] = (int)($r2['json']['id'] ?? 0);
    ok($r['status'] === 201 && $r2['status'] === 201, 'maternité acts with and without a sub-type', why($r) . ' ' . why($r2));
    $r = $s['admin']->post('/api/actes', ['code' => 'TPA-01', 'libelle' => 'Numération formule sanguine (fictif)', 'type_acte' => 'analyse', 'montant' => '9000']);
    $acts['a1'] = (int)($r['json']['id'] ?? 0);
    $r = $s['admin']->post('/api/actes', ['code' => 'TPX-01', 'libelle' => 'Acte à supprimer (fictif)', 'type_acte' => 'autre', 'montant' => '']);
    $acts['x'] = (int)($r['json']['id'] ?? 0);
    ok($r['status'] === 201 && (int)$pdo->query("SELECT montant FROM actes_medicaux WHERE id = {$acts['x']}")->fetchColumn() === 0, 'empty tariff → 0 (not priced)', why($r));
    $r = $s['admin']->post("/api/actes/{$acts['c2']}", ['libelle' => 'Consultation spécialiste modifiée (fictif)', 'montant' => '16000']);
    $row = $pdo->query("SELECT code, libelle, montant, type_acte FROM actes_medicaux WHERE id = {$acts['c2']}")->fetch();
    ok($r['status'] === 200 && $row['libelle'] === 'Consultation spécialiste modifiée (fictif)' && (int)$row['montant'] === 16000 && $row['code'] === 'TPC-02',
        'edit: label and tariff changed, other fields kept', why($r));
    $r = $s['admin']->post("/api/actes/{$acts['c2']}", ['code' => 'TPC-01']);
    ok($r['status'] === 422, 'edit to an existing code → 422', why($r));
    $r = $s['admin']->post("/api/actes/{$acts['c2']}", ['is_active' => false]);
    ok($r['status'] === 200 && (int)$pdo->query("SELECT is_active FROM actes_medicaux WHERE id = {$acts['c2']}")->fetchColumn() === 0, 'deactivate', why($r));
    $r = $s['admin']->get('/api/actes?statut=actif&type_acte=consultation');
    ok($r['status'] === 200 && array_column($r['json']['data'] ?? [], 'code') === ['TPC-01'] && ($r['json']['compteurs']['inactifs'] ?? 0) === 1, 'filter: active consultations', why($r));
    $r = $s['admin']->get('/api/actes?q=' . rawurlencode('échographie'));
    ok(array_column($r['json']['data'] ?? [], 'code') === ['TPM-02'], 'search by label (accents)', why($r));
    $r = $s['admin']->get('/api/actes?q=' . rawurlencode('%'));
    ok(($r['json']['total'] ?? -1) === 0, 'search: "%" is a literal character, not a wildcard', why($r));
    $r = $s['admin']->delete("/api/actes/{$acts['x']}");
    ok($r['status'] === 200 && !$pdo->query("SELECT COUNT(*) FROM actes_medicaux WHERE id = {$acts['x']}")->fetchColumn(), 'delete an unused act', why($r));
    unset($acts['x']);
    $other = $insert('INSERT INTO actes_medicaux (org_id, code, libelle, type_acte, montant) VALUES (?, ?, ?, ?, ?)', [$ob, 'TPC-01', 'Consultation autre org (fictif)', 'consultation', 4321]);
    $r = $s['admin']->post("/api/actes/$other", ['libelle' => 'pirate']);
    $r2 = $s['admin']->delete("/api/actes/$other");
    ok($r['status'] === 404 && $r2['status'] === 404 && $pdo->query("SELECT libelle FROM actes_medicaux WHERE id = $other")->fetchColumn() === 'Consultation autre org (fictif)',
        'an act of another organization (same code) → 404, untouched', why($r) . ' ' . why($r2));

    // ── 5. Provider endpoint ─────────────────────────────
    step('Provider portal: GET /api/tiers-payant/actes');
    $r = http('GET', '/api/tiers-payant/actes?type_acte=consultation', null, ['headers' => ['Accept: application/json']]);
    ok($r['status'] === 401, 'without a session → 401', why($r));
    $r = $s['admin']->get('/api/tiers-payant/actes?type_acte=consultation');
    ok($r['status'] === 401, 'staff-only session → 401', why($r));
    $r = $s['clinique']->get('/api/tiers-payant/actes?type_acte=consultation');
    $list = $r['json']['data'] ?? [];
    ok($r['status'] === 200 && array_column($list, 'code') === ['TPC-01'] && ($list[0]['montant'] ?? null) === 10000 && ($list[0]['id'] ?? 0) === $acts['c1'],
        'clinic: active consultations of its organization only (not the deactivated one, not the other organization\'s)', why($r));
    $r = $s['autreorg']->get('/api/tiers-payant/actes?type_acte=consultation');
    ok(array_column($r['json']['data'] ?? [], 'id') === [$other], 'provider of the other organization: its own act only');
    $r = $s['clinique']->get('/api/tiers-payant/actes?type_acte=maternite&sous_type_acte=maternite_suivi');
    ok(array_column($r['json']['data'] ?? [], 'code') === ['TPM-02'], 'maternité + sub-type: acts of that sub-type and those without one');
    $r = $s['clinique']->get('/api/tiers-payant/actes?type_acte=maternite');
    ok(count($r['json']['data'] ?? []) === 2, 'maternité without a sub-type (company plan): every maternité act');
    $r = $s['clinique']->get('/api/tiers-payant/actes?type_acte=chirurgie');
    ok($r['status'] === 200 && ($r['json']['data'] ?? null) === [], 'type without acts: empty list ("Autre (hors nomenclature)" only)');
    $r = $s['clinique']->get('/api/tiers-payant/actes?type_acte=radiologie');
    ok($r['status'] === 422, 'unknown type → 422', why($r));
    $r = $s['suspendu']->get('/api/tiers-payant/actes?type_acte=consultation');
    ok($r['status'] === 200, 'suspended provider may still read the catalogue', why($r));

    // ── 6. Import / export ───────────────────────────────
    step('Nomenclature: import Excel / CSV (preview, apply, upsert, errors), export, template');
    $count = fn() => (int)$pdo->query("SELECT COUNT(*) FROM actes_medicaux WHERE org_id = $oa")->fetchColumn();
    $r = $s['admin']->page('/api/actes/export?format=xlsx&modele=1');
    file_put_contents("$scratch/modele.xlsx", $r['body']);
    $tplRows = Spreadsheet::read("$scratch/modele.xlsx");
    ok($r['status'] === 200 && str_starts_with($r['body'], 'PK') && str_contains($r['headers']['content-disposition'] ?? '', 'modele-nomenclature-actes.xlsx')
        && $tplRows === [['Code', 'Libellé', "Type d'acte", 'Sous-type', 'Tarif (FCFA)', 'Actif']] && str_contains($r['headers']['cache-control'] ?? '', 'no-store'),
        'template .xlsx: header row only, private', 'HTTP ' . $r['status']);
    $r = $s['admin']->page('/api/actes/export?format=csv&modele=1');
    file_put_contents("$scratch/modele.csv", $r['body']);
    // fputcsv encloses the cells holding a space ("Type d'acte", "Tarif (FCFA)"): compare the cells read back, not the bytes.
    ok($r['status'] === 200 && str_starts_with($r['body'], "\xEF\xBB\xBFCode;Libellé;")
        && Spreadsheet::read("$scratch/modele.csv") === [['Code', 'Libellé', "Type d'acte", 'Sous-type', 'Tarif (FCFA)', 'Actif']], 'template .csv: BOM, ";"');
    $r = $s['admin']->page('/api/actes/export?format=ods');
    ok($r['status'] === 422, 'unknown export format → 422');

    $file1 = Spreadsheet::toXlsx([
        ['Nomenclature fictive du test (aucune donnée réelle)'],
        ['Code', 'Libellé', "Type d'acte", 'Sous-type', 'Tarif (FCFA)'],
        ['TPI-001', 'Consultation de nuit (fictif)', 'Consultation', '', 12000],
        ['TPI-002', 'Glycémie (fictif)', 'Analyse', '', '3 500'],
        ['TPI-003', 'Radio thorax (fictif)', 'Imagerie', '', 18000],
        ['TPI-004', 'Césarienne (fictif)', 'Maternité', 'Accouchement chirurgical', '250 000'],
        ['tpc-01', 'Consultation généraliste (fictif)', 'consultation', '', 11000],
    ], 'Actes');
    $before = $count();
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes.xlsx', $file1, Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    $j = $r['json'] ?? [];
    ok($r['status'] === 200 && ($j['nouveaux'] ?? -1) === 4 && ($j['modifies'] ?? -1) === 1 && ($j['inchanges'] ?? -1) === 0 && ($j['nb_erreurs'] ?? -1) === 0
        && $count() === $before, 'xlsx preview: 4 new, 1 modified (TPC-01 by code, case ignored), nothing written', why($r) . ' ' . json_encode($j['erreurs'] ?? null, JSON_UNESCAPED_UNICODE));
    $changes = array_values(array_filter($j['apercu'] ?? [], fn($c) => $c['action'] === 'modification'));
    ok(($changes[0]['changements'] ?? null) === ['code', 'tarif'], 'preview names the changed fields (code spelling, tariff), not the values', json_encode($changes, JSON_UNESCAPED_UNICODE));
    $r = $s['pecOnly']->upload('/api/actes/import', ['file' => upload('actes.xlsx', $file1, Spreadsheet::XLSX_MIME), 'mode' => 'apply']);
    ok($r['status'] === 403 && $count() === $before, '"pec" only: import → 403', why($r));
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes.xlsx', $file1, Spreadsheet::XLSX_MIME), 'mode' => 'apply'], false);
    ok($r['status'] === 403 && $count() === $before, 'import without the CSRF token → 403', why($r));
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes.xlsx', $file1, Spreadsheet::XLSX_MIME), 'mode' => 'apply']);
    $row = $pdo->query("SELECT code, montant FROM actes_medicaux WHERE id = {$acts['c1']}")->fetch();
    $ces = $pdo->query("SELECT type_acte, sous_type_acte, montant, is_active FROM actes_medicaux WHERE org_id = $oa AND code = 'TPI-004'")->fetch();
    ok($r['status'] === 200 && ($r['json']['nouveaux'] ?? -1) === 4 && $count() === $before + 4 && $row['code'] === 'tpc-01' && (int)$row['montant'] === 11000
        && $ces['type_acte'] === 'maternite' && $ces['sous_type_acte'] === 'maternite_chirurgicale' && (int)$ces['montant'] === 250000 && (int)$ces['is_active'] === 1,
        'xlsx apply: acts created, existing code updated in place (same id)', why($r));
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes.xlsx', $file1, Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    ok(($r['json']['inchanges'] ?? -1) === 5 && ($r['json']['nouveaux'] ?? -1) === 0 && ($r['json']['modifies'] ?? -1) === 0, 'same file again: 5 unchanged', why($r));

    // CSV (French Excel: Windows-1252, ";", aliases), upsert + Actif column
    $csv = "Réf;Désignation;Type;Prix;Actif\r\n"
        . "TPI-001;Consultation de nuit (fictif);Consultation;12 500 F;Oui\r\n"
        . "TPI-002;Glycémie (fictif);Analyses;3500;Non\r\n"
        . "TPI-005;Détartrage (fictif);Dentaire;7 000;\r\n";
    $csv1252 = mb_convert_encoding($csv, 'Windows-1252', 'UTF-8');
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes.csv', $csv1252, 'text/csv'), 'mode' => 'apply']);
    $a1 = $pdo->query("SELECT montant, is_active FROM actes_medicaux WHERE org_id = $oa AND code = 'TPI-001'")->fetch();
    $a2 = $pdo->query("SELECT is_active, libelle FROM actes_medicaux WHERE org_id = $oa AND code = 'TPI-002'")->fetch();
    $a5 = $pdo->query("SELECT type_acte, montant, is_active FROM actes_medicaux WHERE org_id = $oa AND code = 'TPI-005'")->fetch();
    ok($r['status'] === 200 && ($r['json']['nouveaux'] ?? -1) === 1 && ($r['json']['modifies'] ?? -1) === 2 && (int)$a1['montant'] === 12500
        && (int)$a2['is_active'] === 0 && $a2['libelle'] === 'Glycémie (fictif)' && $a5['type_acte'] === 'dentaire' && (int)$a5['montant'] === 7000 && (int)$a5['is_active'] === 1,
        'CSV Windows-1252 with aliases (Réf, Désignation, Type, Prix): tariff updated, "Actif: Non" deactivates, accents kept', why($r) . ' ' . json_encode($r['json']['erreurs'] ?? null, JSON_UNESCAPED_UNICODE));

    // Errors: nothing is imported, lines named, tariffs never echoed
    $bad = "Code;Libellé;Type d'acte;Sous-type;Tarif\n"
        . "TPI-006;Acte correct (fictif);Consultation;;5000\n"
        . "TPI-007;Tarif décimal (fictif);Consultation;;4321,5\n"
        . "TPI-006;Doublon (fictif);Consultation;;5000\n"
        . "TPI-008;Type inconnu (fictif);Kinésithérapie;;5000\n"
        . ";Sans code (fictif);Consultation;;5000\n"
        . "TPI-009;Sous-type hors maternité (fictif);Analyse;Accouchement simple;5000\n";
    $snapshot = $pdo->query("SELECT code, libelle, montant, is_active FROM actes_medicaux WHERE org_id = $oa ORDER BY id")->fetchAll();
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('erreurs.csv', $bad, 'text/csv'), 'mode' => 'preview']);
    $errs = $r['json']['erreurs'] ?? [];
    ok($r['status'] === 200 && ($r['json']['nb_erreurs'] ?? 0) === 5 && ($r['json']['nouveaux'] ?? -1) === 1
        && array_map(fn($e) => (int)preg_replace('/^Ligne (\d+).*$/s', '$1', $e), $errs) === [3, 4, 5, 6, 7],
        'preview of a file with errors: 5 row errors with their line numbers', why($r) . ' ' . json_encode($errs, JSON_UNESCAPED_UNICODE));
    ok(!array_filter($errs, fn($e) => str_contains($e, '4321') || str_contains($e, 'Kinésithérapie')), 'errors never echo the tariff or the cell value');
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('erreurs.csv', $bad, 'text/csv'), 'mode' => 'apply']);
    ok($r['status'] === 422 && count($r['json']['erreurs'] ?? []) === 5
        && $pdo->query("SELECT code, libelle, montant, is_active FROM actes_medicaux WHERE org_id = $oa ORDER BY id")->fetchAll() === $snapshot,
        'apply with errors → 422, nothing imported (not even the valid row)', why($r));
    foreach ([['ancien.xls', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 600), 'application/vnd.ms-excel', '.xlsx'],
                 ['vide.csv', "Code;Libellé\nX;Y\n", 'text/csv', 'Ligne d\'en-tête introuvable'],
                 ['page.csv', "<html><table><tr><td>Code</td></tr></table></html>", 'text/csv', 'vrai classeur']] as [$name, $content, $mime, $expect]) {
        $r = $s['admin']->upload('/api/actes/import', ['file' => upload($name, $content, $mime), 'mode' => 'preview']);
        ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), $expect), "unreadable file $name → 422 with a clear message", why($r));
    }
    $r = $s['admin']->upload('/api/actes/import', ['mode' => 'preview']);
    ok($r['status'] === 422, 'no file → 422', why($r));

    // Deactivate the acts absent from the file
    $partial = "Code;Libellé;Type d'acte;Tarif\nTPI-001;Consultation de nuit (fictif);Consultation;12500\n";
    $activeBefore = (int)$pdo->query("SELECT COUNT(*) FROM actes_medicaux WHERE org_id = $oa AND is_active = 1")->fetchColumn();
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('partiel.csv', $partial, 'text/csv'), 'mode' => 'preview', 'desactiver_absents' => '1']);
    ok($r['status'] === 200 && ($r['json']['desactives'] ?? -1) === $activeBefore - 1 && ($r['json']['inchanges'] ?? -1) === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM actes_medicaux WHERE org_id = $oa AND is_active = 1")->fetchColumn() === $activeBefore,
        'preview with "désactiver les absents": count of active acts absent from the file, nothing written', why($r));
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('partiel.csv', $partial, 'text/csv'), 'mode' => 'preview']);
    ok(($r['json']['desactives'] ?? -1) === 0, 'without the option: no deactivation');

    // Export round trip
    $r = $s['admin']->page('/api/actes/export?format=xlsx');
    file_put_contents("$scratch/export.xlsx", $r['body']);
    $exported = ActesMedicaux::fromRows(Spreadsheet::read("$scratch/export.xlsx"));
    $db = $pdo->query("SELECT code, libelle, type_acte, sous_type_acte, montant, is_active FROM actes_medicaux WHERE org_id = $oa ORDER BY code")->fetchAll();
    $fromFile = array_map(fn($x) => [$x['code'], $x['libelle'], $x['type_acte'], $x['sous_type_acte'], $x['montant'], $x['is_active'] ? 1 : 0], $exported['records']);
    $fromDb = array_map(fn($x) => [$x['code'], $x['libelle'], $x['type_acte'], $x['sous_type_acte'], (int)$x['montant'], (int)$x['is_active']], $db);
    usort($fromFile, fn($a, $b) => strcmp($a[0], $b[0]));
    usort($fromDb, fn($a, $b) => strcmp($a[0], $b[0]));
    ok($r['status'] === 200 && str_contains($r['headers']['content-disposition'] ?? '', 'nomenclature-actes-') && !$exported['errors'] && $fromFile === $fromDb,
        'export .xlsx read back = the catalogue (codes, labels, types, sub-types, tariffs, active flags)', 'HTTP ' . $r['status']);
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('export.xlsx', (string)file_get_contents("$scratch/export.xlsx"), Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    ok(($r['json']['inchanges'] ?? -1) === count($db) && ($r['json']['nouveaux'] ?? -1) === 0 && ($r['json']['modifies'] ?? -1) === 0, 're-importing the export changes nothing', why($r));
    $r = $s['admin']->page('/api/actes/export?format=csv');
    file_put_contents("$scratch/export.csv", $r['body']);
    $exportedCsv = ActesMedicaux::fromRows(Spreadsheet::read("$scratch/export.csv"));
    ok($r['status'] === 200 && count($exportedCsv['records']) === count($db) && !$exportedCsv['errors'], 'export .csv read back: same acts');

    // ── 7. Prises en charge with an act ──────────────────
    step('Prise en charge with an act: snapshot, tariff flag, checks, exact preview = stored shares');
    $c1 = $acts['c1'];
    $tariffC1 = (int)$pdo->query("SELECT montant FROM actes_medicaux WHERE id = $c1")->fetchColumn();
    $m1 = $fx['adherents']['m1'];
    $m2 = $fx['adherents']['m2'];
    $m4 = $fx['adherents']['m4'];
    $storedPec = function (int $id) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT * FROM prises_en_charge WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: [];
    };
    $lookup = function (Session $sess, array $q): array {
        return $sess->get('/api/tiers-payant/lookup?' . http_build_query($q));
    };
    $createPec = function (Session $sess, array $body): array {
        $r = $sess->post('/api/tiers-payant/pec', $body + ['motif' => 'Test tiers payant (fictif)']);
        return [$r, (int)($r['json']['id'] ?? 0)];
    };
    $same = fn(array $preview, array $row) => $preview && $row && (float)$preview['taux'] === (float)$row['taux_couverture']
        && $preview['part_ipm'] === (int)$row['part_ipm'] && $preview['part_adherent'] === (int)$row['part_adherent'];

    $q = ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant' => $tariffC1, 'acte_id' => $c1];
    $p = $lookup($s['clinique'], $q);
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => $tariffC1, 'acte_id' => $c1]);
    $row = $storedPec($id);
    ok($p['status'] === 200 && $r['status'] === 201 && (int)$row['acte_id'] === $c1 && $row['acte_code'] === 'tpc-01' && $row['acte_libelle'] === 'Consultation généraliste (fictif)'
        && (float)$row['taux_couverture'] === 80.0 && (int)$row['part_ipm'] === (int)round($tariffC1 * 0.8) && !str_contains((string)$row['observations'], TiersPayant::FLAG_TARIF)
        && (int)$row['prestataire_id'] === $fx['prestataires']['clinique'] && $row['statut'] === 'en_attente',
        'act at its tariff: snapshot stored (id, code, label), barème rate 80 %, no flag', why($p) . ' ' . why($r));
    ok($same($p['json'] ?? [], $row) && ($p['json']['acte']['montant'] ?? null) === $tariffC1 && ($p['json']['tarif']['depasse'] ?? true) === false, 'preview = stored shares');
    $pecWithAct = $id;
    $pdo->prepare("UPDATE actes_medicaux SET libelle = 'Consultation renommée (fictif)' WHERE id = ?")->execute([$c1]);
    ok($storedPec($id)['acte_libelle'] === 'Consultation généraliste (fictif)', 'renaming the act later does not change the prise en charge (snapshot)');

    $over = $tariffC1 + 2500;
    $p = $lookup($s['clinique'], ['montant' => $over] + $q);
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => $over, 'acte_id' => $c1]);
    $row = $storedPec($id);
    ok($r['status'] === 201 && (int)$row['montant_total'] === $over && str_starts_with((string)$row['observations'], TiersPayant::FLAG_TARIF . ' Montant supérieur au tarif de la nomenclature')
        && str_contains((string)$row['observations'], 'Cree via portail prestataire') && ($r['json']['signale'] ?? false) === true,
        'amount above the tariff: accepted, flagged for staff in the observations (policy "signaler")', why($r));
    ok(($p['json']['tarif']['depasse'] ?? false) === true && str_contains((string)($p['json']['alertes'][0] ?? ''), 'Montant supérieur au tarif') && $same($p['json'] ?? [], $row),
        'preview: tariff alert, same shares as stored');

    // The rule is a staff setting (Nomenclature des actes), per organization, with who and when.
    $r = $s['admin']->get('/api/actes/politique');
    ok($r['status'] === 200 && ($r['json']['policy'] ?? '') === 'signaler' && array_keys($r['json']['labels'] ?? []) === TiersPayant::TARIF_POLICIES,
        'GET /api/actes/politique: current rule "signaler" (default) and the three choices', why($r));
    $r = $s['admin']->post('/api/actes/politique', ['policy' => 'n_importe']);
    ok($r['status'] === 422, 'unknown rule → 422', why($r));
    $r = $s['admin']->post('/api/actes/politique', ['policy' => 'refuser']);
    [$r2] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => $over, 'acte_id' => $c1]);
    $set = $s['admin']->get('/api/actes/politique')['json']['setting'] ?? [];
    $r3 = $s['admin']->post('/api/actes/politique', ['policy' => 'plafonner']);
    [$r4, $idCap] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => $over, 'acte_id' => $c1]);
    $r5 = $s['admin']->post('/api/actes/politique', ['policy' => 'signaler']);
    ok($r['status'] === 200 && $r2['status'] === 422 && str_contains((string)($r2['json']['error'] ?? ''), 'supérieur au tarif') && ($set['value'] ?? '') === 'refuser' && !empty($set['updatedAt'])
        && $r3['status'] === 200 && $r4['status'] === 201 && (int)$storedPec($idCap)['montant_total'] === $tariffC1 && $r5['status'] === 200,
        'staff set "refuser": the provider\'s amount above the tariff is refused; "plafonner": brought back to the tariff; who and when kept', why($r2) . ' ' . why($r4));
    $r = $s['clinique']->get('/api/actes/politique');
    ok($r['status'] === 401 || $r['status'] === 403, 'a provider cannot read or change the rule', why($r));

    [$r] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'analyse', 'date_soins' => $today, 'montant_total' => 5000, 'acte_id' => $c1]);
    ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), "n'appartient pas au type"), 'act of another type → 422', why($r));
    [$r] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 5000, 'acte_id' => $acts['c2']]);
    ok($r['status'] === 422, 'deactivated act → 422', why($r));
    [$r] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 5000, 'acte_id' => $other]);
    ok($r['status'] === 422, 'act of another organization → 422', why($r));
    [$r] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'maternite', 'sous_type_acte' => 'maternite_suivi', 'date_soins' => $today, 'montant_total' => 5000, 'acte_id' => $acts['m1']]);
    ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), 'sous-type'), 'maternité act of another sub-type → 422', why($r));
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'maternite', 'date_soins' => $today, 'montant_total' => 5000, 'acte_id' => $acts['m1']]);
    ok($r['status'] === 201 && $storedPec($id)['sous_type_acte'] === null && (int)$storedPec($id)['acte_id'] === $acts['m1'],
        'company plan (no sub-type sent): a maternité act with a sub-type is accepted, no sub-type stored (ceiling keys unchanged)', why($r));
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 7000, 'acte_id' => 0]);
    $row = $storedPec($id);
    ok($r['status'] === 201 && $row['acte_id'] === null && $row['acte_code'] === null, '"Autre (hors nomenclature)": no act stored (current behaviour)', why($r));
    foreach ([[date('Y-m-d', strtotime('+1 day')), 'dans le futur'], ['2026-02-30', 'invalide'], ['16/11/2026', 'invalide'], ['', 'requise']] as [$d, $expect]) {
        [$r] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $d, 'montant_total' => 7000]);
        ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), $expect), "date of care \"$d\" → 422", why($r));
    }
    $r = $lookup($s['clinique'], ['date_soins' => date('Y-m-d', strtotime('+3 days'))] + $q);
    ok($r['status'] === 422, 'preview with a future date → 422 (same rule)', why($r));
    [$r] = $createPec($s['clinique'], ['adherent_id' => $fx['adherents']['m3'], 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 7000]);
    $r2 = $lookup($s['clinique'], ['adherent_id' => $fx['adherents']['m3']] + $q);
    ok($r['status'] === 404 && $r2['status'] === 404, 'inactive member: creation and preview → 404', why($r) . ' ' . why($r2));
    [$r] = $createPec($s['clinique'], ['adherent_id' => $fx['adherents']['m5'], 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 7000]);
    $r2 = $lookup($s['clinique'], ['adherent_id' => $fx['adherents']['m5']] + $q);
    ok($r['status'] === 404 && $r2['status'] === 404, 'member of another organization: creation and preview → 404', why($r) . ' ' . why($r2));
    $r = $s['clinique']->post('/api/tiers-payant/pec', ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 7000], false);
    ok($r['status'] === 403, 'creation without the CSRF token → 403', why($r));

    // Shares: preview = stored, every ceiling
    $lastYear = (string)((int)date('Y') - 1) . '-06-15';
    $pdo->prepare("INSERT INTO prises_en_charge (org_id, numero, adherent_id, prestataire_id, type_acte, date_soins, montant_total, taux_couverture, part_ipm, part_adherent, motif, statut)
                   VALUES (?, ?, ?, ?, 'hospitalisation', ?, 95000, 100, 95000, 0, 'Test tiers payant (fictif)', 'approuvee')")
        ->execute([$oa, "PEC-TP-TEST-Y-$stamp", $m1, $fx['prestataires']['clinique'], $lastYear]);
    $hq = ['adherent_id' => $m1, 'type_acte' => 'hospitalisation', 'montant' => 20000];
    $pLast = $lookup($s['clinique'], $hq + ['date_soins' => $lastYear]);
    $pNow = $lookup($s['clinique'], $hq + ['date_soins' => $today]);
    ok(($pLast['json']['part_ipm'] ?? null) === 5000 && in_array('annuel', $pLast['json']['plafonnement'] ?? [], true) && ($pLast['json']['disponible_annuel'] ?? null) === 5000
        && ($pNow['json']['part_ipm'] ?? null) === 14000 && ($pNow['json']['plafonnement'] ?? null) === [] && (float)($pNow['json']['taux'] ?? 0) === 70.0,
        'annual limit counted on the year of the date of care (last year nearly used; this year free); default rate 70 % without a barème line',
        json_encode([$pLast['json']['part_ipm'] ?? null, $pNow['json']['part_ipm'] ?? null]));
    ok(str_contains(implode(' ', $pLast['json']['alertes'] ?? []), 'plafond annuel'), 'preview explains the cap (annual limit)');
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m1, 'type_acte' => 'hospitalisation', 'date_soins' => $lastYear, 'montant_total' => 20000]);
    ok($r['status'] === 201 && $same($pLast['json'] ?? [], $storedPec($id)) && (int)$storedPec($id)['part_ipm'] === 5000, 'stored = preview (care of last year, capped)', why($r));
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m1, 'type_acte' => 'hospitalisation', 'date_soins' => $today, 'montant_total' => 20000]);
    ok($r['status'] === 201 && $same($pNow['json'] ?? [], $storedPec($id)), 'stored = preview (care of this year)', why($r));

    $pdo->prepare("INSERT INTO prises_en_charge (org_id, numero, adherent_id, prestataire_id, type_acte, date_soins, montant_total, taux_couverture, part_ipm, part_adherent, motif, statut)
                   VALUES (?, ?, ?, ?, 'consultation', ?, 31250, 80, 25000, 6250, 'Test tiers payant (fictif)', 'approuvee')")
        ->execute([$oa, "PEC-TP-TEST-C-$stamp", $m2, $fx['prestataires']['clinique2'], $today]);
    $p = $lookup($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant' => 10000]);
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 10000]);
    ok(($p['json']['part_ipm'] ?? null) === 5000 && ($p['json']['plafonnement'] ?? null) === ['acte'] && ($p['json']['disponible_acte'] ?? null) === 5000
        && $same($p['json'] ?? [], $storedPec($id)), 'per-year act ceiling (30 000, 25 000 used): part capped at 5 000, stored = preview', why($p) . ' ' . why($r));
    $p = $lookup($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'analyse', 'date_soins' => $today, 'montant' => 10000]);
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'analyse', 'date_soins' => $today, 'montant_total' => 10000]);
    ok(($p['json']['part_ipm'] ?? null) === 5000 && (float)($p['json']['taux'] ?? 0) === 90.0 && ($p['json']['part_ipm_brute'] ?? null) === 9000
        && $same($p['json'] ?? [], $storedPec($id)), 'per-act ceiling (5 000 at 90 %): capped, stored = preview', why($p) . ' ' . why($r));
    $p = $lookup($s['clinique'], ['adherent_id' => $m4, 'type_acte' => 'imagerie', 'date_soins' => $today, 'montant' => 33333]);
    [$r, $id] = $createPec($s['clinique'], ['adherent_id' => $m4, 'type_acte' => 'imagerie', 'date_soins' => $today, 'montant_total' => 33333]);
    ok(($p['json']['part_ipm'] ?? null) === (int)round(33333 * 0.7) && ($p['json']['source'] ?? '') === 'defaut' && $same($p['json'] ?? [], $storedPec($id)),
        'company without barème: 70 % as before, stored = preview', why($p));
    $p = $lookup($s['clinique'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant' => 0]);
    ok($p['status'] === 200 && ($p['json']['part_ipm'] ?? -1) === 0 && (float)($p['json']['taux'] ?? 0) === 80.0, 'preview with no amount yet: the rate, zero shares');

    // ── 8. Provider session checks ───────────────────────
    step('Provider session: suspended provider, deactivated account');
    [$r] = $createPec($s['suspendu'], ['adherent_id' => $m2, 'type_acte' => 'consultation', 'date_soins' => $today, 'montant_total' => 7000]);
    $r2 = $lookup($s['suspendu'], $q);
    ok($r['status'] === 403 && $r2['status'] === 403 && str_contains((string)($r['json']['error'] ?? ''), 'agréé'), 'suspended provider: creation and preview → 403', why($r) . ' ' . why($r2));
    $r = $s['suspendu']->page('/tiers-payant');
    ok($r['status'] === 200 && str_contains($r['body'], "n'est plus agr&eacute;&eacute;"), 'suspended provider: the portal says so (form disabled)');
    $r = $s['suspendu']->get('/api/tiers-payant/search?q=TESTTP');
    ok($r['status'] === 200, 'suspended provider: member search still answers (read)', why($r));
    $pdo->prepare("UPDATE prestataires SET statut = 'agree' WHERE id = ?")->execute([$fx['prestataires']['suspendu']]);
    $r2 = $lookup($s['suspendu'], $q);
    ok($r2['status'] === 200, 're-approved provider: the open session works again (status re-read on each call)', why($r2));
    $pdo->prepare('UPDATE utilisateurs_prestataires SET is_active = 0 WHERE id = ?')->execute([$fx['portal']['suspendu']]);
    $r = $s['suspendu']->get('/api/tiers-payant/search?q=TESTTP');
    $r2 = $s['suspendu']->get('/api/tiers-payant/actes?type_acte=consultation');
    $page = $s['suspendu']->page('/tiers-payant');
    ok($r['status'] === 401 && $r2['status'] === 401 && $page['status'] === 302 && ($page['headers']['location'] ?? '') === '/login',
        'deactivated portal account: its open session ends (401, page → /login)', why($r) . ' ' . why($r2));
    $pdo->prepare('UPDATE utilisateurs_prestataires SET is_active = 1 WHERE id = ?')->execute([$fx['portal']['suspendu']]);
    $r = $s['suspendu']->get('/api/tiers-payant/search?q=TESTTP');
    ok($r['status'] === 401, 'the ended session stays ended after reactivation (sign in again)', why($r));

    // ── 9. Displays ──────────────────────────────────────
    step('Act shown wherever a prise en charge is displayed');
    $r = $s['clinique']->page("/api/tiers-payant/pec-receipt/$pecWithAct");
    ok($r['status'] === 200 && str_contains($r['body'], 'Acte : tpc-01 — Consultation généraliste (fictif)'), 'receipt: "Acte : code — libellé"', 'HTTP ' . $r['status']);
    $r = $s['clinique2']->page("/api/tiers-payant/pec-receipt/$pecWithAct");
    ok($r['status'] === 404, 'another provider of the organization cannot print it (404)', 'HTTP ' . $r['status']);
    $r = $s['autreorg']->page("/api/tiers-payant/pec-receipt/$pecWithAct");
    ok($r['status'] === 404, 'a provider of another organization cannot print it (404)', 'HTTP ' . $r['status']);
    $r = $s['admin']->page("/api/tiers-payant/pec-receipt/$pecWithAct");
    ok($r['status'] === 200 && str_contains($r['body'], 'tpc-01'), 'staff of the organization can print it');
    $r = $s['clinique']->get("/api/tiers-payant/couverture/$m2");
    $h = array_values(array_filter($r['json']['historique'] ?? [], fn($x) => (int)$x['id'] === $pecWithAct));
    ok($r['status'] === 200 && ($h[0]['acte_code'] ?? '') === 'tpc-01' && ($h[0]['acte_libelle'] ?? '') === 'Consultation généraliste (fictif)', 'portal history: act code and label');
    $pdo->prepare("UPDATE prises_en_charge SET statut = 'approuvee' WHERE id = ?")->execute([$pecWithAct]);
    $r = $s['clinique']->get('/api/tiers-payant/facturation');
    $found = [];
    foreach ($r['json']['entreprises'] ?? [] as $ent) foreach ($ent['pecs'] as $pec) if ((int)$pec['id'] === $pecWithAct) $found = $pec;
    ok($r['status'] === 200 && ($found['acte_code'] ?? '') === 'tpc-01', 'billing (JSON): act of the approved prise en charge');
    $r = $s['clinique']->page('/api/tiers-payant/facturation?format=print');
    ok($r['status'] === 200 && str_contains($r['body'], 'tpc-01 — Consultation généraliste (fictif)') && str_contains($r['body'], 'Consultation<br>'), 'billing (print): type label and act');
    $r = $s['membre']->get('/api/portail-adherent/pec');
    $mine = $r['json']['data'] ?? [];
    $withAct = array_values(array_filter($mine, fn($x) => ($x['acte_code'] ?? '') !== ''));
    ok($r['status'] === 200 && count($mine) >= 2 && !array_key_exists('observations', $mine[0] ?? []) && !$withAct, 'member portal: own prises en charge, no staff notes (observations)', why($r));
    $r = $s['admin']->get('/api/pec?search=' . rawurlencode('tpc-01'));
    ok($r['status'] === 200 && in_array($pecWithAct, array_map('intval', array_column($r['json']['data'] ?? [], 'id')), true), 'back-office list: search by act code');
    $r = $s['admin']->get("/api/pec/$pecWithAct");
    ok(($r['json']['acte_libelle'] ?? '') === 'Consultation généraliste (fictif)', 'back-office detail API: act snapshot');
    foreach (['/prises-en-charge' => [$s['admin'], 'Autre (hors nomenclature)'], "/prises-en-charge/$pecWithAct" => [$s['admin'], 'Hors nomenclature'],
                 '/tiers-payant' => [$s['clinique'], 'Autre (hors nomenclature)'], '/portail-adherent' => [$s['membre'], 'acteText(p)']] as $path => [$sess, $needle]) {
        $r = $sess->page($path);
        ok($r['status'] === 200 && str_contains($r['body'], $needle), "page $path renders with the act field / column", 'HTTP ' . $r['status']);
    }

    // ── 10. Back-office prise en charge form ─────────────
    step('Back-office prise en charge (POST /api/pec, /api/pec/{id}) with an act');
    $pa = $fx['prestataires']['clinique'];
    $r = $s['admin']->post('/api/pec', ['adherent_id' => $m2, 'prestataire_id' => $pa, 'type_acte' => 'analyse', 'acte_id' => $acts['a1'], 'date_soins' => $today,
        'montant_total' => 9000, 'taux_couverture' => 80, 'statut' => 'en_attente', 'motif' => 'Test tiers payant (fictif)']);
    $bo = (int)($r['json']['id'] ?? 0);
    ok($r['status'] === 201 && (int)$storedPec($bo)['acte_id'] === $acts['a1'] && $storedPec($bo)['acte_code'] === 'TPA-01', 'staff create with an act: snapshot stored', why($r));
    $r = $s['admin']->post('/api/pec', ['adherent_id' => $m2, 'prestataire_id' => $pa, 'type_acte' => 'consultation', 'acte_id' => $acts['a1'], 'date_soins' => $today, 'montant_total' => 9000]);
    ok($r['status'] === 422, 'staff create: act of another type → 422', why($r));
    $r = $s['admin']->post('/api/pec', ['adherent_id' => $m2, 'prestataire_id' => $pa, 'type_acte' => 'consultation', 'date_soins' => '2026-13-01', 'montant_total' => 9000]);
    ok($r['status'] === 422, 'staff create: invalid date → 422', why($r));
    $r = $s['admin']->post("/api/pec/$bo", ['montant_total' => 9500]);
    $row = $storedPec($bo);
    ok($r['status'] === 200 && (int)$row['acte_id'] === $acts['a1'] && str_starts_with((string)$row['observations'], TiersPayant::FLAG_TARIF), 'staff edit: amount above the tariff flagged, act kept', why($r));
    $pdo->prepare('UPDATE actes_medicaux SET is_active = 0 WHERE id = ?')->execute([$acts['a1']]);
    $r = $s['admin']->post("/api/pec/$bo", ['acte_id' => $acts['a1'], 'observations' => 'Revue (fictif)']);
    ok($r['status'] === 200 && (int)$storedPec($bo)['acte_id'] === $acts['a1'], 'staff edit: the act already on the prise en charge stays accepted after its deactivation', why($r));
    $r = $s['admin']->post("/api/pec/$bo", ['acte_id' => 0]);
    ok($r['status'] === 200 && $storedPec($bo)['acte_id'] === null && $storedPec($bo)['acte_code'] === null, 'staff edit: act removed ("Autre")', why($r));
    $r = $s['admin']->post("/api/pec/$pecWithAct", ['type_acte' => 'imagerie']);
    ok($r['status'] === 200 && $storedPec($pecWithAct)['acte_id'] === null, 'staff edit: type changed without an act → the act no longer applies, removed', why($r));
    $r = $s['admin']->post("/api/pec/$bo", ['adherent_id' => $fx['adherents']['m5']]);
    ok($r['status'] === 404 && (int)$storedPec($bo)['adherent_id'] === $m2, 'staff edit: member of another organization → 404, unchanged', why($r));
    $r = $s['admin']->delete("/api/actes/{$acts['c1']}");
    ok($r['status'] === 409 && $pdo->query("SELECT COUNT(*) FROM actes_medicaux WHERE id = {$acts['c1']}")->fetchColumn() == 1, 'an act used by a prise en charge cannot be deleted (409)', why($r));
    $r = $s['admin']->get('/api/actes?q=tpc-01');
    // The staff edit above took the act off one of them: compare with the database.
    $usingC1 = (int)$pdo->query("SELECT COUNT(*) FROM prises_en_charge WHERE org_id = $oa AND acte_id = " . (int)$acts['c1'])->fetchColumn();
    ok($usingC1 >= 1 && ($r['json']['data'][0]['nb_pec'] ?? -1) === $usingC1, 'list: number of prises en charge using the act', why($r) . " expected $usingC1");

    // ── 11. Mes factures (B4) ────────────────────────────
    step('Provider portal: "Mes factures" (status, paid / remaining, payment date, documents, scoping)');
    $pc = $fx['prestataires']['clinique'];
    [$e1, $e2] = [$fx['entreprises']['e1'], $fx['entreprises']['e2']];
    $y2 = (string)((int)date('Y') - 2);
    $window = ["$y2-03-01", "$y2-03-31"]; // a period no other step uses
    $sorted = function (array $ids): array { sort($ids); return $ids; };
    $factList = function (Session $sess, string $query = ''): array {
        $r = $sess->get('/api/tiers-payant/factures' . $query);
        $rows = [];
        foreach (is_array($r['json']['data'] ?? null) ? $r['json']['data'] : [] as $f) $rows[(int)$f['id']] = $f;
        return [$r, $rows];
    };
    $dbFactIds = function (int $org, int $presta, ?string $statut = null) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT id FROM factures_prestataires WHERE org_id = ? AND prestataire_id = ?' . ($statut ? ' AND statut = ?' : '') . ' ORDER BY id');
        $stmt->execute($statut ? [$org, $presta, $statut] : [$org, $presta]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    };

    [$r, $rows] = $factList($s['clinique']);
    ok($r['status'] === 200 && $sorted(array_keys($rows)) === $dbFactIds($oa, $pc) && is_array($r['json']['summary'] ?? null),
        'GET /api/tiers-payant/factures: exactly the invoices of the provider (database)', why($r));

    // Approved prises en charge of the period (fictional amounts), then the real submission of the portal (multipart, CSRF).
    $pecIns = $pdo->prepare("INSERT INTO prises_en_charge (org_id, numero, adherent_id, prestataire_id, type_acte, date_soins, montant_total, taux_couverture, part_ipm, part_adherent, motif, statut)
                             VALUES (?, ?, ?, ?, 'consultation', ?, ?, 80, ?, ?, 'Test tiers payant (fictif)', 'approuvee')");
    foreach (['F1' => [$m2, "$y2-03-05", 15000, 12000], 'F2' => [$m2, "$y2-03-20", 10000, 8000], 'F3' => [$m4, "$y2-03-10", 25000, 17500],
                 'F4' => [$m2, "$y2-04-15", 5000, 4000]] as $n => [$mem, $d, $total, $ipm]) {
        $pecIns->execute([$oa, "PEC-TP-TEST-$n-$stamp", $mem, $pc, $d, $total, $ipm, $total - $ipm]);
    }
    $docName = "justificatif-fictif-$stamp.pdf";
    $docBody = "%PDF-1.4\n% Justificatif fictif (test tiers payant)\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    $r = $s['clinique']->upload('/api/tiers-payant/facture-submit', [
        'date_debut' => $window[0], 'date_fin' => $window[1], 'entreprises[0]' => (string)$e1, 'entreprises[1]' => (string)$e2,
        'documents[0]' => upload($docName, $docBody, 'application/pdf'),
    ]);
    $createdIds = array_map(fn($f) => (int)$f['id'], is_array($r['json']['factures'] ?? null) ? $r['json']['factures'] : []);
    ok($r['status'] === 201 && count($createdIds) === 2 && ($r['json']['total_documents'] ?? 0) === 2,
        'the provider submits 2 invoices (one per company, the period\'s approved prises en charge) with a document', why($r));

    [$r, $rows] = $factList($s['clinique']);
    $byEnt = [];
    foreach ($createdIds as $id) if (isset($rows[$id])) $byEnt[(int)$rows[$id]['entreprise_id']] = $rows[$id];
    [$f1, $f2] = [$byEnt[$e1] ?? [], $byEnt[$e2] ?? []];
    $dbToday = (string)$pdo->query('SELECT CURDATE()')->fetchColumn(); // facture-submit dates the invoice with CURDATE()
    ok($r['status'] === 200 && $f1 && $f2 && $sorted(array_keys($rows)) === $dbFactIds($oa, $pc), 'the new invoices are listed for the provider right after the submission', why($r));
    ok(str_starts_with((string)($f1['numero'] ?? ''), 'FACT-') && ($f1['entreprise_nom'] ?? '') === "Test TP entreprise barème $stamp (fictif)"
        && ($f1['periode_debut'] ?? '') === $window[0] && ($f1['periode_fin'] ?? '') === $window[1] && ($f1['date_facture'] ?? '') === $dbToday
        && ($f1['montant_total'] ?? null) === 20000 && ($f1['montant_paye'] ?? null) === 0 && ($f1['reste'] ?? null) === 20000
        && ($f1['statut'] ?? '') === 'en_attente' && ($f1['statut_label'] ?? '') === 'En attente' && array_key_exists('date_paiement', $f1) && $f1['date_paiement'] === null
        && ($f2['montant_total'] ?? null) === 17500 && ($f2['reste'] ?? null) === 17500 && ($f2['entreprise_nom'] ?? '') === "Test TP entreprise sans barème $stamp (fictif)",
        'each invoice: number, company, period, date, amount = covered parts of its prises en charge, nothing paid, "En attente"',
        json_encode($f1, JSON_UNESCAPED_UNICODE));
    ok(!array_key_exists('observations', $f1) && !str_contains($r['body'], 'Facture soumise via portail') && !str_contains($r['body'], 'chemin')
        && !str_contains($r['body'], 'factures-prestataires/'), 'no staff notes (observations) and no storage path in the answer');
    $doc = $f1['documents'][0] ?? [];
    ok(($f1['nb_docs'] ?? 0) === 1 && ($f2['nb_docs'] ?? 0) === 1 && ($doc['nom_fichier'] ?? '') === $docName && array_keys($doc) === ['id', 'nom_fichier'],
        'documents: id and file name only, one per invoice', json_encode($f1['documents'] ?? null, JSON_UNESCAPED_UNICODE));
    $docId = (int)($doc['id'] ?? 0);
    $r = $s['clinique']->page("/api/tiers-payant/facture-doc/$docId");
    ok($r['status'] === 200 && $r['body'] === $docBody && str_starts_with($r['headers']['content-type'] ?? '', 'application/pdf'),
        'the provider opens its document (link of the tab)', 'HTTP ' . $r['status']);
    $r2 = $s['clinique2']->page("/api/tiers-payant/facture-doc/$docId");
    $r3 = $s['autreorg']->page("/api/tiers-payant/facture-doc/$docId");
    $r4 = http('GET', "/api/tiers-payant/facture-doc/$docId");
    ok($r2['status'] === 403 && $r3['status'] === 403 && $r4['status'] === 401, 'another provider (same or other organization) cannot open it (403), nor anyone signed out (401)',
        "HTTP {$r2['status']} {$r3['status']} {$r4['status']}");

    // Staff record the payments in the back office (real API); other rows straight in the database.
    [$id1, $id2] = [(int)($f1['id'] ?? 0), (int)($f2['id'] ?? 0)];
    $r = $s['admin']->post("/api/factures-prestataires/$id1", ['statut' => 'payee', 'montant_paye' => 0]); // the reported case
    $r2 = $s['admin']->post("/api/factures-prestataires/$id2", ['montant_paye' => 5000]);
    ok($r['status'] === 200 && $r2['status'] === 200 && ($r2['json']['statut'] ?? '') === 'partiel',
        'staff: invoice 1 set to "Payée" (paid amount left at 0), invoice 2 partly paid (5 000)', why($r) . ' ' . why($r2));
    $factIns = $pdo->prepare("INSERT INTO factures_prestataires (org_id, numero, prestataire_id, entreprise_id, montant_total, montant_paye, date_facture, date_echeance, statut, observations)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Note interne du gestionnaire (fictif)')");
    $newFacture = function (array $values) use ($factIns, $pdo): int { $factIns->execute($values); return (int)$pdo->lastInsertId(); };
    $idLegacy = $newFacture([$oa, "FPRS-TP-L-$stamp", $pc, null, 9000, 0, "$y2-05-31", null, 'payee']); // saved "Payée" with 0 before the fix
    $idValidee = $newFacture([$oa, "FPRS-TP-V-$stamp", $pc, $e1, 4000, 0, "$y2-06-30", "$y2-07-31", 'validee']);
    $idOther = $newFacture([$oa, "FPRS-TP-O-$stamp", $fx['prestataires']['clinique2'], $e1, 3000, 0, $dbToday, null, 'en_attente']);
    $idOtherOrg = $newFacture([$ob, "FPRS-TP-B-$stamp", $fx['prestataires']['autreorg'], $fx['entreprises']['e3'], 6000, 6000, $dbToday, null, 'payee']);
    $idCross = $newFacture([$ob, "FPRS-TP-X-$stamp", $pc, null, 7000, 0, $dbToday, null, 'en_attente']); // other organization, this provider's id

    [$r, $rows] = $factList($s['clinique']);
    [$p1, $p2, $pl, $pv] = [$rows[$id1] ?? [], $rows[$id2] ?? [], $rows[$idLegacy] ?? [], $rows[$idValidee] ?? []];
    ok(($p1['statut'] ?? '') === 'payee' && ($p1['statut_label'] ?? '') === 'Payée' && ($p1['montant_paye'] ?? null) === 20000 && ($p1['reste'] ?? null) === 0
        && ($p1['date_paiement'] ?? '') === date('Y-m-d'),
        'the provider sees invoice 1 "Payée": paid = total, nothing left, payment date (the reported case)', json_encode($p1, JSON_UNESCAPED_UNICODE));
    ok(($p2['statut'] ?? '') === 'partiel' && ($p2['statut_label'] ?? '') === 'Partiellement payée' && ($p2['montant_paye'] ?? null) === 5000
        && ($p2['reste'] ?? null) === 12500 && array_key_exists('date_paiement', $p2) && $p2['date_paiement'] === null,
        'invoice 2 "Partiellement payée": 5 000 paid, 12 500 left, no payment date', json_encode($p2, JSON_UNESCAPED_UNICODE));
    ok($pl && ($pl['montant_paye'] ?? null) === 9000 && ($pl['reste'] ?? null) === 0 && $pl['date_paiement'] === null && $pl['entreprise_nom'] === null
        && $pl['periode_debut'] === null && $pl['periode_fin'] === null,
        'an invoice saved "Payée" with 0 before the fix reads as fully paid, its date unknown (not invented); no company, no period', json_encode($pl, JSON_UNESCAPED_UNICODE));
    ok(($pv['statut_label'] ?? '') === 'Validée' && ($pv['reste'] ?? null) === 4000 && ($pv['date_echeance'] ?? '') === "$y2-07-31", '"Validée": amount still due, due date');
    ok($r['status'] === 200 && $sorted(array_keys($rows)) === $dbFactIds($oa, $pc) && !isset($rows[$idOther]) && !isset($rows[$idOtherOrg]) && !isset($rows[$idCross]),
        "only its own invoices: not another provider's, not another organization's (even one carrying its provider id)");
    $expect = ['montant_total' => 0, 'montant_paye' => 0, 'reste' => 0];
    $par = array_fill_keys(['en_attente', 'validee', 'partiel', 'payee', 'rejetee'], 0);
    foreach ($rows as $f) {
        foreach ($expect as $k => $v) $expect[$k] = $v + (int)$f[$k];
        $par[$f['statut']]++;
    }
    $sum = $r['json']['summary'] ?? [];
    ok(($sum['montant_total'] ?? null) === $expect['montant_total'] && ($sum['montant_paye'] ?? null) === $expect['montant_paye'] && ($sum['reste'] ?? null) === $expect['reste']
        && ($sum['par_statut'] ?? null) == $par && ($r['json']['total'] ?? 0) === count($rows) && $par['payee'] >= 2 && $par['partiel'] >= 1 && $par['validee'] >= 1,
        'summary = the rows (amounts, count per status)', json_encode($sum));
    ok(!str_contains($r['body'], 'Note interne du gestionnaire') && !str_contains($r['body'], 'chemin'), 'still no staff notes nor storage paths');

    // "Rejetée" with a reason (Daouda #2): staff reject a portal invoice, the provider sees the reason, its prises en
    // charge become invoiceable again and the provider submits a corrected invoice.
    $windowR = ["$y2-02-01", "$y2-02-28"];
    $pecR = [];
    foreach (['R1' => ["$y2-02-03", 6000, 4800], 'R2' => ["$y2-02-17", 4000, 3200]] as $n => [$d, $total, $ipm]) {
        $pecIns->execute([$oa, "PEC-TP-TEST-$n-$stamp", $m2, $pc, $d, $total, $ipm, $total - $ipm]);
        $pecR[] = (int)$pdo->lastInsertId();
    }
    $pecStatus = function () use ($pdo, $pecR): array {
        return array_map('strval', $pdo->query('SELECT statut FROM prises_en_charge WHERE id IN (' . implode(',', $pecR) . ') ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    };
    $r = $s['clinique']->upload('/api/tiers-payant/facture-submit', ['date_debut' => $windowR[0], 'date_fin' => $windowR[1], 'entreprises[0]' => (string)$e1]);
    $idR = (int)($r['json']['factures'][0]['id'] ?? 0);
    ok($r['status'] === 201 && $idR > 0 && $pecStatus() === ['facturee', 'facturee'], 'a third portal invoice (2 prises en charge, now "facturee")', why($r));
    $r = $s['admin']->post("/api/factures-prestataires/$idR", ['statut' => 'rejetee']);
    $r2 = $s['admin']->post("/api/factures-prestataires/$idR", ['statut' => 'rejetee', 'motif_rejet' => '  ']);
    $r3 = $s['admin']->post("/api/factures-prestataires/$idR", ['statut' => 'rejetee', 'motif_rejet' => 'Pièces manquantes', 'montant_paye' => 1000]);
    ok($r['status'] === 422 && ($r['json']['error'] ?? '') === 'Indiquez le motif du rejet' && $r2['status'] === 422 && $r3['status'] === 422 && $pecStatus() === ['facturee', 'facturee'],
        'reject without a reason, with a blank reason, or with an amount paid → 422, nothing changed', why($r) . ' ' . why($r2) . ' ' . why($r3));
    $motif = "Ordonnance manquante pour l'acte du " . date('d/m', strtotime($windowR[0]) + 2 * 86400) . ' (fictif)';
    $r = $s['admin']->post("/api/factures-prestataires/$idR", ['statut' => 'rejetee', 'motif_rejet' => $motif]);
    $dbR = $pdo->query("SELECT statut, motif_rejet, montant_paye FROM factures_prestataires WHERE id = $idR")->fetch(PDO::FETCH_ASSOC);
    ok($r['status'] === 200 && ($r['json']['statut'] ?? '') === 'rejetee' && ($r['json']['pec_liberees'] ?? null) === 2 && ($r['json']['motif_rejet'] ?? '') === $motif
        && $dbR['statut'] === 'rejetee' && $dbR['motif_rejet'] === $motif && (int)$dbR['montant_paye'] === 0 && $pecStatus() === ['approuvee', 'approuvee'],
        'staff reject it with a reason: saved, its 2 prises en charge back to "approuvee" (to invoice)', why($r));
    [$r, $rowsR] = $factList($s['clinique']);
    $fr = $rowsR[$idR] ?? [];
    ok(($fr['statut'] ?? '') === 'rejetee' && ($fr['statut_label'] ?? '') === 'Rejetée' && ($fr['motif_rejet'] ?? '') === $motif && ($fr['reste'] ?? null) === 0
        && ($r['json']['summary']['par_statut']['rejetee'] ?? 0) >= 1 && array_key_exists('motif_rejet', $rowsR[$id2] ?? []) && $rowsR[$id2]['motif_rejet'] === null,
        'the provider sees "Rejetée" with the reason, nothing left to collect on it (other invoices: motif_rejet null)', json_encode($fr, JSON_UNESCAPED_UNICODE));
    [$r] = $factList($s['clinique'], '?statut=rejetee');
    ok($r['status'] === 200 && array_column($r['json']['data'] ?? [], 'id') === [$idR], '?statut=rejetee: the rejected invoice only', why($r));
    $r = $s['admin']->post("/api/factures-prestataires/$idR", ['statut' => 'validee']);
    $r2 = $s['admin']->post("/api/factures-prestataires/$id1", ['statut' => 'rejetee', 'motif_rejet' => 'Trop tard (fictif)']);
    $r3 = $s['admin']->post("/api/factures-prestataires/$id2", ['statut' => 'rejetee', 'motif_rejet' => 'Trop tard (fictif)', 'montant_paye' => 0]);
    ok($r['status'] === 422 && $r2['status'] === 422 && $r3['status'] === 422,
        'a rejected invoice keeps its status; a paid or partly paid invoice cannot be rejected (422)', why($r) . ' ' . why($r2) . ' ' . why($r3));
    $r = $s['clinique']->upload('/api/tiers-payant/facture-submit', ['date_debut' => $windowR[0], 'date_fin' => $windowR[1], 'entreprises[0]' => (string)$e1]);
    $idR2 = (int)($r['json']['factures'][0]['id'] ?? 0);
    $amountR2 = (int)$pdo->query("SELECT montant_total FROM factures_prestataires WHERE id = $idR2")->fetchColumn();
    ok($r['status'] === 201 && $idR2 > 0 && $idR2 !== $idR && $amountR2 === 8000 && $pecStatus() === ['facturee', 'facturee'],
        'the provider submits the corrected invoice for the same prises en charge (8 000)', why($r));
    [$r, $paid] = $factList($s['clinique'], '?statut=payee');
    ok($r['status'] === 200 && $sorted(array_keys($paid)) === $dbFactIds($oa, $pc, 'payee') && isset($paid[$id1], $paid[$idLegacy]), '?statut=payee: the paid invoices only', why($r));
    [$r] = $factList($s['clinique'], '?statut=reglee');
    ok($r['status'] === 422, 'unknown status filter → 422', why($r));
    [$r, $rows2] = $factList($s['clinique2']);
    [$r2, $rowsB] = $factList($s['autreorg']);
    ok($r['status'] === 200 && $sorted(array_keys($rows2)) === $dbFactIds($oa, $fx['prestataires']['clinique2']) && isset($rows2[$idOther])
        && $r2['status'] === 200 && array_keys($rowsB) === [$idOtherOrg],
        'another provider of the organization, and one of the other organization, see only their own invoices', why($r) . ' ' . why($r2));
    $r = http('GET', '/api/tiers-payant/factures', null, ['headers' => ['Accept: application/json']]);
    $r2 = $s['admin']->get('/api/tiers-payant/factures');
    ok($r['status'] === 401 && $r2['status'] === 401, 'without a provider session (signed out, staff only) → 401', why($r) . ' ' . why($r2));
    $extraLogin = "tp.presta.factures.$stamp";
    $extraId = $insert('INSERT INTO utilisateurs_prestataires (org_id, prestataire_id, login, password_hash, nom_complet, is_active) VALUES (?, ?, ?, ?, ?, 1)',
        [$oa, $pc, $extraLogin, $hash, 'Agent factures (fictif)']);
    $sx = login($extraLogin, $password, '/tiers-payant');
    [$r, $rowsX] = $sx ? $factList($sx) : [['status' => 0], []];
    $pdo->prepare('UPDATE utilisateurs_prestataires SET is_active = 0 WHERE id = ?')->execute([$extraId]);
    [$r2] = $sx ? $factList($sx) : [['status' => 0]];
    ok($sx !== null && $r['status'] === 200 && $sorted(array_keys($rowsX)) === $dbFactIds($oa, $pc) && $r2['status'] === 401,
        "another account of the provider sees the same invoices; once that account is deactivated, 401", why($r) . ' ' . why($r2));

    // The portal page: tab, table, labels from the server (Invoices::STATUT_LABELS), scripts that parse.
    $r = $s['clinique']->page('/tiers-payant');
    $factSection = function (string $html): string {
        return preg_match('#<div x-show="module === \'factures\'" x-cloak id="tp-mes-factures">.*?<!-- /module factures -->#s', $html, $mm) ? $mm[0] : '';
    };
    $section = $factSection($r['body']);
    ok($r['status'] === 200 && str_contains($r['body'], 'data-tp-tab="factures"') && $section !== '' && str_contains($section, '<th>Entreprise</th>')
        && str_contains($section, "'/api/tiers-payant/facture-doc/'") && str_contains($r['body'], "'/api/tiers-payant/factures'")
        && str_contains($r['body'], '"factureStatuts":{"en_attente":"En attente","validee":"Validée","partiel":"Partiellement payée","payee":"Payée","rejetee":"Rejetée"}')
        && str_contains($section, 'data-tp="motif"'),
        'portal page: "Mes factures" tab and table (column "Entreprise" on I\'KARANGE), document links, status labels from the server, reason of a rejected invoice', 'HTTP ' . $r['status']);
    $node = trim((string)shell_exec('command -v node 2>/dev/null'));
    if ($node !== '') {
        preg_match_all('#<script>(.*?)</script>#s', $r['body'], $scripts);
        $bad = [];
        foreach ($scripts[1] as $i => $js) {
            file_put_contents("$scratch/portal-script-$i.js", $js);
            $out = [];
            exec(escapeshellarg($node) . ' --check ' . escapeshellarg("$scratch/portal-script-$i.js") . ' 2>&1', $out, $code);
            if ($code !== 0) $bad[] = "script $i: " . implode(' ', array_slice($out, 0, 4));
        }
        ok(!$bad && count($scripts[1]) >= 2, 'inline scripts of the portal page parse (node --check)', implode(' | ', $bad));
    } else {
        echo "  skip inline scripts of the portal page: node not found\n";
    }

    // Assur Plus (same code and database, its own address): same invoices, the column reads "Souscripteur".
    $apPort = $port + 4;
    $apLog = "$scratch/assurplus-server.log";
    $ap = startServer($apPort, ["$repo/legacy/assurplus/index.php"], $apLog, ['APP_URL' => "http://127.0.0.1:$apPort", 'PHP_CLI_SERVER_WORKERS' => '2']);
    $savedBase = $base;
    try {
        $base = "http://127.0.0.1:$apPort";
        $apUp = false;
        for ($i = 0; $i < 50 && !$apUp && is_resource($ap); $i++) {
            usleep(100000);
            $apUp = http('GET', '/api/tiers-payant/factures', null, ['headers' => ['Accept: application/json']])['status'] === 401;
        }
        $sAp = $apUp ? login($fx['logins']['clinique'], $password, '/tiers-payant') : null;
        $r = $sAp ? $sAp->page('/tiers-payant') : ['status' => 0, 'body' => ''];
        $apSection = $factSection($r['body']);
        [$r2, $apRows] = $sAp ? $factList($sAp) : [['status' => 0], []];
        ok($apUp && $sAp !== null && $r['status'] === 200 && str_contains($apSection, '<th>Souscripteur</th>') && !str_contains($apSection, 'Entreprise')
            && $r2['status'] === 200 && isset($apRows[$id1]) && $sorted(array_keys($apRows)) === $dbFactIds($oa, $pc),
            'Assur Plus: same invoices, the column reads "Souscripteur"', "up=" . var_export($apUp, true) . ' HTTP ' . $r['status'] . ' ' . why($r2));
    } finally {
        $base = $savedBase;
        stopServer($ap);
    }
    preg_match_all('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)[^\n]*/', (string)@file_get_contents($apLog), $mm);
    ok(!$mm[0], 'Assur Plus server log: no PHP warning, notice or error', implode(' | ', array_slice(array_unique($mm[0]), 0, 5)));

    // ── 12. Médicaments (B2): rules, guards, CRUD ────────
    step('Médicaments: rules, page and API guards, add / edit / deactivate / delete');
    $wrong = [];
    foreach (['ord 7k4 m2p' => 'ORD-7K4M2P', '7K4M2P' => 'ORD-7K4M2P', 'ORD-7K4M2P' => 'ORD-7K4M2P', ' Ord_7k4.m2p ' => 'ORD-7K4M2P',
                 'ORD-7K4M2O' => null, 'ORD-7K4M2' => null, 'ORD-7K4M2PP' => null, 'ORD-0K4M2P' => null, '' => null] as $in => $expected) {
        if (Ordonnances::normaliseNumero((string)$in) !== $expected) $wrong[] = var_export((string)$in, true);
    }
    $drawn = [];
    for ($i = 0; $i < 300; $i++) $drawn[] = Ordonnances::newNumero();
    ok(!$wrong && !array_filter($drawn, fn($n) => !preg_match('/^ORD-[' . Ordonnances::NUMERO_ALPHABET . ']{6}$/', $n)) && count(array_unique($drawn)) >= 299,
        'numero: ORD- + 6 characters without 0 / O / 1 / I / L; typing tolerance (case, spaces, dashes, prefix optional)', implode(' ', $wrong));
    $savedValidite = getenv('ORDONNANCE_VALIDITE_JOURS');
    putenv('ORDONNANCE_VALIDITE_JOURS');
    $defaultDays = Ordonnances::validiteJours();
    putenv('ORDONNANCE_VALIDITE_JOURS=abc');
    $badDays = Ordonnances::validiteJours();
    putenv('ORDONNANCE_VALIDITE_JOURS=' . $savedValidite);
    ok($defaultDays === 90 && $badDays === 90 && Ordonnances::validiteJours() === 60, 'validity: 90 days by default, ORDONNANCE_VALIDITE_JOURS when valid');
    ok(Ordonnances::statutAffiche(['statut' => 'emise', 'date_expiration' => '2020-01-01']) === 'expiree'
        && Ordonnances::statutAffiche(['statut' => 'delivree', 'date_expiration' => '2020-01-01']) === 'delivree'
        && Ordonnances::statutAffiche(['statut' => 'partiellement_delivree', 'date_expiration' => $today]) === 'partiellement_delivree',
        'status shown: "expirée" once the validity has passed, unless fully dispensed (valid through its last day)');
    ok(ORDONNANCE_PRESCRIBER_TYPES === ['clinique', 'hopital', 'dentiste'] && Ordonnances::canDispense('pharmacie') && !Ordonnances::canPrescribe('pharmacie')
        && !Ordonnances::canPrescribe('laboratoire') && !Ordonnances::canDispense('clinique'), 'prescribers: clinique, hôpital, dentiste; dispensers: pharmacie');
    $medRows = [
        ['Catalogue fictif du test (aucune donnée réelle)'],
        ['Désignation', 'Molécule', 'Forme galénique', 'Dosage', 'Présentation', 'Prix public', 'Code CIP', 'Actif'],
        ['Paracétamol fictif', 'paracétamol', 'Comprimé', '500 mg', 'Boîte de 8', '1 111', '', ''],
        ['Paracétamol fictif', 'paracétamol', 'Comprimé', '500mg', 'Boîte de 16', '2.222', '', 'Oui'],
        ['PARACETAMOL FICTIF', '', 'comprime', '500 MG', 'boite de 8', '1 333', '', ''],
        ['Amoxicilline fictive', '', 'Gélule', '1 g', '', '3,5', 'TPX1', ''],
        ['', '', '', '', '', '100', 'TPX2', ''],
        ['Sirop fictif', '', 'Sirop', '', '', '', 'tpx3', 'peut-être'],
        ['Collyre fictif', '', 'Collyre', '', '', '-5', 'TPX-É', ''],
    ];
    $parsed = Medicaments::fromRows($medRows);
    $errorLines = array_map(fn($e) => (int)preg_replace('/^Ligne (\d+).*$/s', '$1', $e), $parsed['errors']);
    ok(array_column($parsed['records'], 'line') === [3, 4] && $parsed['records'][0]['prix'] === 1111 && $parsed['records'][1]['prix'] === 2222
        && $parsed['records'][0]['code'] === '' && $parsed['records'][1]['is_active'] === true && $parsed['records'][0]['dci'] === 'paracétamol'
        && $errorLines === [5, 6, 7, 8, 9] && $parsed['headerLine'] === 2,
        'Medicaments::fromRows: aliases (Désignation, Molécule, Forme galénique, Présentation, Prix public, Code CIP), two packagings are two medications, '
        . 'same medication without code twice / decimal or negative price / no name / bad Actif / accented code → row errors', json_encode($parsed['errors'], JSON_UNESCAPED_UNICODE));
    ok(!array_filter($parsed['errors'], fn($e) => str_contains($e, '3,5') || str_contains($e, '-5') || str_contains($e, '1 333') || str_contains($e, 'peut-être')),
        'row errors never echo a price or a cell value');
    ok(Medicaments::identityKey('Paracétamol', '500 mg', 'Comprimé', 'Boîte de 8') === Medicaments::identityKey('PARACETAMOL', '500MG', 'comprime', 'boite de 8')
        && Medicaments::libelle(['nom' => 'Paracétamol', 'dosage' => '500 mg', 'forme' => 'comprimé', 'conditionnement' => 'boîte de 16']) === 'Paracétamol 500 mg, comprimé (boîte de 16)'
        && Medicaments::generatedCode(7) === 'MED-00007' && Medicaments::generatedNumber('med-00012') === 12 && Medicaments::generatedNumber('MED-12A') === null,
        'identity without case / accents / spaces; line text "Nom dosage, forme (conditionnement)"; generated codes MED-00001…');

    $r = http('GET', '/api/medicaments', null, ['headers' => ['Accept: application/json']]);
    ok($r['status'] === 401, 'API without a session → 401', why($r));
    $r = http('GET', '/medicaments');
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/login', 'page without a session → /login');
    $r = $s['none']->page('/medicaments');
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/', 'page without the "medicaments" permission → dashboard');
    foreach (['/api/medicaments', '/api/medicaments/export?format=csv'] as $path) {
        $r = $s['pecOnly']->get($path);
        ok($r['status'] === 403, "$path without permission (\"pec\" only) → 403", why($r));
    }
    $r = $s['pecOnly']->post('/api/medicaments', ['nom' => 'X', 'prix' => '1']);
    ok($r['status'] === 403, 'create without permission → 403', why($r));
    $r = $s['clinique']->get('/api/medicaments');
    ok($r['status'] === 401, 'provider session: back-office API → 401', why($r));
    $r = $s['admin']->page('/medicaments');
    ok($r['status'] === 200 && str_contains($r['body'], 'medicamentsPage()') && str_contains($r['body'], 'Importer un fichier Excel/CSV')
        && str_contains($r['body'], '/api/medicaments/export?format=xlsx&amp;modele=1'), 'administrator: page renders (import, template)', 'HTTP ' . $r['status']);
    $medPage = $r['body'];
    $r = $s['admin']->page('/');
    $r2 = $s['none']->page('/');
    ok(str_contains($r['body'], 'href="/medicaments"') && str_contains($r['body'], 'href="/ordonnances"') && !str_contains($r2['body'], 'href="/medicaments"')
        && !str_contains($r2['body'], 'href="/ordonnances"'), 'menu: "Médicaments" and "Ordonnances" for the administrator, hidden without the permissions');

    $meds = [];
    $medCount = fn(int $org) => (int)$pdo->query("SELECT COUNT(*) FROM medicaments WHERE org_id = $org")->fetchColumn();
    $r = $s['admin']->post('/api/medicaments', ['code' => 'TPM-AMOX', 'nom' => 'Amoxicilline fictive', 'dci' => 'amoxicilline', 'forme' => 'Gélule', 'dosage' => '500 mg',
        'conditionnement' => 'Boîte de 12', 'prix' => '2500']);
    $meds['amox'] = (int)($r['json']['id'] ?? 0);
    ok($r['status'] === 201 && ($r['json']['code'] ?? '') === 'TPM-AMOX', 'add a medication with its code', why($r));
    $r = $s['admin']->post('/api/medicaments', ['nom' => 'Ibuprofène fictif', 'forme' => 'Comprimé', 'dosage' => '400 mg', 'prix' => 1800]);
    $meds['ibu'] = (int)($r['json']['id'] ?? 0);
    $r2 = $s['admin']->post('/api/medicaments', ['nom' => 'Vitamine C fictive', 'forme' => 'Comprimé effervescent', 'prix' => '']);
    $meds['vitc'] = (int)($r2['json']['id'] ?? 0);
    ok($r['status'] === 201 && ($r['json']['code'] ?? '') === 'MED-00001' && $r2['status'] === 201 && ($r2['json']['code'] ?? '') === 'MED-00002'
        && (int)$pdo->query("SELECT prix FROM medicaments WHERE id = {$meds['vitc']}")->fetchColumn() === 0,
        'without a code: MED-00001, MED-00002 (next free number); empty price → 0 (not priced)', why($r) . ' ' . why($r2));
    foreach ([[['code' => 'tpm-amox', 'nom' => 'Doublon', 'prix' => '1'], 'existe déjà'], [['nom' => 'Prix décimal', 'prix' => '12,5'], 'prix invalide'],
                 [['nom' => '', 'prix' => '1'], 'Nom manquant'], [['code' => 'TPM-É', 'nom' => 'Code accentué', 'prix' => '1'], 'code invalide']] as [$body, $expect]) {
        $r = $s['admin']->post('/api/medicaments', $body);
        ok($r['status'] === 422 && stripos((string)($r['json']['error'] ?? ''), $expect) !== false, "invalid medication → 422 ($expect)", why($r));
    }
    $r = $s['admin']->post('/api/medicaments', ['nom' => 'Sans CSRF', 'prix' => '1'], false);
    ok($r['status'] === 403, 'without the CSRF token → 403', why($r));
    $r = $s['admin']->post("/api/medicaments/{$meds['ibu']}", ['prix' => '1900', 'conditionnement' => 'Boîte de 20']);
    $row = $pdo->query("SELECT code, nom, prix, conditionnement, dosage FROM medicaments WHERE id = {$meds['ibu']}")->fetch();
    ok($r['status'] === 200 && (int)$row['prix'] === 1900 && $row['conditionnement'] === 'Boîte de 20' && $row['code'] === 'MED-00001' && $row['dosage'] === '400 mg',
        'edit: price and packaging changed, other fields kept', why($r));
    $r = $s['admin']->post("/api/medicaments/{$meds['ibu']}", ['code' => '']);
    ok($r['status'] === 422, 'edit: the code cannot be emptied', why($r));
    $r = $s['admin']->post('/api/medicaments', ['code' => 'TPM-DEL', 'nom' => 'À supprimer (fictif)', 'prix' => '10']);
    $delId = (int)($r['json']['id'] ?? 0);
    $r = $s['admin']->delete("/api/medicaments/$delId");
    ok($r['status'] === 200 && !$pdo->query("SELECT COUNT(*) FROM medicaments WHERE id = $delId")->fetchColumn(), 'delete an unused medication', why($r));
    $r = $s['admin']->post('/api/medicaments', ['code' => 'TPM-OFF', 'nom' => 'Retiré fictif', 'prix' => '700']);
    $meds['off'] = (int)($r['json']['id'] ?? 0);
    $r = $s['admin']->post("/api/medicaments/{$meds['off']}", ['is_active' => false]);
    ok($r['status'] === 200 && (int)$pdo->query("SELECT is_active FROM medicaments WHERE id = {$meds['off']}")->fetchColumn() === 0, 'deactivate', why($r));
    $r = $s['admin']->get('/api/medicaments?statut=actif&q=' . rawurlencode('fictive'));
    ok($r['status'] === 200 && array_column($r['json']['data'] ?? [], 'code') === ['TPM-AMOX', 'MED-00002'] && ($r['json']['compteurs']['inactifs'] ?? 0) === 1,
        'list: search (name / DCI / code), active only, counts', why($r) . ' ' . json_encode(array_column($r['json']['data'] ?? [], 'code')));
    $r = $s['admin']->get('/api/medicaments?q=' . rawurlencode('%'));
    ok(($r['json']['total'] ?? -1) === 0, 'search: "%" is a literal character');
    $medOther = $insert('INSERT INTO medicaments (org_id, code, nom, prix) VALUES (?, ?, ?, ?)', [$ob, 'TPM-AMOX', 'Amoxicilline autre org (fictif)', 4321]);
    $r = $s['admin']->post("/api/medicaments/$medOther", ['nom' => 'pirate']);
    $r2 = $s['admin']->delete("/api/medicaments/$medOther");
    $r3 = $s['admin']->get("/api/medicaments/$medOther");
    ok($r['status'] === 404 && $r2['status'] === 404 && $r3['status'] === 404 && $pdo->query("SELECT nom FROM medicaments WHERE id = $medOther")->fetchColumn() === 'Amoxicilline autre org (fictif)',
        'a medication of another organization (same code) → 404, untouched', why($r));

    // ── 13. Médicaments: import / export ──────────────────
    step('Médicaments: import Excel / CSV (preview, apply, generated codes, upsert by code or by name), export, template');
    $r = $s['admin']->page('/api/medicaments/export?format=xlsx&modele=1');
    file_put_contents("$scratch/med-modele.xlsx", $r['body']);
    $header = ['Code', 'Nom', 'DCI', 'Forme', 'Dosage', 'Conditionnement', 'Famille', 'Prix (FCFA)', 'Actif'];
    ok($r['status'] === 200 && str_contains($r['headers']['content-disposition'] ?? '', 'modele-catalogue-medicaments.xlsx')
        && Spreadsheet::read("$scratch/med-modele.xlsx") === [$header] && str_contains($r['headers']['cache-control'] ?? '', 'no-store'), 'template .xlsx: header row only, private');
    $r = $s['admin']->page('/api/medicaments/export?format=csv&modele=1');
    file_put_contents("$scratch/med-modele.csv", $r['body']);
    ok($r['status'] === 200 && Spreadsheet::read("$scratch/med-modele.csv") === [$header], 'template .csv');

    $medFile = Spreadsheet::toXlsx([
        ['Catalogue fictif du test (aucune donnée réelle)'],
        ['Désignation', 'DCI', 'Forme', 'Dosage', 'Conditionnement', 'Prix', 'Code'],
        ['Paracétamol fictif', 'paracétamol', 'Comprimé', '500 mg', 'Boîte de 8', 1000, ''],
        ['Paracétamol fictif', 'paracétamol', 'Comprimé', '500 mg', 'Boîte de 16', '1 800', ''],
        ['Sirop antitussif fictif', '', 'Sirop', '100 ml', '', 3200, ''],
        ['Ibuprofène fictif', '', 'comprimé', '400MG', 'boîte de 20', 1950, ''],          // = MED-00001 by name / dosage / form / packaging
        ['Amoxicilline fictive', 'amoxicilline', 'Gélule', '500 mg', 'Boîte de 12', 2600, 'tpm-amox'], // by code (case ignored)
    ], 'Médicaments');
    $before = $medCount($oa);
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('meds.xlsx', $medFile, Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    $j = $r['json'] ?? [];
    $byLine = [];
    foreach ($j['apercu'] ?? [] as $c) $byLine[(int)$c['ligne']] = $c;
    ok($r['status'] === 200 && ($j['nouveaux'] ?? -1) === 3 && ($j['modifies'] ?? -1) === 2 && ($j['codes_generes'] ?? -1) === 3 && ($j['nb_erreurs'] ?? -1) === 0
        && $medCount($oa) === $before && ($byLine[3]['code'] ?? '') === 'MED-00003' && ($byLine[4]['code'] ?? '') === 'MED-00004' && ($byLine[5]['code'] ?? '') === 'MED-00005'
        && ($byLine[6]['code'] ?? '') === 'MED-00001' && ($byLine[6]['changements'] ?? null) === ['forme', 'dosage', 'conditionnement', 'prix']
        && ($byLine[7]['changements'] ?? null) === ['code', 'prix'], 'xlsx preview: 3 new (codes MED-00003…05 announced), MED-00001 matched by name, TPM-AMOX by code; nothing written',
        why($r) . ' ' . json_encode($j['apercu'] ?? $j, JSON_UNESCAPED_UNICODE));
    $r = $s['pecOnly']->upload('/api/medicaments/import', ['file' => upload('meds.xlsx', $medFile, Spreadsheet::XLSX_MIME), 'mode' => 'apply']);
    $r2 = $s['admin']->upload('/api/medicaments/import', ['file' => upload('meds.xlsx', $medFile, Spreadsheet::XLSX_MIME), 'mode' => 'apply'], false);
    ok($r['status'] === 403 && $r2['status'] === 403 && $medCount($oa) === $before, 'import without the permission / without the CSRF token → 403', why($r) . ' ' . why($r2));
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('meds.xlsx', $medFile, Spreadsheet::XLSX_MIME), 'mode' => 'apply']);
    $ibu = $pdo->query("SELECT code, prix, dosage FROM medicaments WHERE id = {$meds['ibu']}")->fetch();
    $amox = $pdo->query("SELECT code, prix FROM medicaments WHERE id = {$meds['amox']}")->fetch();
    $para16 = $pdo->query("SELECT id, code, prix FROM medicaments WHERE org_id = $oa AND conditionnement = 'Boîte de 16'")->fetch();
    ok($r['status'] === 200 && $medCount($oa) === $before + 3 && $ibu['code'] === 'MED-00001' && (int)$ibu['prix'] === 1950 && $ibu['dosage'] === '400MG'
        && $amox['code'] === 'tpm-amox' && (int)$amox['prix'] === 2600 && ($para16['code'] ?? '') === 'MED-00004' && (int)$para16['prix'] === 1800,
        'xlsx apply: medications created with their codes, existing ones updated in place (same ids)', why($r));
    $meds['para8'] = (int)$pdo->query("SELECT id FROM medicaments WHERE org_id = $oa AND code = 'MED-00003'")->fetchColumn();
    $meds['para16'] = (int)$para16['id'];
    $meds['sirop'] = (int)$pdo->query("SELECT id FROM medicaments WHERE org_id = $oa AND code = 'MED-00005'")->fetchColumn();
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('meds.xlsx', $medFile, Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    ok(($r['json']['inchanges'] ?? -1) === 5 && ($r['json']['nouveaux'] ?? -1) === 0 && ($r['json']['modifies'] ?? -1) === 0,
        'same file again: 5 unchanged (the rows without code find the medications by name, dosage, form and packaging)', why($r));

    $csv = "Code;Nom;Dosage;Forme;Conditionnement;Prix unitaire;Actif\r\n"
        . ";Paracétamol fictif;500 mg;Comprimé;Boîte de 8;1 050 F;Oui\r\n"
        . "MED-00005;Sirop antitussif fictif;100 ml;Sirop;;3200;Non\r\n"
        . ";Pommade fictive;5 %;Pommade;Tube de 30 g;2 750;\r\n";
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('meds.csv', mb_convert_encoding($csv, 'Windows-1252', 'UTF-8'), 'text/csv'), 'mode' => 'apply']);
    $para8 = $pdo->query("SELECT code, prix FROM medicaments WHERE id = {$meds['para8']}")->fetch();
    $pommade = $pdo->query("SELECT code, nom, dosage FROM medicaments WHERE org_id = $oa AND forme = 'Pommade'")->fetch();
    ok($r['status'] === 200 && ($r['json']['nouveaux'] ?? -1) === 1 && ($r['json']['modifies'] ?? -1) === 2 && $para8['code'] === 'MED-00003' && (int)$para8['prix'] === 1050
        && (int)$pdo->query("SELECT is_active FROM medicaments WHERE id = {$meds['sirop']}")->fetchColumn() === 0
        && ($pommade['code'] ?? '') === 'MED-00006' && $pommade['nom'] === 'Pommade fictive' && $pommade['dosage'] === '5 %',
        'CSV Windows-1252: price updated through the name, "Actif: Non" deactivates by code, new one gets MED-00006, accents kept',
        why($r) . ' ' . json_encode($r['json']['erreurs'] ?? null, JSON_UNESCAPED_UNICODE));
    $pdo->prepare('UPDATE medicaments SET is_active = 1 WHERE id = ?')->execute([$meds['sirop']]);

    $bad = "Code;Nom;Forme;Dosage;Prix\n"
        . ";Correct fictif;Comprimé;10 mg;500\n"
        . ";Prix décimal fictif;Comprimé;10 mg;4321,5\n"
        . ";Correct fictif;comprimé;10MG;600\n"
        . "TPX-9;;Comprimé;;100\n"
        . "TPM-AMOX;Doublon de code;;;100\n"
        . "tpm-amox;Doublon de code bis;;;100\n";
    $snapshot = $pdo->query("SELECT code, nom, prix, is_active FROM medicaments WHERE org_id = $oa ORDER BY id")->fetchAll();
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('erreurs.csv', $bad, 'text/csv'), 'mode' => 'preview']);
    $errs = $r['json']['erreurs'] ?? [];
    ok($r['status'] === 200 && ($r['json']['nb_erreurs'] ?? 0) === 4 && array_map(fn($e) => (int)preg_replace('/^Ligne (\d+).*$/s', '$1', $e), $errs) === [3, 4, 5, 7]
        && !array_filter($errs, fn($e) => str_contains($e, '4321')), 'preview with errors: decimal price, same medication without code, no name, duplicate code (lines named, no price echoed)',
        json_encode($errs, JSON_UNESCAPED_UNICODE));
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('erreurs.csv', $bad, 'text/csv'), 'mode' => 'apply']);
    ok($r['status'] === 422 && $pdo->query("SELECT code, nom, prix, is_active FROM medicaments WHERE org_id = $oa ORDER BY id")->fetchAll() === $snapshot,
        'apply with errors → 422, nothing imported (not even the valid rows)', why($r));
    // Two catalogue medications with the same name / dosage / form / packaging (different codes): a row without code is ambiguous.
    $insert('INSERT INTO medicaments (org_id, code, nom, forme, dosage, prix) VALUES (?, ?, ?, ?, ?, ?)', [$oa, 'TPM-JUM1', 'Jumeau fictif', 'Comprimé', '5 mg', 100]);
    $insert('INSERT INTO medicaments (org_id, code, nom, forme, dosage, prix) VALUES (?, ?, ?, ?, ?, ?)', [$oa, 'TPM-JUM2', 'Jumeau fictif', 'Comprimé', '5 mg', 100]);
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('ambigu.csv', "Nom;Forme;Dosage;Prix\nJumeau fictif;Comprimé;5 mg;150\n", 'text/csv'), 'mode' => 'apply']);
    ok($r['status'] === 422 && str_contains(implode(' ', $r['json']['erreurs'] ?? []), 'TPM-JUM1, TPM-JUM2'), 'a row without code matching two medications → error naming their codes', why($r));
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('sans-prix.csv', "Nom;Forme\nX;Y\n", 'text/csv'), 'mode' => 'preview']);
    ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), 'Prix'), 'file without the Prix column → 422 (header not found)', why($r));

    // The insurer's price list as it is (fictional rows): empty first column, "Famille d'actes | NOART | LIBART | P. PUBLIC |
    // Nomenclature", a total line at the end.
    $insurer = Spreadsheet::toXlsx([
        ['', 'Famille d’actes', 'NOART', 'LIBART', 'P. PUBLIC', 'Nomenclature'],
        ['', 'PPH - Pharmacie', '990001', 'ANTALGIQUE FICTIF 1G CPR B/8', 1500, ''],
        ['', 'SVAC - Vaccins', '990002', 'VACCIN FICTIF INJ FL/1', 9000, ''],
        ['', 'PCONT - Contraceptif', '990003', 'CONTRACEPTIF FICTIF CPR B/28', 500, ''],
        ['', '', '', 'TOTAL', 11000, ''],
    ], 'Feuil2');
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('liste-assureur.xlsx', $insurer, Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    ok($r['status'] === 200 && ($r['json']['nouveaux'] ?? -1) === 3 && ($r['json']['ignores'] ?? -1) === 1 && ($r['json']['nb_erreurs'] ?? -1) === 0
        && ($r['json']['colonnes'] ?? []) === ['famille', 'code', 'nom', 'prix'],
        "insurer's list as it is (NOART, LIBART, P. PUBLIC, Famille d'actes): 3 to add, the total line skipped, Nomenclature ignored", why($r));
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('liste-assureur.xlsx', $insurer, Spreadsheet::XLSX_MIME), 'mode' => 'apply']);
    $vac = $pdo->query("SELECT nom, famille, prix FROM medicaments WHERE org_id = $oa AND code = '990002'")->fetch();
    ok($r['status'] === 200 && ($vac['famille'] ?? '') === 'SVAC - Vaccins' && (int)$vac['prix'] === 9000 && $vac['nom'] === 'VACCIN FICTIF INJ FL/1',
        'applied: code = NOART, name = LIBART, price = P. PUBLIC, family stored', why($r));
    $insurer2 = Spreadsheet::toXlsx([['', 'Famille d’actes', 'NOART', 'LIBART', 'P. PUBLIC'], ['', 'SVAC - Vaccins', '990002', 'VACCIN FICTIF INJ FL/1', 9500]], 'Feuil2');
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('liste-assureur-2.xlsx', $insurer2, Spreadsheet::XLSX_MIME), 'mode' => 'apply']);
    $r2 = $s['admin']->get('/api/medicaments?famille=' . rawurlencode('SVAC - Vaccins') . '&statut=');
    ok($r['status'] === 200 && ($r['json']['modifies'] ?? -1) === 1 && (int)$pdo->query("SELECT prix FROM medicaments WHERE org_id = $oa AND code = '990002'")->fetchColumn() === 9500
        && array_column($r2['json']['data'] ?? [], 'code') === ['990002'] && in_array('PCONT - Contraceptif', array_column($r2['json']['familles'] ?? [], 'famille'), true),
        'new list: price updated by NOART (upsert); staff list filtered by family, families listed', why($r) . ' ' . why($r2));
    $r = $s['clinique']->get('/api/tiers-payant/medicaments?q=990002');
    $r2 = $s['clinique']->get('/api/tiers-payant/medicaments?q=' . rawurlencode('vaccin fic'));
    ok(($r['json']['data'][0]['code'] ?? '') === '990002' && ($r2['json']['data'][0]['code'] ?? '') === '990002' && ($r['json']['data'][0]['famille'] ?? '') === 'SVAC - Vaccins',
        'prescriber search by code or by label finds it', why($r));
    $pdo->exec("DELETE FROM medicaments WHERE org_id = $oa AND code IN ('990001', '990002', '990003')");

    $activeBefore = (int)$pdo->query("SELECT COUNT(*) FROM medicaments WHERE org_id = $oa AND is_active = 1")->fetchColumn();
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('partiel.csv', "Code;Nom;Prix\nTPM-AMOX;Amoxicilline fictive;2600\n", 'text/csv'),
        'mode' => 'preview', 'desactiver_absents' => '1']);
    ok($r['status'] === 200 && ($r['json']['desactives'] ?? -1) === $activeBefore - 1, 'preview "désactiver les absents": the active medications absent from the file', why($r));

    $r = $s['admin']->page('/api/medicaments/export?format=xlsx');
    file_put_contents("$scratch/med-export.xlsx", $r['body']);
    $exported = Medicaments::fromRows(Spreadsheet::read("$scratch/med-export.xlsx"));
    $dbMeds = $pdo->query("SELECT code, nom, dci, forme, dosage, conditionnement, prix, is_active FROM medicaments WHERE org_id = $oa ORDER BY code")->fetchAll();
    $fromFile = array_map(fn($x) => [$x['code'], $x['nom'], $x['dci'], $x['forme'], $x['dosage'], $x['conditionnement'], $x['prix'], $x['is_active'] ? 1 : 0], $exported['records']);
    $fromDb = array_map(fn($x) => [$x['code'], $x['nom'], $x['dci'], $x['forme'], $x['dosage'], $x['conditionnement'], (int)$x['prix'], (int)$x['is_active']], $dbMeds);
    usort($fromFile, fn($a, $b) => strcmp($a[0], $b[0]));
    usort($fromDb, fn($a, $b) => strcmp($a[0], $b[0]));
    ok($r['status'] === 200 && str_contains($r['headers']['content-disposition'] ?? '', 'catalogue-medicaments-') && !$exported['errors'] && $fromFile === $fromDb,
        'export .xlsx read back = the catalogue (codes, names, DCI, forms, dosages, packagings, prices, active flags)');
    $r = $s['admin']->upload('/api/medicaments/import', ['file' => upload('export.xlsx', (string)file_get_contents("$scratch/med-export.xlsx"), Spreadsheet::XLSX_MIME), 'mode' => 'preview']);
    ok(($r['json']['inchanges'] ?? -1) === count($dbMeds) && ($r['json']['nouveaux'] ?? -1) === 0 && ($r['json']['modifies'] ?? -1) === 0, 're-importing the export changes nothing', why($r));
    $r = $s['admin']->page('/api/medicaments/export?format=csv');
    file_put_contents("$scratch/med-export.csv", $r['body']);
    ok($r['status'] === 200 && count(Medicaments::fromRows(Spreadsheet::read("$scratch/med-export.csv"))['records']) === count($dbMeds), 'export .csv read back: same medications');

    // ── 14. Provider autocomplete ─────────────────────────
    step('Provider portal: GET /api/tiers-payant/medicaments (autocomplete), extra providers');
    foreach (['pharmacie2' => [$oa, 'pharmacie 2', 'pharmacie'], 'pharmacieB' => [$ob, 'pharmacie autre org', 'pharmacie'], 'labo' => [$oa, 'laboratoire', 'laboratoire']] as $k => [$org, $n, $type]) {
        $fx['prestataires'][$k] = $provider($org, $n, $type);
        $fx['logins'][$k] = "tp.presta.$k.$stamp";
        $fx['portal'][$k] = $insert('INSERT INTO utilisateurs_prestataires (org_id, prestataire_id, login, password_hash, nom_complet, is_active) VALUES (?, ?, ?, ?, ?, 1)',
            [$org, $fx['prestataires'][$k], $fx['logins'][$k], $hash, "Agent $k (fictif)"]);
        $s[$k] = login($fx['logins'][$k], $password, '/tiers-payant');
    }
    ok($s['pharmacie2'] && $s['pharmacieB'] && $s['labo'], 'sessions of a second pharmacy, a pharmacy of the other organization and a laboratory');
    if (!$s['pharmacie2'] || !$s['pharmacieB'] || !$s['labo']) fatal('extra provider sessions missing');
    $r = http('GET', '/api/tiers-payant/medicaments?q=para', null, ['headers' => ['Accept: application/json']]);
    $r2 = $s['admin']->get('/api/tiers-payant/medicaments?q=para');
    ok($r['status'] === 401 && $r2['status'] === 401, 'without a provider session (signed out, staff only) → 401', why($r) . ' ' . why($r2));
    $r = $s['clinique']->get('/api/tiers-payant/medicaments?q=' . rawurlencode('fictif'));
    $codes = array_column($r['json']['data'] ?? [], 'code');
    ok($r['status'] === 200 && in_array('MED-00003', $codes, true) && in_array('MED-00001', $codes, true) && !in_array('TPM-OFF', $codes, true)
        && !in_array($medOther, array_column($r['json']['data'] ?? [], 'id'), true) && isset($r['json']['data'][0]['libelle'], $r['json']['data'][0]['prix']),
        'clinic: active medications of its organization (name, DCI, code), with the line text and the price', why($r) . ' ' . json_encode($codes));
    $r = $s['clinique']->get('/api/tiers-payant/medicaments?q=' . rawurlencode('amoxicilline'));
    ok(array_column($r['json']['data'] ?? [], 'id') === [$meds['amox']], 'search by DCI');
    $r = $s['clinique']->get('/api/tiers-payant/medicaments?q=p');
    ok($r['status'] === 200 && ($r['json']['data'] ?? null) === [], 'fewer than 2 characters: empty list');
    $r = $s['autreorg']->get('/api/tiers-payant/medicaments?q=amox');
    ok(array_column($r['json']['data'] ?? [], 'id') === [$medOther], 'provider of the other organization: its own catalogue only');
    $r = $s['pharmacie']->get('/api/tiers-payant/medicaments?q=para');
    $r2 = $s['labo']->get('/api/tiers-payant/medicaments?q=para');
    ok($r['status'] === 200 && $r2['status'] === 403, 'pharmacy: allowed; laboratory (neither prescriber nor pharmacy) → 403', why($r) . ' ' . why($r2));

    // ── 15. Prescription ─────────────────────────────────
    step('Ordonnances: prescription (who, checks, numero, validity, price snapshot), list, print, cancel');
    $tpOrd = function (Session $sess, array $body): array {
        $r = $sess->post('/api/tiers-payant/ordonnances', $body);
        return [$r, (int)($r['json']['id'] ?? 0)];
    };
    $ordRow = fn(int $id) => $pdo->query('SELECT * FROM ordonnances WHERE id = ' . $id)->fetch() ?: [];
    $ordLines = fn(int $id) => $pdo->query('SELECT * FROM ordonnance_lignes WHERE ordonnance_id = ' . $id . ' ORDER BY id')->fetchAll();
    $prixAmox = (int)$pdo->query("SELECT prix FROM medicaments WHERE id = {$meds['amox']}")->fetchColumn();
    $prixPara8 = (int)$pdo->query("SELECT prix FROM medicaments WHERE id = {$meds['para8']}")->fetchColumn();
    $o1Body = ['adherent_id' => $m1, 'prescripteur_nom' => 'Dr Test Fictif', 'observations' => 'Ne pas substituer (fictif)', 'lignes' => [
        ['medicament_id' => $meds['amox'], 'posologie' => '1 gélule matin et soir pendant 6 jours', 'quantite' => 2],
        ['medicament_id' => $meds['para8'], 'posologie' => 'Si douleur', 'quantite' => '1'],
        ['libelle' => '  Sirop  fictif   hors catalogue ', 'posologie' => '', 'quantite' => 1],
    ]];
    [$r, $o1] = $tpOrd($s['clinique'], $o1Body);
    $row = $ordRow($o1);
    $lines = $ordLines($o1);
    $expiry = date('Y-m-d', strtotime($today . ' +60 days'));
    ok($r['status'] === 201 && preg_match('/^ORD-[' . Ordonnances::NUMERO_ALPHABET . ']{6}$/', (string)($r['json']['numero'] ?? '')) && $row['numero'] === $r['json']['numero']
        && $row['statut'] === 'emise' && $row['date_prescription'] === $today && $row['date_expiration'] === $expiry && ($r['json']['date_expiration'] ?? '') === $expiry
        && (int)$row['prestataire_id'] === $fx['prestataires']['clinique'] && (int)$row['utilisateur_prestataire_id'] === $fx['portal']['clinique']
        && $row['prescripteur_nom'] === 'Dr Test Fictif' && (int)$row['org_id'] === $oa && ($r['json']['print_url'] ?? '') === "/api/tiers-payant/ordonnance-print/$o1",
        'clinic prescribes for a member: numero ORD-XXXXXX, valid 60 days (ORDONNANCE_VALIDITE_JOURS), prescriber and account stored', why($r) . ' ' . json_encode($row));
    ok(count($lines) === 3 && (int)$lines[0]['medicament_id'] === $meds['amox'] && $lines[0]['libelle'] === 'Amoxicilline fictive 500 mg, Gélule (Boîte de 12)'
        && (int)$lines[0]['prix_unitaire'] === $prixAmox && (int)$lines[0]['quantite_prescrite'] === 2 && (int)$lines[1]['quantite_prescrite'] === 1
        && $lines[2]['medicament_id'] === null && $lines[2]['libelle'] === 'Sirop fictif hors catalogue' && $lines[2]['prix_unitaire'] === null && $lines[2]['posologie'] === null,
        'lines: catalogue name and price snapshot, free text cleaned, no price outside the catalogue', json_encode($lines, JSON_UNESCAPED_UNICODE));
    $o1Numero = (string)$row['numero'];
    // Validity is a staff setting (page Ordonnances), per organization; it wins over ORDONNANCE_VALIDITE_JOURS.
    $r = $s['admin']->get('/api/ordonnances/reglages');
    ok($r['status'] === 200 && ($r['json']['validiteJours'] ?? 0) === 60 && array_key_exists('setting', $r['json'] ?? []) && $r['json']['setting'] === null && ($r['json']['max'] ?? 0) === Ordonnances::VALIDITE_JOURS_MAX,
        'GET /api/ordonnances/reglages: 60 days (environment), no staff value yet', why($r));
    $r = $s['admin']->post('/api/ordonnances/reglages', ['validiteJours' => 0]);
    $r2 = $s['admin']->post('/api/ordonnances/reglages', ['validiteJours' => 'abc']);
    ok($r['status'] === 422 && $r2['status'] === 422, 'validity 0 or not a number → 422', why($r) . ' ' . why($r2));
    $r = $s['admin']->post('/api/ordonnances/reglages', ['validiteJours' => 45]);
    [$r2, $o45] = $tpOrd($s['clinique'], ['adherent_id' => $m2, 'lignes' => [['libelle' => 'Collyre fictif', 'quantite' => 1]]]);
    $set = $s['admin']->get('/api/ordonnances/reglages')['json']['setting'] ?? [];
    ok($r['status'] === 200 && ($r['json']['validiteJours'] ?? 0) === 45 && $r2['status'] === 201 && $ordRow($o45)['date_expiration'] === date('Y-m-d', strtotime($today . ' +45 days'))
        && ($set['value'] ?? '') === '45' && !empty($set['updatedAt']) && $ordRow($o1)['date_expiration'] === $expiry,
        'staff set 45 days: the next ordonnance expires after 45 days (who and when kept); the ones already issued keep their date', why($r2));
    $pdo->prepare("DELETE FROM platform_settings WHERE org_id = ? AND setting_key = 'ordonnance_validite_jours'")->execute([$oa]);
    $pdo->prepare('DELETE FROM ordonnance_lignes WHERE ordonnance_id = ?')->execute([$o45]); // not part of the list checks below
    $pdo->prepare('DELETE FROM ordonnances WHERE id = ?')->execute([$o45]);
    $r = $s['clinique']->get('/api/ordonnances/reglages');
    ok($r['status'] === 401 || $r['status'] === 403, 'a provider cannot read or change the validity', why($r));
    [$r, $oHop] = $tpOrd($s['hopital'], ['adherent_id' => $m2, 'lignes' => [['medicament_id' => $meds['ibu'], 'quantite' => 1]]]);
    [$r2, $oDent] = $tpOrd($s['dentiste'], ['adherent_id' => $m2, 'lignes' => [['libelle' => 'Bain de bouche fictif', 'quantite' => 1]]]);
    ok($r['status'] === 201 && $r2['status'] === 201, 'hospital and dentist prescribe too', why($r) . ' ' . why($r2));
    [$r] = $tpOrd($s['pharmacie'], ['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]]);
    [$r2] = $tpOrd($s['labo'], ['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]]);
    ok($r['status'] === 403 && $r2['status'] === 403 && str_contains((string)($r['json']['error'] ?? ''), 'Clinique'), 'a pharmacy or a laboratory cannot prescribe (403)', why($r) . ' ' . why($r2));
    $pdo->prepare("UPDATE prestataires SET statut = 'suspendu' WHERE id = ?")->execute([$fx['prestataires']['clinique2']]);
    [$r] = $tpOrd($s['clinique2'], ['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]]);
    $pdo->prepare("UPDATE prestataires SET statut = 'agree' WHERE id = ?")->execute([$fx['prestataires']['clinique2']]);
    ok($r['status'] === 403 && str_contains((string)($r['json']['error'] ?? ''), 'agréé'), 'suspended clinic cannot prescribe (403)', why($r));
    $countOrd = fn() => (int)$pdo->query("SELECT COUNT(*) FROM ordonnances WHERE org_id IN ($oa, $ob)")->fetchColumn();
    $nOrd = $countOrd();
    foreach ([
        [['adherent_id' => $fx['adherents']['m5'], 'lignes' => [['libelle' => 'X', 'quantite' => 1]]], 404, 'member of another organization'],
        [['adherent_id' => $fx['adherents']['m3'], 'lignes' => [['libelle' => 'X', 'quantite' => 1]]], 404, 'inactive member'],
        [['adherent_id' => $m2, 'lignes' => []], 422, 'no line'],
        [['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 0]]], 422, 'quantity 0'],
        [['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 1000]]], 422, 'quantity 1000'],
        [['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 1.5]]], 422, 'decimal quantity'],
        [['adherent_id' => $m2, 'lignes' => [['medicament_id' => $medOther, 'quantite' => 1]]], 422, 'medication of another organization'],
        [['adherent_id' => $m2, 'lignes' => [['medicament_id' => $meds['off'], 'quantite' => 1]]], 422, 'deactivated medication'],
        [['adherent_id' => $m2, 'lignes' => [['medicament_id' => $meds['amox'], 'quantite' => 1], ['medicament_id' => $meds['amox'], 'quantite' => 2]]], 422, 'same medication twice'],
        [['adherent_id' => $m2, 'lignes' => [['libelle' => '   ', 'quantite' => 1]]], 422, 'empty free text'],
        [['adherent_id' => $m2, 'lignes' => array_fill(0, 31, ['libelle' => 'X', 'quantite' => 1])], 422, '31 lines'],
        [['adherent_id' => $m2, 'teleconsultation_id' => 999999999, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]], 422, 'unknown teleconsultation'],
    ] as [$body, $status, $what]) {
        [$r] = $tpOrd($s['clinique'], $body);
        ok($r['status'] === $status, "prescription refused: $what → $status", why($r));
    }
    $r = $s['clinique']->post('/api/tiers-payant/ordonnances', ['adherent_id' => $m2, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]], false);
    ok($r['status'] === 403 && $countOrd() === $nOrd, 'without the CSRF token → 403; nothing was created by the refused requests', why($r));

    $r = $s['clinique']->get('/api/tiers-payant/ordonnances');
    $mine = [];
    foreach ($r['json']['data'] ?? [] as $o) $mine[(int)$o['id']] = $o;
    ok($r['status'] === 200 && ($r['json']['vue'] ?? '') === 'prescripteur' && isset($mine[$o1]) && !isset($mine[$oHop]) && ($mine[$o1]['statut_label'] ?? '') === 'Émise'
        && ($mine[$o1]['annulable'] ?? false) === true && count($mine[$o1]['lignes'] ?? []) === 3 && !str_contains($r['body'], 'prix'),
        'prescriber list: its own ordonnances only, status, lines with what is left, no price', why($r));
    $r = $s['clinique']->get("/api/tiers-payant/ordonnances?adherent_id=$m2");
    ok($r['status'] === 200 && !in_array($o1, array_column($r['json']['data'] ?? [], 'id'), true), '?adherent_id filters the list');

    $r = $s['clinique']->page("/api/tiers-payant/ordonnance-print/$o1");
    ok($r['status'] === 200 && str_contains($r['body'], $o1Numero) && str_contains($r['body'], 'Dr Test Fictif') && str_contains($r['body'], 'Amoxicilline fictive 500 mg')
        && str_contains($r['body'], 'Sirop fictif hors catalogue') && str_contains($r['body'], Ordonnances::frDate($expiry)) && str_contains($r['body'], 'Ne pas substituer (fictif)')
        && !array_filter(amountSpellings($prixAmox), fn($a) => str_contains($r['body'], $a . ' F')), 'print: numero, doctor, lines, validity, observations; no price', 'HTTP ' . $r['status']);
    $codes = [];
    foreach (['clinique2' => 404, 'autreorg' => 404, 'pharmacie' => 404, 'admin' => 200] as $k => $expect) $codes[$k] = $s[$k]->page("/api/tiers-payant/ordonnance-print/$o1")['status'];
    $codes['anonyme'] = http('GET', "/api/tiers-payant/ordonnance-print/$o1")['status'];
    ok($codes === ['clinique2' => 404, 'autreorg' => 404, 'pharmacie' => 404, 'admin' => 200, 'anonyme' => 401],
        'print: another provider, another organization, a pharmacy that dispensed nothing → 404; staff 200; signed out 401', json_encode($codes));

    [$r, $o2] = $tpOrd($s['clinique'], ['adherent_id' => $m2, 'lignes' => [['medicament_id' => $meds['ibu'], 'quantite' => 3]]]);
    $o2Numero = (string)($r['json']['numero'] ?? '');
    $r = $s['clinique2']->post("/api/tiers-payant/ordonnances/$o2/annuler", ['motif' => 'x']);
    $r2 = $s['pharmacie']->post("/api/tiers-payant/ordonnances/$o2/annuler", ['motif' => 'x']);
    $r3 = $s['clinique']->post("/api/tiers-payant/ordonnances/$o2/annuler", ['motif' => 'x'], false);
    ok($r['status'] === 404 && $r2['status'] === 403 && $r3['status'] === 403 && $ordRow($o2)['statut'] === 'emise',
        'cancel: another clinic → 404, a pharmacy → 403, without CSRF → 403 (still "émise")', why($r) . ' ' . why($r2) . ' ' . why($r3));
    $r = $s['clinique']->post("/api/tiers-payant/ordonnances/$o2/annuler", ['motif' => 'Erreur de saisie (fictif)']);
    $row = $ordRow($o2);
    ok($r['status'] === 200 && $row['statut'] === 'annulee' && str_contains((string)$row['observations'], 'Annulée le ' . date('d/m/Y') . ' par Agent clinique (fictif) : Erreur de saisie (fictif)'),
        'the prescriber cancels an ordonnance nothing of which was dispensed (who, when, why noted)', why($r));
    $r = $s['clinique']->post("/api/tiers-payant/ordonnances/$o2/annuler", []);
    ok($r['status'] === 409, 'cancelling twice → 409', why($r));

    // ── 16. Pharmacy: lookup and dispensing ──────────────
    step('Pharmacy: lookup by numero, partial and full dispensing (one prise en charge each), prices, race, expired / cancelled');
    $lookupOrd = fn(Session $sess, string $numero) => $sess->get('/api/tiers-payant/ordonnances/lookup?numero=' . rawurlencode($numero));
    $short = substr($o1Numero, 4);
    $r = $lookupOrd($s['pharmacie'], strtolower(substr($short, 0, 3) . ' ' . substr($short, 3)));
    $view = $r['json'] ?? [];
    $vl = [];
    foreach ($view['lignes'] ?? [] as $l) $vl[(int)$l['medicament_id']] = $l;
    ok($r['status'] === 200 && ($view['id'] ?? 0) === $o1 && ($view['numero'] ?? '') === $o1Numero && ($view['adherent']['id'] ?? 0) === $m1
        && ($view['prescripteur']['medecin'] ?? '') === 'Dr Test Fictif' && count($view['lignes'] ?? []) === 3
        && ($vl[$meds['amox']]['reste'] ?? 0) === 2 && ($vl[$meds['amox']]['prix_reference'] ?? 0) === $prixAmox && ($vl[$meds['amox']]['prix_source'] ?? '') === 'catalogue'
        && array_key_exists('prix_reference', $vl[0] ?? []) && $vl[0]['prix_reference'] === null && ($vl[0]['prix_source'] ?? 'x') === 'x', 'pharmacy finds it from what was typed (lower case, space, no prefix): member, doctor, lines left, reference prices', why($r));
    $ids = [];
    foreach ($view['lignes'] ?? [] as $l) $ids[$l['medicament_id'] ? (int)$l['medicament_id'] : 'libre'] = (int)$l['id'];
    $codes = ['clinique' => $lookupOrd($s['clinique'], $o1Numero)['status'], 'labo' => $lookupOrd($s['labo'], $o1Numero)['status'],
        'pharmacieB' => $lookupOrd($s['pharmacieB'], $o1Numero)['status'], 'inconnu' => $lookupOrd($s['pharmacie'], 'ORD-ZZZZZZ')['status'],
        'invalide' => $lookupOrd($s['pharmacie'], 'ORD-12')['status'], 'vide' => $lookupOrd($s['pharmacie'], '')['status'],
        'annulee' => $lookupOrd($s['pharmacie'], $o2Numero)['status']];
    ok($codes === ['clinique' => 403, 'labo' => 403, 'pharmacieB' => 404, 'inconnu' => 404, 'invalide' => 404, 'vide' => 422, 'annulee' => 409],
        'lookup: non-pharmacies 403; a pharmacy of another organization gets the same 404 as an unknown numero; cancelled 409', json_encode($codes));
    $r = $lookupOrd($s['pharmacie'], $o2Numero);
    ok(str_contains((string)($r['json']['error'] ?? ''), 'annulée') && !isset($r['json']['lignes']), 'cancelled: the reason, no detail');
    $r = $s['pharmacie']->get('/api/tiers-payant/ordonnances/lookup?numero%5B%5D=x');
    $r2 = $s['admin']->get('/api/ordonnances?statut%5B%5D=x&date_debut%5B%5D=x');
    $r3 = $s['admin']->get('/api/medicaments?q%5B%5D=x&statut%5B%5D=x');
    ok($r['status'] === 422 && $r2['status'] === 200 && $r3['status'] === 200, 'array parameters instead of texts: refused or ignored (no PHP warning, see the server log check)',
        why($r) . ' ' . why($r2) . ' ' . why($r3));

    // Partial dispensing: 1 of 2 amoxicilline at the catalogue price, the free-text syrup at a price typed by the pharmacy.
    $countPec = fn() => (int)$pdo->query("SELECT COUNT(*) FROM prises_en_charge WHERE org_id = $oa")->fetchColumn();
    $countDeliv = fn(int $o) => (int)$pdo->query("SELECT COUNT(*) FROM ordonnance_delivrances WHERE ordonnance_id = $o")->fetchColumn();
    $deliver = fn(Session $sess, int $o, array $lignes) => $sess->post("/api/tiers-payant/ordonnances/$o/delivrer", ['lignes' => $lignes]);
    [$nPec, $nDeliv] = [$countPec(), $countDeliv($o1)];
    $r = $deliver($s['pharmacie'], $o1, [['ligne_id' => $ids[$meds['amox']], 'quantite' => 1], ['ligne_id' => $ids['libre'], 'quantite' => 1]]);
    ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), 'Prix unitaire requis') && $countPec() === $nPec && $countDeliv($o1) === $nDeliv,
        'a free-text line without a price → 422, nothing written', why($r));
    foreach ([[[['ligne_id' => $ids[$meds['amox']], 'quantite' => 1, 'prix_unitaire' => '12,5']], 422, 'decimal price'],
                 [[['ligne_id' => $ids[$meds['amox']], 'quantite' => 1, 'prix_unitaire' => 0]], 422, 'price 0'],
                 [[['ligne_id' => $ids[$meds['amox']], 'quantite' => 0]], 422, 'nothing to dispense'],
                 [[['ligne_id' => $ids[$meds['amox']], 'quantite' => -1]], 422, 'negative quantity'],
                 [[['ligne_id' => $ids[$meds['amox']], 'quantite' => 1], ['ligne_id' => $ids[$meds['amox']], 'quantite' => 1]], 422, 'same line twice'],
                 [[['ligne_id' => (int)$pdo->query("SELECT id FROM ordonnance_lignes WHERE ordonnance_id = $oHop")->fetchColumn(), 'quantite' => 1]], 422, 'line of another ordonnance'],
                 [[['ligne_id' => $ids[$meds['amox']], 'quantite' => 3]], 409, 'more than prescribed']] as [$lignes, $status, $what]) {
        $r = $deliver($s['pharmacie'], $o1, $lignes);
        ok($r['status'] === $status, "dispensing refused: $what → $status", why($r));
    }
    $r = $deliver($s['clinique'], $o1, [['ligne_id' => $ids[$meds['amox']], 'quantite' => 1]]);
    $r2 = $deliver($s['pharmacieB'], $o1, [['ligne_id' => $ids[$meds['amox']], 'quantite' => 1]]);
    $r3 = $s['pharmacie']->post("/api/tiers-payant/ordonnances/$o1/delivrer", ['lignes' => [['ligne_id' => $ids[$meds['amox']], 'quantite' => 1]]], false);
    ok($r['status'] === 403 && $r2['status'] === 404 && $r3['status'] === 403 && $countPec() === $nPec && $countDeliv($o1) === $nDeliv,
        'a clinic cannot dispense (403), a pharmacy of another organization gets 404, no CSRF 403; nothing written', why($r) . ' ' . why($r2) . ' ' . why($r3));

    $prixSirop = 2750;
    $montant1 = $prixAmox + $prixSirop;
    $preview = $lookup($s['pharmacie'], ['adherent_id' => $m1, 'type_acte' => 'pharmacie', 'date_soins' => $today, 'montant' => $montant1]);
    $r = $deliver($s['pharmacie'], $o1, [['ligne_id' => $ids[$meds['amox']], 'quantite' => 1, 'prix_unitaire' => ''], ['ligne_id' => $ids['libre'], 'quantite' => 1, 'prix_unitaire' => $prixSirop],
        ['ligne_id' => $ids[$meds['para8']], 'quantite' => 0]]);
    $pec1 = (int)($r['json']['pec']['id'] ?? 0);
    $pecRow = $storedPec($pec1);
    $lines = $ordLines($o1);
    $deliv = $pdo->query("SELECT * FROM ordonnance_delivrances WHERE ordonnance_id = $o1 ORDER BY id")->fetchAll();
    ok($r['status'] === 201 && $pecRow && $pecRow['type_acte'] === 'pharmacie' && $pecRow['statut'] === 'en_attente' && $pecRow['motif'] === "Ordonnance $o1Numero"
        && (int)$pecRow['ordonnance_id'] === $o1 && (int)$pecRow['prestataire_id'] === $fx['prestataires']['pharmacie'] && (int)$pecRow['adherent_id'] === $m1
        && (int)$pecRow['montant_total'] === $montant1 && $pecRow['date_soins'] === $today && ($r['json']['receipt_url'] ?? '') === "/api/tiers-payant/pec-receipt/$pec1",
        'partial dispensing: ONE prise en charge (pharmacie, en attente, motif "Ordonnance ORD-…", amount = Σ quantity × price, linked)', why($r) . ' ' . json_encode($r['json'] ?? null, JSON_UNESCAPED_UNICODE));
    ok($same($preview['json'] ?? [], $pecRow) && ($r['json']['pec']['part_ipm'] ?? null) === (int)$pecRow['part_ipm'],
        'its shares = the exact preview (GET /api/tiers-payant/lookup, type pharmacie)', json_encode([$preview['json']['part_ipm'] ?? null, $pecRow['part_ipm'] ?? null]));
    ok(str_contains((string)$pecRow['observations'], Ordonnances::FLAG_HORS_CATALOGUE) && str_contains((string)$pecRow['observations'], "Délivrance de l'ordonnance $o1Numero")
        && !str_contains((string)$pecRow['observations'], Ordonnances::FLAG_PRIX) && ($r['json']['signale'] ?? false) === true,
        'price typed for a line outside the catalogue: flagged for staff', (string)$pecRow['observations']);
    ok(count($deliv) === 2 && (int)$deliv[0]['pec_id'] === $pec1 && (int)$deliv[0]['pharmacie_id'] === $fx['prestataires']['pharmacie'] && (int)$deliv[0]['prix_unitaire'] === $prixAmox
        && (int)$deliv[1]['prix_unitaire'] === $prixSirop && (int)$deliv[0]['utilisateur_prestataire_id'] === $fx['portal']['pharmacie']
        && (int)$lines[0]['quantite_delivree'] === 1 && (int)$lines[1]['quantite_delivree'] === 0 && (int)$lines[2]['quantite_delivree'] === 1
        && $ordRow($o1)['statut'] === 'partiellement_delivree' && ($r['json']['ordonnance']['statut'] ?? '') === 'partiellement_delivree',
        'dispensing rows (pharmacy, account, price, prise en charge), quantities delivered, status "partiellement délivrée"');
    $r = $lookupOrd($s['pharmacie2'], $o1Numero);
    $left = [];
    foreach ($r['json']['lignes'] ?? [] as $l) $left[(int)$l['id']] = (int)$l['reste'];
    ok($r['status'] === 200 && $left === [$ids[$meds['amox']] => 1, $ids[$meds['para8']] => 1, $ids['libre'] => 0], 'another pharmacy sees what is left', why($r) . ' ' . json_encode($left));
    $r = $deliver($s['pharmacie2'], $o1, [['ligne_id' => $ids['libre'], 'quantite' => 1, 'prix_unitaire' => $prixSirop]]);
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'déjà entièrement délivré') && $countDeliv($o1) === 2,
        'a line already fully dispensed → 409', why($r));
    // Above the catalogue price: accepted, flagged.
    $r = $deliver($s['pharmacie2'], $o1, [['ligne_id' => $ids[$meds['amox']], 'quantite' => 1, 'prix_unitaire' => $prixAmox + 500]]);
    $pec2 = (int)($r['json']['pec']['id'] ?? 0);
    ok($r['status'] === 201 && str_contains((string)$storedPec($pec2)['observations'], Ordonnances::FLAG_PRIX . ' Prix supérieur au catalogue')
        && (int)$storedPec($pec2)['montant_total'] === $prixAmox + 500 && (int)$storedPec($pec2)['prestataire_id'] === $fx['prestataires']['pharmacie2']
        && ($r['json']['signale'] ?? false) === true && $ordRow($o1)['statut'] === 'partiellement_delivree',
        'second pharmacy: price above the catalogue accepted and flagged for staff; still partly dispensed', why($r));

    // The last box, by two pharmacies at the same moment: exactly one dispensing.
    $nPec = $countPec();
    $race = httpParallel([
        [$s['pharmacie'], 'POST', "/api/tiers-payant/ordonnances/$o1/delivrer", ['lignes' => [['ligne_id' => $ids[$meds['para8']], 'quantite' => 1]]]],
        [$s['pharmacie2'], 'POST', "/api/tiers-payant/ordonnances/$o1/delivrer", ['lignes' => [['ligne_id' => $ids[$meds['para8']], 'quantite' => 1]]]],
    ]);
    $statuses = [$race[0]['status'], $race[1]['status']];
    sort($statuses);
    $paraLine = $pdo->query('SELECT quantite_delivree FROM ordonnance_lignes WHERE id = ' . (int)$ids[$meds['para8']])->fetchColumn();
    ok($statuses === [201, 409] && (int)$paraLine === 1 && $countPec() === $nPec + 1 && $countDeliv($o1) === 4 && $ordRow($o1)['statut'] === 'delivree',
        'two pharmacies dispense the last box at the same time: one 201, one 409, delivered once, one prise en charge; status "délivrée"',
        json_encode($statuses) . " delivered=$paraLine");
    $winner = $race[0]['status'] === 201 ? $race[0] : $race[1];
    $pec3 = (int)($winner['json']['pec']['id'] ?? 0);
    ok((int)$storedPec($pec3)['montant_total'] === $prixPara8 && ($winner['json']['ordonnance']['statut'] ?? '') === 'delivree', 'the winner dispensed at the catalogue price');
    $r = $lookupOrd($s['pharmacie'], $o1Numero);
    $r2 = $deliver($s['pharmacie'], $o1, [['ligne_id' => $ids[$meds['para8']], 'quantite' => 1]]);
    $r3 = $s['clinique']->post("/api/tiers-payant/ordonnances/$o1/annuler", []);
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'entièrement délivrée') && $r2['status'] === 409 && $r3['status'] === 409,
        'fully dispensed: lookup 409, dispensing 409, the prescriber can no longer cancel it (409)', why($r) . ' ' . why($r2) . ' ' . why($r3));
    $r = $s['clinique']->get('/api/tiers-payant/ordonnances');
    $o = array_values(array_filter($r['json']['data'] ?? [], fn($x) => (int)$x['id'] === $o1))[0] ?? [];
    ok(($o['statut_label'] ?? '') === 'Délivrée' && ($o['annulable'] ?? true) === false, 'prescriber list: "Délivrée", no longer cancellable');

    // Partly dispensed ordonnances cannot be cancelled either.
    [$r, $o5] = $tpOrd($s['clinique'], ['adherent_id' => $m2, 'lignes' => [['medicament_id' => $meds['amox'], 'quantite' => 2]]]);
    $o5Line = (int)$pdo->query("SELECT id FROM ordonnance_lignes WHERE ordonnance_id = $o5")->fetchColumn();
    $r = $deliver($s['pharmacie'], $o5, [['ligne_id' => $o5Line, 'quantite' => 1]]);
    $r2 = $s['clinique']->post("/api/tiers-payant/ordonnances/$o5/annuler", []);
    ok($r['status'] === 201 && $r2['status'] === 409 && str_contains((string)($r2['json']['error'] ?? ''), 'déjà été délivrée') && $ordRow($o5)['statut'] === 'partiellement_delivree',
        'partly dispensed: the prescriber cannot cancel it (409)', why($r) . ' ' . why($r2));

    // Expired, member no longer active.
    [$r, $o3] = $tpOrd($s['clinique'], ['adherent_id' => $m2, 'lignes' => [['medicament_id' => $meds['ibu'], 'quantite' => 1]]]);
    $o3Numero = (string)($r['json']['numero'] ?? '');
    $o3Line = (int)$pdo->query("SELECT id FROM ordonnance_lignes WHERE ordonnance_id = $o3")->fetchColumn();
    $pdo->prepare('UPDATE ordonnances SET date_expiration = ? WHERE id = ?')->execute([date('Y-m-d', strtotime('-1 day')), $o3]);
    $r = $lookupOrd($s['pharmacie'], $o3Numero);
    $r2 = $deliver($s['pharmacie'], $o3, [['ligne_id' => $o3Line, 'quantite' => 1]]);
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'expirée le') && ($r['json']['statut'] ?? '') === 'expiree' && $r2['status'] === 409 && $countDeliv($o3) === 0,
        'expired: lookup and dispensing 409', why($r) . ' ' . why($r2));
    [$r, $o4] = $tpOrd($s['clinique'], ['adherent_id' => $m4, 'lignes' => [['medicament_id' => $meds['ibu'], 'quantite' => 1]]]);
    $o4Numero = (string)($r['json']['numero'] ?? '');
    $o4Line = (int)$pdo->query("SELECT id FROM ordonnance_lignes WHERE ordonnance_id = $o4")->fetchColumn();
    $pdo->prepare("UPDATE adherents SET statut = 'suspendu' WHERE id = ?")->execute([$m4]);
    $r = $lookupOrd($s['pharmacie'], $o4Numero);
    $r2 = $deliver($s['pharmacie'], $o4, [['ligne_id' => $o4Line, 'quantite' => 1]]);
    $pdo->prepare("UPDATE adherents SET statut = 'actif' WHERE id = ?")->execute([$m4]);
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), "n'est plus actif") && $r2['status'] === 409 && $countDeliv($o4) === 0,
        'member suspended after the prescription: lookup and dispensing 409', why($r) . ' ' . why($r2));
    $pdo->prepare("UPDATE prestataires SET statut = 'suspendu' WHERE id = ?")->execute([$fx['prestataires']['pharmacie2']]);
    $r = $lookupOrd($s['pharmacie2'], $o4Numero);
    $r2 = $deliver($s['pharmacie2'], $o4, [['ligne_id' => $o4Line, 'quantite' => 1]]);
    $pdo->prepare("UPDATE prestataires SET statut = 'agree' WHERE id = ?")->execute([$fx['prestataires']['pharmacie2']]);
    ok($r['status'] === 403 && $r2['status'] === 403 && $countDeliv($o4) === 0, 'suspended pharmacy: lookup and dispensing 403', why($r) . ' ' . why($r2));

    // Pharmacy views: its dispensings, print, receipt; the prescriber does not see the pharmacy's receipt.
    $r = $s['pharmacie']->get('/api/tiers-payant/ordonnances');
    $pecIds = array_column($r['json']['data'] ?? [], 'pec_id');
    $first = array_values(array_filter($r['json']['data'] ?? [], fn($x) => (int)$x['pec_id'] === $pec1))[0] ?? [];
    ok($r['status'] === 200 && ($r['json']['vue'] ?? '') === 'pharmacie' && in_array($pec1, $pecIds, true) && !in_array($pec2, $pecIds, true)
        && ($first['ordonnance']['numero'] ?? '') === $o1Numero && count($first['lignes'] ?? []) === 2 && ($first['montant_total'] ?? 0) === $montant1,
        "pharmacy list: its own dispensings (not the other pharmacy's), with the ordonnance and the lines", why($r));
    $r = $s['pharmacie']->page("/api/tiers-payant/ordonnance-print/$o1");
    ok($r['status'] === 200 && str_contains($r['body'], $o1Numero), 'a pharmacy that dispensed it may print the ordonnance');
    $r = $s['pharmacie']->page("/api/tiers-payant/pec-receipt/$pec1");
    $r2 = $s['clinique']->page("/api/tiers-payant/pec-receipt/$pec1");
    ok($r['status'] === 200 && str_contains($r['body'], 'Ordonnance : ' . $o1Numero) && $r2['status'] === 404, 'receipt of the dispensing: "Ordonnance : ORD-…" (the prescriber gets 404)');
    $r = $s['pharmacieB']->get('/api/tiers-payant/ordonnances');
    ok($r['status'] === 200 && ($r['json']['data'] ?? null) === [], 'pharmacy of the other organization: no dispensing listed');
    $r = $s['labo']->get('/api/tiers-payant/ordonnances');
    ok($r['status'] === 403, 'laboratory: no ordonnances (403)', why($r));

    // Guessing numeros: throttled per session.
    $codes = [];
    for ($i = 0; $i < Ordonnances::LOOKUP_MAX_ECHECS; $i++) $codes[] = $lookupOrd($s['pharmacieB'], 'ORD-ZZZZ' . Ordonnances::NUMERO_ALPHABET[$i])['status'];
    $r = $lookupOrd($s['pharmacieB'], 'ORD-ZZZZZZ');
    ok(count(array_filter($codes, fn($c) => $c === 404)) >= Ordonnances::LOOKUP_MAX_ECHECS - 2 && $r['status'] === 429,
        'after ' . Ordonnances::LOOKUP_MAX_ECHECS . ' unknown numeros the session gets 429 for a while', json_encode(array_count_values($codes)) . ' ' . why($r));

    // ── 17. Displays, member portal, back-office ────────
    step('Ordonnance numero on prise en charge displays; member portal "Mes ordonnances"; back-office /ordonnances');
    $r = $s['pharmacie']->get("/api/tiers-payant/couverture/$m1");
    $h = array_values(array_filter($r['json']['historique'] ?? [], fn($x) => (int)$x['id'] === $pec1))[0] ?? [];
    ok($r['status'] === 200 && ($h['ordonnance_numero'] ?? '') === $o1Numero, 'portal history of the pharmacy: ordonnance numero');
    $pdo->prepare("UPDATE prises_en_charge SET statut = 'approuvee' WHERE id = ?")->execute([$pec1]);
    $r = $s['pharmacie']->get('/api/tiers-payant/facturation');
    $found = [];
    foreach ($r['json']['entreprises'] ?? [] as $ent) foreach ($ent['pecs'] as $pec) if ((int)$pec['id'] === $pec1) $found = $pec;
    $r2 = $s['pharmacie']->page('/api/tiers-payant/facturation?format=print');
    ok(($found['ordonnance_numero'] ?? '') === $o1Numero && str_contains($r2['body'], 'Ordonnance ' . $o1Numero), 'billing (JSON and print): ordonnance numero');
    $r = $s['admin']->get('/api/pec?search=' . rawurlencode($o1Numero));
    $r2 = $s['admin']->get("/api/pec/$pec1");
    ok(count(array_intersect([$pec1, $pec2, $pec3], array_map('intval', array_column($r['json']['data'] ?? [], 'id')))) === 3
        && ($r2['json']['ordonnance_numero'] ?? '') === $o1Numero && (int)($r2['json']['ordonnance_id'] ?? 0) === $o1,
        'back-office prises en charge: search by ordonnance numero, detail carries it');
    $r = $s['admin']->page("/prises-en-charge/$pec1");
    ok($r['status'] === 200 && str_contains($r['body'], 'pec.ordonnance_numero') && str_contains($r['body'], "'/ordonnances?id='"), 'back-office detail page: "Ordonnance" row linking to /ordonnances');
    $r = $s['membre']->get('/api/portail-adherent/pec');
    $mp = array_values(array_filter($r['json']['data'] ?? [], fn($x) => (int)$x['id'] === $pec1))[0] ?? [];
    ok(($mp['ordonnance_numero'] ?? '') === $o1Numero && !array_key_exists('observations', $mp), 'member portal prises en charge: ordonnance numero (still no staff notes)');

    $r = $s['membre']->get('/api/portail-adherent/ordonnances');
    $mo = [];
    foreach ($r['json']['data'] ?? [] as $o) $mo[(int)$o['id']] = $o;
    $o1m = $mo[$o1] ?? [];
    ok($r['status'] === 200 && array_keys($mo) === [$o1] && ($o1m['statut_label'] ?? '') === 'Délivrée' && ($o1m['prescripteur_nom'] ?? '') === 'Dr Test Fictif'
        && count($o1m['lignes'] ?? []) === 3 && array_sum(array_column($o1m['lignes'] ?? [], 'reste')) === 0 && count($o1m['delivrances'] ?? []) === 3
        && !str_contains($r['body'], 'prix') && !str_contains($r['body'], 'utilisateur'),
        "member portal: its own ordonnances only (not other members'), status, lines and what is left, where dispensed, no prices", why($r) . ' ' . json_encode(array_keys($mo)));
    $r = http('GET', '/api/portail-adherent/ordonnances', null, ['headers' => ['Accept: application/json']]);
    ok($r['status'] === 401, 'member API without a session → 401', why($r));
    $r = $s['membre']->page('/portail-adherent');
    ok($r['status'] === 200 && str_contains($r['body'], 'data-pa-tab="ordonnances"') && str_contains($r['body'], "'/api/portail-adherent/ordonnances'"),
        'member portal page: "Mes ordonnances" tab');
    $memberPage = $r['body'];

    [$r, $oB] = $tpOrd($s['autreorg'], ['adherent_id' => $fx['adherents']['m5'], 'lignes' => [['medicament_id' => $medOther, 'quantite' => 1]]]);
    ok($r['status'] === 201, 'a clinic of the other organization prescribes with its own catalogue', why($r));
    $codes = ['none' => $s['none']->get('/api/ordonnances')['status'], 'pecOnly' => $s['pecOnly']->get('/api/ordonnances')['status'],
        'clinique' => $s['clinique']->get('/api/ordonnances')['status'], 'anonyme' => http('GET', '/api/ordonnances', null, ['headers' => ['Accept: application/json']])['status']];
    $page = $s['none']->page('/ordonnances');
    ok($codes === ['none' => 403, 'pecOnly' => 403, 'clinique' => 401, 'anonyme' => 401] && $page['status'] === 302 && ($page['headers']['location'] ?? '') === '/',
        'back-office ordonnances: permission "ordonnances" required (403 / redirect), provider and signed-out 401', json_encode($codes));
    $r = $s['admin']->get('/api/ordonnances?per_page=200');
    $bo = [];
    foreach ($r['json']['data'] ?? [] as $o) $bo[(int)$o['id']] = $o;
    $dbIds = array_map('intval', $pdo->query("SELECT id FROM ordonnances WHERE org_id = $oa ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $keys = array_keys($bo);
    sort($keys);
    ok($r['status'] === 200 && $keys === $dbIds && !isset($bo[$oB]) && ($r['json']['compteurs']['annulee'] ?? 0) === 1 && ($r['json']['compteurs']['expiree'] ?? 0) === 1
        && ($r['json']['compteurs']['delivree'] ?? 0) === 1 && ($bo[$o1]['quantite_delivree'] ?? 0) === 4 && ($bo[$o1]['nb_delivrances'] ?? 0) === 3
        && in_array($fx['prestataires']['hopital'], array_column($r['json']['prestataires'] ?? [], 'id'), true),
        'list: every ordonnance of the organization (not the other one\'s), counts per status, quantities, prescribers for the filter', why($r));
    $filter = function (array $q) use ($s): array {
        $r = $s['admin']->get('/api/ordonnances?' . http_build_query($q + ['per_page' => 200]));
        $ids = array_map('intval', array_column($r['json']['data'] ?? [], 'id'));
        sort($ids);
        return $ids;
    };
    $short3 = strtolower(substr($o3Numero, 4));
    ok($filter(['q' => $short3]) === [$o3] && $filter(['q' => 'TP-1-' . $stamp]) === [$o1] && $filter(['statut' => 'annulee']) === [$o2]
        && $filter(['statut' => 'expiree']) === [$o3] && !in_array($o3, $filter(['statut' => 'emise']), true) && $filter(['prestataire_id' => $fx['prestataires']['hopital']]) === [$oHop]
        && $filter(['q' => 'Dr Test Fictif']) === [$o1] && count($filter(['date_debut' => $today, 'date_fin' => $today])) === count($dbIds)
        && $filter(['date_fin' => date('Y-m-d', strtotime('-1 day'))]) === [],
        'filters: numero typed loosely, matricule, status (expired computed), prescriber, doctor, dates');
    $r = $s['admin']->get('/api/ordonnances?statut=perdue');
    $r2 = $s['admin']->get('/api/ordonnances?date_debut=16/11/2026');
    ok($r['status'] === 422 && $r2['status'] === 422, 'unknown status / bad date → 422');
    $r = $s['admin']->get("/api/ordonnances/$o1");
    $d = $r['json'] ?? [];
    $pecLinks = array_values(array_unique(array_map(fn($x) => (int)($x['pec']['id'] ?? 0), $d['delivrances'] ?? [])));
    sort($pecLinks);
    $expectLinks = [$pec1, $pec2, $pec3];
    sort($expectLinks);
    ok($r['status'] === 200 && ($d['numero'] ?? '') === $o1Numero && count($d['lignes'] ?? []) === 3 && ($d['lignes'][0]['medicament_code'] ?? '') === 'tpm-amox'
        && ($d['lignes'][0]['prix_unitaire'] ?? 0) === $prixAmox && count($d['delivrances'] ?? []) === 4 && $pecLinks === $expectLinks
        && ($d['adherent']['id'] ?? 0) === $m1 && ($d['prestataire']['type_label'] ?? '') === 'Clinique' && ($d['utilisateur'] ?? '') === 'Agent clinique (fictif)',
        'detail: lines (code, price snapshot), the 4 dispensing rows with their prises en charge, member, prescriber, account', why($r));
    $r = $s['admin']->get("/api/ordonnances/$oB");
    ok($r['status'] === 404, 'detail of another organization\'s ordonnance → 404');
    $r = $s['admin']->page('/ordonnances');
    ok($r['status'] === 200 && str_contains($r['body'], 'ordonnancesPage()') && str_contains($r['body'], "'/prises-en-charge/'"), 'administrator: /ordonnances renders (list, detail with links to the prises en charge)');
    $ordPage = $r['body'];

    // Portal pages: the tab for prescribers and pharmacies only.
    $r = $s['clinique']->page('/tiers-payant');
    $clinicPage = $r['body'];
    $r2 = $s['pharmacie']->page('/tiers-payant');
    $pharmaPage = $r2['body'];
    $r3 = $s['labo']->page('/tiers-payant');
    ok($r['status'] === 200 && str_contains($clinicPage, 'data-tp-tab="ordonnances"') && str_contains($clinicPage, 'data-tp="ordonnance-form"')
        && str_contains($clinicPage, 'data-tp="rediger-ordonnance"') && !str_contains($clinicPage, 'data-tp="delivrer"') && str_contains($clinicPage, '"role":"prescripteur"')
        && $r2['status'] === 200 && str_contains($pharmaPage, 'data-tp="delivrer"') && !str_contains($pharmaPage, 'data-tp="ordonnance-form"') && str_contains($pharmaPage, '"role":"pharmacie"')
        && $r3['status'] === 200 && !str_contains($r3['body'], 'data-tp-tab="ordonnances"') && str_contains($r3['body'], 'data-tp-tab="factures"'),
        'portal: "Ordonnances" tab with the prescription form for clinics, the dispensing form for pharmacies, none for a laboratory');
    if ($node !== '') {
        $bad = [];
        foreach (['pharmacy portal' => $pharmaPage, 'clinic portal' => $clinicPage, '/medicaments' => $medPage, '/ordonnances' => $ordPage, 'member portal' => $memberPage] as $what => $html) {
            preg_match_all('#<script>(.*?)</script>#s', $html, $scripts);
            foreach ($scripts[1] as $i => $js) {
                file_put_contents("$scratch/b2-script-$i.js", $js);
                $out = [];
                exec(escapeshellarg($node) . ' --check ' . escapeshellarg("$scratch/b2-script-$i.js") . ' 2>&1', $out, $code);
                if ($code !== 0) $bad[] = "$what script $i: " . implode(' ', array_slice($out, 0, 4));
            }
        }
        ok(!$bad, 'inline scripts of the B2 pages parse (node --check)', implode(' | ', $bad));
    }

    // ── 18. Teleconsultations: rules ─────────────────────
    step('Téléconsultations: rules (numero, token, window, actions, signalling payloads, external link, ICE servers)');
    $nowTs = time();
    $isNull = fn(mixed $a, string $k) => is_array($a) && array_key_exists($k, $a) && $a[$k] === null;
    $tAt = fn(int $offsetMin, string $statut = 'planifiee', int $duree = 30, array $extra = []) => $extra + ['id' => 1, 'numero' => 'TLC-ABCDEF', 'statut' => $statut,
        'date_rdv' => date('Y-m-d H:i:s', $nowTs + $offsetMin * 60), 'duree_minutes' => $duree, 'pec_id' => null, 'started_at' => null, 'ended_at' => null, 'medecin_nom' => null];
    ok((bool)preg_match('/^TLC-[' . Teleconsultations::NUMERO_ALPHABET . ']{6}$/', Teleconsultations::newNumero()) && (bool)preg_match('/^[a-f0-9]{64}$/', Teleconsultations::newToken())
        && (bool)preg_match('/^[a-f0-9]{32}$/', Teleconsultations::newRoomId()) && Teleconsultations::newToken() !== Teleconsultations::newToken()
        && Teleconsultations::PROVIDER_TYPES === ['clinique', 'hopital'] && TELECONSULTATION_PROVIDER_TYPES === Teleconsultations::PROVIDER_TYPES,
        'numero TLC-XXXXXX (unambiguous alphabet), join token 64 hex, room 32 hex; providers: clinique, hopital (TELECONSULTATION_PROVIDER_TYPES)');
    $phases = [
        'in 31 min' => [Teleconsultations::phase($tAt(31), $nowTs), 'avant'], 'in 29 min' => [Teleconsultations::phase($tAt(29), $nowTs), 'ouvert'],
        '149 min ago' => [Teleconsultations::phase($tAt(-149), $nowTs), 'ouvert'], '151 min ago' => [Teleconsultations::phase($tAt(-151), $nowTs), 'ferme'],
        '60 min, 60 ago' => [Teleconsultations::phase($tAt(-179, 'en_cours', 60), $nowTs), 'ouvert'],
        'ended' => [Teleconsultations::phase($tAt(0, 'terminee'), $nowTs), 'ferme'], 'cancelled' => [Teleconsultations::phase($tAt(10, 'annulee'), $nowTs), 'ferme'],
        'absent' => [Teleconsultations::phase($tAt(0, 'absent'), $nowTs), 'ferme'],
        'shown expired' => [Teleconsultations::statutAffiche($tAt(-151), $nowTs), 'expiree'], 'shown ended' => [Teleconsultations::statutAffiche($tAt(-500, 'terminee'), $nowTs), 'terminee'],
    ];
    $wrong = array_keys(array_filter($phases, fn($p) => $p[0] !== $p[1]));
    ok(!$wrong, 'window: opens ' . Teleconsultations::OUVERTURE_AVANT_MIN . ' min before, closes at the planned end + ' . Teleconsultations::FERMETURE_APRES_MIN . ' min or when ended / cancelled / absent; "expirée" computed', implode(', ', $wrong));
    $p10 = Teleconsultations::peut($tAt(10), true, $nowTs);
    $pPast = Teleconsultations::peut($tAt(-5), true, $nowTs);
    $p40 = Teleconsultations::peut($tAt(40), true, $nowTs);
    $pEnd = Teleconsultations::peut($tAt(-20, 'terminee'), true, $nowTs);
    ok($p10['demarrer'] && $p10['annuler'] && $p10['terminer'] && !$p10['absent'] && !$p10['prise_en_charge'] && $pPast['absent']
        && !$p40['demarrer'] && !$p40['terminer'] && $p40['annuler'] && $pEnd['prise_en_charge'] && $pEnd['compte_rendu'] && !$pEnd['annuler'] && !$pEnd['demarrer']
        && !Teleconsultations::peut($tAt(-20, 'terminee', 30, ['pec_id' => 5]), true, $nowTs)['prise_en_charge']
        && !Teleconsultations::peut($tAt(10), false, $nowTs)['demarrer'] && !Teleconsultations::peut($tAt(-20, 'terminee'), false, $nowTs)['prise_en_charge']
        && !Teleconsultations::peut($tAt(0, 'en_cours'), true, $nowTs)['annuler'],
        'actions: start in the window (agréé), absent once the time has passed, cancel while planned, billing once ended (agréé, once)');
    ok(Teleconsultations::dateSoins($tAt(0, 'terminee', 30, ['started_at' => '2026-01-05 10:00:00', 'ended_at' => '2026-01-05 10:20:00'])) === '2026-01-05'
        && Teleconsultations::dateSoins($tAt(600, 'terminee')) === date('Y-m-d'), 'date of care: the day it started, never after today');
    $payloadCase = function (string $side, mixed $kind, mixed $payload): int|array {
        try {
            return Teleconsultations::cleanPayload($side, $kind, $payload);
        } catch (TeleconsultationError $e) {
            return $e->getCode();
        }
    };
    $sidA = 'sidfictif0001';
    $codes = [
        'member offer' => $payloadCase('adherent', 'offer', ['sid' => $sidA, 'to' => $sidA, 'sdp' => ['type' => 'offer', 'sdp' => 'v=0']]),
        'provider answer' => $payloadCase('prestataire', 'answer', ['sid' => $sidA, 'to' => $sidA, 'sdp' => ['type' => 'answer', 'sdp' => 'v=0']]),
        'unknown kind' => $payloadCase('adherent', 'ping', ['sid' => $sidA]), 'no sid' => $payloadCase('adherent', 'hello', []),
        'short sid' => $payloadCase('adherent', 'hello', ['sid' => 'abc']), 'list payload' => $payloadCase('adherent', 'hello', [1, 2]),
        'empty chat' => $payloadCase('adherent', 'chat', ['sid' => $sidA, 'text' => '  ']), 'long chat' => $payloadCase('adherent', 'chat', ['sid' => $sidA, 'text' => str_repeat('é', 2001)]),
        'sdp type' => $payloadCase('prestataire', 'offer', ['sid' => $sidA, 'to' => $sidA, 'sdp' => ['type' => 'answer', 'sdp' => 'v=0']]),
        'sdp too long' => $payloadCase('prestataire', 'offer', ['sid' => $sidA, 'to' => $sidA, 'sdp' => ['type' => 'offer', 'sdp' => str_repeat('a', Teleconsultations::SDP_MAX + 1)]]),
        'bad oid' => $payloadCase('prestataire', 'offer', ['sid' => $sidA, 'to' => $sidA, 'oid' => 'x', 'sdp' => ['type' => 'offer', 'sdp' => 'v=0']]),
        'no recipient' => $payloadCase('adherent', 'candidate', ['sid' => $sidA, 'candidates' => [['candidate' => 'candidate:1']]]),
        '51 candidates' => $payloadCase('adherent', 'candidate', ['sid' => $sidA, 'to' => $sidA, 'candidates' => array_fill(0, 51, ['candidate' => 'candidate:1'])]),
    ];
    ok($codes === ['member offer' => 403, 'provider answer' => 403, 'unknown kind' => 422, 'no sid' => 422, 'short sid' => 422, 'list payload' => 422, 'empty chat' => 422,
        'long chat' => 422, 'sdp type' => 422, 'sdp too long' => 422, 'bad oid' => 422, 'no recipient' => 422, '51 candidates' => 422],
        'signalling payloads: strict roles (the member never offers, the provider never answers), sid, chat 1..' . Teleconsultations::CHAT_MAX . ' characters, SDP, candidates', json_encode($codes));
    $chat = $payloadCase('adherent', 'chat', ['sid' => $sidA, 'text' => " Bonjour\r\nDocteur ", 'evil' => '<script>', 'to' => 'x']);
    $offer = $payloadCase('prestataire', 'offer', ['sid' => $sidA, 'to' => 'sidfictif0002', 'oid' => 3, 'sdp' => ['type' => 'offer', 'sdp' => 'v=0', 'x' => 1], 'y' => 2]);
    $cand = $payloadCase('adherent', 'candidate', ['sid' => $sidA, 'to' => 'sidfictif0002', 'candidates' => [['candidate' => 'candidate:1 1 udp 1 10.0.0.1 9 typ host', 'sdpMid' => '0', 'sdpMLineIndex' => 'x', 'foo' => 1]]]);
    ok($chat === ['sid' => $sidA, 'text' => "Bonjour\nDocteur"] && $offer === ['sid' => $sidA, 'to' => 'sidfictif0002', 'oid' => 3, 'sdp' => ['type' => 'offer', 'sdp' => 'v=0']]
        && $cand === ['sid' => $sidA, 'to' => 'sidfictif0002', 'candidates' => [['candidate' => 'candidate:1 1 udp 1 10.0.0.1 9 typ host', 'sdpMid' => '0', 'sdpMLineIndex' => null, 'usernameFragment' => null]]],
        'messages are rebuilt from their known fields only (nothing else is stored)', json_encode([$chat, $offer, $cand]));
    ok(Teleconsultations::cleanLien('https://meet.example.test/salle-fictive') === 'https://meet.example.test/salle-fictive' && Teleconsultations::cleanLien('http://meet.example.test/x') === null
        && Teleconsultations::cleanLien('javascript:alert(1)') === null && Teleconsultations::cleanLien('https://meet.example.test/a b') === null
        && Teleconsultations::cleanLien('https://meet.example.test/"><x') === null && Teleconsultations::cleanLien('https://' . str_repeat('a', 500) . '.test') === null,
        'external link: https:// addresses only');
    $saved = [];
    foreach (['TELECONSULT_STUN_URLS', 'TELECONSULT_TURN_URL', 'TELECONSULT_TURN_USER', 'TELECONSULT_TURN_PASS'] as $k) { $saved[$k] = getenv($k); putenv($k); }
    $ice = [];
    $ice['default'] = Teleconsultations::iceServers();
    putenv('TELECONSULT_STUN_URLS=none');
    $ice['none'] = Teleconsultations::iceServers();
    putenv('TELECONSULT_STUN_URLS=stun:a.example.test:3478, http://x.example.test stuns:b.example.test');
    putenv('TELECONSULT_TURN_URL=turn:turn.example.test:3478?transport=udp,ftp://x.example.test');
    putenv('TELECONSULT_TURN_USER=utilisateur-fictif');
    putenv('TELECONSULT_TURN_PASS=secret-fictif');
    $ice['custom'] = Teleconsultations::iceServers();
    foreach ($saved as $k => $v) putenv($v === false ? $k : "$k=$v");
    ok($ice['default'] === [['urls' => ['stun:stun.l.google.com:19302']]] && $ice['none'] === []
        && $ice['custom'] === [['urls' => ['stun:a.example.test:3478', 'stuns:b.example.test']],
            ['urls' => ['turn:turn.example.test:3478?transport=udp'], 'username' => 'utilisateur-fictif', 'credential' => 'secret-fictif']],
        'ICE servers from the environment: default STUN, "none", custom STUN, TURN with its credentials; other addresses ignored', json_encode($ice));

    // ── 19. Scheduling, provider list ────────────────────
    step('Téléconsultations: scheduling (who, checks, numero, token), provider list and scoping');
    $tlcRow = fn(int $id) => $pdo->query('SELECT * FROM teleconsultations WHERE id = ' . $id)->fetch() ?: [];
    $tlcPost = function (Session $sess, array $body): array {
        $r = $sess->post('/api/tiers-payant/teleconsultations', $body);
        return [$r, (int)($r['json']['id'] ?? 0)];
    };
    $tlcAct = fn(Session $sess, int $id, string $action, array $extra = []) => $sess->post("/api/tiers-payant/teleconsultations/$id", ['action' => $action] + $extra);
    $at = fn(int $offsetMin) => date('Y-m-d H:i', time() + $offsetMin * 60);
    $setRdv = fn(int $id, int $offsetMin) => $pdo->prepare('UPDATE teleconsultations SET date_rdv = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', time() + $offsetMin * 60), $id]);
    $countTlc = fn() => (int)$pdo->query("SELECT COUNT(*) FROM teleconsultations WHERE org_id IN ($oa, $ob)")->fetchColumn();
    $tlcList = function (Session $sess, string $q = '') {
        $r = $sess->get('/api/tiers-payant/teleconsultations' . $q);
        $rows = [];
        foreach ($r['json']['data'] ?? [] as $t) $rows[(int)$t['id']] = $t;
        return [$r, $rows];
    };
    $rdv1 = $at(120);
    [$r, $t1] = $tlcPost($s['clinique'], ['adherent_id' => $m1, 'date_rdv' => $rdv1, 'duree_minutes' => 30, 'motif' => 'Suivi fictif confidentiel', 'medecin_nom' => 'Dr Visio Fictif']);
    $row = $tlcRow($t1);
    ok($r['status'] === 201 && preg_match('/^TLC-[' . Teleconsultations::NUMERO_ALPHABET . ']{6}$/', (string)($row['numero'] ?? '')) && ($r['json']['numero'] ?? '') === $row['numero']
        && $row['statut'] === 'planifiee' && preg_match('/^[a-f0-9]{64}$/', (string)$row['join_token']) && preg_match('/^[a-f0-9]{32}$/', (string)$row['room_id'])
        && (int)$row['prestataire_id'] === $fx['prestataires']['clinique'] && (int)$row['utilisateur_prestataire_id'] === $fx['portal']['clinique']
        && (int)$row['adherent_id'] === $m1 && (int)$row['org_id'] === $oa && $row['date_rdv'] === "$rdv1:00" && (int)$row['duree_minutes'] === 30
        && $row['motif'] === 'Suivi fictif confidentiel' && $row['medecin_nom'] === 'Dr Visio Fictif' && $row['lien_externe'] === null && $row['started_at'] === null,
        'clinic schedules for a member: numero TLC-XXXXXX, join token, room, statut "planifiée", provider and account stored', why($r) . ' ' . json_encode($row));
    $t1Token = (string)$row['join_token'];
    $t1Numero = (string)$row['numero'];
    $t1Room = (string)$row['room_id'];
    ok(($r['json']['teleconsultation']['lien_patient'] ?? '') === "/visio/$t1Token" && !str_contains($r['body'], $t1Room)
        && ($r['json']['teleconsultation']['peut']['demarrer'] ?? true) === false && ($r['json']['teleconsultation']['phase'] ?? '') === 'avant',
        'the provider gets the patient link (/visio/<token>), never the room; not startable before the window');
    [$r, $tHop] = $tlcPost($s['hopital'], ['adherent_id' => $m2, 'date_rdv' => $at(0), 'duree_minutes' => '45', 'lien_externe' => ' https://meet.example.test/salle-fictive ']);
    ok($r['status'] === 201 && $tlcRow($tHop)['lien_externe'] === 'https://meet.example.test/salle-fictive' && (int)$tlcRow($tHop)['duree_minutes'] === 45,
        'a hospital schedules too, with an external meeting link (https)', why($r));
    $codes = [];
    foreach (['dentiste', 'pharmacie', 'labo'] as $k) {
        [$r] = $tlcPost($s[$k], ['adherent_id' => $m2, 'date_rdv' => $at(60)]);
        $codes[$k] = $r['status'] . (str_contains((string)($r['json']['error'] ?? ''), 'Clinique, Hôpital') ? '' : ' (message)');
    }
    $pdo->prepare("UPDATE prestataires SET statut = 'suspendu' WHERE id = ?")->execute([$fx['prestataires']['clinique2']]);
    [$r] = $tlcPost($s['clinique2'], ['adherent_id' => $m2, 'date_rdv' => $at(60)]);
    $pdo->prepare("UPDATE prestataires SET statut = 'agree' WHERE id = ?")->execute([$fx['prestataires']['clinique2']]);
    $codes['suspendu'] = $r['status'] . (str_contains((string)($r['json']['error'] ?? ''), 'agréé') ? '' : ' (message)');
    ok($codes === ['dentiste' => '403', 'pharmacie' => '403', 'labo' => '403', 'suspendu' => '403'],
        'a dentist, a pharmacy, a laboratory (not clinics or hospitals) and a suspended clinic cannot schedule (403)', json_encode($codes));
    $nTlc = $countTlc();
    foreach ([
        [['adherent_id' => $fx['adherents']['m5'], 'date_rdv' => $at(60)], 404, 'member of another organization'],
        [['adherent_id' => $fx['adherents']['m3'], 'date_rdv' => $at(60)], 404, 'inactive member'],
        [['date_rdv' => $at(60)], 422, 'no member'],
        [['adherent_id' => $m2], 422, 'no date'],
        [['adherent_id' => $m2, 'date_rdv' => '2026-02-30 10:00'], 422, 'impossible date'],
        [['adherent_id' => $m2, 'date_rdv' => '16/11/2026 10:00'], 422, 'French date format'],
        [['adherent_id' => $m2, 'date_rdv' => ['2026-12-01 10:00']], 422, 'date as a list'],
        [['adherent_id' => $m2, 'date_rdv' => $at(-60)], 422, 'one hour ago'],
        [['adherent_id' => $m2, 'date_rdv' => $at(400 * 1440)], 422, 'in 400 days'],
        [['adherent_id' => $m2, 'date_rdv' => $at(60), 'duree_minutes' => 3], 422, 'duration 3 min'],
        [['adherent_id' => $m2, 'date_rdv' => $at(60), 'duree_minutes' => 241], 422, 'duration 241 min'],
        [['adherent_id' => $m2, 'date_rdv' => $at(60), 'duree_minutes' => '1.5'], 422, 'decimal duration'],
        [['adherent_id' => $m2, 'date_rdv' => $at(60), 'lien_externe' => 'http://meet.example.test/x'], 422, 'external link in http'],
        [['adherent_id' => $m2, 'date_rdv' => $at(60), 'lien_externe' => 'javascript:alert(1)'], 422, 'javascript: link'],
        [['adherent_id' => $m2, 'date_rdv' => $at(60), 'motif' => str_repeat('x', 501)], 422, 'motif of 501 characters'],
    ] as [$body, $status, $what]) {
        [$r] = $tlcPost($s['clinique'], $body);
        ok($r['status'] === $status, "scheduling refused: $what → $status", why($r));
    }
    $r = $s['clinique']->post('/api/tiers-payant/teleconsultations', ['adherent_id' => $m2, 'date_rdv' => $at(60)], false);
    ok($r['status'] === 403 && $countTlc() === $nTlc, 'without the CSRF token → 403; nothing was created by the refused requests', why($r));

    [$r, $rows] = $tlcList($s['clinique']);
    $mine = $rows[$t1] ?? [];
    ok($r['status'] === 200 && isset($rows[$t1]) && !isset($rows[$tHop]) && ($mine['lien_patient'] ?? '') === "/visio/$t1Token" && ($mine['adherent']['id'] ?? 0) === $m1
        && ($mine['statut_label'] ?? '') === 'Planifiée' && ($mine['motif'] ?? '') === 'Suivi fictif confidentiel' && isset($mine['peut']['annuler'])
        && !str_contains($r['body'], $t1Room) && !str_contains($r['body'], '"room_id"') && !str_contains($r['body'], '"join_token"'),
        "provider list: its own teleconsultations (not the hospital's), member, patient link, actions; never the room", why($r));
    $codes = ['clinique2' => isset($tlcList($s['clinique2'])[1][$t1]) ? 'vu' : 'non', 'autreorg' => isset($tlcList($s['autreorg'])[1][$t1]) ? 'vu' : 'non',
        'pharmacie' => $s['pharmacie']->get('/api/tiers-payant/teleconsultations')['status'], 'dentiste' => $s['dentiste']->get('/api/tiers-payant/teleconsultations')['status'],
        'anonyme' => http('GET', '/api/tiers-payant/teleconsultations', null, ['headers' => ['Accept: application/json']])['status'],
        'staff' => $s['admin']->get('/api/tiers-payant/teleconsultations')['status'], 'filtre m2' => isset($tlcList($s['clinique'], "?adherent_id=$m2")[1][$t1]) ? 'vu' : 'non'];
    ok($codes === ['clinique2' => 'non', 'autreorg' => 'non', 'pharmacie' => 403, 'dentiste' => 403, 'anonyme' => 401, 'staff' => 401, 'filtre m2' => 'non'],
        'another clinic of the organization and a clinic of the other one do not see it; pharmacy / dentist 403; signed out and staff 401; ?adherent_id filters', json_encode($codes));
    [$r, $tB] = $tlcPost($s['autreorg'], ['adherent_id' => $fx['adherents']['m5'], 'date_rdv' => $at(0)]);
    ok($r['status'] === 201, 'a clinic of the other organization schedules with its own member', why($r));
    $tBToken = (string)$tlcRow($tB)['join_token'];

    // ── 20. Public link page ─────────────────────────────
    step('Téléconsultations: public link /visio/<token> (window, no medical data, headers, brand), public API');
    $visio = fn(string $token, string $method = 'GET') => http($method, "/visio/$token");
    $pub = fn(string $token, string $action, string $q = '') => http('GET', "/api/visio/$token/$action" . ($q !== '' ? "?$q" : ''), null, ['headers' => ['Accept: application/json']]);
    $pubPost = fn(string $token, array $body, array $headers = []) => http('POST', "/api/visio/$token/signal", $body, ['headers' => array_merge(['Accept: application/json'], $headers)]);
    $noMedical = fn(string $body) => !str_contains($body, 'Suivi fictif confidentiel') && !str_contains($body, 'TESTTP') && !str_contains($body, 'Membre1')
        && !str_contains($body, 'TP-1-' . $stamp) && !str_contains($body, 'Dr Visio Fictif') && !str_contains($body, $t1Room);
    $r = $visio($t1Token);
    $opening = Teleconsultations::frDateTime(strtotime("$rdv1:00") - Teleconsultations::OUVERTURE_AVANT_MIN * 60);
    ok($r['status'] === 200 && str_contains($r['body'], 'Vous pourrez la rejoindre à partir du') && str_contains($r['body'], $opening)
        && str_contains($r['body'], 'Test TP clinique A') && str_contains($r['body'], substr($rdv1, 11, 5)) && !str_contains($r['body'], 'data-tlc-public')
        && preg_match('/<meta http-equiv="refresh" content="(\d+)">/', $r['body'], $mm) && (int)$mm[1] <= 300 && $noMedical($r['body']),
        'before the window: provider, date, time and opening time only (no member name, motif or doctor), reloads itself, no call screen', 'HTTP ' . $r['status']);
    $h = $r['headers'];
    ok(($h['cache-control'] ?? '') === 'no-store' && ($h['referrer-policy'] ?? '') === 'no-referrer' && str_contains($h['x-robots-tag'] ?? '', 'noindex')
        && str_contains($h['content-security-policy'] ?? '', "script-src 'self'") && str_contains($h['content-security-policy'] ?? '', "frame-ancestors 'none'")
        && str_contains($h['permissions-policy'] ?? '', 'camera=(self)'), 'headers: no-store, no-referrer (the token is in the address), noindex, CSP without inline script, camera for this site only');
    $r = $pubPost($t1Token, ['kind' => 'chat', 'payload' => ['sid' => 'sidpublic0001', 'text' => 'Trop tôt']]);
    $r2 = $pub($t1Token, 'signal', 'init=1');
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), "n'est pas encore ouverte") && $r2['status'] === 200 && ($r2['json']['etat']['phase'] ?? '') === 'avant'
        && !isset($r2['json']['ice_servers']) && ($r2['json']['messages'] ?? null) === [], 'before the window: messages refused (409), reading gives the state only', why($r) . ' ' . why($r2));
    $setRdv($t1, 0);
    $r = $visio($t1Token);
    $cfg = preg_match('/data-config="([^"]+)"/', $r['body'], $mm) ? json_decode(html_entity_decode($mm[1], ENT_QUOTES), true) : null;
    preg_match_all('#<script([^>]*)>#', $r['body'], $tags);
    ok($r['status'] === 200 && str_contains($r['body'], 'data-tlc-join') && str_contains($r['body'], 'data-tlc-public') && ($cfg['signalUrl'] ?? '') === "/api/visio/$t1Token/signal"
        && ($cfg['role'] ?? '') === 'adherent' && str_contains((string)($cfg['peerLabel'] ?? ''), 'Test TP clinique A') && $isNull($cfg, 'lienExterne')
        && $tags[1] && !array_filter($tags[1], fn($a) => !str_contains($a, 'src="/js/teleconsultation.js')) && $noMedical($r['body']),
        'in the window: "Rejoindre" and the call screen of /js/teleconsultation.js (no inline script); still no medical data', 'HTTP ' . $r['status'] . ' ' . json_encode($cfg));
    $r = $pub($t1Token, 'etat');
    ok($r['status'] === 200 && ($r['json']['etat']['phase'] ?? '') === 'ouvert' && ($r['json']['etat']['statut'] ?? '') === 'planifiee'
        && str_contains((string)($r['json']['prestataire_nom'] ?? ''), 'Test TP clinique A') && $noMedical($r['body']), 'public state API: phase, status, provider only', why($r));
    $unknown = bin2hex(random_bytes(32));
    $codes = ['page inconnue' => $visio($unknown)['status'], 'api inconnue' => $pub($unknown, 'etat')['status'], 'majuscules' => $visio(strtoupper($t1Token))['status'],
        'POST page' => $visio($t1Token, 'POST')['status'], 'POST etat' => http('POST', "/api/visio/$t1Token/etat", [], ['headers' => ['Accept: application/json']])['status'],
        'PUT signal' => http('PUT', "/api/visio/$t1Token/signal", [], ['headers' => ['Accept: application/json']])['status']];
    ok($codes === ['page inconnue' => 404, 'api inconnue' => 404, 'majuscules' => 404, 'POST page' => 405, 'POST etat' => 405, 'PUT signal' => 405],
        'unknown or malformed token → 404 ("Lien invalide"); other methods → 405', json_encode($codes));
    $r = http('GET', '/js/teleconsultation.js');
    ok($r['status'] === 200 && str_contains($r['body'], 'window.TeleconsultCall') && str_contains($r['body'], 'RTCPeerConnection'), 'the shared call script is served from public/js/teleconsultation.js');
    // Expired window and Assur Plus brand on separate teleconsultations.
    [$r, $t8] = $tlcPost($s['clinique'], ['adherent_id' => $m2, 'date_rdv' => $at(0)]);
    $t8Token = (string)$tlcRow($t8)['join_token'];
    $setRdv($t8, -(30 + Teleconsultations::FERMETURE_APRES_MIN + 2));
    $r = $visio($t8Token);
    $r2 = $pubPost($t8Token, ['kind' => 'hello', 'payload' => ['sid' => 'sidpublic0008']]);
    $r3 = $pub($t8Token, 'etat');
    ok($r['status'] === 410 && str_contains($r['body'], 'Lien expiré') && !str_contains($r['body'], 'data-tlc-public') && $r2['status'] === 409
        && ($r3['json']['etat']['statut_affiche'] ?? '') === 'expiree', 'after the planned end + ' . Teleconsultations::FERMETURE_APRES_MIN . ' min: "Lien expiré" (410), messages refused', why($r2));
    $apPort = $port + 4;
    $apLog = "$scratch/assurplus-tlc.log";
    $ap = startServer($apPort, ["$repo/legacy/assurplus/index.php"], $apLog, ['APP_URL' => "http://127.0.0.1:$apPort", 'PHP_CLI_SERVER_WORKERS' => '2']);
    $savedBase = $base;
    try {
        $base = "http://127.0.0.1:$apPort";
        $apUp = false;
        for ($i = 0; $i < 50 && !$apUp && is_resource($ap); $i++) {
            usleep(100000);
            $apUp = http('GET', '/api/tiers-payant/teleconsultations', null, ['headers' => ['Accept: application/json']])['status'] === 401;
        }
        $r = $visio($t1Token);
        $r2 = http('GET', '/js/teleconsultation.js');
        ok($apUp && $r['status'] === 200 && str_contains($r['body'], 'Assur Plus') && str_contains($r['body'], '/images/assurplus/icon.svg') && str_contains($r['body'], '--primary:#00C896')
            && !str_contains($r['body'], "I'KARANG") && $r2['status'] === 200 && str_contains($r2['headers']['content-type'] ?? '', 'javascript') && str_contains($r2['body'], 'TeleconsultCall'),
            'Assur Plus address: the same link shows the Assur Plus name, logo and colours; its entry point serves the call script', 'HTTP ' . $r['status'] . ' / ' . $r2['status']);
    } finally {
        $base = $savedBase;
        stopServer($ap);
    }
    $r = $visio($t1Token);
    ok(str_contains($r['body'], "I'KARANG") && !str_contains($r['body'], 'Assur Plus'), "I'KARANGE address: its own name");

    // ── 21. Signalling ───────────────────────────────────
    step('Téléconsultations: signalling (who reads and writes what, kinds, size, rate, CSRF, origin, end and purge)');
    $sig = fn(int $id) => "/api/tiers-payant/teleconsultations/$id/signal";
    $msig = fn(int $id) => "/api/portail-adherent/teleconsultations/$id/signal";
    $sidP = 'sidprovider' . substr($stamp, -6);
    $sidM = 'sidmember00' . substr($stamp, -6);
    $sidT = 'sidtoken000' . substr($stamp, -6);
    $sigRows = fn(int $id, string $where = '1') => $pdo->query("SELECT id, sender, kind, payload FROM teleconsultation_signaux WHERE teleconsultation_id = $id AND $where ORDER BY id")->fetchAll();
    $r = $tlcAct($s['clinique'], $t1, 'demarrer');
    $row = $tlcRow($t1);
    ok($r['status'] === 200 && $row['statut'] === 'en_cours' && $row['started_at'] !== null && ($r['json']['teleconsultation']['statut'] ?? '') === 'en_cours',
        '"Démarrer" in the window: statut "en cours", start time stored', why($r));
    $r = $s['clinique']->get($sig($t1) . '?init=1');
    $ice = $r['json']['ice_servers'] ?? null;
    ok($r['status'] === 200 && ($r['json']['etat']['phase'] ?? '') === 'ouvert' && ($r['json']['chat'] ?? null) === [] && is_int($r['json']['last_id'] ?? null)
        && $ice === [['urls' => ['stun:stun.l.google.com:19302']], ['urls' => ['turn:turn.example.test:3478?transport=udp'], 'username' => 'utilisateur-fictif', 'credential' => 'secret-fictif']]
        && ($r['json']['rate']['max'] ?? 0) === Teleconsultations::RATE_MAX && $r['headers']['cache-control'] === 'no-store',
        'provider init: state, empty chat, last_id, ICE servers of the server environment (STUN + fictional TURN)', why($r) . ' ' . json_encode($ice));
    $codes = ['clinique2' => $s['clinique2']->get($sig($t1) . '?init=1')['status'], 'autreorg' => $s['autreorg']->get($sig($t1) . '?init=1')['status'],
        'hôpital' => $s['hopital']->get($sig($t1) . '?init=1')['status'], 'pharmacie' => $s['pharmacie']->get($sig($t1) . '?init=1')['status'],
        'staff' => $s['admin']->get($sig($t1) . '?init=1')['status'], 'anonyme' => http('GET', $sig($t1) . '?init=1', null, ['headers' => ['Accept: application/json']])['status'],
        'membre (son autre)' => $s['membre']->get($msig($tHop) . '?init=1')['status'], 'membre anonyme' => http('GET', $msig($t1) . '?init=1', null, ['headers' => ['Accept: application/json']])['status'],
        'jeton (autre org)' => $pub($tBToken, 'signal', 'init=1')['status'], 'autre org via id' => $s['clinique']->get($sig($tB) . '?init=1')['status']];
    ok($codes === ['clinique2' => 404, 'autreorg' => 404, 'hôpital' => 404, 'pharmacie' => 403, 'staff' => 401, 'anonyme' => 401, 'membre (son autre)' => 404, 'membre anonyme' => 401,
        'jeton (autre org)' => 200, 'autre org via id' => 404],
        "signalling: only the teleconsultation's provider, its member (portal) or its token; another provider, organization or member 404", json_encode($codes));
    $post = fn(Session $sess, string $url, string $kind, array $payload, bool $csrf = true) => $sess->post($url, ['kind' => $kind, 'payload' => $payload], $csrf);
    $r1 = $post($s['clinique'], $sig($t1), 'hello', ['sid' => $sidP]);
    $r2 = $post($s['clinique'], $sig($t1), 'offer', ['sid' => $sidP, 'to' => $sidM, 'oid' => 1, 'sdp' => ['type' => 'offer', 'sdp' => "v=0\r\no=- fictif"]]);
    $r3 = $post($s['membre'], $msig($t1), 'hello', ['sid' => $sidM]);
    $r4 = $post($s['membre'], $msig($t1), 'answer', ['sid' => $sidM, 'to' => $sidP, 'oid' => 1, 'sdp' => ['type' => 'answer', 'sdp' => "v=0\r\no=- fictif"]]);
    $r5 = $post($s['membre'], $msig($t1), 'candidate', ['sid' => $sidM, 'to' => $sidP, 'candidates' => [['candidate' => 'candidate:1 1 udp 2122260223 192.0.2.10 54400 typ host', 'sdpMid' => '0', 'sdpMLineIndex' => 0]]]);
    $r6 = $post($s['membre'], $msig($t1), 'chat', ['sid' => $sidM, 'text' => 'Bonjour docteur (fictif)']);
    $r7 = $pubPost($t1Token, ['kind' => 'chat', 'payload' => ['sid' => $sidT, 'text' => 'Message par le lien (fictif)']]);
    $r8 = $post($s['clinique'], $sig($t1), 'chat', ['sid' => $sidP, 'text' => 'Bonjour, je vous entends (fictif)']);
    ok([$r1['status'], $r2['status'], $r3['status'], $r4['status'], $r5['status'], $r6['status'], $r7['status'], $r8['status']] === [201, 201, 201, 201, 201, 201, 201, 201]
        && is_int($r1['json']['id'] ?? null), 'hello, offer (provider), hello, answer, candidates, chat (member portal), chat (public link), chat (provider) → 201',
        implode(' ', array_map('why', [$r1, $r2, $r3, $r4, $r5, $r6, $r7, $r8])));
    $r = $s['membre']->get($msig($t1) . '?after=0');
    $kinds = array_map(fn($m) => $m['sender'] . ':' . $m['kind'], $r['json']['messages'] ?? []);
    ok($r['status'] === 200 && $kinds === ['prestataire:hello', 'prestataire:offer', 'prestataire:chat'] && ($r['json']['messages'][1]['payload']['to'] ?? '') === $sidM
        && ($r['json']['messages'][1]['payload']['oid'] ?? 0) === 1 && ($r['json']['last_id'] ?? 0) === (int)$r8['json']['id'] && is_numeric($r['json']['messages'][0]['age'] ?? null),
        "the member reads the provider's messages only (in order), never its own", json_encode($kinds));
    $r = $s['clinique']->get($sig($t1) . '?after=' . (int)$r1['json']['id']);
    $kinds = array_map(fn($m) => $m['sender'] . ':' . $m['kind'], $r['json']['messages'] ?? []);
    ok($kinds === ['adherent:hello', 'adherent:answer', 'adherent:candidate', 'adherent:chat', 'adherent:chat'] && ($r['json']['messages'][2]['payload']['candidates'][0]['sdpMLineIndex'] ?? null) === 0,
        "the provider reads the member's messages (portal and link alike) after the given id, never its own", json_encode($kinds));
    $r = $pub($t1Token, 'signal', 'init=1');
    $chat = array_map(fn($m) => ($m['mine'] ? 'moi' : 'autre') . ':' . $m['payload']['text'], $r['json']['chat'] ?? []);
    ok($r['status'] === 200 && $chat === ['moi:Bonjour docteur (fictif)', 'moi:Message par le lien (fictif)', 'autre:Bonjour, je vous entends (fictif)']
        && ($r['json']['last_id'] ?? 0) === (int)$r8['json']['id'] && ($r['json']['messages'] ?? null) === [] && !empty($r['json']['ice_servers']),
        'init (public link): chat history of both sides with "mine", last_id (older signalling is not replayed), ICE servers', json_encode($chat));
    $r = $s['clinique']->get($sig($t1) . '?after=x');
    $r2 = $s['clinique']->get($sig($t1) . '?after%5B%5D=1');
    ok($r['status'] === 422 && $r2['status'] === 422, 'after: a number only (422 otherwise)');
    $before = count($sigRows($t1));
    $codes = [
        'membre offer' => $post($s['membre'], $msig($t1), 'offer', ['sid' => $sidM, 'to' => $sidP, 'sdp' => ['type' => 'offer', 'sdp' => 'v=0']])['status'],
        'lien offer' => $pubPost($t1Token, ['kind' => 'offer', 'payload' => ['sid' => $sidT, 'to' => $sidP, 'sdp' => ['type' => 'offer', 'sdp' => 'v=0']]])['status'],
        'prestataire answer' => $post($s['clinique'], $sig($t1), 'answer', ['sid' => $sidP, 'to' => $sidM, 'sdp' => ['type' => 'answer', 'sdp' => 'v=0']])['status'],
        'sans sid' => $post($s['clinique'], $sig($t1), 'hello', [])['status'],
        'genre inconnu' => $post($s['clinique'], $sig($t1), 'video', ['sid' => $sidP])['status'],
        'chat vide' => $post($s['membre'], $msig($t1), 'chat', ['sid' => $sidM, 'text' => ''])['status'],
        'chat 2001' => $post($s['membre'], $msig($t1), 'chat', ['sid' => $sidM, 'text' => str_repeat('a', 2001)])['status'],
        'corps invalide' => http('POST', $sig($t1), null, ['jar' => $s['clinique']->jar, 'csrf' => $s['clinique']->csrf, 'headers' => ['Accept: application/json', 'Content-Type: application/json']])['status'],
        'trop gros' => $post($s['clinique'], $sig($t1), 'offer', ['sid' => $sidP, 'to' => $sidM, 'sdp' => ['type' => 'offer', 'sdp' => str_repeat('a', 70000)]])['status'],
        'payload > 64 Ko' => $post($s['membre'], $msig($t1), 'candidate', ['sid' => $sidM, 'to' => $sidP, 'candidates' => array_fill(0, 50, ['candidate' => 'candidate:' . str_repeat('9', 1340)])])['status'],
        'sans CSRF (prestataire)' => $post($s['clinique'], $sig($t1), 'chat', ['sid' => $sidP, 'text' => 'x'], false)['status'],
        'sans CSRF (membre)' => $post($s['membre'], $msig($t1), 'chat', ['sid' => $sidM, 'text' => 'x'], false)['status'],
        'autre origine (lien)' => $pubPost($t1Token, ['kind' => 'chat', 'payload' => ['sid' => $sidT, 'text' => 'x']], ['Origin: https://site-malveillant.example.test'])['status'],
    ];
    ok($codes === ['membre offer' => 403, 'lien offer' => 403, 'prestataire answer' => 403, 'sans sid' => 422, 'genre inconnu' => 422, 'chat vide' => 422, 'chat 2001' => 422,
        'corps invalide' => 422, 'trop gros' => 413, 'payload > 64 Ko' => 413, 'sans CSRF (prestataire)' => 403, 'sans CSRF (membre)' => 403, 'autre origine (lien)' => 403]
        && count($sigRows($t1)) === $before,
        'refused: offers from the member, answers from the provider, malformed messages, more than 64 KB (413), no CSRF (portals), another origin (link); nothing stored', json_encode($codes));
    $r = $pubPost($t1Token, ['kind' => 'chat', 'payload' => ['sid' => $sidT, 'text' => 'Avec origine (fictif)', 'evil' => '<img src=x>']], ['Origin: ' . $base]);
    $stored = json_decode((string)($pdo->query('SELECT payload FROM teleconsultation_signaux WHERE id = ' . (int)($r['json']['id'] ?? 0))->fetchColumn() ?: 'null'), true);
    ok($r['status'] === 201 && $stored === ['sid' => $sidT, 'text' => 'Avec origine (fictif)'], 'same-origin request accepted; unknown fields are not stored', json_encode($stored));
    // Rate limit and auto-start on a teleconsultation of its own (m2, now).
    [$r, $t4] = $tlcPost($s['clinique'], ['adherent_id' => $m2, 'date_rdv' => $at(0)]);
    $t4Token = (string)$tlcRow($t4)['join_token'];
    $codes = [];
    for ($i = 1; $i <= Teleconsultations::RATE_MAX; $i++) $codes[] = $post($s['clinique'], $sig($t4), 'chat', ['sid' => $sidP, 'text' => "Message $i (fictif)"])['status'];
    $r = $post($s['clinique'], $sig($t4), 'chat', ['sid' => $sidP, 'text' => 'Un de trop']);
    $r2 = $pubPost($t4Token, ['kind' => 'hello', 'payload' => ['sid' => $sidT]]);
    $row = $tlcRow($t4);
    ok(array_unique($codes) === [201] && $r['status'] === 429 && ($r['headers']['retry-after'] ?? '') === '2' && $r2['status'] === 201
        && $row['statut'] === 'en_cours' && $row['started_at'] !== null,
        Teleconsultations::RATE_MAX . ' posts in ' . Teleconsultations::RATE_FENETRE . ' s per side, then 429 (Retry-After); the other side is not limited; a provider message starts a planned teleconsultation',
        json_encode(array_count_values($codes)) . ' ' . why($r) . ' ' . why($r2));
    // Old signalling is pruned on the next post (chat kept); the chat of a teleconsultation is capped.
    $pdo->prepare("INSERT INTO teleconsultation_signaux (teleconsultation_id, sender, kind, payload, created_at) VALUES
        (?, 'prestataire', 'candidate', '{}', CURRENT_TIMESTAMP(3) - INTERVAL 10 MINUTE), (?, 'prestataire', 'chat', '{\"sid\":\"sidold0000001\",\"text\":\"Ancien (fictif)\"}', CURRENT_TIMESTAMP(3) - INTERVAL 10 MINUTE)")
        ->execute([$t4, $t4]);
    $oldIds = array_map('intval', $pdo->query("SELECT id FROM teleconsultation_signaux WHERE teleconsultation_id = $t4 AND created_at < CURRENT_TIMESTAMP(3) - INTERVAL 5 MINUTE ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $r = $pubPost($t4Token, ['kind' => 'chat', 'payload' => ['sid' => $sidT, 'text' => 'Toujours là (fictif)']]);
    $left = array_map('intval', $pdo->query("SELECT id FROM teleconsultation_signaux WHERE teleconsultation_id = $t4 AND created_at < CURRENT_TIMESTAMP(3) - INTERVAL 5 MINUTE ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    ok($r['status'] === 201 && count($oldIds) === 2 && $left === [$oldIds[1]] && $pdo->query("SELECT kind FROM teleconsultation_signaux WHERE id = {$oldIds[1]}")->fetchColumn() === 'chat',
        'signalling older than ' . Teleconsultations::SIGNAL_TTL . ' s is pruned on the next post; the chat is kept', why($r));
    $nChat = (int)$pdo->query("SELECT COUNT(*) FROM teleconsultation_signaux WHERE teleconsultation_id = $t4 AND kind = 'chat'")->fetchColumn();
    $fill = $pdo->prepare("INSERT INTO teleconsultation_signaux (teleconsultation_id, sender, kind, payload, created_at)
        VALUES (?, 'adherent', 'chat', '{\"sid\":\"sidfill000001\",\"text\":\"x\"}', CURRENT_TIMESTAMP(3) - INTERVAL 1 MINUTE)");
    for ($i = $nChat; $i < Teleconsultations::CHAT_MAX_MESSAGES; $i++) $fill->execute([$t4]);
    $r = $pubPost($t4Token, ['kind' => 'chat', 'payload' => ['sid' => $sidT, 'text' => 'Un message de trop']]);
    $r2 = $pubPost($t4Token, ['kind' => 'hello', 'payload' => ['sid' => $sidT]]);
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'pleine') && ($r['json']['etat']['phase'] ?? '') === 'ouvert' && $r2['status'] === 201,
        'the chat of a teleconsultation is capped at ' . Teleconsultations::CHAT_MAX_MESSAGES . ' messages (409, the call itself goes on)', why($r) . ' ' . why($r2));
    $pdo->exec("DELETE FROM teleconsultation_signaux WHERE teleconsultation_id = $t4 AND kind = 'chat' AND payload LIKE '%sidfill000001%'");
    $r = $s['clinique']->get($sig($t4) . '?after=0');
    $r2 = $s['membre']->get($msig($t1) . '?after=0');
    $t4Ids = array_column($r['json']['messages'] ?? [], 'id');
    $t1Ids = array_map('intval', array_column($sigRows($t1), 'id'));
    ok(count($t4Ids) === 3 && !array_intersect($t4Ids, $t1Ids) && !array_intersect(array_column($r2['json']['messages'] ?? [], 'id'), array_map('intval', array_column($sigRows($t4), 'id'))),
        "each teleconsultation's messages stay in it");
    $r = $tlcAct($s['clinique'], $t1, 'annuler');
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'a commencé'), 'a teleconsultation in progress cannot be cancelled (409)', why($r));
    $chatBefore = count($sigRows($t1, "kind = 'chat'"));
    $r = $tlcAct($s['clinique'], $t1, 'terminer', ['compte_rendu' => "Examen fictif.\r\nConduite à tenir fictive."]);
    $row = $tlcRow($t1);
    ok($r['status'] === 200 && $row['statut'] === 'terminee' && $row['ended_at'] !== null && $row['compte_rendu'] === "Examen fictif.\nConduite à tenir fictive."
        && ($r['json']['teleconsultation']['peut']['prise_en_charge'] ?? false) === true && $isNull($r['json']['teleconsultation'] ?? null, 'lien_patient'),
        'end: statut "terminée", end time and compte rendu stored; the patient link is no longer given; billing possible', why($r));
    ok(count($sigRows($t1, "kind <> 'chat'")) === 0 && count($sigRows($t1, "kind = 'chat'")) === $chatBefore && $chatBefore === 4,
        'at the end, offers / answers / candidates / hello are purged; the chat is kept', "chat=$chatBefore");
    $codes = ['membre' => $post($s['membre'], $msig($t1), 'chat', ['sid' => $sidM, 'text' => 'Encore là ?'])['status'],
        'lien' => $pubPost($t1Token, ['kind' => 'hello', 'payload' => ['sid' => $sidT]])['status'],
        'prestataire' => $post($s['clinique'], $sig($t1), 'hello', ['sid' => $sidP])['status']];
    $r = $s['membre']->get($msig($t1) . '?init=1');
    $r2 = $visio($t1Token);
    ok($codes === ['membre' => 409, 'lien' => 409, 'prestataire' => 409] && ($r['json']['etat']['phase'] ?? '') === 'ferme' && ($r['json']['messages'] ?? null) === []
        && !isset($r['json']['chat']) && $r2['status'] === 410 && str_contains($r2['body'], 'Lien expiré'),
        'after the end: every message refused (409), reading gives the state only, the link says "Lien expiré"', json_encode($codes));
    $r = $tlcAct($s['clinique'], $t1, 'terminer');
    ok($r['status'] === 409, 'ending twice → 409', why($r));

    // ── 22. Actions, prise en charge once, ordonnance ────
    step('Téléconsultations: compte rendu, prise en charge once (shares = preview, race), ordonnance, cancel, absent, suspended provider');
    $r = $s['admin']->post('/api/actes', ['code' => 'TPT-01', 'libelle' => 'Téléconsultation (fictif)', 'type_acte' => 'consultation', 'montant' => '9000']);
    $r2 = $s['admin']->post('/api/actes', ['code' => 'TPT-02', 'libelle' => 'Analyse (fictif, téléconsultation)', 'type_acte' => 'analyse', 'montant' => '1000']);
    $acteConsult = $pdo->query("SELECT id, code, libelle, montant FROM actes_medicaux WHERE org_id = $oa AND code = 'TPT-01'")->fetch();
    $acteAnalyse = (int)($r2['json']['id'] ?? 0);
    ok($r['status'] === 201 && $r2['status'] === 201 && $acteConsult && $acteAnalyse > 0, 'fictional acts for the teleconsultation (consultation, analyse)', why($r) . ' ' . why($r2));
    $r = $tlcAct($s['clinique'], $t1, 'compte_rendu', ['compte_rendu' => 'Compte rendu complété (fictif).']);
    $r2 = $tlcAct($s['clinique'], $t1, 'compte_rendu', ['compte_rendu' => str_repeat('x', Teleconsultations::MAX_COMPTE_RENDU + 1)]);
    $r3 = $tlcAct($s['clinique2'], $t1, 'compte_rendu', ['compte_rendu' => 'Intrus']);
    $r4 = $tlcAct($s['clinique'], $t1, 'inconnue');
    ok($r['status'] === 200 && $tlcRow($t1)['compte_rendu'] === 'Compte rendu complété (fictif).' && $r2['status'] === 422 && $r3['status'] === 404 && $r4['status'] === 422,
        'compte rendu: editable after the end by its provider (another clinic 404), at most ' . Teleconsultations::MAX_COMPTE_RENDU . ' characters; unknown action 422', why($r) . ' ' . why($r2) . ' ' . why($r3));
    $nPecAll = (int)$pdo->query("SELECT COUNT(*) FROM prises_en_charge WHERE org_id = $oa")->fetchColumn();
    $codes = [
        'en cours' => $tlcAct($s['clinique'], $t4, 'prise_en_charge', ['montant_total' => 10000])['status'],
        'montant 0' => $tlcAct($s['clinique'], $t1, 'prise_en_charge', ['montant_total' => 0])['status'],
        'montant décimal' => $tlcAct($s['clinique'], $t1, 'prise_en_charge', ['montant_total' => '12,5'])['status'],
        'acte analyse' => $tlcAct($s['clinique'], $t1, 'prise_en_charge', ['montant_total' => 5000, 'acte_id' => $acteAnalyse])['status'],
        'autre clinique' => $tlcAct($s['clinique2'], $t1, 'prise_en_charge', ['montant_total' => 5000])['status'],
        'pharmacie' => $tlcAct($s['pharmacie'], $t1, 'prise_en_charge', ['montant_total' => 5000])['status'],
        'sans CSRF' => $s['clinique']->post("/api/tiers-payant/teleconsultations/$t1", ['action' => 'prise_en_charge', 'montant_total' => 5000], false)['status'],
    ];
    ok($codes === ['en cours' => 409, 'montant 0' => 422, 'montant décimal' => 422, 'acte analyse' => 422, 'autre clinique' => 404, 'pharmacie' => 403, 'sans CSRF' => 403]
        && (int)$pdo->query("SELECT COUNT(*) FROM prises_en_charge WHERE org_id = $oa")->fetchColumn() === $nPecAll,
        'prise en charge refused: not ended (409), amount, act of another type of care (422), another provider (404), pharmacy (403), no CSRF; nothing created', json_encode($codes));
    $dateSoins1 = Teleconsultations::dateSoins($tlcRow($t1));
    $preview = $lookup($s['clinique'], ['adherent_id' => $m1, 'type_acte' => 'consultation', 'date_soins' => $dateSoins1, 'montant' => (int)$acteConsult['montant'],
        'acte_id' => (int)$acteConsult['id'], 'motif' => "Téléconsultation $t1Numero"]);
    $r = $tlcAct($s['clinique'], $t1, 'prise_en_charge', ['acte_id' => (int)$acteConsult['id'], 'montant_total' => (int)$acteConsult['montant']]);
    $tlcPec1 = (int)($r['json']['pec']['id'] ?? 0);
    $pecRow = $storedPec($tlcPec1);
    ok($r['status'] === 201 && $pecRow && $pecRow['type_acte'] === 'consultation' && $pecRow['statut'] === 'en_attente' && (int)$pecRow['teleconsultation_id'] === $t1
        && (int)$pecRow['adherent_id'] === $m1 && (int)$pecRow['prestataire_id'] === $fx['prestataires']['clinique'] && (int)$pecRow['acte_id'] === (int)$acteConsult['id']
        && $pecRow['acte_code'] === $acteConsult['code'] && $pecRow['motif'] === "Téléconsultation $t1Numero" && $pecRow['date_soins'] === $dateSoins1
        && (int)$pecRow['montant_total'] === (int)$acteConsult['montant'] && str_contains((string)$pecRow['observations'], Teleconsultations::FLAG_TELECONSULTATION . " Créée depuis la téléconsultation $t1Numero")
        && (int)$tlcRow($t1)['pec_id'] === $tlcPec1 && ($r['json']['receipt_url'] ?? '') === "/api/tiers-payant/pec-receipt/$tlcPec1"
        && ($r['json']['teleconsultation']['pec']['id'] ?? 0) === $tlcPec1 && ($r['json']['teleconsultation']['peut']['prise_en_charge'] ?? true) === false,
        'prise en charge: type consultation, act snapshot, en attente, motif "Téléconsultation TLC-…", flagged for staff, linked both ways (teleconsultation_id, pec_id)',
        why($r) . ' ' . json_encode($pecRow, JSON_UNESCAPED_UNICODE));
    ok($same($preview['json'] ?? [], $pecRow) && ($r['json']['pec']['part_ipm'] ?? null) === (int)$pecRow['part_ipm'],
        'its shares = the exact preview (GET /api/tiers-payant/lookup, type consultation, date of the teleconsultation)', json_encode([$preview['json']['part_ipm'] ?? null, $pecRow['part_ipm'] ?? null]));
    $r = $tlcAct($s['clinique'], $t1, 'prise_en_charge', ['montant_total' => 5000]);
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), $pecRow['numero'])
        && (int)$pdo->query("SELECT COUNT(*) FROM prises_en_charge WHERE teleconsultation_id = $t1")->fetchColumn() === 1, 'a second prise en charge → 409 (names the first one)', why($r));
    // Two accounts of the clinic click at the same moment: exactly one prise en charge.
    $fx['logins']['cliniqueB'] = "tp.presta.cliniqueB.$stamp";
    $fx['portal']['cliniqueB'] = $insert('INSERT INTO utilisateurs_prestataires (org_id, prestataire_id, login, password_hash, nom_complet, is_active) VALUES (?, ?, ?, ?, ?, 1)',
        [$oa, $fx['prestataires']['clinique'], $fx['logins']['cliniqueB'], $hash, 'Agent clinique B (fictif)']);
    $s['cliniqueB'] = login($fx['logins']['cliniqueB'], $password, '/tiers-payant');
    [$r, $t6] = $tlcPost($s['clinique'], ['adherent_id' => $m2, 'date_rdv' => $at(0)]);
    $r2 = $tlcAct($s['clinique'], $t6, 'terminer');
    $race = $s['cliniqueB'] ? httpParallel([
        [$s['clinique'], 'POST', "/api/tiers-payant/teleconsultations/$t6", ['action' => 'prise_en_charge', 'montant_total' => 8000]],
        [$s['cliniqueB'], 'POST', "/api/tiers-payant/teleconsultations/$t6", ['action' => 'prise_en_charge', 'montant_total' => 8000]],
    ]) : [['status' => 0], ['status' => 0]];
    $statuses = [$race[0]['status'], $race[1]['status']];
    sort($statuses);
    $nT6 = (int)$pdo->query("SELECT COUNT(*) FROM prises_en_charge WHERE teleconsultation_id = $t6")->fetchColumn();
    ok($r2['status'] === 200 && $statuses === [201, 409] && $nT6 === 1 && (int)$tlcRow($t6)['pec_id'] > 0,
        'two accounts create the prise en charge at the same moment: one 201, one 409, one prise en charge', json_encode($statuses) . " pec=$nT6");
    $r = $s['clinique']->page("/api/tiers-payant/pec-receipt/$tlcPec1");
    $r2 = $s['admin']->get("/api/pec/$tlcPec1");
    $r3 = $s['admin']->get('/api/pec?search=' . rawurlencode($t1Numero));
    $r4 = $s['admin']->page("/prises-en-charge/$tlcPec1");
    ok($r['status'] === 200 && str_contains($r['body'], "T&eacute;l&eacute;consultation : $t1Numero") && ($r2['json']['teleconsultation_numero'] ?? '') === $t1Numero
        && in_array($tlcPec1, array_map('intval', array_column($r3['json']['data'] ?? [], 'id')), true) && str_contains($r4['body'], 'pec.teleconsultation_numero')
        && str_contains($r4['body'], "'/teleconsultations?id='"), 'receipt, back-office detail (link to /teleconsultations) and search show the teleconsultation numero');
    // Ordonnance written after the teleconsultation (B2's form opened by "Rédiger une ordonnance").
    [$r, $tlcOrd] = $tpOrd($s['clinique'], ['adherent_id' => $m1, 'teleconsultation_id' => $t1, 'lignes' => [['libelle' => 'Sirop fictif après téléconsultation', 'quantite' => 1]]]);
    [$r2] = $tpOrd($s['clinique'], ['adherent_id' => $m2, 'teleconsultation_id' => $t1, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]]);
    [$r3] = $tpOrd($s['hopital'], ['adherent_id' => $m1, 'teleconsultation_id' => $t1, 'lignes' => [['libelle' => 'X', 'quantite' => 1]]]);
    [, $rows] = $tlcList($s['clinique']);
    ok($r['status'] === 201 && (int)$ordRow($tlcOrd)['teleconsultation_id'] === $t1 && $r2['status'] === 422 && $r3['status'] === 422
        && array_column($rows[$t1]['ordonnances'] ?? [], 'id') === [$tlcOrd], 'ordonnance linked to the teleconsultation (same member and provider only); listed with it',
        why($r) . ' ' . why($r2) . ' ' . why($r3));
    // Cancel, absent, expired, suspended provider.
    [$r, $t5] = $tlcPost($s['clinique'], ['adherent_id' => $m2, 'date_rdv' => $at(120)]);
    $t5Token = (string)$tlcRow($t5)['join_token'];
    $codes = ['démarrer trop tôt' => $tlcAct($s['clinique'], $t5, 'demarrer')['status'], 'absent trop tôt' => $tlcAct($s['clinique'], $t5, 'absent')['status'],
        'terminer trop tôt' => $tlcAct($s['clinique'], $t5, 'terminer')['status'], 'pharmacie démarre' => $tlcAct($s['pharmacie'], $t5, 'demarrer')['status'],
        'autre clinique annule' => $tlcAct($s['clinique2'], $t5, 'annuler')['status'], 'sans CSRF' => $s['clinique']->post("/api/tiers-payant/teleconsultations/$t5", ['action' => 'annuler'], false)['status']];
    ok($codes === ['démarrer trop tôt' => 409, 'absent trop tôt' => 409, 'terminer trop tôt' => 409, 'pharmacie démarre' => 403, 'autre clinique annule' => 404, 'sans CSRF' => 403]
        && $tlcRow($t5)['statut'] === 'planifiee', 'before the window: no start, no end, no absent (409); other providers and no CSRF refused', json_encode($codes));
    $r = $tlcAct($s['clinique'], $t5, 'annuler');
    $r2 = $tlcAct($s['clinique'], $t5, 'annuler');
    $r3 = $visio($t5Token);
    ok($r['status'] === 200 && $tlcRow($t5)['statut'] === 'annulee' && $r2['status'] === 409 && $r3['status'] === 410 && str_contains($r3['body'], 'Téléconsultation annulée')
        && $pubPost($t5Token, ['kind' => 'hello', 'payload' => ['sid' => $sidT]])['status'] === 409, 'cancel: "annulée", the link says so (410), messages refused; twice → 409', why($r) . ' ' . why($r2));
    [$r, $t7] = $tlcPost($s['clinique'], ['adherent_id' => $m2, 'date_rdv' => $at(0)]);
    $setRdv($t7, -5);
    $r = $tlcAct($s['clinique'], $t7, 'absent');
    $r2 = $tlcAct($s['clinique'], $t7, 'prise_en_charge', ['montant_total' => 5000]);
    ok($r['status'] === 200 && $tlcRow($t7)['statut'] === 'absent' && $tlcRow($t7)['ended_at'] !== null && $visio((string)$tlcRow($t7)['join_token'])['status'] === 410 && $r2['status'] === 409,
        'patient absent once the time has passed: closed, link expired, no prise en charge', why($r) . ' ' . why($r2));
    [$r] = $tlcPost($s['clinique'], ['adherent_id' => $m2, 'date_rdv' => $at(0)]);
    $t10 = (int)($r['json']['id'] ?? 0);
    $setRdv($t10, -300);
    $r = $tlcAct($s['clinique'], $t8, 'demarrer');
    $r2 = $tlcAct($s['clinique'], $t8, 'terminer');
    ok($r['status'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'créneau') && $r2['status'] === 200 && $tlcRow($t8)['statut'] === 'terminee',
        'window passed: cannot be started any more, but can still be ended (consultation held, e.g. through the external link)', why($r) . ' ' . why($r2));
    $pdo->prepare("UPDATE prestataires SET statut = 'suspendu' WHERE id = ?")->execute([$fx['prestataires']['hopital']]);
    $codes = ['planifier' => $tlcPost($s['hopital'], ['adherent_id' => $m2, 'date_rdv' => $at(30)])[0]['status'], 'démarrer' => $tlcAct($s['hopital'], $tHop, 'demarrer')['status'],
        'signal' => $s['hopital']->get($sig($tHop) . '?init=1')['status'], 'liste' => $s['hopital']->get('/api/tiers-payant/teleconsultations')['status']];
    [, $rows] = $tlcList($s['hopital']);
    $codes['peut démarrer'] = ($rows[$tHop]['peut']['demarrer'] ?? null) === false ? 'non' : 'oui';
    $codes['annuler'] = $tlcAct($s['hopital'], $tHop, 'annuler')['status'];
    $pdo->prepare("UPDATE prestataires SET statut = 'agree' WHERE id = ?")->execute([$fx['prestataires']['hopital']]);
    ok($codes === ['planifier' => 403, 'démarrer' => 403, 'signal' => 403, 'liste' => 200, 'peut démarrer' => 'non', 'annuler' => 200],
        'suspended hospital: no scheduling, start or video (403); it still sees and can cancel its appointments', json_encode($codes));

    // ── 23. Member portal, back-office, pages ────────────
    step('Téléconsultations: member portal "Mes téléconsultations", back-office /teleconsultations, portal pages and scripts');
    [$r, $t9] = $tlcPost($s['clinique'], ['adherent_id' => $m1, 'date_rdv' => $at(0), 'motif' => 'Contrôle fictif', 'lien_externe' => 'https://meet.example.test/salle-membre']);
    $r = $s['membre']->get('/api/portail-adherent/teleconsultations');
    $mt = [];
    foreach ($r['json']['data'] ?? [] as $t) $mt[(int)$t['id']] = $t;
    $keys = array_keys($mt);
    sort($keys);
    ok($r['status'] === 200 && $keys === [$t1, $t9] && ($mt[$t9]['phase'] ?? '') === 'ouvert' && ($mt[$t9]['lien_externe'] ?? '') === 'https://meet.example.test/salle-membre'
        && ($mt[$t1]['statut_label'] ?? '') === 'Terminée' && $isNull($mt[$t1] ?? null, 'lien_externe') && ($mt[$t9]['motif'] ?? '') === 'Contrôle fictif'
        && str_contains((string)($mt[$t9]['prestataire_nom'] ?? ''), 'Test TP clinique A')
        && !str_contains($r['body'], 'join_token') && !str_contains($r['body'], $t1Token) && !str_contains($r['body'], 'room') && !str_contains($r['body'], 'compte_rendu')
        && !str_contains($r['body'], 'Compte rendu complété'),
        "member portal: its own teleconsultations only (not other members'), open one joinable with its external link; no token, room or compte rendu", why($r) . ' ' . json_encode($keys));
    $r = $post($s['membre'], $msig($t9), 'chat', ['sid' => $sidM, 'text' => 'Je suis prêt (fictif)']);
    $r2 = $s['membre']->get($msig($t4) . '?init=1');
    ok($r['status'] === 201 && $r2['status'] === 404 && http('GET', '/api/portail-adherent/teleconsultations', null, ['headers' => ['Accept: application/json']])['status'] === 401,
        "the member's portal session signals on its own teleconsultation only (another member's 404); signed out 401", why($r) . ' ' . why($r2));
    $r = $s['membre']->page('/portail-adherent');
    $memberPageTlc = $r['body'];
    ok($r['status'] === 200 && str_contains($memberPageTlc, 'data-pa-tab="teleconsultations"') && str_contains($memberPageTlc, 'id="pa-teleconsultations"')
        && str_contains($memberPageTlc, 'src="/js/teleconsultation.js?v=') && str_contains($memberPageTlc, "'/api/portail-adherent/teleconsultations/'"),
        'member portal page: "Mes téléconsultations" tab, shared call script');

    $codes = ['none' => $s['none']->get('/api/teleconsultations')['status'], 'pecOnly' => $s['pecOnly']->get('/api/teleconsultations')['status'],
        'clinique' => $s['clinique']->get('/api/teleconsultations')['status'], 'anonyme' => http('GET', '/api/teleconsultations', null, ['headers' => ['Accept: application/json']])['status']];
    $page = $s['none']->page('/teleconsultations');
    ok($codes === ['none' => 403, 'pecOnly' => 403, 'clinique' => 401, 'anonyme' => 401] && $page['status'] === 302 && ($page['headers']['location'] ?? '') === '/',
        'back-office teleconsultations: permission "teleconsultations" required (403 / redirect), provider and signed-out 401', json_encode($codes));
    $r = $s['admin']->get('/api/teleconsultations?per_page=200');
    $bo = [];
    foreach ($r['json']['data'] ?? [] as $t) $bo[(int)$t['id']] = $t;
    $dbIds = array_map('intval', $pdo->query("SELECT id FROM teleconsultations WHERE org_id = $oa ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $keys = array_keys($bo);
    sort($keys);
    $cpt = $r['json']['compteurs'] ?? [];
    ok($r['status'] === 200 && $keys === $dbIds && !isset($bo[$tB]) && ($cpt['terminee'] ?? 0) === 3 && ($cpt['annulee'] ?? 0) === 2 && ($cpt['absent'] ?? 0) === 1
        && ($cpt['expiree'] ?? 0) === 1 && ($bo[$t1]['pec']['id'] ?? 0) === $tlcPec1 && ($bo[$t1]['nb_ordonnances'] ?? 0) === 1
        && in_array($fx['prestataires']['hopital'], array_column($r['json']['prestataires'] ?? [], 'id'), true)
        && !str_contains($r['body'], $t1Token) && !str_contains($r['body'], $t1Room) && !str_contains($r['body'], 'join_token') && !str_contains($r['body'], 'Bonjour docteur'),
        "list: every teleconsultation of the organization (not the other one's), counts per status (expired computed), prise en charge, ordonnances; no token, room or chat",
        why($r) . ' ' . json_encode($cpt));
    $bfilter = function (array $q) use ($s): array {
        $r = $s['admin']->get('/api/teleconsultations?' . http_build_query($q + ['per_page' => 200]));
        $ids = array_map('intval', array_column($r['json']['data'] ?? [], 'id'));
        sort($ids);
        return $ids;
    };
    $todayIds = array_map('intval', $pdo->query("SELECT id FROM teleconsultations WHERE org_id = $oa AND DATE(date_rdv) = '" . date('Y-m-d') . "' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $expect19 = [$t1, $t9];
    sort($expect19);
    $expectCancelled = [$t5, $tHop];
    sort($expectCancelled);
    ok($bfilter(['q' => strtolower(substr($t1Numero, 4, 3) . ' ' . substr($t1Numero, 7))]) === [$t1] && $bfilter(['q' => 'TP-1-' . $stamp]) === $expect19
        && $bfilter(['statut' => 'annulee']) === $expectCancelled && $bfilter(['statut' => 'absent']) === [$t7] && $bfilter(['statut' => 'expiree']) === [$t10]
        && !in_array($t10, $bfilter(['statut' => 'planifiee']), true) && $bfilter(['prestataire_id' => $fx['prestataires']['hopital']]) === [$tHop]
        && $bfilter(['q' => 'Dr Visio Fictif']) === [$t1] && $bfilter(['date_debut' => date('Y-m-d'), 'date_fin' => date('Y-m-d')]) === $todayIds
        && $bfilter(['date_fin' => date('Y-m-d', strtotime('-2 days'))]) === [],
        'filters: numero typed loosely, matricule, status (expired computed), provider, doctor, dates');
    $r = $s['admin']->get('/api/teleconsultations?statut=perdue');
    $r2 = $s['admin']->get('/api/teleconsultations?date_debut=16/11/2026');
    $r3 = $s['admin']->get('/api/teleconsultations?q%5B%5D=x&statut%5B%5D=x&prestataire_id%5B%5D=1');
    ok($r['status'] === 422 && $r2['status'] === 422 && $r3['status'] === 200, 'unknown status / bad date → 422; list parameters ignored (no PHP warning)');
    $r = $s['admin']->get("/api/teleconsultations/$t1");
    $d = $r['json'] ?? [];
    ok($r['status'] === 200 && ($d['numero'] ?? '') === $t1Numero && ($d['compte_rendu'] ?? '') === 'Compte rendu complété (fictif).' && ($d['motif'] ?? '') === 'Suivi fictif confidentiel'
        && ($d['pec']['numero'] ?? '') === $pecRow['numero'] && array_column($d['ordonnances'] ?? [], 'id') === [$tlcOrd] && ($d['lien_externe'] ?? null) === false
        && ($d['utilisateur'] ?? '') === 'Agent clinique (fictif)' && ($d['adherent']['id'] ?? 0) === $m1 && ($d['prestataire']['type_label'] ?? '') === 'Clinique'
        && $d['started_at'] !== null && $d['ended_at'] !== null && !str_contains($r['body'], $t1Token) && !str_contains($r['body'], $t1Room),
        'detail: appointment, times, motif, compte rendu, prise en charge, ordonnance, account; never the token or the room', why($r));
    $r = $s['admin']->get("/api/teleconsultations/$tB");
    $r2 = $s['admin']->get('/api/teleconsultations/' . ($tB + 100000));
    ok($r['status'] === 404 && $r2['status'] === 404, "another organization's teleconsultation → 404");
    $r = $s['admin']->page('/teleconsultations');
    $tlcPage = $r['body'];
    $r2 = $s['admin']->page('/');
    ok($r['status'] === 200 && str_contains($tlcPage, 'teleconsultationsPage()') && str_contains($tlcPage, "'/prises-en-charge/'") && str_contains($r2['body'], 'href="/teleconsultations"'),
        'administrator: /teleconsultations renders (list, detail with links), menu entry');

    $pages = [];
    foreach (['clinique', 'hopital', 'dentiste', 'pharmacie', 'labo'] as $k) $pages[$k] = $s[$k]->page('/tiers-payant')['body'];
    $hasTab = fn(string $html) => str_contains($html, 'data-tp-tab="teleconsultations"') && str_contains($html, 'id="tp-teleconsultations"')
        && str_contains($html, 'src="/js/teleconsultation.js?v=') && str_contains($html, '"teleconsultations":{"enabled":true');
    ok($hasTab($pages['clinique']) && $hasTab($pages['hopital']) && str_contains($pages['clinique'], 'data-tp="tlc-form"') && str_contains($pages['clinique'], 'data-tp="planifier-tlc"')
        && str_contains($pages['clinique'], 'data-tp="tlc-call"') && str_contains($pages['clinique'], 'data-tp="tlc-cloture"') && str_contains($pages['clinique'], 'x-ignore id="tp-tlc-call"')
        && !$hasTab($pages['dentiste']) && !str_contains($pages['dentiste'], 'src="/js/teleconsultation.js') && !str_contains($pages['pharmacie'], 'data-tp-tab="teleconsultations"')
        && !str_contains($pages['pharmacie'], 'src="/js/teleconsultation.js') && !str_contains($pages['labo'], 'data-tp-tab="teleconsultations"')
        && str_contains($pages['dentiste'], 'data-tp-tab="ordonnances"'),
        'portal: "Téléconsultation" tab, scheduling form, call and closing panels for clinics and hospitals only (not dentists, pharmacies, laboratories)');
    if ($node !== '') {
        $bad = [];
        $out = [];
        $jsFile = "$site/public/js/teleconsultation.js";
        exec(escapeshellarg($node) . ' --check ' . escapeshellarg($jsFile) . ' 2>&1', $out, $code);
        if ($code !== 0) $bad[] = 'teleconsultation.js: ' . implode(' ', array_slice($out, 0, 4));
        foreach (['clinic portal' => $pages['clinique'], 'hospital portal' => $pages['hopital'], 'member portal' => $memberPageTlc, '/teleconsultations' => $tlcPage] as $what => $html) {
            preg_match_all('#<script>(.*?)</script>#s', $html, $scripts);
            foreach ($scripts[1] as $i => $js) {
                file_put_contents("$scratch/b3-script-$i.js", $js);
                $out = [];
                exec(escapeshellarg($node) . ' --check ' . escapeshellarg("$scratch/b3-script-$i.js") . ' 2>&1', $out, $code);
                if ($code !== 0) $bad[] = "$what script $i: " . implode(' ', array_slice($out, 0, 4));
            }
        }
        ok(!$bad, 'public/js/teleconsultation.js and the inline scripts of the B3 pages parse (node --check)', implode(' | ', $bad));
    } else {
        echo "  skip node --check: node not found\n";
    }

    step('Fictional test acts (database/samples/actes-test.csv): import, "Acte" field per type, deactivation of TEST- codes');
    $sample = (string)file_get_contents("$site/database/samples/actes-test.csv");
    ok(str_contains(strtok($sample, "\n"), 'TEST') && !preg_match('/^(?!#|Code;)(?!TEST-)/m', trim($sample)),
        'sample file: header comment says test values, every code starts with TEST-');
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes-test.csv', $sample, 'text/csv'), 'mode' => 'preview']);
    ok($r['status'] === 200 && ($r['json']['nb_erreurs'] ?? -1) === 0 && ($r['json']['nouveaux'] ?? 0) === 27, 'sample: preview through the normal import, 27 new acts, no error', why($r));
    $r = $s['admin']->upload('/api/actes/import', ['file' => upload('actes-test.csv', $sample, 'text/csv'), 'mode' => 'apply']);
    ok($r['status'] === 200 && ($r['json']['nouveaux'] ?? 0) === 27, 'sample: imported', why($r));
    $perType = [];
    foreach (array_keys(TiersPayant::TYPES_ACTE) as $type) {
        $r = $s['clinique']->get("/api/tiers-payant/actes?type_acte=$type");
        $test = array_values(array_filter($r['json']['data'] ?? [], fn($a) => str_starts_with($a['code'], 'TEST-')));
        $bad = array_filter($test, fn($a) => $a['type_acte'] !== $type || (int)$a['montant'] <= 0 || (int)$a['montant'] % 1000 !== 0);
        $perType[$type] = $bad ? -1 : count($test);
    }
    ok($perType === ['consultation' => 4, 'hospitalisation' => 3, 'pharmacie' => 1, 'analyse' => 4, 'imagerie' => 3, 'chirurgie' => 2,
        'dentaire' => 3, 'optique' => 3, 'maternite' => 3, 'autre' => 1],
        '"Acte" field after "Type d\'acte" (provider portal): the test acts of each type, each with its round tariff', json_encode($perType));
    $r = $s['clinique']->get('/api/tiers-payant/actes?type_acte=maternite&sous_type_acte=maternite_chirurgicale');
    ok(array_column(array_filter($r['json']['data'] ?? [], fn($a) => str_starts_with($a['code'], 'TEST-')), 'code') === ['TEST-MA-CESAR'],
        'maternité sub-type "Accouchement chirurgical": only its test act');
    $r = $s['admin']->get('/api/actes?usage=pec&type_acte=dentaire');
    ok(count(array_filter($r['json']['data'] ?? [], fn($a) => str_starts_with($a['code'], 'TEST-DE-'))) === 3, 'back-office prise en charge form: the dentaire test acts');
    $r = $s['admin']->get('/api/actes?statut=actif');
    ok(($r['json']['compteurs']['test_actifs'] ?? 0) === 27, 'nomenclature list: 27 active test acts counted (banner "Désactiver les codes TEST-")');
    $page = $s['admin']->page('/nomenclature-actes');
    ok(str_contains($page['body'], 'compteurs.test_actifs > 0') && str_contains($page['body'], "'/api/actes/desactiver-test'"), 'nomenclature page: "Désactiver les codes TEST-" action');
    $r = $s['pecOnly']->post('/api/actes/desactiver-test', []);
    $r2 = $s['admin']->post('/api/actes/desactiver-test', [], false);
    ok($r['status'] === 403 && $r2['status'] === 403, 'deactivating test codes: permission "nomenclature" and CSRF required', why($r) . ' ' . why($r2));
    $r = $s['admin']->post('/api/actes/desactiver-test', []);
    $left = $s['clinique']->get('/api/tiers-payant/actes');
    $stillOther = count(array_filter($left['json']['data'] ?? [], fn($a) => !str_starts_with($a['code'], 'TEST-')));
    ok($r['status'] === 200 && ($r['json']['desactives'] ?? 0) === 27 && !array_filter($left['json']['data'] ?? [], fn($a) => str_starts_with($a['code'], 'TEST-'))
        && $stillOther > 0 && ($s['admin']->get('/api/actes')['json']['compteurs']['test_actifs'] ?? -1) === 0,
        '"Désactiver les codes TEST-": the 27 test acts leave the "Acte" field, the other acts stay', why($r));
    exec('cd ' . escapeshellarg($site) . ' && ' . escapeshellarg(PHP_BINARY) . " database/import_actes.php database/samples/actes-test.csv --org=$oa --apply --desactiver-test 2>&1", $cliOut, $cliCode);
    ok($cliCode === 0 && str_contains(implode("\n", $cliOut), 'Imported: 0 added, 27 updated') && str_contains(implode("\n", $cliOut), 'Test acts deactivated: 27.'),
        'CLI import_actes.php: re-import reactivates them, --desactiver-test switches them off again', implode(' | ', $cliOut));

    step('Mobile API: no catalogue price (act tariff, medicine price) in any member response');
    $r = http('POST', '/api/mobile/v1/auth/login', ['identifier' => "tp.membre.$stamp", 'password' => $password]);
    $mToken = $r['json']['tokens']['accessToken'] ?? '';
    ok($r['status'] === 200 && $mToken !== '', 'member signed in to the mobile API', why($r));
    /** Keys anywhere in a decoded JSON value. */
    $keysOf = function (mixed $v) use (&$keysOf): array {
        if (!is_array($v)) return [];
        $keys = [];
        foreach ($v as $k => $x) { if (is_string($k)) $keys[] = $k; array_push($keys, ...$keysOf($x)); }
        return $keys;
    };
    $priceKey = '/(prix|price|tarif|montant|unit_?cost|cost)/i';
    $leaks = [];
    foreach (['prescriptions', 'teleconsultations', 'me', 'me/dashboard', 'me/card', 'claims', 'claim-types', 'dependents', 'providers', 'notifications'] as $route) {
        $r = http('GET', "/api/mobile/v1/$route", null, ['headers' => ['Accept: application/json', "Authorization: Bearer $mToken"]]);
        if ($r['status'] !== 200) { $leaks[] = "$route → {$r['status']}"; continue; }
        foreach (array_unique($keysOf($r['json'])) as $k) if (preg_match($priceKey, $k)) $leaks[] = "$route: $k";
        if ($route === 'prescriptions') $prescriptions = $r;
    }
    ok(!$leaks, 'mobile responses (prescriptions, teleconsultations, me, dashboard, card, claims, claim types, dependents, providers, notifications): no price / tariff field', implode(', ', $leaks));
    $mine = array_values(array_filter($prescriptions['json']['prescriptions'] ?? [], fn($o) => ($o['number'] ?? '') === $o1Numero))[0] ?? [];
    $lineKeys = array_unique(array_merge(...array_map('array_keys', $mine['lines'] ?? [[]])));
    sort($lineKeys);
    ok(count($mine['lines'] ?? []) === 3 && $lineKeys === ['dispensed', 'dosage', 'id', 'label', 'prescribed', 'remaining']
        && !preg_match('/prix|price|tarif|montant/i', $prescriptions['body']),
        'GET prescriptions: the ORD number and its lines (label, dosage, quantities) without any price', json_encode($lineKeys));

    $after = $footprint();
    ok($after === $footprintBefore, 'nothing changed outside the fictional organizations',
        implode(', ', array_keys(array_diff_assoc($after, $footprintBefore)))); // table names only (counts / ids of real data are not printed)

    step('Server log');
    $log = (string)@file_get_contents($serverLog);
    preg_match_all('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)[^\n]*/', $log, $m);
    ok(!$m[0], 'no PHP warning, notice, deprecation or fatal error', implode(' | ', array_slice(array_unique($m[0]), 0, 5)));
} catch (Throwable $e) {
    $failures[] = 'aborted: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    echo "  ABORT " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    stopServer($server);
    if (!$keep) {
        step('Cleanup (fictional organizations of this run)');
        try {
            cleanupOrgs($pdo, array_values($fx['orgs']));
            $left = (int)$pdo->query("SELECT COUNT(*) FROM organizations WHERE slug LIKE 'test-tp-$stamp%'")->fetchColumn();
            ok($left === 0, 'fictional organizations and their rows removed');
        } catch (Throwable $e) {
            echo "  cleanup failed: " . $e->getMessage() . "\n";
            $failures[] = 'cleanup: ' . $e->getMessage();
        }
    } else {
        echo "\n(--keep: organizations " . implode(', ', $fx['orgs']) . " kept; remove them with --cleanup)\n";
    }
    foreach (glob("$scratch/*") ?: [] as $f) if (basename($f) !== 'server.log') @unlink($f);
}

echo "\nServer log: $serverLog\n";
echo "\n$passed passed, " . count($failures) . " failed\n";
foreach ($failures as $f) echo "  - $f\n";
exit($failures ? 1 : 0);
