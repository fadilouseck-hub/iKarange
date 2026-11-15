<?php
/**
 * Test of the back-office underwriting pages and APIs (docs/subscription/DESIGN.md §7) against a LOCAL server and the
 * LOCAL MySQL copy — never production.
 *
 *   php dev/test-backoffice.php [--keep] [--port=8092]
 *   php dev/test-backoffice.php --cleanup   (removes what an interrupted or --keep run left: found by its test markers —
 *                                            e-mails bo.*@example.test, logins bo.*, "BO-TEST-" matrix versions…)
 *
 * 1. starts `php -S 127.0.0.1:8092` (or --port; 4 workers, so that two staff sessions really act at the same moment) with
 *    the environment of dev/serve.sh (MAIL_TRANSPORT=log: e-mails are written to legacy/ikarange/storage/mail/*.eml,
 *    nothing is sent; PHP errors go to the server log, which is checked);
 * 2. signs in as staff: the local login of dev/.local-credentials when it exists in the local database (password
 *    read from the file, never printed), otherwise a temporary administrator created for the run; plus a temporary
 *    staff user without the "souscriptions" permission and one with it through an access profile;
 * 3. creates fictional applicants (@example.test) through the mobile API, then exercises every back-office API:
 *    queue, detail, documents (decrypted download), live preview, approve, re-send payment link, manual payment →
 *    activation, contract / invoice PDFs, two staff sessions approving / recording a payment at the same moment,
 *    request information → resubmission → reject, formulas CRUD, settings,
 *    matrix save / import / export / re-activation (a made-up SAMPLE matrix, the active one is restored), annual
 *    adjustment compute / record; checks the pages render and the permission / CSRF guards;
 * 4. removes everything it created (and restores the settings and the active matrix) unless --keep is given.
 *
 * Never prints the insurer's rates or a password. Exit code 0 when every check passes.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

$repo = dirname(__DIR__);
$site = $repo . '/legacy/ikarange';
$keep = in_array('--keep', $argv, true);
$port = 8092;
foreach ($argv as $arg) if (preg_match('/^--port=(\d{2,5})$/', $arg, $m)) $port = (int)$m[1];
$base = "http://127.0.0.1:$port";

$env = [
    'DB_HOST' => '127.0.0.1', 'DB_PORT' => '3306', 'DB_NAME' => 'fadpaydikarangex', 'DB_USER' => 'ikarange', 'DB_PASS' => 'ikarange_local',
    'APP_URL' => $base, 'SESSION_SECURE' => 'false', 'MAIL_TRANSPORT' => 'log',
    'MOBILE_SECRET' => 'dev-only-mobile-secret-0123456789abcdef0123456789abcdef',
    'SUBSCRIPTION_AI_REVIEW' => 'off',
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
/** Short, value-free description of a response for failure messages (status + error only: never matrix values). */
function why(array $r): string
{
    $error = is_array($r['json'] ?? null) ? ($r['json']['error'] ?? null) : null;
    if (is_array($error)) $error = ($error['code'] ?? '') . ' ' . ($error['message'] ?? '');
    return 'HTTP ' . $r['status'] . ($error ? ' ' . $error : '');
}

// ── HTTP ────────────────────────────────────────────────

/**
 * @param array $opts token (mobile bearer), jar (cookie file), csrf (header value), headers, raw (body as is),
 *                    multipart (CURLOPT_POSTFIELDS array)
 * @return array{status:int, json:mixed, body:string, headers:array<string,string>}
 */
function http(string $method, string $path, mixed $body = null, array $opts = []): array
{
    global $base;
    $url = str_starts_with($path, 'http') ? $path : $base . $path;
    $ch = curl_init($url);
    $h = array_merge(['Accept-Language: fr'], $opts['headers'] ?? []);
    if (!empty($opts['token'])) $h[] = 'Authorization: Bearer ' . $opts['token'];
    if (!empty($opts['csrf'])) $h[] = 'X-CSRF-TOKEN: ' . $opts['csrf'];
    if (!empty($opts['jar'])) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $opts['jar']);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $opts['jar']);
    }
    if (isset($opts['multipart'])) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $opts['multipart']);
    } elseif ($body !== null) {
        if (!empty($opts['raw'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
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
    unset($ch); // writes the cookie jar
    $response = $response === false ? '' : (string)$response;
    return ['status' => $status, 'json' => json_decode($response, true), 'body' => $response, 'headers' => $responseHeaders];
}

/**
 * The same instant for several staff sessions: POSTs sent together (curl_multi). [[Staff, path, body], …] → statuses.
 * Requests of one session are serialized by its PHP session lock: use distinct sessions.
 */
function postTogether(array $calls): array
{
    global $base;
    $multi = curl_multi_init();
    $handles = [];
    foreach ($calls as $i => [$staff, $path, $body]) {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEFILE => $staff->jar, CURLOPT_COOKIEJAR => $staff->jar,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Accept-Language: fr', 'Accept: application/json', 'Content-Type: application/json', 'X-CSRF-TOKEN: ' . $staff->csrf],
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$i] = $ch;
    }
    do {
        $status = curl_multi_exec($multi, $running);
        if ($running) curl_multi_select($multi, 1.0);
    } while ($running && $status === CURLM_OK);
    $results = [];
    foreach ($handles as $i => $ch) {
        $body = (string)curl_multi_getcontent($ch);
        $results[$i] = ['status' => (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'json' => json_decode($body, true), 'body' => $body];
        curl_multi_remove_handle($multi, $ch);
    }
    curl_multi_close($multi);
    return $results;
}

/** A signed-in staff browser session (cookie jar + CSRF token of the session). */
final class Staff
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
    public function upload(string $path, array $fields): array
    {
        return http('POST', $path, null, ['jar' => $this->jar, 'csrf' => $this->csrf, 'multipart' => $fields, 'headers' => ['Accept: application/json']]);
    }
    public function refreshCsrf(string $path = '/'): void
    {
        $r = $this->page($path);
        if (preg_match('/<meta name="csrf-token" content="([^"]+)"/', $r['body'], $m)) $this->csrf = $m[1];
    }
}

/** Signs in through the login page and POST /api/login. Null when the credentials are refused. */
function staffLogin(string $login, string $password): ?Staff
{
    global $scratch;
    $staff = new Staff($scratch . '/jar-' . bin2hex(random_bytes(4)) . '.txt');
    $staff->refreshCsrf('/login');
    if ($staff->csrf === '') fatal('no CSRF token on /login');
    $r = http('POST', '/api/login', ['login' => $login, 'password' => $password], ['jar' => $staff->jar, 'csrf' => $staff->csrf, 'headers' => ['Accept: application/json']]);
    if ($r['status'] !== 200) return null;
    $staff->refreshCsrf('/');
    return $staff;
}

/** Uploads a file through the resumable upload API and attaches it to a beneficiary. */
function attach(string $token, string $memberRef, string $kind, string $fileName, string $mime, string $content): array
{
    $u = http('POST', '/api/mobile/v1/uploads', ['fileName' => $fileName, 'mimeType' => $mime, 'size' => strlen($content), 'purpose' => 'subscription_document'], ['token' => $token]);
    if ($u['status'] !== 201) fatal("upload $kind: " . why($u));
    $id = $u['json']['uploadId'];
    $p = http('PATCH', '/api/mobile/v1/uploads/' . $id, $content, ['token' => $token, 'raw' => true, 'headers' => ['Upload-Offset: 0', 'Content-Type: application/octet-stream']]);
    if ($p['status'] !== 200) fatal("upload chunk $kind: " . why($p));
    $a = http('POST', '/api/mobile/v1/subscription/application/documents', ['memberRef' => $memberRef, 'kind' => $kind, 'uploadId' => $id], ['token' => $token]);
    if ($a['status'] !== 201) fatal("attach $kind: " . why($a));
    return $a['json'];
}

// ── Fixtures (fictional people) ─────────────────────────

function birthDate(int $age): string
{
    return (new DateTimeImmutable('today'))->modify("-$age years")->modify('-20 days')->format('Y-m-d');
}

function tinyJpeg(int $seed): string
{
    $image = imagecreatetruecolor(8, 8);
    imagefill($image, 0, 0, imagecolorallocate($image, 40 + $seed % 200, 160, 120));
    ob_start();
    imagejpeg($image, null, 80);
    return (string)ob_get_clean();
}

/** Every required answer, "no" by default; $yes replaces answers. */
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

/** Registers an applicant through the mobile API: [token, adherentId]. */
function register(string $email, string $first, string $last, int $age, string $gender): array
{
    global $created;
    $r = http('POST', '/api/mobile/v1/auth/register', ['firstName' => $first, 'lastName' => $last, 'birthDate' => birthDate($age), 'gender' => $gender,
        'email' => $email, 'phone' => '77 000 00 0' . random_int(1, 9), 'address' => 'Quartier fictif', 'city' => 'Dakar', 'password' => 'Test-password-123',
        'cguVersion' => 'CGU-TEST']);
    if ($r['status'] !== 201) fatal("register $email: " . why($r));
    $id = (int)substr($r['json']['user']['id'], 4);
    $created['adherents'][] = $id;
    return [$r['json']['tokens']['accessToken'], $id];
}

function submit(string $token): array
{
    $q = http('GET', '/api/mobile/v1/subscription/questionnaire')['json'];
    $s = http('POST', '/api/mobile/v1/subscription/application/submit', ['declarationVersion' => $q['declaration']['version'], 'acceptedDeclaration' => true], ['token' => $token]);
    if ($s['status'] !== 200) fatal('submit: ' . why($s));
    return $s['json'];
}

/** A principal-only application, complete and submitted: [token, adherentId, applicationId]. */
function simpleApplicant(string $email, string $first, int $age, string $gender, string $productId): array
{
    [$token, $adherentId] = register($email, $first, 'Testeur', $age, $gender);
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $productId, 'members' => [
        ['ref' => 'm1', 'relation' => 'principal', 'firstName' => $first, 'lastName' => 'Testeur', 'birthDate' => birthDate($age), 'gender' => $gender,
            'answers' => answers($gender, $age)]], 'general' => generalAnswers()], ['token' => $token]);
    if ($r['status'] !== 200) fatal("application $first: " . why($r));
    attach($token, 'm1', 'photo', 'photo.jpg', 'image/jpeg', tinyJpeg($adherentId));
    attach($token, 'm1', 'identity', 'cni.pdf', 'application/pdf', Pdf::simple('CNI', ['Document de test (fictif).']));
    $app = submit($token);
    return [$token, $adherentId, (int)substr($app['id'], 4)];
}

