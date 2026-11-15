<?php
/**
 * End-to-end test of the online subscription (docs/subscription/DESIGN.md) against a LOCAL server and the LOCAL
 * MySQL copy — never production.
 *
 *   php dev/test-subscription-flow.php [--keep] [--port=8091]
 *   php dev/test-subscription-flow.php --cleanup=12,13   (removes what a --keep run left: the member ids it printed)
 *
 * 1. runs database/install_mobile_api.php and database/import_subscription_matrix.php on the local database
 *    (the matrix import is skipped when the git-ignored config/subscription/matrix.local.json is absent: every
 *    application then goes to review, which the test accepts);
 * 2. starts `php -S 127.0.0.1:8091` (or --port) with the environment of dev/serve.sh (MAIL_TRANSPORT=log: e-mails are
 *    written to legacy/ikarange/storage/mail/*.eml, nothing is sent);
 * 3. plays the applicant journey through the mobile API (register, products, questionnaire, application with
 *    principal + spouse + child, documents, submit), the staff decisions through the PHP services (the back-office
 *    API calls the same methods), payment (app checkout, e-mail payment link, manual payment), activation, card,
 *    dependants, PDFs, notifications, claims of a dependant inside a waiting period, request-info and reject paths,
 *    cancellation, contact details (PATCH me), formula limits, English labels, concurrent staff / applicant actions
 *    (forked processes, when pcntl is available), account deletion, and checks the mail log for every DESIGN §6 event;
 * 4. deletes what it created (fictional people, e-mails @example.test) unless --keep is given.
 *
 * Never prints the insurer's rates. Exit code 0 when every check passes.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

$repo = dirname(__DIR__);
$site = $repo . '/legacy/ikarange';
$keep = in_array('--keep', $argv, true);
$port = 8091;
foreach ($argv as $arg) if (preg_match('/^--port=(\d{2,5})$/', $arg, $m)) $port = (int)$m[1];
$base = "http://127.0.0.1:$port";

// Environment of dev/serve.sh (local database), with the mail log transport and this port's URL.
$env = [
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_NAME' => 'fadpaydikarangex', 'DB_USER' => 'ikarange', 'DB_PASS' => 'ikarange_local',
    'APP_URL' => $base, 'SESSION_SECURE' => 'false', 'MAIL_TRANSPORT' => 'log',
    'MOBILE_SECRET' => 'dev-only-mobile-secret-0123456789abcdef0123456789abcdef',
    'SUBSCRIPTION_AI_REVIEW' => '0',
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
function short(mixed $value): string
{
    $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return mb_strlen((string)$json) > 400 ? mb_substr((string)$json, 0, 400) . '…' : (string)$json;
}

// ── HTTP ────────────────────────────────────────────────

/** @return array{status:int, json:mixed, body:string, headers:array<string,string>} */
function http(string $method, string $path, mixed $body = null, ?string $token = null, array $headers = [], bool $raw = false): array
{
    global $base;
    $url = str_starts_with($path, 'http') ? $path : $base . $path;
    $ch = curl_init($url);
    $h = array_filter($headers, fn($line) => stripos($line, 'Accept-Language:') === 0) ? $headers : array_merge(['Accept-Language: fr'], $headers);
    if ($token !== null) $h[] = 'Authorization: Bearer ' . $token;
    if ($body !== null) {
        if ($raw) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        } elseif (is_array($body) && isset($body['__form'])) {
            unset($body['__form']);
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($body));
            $h[] = 'Content-Type: application/x-www-form-urlencoded';
        } else {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
            $h[] = 'Content-Type: application/json';
        }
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
    $response = $response === false ? '' : (string)$response;
    return ['status' => $status, 'json' => json_decode($response, true), 'body' => $response, 'headers' => $responseHeaders];
}

/** Uploads a file through the resumable upload API and attaches it to a beneficiary. */
function attach(string $token, string $memberRef, string $kind, string $fileName, string $mime, string $content): array
{
    $u = http('POST', '/api/mobile/v1/uploads', ['fileName' => $fileName, 'mimeType' => $mime, 'size' => strlen($content), 'purpose' => 'subscription_document'], $token);
    if ($u['status'] !== 201) fatal("upload $kind: HTTP {$u['status']} " . $u['body']);
    $id = $u['json']['uploadId'];
    $p = http('PATCH', '/api/mobile/v1/uploads/' . $id, $content, $token, ['Upload-Offset: 0', 'Content-Type: application/octet-stream'], true);
    if ($p['status'] !== 200 || ($p['json']['offset'] ?? 0) !== strlen($content)) fatal("upload chunk $kind: HTTP {$p['status']} " . $p['body']);
    return http('POST', '/api/mobile/v1/subscription/application/documents', ['memberRef' => $memberRef, 'kind' => $kind, 'uploadId' => $id], $token);
}

// ── Fixtures ────────────────────────────────────────────

function birthDate(int $age): string
{
    return (new DateTimeImmutable('today'))->modify("-$age years")->modify('-20 days')->format('Y-m-d');
}

function tinyJpeg(): string
{
    $image = imagecreatetruecolor(8, 8);
    imagefill($image, 0, 0, imagecolorallocate($image, 40, 160, 120));
    ob_start();
    imagejpeg($image, null, 80);
    return (string)ob_get_clean();
}

function tinyPdf(string $title): string
{
    return Pdf::simple($title, ['Document de test (fictif).']);
}

/** Every required answer, "no" by default; $yes adds positive answers. */
function answers(string $gender, int $age, array $yes = []): array
{
    $list = [];
    if ($age >= 18) $list['profession'] = ['questionId' => 'profession', 'value' => 'Enseignant(e)'];
    if ($age >= 12) {
        $list['tabac'] = ['questionId' => 'tabac', 'value' => 'false'];
        $list['alcool'] = ['questionId' => 'alcool', 'value' => 'false'];
    }
    $list['heightCm'] = ['questionId' => 'heightCm', 'value' => $age < 18 ? '128' : '172'];
    $list['weightKg'] = ['questionId' => 'weightKg', 'value' => $age < 18 ? '26' : '70'];
    if ($age >= 18) $list['bloodPressure'] = ['questionId' => 'bloodPressure', 'value' => '12/8'];
    $list['hospitalisation'] = ['questionId' => 'hospitalisation', 'value' => 'false'];
    $list['operation'] = ['questionId' => 'operation', 'value' => 'false'];
    foreach (['coeur', 'poumons', 'orl', 'yeux', 'reins', 'metabolique', 'peau', 'sang', 'os', 'nerveux', 'malformations', 'cancers', 'autres'] as $q) {
        $list[$q] = ['questionId' => $q, 'value' => 'false'];
    }
    if ($gender === 'F' && $age >= 12) {
        $list['gynecologie'] = ['questionId' => 'gynecologie', 'value' => 'false'];
        $list['grossesse'] = ['questionId' => 'grossesse', 'value' => 'false'];
    }
    foreach ($yes as $answer) $list[$answer['questionId']] = $answer;
    return array_values($list);
}

function generalAnswers(): array
{
    return [['questionId' => 'otherInsurance', 'value' => 'false'], ['questionId' => 'formerInsured', 'value' => 'false'],
        ['questionId' => 'familyDoctor', 'value' => 'true', 'detail' => 'Dr Test, cabinet fictif']];
}

function register(string $email, string $first, string $last, int $age, string $gender): array
{
    $r = http('POST', '/api/mobile/v1/auth/register', ['firstName' => $first, 'lastName' => $last, 'birthDate' => birthDate($age), 'gender' => $gender,
        'email' => $email, 'phone' => '77 000 00 01', 'address' => 'Quartier fictif', 'city' => 'Dakar', 'password' => 'Test-password-123',
        'cguVersion' => 'CGU-TEST']);
    if ($r['status'] !== 201) fatal("register $email: HTTP {$r['status']} " . $r['body']);
    return $r['json'];
}

/** A principal-only application, complete and submitted. Returns the Application JSON. */
function simpleApplication(string $token, string $productId, string $first, int $age, string $gender): array
{
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $productId, 'members' => [
        ['ref' => 'm1', 'relation' => 'principal', 'firstName' => $first, 'lastName' => 'Testeur', 'birthDate' => birthDate($age), 'gender' => $gender,
            'answers' => answers($gender, $age)]], 'general' => generalAnswers()], $token);
    if ($r['status'] !== 200) fatal('simple application: HTTP ' . $r['status'] . ' ' . $r['body']);
    attach($token, 'm1', 'photo', 'photo.jpg', 'image/jpeg', tinyJpeg());
    attach($token, 'm1', 'identity', 'cni.pdf', 'application/pdf', tinyPdf('CNI'));
    $q = http('GET', '/api/mobile/v1/subscription/questionnaire')['json'];
    $s = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $q['declaration']['version'], 'acceptedDeclaration' => true], $token);
    if ($s['status'] !== 200) fatal('simple submit: HTTP ' . $s['status'] . ' ' . $s['body']);
    return $s['json'];
}

