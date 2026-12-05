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
 *    dependants, PDFs, notifications, claims of a dependant inside a waiting period, the claim lines of the contract
 *    (lookupBareme() of src/bootstrap.php, run in a separate PHP process: the line of the subscribed formula, compared
 *    with the database; then a fictional schedule and family limit set on this test contract's snapshot only, with
 *    synthetic prises en charge PEC-FLOW-TEST-* in contract years 1 to 3 (family limit per contract year,
 *    calculerConsommationActe() leaving out the prise en charge being edited, consumption per maternité sous-type),
 *    all removed and the snapshot restored), company-plan members unchanged,
 *    request-info and reject paths, cancellation, contact details (PATCH me), formula limits, English labels,
 *    concurrent staff / applicant actions (forked processes, when pcntl is available), account deletion, and checks
 *    the mail log for every DESIGN §6 event;
 * 4. deletes what it created (fictional people, e-mails @example.test) unless --keep is given.
 *
 * Never prints the insurer's rates or amounts. Exit code 0 when every check passes.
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

/**
 * Calls a function of the site (src/bootstrap.php: lookupBareme, calculerConsommationActe…) in a separate PHP process
 * with the test environment, as the claim endpoints do. Returns {ok, result, stderr}: stderr holds any PHP warning
 * or error_log() line (onlineContractBareme() logs the errors it swallows).
 */