/** A family application (principal with "yes" answers + spouse + child), with documents, submitted: [token, adherentId, applicationId, uploaded]. */
function familyApplicant(string $email, string $first, string $productId, string $coeurItem): array
{
    [$token, $adherentId] = register($email, $first, 'Testeur', 40, 'F');
    $members = [
        ['ref' => 'm1', 'relation' => 'principal', 'firstName' => $first, 'lastName' => 'Testeur', 'birthDate' => birthDate(40), 'gender' => 'F',
            'answers' => answers('F', 40, [['questionId' => 'tabac', 'value' => 'true'],
                ['questionId' => 'coeur', 'value' => 'true', 'items' => [$coeurItem], 'detail' => 'Depuis 2020 (fictif)']])],
        ['ref' => 'm2', 'relation' => 'spouse', 'firstName' => 'Moussa', 'lastName' => 'Testeur', 'birthDate' => birthDate(42), 'gender' => 'M', 'answers' => answers('M', 42)],
        ['ref' => 'm3', 'relation' => 'child', 'firstName' => 'Fatou', 'lastName' => 'Testeur', 'birthDate' => birthDate(8), 'gender' => 'F', 'answers' => answers('F', 8)],
    ];
    $r = http('PUT', '/api/mobile/v1/subscription/application', ['productId' => $productId, 'members' => $members, 'general' => generalAnswers()], ['token' => $token]);
    if ($r['status'] !== 200) fatal("application $first: " . why($r));
    $uploaded = [];
    foreach ([['m1', 'photo', 'photo-a.jpg', 'image/jpeg', tinyJpeg(1)], ['m1', 'identity', 'cni-a.pdf', 'application/pdf', Pdf::simple('CNI A', ['Fictif'])],
                 ['m2', 'photo', 'photo-m.jpg', 'image/jpeg', tinyJpeg(2)], ['m2', 'identity', 'cni-m.pdf', 'application/pdf', Pdf::simple('CNI M', ['Fictif'])],
                 ['m3', 'photo', 'photo-f.jpg', 'image/jpeg', tinyJpeg(3)], ['m3', 'birth_certificate', 'extrait.pdf', 'application/pdf', Pdf::simple('Extrait', ['Fictif'])]] as [$ref, $kind, $name, $mime, $content]) {
        attach($token, $ref, $kind, $name, $mime, $content);
        $uploaded["$ref/$kind"] = $content;
    }
    return [$token, $adherentId, (int)substr(submit($token)['id'], 4), $uploaded];
}

function findRow(array $rows, int $id): ?array
{
    foreach ($rows as $row) if ((int)$row['id'] === $id) return $row;
    return null;
}

function memberOf(array $assessment, string $ref): array
{
    foreach ($assessment['members'] as $m) if ($m['ref'] === $ref) return $m;
    return [];
}

// ── Run ─────────────────────────────────────────────────

require_once $site . '/src/core/Subscription/autoload.php';

$pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);

// Piping the output (| head) must not kill the run before its cleanup.
if (function_exists('pcntl_signal')) pcntl_signal(SIGPIPE, SIG_IGN);

if (in_array('--cleanup', $argv, true)) {
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    $found = ['adherents' => [], 'applications' => [], 'users' => [], 'profiles' => [], 'formulas' => [], 'matrix' => [], 'adjustments' => []];
    $queries = [
        'adherents' => "SELECT adherent_id FROM adherent_contacts WHERE email LIKE 'bo.%@example.test'",
        'users' => "SELECT id FROM users WHERE email LIKE 'bo.%@example.test' AND login LIKE 'bo.%'",
        'profiles' => "SELECT id FROM access_profiles WHERE name LIKE 'Test souscriptions %' AND description = 'Profil temporaire (test back-office)'",
        'formulas' => "SELECT id FROM sub_formulas WHERE code LIKE 'test\\_bo%'",
        'matrix' => "SELECT id FROM sub_matrix WHERE version LIKE 'BO-TEST-%' AND is_active = 0",
        'adjustments' => "SELECT id FROM sub_adjustments WHERE note LIKE 'Test back-office %'",
    ];
    foreach ($queries as $key => $sql) $found[$key] = array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    $activeTest = $pdo->query("SELECT COUNT(*) FROM sub_matrix WHERE version LIKE 'BO-TEST-%' AND is_active = 1")->fetchColumn();
    if ($activeTest) echo "A BO-TEST matrix version is still active: re-activate the right version in Barèmes de cotation › Matrice first.\n";
    cleanup($pdo, $site, $orgId, $found, ['settings' => null, 'matrixActive' => null, 'matrixTouched' => false]);
    foreach ($found as $key => $ids) echo "$key: " . count($ids) . "\n";
    exit(0);
}

$scratch = sys_get_temp_dir() . '/ikarange-test-backoffice-' . getmypid();
@mkdir($scratch, 0700, true);
$serverLog = $scratch . '/server.log';
$server = null;
$stamp = date('YmdHis') . bin2hex(random_bytes(2));
$created = ['adherents' => [], 'applications' => [], 'users' => [], 'profiles' => [], 'formulas' => [], 'matrix' => [], 'adjustments' => []];
$restore = ['settings' => null, 'matrixActive' => null, 'matrixTouched' => false];