/** The payment link of the latest application_approved e-mail of an application (decoded from the .eml file). */
function paymentLinkFromMail(PDO $pdo, int $applicationId): ?string
{
    global $site;
    $stmt = $pdo->prepare("SELECT file FROM sub_mail_log WHERE application_id = ? AND event = 'application_approved' AND file IS NOT NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute([$applicationId]);
    $file = $stmt->fetchColumn();
    if (!$file || !is_file("$site/storage/mail/$file")) return null;
    $text = mailText("$site/storage/mail/$file");
    return preg_match('#https?://[^\s"<>]+/assurplus/paiement/[a-f0-9]{64}#', $text, $m) ? $m[0] : null;
}

/**
 * Runs each callable in its own forked process (own database connection, same start instant) and returns what each
 * returned, or "<code>: <message>" for a SubscriptionException / mobile API error. Null when pcntl is not available.
 * @param list<callable(PDO, SubscriptionApplications): string> $calls
 * @return list<string>|null
 */
function race(array $calls): ?array
{
    global $env, $orgId;
    if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) return null;
    $start = microtime(true) + 0.4;
    $files = [];
    $pids = [];
    foreach (array_values($calls) as $i => $call) {
        $files[$i] = tempnam(sys_get_temp_dir(), 'ik-race-');
        $pid = pcntl_fork();
        if ($pid === 0) {
            $result = 'no result';
            try {
                $pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'],
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
                $pdo->exec("SET time_zone = '+00:00'");
                $service = new SubscriptionApplications($pdo, $orgId, 'fr');
                while (microtime(true) < $start) usleep(200);
                $result = $call($pdo, $service);
            } catch (SubscriptionException $e) {
                $result = $e->status . ': ' . $e->errorCode;
            } catch (Throwable $e) {
                $result = 'error: ' . get_class($e) . ' ' . $e->getMessage();
            }
            file_put_contents($files[$i], $result);
            // The parent's connection is shared with this process: leave without running any destructor.
            posix_kill(posix_getpid(), SIGKILL);
        }
        $pids[] = $pid;
    }
    foreach ($pids as $pid) pcntl_waitpid($pid, $status);
    $results = [];
    foreach ($files as $file) {
        $results[] = (string)@file_get_contents($file);
        @unlink($file);
    }
    return $results;
}

/** Decoded text of an .eml written by the log transport (every base64 part). */
function mailText(string $path): string
{
    $raw = (string)file_get_contents($path);
    $text = '';
    foreach (preg_split('/\r\n--[^\r\n]+\r\n/', $raw) as $part) {
        $split = strpos($part, "\r\n\r\n");
        if ($split === false) continue;
        $headers = substr($part, 0, $split);
        if (stripos($headers, 'Content-Transfer-Encoding: base64') !== false && stripos($headers, 'text/') !== false) {
            $text .= base64_decode(preg_replace('/\s+/', '', substr($part, $split + 4))) . "\n";
        }
    }
    return $text;
}

// ── Run ─────────────────────────────────────────────────

require_once $site . '/src/core/Subscription/autoload.php';
require_once $site . '/src/core/AccountDeletion.php';

$pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET time_zone = '+00:00'");

foreach ($argv as $arg) {
    if (preg_match('/^--cleanup=([\d,]+)$/', $arg, $m)) {
        $ids = array_values(array_filter(array_map('intval', explode(',', $m[1]))));
        // Only applicants created by this test (e-mail @example.test, online company) are removed.
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT a.id FROM adherents a JOIN adherent_contacts c ON c.adherent_id = a.id WHERE a.id IN ($in) AND c.email LIKE '%@example.test'");
        $stmt->execute($ids);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        cleanup($pdo, $site, ['adherents' => $ids, 'applications' => []]);
        echo 'Removed test member(s): ' . implode(', ', $ids) . "\n";
        exit(0);
    }
}

$server = null;
$serverLog = sys_get_temp_dir() . '/ikarange-test-subscription-server.log';
$created = ['adherents' => [], 'applications' => []];
$stamp = date('YmdHis') . bin2hex(random_bytes(2));