function siteCall(string $function, array $args): array
{
    global $site, $env;
    $sessions = sys_get_temp_dir() . '/ikarange-test-sessions-' . getmypid();
    @mkdir($sessions, 0700, true);
    $code = 'chdir($argv[1]); require "src/bootstrap.php"; $in = json_decode($argv[2], true);'
        . ' echo json_encode(["result" => $in["function"](...$in["args"])], JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);';
    $proc = proc_open(['php', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting=-1', '-d', "session.save_path=$sessions",
        '-r', $code, '--', $site, json_encode(['function' => $function, 'args' => $args], JSON_UNESCAPED_UNICODE)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $site, array_merge(getenv(), $env));
    if (!is_resource($proc)) return ['ok' => false, 'result' => null, 'stderr' => 'cannot start php'];
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    foreach (glob("$sessions/sess_*") ?: [] as $file) @unlink($file);
    @rmdir($sessions);
    $json = json_decode($out, true);
    return ['ok' => $exit === 0 && is_array($json) && array_key_exists('result', $json), 'result' => is_array($json) ? ($json['result'] ?? null) : null, 'stderr' => trim($err)];
}

/** The legacy company barème row (the query lookupBareme() ran before online contracts), JSON-normalized, without timestamps. */
function legacyBareme(PDO $pdo, int $adherentId, int $orgId, string $typeActe, string $sousTypeActe = ''): ?array
{
    $stmt = $pdo->prepare('SELECT b.* FROM baremes b JOIN adherents a ON a.entreprise_id = b.entreprise_id AND a.org_id = b.org_id
                           WHERE a.id = ? AND a.org_id = ? AND b.type_acte = ? AND b.is_active = 1');
    $stmt->execute([$adherentId, $orgId, $sousTypeActe ?: $typeActe]);
    $row = $stmt->fetch();
    if (!$row && $sousTypeActe) {
        $stmt->execute([$adherentId, $orgId, $typeActe]);
        $row = $stmt->fetch();
    }
    return $row ? withoutTimestamps(json_decode(json_encode($row, JSON_PRESERVE_ZERO_FRACTION), true)) : null;
}

/** A barème row without created_at / updated_at (two connections may not share the same session time zone). */
function withoutTimestamps(?array $row): ?array
{
    if ($row === null) return null;
    unset($row['created_at'], $row['updated_at']);
    return $row;
}

/**
 * Claim lines a contract on this formula must apply (DESIGN §9), computed from the formula as stored: guarantees with
 * a type of care (first line per type), rate of the contract when the line has none, no period without a ceiling.
 */
function claimLines(array $guarantees, int $coverageRate): array
{
    $lines = [];
    foreach ($guarantees as $g) {
        $type = $g['typeActe'] ?? null;
        if ($type === null || $type === '' || isset($lines[$type])) continue;
        $ceiling = $g['ceiling'] ?? null;
        $lines[$type] = ['typeActe' => $type, 'label' => $g['label'], 'rate' => $g['rate'] ?? $coverageRate, 'ceiling' => $ceiling,
            'ceilingPeriod' => $ceiling !== null ? ($g['ceilingPeriod'] ?? null) : null];
    }
    return array_values($lines);
}

/** Rows with their keys sorted (compares lists of lines whatever the key order). */
function keySorted(mixed $rows): mixed
{
    if (!is_array($rows)) return $rows;
    return array_map(function ($row) {
        if (is_array($row)) ksort($row);
        return $row;
    }, array_values($rows));
}

/** [type_acte, sous_type_acte] of a schedule type, as a prise en charge carries it (maternité sous-types). */
function careType(string $typeActe): array
{
    return in_array($typeActe, ['maternite_simple', 'maternite_multiple', 'maternite_chirurgicale', 'maternite_suivi'], true) ? ['maternite', $typeActe] : [$typeActe, ''];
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
    // Staff review is exercised with instant approval off; it is switched back on for its own check below.
    $autoApproveRow = $pdo->prepare("SELECT value FROM sub_settings WHERE org_id = ? AND setting = 'autoApprove'");
    $autoApproveRow->execute([$orgId]);
    $savedAutoApprove = $autoApproveRow->fetchColumn();
    $setAutoApprove = fn(bool $on) => $pdo->prepare("INSERT INTO sub_settings (org_id, setting, value) VALUES (?, 'autoApprove', ?) ON DUPLICATE KEY UPDATE value = VALUES(value)")
        ->execute([$orgId, $on ? 'true' : 'false']);
    $setAutoApprove(false);
    // Beneficiary rules changed by a check below (restored in finally).
    $savedRules = [];
    foreach (['maxSpouses', 'adultAge', 'medicalCases', 'medicalSurchargeRate', 'biometrics', 'documentRules', 'payBeforeReview'] as $key) {
        $stmt = $pdo->prepare('SELECT value FROM sub_settings WHERE org_id = ? AND setting = ?');
        $stmt->execute([$orgId, $key]);
        $savedRules[$key] = $stmt->fetchColumn();
    }
    $setRule = fn(string $key, int $value) => (new SubscriptionSettings($pdo, $orgId))->set($key, $value);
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
    ok(($questionnaire['rules']['maxSpouses'] ?? null) === (new SubscriptionSettings($pdo, $orgId))->get('maxSpouses')
        && ($questionnaire['adultAge'] ?? null) === (new SubscriptionSettings($pdo, $orgId))->get('adultAge'), 'questionnaire: rules.maxSpouses and adultAge from the settings');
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
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['members']), 'duplicate ref → 422 fields.members');
    // Polygamous households: several spouses up to SubscriptionApplications::MAX_SPOUSES (4), one more is refused.
    $spouse = fn(int $i) => ['ref' => 'w' . $i, 'relation' => 'spouse', 'firstName' => 'Épouse' . $i, 'lastName' => 'Testeur', 'birthDate' => birthDate(30 + $i), 'gender' => 'F', 'answers' => answers('F', 30 + $i)];
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => [$members[0], $spouse(1), $spouse(2)]], $token);
    ok($r['status'] === 200 && count(array_filter($r['json']['members'] ?? [], fn($m) => $m['relation'] === 'spouse')) === 2, 'two spouses → 200');
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => array_merge([$members[0]], array_map($spouse, range(1, 5)))], $token);
    ok($r['status'] === 422 && isset($r['json']['error']['fields']['members']), 'five spouses → 422 fields.members');
    // Staff change the beneficiary rules in Barèmes de cotation › Paramètres: applied at once, no app rebuild.
    try {
        $setRule('maxSpouses', 2);
        $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => array_merge([$members[0]], array_map($spouse, range(1, 3)))], $token);
        ok($r['status'] === 422 && str_contains((string)($r['json']['error']['fields']['members'] ?? ''), '2'), 'maxSpouses 2: a third spouse is refused with "2"', short($r['json']['error'] ?? null));
        $r = http('GET', '/api/mobile/v1/subscription/questionnaire');
        ok(($r['json']['rules']['maxSpouses'] ?? null) === 2, 'questionnaire: rules.maxSpouses 2');
        $setRule('adultAge', 21);
        $r = http('GET', '/api/mobile/v1/subscription/questionnaire');
        ok(($r['json']['adultAge'] ?? null) === 21, 'questionnaire: adultAge 21');
        $young = ['ref' => 'y1', 'relation' => 'spouse', 'firstName' => 'Awa', 'lastName' => 'Testeur', 'birthDate' => birthDate(19), 'gender' => 'F', 'answers' => answers('F', 19)];
        $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => [$members[0], $young]], $token);
        $kinds = array_column(array_filter($r['json']['requiredDocuments'] ?? [], fn($d) => $d['memberRef'] === 'y1'), 'kind');
        ok($r['status'] === 200 && in_array('birth_certificate', $kinds, true) && !in_array('identity', $kinds, true), 'adultAge 21: a 19-year-old gets the minor documents', short($kinds));
        foreach (['maxSpouses' => 0, 'adultAge' => 9] as $key => $bad) {
            try { $setRule($key, $bad); ok(false, "$key $bad refused"); } catch (InvalidArgumentException $e) { ok(true, "$key $bad refused: " . $e->getMessage()); }
        }
    } finally {
        foreach ($savedRules as $key => $value) {
            if ($value === false) $pdo->prepare('DELETE FROM sub_settings WHERE org_id = ? AND setting = ?')->execute([$orgId, $key]);
            else $pdo->prepare('UPDATE sub_settings SET value = ? WHERE org_id = ? AND setting = ?')->execute([$value, $orgId, $key]);
        }
    }
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => $members, 'general' => generalAnswers()], $token);
    $app = $r['json'];
    ok($r['status'] === 200 && preg_match('/^DEM-\d{4}-\d{5}$/', (string)($app['number'] ?? '')) === 1, 'draft created (DEM-YYYY-NNNNN)', short($r['json']));
    $applicationId = (int)substr($app['id'], 4);
    $created['applications'][] = $applicationId;
    ok($app['status']['code'] === 'draft' && $app['canEdit'] === true, 'draft is editable');
    ok(count($app['members']) === 3 && $app['members'][0]['ref'] === 'm1', 'members echoed with their refs');
    ok(!array_filter($app['missing'], fn($m) => str_contains($m, 'Documents')), 'documents are optional: none listed as missing', short($app['missing']));
    ok(count($app['requiredDocuments']) === 3 * 2 + 3, 'documents per beneficiary (photo + ID / birth certificate + vaccination)', (string)count($app['requiredDocuments']));
    ok(!array_filter($app['requiredDocuments'], fn($d) => $d['required']), 'every document is optional');
    $estimate = $app['estimate'];
    ok(is_array($estimate) && $estimate['final'] === false && count($estimate['members']) === 3, 'estimate computed');
    ok(!str_contains($r['body'], 'level3Rate') && !str_contains($r['body'], '"families"'), 'no matrix detail in the application JSON');
    if ($matrixLoaded) {
        ok(in_array($estimate['members'][0]['surchargeRate'], [0, 25], true) && count($estimate['members'][0]['surcharges']) <= 1,
            'one flat medical surcharge at most (case 3 = 25 %), no rate per line', short($estimate['members'][0]['surcharges']));
        ok($estimate['members'][1]['surchargeRate'] === 0, 'spouse without declared condition has no surcharge');
        ok(in_array($estimate['decision'], ['surcharge', 'review'], true), 'decision surcharge (or review)', $estimate['decision']);
    } else {
        ok($estimate['decision'] === 'review', 'matrix not loaded → review');
    }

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

    step('Claims on the online contract: schedule of the formula and family limit (DESIGN §9)');
    // 1. The formula actually used (whatever barème is loaded locally): expected values read from the database, never printed.
    $childId = (int)substr($child['id'], 4);
    $spouseId = (int)substr($dependents[0]['id'], 4);
    $principalId = $created['adherents'][0];
    $policyRow = $pdo->prepare('SELECT snapshot, number, coverage_rate, start_date, end_date FROM mobile_policies WHERE id = ?');
    $policyRow->execute([$policyId]);
    $policyRow = $policyRow->fetch();
    $originalSnapshot = (string)$policyRow['snapshot'];
    $snapshot = SubSupport::decode($originalSnapshot);
    $formula = $service->catalog()->formula((int)($snapshot['formula']['id'] ?? 0));
    ok($formula !== null && $formula['publicId'] === $product['id'], 'the contract snapshot refers to the subscribed formula');
    $formula ??= ['annualLimit' => null, 'familyLimit' => null, 'guarantees' => []];
    ok(array_key_exists('familyLimit', $snapshot['formula'] ?? []) && $snapshot['formula']['familyLimit'] === $formula['familyLimit'], 'contract snapshot: family limit of the formula');
    $snapshotGuarantees = (array)($snapshot['formula']['guarantees'] ?? []);
    ok(keySorted($snapshotGuarantees) == keySorted($formula['guarantees'])
        && !array_filter($snapshotGuarantees, fn($g) => array_diff(['typeActe', 'rate', 'ceiling', 'ceilingPeriod'], array_keys((array)$g))),
        'contract snapshot: guarantees of the formula with their claim keys (typeActe, rate, ceiling, ceilingPeriod)');
    $coverRate = (int)$policyRow['coverage_rate'];
    $expected = claimLines($formula['guarantees'], $coverRate);
    $cover = SubscriptionCoverage::forMember($pdo, $childId);
    $members = (array)($cover['memberIds'] ?? []);
    sort($members);
    $family = [$principalId, $spouseId, $childId];
    sort($family);
    ok($members === $family, 'cover: memberIds = the principal and both dependants');
    ok(array_key_exists('annualLimit', $cover ?? []) && array_key_exists('familyLimit', $cover ?? []) && $cover['annualLimit'] === $formula['annualLimit']
        && $cover['familyLimit'] === $formula['familyLimit'], 'cover: limits per person and per family of the formula');
    ok(keySorted($cover['schedule'] ?? null) === keySorted($expected), 'cover: claim lines of the formula (rate of the contract when a line has none, display-only lines left out)',
        count($expected) . ' line(s) expected, ' . count((array)($cover['schedule'] ?? [])) . ' found');
    if ($expected) {
        $wrong = [];
        foreach ($expected as $line) {
            [$type, $sub] = careType($line['typeActe']);
            $call = siteCall('lookupBareme', [$childId, $orgId, $type, $sub]);
            $row = (array)$call['result'];
            if (!$call['ok'] || $call['stderr'] !== '' || ($row['source'] ?? null) !== 'contrat_en_ligne' || ($row['type_acte'] ?? null) !== $line['typeActe']
                || (float)($row['taux_couverture'] ?? -1) !== (float)$line['rate'] || !array_key_exists('plafond_acte', $row) || $row['plafond_acte'] !== $line['ceiling']
                || ($row['periode_plafond'] ?? null) !== $line['ceilingPeriod'] || ($row['libelle'] ?? null) !== $line['label'] || ($row['contrat'] ?? null) !== $policyRow['number']) {
                $wrong[] = $line['typeActe'];
            }
        }
        ok(!$wrong, 'lookupBareme() for the child: the line of the formula for each of its ' . count($expected) . ' type(s) of care (source contrat_en_ligne)', implode(', ', $wrong));
    } else {
        echo "  (the subscribed formula has no claim line: only the fictional schedule below is checked)\n";
    }
    $absentType = null;
    foreach (['autre', 'optique', 'dentaire', 'imagerie', 'analyse', 'pharmacie', 'chirurgie', 'hospitalisation', 'consultation'] as $type) {
        if (!in_array($type, array_column($expected, 'typeActe'), true)) { $absentType = $type; break; }
    }
    if ($absentType !== null) {
        $call = siteCall('lookupBareme', [$childId, $orgId, $absentType, '']);
        ok($call['ok'] && $call['stderr'] === '' && withoutTimestamps($call['result']) === legacyBareme($pdo, $childId, $orgId, $absentType),
            "type of care without a contract line ($absentType): the company barème as before", $call['stderr']);
    }
    $call = siteCall('lookupBareme', [$childId, $orgId + 1000000, 'consultation', '']);
    ok($call['ok'] && $call['result'] === null && $call['stderr'] === '', 'lookupBareme() for another organization: nothing (the contract is not used)', $call['stderr']);

    // 2. A fictional schedule on this test contract only (snapshot restored afterwards): every rule with known values.
    $fictional = $snapshot;
    $fictional['formula']['familyLimit'] = 100000;
    $fictional['formula']['guarantees'] = [
        ['code' => 'chambre', 'label' => 'Chambre (affichage seul)', 'rateLabel' => null, 'limitLabel' => '10 000 F / jour', 'description' => null,
            'typeActe' => null, 'rate' => null, 'ceiling' => null, 'ceilingPeriod' => null],
        ['code' => 'consultation', 'label' => 'Consultations (test)', 'rateLabel' => null, 'limitLabel' => null, 'description' => null,
            'typeActe' => 'consultation', 'rate' => null, 'ceiling' => 20000, 'ceilingPeriod' => 'par_an'],
        ['code' => 'maternite', 'label' => 'Maternité (test)', 'rateLabel' => null, 'limitLabel' => null, 'description' => null,
            'typeActe' => 'maternite', 'rate' => 100, 'ceiling' => 60000, 'ceilingPeriod' => 'par_an'],
        ['code' => 'accouchement', 'label' => 'Accouchement simple (test)', 'rateLabel' => null, 'limitLabel' => null, 'description' => null,
            'typeActe' => 'maternite_simple', 'rate' => 100, 'ceiling' => 135000, 'ceilingPeriod' => 'par_evenement'],
        ['code' => 'hospitalisation', 'label' => 'Hospitalisation (test)', 'rateLabel' => null, 'limitLabel' => null, 'description' => null,
            'typeActe' => 'hospitalisation', 'rate' => 90, 'ceiling' => null, 'ceilingPeriod' => null],
    ];
    $pecIds = [];
    $pdo->prepare('UPDATE mobile_policies SET snapshot = ? WHERE id = ?')->execute([json_encode($fictional, JSON_UNESCAPED_UNICODE), $policyId]);
    try {
        $cover = SubscriptionCoverage::forMember($pdo, $childId);
        if (!$cover || empty($cover['startDate'])) fatal('the child is not covered by the active contract any more');
        ok(keySorted($cover['schedule'] ?? null) === keySorted([
            ['typeActe' => 'consultation', 'label' => 'Consultations (test)', 'rate' => $coverRate, 'ceiling' => 20000, 'ceilingPeriod' => 'par_an'],
            ['typeActe' => 'maternite', 'label' => 'Maternité (test)', 'rate' => 100, 'ceiling' => 60000, 'ceilingPeriod' => 'par_an'],
            ['typeActe' => 'maternite_simple', 'label' => 'Accouchement simple (test)', 'rate' => 100, 'ceiling' => 135000, 'ceilingPeriod' => 'par_evenement'],
            ['typeActe' => 'hospitalisation', 'label' => 'Hospitalisation (test)', 'rate' => 90, 'ceiling' => null, 'ceilingPeriod' => null],
        ]) && ($cover['familyLimit'] ?? null) === 100000, 'fictional schedule: display-only line left out, rate of the contract for the line without rate');
        $lookup = fn(string $type, string $sub = '') => siteCall('lookupBareme', [$childId, $orgId, $type, $sub]);
        $r = $lookup('maternite', 'maternite_simple');
        $row = (array)$r['result'];
        ok($r['ok'] && $r['stderr'] === '' && ($row['type_acte'] ?? '') === 'maternite_simple' && ($row['plafond_acte'] ?? null) === 135000
            && ($row['periode_plafond'] ?? '') === 'par_evenement' && (float)($row['taux_couverture'] ?? -1) === 100.0, 'sous-type line first (accouchement simple, per event)', $r['stderr']);
        $row = (array)$lookup('maternite', 'maternite_multiple')['result'];
        ok(($row['type_acte'] ?? '') === 'maternite' && ($row['plafond_acte'] ?? null) === 60000 && ($row['periode_plafond'] ?? '') === 'par_an', 'sous-type without a line → line of the parent type');
        $r = $lookup('consultation');
        $consultation = (array)$r['result'];
        ok((float)($consultation['taux_couverture'] ?? -1) === (float)$coverRate && ($consultation['plafond_acte'] ?? null) === 20000 && ($consultation['source'] ?? '') === 'contrat_en_ligne'
            && ($consultation['contrat'] ?? '') === $policyRow['number'] && array_key_exists('id', $consultation) && $consultation['id'] === null
            && ($consultation['plafond_par'] ?? '') === 'beneficiaire', 'line without a rate → coverage rate of the contract; baremes-row shape (id null, per beneficiary)');
        $row = (array)$lookup('hospitalisation')['result'];
        ok(($row['type_acte'] ?? '') === 'hospitalisation' && array_key_exists('plafond_acte', $row) && $row['plafond_acte'] === null && $row['periode_plafond'] === null
            && (float)$row['taux_couverture'] === 90.0, 'frais réels: no ceiling, no period');
        $r = $lookup('optique');
        ok($r['ok'] && withoutTimestamps($r['result']) === legacyBareme($pdo, $childId, $orgId, 'optique'), 'type without a line → company barème (unchanged)');

        $prestataire = (int)$pdo->query('SELECT id FROM prestataires ORDER BY org_id = ' . (int)$orgId . ' DESC, id LIMIT 1')->fetchColumn();
        if (!$prestataire) {
            echo "  (no provider in the local database: family limit and consumption not checked here, see tests/subscription_engine_test.php)\n";
        } else {
            $pec = function (int $adherentId, string $statut, int $part, string $date, string $type = 'consultation', ?string $sub = null) use ($pdo, $orgId, $prestataire, $stamp, &$pecIds): void {
                $pdo->prepare("INSERT INTO prises_en_charge (org_id, numero, adherent_id, prestataire_id, type_acte, sous_type_acte, date_soins, montant_total, taux_couverture, part_ipm, part_adherent, motif, statut)
                               VALUES (?, ?, ?, ?, ?, ?, ?, ?, 100, ?, 0, 'Test souscription (fictif)', ?)")
                    ->execute([$orgId, sprintf('PEC-FLOW-TEST-%s-%02d', $stamp, count($pecIds) + 1), $adherentId, $prestataire, $type, $sub, $date, $part, $part, $statut]);
                $pecIds[] = (int)$pdo->lastInsertId();
            };
            $removePecs = function () use ($pdo, &$pecIds): void {
                if ($pecIds) $pdo->prepare('DELETE FROM prises_en_charge WHERE id IN (' . implode(',', array_fill(0, count($pecIds), '?')) . ')')->execute($pecIds);
                $pecIds = [];
            };
            $start = (string)$cover['startDate'];
            $end = $cover['endDate'] ? (string)$cover['endDate'] : null;
            // Contract year of the date of care (DESIGN §9.2): year 1 of the test contract unless a date is given.
            $flag = fn(string $date = '') => SubscriptionCoverage::familyLimitFlag($pdo, SubscriptionCoverage::forMember($pdo, $childId), $date !== '' ? $date : $start);
            ok($flag() === null && SubscriptionCoverage::familyConsumption($pdo, $cover, $start) === 0, 'family limit 100 000 (fictional), nothing consumed: no flag');
            $pec($spouseId, 'approuvee', 50000, $start);
            $pec($childId, 'facturee', 29999, $start);
            ok($flag() === null, '79 999 consumed by the family: no flag yet');
            $pec($principalId, 'reglee', 1, $start);
            ok($flag() === 'Plafond annuel de la famille bientôt atteint : reste ' . SubSupport::money(20000) . ' sur ' . SubSupport::money(100000),
                '80 % consumed (spouse + child + principal) → "bientôt atteint"', (string)$flag());
            $pec($principalId, 'rejetee', 90000, $start);
            $pec($spouseId, 'en_attente', 90000, $start);
            $pec($childId, 'approuvee', 90000, (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d'));
            if ($end) $pec($childId, 'approuvee', 90000, (new DateTimeImmutable($end))->modify('+1 day')->format('Y-m-d'));
            ok(SubscriptionCoverage::familyConsumption($pdo, $cover, $start) === 80000, 'rejected and pending care, care outside the contract year: not counted');
            $pec($spouseId, 'approuvee', 20000, $end ?? $start);
            ok($flag() === 'Plafond annuel de la famille atteint : ' . SubSupport::money(100000) . ' consommés sur ' . SubSupport::money(100000),
                'limit reached → "atteint"', (string)$flag());
            ok(SubscriptionCoverage::familyLimitFlag($pdo, ['familyLimit' => null] + $cover, $start) === null, 'no family limit → no flag');
            $removePecs();
            // Renewal: each contract year has its own family limit (synthetic care in years 1, 2 and 3 of the test contract).
            $startDay = new DateTimeImmutable($start);
            $year2 = [$startDay->modify('+1 year')->format('Y-m-d'), $startDay->modify('+2 years')->modify('-1 day')->format('Y-m-d')];
            $year3Start = $startDay->modify('+2 years')->format('Y-m-d');
            $pec($spouseId, 'approuvee', 31234, $start);
            $pec($childId, 'approuvee', 85000, $year2[0]);
            $pec($principalId, 'reglee', 5000, $year2[1]);
            $pec($childId, 'approuvee', 41234, $year3Start);
            ok(SubscriptionCoverage::contractYear($cover, $year2[0]) === $year2 && SubscriptionCoverage::contractYear($cover, $year2[1]) === $year2,
                'contract year 2: from the first anniversary to the day before the second', short(SubscriptionCoverage::contractYear($cover, $year2[0])));
            ok(SubscriptionCoverage::familyConsumption($pdo, $cover, $start) === 31234 && $flag() === null, 'year 1: only the care of year 1 (below 80 %, no flag)');
            ok(SubscriptionCoverage::familyConsumption($pdo, $cover, $year2[0]) === 90000 && SubscriptionCoverage::familyConsumption($pdo, $cover, $year2[1]) === 90000,
                'year 2: the care of year 2 only (first and last day included, years 1 and 3 left out)');
            ok($flag($year2[1]) === 'Plafond annuel de la famille bientôt atteint : reste ' . SubSupport::money(10000) . ' sur ' . SubSupport::money(100000),
                'year 2: its own flag (90 %)', (string)$flag($year2[1]));
            ok(SubscriptionCoverage::familyConsumption($pdo, $cover, $year3Start) === 41234, 'year 3: starts again');
            $removePecs();
            // The per-act ceiling of the contract line goes through calculerConsommationActe() unchanged.
            $pec($childId, 'approuvee', 5000, $start);
            $firstConsultation = $pecIds[count($pecIds) - 1];
            $pec($childId, 'approuvee', 7000, $start, 'maternite', 'maternite_simple');
            $maternity = $pecIds[count($pecIds) - 1];
            $c = siteCall('calculerConsommationActe', [$childId, $orgId, 'consultation', $consultation, $start]);
            ok($c['ok'] && $c['result'] === 5000 && $c['stderr'] === '', 'calculerConsommationActe() with the contract line (per year): consumption of the child', $c['stderr']);
            $simple = (array)$lookup('maternite', 'maternite_simple')['result'];
            $c = siteCall('calculerConsommationActe', [$childId, $orgId, 'maternite_simple', $simple, $start]);
            ok($c['ok'] && $c['result'] === 0, 'per-event line: no cumulative consumption (the ceiling applies to each prise en charge)');
            // Editing a prise en charge (pec/update): the one being edited is left out of the consumption ($excludePecId).
            $pec($childId, 'approuvee', 3000, $start);
            $results = [];
            foreach ([0, $firstConsultation, $maternity, end($pecIds)] as $exclude) {
                $c = siteCall('calculerConsommationActe', [$childId, $orgId, 'consultation', $consultation, $start, $exclude]);
                $results[] = $c['ok'] && $c['stderr'] === '' ? $c['result'] : 'error: ' . $c['stderr'];
            }
            ok($results === [8000, 3000, 8000, 5000], 'calculerConsommationActe() leaves out the excluded prise en charge only (none, each consultation, another type)', short($results));
            // Same with a 2-year window and an excluded id (the exclusion is bound after the two years of the period).
            $twoYears = ['plafond_acte' => 98765, 'periode_plafond' => 'par_2_ans'];
            $c = siteCall('calculerConsommationActe', [$childId, $orgId, 'consultation', $twoYears, $start, $firstConsultation]);
            $all = siteCall('calculerConsommationActe', [$childId, $orgId, 'consultation', $twoYears, $start]);
            ok($c['ok'] && $c['result'] === 3000 && $all['ok'] && $all['result'] === 8000, 'per 2 years: the excluded prise en charge left out too', $c['stderr'] . $all['stderr']);
            // Maternité sous-types are consumed per sous-type (the suivi line does not eat into the delivery line).
            $pec($childId, 'approuvee', 4000, $start, 'maternite', 'maternite_suivi');
            $perYear = ['plafond_acte' => 98765, 'periode_plafond' => 'par_an'];
            $suivi = siteCall('calculerConsommationActe', [$childId, $orgId, 'maternite_suivi', $perYear, $start]);
            $delivery = siteCall('calculerConsommationActe', [$childId, $orgId, 'maternite_simple', $perYear, $start]);
            ok($suivi['ok'] && $suivi['result'] === 4000 && $delivery['ok'] && $delivery['result'] === 7000, 'consumption per maternité sous-type (suivi pré/post-natal apart from the delivery)',
                $suivi['stderr'] . $delivery['stderr']);
            $removePecs();
        }
    } finally {
        if ($pecIds) $pdo->prepare('DELETE FROM prises_en_charge WHERE id IN (' . implode(',', array_fill(0, count($pecIds), '?')) . ')')->execute($pecIds);
        $pdo->prepare('UPDATE mobile_policies SET snapshot = ? WHERE id = ?')->execute([$originalSnapshot, $policyId]);
    }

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
            ok($r['json']['dependents'] === [] && str_contains((string)$r['json']['info'], 'souscripteur'), 'company member: dependants managed by the policyholder (souscripteur)');
            $r = http('GET', '/api/mobile/v1/notifications', null, $companyToken);
            ok($r['json'] === ['notifications' => [], 'unreadCount' => 0], 'company member: no subscription notifications');
            $r = http('GET', '/api/mobile/v1/subscription/application', null, $companyToken);
            ok($r['status'] === 501, 'company member: no online application (501)');
            $r = http('GET', '/api/mobile/v1/me/card', null, $companyToken);
            ok($r['status'] === 200 && count($r['json']['beneficiaries']) === 1 && $r['json']['beneficiaries'][0]['memberNumber'] === $company['matricule'], 'company member: same card');
            ok(SubscriptionCoverage::forMember($pdo, (int)$company['id']) === null, 'company member: no online cover for providers');
            $legacyType = $pdo->prepare("SELECT type_acte FROM baremes WHERE entreprise_id = ? AND org_id = ? AND is_active = 1 AND type_acte NOT LIKE 'maternite\\_%' ORDER BY id LIMIT 1");
            $legacyType->execute([$company['entreprise_id'], $orgId]);
            $legacyType = (string)($legacyType->fetchColumn() ?: 'consultation');
            $call = siteCall('lookupBareme', [(int)$company['id'], $orgId, $legacyType, '']);
            $legacy = legacyBareme($pdo, (int)$company['id'], $orgId, $legacyType);
            ok($call['ok'] && $call['stderr'] === '' && withoutTimestamps($call['result']) === $legacy && !isset($call['result']['source']),
                'company member: lookupBareme() returns the company barème row as before' . ($legacy === null ? ' (none for this company)' : ''), $call['stderr']);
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
    ok($service->staffView($app4Id)['autoApproved'] === false, 'staff approval: not marked as automatic');

    step('Instant approval and medical cases');
    $setAutoApprove(true);
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('reg:127.0.0.1', 'reg:::1')")->execute();
    $auth8 = register("souscription.directe.$stamp@example.test", 'Fatou', 'Testeur', 30, 'F');
    $created['adherents'][] = (int)substr($auth8['user']['id'], 4);
    $app8 = simpleApplication($auth8['tokens']['accessToken'], $product['id'], 'Fatou', 30, 'F');
    $created['applications'][] = (int)substr($app8['id'], 4);
    if ($matrixLoaded && in_array($app8['estimate']['decision'] ?? '', ['standard', 'surcharge'], true)) {
        ok($app8['status']['code'] === 'approved' && $app8['policy'] !== null, 'no review needed: accepted at submission, straight to payment', short($app8['status']));
        $view8 = $service->staffView((int)substr($app8['id'], 4));
        $events8 = array_column($view8['events'], 'actor', 'event');
        ok($view8['autoApproved'] === true && ($events8['auto_approved'] ?? null) === 'system' && !isset($events8['approved']),
            'back office: marked as accepted automatically (system event, no staff approval)', short($events8));
    } else {
        ok($app8['status']['code'] === 'submitted', 'review needed (or no matrix): left to the insurer');
    }
    $setAutoApprove(false);
    $engine = new UnderwritingEngine(['sections' => [['id' => 's', 'questions' => [
            ['id' => 'alcool', 'label' => 'Alcool', 'kind' => 'boolean', 'required' => true],
            ['id' => 'operation', 'label' => 'Opération', 'kind' => 'boolean', 'required' => true],
        ]]], 'general' => [], 'documents' => []],
        ['version' => 'T', 'rules' => [], 'items' => ['alcool' => ['family' => 'lifestyle', 'level3Rate' => 15], 'operation' => ['family' => 'history', 'level2Allowed' => true]]],
        ['ageRules' => ['maxSubscriptionAge' => 60, 'maxRenewalAge' => 70, 'surchargeFromAge' => 56, 'surchargeToAge' => 70, 'surchargeRate' => 25],
            'waitingPeriods' => [], 'medicalSurchargeRate' => 25], 'fr', date('Y-m-d'));
    $member = fn(array $yes) => ['ref' => 'm1', 'relation' => 'principal', 'birthDate' => birthDate(30), 'gender' => 'M',
        'answers' => [['questionId' => 'alcool', 'value' => in_array('alcool', $yes, true) ? 'true' : 'false'], ['questionId' => 'operation', 'value' => in_array('operation', $yes, true) ? 'true' : 'false']]];
    $case2 = $engine->assessMember($member(['operation']), null);
    ok($case2['medicalCase'] === 2 && $case2['surchargeRate'] === 0, 'case 2: premium unchanged');
    $case3 = $engine->assessMember($member(['alcool', 'operation']), null);
    ok($case3['medicalCase'] === 3 && $case3['surchargeRate'] === 25 && count($case3['surcharges']) === 1, 'case 3: one flat 25 % surcharge, whatever the item rates');
    $case4 = $engine->assessMember($member(['alcool']), null, ['families' => ['lifestyle' => ['level' => 4]]]);
    ok($case4['medicalCase'] === 4 && $case4['eligible'] === false, 'case 4: beneficiary refused');
    // Action per case from the medicalCases setting (Barèmes de cotation › Paramètres).
    $engineWith = fn(array $cases) => new UnderwritingEngine(['sections' => [['id' => 's', 'questions' => [
            ['id' => 'alcool', 'label' => 'Alcool', 'kind' => 'boolean', 'required' => true],
            ['id' => 'operation', 'label' => 'Opération', 'kind' => 'boolean', 'required' => true],
        ]]], 'general' => [], 'documents' => []],
        ['version' => 'T', 'rules' => [], 'items' => ['alcool' => ['family' => 'lifestyle', 'level3Rate' => 15], 'operation' => ['family' => 'history', 'level2Allowed' => true]]],
        ['ageRules' => ['maxSubscriptionAge' => 60, 'maxRenewalAge' => 70, 'surchargeFromAge' => 56, 'surchargeToAge' => 70, 'surchargeRate' => 25],
            'waitingPeriods' => [], 'medicalCases' => $cases], 'fr', date('Y-m-d'));
    $insurer = SubscriptionSettings::defaults()['medicalCases'];
    $m = $engineWith(array_replace($insurer, ['3' => ['action' => 'review']]))->assessMember($member(['alcool', 'operation']), null);
    ok($m['medicalCase'] === 3 && $m['needsReview'] && in_array('Questionnaire médical (cas 3)', $m['reviewReasons'], true) && $m['surchargeRate'] === 0 && $m['eligible'],
        'case 3 set to review: sent to the insurer, no surcharge', short($m['reviewReasons']));
    $r = $engineWith(array_replace($insurer, ['3' => ['action' => 'review']]))->assess(['members' => [$member(['alcool', 'operation'])]], null);
    ok($r['assessment']['decision'] === 'review', 'case 3 set to review: decision review (no automatic acceptance)');
    $m = $engineWith(array_replace($insurer, ['2' => ['action' => 'surcharge', 'rate' => 10]]))->assessMember($member(['operation']), null);
    ok($m['medicalCase'] === 2 && $m['surchargeRate'] === 10 && ($m['surcharges'][0]['label'] ?? '') === 'Questionnaire médical (cas 2)', 'case 2 set to surcharge 10: 10 %', short($m['surcharges']));
    $m = $engineWith(array_replace($insurer, ['4' => ['action' => 'review']]))->assessMember($member(['alcool']), null, ['families' => ['lifestyle' => ['level' => 4]]]);
    ok($m['medicalCase'] === 4 && $m['eligible'] === true && $m['needsReview'], 'case 4 set to review: not ineligible, sent to the insurer');
    $m = $engineWith($insurer)->assessMember($member(['alcool', 'operation']), null, ['accepted' => true, 'families' => ['lifestyle' => ['level' => 4]]]);
    ok($m['medicalCase'] === 4 && $m['accepted'] && $m['surchargeRate'] === 0, 'case 4 accepted by staff, no lower case-3 declared: no surcharge');
    $m = $engineWith($insurer)->assessMember($member(['alcool', 'operation']), null, ['accepted' => true, 'families' => ['history' => ['level' => 4]]]);
    ok($m['medicalCase'] === 4 && $m['accepted'] && $m['surchargeRate'] === 25 && ($m['surcharges'][0]['label'] ?? '') === 'Questionnaire médical (cas 3)',
        'case 4 accepted by staff with case-3 conditions: the case-3 surcharge applies', short($m['surcharges']));

    step('Business rules edited in Paramètres reach the apps');
    $restoreRules = function () use ($pdo, $orgId, $savedRules): void {
        foreach ($savedRules as $key => $value) {
            if ($value === false) $pdo->prepare('DELETE FROM sub_settings WHERE org_id = ? AND setting = ?')->execute([$orgId, $key]);
            else $pdo->prepare('UPDATE sub_settings SET value = ? WHERE org_id = ? AND setting = ?')->execute([$value, $orgId, $key]);
        }
    };
    $settingsNow = fn() => new SubscriptionSettings($pdo, $orgId);
    try {
        $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('reg:127.0.0.1', 'reg:::1')")->execute();
        // Minimum policyholder age = adultAge.
        $minor = fn(string $email) => http('POST', '/api/mobile/v1/auth/register', ['firstName' => 'Ibou', 'lastName' => 'Testeur', 'birthDate' => birthDate(17), 'gender' => 'M',
            'email' => $email, 'phone' => '77 000 00 05', 'password' => 'Test-password-123', 'cguVersion' => 'CGU-TEST']);
        $setRule('adultAge', 18);
        $r = $minor("souscription.mineur.$stamp@example.test");
        ok($r['status'] === 422 && str_contains((string)($r['json']['error']['fields']['birthDate'] ?? ''), 'au moins 18 ans'), 'adultAge 18: a 17-year-old cannot register', short($r['json']['error'] ?? null));
        $setRule('adultAge', 16);
        $r = $minor("souscription.mineur.$stamp@example.test");
        if ($r['status'] === 201) $created['adherents'][] = (int)substr($r['json']['user']['id'], 4);
        ok($r['status'] === 201, 'adultAge 16: a 17-year-old can register', short($r['json']['error'] ?? null));
        $setRule('adultAge', 18);

        // Required photo.
        $settingsNow()->set('documentRules', ['photo' => ['required' => true]]);
        $q = http('GET', '/api/mobile/v1/subscription/questionnaire')['json'];
        $docRequired = array_column($q['documents'] ?? [], 'required', 'kind');
        ok(($docRequired['photo'] ?? null) === true && ($docRequired['identity'] ?? null) === false, 'questionnaire: photo required, identity still optional', short($docRequired));
        $authP = register("souscription.photo.$stamp@example.test", 'Moussa', 'Testeur', 35, 'M');
        $tokenP = $authP['tokens']['accessToken'];
        $created['adherents'][] = (int)substr($authP['user']['id'], 4);
        $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => [
            ['ref' => 'm1', 'relation' => 'principal', 'firstName' => 'Moussa', 'lastName' => 'Testeur', 'birthDate' => birthDate(35), 'gender' => 'M', 'answers' => answers('M', 35)]],
            'general' => generalAnswers()], $tokenP);
        $created['applications'][] = (int)substr($r['json']['id'], 4);
        ok($r['status'] === 200 && (bool)array_filter($r['json']['missing'] ?? [], fn($x) => str_starts_with($x, 'Documents de') && str_ends_with($x, ': Photo'))
            && (array_column(array_filter($r['json']['requiredDocuments'], fn($d) => $d['memberRef'] === 'm1'), 'required', 'kind')['photo'] ?? null) === true,
            'application: missing photo listed, document marked required', short($r['json']['missing'] ?? null));
        $submit = fn() => http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $q['declaration']['version'], 'acceptedDeclaration' => true], $tokenP);
        $r = $submit();
        ok($r['status'] === 422 && ($r['json']['error']['code'] ?? '') === 'incomplete' && str_contains((string)($r['json']['error']['fields']['missing'] ?? ''), 'Photo'),
            'required photo missing → submission refused', short($r['json']['error'] ?? null));
        attach($tokenP, 'm1', 'photo', 'photo.jpg', 'image/jpeg', tinyJpeg());
        $r = $submit();
        ok($r['status'] === 200 && in_array($r['json']['status']['code'] ?? '', ['submitted', 'approved'], true), 'photo attached → submitted', short($r['json']['status'] ?? $r['json']));
        $settingsNow()->set('documentRules', ['photo' => ['required' => false]]);

        // Review actions block the automatic acceptance in the live flow.
        $setAutoApprove(true);
        $settingsNow()->set('medicalCases', array_replace($insurer, ['1' => ['action' => 'review']]));
        $authR = register("souscription.examen.$stamp@example.test", 'Aliou', 'Testeur', 33, 'M');
        $created['adherents'][] = (int)substr($authR['user']['id'], 4);
        $appR = simpleApplication($authR['tokens']['accessToken'], $product['id'], 'Aliou', 33, 'M');
        $created['applications'][] = (int)substr($appR['id'], 4);
        ok($appR['status']['code'] === 'submitted', 'case 1 set to review: submitted, not accepted automatically', short($appR['status']));
        $settingsNow()->set('medicalCases', $insurer);
        // BMI review threshold 35: an adult with BMI 37 goes to review.
        $settingsNow()->set('biometrics', ['bmi' => ['underweight' => 18.5, 'overweight' => 25, 'obese' => 30, 'review' => 35],
            'bloodPressure' => ['high' => [140, 90], 'veryHigh' => [160, 100], 'review' => [180, 110]]]);
        $authB = register("souscription.imc.$stamp@example.test", 'Pape', 'Testeur', 34, 'M');
        $tokenB = $authB['tokens']['accessToken'];
        $created['adherents'][] = (int)substr($authB['user']['id'], 4);
        $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $product['id'], 'members' => [
            ['ref' => 'm1', 'relation' => 'principal', 'firstName' => 'Pape', 'lastName' => 'Testeur', 'birthDate' => birthDate(34), 'gender' => 'M',
                'answers' => answers('M', 34, [['questionId' => 'weightKg', 'value' => '110']])]], 'general' => generalAnswers()], $tokenB);
        $created['applications'][] = (int)substr($r['json']['id'], 4);
        $r = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $q['declaration']['version'], 'acceptedDeclaration' => true], $tokenB);
        ok($r['status'] === 200 && $r['json']['status']['code'] === 'submitted' && ($r['json']['estimate']['decision'] ?? '') === 'review',
            'BMI review threshold 35: an adult with BMI 37 goes to review', short([$r['json']['status'] ?? null, $r['json']['estimate']['decision'] ?? null]));
        foreach ([['biometrics', ['bmi' => ['underweight' => 25, 'overweight' => 20, 'obese' => 30, 'review' => 40], 'bloodPressure' => ['high' => [140, 90], 'veryHigh' => [160, 100], 'review' => [180, 110]]]],
                ['medicalCases', array_replace($insurer, ['3' => ['action' => 'exclude']])], ['documentRules', ['passport' => ['required' => true]]]] as [$key, $bad]) {
            try { $settingsNow()->set($key, $bad); ok(false, "invalid $key refused"); } catch (InvalidArgumentException $e) { ok(true, "invalid $key refused: " . $e->getMessage()); }
        }
    } finally {
        $setAutoApprove(false);
        $restoreRules();
    }

    step('Payment before the insurer\'s decision (held), then approve / top-up / refund');
    try {
        $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('reg:127.0.0.1', 'reg:::1')")->execute();
        $settingsNow()->set('payBeforeReview', true);
        $getApp = fn(string $token) => http('GET', '/api/mobile/v1/subscription/application', null, $token)['json']['application'];
        $pay = function (string $token, string $policyId) {
            $r = http('POST', '/api/mobile/v1/payments', ['policyId' => $policyId, 'method' => 'wave', 'phone' => '+221770000001', 'purpose' => 'subscription',
                'returnURL' => 'assurplus://payments/return'], $token);
            if ($r['status'] !== 201) return $r;
            parse_str((string)parse_url($r['json']['checkoutURL'], PHP_URL_QUERY), $query);
            http('POST', (string)strtok($r['json']['checkoutURL'], '?'), ['__form' => true, 'token' => $query['token'], 'outcome' => 'succeeded']);
            return $r;
        };
        $applicant = function (string $tag, string $first) use (&$created, $stamp, $product): array {
            $auth = register("souscription.$tag.$stamp@example.test", $first, 'Testeur', 36, 'M');
            $created['adherents'][] = (int)substr($auth['user']['id'], 4);
            $app = simpleApplication($auth['tokens']['accessToken'], $product['id'], $first, 36, 'M');
            $created['applications'][] = (int)substr($app['id'], 4);
            return [$auth['tokens']['accessToken'], $app, (int)substr($app['id'], 4)];
        };

        // 1. Same amount: held, then active at the approval date.
        [$tokenH, $appH, $idH] = $applicant('attente', 'Lamine');
        $payH = $appH['payment'] ?? [];
        ok($appH['status']['code'] === 'submitted' && $appH['policy'] === null && ($payH['canPayNow'] ?? false) === true
            && str_starts_with((string)($payH['policyId'] ?? ''), 'pol_') && ($payH['amountDue'] ?? 0) > 0 && $payH['held'] === null && $payH['topUpDue'] === 0 && $payH['refund'] === null,
            'under review: payment possible now (payment.canPayNow, policyId, amountDue), no contract yet', short($payH));
        $r = $pay($tokenH, $payH['policyId']);
        ok($r['status'] === 201 && $r['json']['amount'] === $payH['amountDue'], 'POST payments charges payment.amountDue', short($r['json']));
        $appH = $getApp($tokenH);
        ok($appH['status']['code'] === 'submitted' && ($appH['payment']['held']['amount'] ?? 0) === $payH['amountDue'] && $appH['payment']['canPayNow'] === false
            && str_contains($appH['message']['text'] ?? '', 'mis en attente'), 'paid: held, still under review, message "mis en attente"', short([$appH['status'], $appH['payment'], $appH['message']]));
        $polH = (int)substr($payH['policyId'], 4);
        ok($pdo->query("SELECT status FROM mobile_policies WHERE id = $polH")->fetchColumn() === 'pending_review', 'no active contract before the decision');
        $r = http('POST', '/api/mobile/v1/payments', ['policyId' => $payH['policyId'], 'method' => 'card', 'purpose' => 'subscription', 'returnURL' => 'assurplus://payments/return'], $tokenH);
        ok($r['status'] === 409, 'a second payment while one is held → 409');
        $list = http('GET', '/api/mobile/v1/payments', null, $tokenH)['json'];
        ok(($list[0]['purposeLabel'] ?? '') === 'Souscription — paiement mis en attente', 'payments list: "paiement mis en attente"', short($list[0] ?? null));
        ok(in_array('payment_held', array_column($service->events($idH), 'event'), true) && $service->staffView($idH)['heldAmount'] === $payH['amountDue'], 'back office: held amount and event');
        $service->approve($idH, [], null, null);
        $appH = $getApp($tokenH);
        ok($appH['status']['code'] === 'active' && ($appH['policy']['status']['code'] ?? '') === 'active' && $appH['payment']['held'] === null && $appH['payment']['canPayNow'] === false,
            'approved at the same amount: contract active at once', short([$appH['status'], $appH['payment']]));
        ok($pdo->query("SELECT start_date FROM mobile_policies WHERE id = $polH")->fetchColumn() === date('Y-m-d'), 'contract start = approval date');

        // 2. Higher premium: top-up link, active after paying the balance.
        [$tokenT, $appT, $idT] = $applicant('complement', 'Modou');
        $held = $appT['payment']['amountDue'];
        $pay($tokenT, $appT['payment']['policyId']);
        $approved = $service->approve($idT, ['members' => ['m1' => ['extraRate' => 10]]], null, null);
        $appT = $getApp($tokenT);
        $topUp = (int)$approved['total_premium'] - $held;
        ok($topUp > 0 && $appT['status']['code'] === 'approved' && $appT['payment']['topUpDue'] === $topUp && $appT['payment']['canPayNow'] === true
            && $appT['payment']['amountDue'] === $topUp && ($appT['policy']['amountDue'] ?? 0) === $topUp && ($appT['payment']['held']['amount'] ?? 0) === $held,
            "approved higher: top-up of the difference due ($topUp)", short($appT['payment']));
        ok(paymentLinkFromMail($pdo, $idT) !== null, 'approval e-mail with a payment link for the balance');
        $r = $pay($tokenT, $appT['payment']['policyId']);
        ok($r['status'] === 201 && $r['json']['amount'] === $topUp, 'top-up payment charges the balance only');
        $appT = $getApp($tokenT);
        ok($appT['status']['code'] === 'active' && $appT['payment']['topUpDue'] === 0, 'active after the top-up', short($appT['status']));

        // 3. Refused after paying: full refund owed, marked refunded by staff.
        [$tokenR, $appR, $idR] = $applicant('rembourse', 'Ousmane');
        $heldR = $appR['payment']['amountDue'];
        $pay($tokenR, $appR['payment']['policyId']);
        $service->reject($idR, 'Refus (test).', null);
        $appR = $getApp($tokenR);
        ok($appR['status']['code'] === 'rejected' && ($appR['payment']['refund']['amount'] ?? 0) === $heldR && ($appR['payment']['refund']['status']['code'] ?? '') === 'due'
            && $appR['payment']['canPayNow'] === false, 'refused: refund of the full payment owed', short($appR['payment']));
        ok(in_array($idR, array_column($service->queue('refund'), 'id'), true) && $service->counts()['refund'] >= 1, 'back office: listed under "Remboursements à effectuer"');
        try { $service->markRefunded($idR, '', null); ok(false, 'refund reference required'); } catch (SubscriptionException $e) { ok($e->status === 422, 'refund reference required'); }
        $service->markRefunded($idR, 'WAVE-REMB-TEST', null);
        $appR = $getApp($tokenR);
        $view = $service->staffView($idR);
        ok(($appR['payment']['refund']['status']['code'] ?? '') === 'refunded' && $appR['payment']['refund']['refundedAt'] !== null && $view['canMarkRefunded'] === false
            && in_array('refunded', array_column($view['events'], 'event'), true) && !in_array($idR, array_column($service->queue('refund'), 'id'), true),
            'marked refunded (event, out of the refund list)', short($appR['payment']['refund']));
        try { $service->markRefunded($idR, 'X', null); ok(false, 'no second refund'); } catch (SubscriptionException $e) { ok($e->status === 409, 'no second refund (409)'); }

        // 4. Cancelled by the applicant after paying: refund owed.
        [$tokenC, $appC, $idC] = $applicant('annulepaye', 'Cheikh');
        $heldC = $appC['payment']['amountDue'];
        $pay($tokenC, $appC['payment']['policyId']);
        http('POST', '/api/mobile/v1/subscription/application/cancel', [], $tokenC);
        $appC = $getApp($tokenC);
        ok($appC['status']['code'] === 'cancelled' && ($appC['payment']['refund']['amount'] ?? 0) === $heldC && ($appC['payment']['refund']['status']['code'] ?? '') === 'due',
            'cancelled after paying: refund owed', short($appC['payment'] ?? null));

        // 5. payBeforeReview off: today's behaviour.
        $settingsNow()->set('payBeforeReview', false);
        [$tokenO, $appO, $idO] = $applicant('sansavance', 'Babacar');
        ok($appO['status']['code'] === 'submitted' && $appO['payment']['canPayNow'] === false && $appO['payment']['policyId'] === null, 'payBeforeReview off: no payment before the decision', short($appO['payment']));
        $service->approve($idO, [], null, null);
        $appO = $getApp($tokenO);
        ok($appO['status']['code'] === 'approved' && $appO['payment']['canPayNow'] === true && $appO['payment']['amountDue'] === ($appO['policy']['amountDue'] ?? -1)
            && $appO['payment']['topUpDue'] === 0, 'payBeforeReview off: approved, then pay the premium as before', short($appO['payment']));
    } finally {
        $restoreRules();
    }
    $spouse = $member(['alcool']);
    $spouse['ref'] = 'm2'; $spouse['relation'] = 'spouse';
    $banner = fn(array $r) => array_column(array_filter($r['estimate']['messages'], fn($msg) => $msg['level'] === 'error'), 'text');
    $one = $engine->assess(['members' => [$member([]), $spouse]], null, ['members' => ['m2' => ['families' => ['lifestyle' => ['level' => 4]]]]]);
    ok($one['assessment']['decision'] === 'ineligible' && $banner($one) === ['Souscription suspendue pour un des bénéficiaires.'],
        'case 4 on a spouse: generic banner "suspendue", no age-limit wording', short($banner($one)));
    $two = $engine->assess(['members' => [$member(['alcool']), $spouse]], null,
        ['members' => ['m1' => ['families' => ['lifestyle' => ['level' => 4]]], 'm2' => ['families' => ['lifestyle' => ['level' => 4]]]]]);
    ok($banner($two) === ['Souscription suspendue pour 2 bénéficiaires.'], 'two refused: count in the banner', short($banner($two)));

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
    foreach ($savedRules ?? [] as $key => $value) {
        if ($value === false) $pdo->prepare('DELETE FROM sub_settings WHERE org_id = ? AND setting = ?')->execute([$orgId, $key]);
        else $pdo->prepare('UPDATE sub_settings SET value = ? WHERE org_id = ? AND setting = ?')->execute([$value, $orgId, $key]);
    }
    if (isset($autoApproveRow)) {
        if ($savedAutoApprove === false) $pdo->prepare("DELETE FROM sub_settings WHERE org_id = ? AND setting = 'autoApprove'")->execute([$orgId]);
        else $pdo->prepare("UPDATE sub_settings SET value = ? WHERE org_id = ? AND setting = 'autoApprove'")->execute([$savedAutoApprove, $orgId]);
    }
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
        $pdo->prepare("DELETE FROM prises_en_charge WHERE adherent_id IN ($in)")->execute($ids);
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