try {
    step('Local server and organization');
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    ok($orgId > 0, "organization of the online subscription (#$orgId)");
    if (!SubscriptionSetup::installed($pdo)) fatal('subscription tables missing: run database/install_mobile_api.php (see dev/test-subscription-flow.php)');
    $service = new SubscriptionApplications($pdo, $orgId, 'fr');
    $stmt = $pdo->prepare('SELECT setting, value, updated_by FROM sub_settings WHERE org_id = ?');
    $stmt->execute([$orgId]);
    $restore['settings'] = $stmt->fetchAll();
    $restore['matrixActive'] = $service->matrix()->active()['id'] ?? null;
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1', '::1', 'reg:127.0.0.1', 'reg:::1')")->execute();

    $command = ['php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=-1', '-S', "127.0.0.1:$port", '-t', "$site/public", "$repo/dev/router.php"];
    $server = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'a']], $pipes, $repo,
        array_merge(getenv(), $env, ['PHP_CLI_SERVER_WORKERS' => '4']));
    if (!is_resource($server)) fatal('cannot start php -S');
    $up = false;
    for ($i = 0; $i < 50 && !$up; $i++) {
        usleep(100000);
        $up = http('GET', '/api/souscriptions', null, ['headers' => ['Accept: application/json']])['status'] === 401;
    }
    ok($up, "server answers on port $port");

    step('Staff sessions');
    $credentials = [];
    $credFile = "$repo/dev/.local-credentials";
    if (is_file($credFile)) {
        foreach (file($credFile, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^(login|password)=(.*)$/', trim($line), $m)) $credentials[$m[1]] = $m[2];
        }
    }
    $admin = null;
    if (!empty($credentials['login']) && !empty($credentials['password'])) {
        $exists = $pdo->prepare('SELECT COUNT(*) FROM users WHERE login = ? AND is_active = 1');
        $exists->execute([$credentials['login']]);
        if ((int)$exists->fetchColumn() > 0) $admin = staffLogin($credentials['login'], $credentials['password']);
        echo '  ' . ($admin ? 'signed in as ' . $credentials['login'] . ' (dev/.local-credentials)' : $credentials['login'] . ' not usable in the local database: temporary administrator') . "\n";
    }
    unset($credentials);
    $tempPassword = bin2hex(random_bytes(12));
    $newUser = function (string $login, string $role, ?int $profileId) use ($pdo, $orgId, $tempPassword, &$created): void {
        $pdo->prepare('INSERT INTO users (org_id, login, password_hash, full_name, email, role, profile_id, is_active, is_super) VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0)')
            ->execute([$orgId, $login, password_hash($tempPassword, PASSWORD_DEFAULT), 'Test back-office ' . $login, $login . '@example.test', $role, $profileId]);
        $created['users'][] = (int)$pdo->lastInsertId();
    };
    if (!$admin) {
        $newUser("bo.admin.$stamp", 'administrateur', null);
        $admin = staffLogin("bo.admin.$stamp", $tempPassword);
    }
    ok($admin !== null && $admin->csrf !== '', 'administrator signed in, CSRF token read from the page');
    if (!$admin) fatal('no staff session');
    $newUser("bo.noperm.$stamp", 'gestionnaire', null);
    $pdo->prepare('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, 1)')
        ->execute([$orgId, "Test souscriptions $stamp", 'Profil temporaire (test back-office)', json_encode(['dashboard', 'souscriptions'])]);
    $profileId = (int)$pdo->lastInsertId();
    $created['profiles'][] = $profileId;
    $newUser("bo.underwriter.$stamp", 'gestionnaire', $profileId);
    $noPerm = staffLogin("bo.noperm.$stamp", $tempPassword);
    $underwriter = staffLogin("bo.underwriter.$stamp", $tempPassword);
    ok($noPerm !== null && $underwriter !== null, 'temporary staff without / with the "souscriptions" permission signed in');

    step('Access control');
    $anon = http('GET', '/api/souscriptions', null, ['headers' => ['Accept: application/json']]);
    ok($anon['status'] === 401, 'API without session → 401', why($anon));
    foreach (['/souscriptions', '/baremes-cotation', '/ajustement-annuel', '/souscriptions/1'] as $page) {
        $r = http('GET', $page);
        ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/login', "page $page without session → /login");
    }
    foreach (['/api/souscriptions', '/api/souscriptions/ajustement', '/api/baremes-cotation/formulas', '/api/baremes-cotation/settings', '/api/baremes-cotation/matrix'] as $api) {
        $r = $noPerm->get($api);
        ok($r['status'] === 403, "$api without the permission → 403", why($r));
    }
    $r = $noPerm->page('/souscriptions');
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/', 'page without the permission → redirect to the dashboard');
    $r = $underwriter->get('/api/souscriptions');
    ok($r['status'] === 200, 'access profile with "souscriptions" → 200', why($r));
    $r = $underwriter->page('/');
    ok(str_contains($r['body'], 'href="/souscriptions"'), 'nav shows Souscriptions for the profile');
    $r = $noPerm->page('/');
    ok(!str_contains($r['body'], 'href="/souscriptions"'), 'nav hides Souscriptions without the permission');

    step('Applicants (fictional, mobile API)');
    $products = http('GET', '/api/mobile/v1/products')['json'] ?? [];
    $product = null;
    foreach ($products as $p) if (($p['highlight'] ?? false) || $product === null) $product = $p;
    ok($product !== null, 'a formula to subscribe to');
    $questionnaire = http('GET', '/api/mobile/v1/subscription/questionnaire')['json'];
    $coeurItem = null;
    foreach ($questionnaire['sections'] as $section) foreach ($section['questions'] as $q) if ($q['id'] === 'coeur') $coeurItem = $q['items'][0]['id'];

    // A: family (principal + spouse + child) with a few "yes" answers. D: the same family, left in review.
    $emailA = "bo.a.$stamp@example.test";
    [$tokenA, $adherentA, $appA, $uploaded] = familyApplicant($emailA, 'Aminata', $product['id'], $coeurItem);
    [$tokenB, $adherentB, $appB] = simpleApplicant("bo.b.$stamp@example.test", 'Babacar', 35, 'M', $product['id']);
    [$tokenC, $adherentC, $appC] = simpleApplicant("bo.c.$stamp@example.test", 'Coumba', 30, 'F', $product['id']);
    [, , $appD] = familyApplicant("bo.d.$stamp@example.test", 'Dieynaba', $product['id'], $coeurItem);
    $created['applications'] = [$appA, $appB, $appC, $appD];
    ok($appA > 0 && $appB > 0 && $appC > 0 && $appD > 0, "four applications submitted (#$appA and #$appD families of 3, #$appB, #$appC)");

    step('Queue');
    $r = $admin->get('/api/souscriptions');
    ok($r['status'] === 200 && is_array($r['json']['data'] ?? null), 'GET /api/souscriptions', why($r));
    $rows = $r['json']['data'];
    $rowA = findRow($rows, $appA);
    ok($rowA !== null && $rowA['status'] === 'submitted' && $rowA['members'] === 3 && $rowA['applicant'] === 'Aminata Testeur'
        && $rowA['email'] === $emailA && $rowA['formula'] === $product['name'] && is_int($rowA['totalPremium']) && $rowA['totalPremium'] > 0
        && in_array($rowA['decision'], ['standard', 'surcharge', 'review', 'ineligible'], true) && $rowA['submittedAt'] !== null,
        'row: number, applicant, e-mail, 3 beneficiaries, formula, estimate, decision, status, dates');
    ok(($r['json']['counts']['submitted'] ?? 0) >= 3 && count($r['json']['counts']) === 7, 'counts per status (every status present)');
    ok(array_key_exists('loaded', $r['json']['matrix'] ?? []) && is_bool($r['json']['provisionalPricing'] ?? null), 'matrix and provisional flags');
    $positions = array_flip(array_map(fn($row) => (int)$row['id'], $rows));
    ok(isset($positions[$appA], $positions[$appB], $positions[$appC], $positions[$appD]) && $positions[$appA] < $positions[$appB]
        && $positions[$appB] < $positions[$appC] && $positions[$appC] < $positions[$appD],
        'submitted applications oldest first');
    $firstOther = null;
    foreach ($rows as $i => $row) if ($row['status'] !== 'submitted') { $firstOther = $i; break; }
    $lastSubmitted = null;
    foreach ($rows as $i => $row) if ($row['status'] === 'submitted') $lastSubmitted = $i;
    ok($firstOther === null || $lastSubmitted === null || $lastSubmitted < $firstOther, 'submitted applications listed first');
    ok(!array_filter($rows, fn($row) => $row['status'] === 'draft'), 'drafts hidden by default');
    $r = $admin->get('/api/souscriptions?search=' . rawurlencode($emailA));
    ok(count($r['json']['data'] ?? []) === 1 && (int)$r['json']['data'][0]['id'] === $appA, 'search by e-mail');
    $numberC = findRow($rows, $appC)['number'];
    $r = $admin->get('/api/souscriptions?search=' . rawurlencode($numberC));
    ok(count($r['json']['data'] ?? []) === 1 && (int)$r['json']['data'][0]['id'] === $appC, 'search by application number');
    $r = $admin->get('/api/souscriptions?status=submitted');
    ok($r['json']['data'] && !array_filter($r['json']['data'], fn($row) => $row['status'] !== 'submitted'), 'status filter');

    step('Detail');
    $r = $admin->get("/api/souscriptions/$appA");
    ok($r['status'] === 200, "GET /api/souscriptions/$appA", why($r));
    $view = $r['json']['data'];
    ok($view['status']['code'] === 'submitted' && $view['canDecide'] === true && $view['canApprove'] === true && $view['canReject'] === true
        && $view['canRequestInfo'] === true && $view['canRecordPayment'] === false && $view['paymentDateMin'] === null, 'status and allowed actions');
    ok($view['applicant']['email'] === $emailA && $view['applicant']['city'] === 'Dakar' && $view['applicant']['address'] === 'Quartier fictif', 'applicant contacts');
    ok(count($view['members']) === 3 && count($view['members'][0]['answers']) > 10, 'answers of each beneficiary (with labels)');
    $m1 = memberOf($view['assessment'], 'm1');
    $itemIds = array_column($m1['items'] ?? [], 'itemId');
    ok(in_array('tabac', $itemIds, true) && in_array($coeurItem, $itemIds, true), 'matrix items of the "yes" answers (proposed level, family)');
    ok(array_filter($m1['flags'] ?? [], fn($f) => $f['code'] === 'bmi') && array_filter($m1['flags'], fn($f) => $f['code'] === 'blood_pressure'), 'BMI and blood-pressure flags');
    ok(count($view['documents']) === 6 && !array_filter($view['documents'], fn($d) => isset($d['path'])), '6 documents, no storage path');
    ok(!preg_match('#subscriptions/\d+/applications#', $r['body']) && !str_contains($r['body'], '"path"'), 'no storage path anywhere in the response');
    ok(count($view['familyOptions']) >= 10 && !array_filter($view['familyOptions'], fn($o) => in_array($o['id'], ['lifestyle', 'history'], true)), 'pathology families for the decision editor');
    ok(in_array('submitted', array_column($view['events'], 'event'), true), 'history (events)');
    ok(in_array('application_submitted', array_column($view['mails'], 'event'), true), 'mail log');
    ok(count($view['general']) === 3 && isset($view['requirements']['requiredDocuments']), 'general answers and required documents');
    $r = $admin->get('/api/souscriptions/99999999');
    ok($r['status'] === 404 && ($r['json']['code'] ?? '') === 'not_found', 'unknown application → 404 not_found');

    step('Documents (decrypted, authenticated)');
    $allMatch = true;
    $photoId = null;
    $pdfId = null;
    foreach ($view['documents'] as $d) {
        $r = $admin->get("/api/souscriptions/$appA/documents/{$d['id']}");
        $expected = $uploaded[$d['memberRef'] . '/' . $d['kind']] ?? null;
        if ($r['status'] !== 200 || $r['body'] !== $expected || !str_starts_with($r['headers']['content-disposition'] ?? '', 'attachment')) $allMatch = false;
        if ($d['kind'] === 'photo') $photoId ??= $d['id'];
        if ($d['kind'] === 'identity') $pdfId ??= $d['id'];
    }
    ok($allMatch, 'every document downloads with its original bytes (attachment)');
    $r = $admin->get("/api/souscriptions/$appA/documents/$photoId?inline=1");
    ok($r['status'] === 200 && str_starts_with($r['headers']['content-disposition'] ?? '', 'inline') && $r['headers']['content-type'] === 'image/jpeg'
        && ($r['headers']['x-content-type-options'] ?? '') === 'nosniff', 'photo preview inline (nosniff)');
    $r = $admin->get("/api/souscriptions/$appA/documents/$pdfId?inline=1");
    ok($r['status'] === 200 && str_starts_with($r['headers']['content-disposition'] ?? '', 'attachment'), 'PDF never inline');
    $r = $admin->get("/api/souscriptions/$appB/documents/$photoId");
    ok($r['status'] === 404, 'document of another application → 404');
    $r = http('GET', "/api/souscriptions/$appA/documents/$photoId", null, ['headers' => ['Accept: application/json']]);
    ok($r['status'] === 401, 'document without session → 401');
    $r = $noPerm->get("/api/souscriptions/$appA/documents/$photoId");
    ok($r['status'] === 403, 'document without the permission → 403');

    step('Live preview (nothing saved)');
    $t0 = $view['assessment']['totalPremium'];
    $p1 = memberOf($view['assessment'], 'm1');
    $p3 = memberOf($view['assessment'], 'm3');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m1' => ['extraRate' => 10]]]], false);
    ok($r['status'] === 403, 'POST without CSRF token → 403');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m1' => ['extraRate' => 10]]]]);
    $n1 = memberOf($r['json']['data']['assessment'] ?? ['members' => []], 'm1');
    $expectedRate = max(0, $p1['surchargeRate'] + 10);
    ok($r['status'] === 200 && $n1['surchargeRate'] === $expectedRate && $n1['premium'] === (int)round($p1['basePremium'] * (100 + $expectedRate) / 100)
        && $r['json']['data']['assessment']['totalPremium'] === $t0 - $p1['premium'] + $n1['premium'], 'extra rate +10 recomputes the premium and the total', why($r));
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m3' => ['accepted' => false]]]]);
    $n3 = memberOf($r['json']['data']['assessment'], 'm3');
    ok($n3['accepted'] === false && $n3['premium'] === 0 && $r['json']['data']['assessment']['totalPremium'] === $t0 - $p3['premium'], 'refusing a beneficiary removes their premium');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m1' => ['families' => ['coeur' => ['level' => 4]]]]]]);
    $n1 = memberOf($r['json']['data']['assessment'], 'm1');
    $coeurLabel = '';
    foreach ($view['familyOptions'] as $o) if ($o['id'] === 'coeur') $coeurLabel = $o['label'];
    ok(in_array($coeurLabel, $n1['exclusions'], true), 'family at level 4 → excluded (special conditions)');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m2' => ['families' => ['poumons' => ['level' => 3, 'rate' => 20]]]]]]);
    $n2 = memberOf($r['json']['data']['assessment'], 'm2');
    $p2 = memberOf($view['assessment'], 'm2');
    ok($n2['surchargeRate'] === $p2['surchargeRate'] + 20 && $n2['premium'] === (int)round($p2['basePremium'] * (100 + $n2['surchargeRate']) / 100), 'family raised to level 3 at 20 % by staff');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m1' => ['exclusions' => ['Exclusion test']]]]]);
    ok(memberOf($r['json']['data']['assessment'], 'm1')['exclusions'] === ['Exclusion test'], 'exclusions list edited by staff');
    $r = $admin->get("/api/souscriptions/$appA");
    ok($r['json']['data']['decision'] === null && $r['json']['data']['status']['code'] === 'submitted', 'preview saved nothing');

    step('Approve (contract pending payment + payment link)');
    $decision = ['members' => ['m1' => ['extraRate' => 10, 'exclusions' => ['Exclusion test']], 'm2' => ['families' => ['poumons' => ['level' => 3, 'rate' => 20]]]]];
    $preview = $admin->post("/api/souscriptions/$appA/preview", ['decision' => $decision])['json']['data']['assessment'];
    $r = $admin->post("/api/souscriptions/$appA/approve", ['decision' => $decision, 'note' => 'Acceptée avec exclusion (test).']);
    ok($r['status'] === 200 && ($r['json']['ok'] ?? false), 'POST approve', why($r));
    $view = $r['json']['data'];
    ok($view['status']['code'] === 'approved' && $view['policy']['status'] === 'pending_payment' && $view['policy']['totalPremium'] === $preview['totalPremium'],
        'approved: contract pending payment at the previewed premium');
    ok(preg_match('/^[A-Z0-9]{2,6}-\d{4}-\d{6}$/', (string)$view['policy']['number']) === 1, 'contract number');
    ok(($view['message']['level'] ?? '') === 'success' && $view['decision']['note'] === 'Acceptée avec exclusion (test).', 'approval note stored');
    ok($view['canRecordPayment'] === true && $view['canDecide'] === false && $view['canApprove'] === false && $view['canReject'] === false, 'payment actions available, decision closed');
    ok($view['paymentDateMin'] === date('Y-m-d'), 'manual payment allowed from the approval date');
    ok(($view['paymentLink']['sent_to'] ?? '') === $emailA && $view['paymentLink']['revoked_at'] === null, 'payment link sent to the applicant');
    ok(in_array('application_approved', array_column($view['mails'], 'event'), true), 'approval e-mail logged');
    ok(memberOf($view['assessment'], 'm1')['exclusions'] === ['Exclusion test'], 'decision frozen in the assessment');
    $r = $admin->post("/api/souscriptions/$appA/approve", ['decision' => []]);
    ok($r['status'] === 409 && ($r['json']['code'] ?? '') === 'invalid_status', 'approving twice → 409');
    $r = $admin->post("/api/souscriptions/$appA/request-info", ['message' => 'x']);
    ok($r['status'] === 409, 'request info after approval → 409');
    $mobile = http('GET', '/api/mobile/v1/subscription/application', null, ['token' => $tokenA])['json']['application'] ?? [];
    ok(($mobile['status']['code'] ?? '') === 'approved' && ($mobile['policy']['amountDue'] ?? 0) === $preview['totalPremium'], 'the app sees the approval and the amount due');

    step('Re-send payment link');
    $policyA = (int)$view['policy']['id'];
    $links = fn() => (int)$pdo->query("SELECT COUNT(*) FROM sub_payment_links WHERE policy_id = $policyA")->fetchColumn();
    $revoked = fn() => (int)$pdo->query("SELECT COUNT(*) FROM sub_payment_links WHERE policy_id = $policyA AND revoked_at IS NOT NULL")->fetchColumn();
    $before = $links();
    $r = $admin->post("/api/souscriptions/$appA/resend-link");
    ok($r['status'] === 200 && $links() === $before + 1 && $revoked() === $before, 'new link, previous one revoked', why($r));
    ok(count(array_filter($r['json']['data']['mails'], fn($m) => $m['event'] === 'application_approved')) === 2
        && in_array('payment_link_sent', array_column($r['json']['data']['events'], 'event'), true), 'e-mail sent again, event logged');

    step('Manual payment → activation');
    $due = $view['policy']['totalPremium'];
    $today = date('Y-m-d');
    $cases = [
        'wrong amount' => [['method' => 'transfer', 'reference' => 'VIR-1', 'date' => $today, 'amount' => $due - 1], 'amount'],
        'unknown method' => [['method' => 'bitcoin', 'reference' => 'VIR-1', 'date' => $today, 'amount' => $due], 'method'],
        'future date' => [['method' => 'transfer', 'reference' => 'VIR-1', 'date' => date('Y-m-d', strtotime('+2 days')), 'amount' => $due], 'date'],
        'date years before the approval' => [['method' => 'transfer', 'reference' => 'VIR-1', 'date' => '2019-03-01', 'amount' => $due], 'date'],
        'date before the approval' => [['method' => 'transfer', 'reference' => 'VIR-1', 'date' => date('Y-m-d', strtotime('-1 day')), 'amount' => $due], 'date'],
        'no reference' => [['method' => 'cash', 'reference' => '', 'date' => $today, 'amount' => $due], 'reference'],
        'amount not a number' => [['method' => 'cash', 'reference' => 'R', 'date' => $today, 'amount' => 'abc'], 'amount'],
    ];
    foreach ($cases as $label => [$body, $field]) {
        $r = $admin->post("/api/souscriptions/$appA/payment", $body);
        ok($r['status'] === 422 && isset($r['json']['fields'][$field]), "payment refused: $label (fields.$field)", why($r));
    }
    $r = $admin->get("/api/souscriptions/$appA/facture");
    ok($r['status'] === 404, 'no invoice before payment');
    $reference = 'VIR-TEST-' . substr($stamp, -6);
    $r = $admin->post("/api/souscriptions/$appA/payment", ['method' => 'transfer', 'reference' => $reference, 'date' => $today, 'amount' => $due]);
    ok($r['status'] === 200, 'POST payment (transfer, amount due)', why($r));
    $view = $r['json']['data'] ?? [];
    ok(($view['status']['code'] ?? '') === 'active' && ($view['policy']['status'] ?? '') === 'active' && $view['policy']['startDate'] === $today, 'contract active from the payment date');
    ok(isset($view['invoice']['number']) && preg_match('/^FAC-\d{4}-\d{5}$/', $view['invoice']['number']) === 1 && $view['invoice']['payment_reference'] === $reference, 'invoice issued');
    ok((bool)array_filter($view['payments'], fn($p) => $p['status'] === 'succeeded' && $p['method'] === 'transfer' && (int)$p['amount'] === $due), 'payment recorded as succeeded');
    $numbers = array_filter(array_column($view['policy']['snapshot']['beneficiaries'] ?? [], 'memberNumber'));
    ok(count($numbers) === 3, 'member number for every beneficiary');
    $events = array_column($view['events'], 'event');
    ok(in_array('manual_payment', $events, true) && in_array('activated', $events, true), 'events: manual payment, activation');
    ok(in_array('payment_received', array_column($view['mails'], 'event'), true), 'payment e-mail logged');
    $r = $admin->post("/api/souscriptions/$appA/resend-link");
    ok($r['status'] === 409, 'payment link after activation → 409');
    $r = $admin->post("/api/souscriptions/$appA/payment", ['method' => 'cash', 'reference' => 'R2', 'date' => $today, 'amount' => $due]);
    ok($r['status'] === 409, 'second payment → 409');
    foreach (['contrat', 'facture'] as $kind) {
        $r = $admin->get("/api/souscriptions/$appA/$kind");
        ok($r['status'] === 200 && ($r['headers']['content-type'] ?? '') === 'application/pdf' && str_starts_with($r['body'], '%PDF')
            && str_starts_with($r['headers']['content-disposition'] ?? '', 'attachment'), "$kind PDF");
    }
    $r = $admin->get("/api/souscriptions/$appC/contrat");
    ok($r['status'] === 404, 'no contract PDF without a contract');

    step('Two staff sessions at the same moment');
    [$one, $two] = postTogether([[$admin, "/api/souscriptions/$appC/approve", ['decision' => []]], [$underwriter, "/api/souscriptions/$appC/approve", ['decision' => []]]]);
    $statuses = [$one['status'], $two['status']];
    sort($statuses);
    $loser = $one['status'] === 409 ? $one : $two;
    ok($statuses === [200, 409] && in_array($loser['json']['code'] ?? '', ['invalid_status', 'busy'], true), 'approve twice at once: 200 + 409 (JSON, never a 500)', implode('/', $statuses));
    $policiesC = $pdo->prepare('SELECT id, status FROM mobile_policies WHERE adherent_id = ?');
    $policiesC->execute([$adherentC]);
    $policiesC = $policiesC->fetchAll();
    ok(count($policiesC) === 1 && $policiesC[0]['status'] === 'pending_payment', 'one contract');
    $viewC = $admin->get("/api/souscriptions/$appC")['json']['data'];
    ok(count(array_filter($viewC['mails'], fn($m) => $m['event'] === 'application_approved')) === 1
        && count(array_filter($viewC['events'], fn($e) => $e['event'] === 'approved')) === 1, 'one approval e-mail (one payment link), one event');
    $dueC = $viewC['policy']['totalPremium'];
    [$one, $two] = postTogether([[$admin, "/api/souscriptions/$appC/payment", ['method' => 'cash', 'reference' => 'REC-S1', 'date' => $today, 'amount' => $dueC]],
        [$underwriter, "/api/souscriptions/$appC/payment", ['method' => 'cash', 'reference' => 'REC-S2', 'date' => $today, 'amount' => $dueC]]]);
    $statuses = [$one['status'], $two['status']];
    sort($statuses);
    ok($statuses === [200, 409], 'manual payment recorded twice at once (double click): 200 + 409', implode('/', $statuses));
    $viewC = $admin->get("/api/souscriptions/$appC")['json']['data'];
    ok(count(array_filter($viewC['payments'], fn($p) => $p['status'] === 'succeeded')) === 1 && $viewC['status']['code'] === 'active'
        && count(array_filter($viewC['events'], fn($e) => $e['event'] === 'manual_payment')) === 1, 'one succeeded payment, contract active');
    foreach ($pdo->query('SELECT dependent_id FROM adherent_links WHERE policy_id = ' . (int)$viewC['policy']['id'])->fetchAll(PDO::FETCH_COLUMN) as $d) $created['adherents'][] = (int)$d;

    step('Request information → resubmission → reject');
    $r = $admin->post("/api/souscriptions/$appB/request-info", ['message' => '  ']);
    ok($r['status'] === 422 && isset($r['json']['fields']['message']), 'message required');
    $r = $admin->post("/api/souscriptions/$appB/request-info", ['message' => "Merci de joindre le compte rendu d'hospitalisation (test)."]);
    ok($r['status'] === 200 && $r['json']['data']['status']['code'] === 'info_requested' && $r['json']['data']['message']['level'] === 'warning'
        && $r['json']['data']['canRequestInfo'] === false && $r['json']['data']['canApprove'] === false && $r['json']['data']['canDecide'] === false
        && $r['json']['data']['canReject'] === true, 'information requested: rejection only until the applicant resubmits', why($r));
    ok(in_array('information_requested', array_column($r['json']['data']['mails'], 'event'), true), 'e-mail to the applicant logged');
    $early = $admin->post("/api/souscriptions/$appB/approve", ['decision' => []]);
    ok($early['status'] === 409 && ($early['json']['code'] ?? '') === 'invalid_status', 'approve while information is requested → 409', why($early));
    $mobile = http('GET', '/api/mobile/v1/subscription/application', null, ['token' => $tokenB])['json']['application'] ?? [];
    ok(($mobile['status']['code'] ?? '') === 'info_requested' && ($mobile['canEdit'] ?? false) === true && str_contains($mobile['message']['text'] ?? '', 'compte rendu'), 'the app shows the request and allows editing');
    $r = $admin->post("/api/souscriptions/$appB/request-info", ['message' => 'encore']);
    ok($r['status'] === 409, 'second request while waiting → 409');
    submit($tokenB);
    $r = $admin->get("/api/souscriptions/$appB");
    ok($r['json']['data']['status']['code'] === 'submitted' && in_array('resubmitted', array_column($r['json']['data']['events'], 'event'), true), 'resubmitted by the applicant');
    $r = $admin->post("/api/souscriptions/$appB/reject", ['reason' => '']);
    ok($r['status'] === 422 && isset($r['json']['fields']['reason']), 'reason required');
    $r = $admin->post("/api/souscriptions/$appB/reject", ['reason' => 'Dossier incomplet (test).']);
    ok($r['status'] === 200 && $r['json']['data']['status']['code'] === 'rejected' && $r['json']['data']['message']['text'] === 'Dossier incomplet (test).', 'rejected with the reason', why($r));
    ok(in_array('application_rejected', array_column($r['json']['data']['mails'], 'event'), true), 'rejection e-mail logged');
    $r = $admin->post("/api/souscriptions/$appB/approve", ['decision' => []]);
    ok($r['status'] === 409, 'approving a rejected application → 409');
    $r = $admin->post("/api/souscriptions/$appB/unknown-action");
    ok($r['status'] === 404, 'unknown action → 404');

    step('Barèmes de cotation: formulas');
    $r = $admin->get('/api/baremes-cotation/formulas');
    ok($r['status'] === 200 && count($r['json']['data']) >= 1 && is_bool($r['json']['provisional']), 'list (active and inactive)', why($r));
    $formulaBody = ['name' => "Formule test BO $stamp", 'code' => "test_bo_$stamp", 'tagline' => 'Test', 'description' => 'Formule fictive du test back-office',
        'coverageRate' => 70, 'territorialities' => [['code' => 'SN', 'label' => 'Sénégal']], 'annualLimit' => 1000000, 'feesAmount' => 5000,
        'maxDependents' => 3, 'exclusions' => ['Esthétique'], 'deductibleLabel' => 'Aucune', 'highlight' => false, 'provisional' => true, 'isActive' => false,
        'sortOrder' => 99, 'prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 60, 'amount' => 100000], ['beneficiary' => 'child', 'ageMin' => 0, 'ageMax' => 25, 'amount' => 40000]],
        'guarantees' => [['label' => 'Consultations', 'rateLabel' => '70 %', 'limitLabel' => '200 000 F / an', 'description' => '']]];
    $r = $admin->post('/api/baremes-cotation/formulas', $formulaBody);
    $formulaId = (int)($r['json']['id'] ?? 0);
    if ($formulaId) $created['formulas'][] = $formulaId;
    ok($r['status'] === 201 && $formulaId > 0 && count($r['json']['data']['prices']) === 2 && count($r['json']['data']['guarantees']) === 1
        && $r['json']['data']['isActive'] === false && $r['json']['data']['provisional'] === true, 'create (prices, guarantees, inactive, provisional)', why($r));
    $update = ['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 55, 'amount' => 100000], ['beneficiary' => 'principal', 'ageMin' => 56, 'ageMax' => 70, 'amount' => 150000],
        ['beneficiary' => 'spouse', 'ageMin' => 0, 'ageMax' => 70, 'amount' => 90000]], 'name' => "Formule test BO $stamp (modifiée)", 'provisional' => false] + $formulaBody;
    $r = $admin->post("/api/baremes-cotation/formulas/$formulaId", $update);
    ok($r['status'] === 200 && count($r['json']['data']['prices']) === 3 && str_ends_with($r['json']['data']['name'], '(modifiée)') && $r['json']['data']['provisional'] === false, 'update (price table replaced)', why($r));
    $r = $admin->post("/api/baremes-cotation/formulas/$formulaId", ['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 50, 'amount' => 1], ['beneficiary' => 'principal', 'ageMin' => 40, 'ageMax' => 70, 'amount' => 2]]] + $formulaBody);
    ok($r['status'] === 422 && str_contains($r['json']['error'] ?? '', 'chevauchent'), 'overlapping age bands → 422');
    $r = $admin->post('/api/baremes-cotation/formulas', ['name' => ''] + $formulaBody);
    ok($r['status'] === 422, 'name required → 422');
    $r = $admin->post('/api/baremes-cotation/formulas', ['coverageRate' => 150, 'code' => "test_bo2_$stamp"] + $formulaBody);
    ok($r['status'] === 422, 'coverage rate over 100 → 422');
    $r = $admin->post('/api/baremes-cotation/formulas', $formulaBody);
    ok($r['status'] === 422 && str_contains($r['json']['error'] ?? '', 'existe déjà'), 'duplicate code → 422');
    $r = $admin->delete("/api/baremes-cotation/formulas/$formulaId");
    ok($r['status'] === 200 && ($r['json']['result'] ?? '') === 'deleted', 'delete (unused formula)', why($r));
    if (($r['json']['result'] ?? '') === 'deleted') $created['formulas'] = [];
    $r = $admin->get('/api/baremes-cotation/formulas');
    ok(!findRow($r['json']['data'], $formulaId), 'deleted formula gone');

    step('Barèmes de cotation: settings');
    $r = $admin->get('/api/baremes-cotation/settings');
    $settings = $r['json']['data'] ?? [];
    ok($r['status'] === 200 && !array_diff(['ageRules', 'waitingPeriods', 'spAdjustment', 'notifyEmails', 'paymentLinkDays', 'memberNumberPrefix'], array_keys($settings)), 'every setting', why($r));
    $days = (int)$settings['paymentLinkDays'];
    $r = $admin->post('/api/baremes-cotation/settings', ['paymentLinkDays' => $days === 90 ? 89 : $days + 1]);
    ok($r['status'] === 200 && $r['json']['data']['paymentLinkDays'] === ($days === 90 ? 89 : $days + 1), 'update one setting', why($r));
    $r = $admin->post('/api/baremes-cotation/settings', ['paymentLinkDays' => $days, 'memberNumberPrefix' => 'x']);
    ok($r['status'] === 422 && str_contains($r['json']['error'] ?? '', 'Préfixe'), 'invalid prefix → 422');
    ok((new SubscriptionSettings($pdo, $orgId))->get('paymentLinkDays') === ($days === 90 ? 89 : $days + 1), 'nothing stored when one value is invalid');
    $r = $admin->post('/api/baremes-cotation/settings', ['notifyEmails' => 'pas-une-adresse']);
    ok($r['status'] === 422, 'invalid e-mail → 422');
    $r = $admin->post('/api/baremes-cotation/settings', ['nope' => 1]);
    ok($r['status'] === 422, 'unknown setting → 422');
    $r = $admin->post('/api/baremes-cotation/settings', array_intersect_key($settings, array_flip(['ageRules', 'waitingPeriods', 'spAdjustment', 'notifyEmails', 'paymentLinkDays', 'memberNumberPrefix'])));
    ok($r['status'] === 200 && $r['json']['data'] == $settings, 'every setting saved back unchanged', why($r));

    step('Annual adjustment (S/P)');
    // A validated reimbursement of the spouse of contract A (fictional amount).
    $spouseId = (int)$pdo->query("SELECT dependent_id FROM adherent_links WHERE policy_id = $policyA AND relation = 'spouse'")->fetchColumn();
    $pdo->prepare("INSERT INTO remboursements (org_id, adherent_id, numero, type_acte, date_soins, montant, montant_rembourse, motif, statut, date_validation)
                   VALUES (?, ?, ?, 'consultation', ?, 20000, 12345, 'Test back-office (fictif)', 'valide', ?)")
        ->execute([$orgId, $spouseId, 'RMB-BO-' . $stamp, $today, $today]);
    $r = $admin->get('/api/souscriptions/ajustement');
    $adj = $r['json']['data'] ?? [];
    $expectedFrom = (new DateTimeImmutable($today))->modify('-12 months')->modify('+1 day')->format('Y-m-d');
    ok($r['status'] === 200 && $adj['periodEnd'] === $today && $adj['periodStart'] === $expectedFrom, 'default period: the last 12 months', why($r));
    $contract = null;
    foreach ($adj['contracts'] ?? [] as $c) if ($c['policyId'] === $policyA) $contract = $c;
    ok($contract !== null && $contract['premiums'] === $due && $contract['claims'] === 12345 && $contract['reimbursements'] === 12345 && $contract['members'] === 3
        && abs($contract['ratio'] - round(12345 * 100 / $due, 2)) < 0.01 && $contract['applicationId'] === $appA, 'per-contract breakdown (premiums, claims, S/P)');
    ok($adj['premiums'] >= $due && $adj['claims'] >= 12345 && $adj['premiums'] === array_sum(array_column($adj['contracts'], 'premiums'))
        && $adj['claims'] === array_sum(array_column($adj['contracts'], 'claims')), 'breakdown adds up to the portfolio totals');
    ok($adj['ratio'] !== null && $adj['bracket'] !== null && count($adj['brackets']) >= 1 && ($adj['revision'] === ($adj['proposedRate'] === null)), 'ratio, bracket and proposal');
    $r = $admin->get('/api/souscriptions/ajustement?from=2026-12-31&to=2026-01-01');
    ok($r['status'] === 422, 'invalid period → 422');
    $r = $admin->post('/api/souscriptions/ajustement', ['decision' => 'majoration', 'decidedRate' => $adj['proposedRate'] ?? 0, 'note' => "Test back-office $stamp"]);
    $adjustmentId = (int)($r['json']['id'] ?? 0);
    if ($adjustmentId) $created['adjustments'][] = $adjustmentId;
    ok($r['status'] === 200 && $adjustmentId > 0, 'decision recorded', why($r));
    $r = $admin->post('/api/souscriptions/ajustement', ['decision' => 'majoration']);
    ok($r['status'] === 422, 'majoration without a rate → 422');
    $r = $admin->post('/api/souscriptions/ajustement', ['decision' => 'n_importe_quoi', 'decidedRate' => 5]);
    ok($r['status'] === 422, 'unknown decision → 422');
    $r = $admin->get('/api/souscriptions/ajustement');
    $h = $r['json']['history'][0] ?? [];
    ok((int)($h['id'] ?? 0) === $adjustmentId && $h['decision'] === 'majoration' && $h['decisionLabel'] === 'Majoration'
        && $h['note'] === "Test back-office $stamp" && (int)$h['premiums'] === $adj['premiums'], 'history shows the decision');

    step('Pages render');
    foreach (['/souscriptions' => 'subscriptionsQueue', "/souscriptions/$appA" => 'subscriptionDetail', '/baremes-cotation' => 'baremesCotationPage',
                 '/ajustement-annuel' => 'adjustmentPage', '/applications-mobiles' => 'href="/souscriptions"', '/gestion-acces' => "key: 'souscriptions'"] as $page => $marker) {
        $r = $admin->page($page);
        ok($r['status'] === 200 && str_contains($r['body'], $marker) && !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error)\b.*?\bon line\b/', $r['body']), "page $page");
    }
    $r = $admin->page('/souscriptions/99999999');
    ok($r['status'] === 200, 'detail page of an unknown application renders (the API answers 404)');
    $r = $admin->post('/api/assistant', ['query' => 'souscriptions']);
    ok(($r['json']['link'] ?? '') === '/souscriptions', 'assistant: "souscriptions" → /souscriptions');
    $r = $admin->post('/api/assistant', ['query' => 'baremes de cotation']);
    ok(($r['json']['link'] ?? '') === '/baremes-cotation', 'assistant: "barèmes de cotation" → /baremes-cotation');

    step('Barèmes de cotation: matrix (made-up SAMPLE values; the active matrix is restored)');
    $r = $admin->get('/api/baremes-cotation/matrix');
    $matrixView = $r['json']['data'] ?? [];
    ok($r['status'] === 200 && count($matrixView['items'] ?? []) > 50 && is_array($matrixView['versions'] ?? null), 'matrix view (questionnaire items, versions)', why($r));
    ok(($matrixView['active']['id'] ?? null) === $restore['matrixActive'], 'active version reported');
    $sample = ['version' => "BO-TEST-$stamp", 'source' => 'test back-office (valeurs fictives)', 'rules' => ['maxSurchargedFamilies' => 2],
        'families' => ['coeur' => 'Cœur (test)', 'lifestyle' => 'Mode de vie', 'history' => 'Antécédents'],
        'items' => ['tabac' => ['family' => 'lifestyle', 'level3Rate' => 7], $coeurItem => ['family' => 'coeur', 'level3Rate' => 12], 'hospitalisation' => ['family' => 'history', 'toDefine' => true]]];
    $restore['matrixTouched'] = true;
    $r = $admin->post('/api/baremes-cotation/matrix', ['data' => $sample]);
    $sampleId = (int)($r['json']['id'] ?? 0);
    if ($sampleId) $created['matrix'][] = $sampleId;
    ok($r['status'] === 201 && $sampleId > 0 && count($r['json']['warnings'] ?? []) > 0, 'save as a new version (validation remarks returned)', why($r));
    $r = $admin->get('/api/baremes-cotation/matrix');
    ok(($r['json']['data']['active']['id'] ?? 0) === $sampleId && $r['json']['data']['active']['version'] === "BO-TEST-$stamp", 'new version active');
    $r = $admin->get("/api/baremes-cotation/matrix/export?id=$sampleId");
    $exported = json_decode($r['body'], true);
    ok($r['status'] === 200 && str_starts_with($r['headers']['content-disposition'] ?? '', 'attachment') && ($exported['items'] ?? null) == $sample['items']
        && ($exported['families'] ?? null) == $sample['families'], 'export JSON (same content)');
    $r = $admin->post('/api/baremes-cotation/matrix', ['data' => ['families' => ['coeur' => 'Cœur'], 'items' => ['x' => ['family' => 'inconnue']]]]);
    ok($r['status'] === 422, 'invalid matrix → 422');
    $file = "$scratch/sample-matrix.json";
    file_put_contents($file, json_encode(['version' => "BO-TEST-IMPORT-$stamp"] + $sample, JSON_UNESCAPED_UNICODE));
    $r = $admin->upload('/api/baremes-cotation/matrix/import', ['file' => new CURLFile($file, 'application/json', 'matrice-test.json')]);
    $importId = (int)($r['json']['id'] ?? 0);
    if ($importId) $created['matrix'][] = $importId;
    ok($r['status'] === 201 && $importId > $sampleId, 'import JSON file', why($r));
    $active = $service->matrix()->active();
    ok(($active['version'] ?? '') === "BO-TEST-IMPORT-$stamp" && str_contains((string)$active['source'], 'matrice-test.json'), 'imported version active');
    file_put_contents($file, '{not json');
    $r = $admin->upload('/api/baremes-cotation/matrix/import', ['file' => new CURLFile($file, 'application/json', 'casse.json')]);
    ok($r['status'] === 422, 'invalid JSON file → 422');
    $r = $admin->post("/api/baremes-cotation/matrix/$sampleId/activate");
    ok($r['status'] === 200 && ($service->matrix()->active()['id'] ?? 0) === $sampleId, 're-activate an older version');
    if ($restore['matrixActive']) {
        $r = $admin->post("/api/baremes-cotation/matrix/{$restore['matrixActive']}/activate");
        ok($r['status'] === 200 && ($service->matrix()->active()['id'] ?? 0) === $restore['matrixActive'], 'original matrix active again');
    }

    step('Server log');
    $log = (string)@file_get_contents($serverLog);
    preg_match_all('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)[^\n]*/', $log, $m);
    ok(!$m[0], 'no PHP warning, notice, deprecation or fatal error', implode(' | ', array_slice(array_unique($m[0]), 0, 5)));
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
            cleanup($pdo, $site, $orgId ?? 0, $created, $restore);
            echo '  removed ' . count($created['adherents']) . ' applicant(s), ' . count($created['applications']) . ' application(s), '
                . count($created['users']) . ' staff user(s), ' . count($created['matrix']) . " matrix version(s); settings and active matrix restored\n";
        } catch (Throwable $e) {
            echo "  cleanup failed: " . $e->getMessage() . "\n";
            $failures[] = 'cleanup: ' . $e->getMessage();
        }
    } else {
        echo "\n(--keep: test data kept; applications " . implode(', ', $created['applications']) . '; members ' . implode(', ', $created['adherents']) . ")\n";
        // Settings and the active matrix are restored even when the test data is kept.
        if (($orgId ?? 0)) cleanup($pdo, $site, $orgId, ['adherents' => [], 'applications' => [], 'users' => [], 'profiles' => [], 'formulas' => $created['formulas'],
            'matrix' => [], 'adjustments' => []], $restore);
    }
    foreach (glob("$scratch/*") ?: [] as $f) if (basename($f) !== 'server.log') @unlink($f);
}