try {
    step('Installer and matrix import (local database)');
    $phpEnv = '';
    foreach ($env as $key => $value) $phpEnv .= $key . '=' . escapeshellarg($value) . ' ';
    exec("cd " . escapeshellarg($site) . " && env $phpEnv php database/install_mobile_api.php 2>&1", $out, $code);
    ok($code === 0, 'install_mobile_api.php', $code === 0 ? '' : implode("\n", $out));
    ok((bool)array_filter($out, fn($l) => str_contains($l, 'Online subscription tables:') && str_contains($l, 'sub_applications')), 'tables created');
    $matrixFile = "$site/config/subscription/matrix.local.json";
    $matrixLoaded = false;
    if (is_file($matrixFile)) {
        $out = [];
        exec("cd " . escapeshellarg($site) . " && env $phpEnv php database/import_subscription_matrix.php config/subscription/matrix.local.json 2>&1", $out, $code);
        ok($code === 0, 'import_subscription_matrix.php (counts only, no rate printed)', $code === 0 ? '' : implode("\n", $out));
        $matrixLoaded = $code === 0;
    } else {
        echo "  (config/subscription/matrix.local.json absent: matrix not loaded, every application goes to review)\n";
    }
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    ok($orgId > 0, "organization of the online subscription (#$orgId)");
    $service = new SubscriptionApplications($pdo, $orgId, 'fr');
    $matrixLoaded = $service->matrix()->active() !== null;
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('reg:127.0.0.1', 'reg:::1')")->execute();

    step("Local server on port $port");
    $command = ['php', '-S', "127.0.0.1:$port", '-t', "$site/public", "$repo/dev/router.php"];
    $server = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']], $pipes, $repo, array_merge(getenv(), $env));
    if (!is_resource($server)) fatal('cannot start php -S');
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100000);
        $up = http('GET', '/api/mobile/v1/me')['status'] === 401;
    }
    ok($up, 'server answers', "log: $serverLog");

    step('Legacy test endpoints and public catalogue');
    $r = http('POST', '/api/mobile/v1/quotes', ['productId' => 'prd_essentiel']);
    ok($r['status'] === 410 && ($r['json']['error']['code'] ?? '') === 'app_update_required', 'POST quotes → 410 app_update_required', short($r['json']));
    $r = http('POST', '/api/mobile/v1/policies', ['quoteId' => 'qte_1']);
    ok($r['status'] === 410 && ($r['json']['error']['code'] ?? '') === 'app_update_required', 'POST policies → 410 app_update_required', short($r['json']));
    $r = http('GET', '/api/mobile/v1/products');
    $products = $r['json'] ?? [];
    ok($r['status'] === 200 && is_array($products) && count($products) >= 1, 'GET products (public)', short($r['json']));
    $product = null;
    foreach ($products as $p) if (($p['highlight'] ?? false) || $product === null) $product = $p;
    ok(preg_match('/^frm_\d+$/', (string)($product['id'] ?? '')) === 1, 'product id frm_<id>');
    foreach (['provisional', 'annualLimit', 'prices', 'feesAmount', 'guarantees', 'coverageRates', 'territorialities', 'waitingPeriods', 'maxDependents', 'premiumFrom'] as $field) {
        ok(array_key_exists($field, $product), "product field $field");
    }
    ok(count($product['coverageRates']) === 1, 'one coverage rate per formula');
    $r = http('GET', '/api/mobile/v1/subscription/questionnaire');
    $questionnaire = $r['json'];
    ok($r['status'] === 200 && ($questionnaire['version'] ?? '') !== '' && count($questionnaire['sections'] ?? []) >= 5, 'GET subscription/questionnaire (public)');
    ok(($questionnaire['rules']['maxSubscriptionAge'] ?? null) === 60 && count($questionnaire['rules']['waitingPeriods'] ?? []) === 4, 'questionnaire rules from the settings');
    ok(!str_contains($r['body'], 'level3Rate') && !str_contains($r['body'], 'toDefine'), 'no matrix value in the questionnaire');
    ok(!str_contains($r['body'], 'labelEn') && ($questionnaire['sections'][0]['title'] ?? '') === 'Mode de vie', 'French questionnaire, no translation keys');
    $r = http('GET', '/api/mobile/v1/subscription/questionnaire', null, null, ['Accept-Language: en']);
    $questionnaireEn = $r['json'] ?? [];
    ok($r['status'] === 200 && ($questionnaireEn['sections'][0]['title'] ?? '') === 'Lifestyle' && !str_contains($r['body'], 'labelEn')
        && ($questionnaireEn['declaration']['version'] ?? '') === $questionnaire['declaration']['version'] && str_starts_with($questionnaireEn['declaration']['text'] ?? '', 'I, the undersigned'),
        'questionnaire in English (Accept-Language: en), same versions', short($questionnaireEn['sections'][0]['title'] ?? null));
    ok((array_column($questionnaireEn['documents'] ?? [], 'label', 'kind')['identity'] ?? '') === 'Copy of the identity document'
        && array_column($questionnaireEn['sections'][3]['questions'] ?? [], 'label', 'id')['coeur'] === 'Heart', 'English document and question labels');
    $r = http('GET', '/api/mobile/v1/products', null, null, ['Accept-Language: en']);
    $waitingEn = implode(' | ', $r['json'][0]['waitingPeriods'] ?? []);
    ok($r['status'] === 200 && str_contains($waitingEn, 'month') && !str_contains($waitingEn, ' mois'), 'products in English: waiting periods', $waitingEn);

    step('Applicant account');
    $email = "souscription.test.$stamp@example.test";
    $r = http('POST', '/api/mobile/v1/auth/register', ['firstName' => '', 'lastName' => 'Test', 'birthDate' => '2099-01-01', 'gender' => 'X', 'email' => 'nope',
        'phone' => '12', 'password' => 'short', 'cguVersion' => 'CGU-TEST']);
    ok($r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'invalid_request', 'invalid registration → 422 invalid_request');
    foreach (['firstName', 'birthDate', 'email', 'phone', 'password'] as $field) ok(isset($r['json']['error']['fields'][$field]), "error field $field");
    $auth = register($email, 'Aïssatou', 'Testeur', 36, 'F');
    $token = $auth['tokens']['accessToken'];
    $me = $auth['user'];
    $created['adherents'][] = (int)substr($me['id'], 4);
    ok($me['memberNumber'] === null && $me['hasActivePolicy'] === false, 'Me: no member number, no active policy before activation');
    ok($me['email'] === $email && $me['city'] === 'Dakar', 'Me: e-mail and city from adherent_contacts');
    ok(!array_diff(['subscription.create', 'payments.create', 'payments.view', 'profile.edit'], $me['permissions']), 'applicant permissions', short($me['permissions']));
    $r = http('POST', '/api/mobile/v1/auth/register', ['firstName' => 'Autre', 'lastName' => 'Test', 'birthDate' => birthDate(30), 'gender' => 'M',
        'email' => strtoupper($email), 'phone' => '+221770000002', 'password' => 'Test-password-123', 'cguVersion' => 'CGU-TEST']);
    ok($r['status'] === 409 && ($r['json']['error']['code'] ?? '') === 'email_taken', 'same e-mail (other case) → 409 email_taken');
    $r = http('POST', '/api/mobile/v1/auth/login', ['identifier' => strtoupper($email), 'password' => 'Test-password-123']);
    ok($r['status'] === 200 && ($r['json']['user']['id'] ?? '') === $me['id'], 'login by e-mail, case-insensitive');
    $row = $pdo->prepare('SELECT a.login, a.statut, a.matricule, e.raison_sociale FROM adherents a JOIN entreprises e ON e.id = a.entreprise_id WHERE a.id = ?');
    $row->execute([$created['adherents'][0]]);
    $row = $row->fetch();
    ok($row['login'] === $email && str_starts_with($row['matricule'], 'DEM-') && $row['raison_sociale'] === SubscriptionSetup::ONLINE_COMPANY,
        'applicant row: login = lower-case e-mail, temporary DEM- matricule, online company');
    ok($row['statut'] === 'suspendu', 'applicant not covered (not visible to providers) before activation');
    $r = http('PATCH', '/api/mobile/v1/me', ['email' => 'pas-une-adresse'], $token);
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['email']), 'PATCH me: invalid e-mail → 422 fields.email');
    $newEmail = "souscription.test.nouvelle.$stamp@example.test";
    $r = http('PATCH', '/api/mobile/v1/me', ['email' => strtoupper($newEmail), 'address' => 'Rue 10', 'city' => 'Thiès'], $token);
    ok($r['status'] === 200 && $r['json']['email'] === $newEmail && $r['json']['address'] === 'Rue 10' && $r['json']['city'] === 'Thiès',
        'PATCH me: e-mail, address and city saved (profile.edit)', short($r['json']));
    ok(http('GET', '/api/mobile/v1/me', null, $token)['json']['email'] === $newEmail, 'GET me returns the new e-mail');
    $r = http('POST', '/api/mobile/v1/auth/login', ['identifier' => $newEmail, 'password' => 'Test-password-123']);
    ok($r['status'] === 200, 'sign-in with the new e-mail (login follows the e-mail)');
    $r = http('POST', '/api/mobile/v1/auth/login', ['identifier' => $email, 'password' => 'Test-password-123']);
    ok($r['status'] === 401, 'the former e-mail no longer signs in');
    // That refused sign-in counts in the login rate limit of this IP: removed so that repeated runs keep working.
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1', '::1') AND attempted_at > (NOW() - INTERVAL 5 MINUTE)")->execute();
    $r = http('PATCH', '/api/mobile/v1/me', ['preferredLanguage' => 'fr'], $token);
    ok($r['status'] === 200 && $r['json']['city'] === 'Thiès' && $r['json']['email'] === $newEmail, 'PATCH me without contact fields keeps them');
    $r = http('PATCH', '/api/mobile/v1/me', ['address' => ''], $token);
    ok($r['status'] === 200 && $r['json']['address'] === null && $r['json']['city'] === 'Thiès', 'empty address clears it');
    $email = $newEmail;
    $r = http('GET', '/api/mobile/v1/me/card', null, $token);
    ok($r['status'] === 403, 'no card before activation');

    step('Application: principal + spouse + child');
    $r = http('GET', '/api/mobile/v1/subscription/application', null, $token);
    ok($r['status'] === 200 && array_key_exists('application', $r['json']) && $r['json']['application'] === null, 'no application yet');
    $members = [
        ['ref' => 'm1', 'relation' => 'principal', 'firstName' => 'Aïssatou', 'lastName' => 'Testeur', 'birthDate' => birthDate(36), 'gender' => 'F',
            'answers' => answers('F', 36, [['questionId' => 'tabac', 'value' => 'true'], ['questionId' => 'coeur', 'value' => 'true', 'items' => ['hypertension'], 'detail' => 'depuis 2019']])],
        ['ref' => 'm2', 'relation' => 'spouse', 'firstName' => 'Mamadou', 'lastName' => 'Testeur', 'birthDate' => birthDate(40), 'gender' => 'M',
            'answers' => answers('M', 40)],
        ['ref' => 'm3', 'relation' => 'child', 'firstName' => 'Fatou', 'lastName' => 'Testeur', 'birthDate' => birthDate(8), 'gender' => 'F',
            'answers' => answers('F', 8)],
    ];
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => 'frm_999999', 'members' => $members], $token);
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['productId']), 'unknown product → 422 fields.productId');
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => [$members[0], $members[1], $members[1]]], $token);
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['members']), 'duplicate ref / two spouses → 422 fields.members');
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => $members, 'general' => generalAnswers()], $token);
    $app = $r['json'];
    ok($r['status'] === 200 && preg_match('/^DEM-\d{4}-\d{5}$/', (string)($app['number'] ?? '')) === 1, 'draft created (DEM-YYYY-NNNNN)', short($r['json']));
    $applicationId = (int)substr($app['id'], 4);
    $created['applications'][] = $applicationId;
    ok($app['status']['code'] === 'draft' && $app['canEdit'] === true && $app['canSubmit'] === false, 'draft is editable, not submittable yet');
    ok(count($app['members']) === 3 && $app['members'][0]['ref'] === 'm1', 'members echoed with their refs');
    ok((bool)array_filter($app['missing'], fn($m) => str_contains($m, 'Documents')), 'missing documents listed', short($app['missing']));
    ok(count($app['requiredDocuments']) === 3 * 2 + 3, 'required documents per beneficiary (photo + ID / birth certificate + optional vaccination)', (string)count($app['requiredDocuments']));
    $estimate = $app['estimate'];
    ok(is_array($estimate) && $estimate['final'] === false && count($estimate['members']) === 3, 'estimate computed');
    ok(!str_contains($r['body'], 'level3Rate') && !str_contains($r['body'], '"families"'), 'no matrix detail in the application JSON');
    if ($matrixLoaded) {
        ok($estimate['members'][0]['surchargeRate'] > 0 && count($estimate['members'][0]['surcharges']) >= 2, 'smoker with hypertension carries surcharges');
        ok($estimate['members'][1]['surchargeRate'] === 0, 'spouse without declared condition has no surcharge');
        ok(in_array($estimate['decision'], ['surcharge', 'review'], true), 'decision surcharge (or review)', $estimate['decision']);
    } else {
        ok($estimate['decision'] === 'review', 'matrix not loaded → review');
    }
    $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $questionnaire['declaration']['version'], 'acceptedDeclaration' => true], $token);
    ok($r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'incomplete' && str_contains($r['json']['error']['fields']['missing'] ?? '', 'Documents'), 'submit while incomplete → 422 incomplete');

    step('Documents');
    $jpeg = tinyJpeg();
    $docs = [];
    foreach (['m1' => 'identity', 'm2' => 'identity', 'm3' => 'birth_certificate'] as $ref => $kind) {
        $d = attach($token, $ref, 'photo', "photo-$ref.jpg", 'image/jpeg', $jpeg);
        ok($d['status'] === 201 && preg_match('/^doc_\d+$/', (string)($d['json']['id'] ?? '')) === 1, "photo of $ref", short($d['json']));
        $d = attach($token, $ref, $kind, "$kind-$ref.pdf", 'application/pdf', tinyPdf($kind));
        ok($d['status'] === 201, "$kind of $ref", short($d['json']));
        $docs[] = $d['json']['id'] ?? null;
    }
    $d = attach($token, 'm1', 'photo', 'photo-m1-bis.jpg', 'image/jpeg', $jpeg);
    ok($d['status'] === 201, 'second photo of m1 replaces the first');
    $d = attach($token, 'm3', 'vaccination', 'carnet.pdf', 'application/pdf', tinyPdf('Carnet'));
    ok($d['status'] === 201, 'optional vaccination booklet');
    $r = http('DELETE', '/api/mobile/v1/subscription/application/documents/' . $d['json']['id'], null, $token);
    ok($r['status'] === 204, 'document deleted');
    $u = http('POST', '/api/mobile/v1/uploads', ['fileName' => 'x.txt', 'mimeType' => 'text/plain', 'size' => 3, 'purpose' => 'subscription_document'], $token);
    ok($u['status'] === 422, 'text file refused at upload');
    $r = http('POST', '/api/mobile/v1/subscription/application/documents', ['memberRef' => 'm9', 'kind' => 'photo', 'uploadId' => 'nope'], $token);
    ok($r['status'] === 422, 'unknown upload → 422');
    $app = http('GET', '/api/mobile/v1/subscription/application', null, $token)['json']['application'];
    ok(count($app['documents']) === 6, 'six documents (photo replaced, vaccination deleted)', (string)count($app['documents']));
    ok($app['missing'] === [] && $app['canSubmit'] === true, 'complete: canSubmit', short($app['missing']));
    $stored = $pdo->prepare('SELECT path FROM sub_application_documents WHERE application_id = ? LIMIT 1');
    $stored->execute([$applicationId]);
    $blob = (string)@file_get_contents($site . '/storage/' . $stored->fetchColumn());
    ok(str_starts_with($blob, 'V1') && !str_contains($blob, 'JFIF') && !str_contains($blob, '%PDF'), 'documents stored encrypted');

    step('Submit');
    $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => 'DECL-OLD', 'acceptedDeclaration' => true], $token);
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['declarationVersion']), 'outdated declaration → 422');
    $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $questionnaire['declaration']['version'], 'acceptedDeclaration' => false], $token);
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['acceptedDeclaration']), 'declaration not accepted → 422');
    $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $questionnaire['declaration']['version'], 'acceptedDeclaration' => true], $token);
    $app = $r['json'];
    ok($r['status'] === 200 && $app['status']['code'] === 'submitted' && $app['canEdit'] === false && $app['submittedAt'] !== null, 'submitted', short($r['json']));
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => $members], $token);
    ok($r['status'] === 409 && ($r['json']['error']['code'] ?? '') === 'not_editable', 'no edit after submission → 409 not_editable');
    $row = $service->find($applicationId);
    ok($row['declaration_version'] === $questionnaire['declaration']['version'] && $row['questionnaire_version'] === $questionnaire['version'], 'declaration and questionnaire versions stored');
    ok(is_array($row['assessment']) && count($row['assessment']['members']) === 3, 'staff assessment stored');

    step('Staff: decision preview and approval (service used by the back-office API)');
    $view = $service->staffView($applicationId);
    ok($view['canDecide'] === true && count($view['documents']) === 6 && count($view['members']) === 3, 'staff view: members, documents, decision allowed');
    $preview = $service->preview($applicationId, ['members' => ['m1' => ['extraRate' => 5]]]);
    ok($preview['estimate']['final'] === true && $preview['estimate']['members'][0]['surchargeRate'] === $preview['assessment']['members'][0]['surchargeRate'], 'live preview with an extra rate');
    $staffMember = $service->documentFile((int)substr((string)$docs[0], 4));
    ok($staffMember !== null && str_starts_with($staffMember['content'], '%PDF'), 'staff can download a decrypted document');
    $approved = $service->approve($applicationId, ['members' => ['m1' => ['extraRate' => 5]]], 'Bienvenue (test).', null);
    ok($approved['status'] === 'approved' && (int)$approved['policy_id'] > 0, 'approved: contract created');
    $policyId = (int)$approved['policy_id'];
    $app = http('GET', '/api/mobile/v1/subscription/application', null, $token)['json']['application'];
    ok($app['status']['code'] === 'approved' && $app['estimate']['final'] === true, 'app sees the final estimate');
    ok(($app['policy']['id'] ?? '') === "pol_$policyId" && $app['policy']['status']['code'] === 'pending_payment' && $app['policy']['amountDue'] === $approved['total_premium'], 'policy pending_payment with amount due', short($app['policy']));
    ok(preg_match('/^ASP-\d{4}-\d{6}$/', (string)$app['policy']['number']) === 1, 'contract number ASP-YYYY-NNNNNN', (string)$app['policy']['number']);
    ok(str_contains((string)$app['policy']['paymentLinkSentTo'], '***@example.test'), 'masked payment-link recipient');
    ok(($app['message']['text'] ?? '') === 'Bienvenue (test).', 'approval note shown');
    $link = paymentLinkFromMail($pdo, $applicationId);
    ok($link !== null && str_starts_with($link, $base . '/assurplus/paiement/'), 'payment link in the approval e-mail');
    $page = http('GET', (string)$link);
    ok($page['status'] === 200 && str_contains($page['body'], $app['policy']['number']) && str_contains($page['body'], 'MODE TEST'), 'payment-link page (test-mode banner)');

    step('Payment in the app (test checkout) → activation');
    $r = http('POST', '/api/mobile/v1/payments', ['policyId' => "pol_$policyId", 'method' => 'wave', 'phone' => '+221770000001', 'purpose' => 'subscription', 'returnURL' => 'https://evil.example/x'], $token);
    ok($r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'invalid_return_url', 'foreign return URL refused');
    $r = http('POST', '/api/mobile/v1/payments', ['policyId' => "pol_$policyId", 'method' => 'wave', 'phone' => '+221770000001', 'purpose' => 'subscription', 'returnURL' => 'assurplus://payments/return'], $token);
    ok($r['status'] === 201 && !empty($r['json']['checkoutURL']), 'POST payments → checkout URL', short($r['json']));
    $payment = $r['json'];
    $checkout = http('GET', $payment['checkoutURL']);
    ok($checkout['status'] === 200 && str_contains($checkout['body'], 'Simuler un paiement réussi'), 'test checkout page');
    parse_str((string)parse_url($payment['checkoutURL'], PHP_URL_QUERY), $query);
    $submit = http('POST', (string)strtok($payment['checkoutURL'], '?'), ['__form' => true, 'token' => $query['token'], 'outcome' => 'succeeded']);
    ok($submit['status'] === 303 && ($submit['headers']['location'] ?? '') === 'assurplus://payments/return', 'checkout success redirects to the app', $submit['status'] . ' ' . ($submit['headers']['location'] ?? ''));
    $r = http('GET', '/api/mobile/v1/payments/' . $payment['id'], null, $token);
    ok(($r['json']['status']['code'] ?? '') === 'succeeded', 'payment succeeded');
    $r = http('GET', '/api/mobile/v1/me', null, $token);
    $me = $r['json'];
    ok($me['hasActivePolicy'] === true && preg_match('/^ASP-\d{6}$/', (string)$me['memberNumber']) === 1, 'Me: member number after activation', (string)$me['memberNumber']);
    ok($me['memberNumber'] === sprintf('ASP-%06d', $created['adherents'][0]), 'member number = prefix + adherent id on 6 digits');
    $memberSet = ['policy.view', 'card.view', 'claims.view', 'claims.create', 'family.view', 'vault.view', 'vault.manage',
        'payments.view', 'profile.edit'];
    ok(!array_diff($memberSet, $me['permissions']) && count($me['permissions']) === count($memberSet), 'member permissions once active (DESIGN §5.7)', short($me['permissions']));
    $r = http('GET', '/api/mobile/v1/me/card', null, $token);
    $cards = $r['json']['beneficiaries'] ?? [];
    ok($r['status'] === 200 && count($cards) === 3, 'card: 3 beneficiaries', short($r['json']));
    $numbers = array_column($cards, 'memberNumber');
    ok(count(array_unique($numbers)) === 3 && !array_filter($numbers, fn($n) => !preg_match('/^ASP-\d{6}$/', (string)$n)), 'each beneficiary has its own member number', short($numbers));
    ok(!array_filter($cards, fn($c) => $c['policyNumber'] !== $app['policy']['number']), 'cards carry the contract number');
    $r = http('GET', '/api/mobile/v1/dependents', null, $token);
    $dependents = $r['json']['dependents'] ?? [];
    ok($r['status'] === 200 && count($dependents) === 2 && $dependents[0]['relation'] === 'spouse' && $dependents[1]['relation'] === 'child', 'dependents: spouse and child', short($r['json']));
    foreach ($dependents as $d) $created['adherents'][] = (int)substr($d['id'], 4);
    $child = $dependents[1];
    $dbRows = $pdo->prepare('SELECT a.categorie, a.plafond_annuel, a.statut, l.relation FROM adherents a JOIN adherent_links l ON l.dependent_id = a.id WHERE a.id = ?');
    $dbRows->execute([(int)substr($child['id'], 4)]);
    $dbRow = $dbRows->fetch();
    ok($dbRow['categorie'] === 'enfant' && $dbRow['relation'] === 'child' && $dbRow['statut'] === 'actif', 'child created as adherent (enfant) with adherent_links');
    ok((int)$dbRow['plafond_annuel'] === (int)($product['annualLimit'] ?? 0), 'plafond_annuel = formula annual limit');
    $principalRow = $pdo->prepare('SELECT statut, categorie, plafond_annuel FROM adherents WHERE id = ?');
    $principalRow->execute([$created['adherents'][0]]);
    $principalRow = $principalRow->fetch();
    ok($principalRow['statut'] === 'actif' && $principalRow['categorie'] === 'titulaire', 'principal active (titulaire)');
    $r = http('GET', "/api/mobile/v1/policies/pol_$policyId", null, $token);
    $detail = $r['json'];
    ok($r['status'] === 200 && $detail['summary']['status']['code'] === 'active' && count($detail['members']) === 3, 'policy detail: active, 3 members');
    ok(count($detail['waitingPeriods']) === 4 && str_contains($detail['waitingPeriods'][0], "jusqu'au"), 'waiting periods with end dates', short($detail['waitingPeriods']));
    $invoice = http('GET', "/api/mobile/v1/policies/pol_$policyId/invoice.pdf", null, $token);
    ok($invoice['status'] === 200 && str_starts_with($invoice['body'], '%PDF-') && str_contains($invoice['body'], '%%EOF'), 'invoice.pdf is a PDF');
    $conditions = http('GET', "/api/mobile/v1/policies/pol_$policyId/conditions.pdf", null, $token);
    ok($conditions['status'] === 200 && str_starts_with($conditions['body'], '%PDF-'), 'conditions.pdf is a PDF');
    $inv = $pdo->prepare('SELECT number, pdf_path, contract_pdf_path FROM sub_invoices WHERE policy_id = ?');
    $inv->execute([$policyId]);
    $inv = $inv->fetch();
    ok($inv && preg_match('/^FAC-\d{4}-\d{5}$/', (string)$inv['number']) === 1 && $inv['pdf_path'] && $inv['contract_pdf_path'], 'invoice FAC-YYYY-NNNNN with stored (encrypted) PDFs');
    $r = http('GET', '/api/mobile/v1/me/dashboard', null, $token);
    ok($r['status'] === 200 && $r['json']['memberNumber'] === $me['memberNumber'] && count($r['json']['dependents']) === 2 && $r['json']['limits'] !== null, 'dashboard: member number, dependants, limits');
    $r = http('GET', '/api/mobile/v1/notifications', null, $token);
    $titles = array_column($r['json']['notifications'] ?? [], 'title');
    ok(in_array('Contrat actif', $titles, true) && in_array('Demande acceptée', $titles, true) && in_array('Demande envoyée', $titles, true), 'notifications: sent, approved, active', short($titles));
    ok(($r['json']['unreadCount'] ?? 0) >= 3, 'unread count');
    http('POST', '/api/mobile/v1/notifications/read-all', [], $token);
    ok((http('GET', '/api/mobile/v1/notifications', null, $token)['json']['unreadCount'] ?? -1) === 0, 'read-all');
    $page = http('GET', (string)$link);
    ok($page['status'] === 200 && str_contains($page['body'], 'déjà payé'), 'payment link now says the contract is paid');
    // Medical-records vault still works through the shared encrypted storage (SecureFiles).
    $vaultPdf = tinyPdf('Ordonnance');
    $u = http('POST', '/api/mobile/v1/uploads', ['fileName' => 'ordonnance.pdf', 'mimeType' => 'application/pdf', 'size' => strlen($vaultPdf), 'purpose' => 'vault'], $token);
    http('PATCH', '/api/mobile/v1/uploads/' . $u['json']['uploadId'], $vaultPdf, $token, ['Upload-Offset: 0', 'Content-Type: application/octet-stream'], true);
    $v = http('POST', '/api/mobile/v1/vault/documents', ['category' => 'prescription', 'title' => 'Ordonnance test', 'uploadId' => $u['json']['uploadId']], $token);
    $file = http('GET', '/api/mobile/v1/vault/documents/' . ($v['json']['id'] ?? 'x') . '/file', null, $token);
    ok($v['status'] === 201 && $file['body'] === $vaultPdf, 'vault document round trip (encrypted at rest)');
    ok(http('DELETE', '/api/mobile/v1/vault/documents/' . ($v['json']['id'] ?? 'x'), null, $token)['status'] === 204, 'vault document deleted');
    $app = http('GET', '/api/mobile/v1/subscription/application', null, $token)['json']['application'];
    ok($app['status']['code'] === 'active' && $app['policy']['status']['code'] === 'active', 'application active');

    step('Claim of a dependant inside a waiting period');
    $r = http('POST', '/api/mobile/v1/claims', ['typeCode' => 'optique', 'beneficiaryId' => $child['id']], $token);
    ok($r['status'] === 201 && $r['json']['beneficiaryId'] === $child['id'], 'claim draft for the child', short($r['json']));
    $draft = $r['json']['id'];
    $r = http('PATCH', "/api/mobile/v1/claims/$draft", ['fields' => ['date' => date('Y-m-d'), 'total' => '15000', 'provider' => 'Opticien fictif'], 'lines' => []], $token);
    ok($r['status'] === 200 && $r['json']['beneficiaryId'] === $child['id'], 'beneficiary kept after editing the draft');
    $u = http('POST', '/api/mobile/v1/uploads', ['fileName' => 'facture.pdf', 'mimeType' => 'application/pdf', 'size' => strlen($pdf = tinyPdf('Facture')), 'purpose' => 'claim'], $token);
    http('PATCH', '/api/mobile/v1/uploads/' . $u['json']['uploadId'], $pdf, $token, ['Upload-Offset: 0', 'Content-Type: application/octet-stream'], true);
    http('POST', "/api/mobile/v1/claims/$draft/documents", ['uploadId' => $u['json']['uploadId']], $token);
    $r = http('POST', "/api/mobile/v1/claims/$draft/submit", [], $token);
    ok($r['status'] === 200 && $r['json']['beneficiaryId'] === $child['id'] && $r['json']['beneficiaryName'] === 'Fatou Testeur', 'claim submitted for the child', short($r['json']));
    $claim = $pdo->prepare('SELECT adherent_id, motif FROM remboursements WHERE id = ?');
    $claim->execute([(int)substr($r['json']['id'], 1)]);
    $claim = $claim->fetch();
    ok((int)$claim['adherent_id'] === (int)substr($child['id'], 4), 'reimbursement recorded for the child');
    ok(str_starts_with((string)$claim['motif'], "[DÉLAI D'ATTENTE] Dans le délai d'attente : Lunetterie"), 'flagged for staff: inside the waiting period', (string)$claim['motif']);
    $r = http('GET', '/api/mobile/v1/claims', null, $token);
    ok(in_array('Fatou Testeur', array_column($r['json'] ?? [], 'beneficiaryName'), true), "the principal sees the child's claim");
    $r = http('POST', '/api/mobile/v1/claims', ['typeCode' => 'consultation', 'beneficiaryId' => 'adh_1'], $token);
    ok($r['status'] === 403, 'claim for someone outside the contract → 403');
    $cover = SubscriptionCoverage::forMember($pdo, (int)substr($child['id'], 4));
    ok($cover !== null && $cover['policyId'] === $policyId && count(SubscriptionCoverage::runningWaitingPeriods($cover, date('Y-m-d'))) === 4,
        'provider eligibility (SubscriptionCoverage): the child is covered, 4 waiting periods running');
    ok(SubscriptionCoverage::waitingPeriodFlag($cover, 'dentaire', date('Y-m-d'), 'Pose de prothèse') !== null
        && SubscriptionCoverage::waitingPeriodFlag($cover, 'dentaire', date('Y-m-d'), 'Détartrage') === null
        && SubscriptionCoverage::waitingPeriodFlag($cover, 'consultation', date('Y-m-d')) === null, 'dental prosthesis flagged, other care not');

    step('Company-plan member unchanged');
    $company = $pdo->prepare("SELECT a.* FROM adherents a JOIN entreprises e ON e.id = a.entreprise_id LEFT JOIN mobile_online_subscribers s ON s.adherent_id = a.id
        WHERE a.org_id = ? AND a.statut = 'actif' AND s.adherent_id IS NULL AND e.raison_sociale <> ? ORDER BY a.id LIMIT 1");
    $company->execute([$orgId, SubscriptionSetup::ONLINE_COMPANY]);
    $company = $company->fetch();
    if ($company) {
        // A session for the test only (no password involved), revoked right after.
        $companyToken = bin2hex(random_bytes(32));
        $pdo->prepare('INSERT INTO mobile_tokens (adherent_id, access_hash, refresh_hash, access_expires_at, refresh_expires_at) VALUES (?, ?, ?, UTC_TIMESTAMP() + INTERVAL 10 MINUTE, UTC_TIMESTAMP() + INTERVAL 10 MINUTE)')
            ->execute([$company['id'], hash('sha256', $companyToken), hash('sha256', bin2hex(random_bytes(32)))]);
        $tokenId = (int)$pdo->lastInsertId();
        try {
            $r = http('GET', '/api/mobile/v1/me', null, $companyToken);
            ok($r['status'] === 200 && $r['json']['memberNumber'] === $company['matricule'] && $r['json']['email'] === null
                && $r['json']['permissions'] === ['policy.view', 'card.view', 'claims.view', 'claims.create', 'vault.view', 'vault.manage'], 'company member: same Me as before', short($r['json']));
            $r = http('GET', '/api/mobile/v1/dependents', null, $companyToken);
            ok($r['json']['dependents'] === [] && str_contains((string)$r['json']['info'], 'entreprise'), 'company member: dependants managed by the employer');
            $r = http('GET', '/api/mobile/v1/notifications', null, $companyToken);
            ok($r['json'] === ['notifications' => [], 'unreadCount' => 0], 'company member: no subscription notifications');
            $r = http('GET', '/api/mobile/v1/subscription/application', null, $companyToken);
            ok($r['status'] === 501, 'company member: no online application (501)');
            $r = http('GET', '/api/mobile/v1/me/card', null, $companyToken);
            ok($r['status'] === 200 && count($r['json']['beneficiaries']) === 1 && $r['json']['beneficiaries'][0]['memberNumber'] === $company['matricule'], 'company member: same card');
            ok(SubscriptionCoverage::forMember($pdo, (int)$company['id']) === null, 'company member: no online cover for providers');
        } finally {
            $pdo->prepare('DELETE FROM mobile_tokens WHERE id = ?')->execute([$tokenId]);
        }
    } else {
        echo "  (no company-plan member in the local database: skipped)\n";
    }

    step('Request information → resubmission → approval → payment through the e-mail link');
    $email2 = "souscription.info.$stamp@example.test";
    $auth2 = register($email2, 'Ibrahima', 'Testeur', 45, 'M');
    $token2 = $auth2['tokens']['accessToken'];
    $created['adherents'][] = (int)substr($auth2['user']['id'], 4);
    $app2 = simpleApplication($token2, $product['id'], 'Ibrahima', 45, 'M');
    $app2Id = (int)substr($app2['id'], 4);
    $created['applications'][] = $app2Id;
    $service->requestInfo($app2Id, 'Merci de joindre une copie lisible de votre pièce d\'identité (test).', null);
    $view = http('GET', '/api/mobile/v1/subscription/application', null, $token2)['json']['application'];
    ok($view['status']['code'] === 'info_requested' && $view['canEdit'] === true && str_contains($view['message']['text'] ?? '', 'pièce d\'identité'), 'info_requested with the staff message');
    $staff2 = $service->staffView($app2Id);
    ok($staff2['canApprove'] === false && $staff2['canDecide'] === false && $staff2['canReject'] === true && $staff2['canRequestInfo'] === false,
        'staff view while information is requested: reject only');
    try {
        $service->approve($app2Id, [], null, null);
        ok(false, 'approval refused while information is requested');
    } catch (SubscriptionException $e) {
        ok($e->status === 409 && $e->errorCode === 'invalid_status', 'approval refused while information is requested (409 invalid_status)');
    }
    $child2 = ['ref' => 'm2', 'relation' => 'child', 'firstName' => 'Nouveau', 'lastName' => 'Testeur', 'birthDate' => birthDate(6), 'gender' => 'M', 'answers' => []];
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['members' => [$view['members'][0], $child2]], $token2);
    ok($r['status'] === 200 && $r['json']['canSubmit'] === false && $r['json']['missing'] !== [], 'the applicant edits: a child without questionnaire is not submittable');
    try {
        $service->approve($app2Id, [], null, null);
        ok(false, 'the unsubmitted edit cannot be approved');
    } catch (SubscriptionException $e) {
        ok($e->status === 409, 'the unsubmitted edit cannot be approved');
    }
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['members' => [$view['members'][0]]], $token2);
    ok($r['status'] === 200 && count($r['json']['members']) === 1, 'child removed again');
    $r = http('PATCH', '/api/mobile/v1/me', ['email' => $email], $token2);
    ok($r['status'] === 409 && ($r['json']['error']['code'] ?? '') === 'email_taken', "PATCH me with another account's e-mail → 409 email_taken");
    $d = attach($token2, 'm1', 'identity', 'cni-2.pdf', 'application/pdf', tinyPdf('CNI 2'));
    ok($d['status'] === 201, 'new document uploaded');
    $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $questionnaire['declaration']['version'], 'acceptedDeclaration' => true], $token2);
    ok($r['status'] === 200 && $r['json']['status']['code'] === 'submitted' && $r['json']['message'] === null, 'resubmitted');
    $service->approve($app2Id, [], null, null);
    $view = http('GET', '/api/mobile/v1/subscription/application', null, $token2)['json']['application'];
    ok(($view['message']['level'] ?? '') === 'success' && str_contains($view['message']['text'] ?? '', 'Réglez votre cotisation'), 'approval without a note: message to pay');
    $link2 = paymentLinkFromMail($pdo, $app2Id);
    ok($link2 !== null, 'payment link e-mailed');
    $form = http('POST', (string)$link2, ['__form' => true, 'method' => 'orange_money', 'phone' => '12']);
    ok($form['status'] === 200 && str_contains($form['body'], 'Numéro de téléphone invalide'), 'link page: invalid phone shown');
    $form = http('POST', (string)$link2, ['__form' => true, 'method' => 'orange_money', 'phone' => '77 000 00 03']);
    $checkoutUrl = $form['headers']['location'] ?? '';
    ok($form['status'] === 303 && str_contains($checkoutUrl, '/checkout?'), 'link page → test checkout', $form['status'] . ' ' . $checkoutUrl);
    parse_str((string)parse_url($checkoutUrl, PHP_URL_QUERY), $query);
    $submit = http('POST', (string)strtok($checkoutUrl, '?'), ['__form' => true, 'token' => $query['token'] ?? '', 'outcome' => 'succeeded']);
    ok($submit['status'] === 303 && ($submit['headers']['location'] ?? '') === $link2 . '/retour', 'checkout returns to the link result page');
    $result = http('GET', $link2 . '/retour');
    ok($result['status'] === 200 && str_contains($result['body'], 'Paiement reçu'), 'result page: payment received, contract active');
    $me2 = http('GET', '/api/mobile/v1/me', null, $token2)['json'];
    ok($me2['hasActivePolicy'] === true && $me2['memberNumber'] === sprintf('ASP-%06d', $created['adherents'][count($created['adherents']) - 1]), 'activated through the e-mail link');
    $view = http('GET', '/api/mobile/v1/subscription/application', null, $token2)['json']['application'];
    ok($view['status']['code'] === 'active' && str_starts_with($view['message']['text'] ?? '', 'Paiement reçu') && str_contains($view['message']['text'], $view['policy']['number'])
        && !str_contains($view['message']['text'], 'Réglez'), 'after payment the message says the contract is active', short($view['message']));
    $view = http('GET', '/api/mobile/v1/subscription/application', null, $token2, ['Accept-Language: en'])['json']['application'];
    ok(str_starts_with($view['message']['text'] ?? '', 'Payment received') && $view['status']['label'] === 'Contract active', 'same message in English');

    step('Rejection');
    $email3 = "souscription.refus.$stamp@example.test";
    $auth3 = register($email3, 'Ndeye', 'Testeur', 33, 'F');
    $token3 = $auth3['tokens']['accessToken'];
    $created['adherents'][] = $adherent3 = (int)substr($auth3['user']['id'], 4);
    $app3 = simpleApplication($token3, $product['id'], 'Ndeye', 33, 'F');
    $app3Id = (int)substr($app3['id'], 4);
    $created['applications'][] = $app3Id;
    // Safety net: an application missing answers (here removed directly in the database) cannot be approved.
    $pdo->prepare("UPDATE sub_applications SET data = JSON_SET(data, '$.members[0].answers', JSON_ARRAY()) WHERE id = ?")->execute([$app3Id]);
    try {
        $service->approve($app3Id, [], null, null);
        ok(false, 'incomplete submitted application cannot be approved');
    } catch (SubscriptionException $e) {
        ok($e->status === 422 && $e->errorCode === 'incomplete' && str_contains($e->fields['missing'] ?? '', 'Questionnaire'), 'incomplete submitted application cannot be approved (422 incomplete)');
    }
    $service->reject($app3Id, 'Dossier non conforme (test).', null);
    $view = http('GET', '/api/mobile/v1/subscription/application', null, $token3)['json']['application'];
    ok($view['status']['code'] === 'rejected' && ($view['message']['level'] ?? '') === 'error' && $view['canEdit'] === false, 'rejected with the reason');
    $titles = array_column(http('GET', '/api/mobile/v1/notifications', null, $token3)['json']['notifications'] ?? [], 'title');
    ok(in_array('Demande refusée', $titles, true), 'rejection notification');
    $r = http('POST', '/api/mobile/v1/subscription/application/cancel', [], $token3);
    ok($r['status'] === 409 && ($r['json']['error']['code'] ?? '') === 'not_cancellable', 'a rejected application cannot be cancelled');

    step('Cancellation, then manual payment recorded by staff');
    $email4 = "souscription.manuel.$stamp@example.test";
    $auth4 = register($email4, 'Ousmane', 'Testeur', 58, 'M');
    $token4 = $auth4['tokens']['accessToken'];
    $created['adherents'][] = (int)substr($auth4['user']['id'], 4);
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id']], $token4);
    ok($r['status'] === 200 && $r['json']['members'][0]['firstName'] === 'Ousmane', 'draft with the principal taken from the account');
    $created['applications'][] = (int)substr($r['json']['id'], 4);
    $r = http('POST', '/api/mobile/v1/subscription/application/cancel', [], $token4);
    ok($r['status'] === 200 && $r['json']['status']['code'] === 'cancelled', 'draft cancelled');
    ok(http('GET', '/api/mobile/v1/subscription/application', null, $token4)['json']['application'] === null, 'no current application after cancellation');
    $limits = array_map('intval', array_column($products, 'maxDependents', 'id'));
    asort($limits);
    $smallId = (string)array_key_first($limits);
    $bigId = (string)array_key_last($limits);
    if ($limits[$smallId] < $limits[$bigId]) {
        $family = [['ref' => 'm1', 'relation' => 'principal']];
        for ($i = 0; $i <= $limits[$smallId]; $i++) {
            $family[] = ['ref' => "c$i", 'relation' => 'child', 'firstName' => "Enfant$i", 'lastName' => 'Testeur', 'birthDate' => birthDate(5), 'gender' => 'M'];
        }
        $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $bigId, 'members' => $family], $token4);
        ok($r['status'] === 200 && count($r['json']['members']) === $limits[$smallId] + 2, sprintf('%d dependants on the formula allowing %d', $limits[$smallId] + 1, $limits[$bigId]), short($r['json']['error'] ?? null));
        $limitsApp = (int)substr((string)($r['json']['id'] ?? 'app_0'), 4);
        $created['applications'][] = $limitsApp;
        $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $smallId], $token4);
        ok($r['status'] === 422 && isset($r['json']['error']['fields']['members']), sprintf('changing only the formula re-checks its limit (%d) → 422 fields.members', $limits[$smallId]));
        ok(http('GET', '/api/mobile/v1/subscription/application', null, $token4)['json']['application']['productId'] === $bigId, 'nothing saved');
        // A limit lowered after the beneficiaries were entered (simulated): the application can no longer be submitted.
        $pdo->prepare('UPDATE sub_applications SET formula_id = ? WHERE id = ?')->execute([(int)substr($smallId, 4), $limitsApp]);
        $view = http('GET', '/api/mobile/v1/subscription/application', null, $token4)['json']['application'];
        ok($view['canSubmit'] === false && (bool)array_filter($view['missing'], fn($m) => str_contains($m, 'au plus ' . $limits[$smallId])), 'requirements re-check the formula limit', short($view['missing'][0] ?? null));
        $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $questionnaire['declaration']['version'], 'acceptedDeclaration' => true], $token4);
        ok($r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'incomplete', 'submit refused over the formula limit');
        ok(http('POST', '/api/mobile/v1/subscription/application/cancel', [], $token4)['status'] === 200, 'over-limit draft cancelled');
    } else {
        echo "  (every formula has the same dependants limit: limit checks skipped)\n";
    }
    $app4 = simpleApplication($token4, $product['id'], 'Ousmane', 58, 'M');
    $app4Id = (int)substr($app4['id'], 4);
    $created['applications'][] = $app4Id;
    ok(in_array('Âge (56–70 ans)', array_column($app4['estimate']['members'][0]['surcharges'], 'label'), true), 'age surcharge for a 58-year-old');
    $approved4 = $service->approve($app4Id, [], null, null);
    $oldLink = paymentLinkFromMail($pdo, $app4Id);
    $service->resendPaymentLink($app4Id, null);
    $newLink = paymentLinkFromMail($pdo, $app4Id);
    ok($oldLink !== null && $newLink !== null && $newLink !== $oldLink, 'payment link re-sent by staff (new token)');
    ok(http('GET', (string)$oldLink)['status'] === 410 && http('GET', (string)$newLink)['status'] === 200, 'the previous link stops working');
    try {
        $service->recordManualPayment($app4Id, 'cash', 'REC-TEST', date('Y-m-d'), (int)$approved4['total_premium'] + 1, null);
        ok(false, 'manual payment with a wrong amount is refused');
    } catch (SubscriptionException $e) {
        ok($e->errorCode === 'invalid_request' && isset($e->fields['amount']), 'manual payment with a wrong amount is refused');
    }
    ok($service->staffView($app4Id)['paymentDateMin'] === date('Y-m-d'), 'payment date allowed from the approval date');
    foreach (['2019-03-01' => 'years before the approval', date('Y-m-d', strtotime('-1 day')) => 'the day before the approval'] as $day => $label) {
        try {
            $service->recordManualPayment($app4Id, 'cash', 'REC-OLD', $day, (int)$approved4['total_premium'], null);
            ok(false, "manual payment dated $label is refused");
        } catch (SubscriptionException $e) {
            ok($e->status === 422 && isset($e->fields['date']), "manual payment dated $label is refused (fields.date)");
        }
    }
    $paid4 = $service->recordManualPayment($app4Id, 'transfer', 'VIR-TEST-1', date('Y-m-d'), (int)$approved4['total_premium'], null);
    ok($paid4['status'] === 'active', 'manual payment activates the contract');
    $r = http('GET', '/api/mobile/v1/payments', null, $token4);
    ok(($r['json'][0]['status']['code'] ?? '') === 'succeeded' && ($r['json'][0]['methodLabel'] ?? '') === 'Virement', 'manual payment listed in the app', short($r['json']));
    $events = array_column($service->events($app4Id), 'event');
    ok(!array_diff(['created', 'submitted', 'approved', 'manual_payment', 'activated'], $events), 'audit trail', short($events));

    step('Concurrent staff / applicant actions (forked processes, own connections, same instant)');
    if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
        echo "  (pcntl / posix not available: skipped)\n";
    } else {
        $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('reg:127.0.0.1', 'reg:::1')")->execute();
        $count = function (string $sql, array $params) use ($pdo): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return (int)$stmt->fetchColumn();
        };
        // Two staff sessions approve the same application.
        $auth5 = register("souscription.course.$stamp@example.test", 'Modou', 'Testeur', 31, 'M');
        $token5 = $auth5['tokens']['accessToken'];
        $created['adherents'][] = $adherent5 = (int)substr($auth5['user']['id'], 4);
        $app5Id = (int)substr(simpleApplication($token5, $product['id'], 'Modou', 31, 'M')['id'], 4);
        $created['applications'][] = $app5Id;
        $results = race([fn($p, $s) => $s->approve($app5Id, [], null, null)['status'], fn($p, $s) => $s->approve($app5Id, [], null, null)['status']]);
        sort($results);
        ok($results === ['409: invalid_status', 'approved'], 'two approvals at once: one succeeds, the other gets 409', short($results));
        ok($count('SELECT COUNT(*) FROM mobile_policies WHERE adherent_id = ?', [$adherent5]) === 1, 'a single contract');
        ok($count("SELECT COUNT(*) FROM sub_mail_log WHERE application_id = ? AND event = 'application_approved'", [$app5Id]) === 1
            && $count("SELECT COUNT(*) FROM sub_application_events WHERE application_id = ? AND event = 'approved'", [$app5Id]) === 1, 'one approval e-mail, one approval event');
        // Two staff sessions record the same manual payment (double click).
        $due5 = (int)$service->find($app5Id)['total_premium'];
        $results = race([fn($p, $s) => $s->recordManualPayment($app5Id, 'cash', 'REC-A', date('Y-m-d'), $due5, null)['status'],
            fn($p, $s) => $s->recordManualPayment($app5Id, 'cash', 'REC-B', date('Y-m-d'), $due5, null)['status']]);
        sort($results);
        ok($results === ['409: already_paid', 'active'], 'two manual payments at once: one recorded, the other gets 409', short($results));
        $policy5 = (int)$service->find($app5Id)['policy_id'];
        ok($count("SELECT COUNT(*) FROM mobile_payments WHERE policy_id = ? AND status = 'succeeded'", [$policy5]) === 1
            && $count('SELECT COUNT(*) FROM sub_invoices WHERE policy_id = ?', [$policy5]) === 1
            && $count("SELECT COUNT(*) FROM sub_application_events WHERE application_id = ? AND event = 'manual_payment'", [$app5Id]) === 1,
            'one succeeded payment, one invoice, one manual-payment event (premium counted once in the S/P)');
        foreach ($pdo->query("SELECT dependent_id FROM adherent_links WHERE policy_id = $policy5")->fetchAll(PDO::FETCH_COLUMN) as $d) $created['adherents'][] = (int)$d;

        // Staff approve while the applicant cancels.
        $auth6 = register("souscription.annule.$stamp@example.test", 'Awa', 'Testeur', 29, 'F');
        $token6 = $auth6['tokens']['accessToken'];
        $created['adherents'][] = $adherent6 = (int)substr($auth6['user']['id'], 4);
        $app6Id = (int)substr(simpleApplication($token6, $product['id'], 'Awa', 29, 'F')['id'], 4);
        $created['applications'][] = $app6Id;
        [$approveResult, $cancelResult] = race([fn($p, $s) => $s->approve($app6Id, [], null, null)['status'],
            fn($p, $s) => (string)http('POST', '/api/mobile/v1/subscription/application/cancel', [], $token6)['status']]);
        $final = $service->find($app6Id)['status'];
        $policies6 = $count('SELECT COUNT(*) FROM mobile_policies WHERE adherent_id = ?', [$adherent6]);
        $approvedFirst = $approveResult === 'approved' && $cancelResult === '409' && $final === 'approved' && $policies6 === 1;
        $cancelledFirst = $approveResult === '409: invalid_status' && $cancelResult === '200' && $final === 'cancelled' && $policies6 === 0;
        ok($approvedFirst || $cancelledFirst, 'approval and cancellation at once: exactly one wins', short([$approveResult, $cancelResult, $final, $policies6]));

        // A checkout that succeeds after the contract was paid by another payment (two pending payments): not counted twice.
        $auth7 = register("souscription.double.$stamp@example.test", 'Saliou', 'Testeur', 33, 'M');
        $token7 = $auth7['tokens']['accessToken'];
        $created['adherents'][] = (int)substr($auth7['user']['id'], 4);
        $app7Id = (int)substr(simpleApplication($token7, $product['id'], 'Saliou', 33, 'M')['id'], 4);
        $created['applications'][] = $app7Id;
        $policy7 = (int)$service->approve($app7Id, [], null, null)['policy_id'];
        $first = http('POST', '/api/mobile/v1/payments', ['policyId' => "pol_$policy7", 'method' => 'card', 'purpose' => 'subscription', 'returnURL' => 'assurplus://payments/return'], $token7)['json'];
        $second = http('POST', '/api/mobile/v1/payments', ['policyId' => "pol_$policy7", 'method' => 'card', 'purpose' => 'subscription', 'returnURL' => 'assurplus://payments/return'], $token7)['json'];
        // Both pending at once (the second creation cancelled the first: reopened here, as two devices racing would leave them).
        $pdo->prepare("UPDATE mobile_payments SET status = 'pending' WHERE id = ?")->execute([(int)substr($first['id'], 4)]);
        foreach ([$second, $first] as $p) {
            parse_str((string)parse_url($p['checkoutURL'], PHP_URL_QUERY), $query);
            http('POST', (string)strtok($p['checkoutURL'], '?'), ['__form' => true, 'token' => $query['token'], 'outcome' => 'succeeded']);
        }
        $statuses = [http('GET', '/api/mobile/v1/payments/' . $second['id'], null, $token7)['json']['status']['code'] ?? '',
            http('GET', '/api/mobile/v1/payments/' . $first['id'], null, $token7)['json']['status']['code'] ?? ''];
        ok($statuses === ['succeeded', 'cancelled'] && $count("SELECT COUNT(*) FROM mobile_payments WHERE policy_id = ? AND status = 'succeeded'", [$policy7]) === 1,
            'second checkout after the contract is paid: cancelled, one succeeded payment', short($statuses));
        ok($service->find($app7Id)['status'] === 'active', 'contract active (once)');
    }

    step('E-mails (DESIGN §6) and mail log');
    $log = $pdo->prepare('SELECT application_id, event, status, file, recipient FROM sub_mail_log WHERE application_id IN (' . implode(',', array_fill(0, count($created['applications']), '?')) . ')');
    $log->execute($created['applications']);
    $log = $log->fetchAll();
    $events = array_unique(array_column($log, 'event'));
    foreach (['application_submitted', 'application_submitted_staff', 'information_requested', 'application_approved', 'application_rejected', 'payment_received', 'contract_activated_insurer'] as $event) {
        ok(in_array($event, $events, true), "mail log: $event");
    }
    $bad = array_filter($log, fn($l) => !in_array($l['status'], ['logged', 'skipped'], true));
    ok(!$bad, 'every e-mail logged (MAIL_TRANSPORT=log)', short(array_values($bad)));
    $received = array_values(array_filter($log, fn($l) => $l['event'] === 'payment_received' && (int)$l['application_id'] === $applicationId))[0] ?? null;
    $eml = $received && $received['file'] ? (string)@file_get_contents("$site/storage/mail/{$received['file']}") : '';
    ok(substr_count($eml, 'Content-Type: application/pdf') === 2, 'payment_received carries the invoice and the contract PDFs');
    ok(str_contains(mailText("$site/storage/mail/{$received['file']}"), $me['memberNumber']), 'payment_received lists the member numbers');
    ok($received['recipient'] === $email, 'sent to the applicant');

    step('Account deletion of the rejected applicant');
    $pdo->prepare('INSERT INTO mobile_deletion_requests (adherent_id, reason) VALUES (?, ?)')->execute([$adherent3, 'test']);
    $requestId = (int)$pdo->lastInsertId();
    $deletion = new AccountDeletion($pdo, $site);
    $preview = $deletion->preview($adherent3);
    ok(($preview['tables']['sub_applications'] ?? 0) === 1 && ($preview['tables']['sub_application_documents'] ?? 0) >= 2, 'preview lists the rejected application and its documents', short($preview['tables']));
    ok(($preview['anonymise'] ?? false) === true && ($preview['tables']['adherents'] ?? 0) === 1 && ($preview['tables']['adherent_contacts'] ?? 0) === 1,
        'preview: applicant without contract → identity anonymised, e-mail and address deleted');
    $deletion->process($requestId, $adherent3);
    $left = $pdo->prepare('SELECT (SELECT COUNT(*) FROM sub_applications WHERE adherent_id = ?) + (SELECT COUNT(*) FROM sub_notifications WHERE adherent_id = ?) + (SELECT COUNT(*) FROM sub_mail_log WHERE adherent_id = ?)');
    $left->execute([$adherent3, $adherent3, $adherent3]);
    ok((int)$left->fetchColumn() === 0, 'application, notifications and mail log of the member deleted');
    $row = $pdo->prepare('SELECT nom, prenom, date_naissance, telephone, login, password_hash, statut,
            (SELECT COUNT(*) FROM adherent_contacts WHERE adherent_id = a.id) AS contacts, (SELECT COUNT(*) FROM mobile_online_subscribers WHERE adherent_id = a.id) AS online
        FROM adherents a WHERE id = ?');
    $row->execute([$adherent3]);
    $row = $row->fetch();
    ok($row['prenom'] === '' && !str_contains((string)$row['nom'], 'Testeur') && $row['date_naissance'] === null && $row['telephone'] === null && $row['login'] === null
        && $row['password_hash'] === null && $row['statut'] === 'inactif', 'identity anonymised (names, birth date, phone, login), account inactive');
    ok((int)$row['contacts'] === 0 && (int)$row['online'] === 0, 'e-mail / address and online-subscriber row deleted');
    $r = http('POST', '/api/mobile/v1/auth/register', ['firstName' => 'Ndeye', 'lastName' => 'Testeur', 'birthDate' => birthDate(33), 'gender' => 'F', 'email' => $email3,
        'phone' => '77 000 00 04', 'password' => 'Test-password-123', 'cguVersion' => 'CGU-TEST']);
    if ($r['status'] === 201) $created['adherents'][] = (int)substr($r['json']['user']['id'], 4);
    ok($r['status'] === 201, 'the e-mail can be used again for a new account', short($r['json']['error'] ?? null));
    $kept = $deletion->preview($created['adherents'][0]);
    ok(($kept['tables']['sub_applications'] ?? -1) === 0 && ($kept['anonymise'] ?? true) === false && ($kept['tables']['adherents'] ?? -1) === 0,
        'member with a contract: application and identity kept');
} catch (Throwable $e) {
    $failures[] = 'aborted: ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    echo "  ABORT " . $e->getMessage() . "\n";
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (!$keep) {
        step('Cleanup (data created by this test)');
        try {
            cleanup($pdo, $site, $created);
            echo "  removed " . count($created['adherents']) . " member(s) and " . count($created['applications']) . " application(s)\n";
        } catch (Throwable $e) {
            echo "  cleanup failed: " . $e->getMessage() . "\n";
            $failures[] = 'cleanup: ' . $e->getMessage();
        }
    } else {
        echo "\n(--keep: test data kept; members " . implode(', ', $created['adherents']) . ")\n";
    }
}