function cleanup(PDO $pdo, string $site, int $orgId, array $created, array $restore): void
{
    $ids = array_values(array_unique(array_map('intval', $created['adherents'])));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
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
        $stmt = $pdo->prepare("SELECT id FROM mobile_uploads WHERE adherent_id IN ($in)");
        $stmt->execute($ids);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $u) $files[] = "$site/storage/uploads/mobile-tmp/" . preg_replace('/[^a-f0-9]/', '', (string)$u) . '.part';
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
    foreach (['sub_adjustments' => 'adjustments', 'sub_matrix' => 'matrix', 'users' => 'users', 'access_profiles' => 'profiles'] as $table => $key) {
        $list = array_values(array_unique(array_map('intval', $created[$key])));
        if (!$list) continue;
        $pdo->prepare("DELETE FROM $table WHERE id IN (" . implode(',', array_fill(0, count($list), '?')) . ')')->execute($list);
    }
    foreach (array_unique(array_map('intval', $created['formulas'])) as $formulaId) {
        foreach (['sub_formula_prices' => 'formula_id', 'sub_formula_guarantees' => 'formula_id', 'sub_formulas' => 'id'] as $table => $column) {
            $pdo->prepare("DELETE FROM $table WHERE $column = ? AND org_id = ?")->execute([$formulaId, $orgId]);
        }
    }
    if ($orgId && $restore['settings'] !== null) {
        $put = $pdo->prepare('INSERT INTO sub_settings (org_id, setting, value, updated_by) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)');
        foreach ($restore['settings'] as $row) $put->execute([$orgId, $row['setting'], $row['value'], $row['updated_by']]);
    }
    if ($orgId && $restore['matrixTouched']) {
        if ($restore['matrixActive']) {
            $pdo->prepare('UPDATE sub_matrix SET is_active = (id = ?) WHERE org_id = ?')->execute([$restore['matrixActive'], $orgId]);
        } else {
            $pdo->prepare('UPDATE sub_matrix SET is_active = 0 WHERE org_id = ?')->execute([$orgId]);
        }
    }
    $pdo->prepare("DELETE FROM login_attempts WHERE ip_address IN ('127.0.0.1', '::1', 'reg:127.0.0.1', 'reg:::1')")->execute();
    foreach (array_unique($files) as $file) {
        if (is_file($file)) @unlink($file);
    }
}

$count = count($failures);
echo "\n" . ($count === 0 ? 'PASS' : 'FAIL') . ": $passed check(s) passed, $count failed\n";
foreach ($failures as $failure) echo "  - $failure\n";
echo "Server log: $serverLog\n";
exit($count === 0 ? 0 : 1);