function cleanup(PDO $pdo, string $site, array $created): void
{
    $ids = array_values(array_unique(array_map('intval', $created['adherents'])));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        // Dependants created at activation of the principals' contracts.
        $stmt = $pdo->prepare("SELECT dependent_id FROM adherent_links WHERE principal_id IN ($in)");
        $stmt->execute($ids);
        $ids = array_values(array_unique([...$ids, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))]));
        $in = implode(',', array_fill(0, count($ids), '?'));
    }
    $apps = [];
    if ($ids) {
        $stmt = $pdo->prepare("SELECT id FROM sub_applications WHERE adherent_id IN ($in)");
        $stmt->execute($ids);
        $apps = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    $apps = array_values(array_unique([...$apps, ...array_map('intval', $created['applications'])]));
    $files = [];
    if ($apps) {
        $ain = implode(',', array_fill(0, count($apps), '?'));
        foreach (["SELECT path FROM sub_application_documents WHERE application_id IN ($ain)", "SELECT pdf_path FROM sub_invoices WHERE application_id IN ($ain)",
                     "SELECT contract_pdf_path FROM sub_invoices WHERE application_id IN ($ain)"] as $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($apps);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $p) if ($p) $files[] = "$site/storage/$p";
        }
        $stmt = $pdo->prepare("SELECT file FROM sub_mail_log WHERE application_id IN ($ain) AND file IS NOT NULL");
        $stmt->execute($apps);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $f) $files[] = "$site/storage/mail/$f";
        foreach (['sub_application_documents', 'sub_application_events', 'sub_payment_links', 'sub_invoices', 'sub_mail_log'] as $table) {
            $pdo->prepare("DELETE FROM $table WHERE application_id IN ($ain)")->execute($apps);
        }
        $pdo->prepare("DELETE FROM sub_applications WHERE id IN ($ain)")->execute($apps);
    }
    if ($ids) {
        $stmt = $pdo->prepare("SELECT chemin FROM remboursement_documents d JOIN remboursements r ON r.id = d.remboursement_id WHERE r.adherent_id IN ($in)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $p) $files[] = "$site/storage/uploads/$p";
        $stmt = $pdo->prepare("SELECT path FROM mobile_vault_documents WHERE adherent_id IN ($in)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $p) $files[] = "$site/storage/uploads/$p";
        $stmt = $pdo->prepare("SELECT id FROM mobile_uploads WHERE adherent_id IN ($in)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $u) $files[] = "$site/storage/uploads/mobile-tmp/" . preg_replace('/[^a-f0-9]/', '', $u) . '.part';
        $pdo->prepare("DELETE d FROM remboursement_documents d JOIN remboursements r ON r.id = d.remboursement_id WHERE r.adherent_id IN ($in)")->execute($ids);
        $pdo->prepare("DELETE FROM remboursements WHERE adherent_id IN ($in)")->execute($ids);
        $pdo->prepare("DELETE FROM sub_notifications WHERE adherent_id IN ($in)")->execute($ids);
        $pdo->prepare("DELETE FROM sub_mail_log WHERE adherent_id IN ($in)")->execute($ids);
        foreach (['mobile_payments', 'mobile_policies', 'mobile_tokens', 'mobile_qr_tokens', 'mobile_uploads', 'mobile_preferences', 'mobile_claim_drafts',
                     'mobile_deletion_requests', 'mobile_online_subscribers', 'mobile_devices', 'mobile_feedback', 'mobile_vault_documents'] as $table) {
            $pdo->prepare("DELETE FROM $table WHERE adherent_id IN ($in)")->execute($ids);
        }
        $pdo->prepare("DELETE FROM adherent_links WHERE dependent_id IN ($in) OR principal_id IN ($in)")->execute([...$ids, ...$ids]);
        $pdo->prepare("DELETE FROM adherent_contacts WHERE adherent_id IN ($in)")->execute($ids);
        $pdo->prepare("DELETE FROM adherents WHERE id IN ($in)")->execute($ids);
    }
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('reg:127.0.0.1', 'reg:::1')")->execute();
    foreach (array_unique($files) as $file) {
        if (is_file($file)) @unlink($file);
    }
}

$count = count($failures);
echo "\n" . ($count === 0 ? "PASS" : "FAIL") . ": $passed check(s) passed, $count failed\n";
foreach ($failures as $failure) echo "  - $failure\n";
if ($count) echo "Server log: $serverLog\n";
exit($count === 0 ? 0 : 1);
