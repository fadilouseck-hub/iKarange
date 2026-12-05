<?php
/**
 * Test of the back-office underwriting pages and APIs (docs/subscription/DESIGN.md §7) against a LOCAL server and the
 * LOCAL MySQL copy — never production.
 *
 *   php dev/test-backoffice.php [--keep] [--port=8092]
 *   php dev/test-backoffice.php --cleanup   (removes what an interrupted or --keep run left: found by its test markers —
 *                                            e-mails bo.*@example.test, logins bo.*, "BO-TEST-" matrix versions,
 *                                            test_bo* formulas, organizations "test-bo-import-*", PEC-BO-TEST-* prises en charge,
 *                                            "Test BO prestataire/factures … (fictif)" providers and companies, bo.presta.* accounts,
 *                                            organizations "test-bo-acces-*"…)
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
 *    request information → resubmission → reject, formulas CRUD (family limit, claim lines of the guarantees and their
 *    validation errors, public products), the barème import (SubscriptionCatalog::importFormulas / importFile and
 *    database/import_subscription_formulas.php, on a TEMPORARY organization with made-up formulas: the formulas of the
 *    real organization are never touched, which is checked; keys left out of the file take their defaults), the claims
 *    lookup of an online contract (GET /api/baremes/lookup: schedule line of the formula, family-limit alert, company
 *    members unchanged, no contract data for a member of another organization), prises en charge entered by staff
 *    (POST /api/pec and /api/pec/{id} on a fictional schedule set on the test contract only: maternité sous-types
 *    normalised, an edited approved prise en charge not counted against its own ceiling), invoices (status "Payée" ↔
 *    paid amount and payment date, statements with their company / period, NET À PAYER and the signature of each brand
 *    — a second server runs the Assur Plus entry point on port + 3 —, the provider endpoint GET /api/tiers-payant/factures
 *    and its scoping; fictional providers, companies and amounts), settings,
 *    matrix save / import / export in Excel, CSV and JSON / re-activation (a made-up SAMPLE matrix, the active one is restored), annual
 *    adjustment compute / record; checks the pages render and the permission / CSRF guards;
 *    Gestion des accès: rights enforced on the server (no "acces" → 302 / 403, no self-promotion, an access manager only
 *    grants his own modules and never an administrator or "Gestion des accès", super administrators hidden, last
 *    administrator kept, login unique across organizations, role / profile / deactivation applied to open sessions,
 *    legacy permission keys, new insurer with a random password and default profiles, journal without secrets);
 * 4. removes everything it created (and restores the settings and the active matrix) unless --keep is given.
 *
 * Needs the barème columns (database/install_mobile_api.php adds them). Never prints the insurer's rates, amounts or
 * a password: barème checks compare the API with what the database holds, failures print statuses and codes only.
 * Exit code 0 when every check passes.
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

/** Stops a php -S server with its workers (PHP_CLI_SERVER_WORKERS): they outlive a SIGTERM to the master. */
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

// ── Barème helpers ──────────────────────────────────────

/** Columns of the insurer's barème (SubscriptionSetup::upgradeSchema adds them to an existing 011 install). */
const BAREME_COLUMNS = ['sub_formulas' => ['family_limit'], 'sub_formula_guarantees' => ['type_acte', 'rate', 'ceiling', 'ceiling_period']];
const MATERNITY_SUBTYPES = ['maternite_simple', 'maternite_multiple', 'maternite_chirurgicale', 'maternite_suivi'];

/** The 4 claim keys of each guarantee, in list order ("(absent)" when a key is missing). */
function claimKeys(array $guarantees): array
{
    return array_map(fn($g) => array_combine(['typeActe', 'rate', 'ceiling', 'ceilingPeriod'],
        array_map(fn($k) => array_key_exists($k, $g) ? $g[$k] : '(absent)', ['typeActe', 'rate', 'ceiling', 'ceilingPeriod'])), array_values($guarantees));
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

/** Query string of GET /api/baremes/lookup for a type of care (maternité sous-types go in sous_type_acte). */
function lookupQuery(int $adherentId, string $typeActe): string
{
    return "/api/baremes/lookup?adherent_id=$adherentId&" . (in_array($typeActe, MATERNITY_SUBTYPES, true)
        ? 'type_acte=maternite&sous_type_acte=' . $typeActe : 'type_acte=' . rawurlencode($typeActe));
}

/** Inserts a synthetic prise en charge (test marker in the number) and returns its id. */
function insertPec(PDO $pdo, int $orgId, int $adherentId, int $prestataireId, string $numero, int $partIpm, string $statut, string $date): int
{
    $pdo->prepare("INSERT INTO prises_en_charge (org_id, numero, adherent_id, prestataire_id, type_acte, date_soins, montant_total, taux_couverture, part_ipm, part_adherent, motif, statut)
                   VALUES (?, ?, ?, ?, 'consultation', ?, ?, 100, ?, 0, 'Test back-office (fictif)', ?)")
        ->execute([$orgId, $numero, $adherentId, $prestataireId, $date, $partIpm, $partIpm, $statut]);
    return (int)$pdo->lastInsertId();
}

/** A formula of the barème file format (made-up values) for the import tests. */
function importEntry(string $code, string $name, array $changes = []): array
{
    return array_replace([
        'code' => $code, 'name' => $name, 'source' => 'Grille fictive du test back-office', 'coverageRate' => 70,
        'territorialities' => [['code' => 'SN', 'label' => 'Sénégal']], 'annualLimit' => 1111111, 'familyLimit' => 3333333, 'feesAmount' => 4444,
        'maxDependents' => 4, 'provisional' => false, 'isActive' => true,
        'prices' => [['beneficiary' => 'principal', 'ageMin' => 18, 'ageMax' => 70, 'amount' => 123457], ['beneficiary' => 'child', 'ageMin' => 0, 'ageMax' => 25, 'amount' => 65432]],
        'guarantees' => [
            ['code' => 'consultation', 'label' => 'Consultations (fictif)', 'rateLabel' => '70 %', 'limitLabel' => '98 765 F / an', 'typeActe' => 'consultation',
                'rate' => null, 'ceiling' => 98765, 'ceilingPeriod' => 'par_an'],
            ['code' => 'accouchement', 'label' => 'Accouchement simple (fictif)', 'rateLabel' => '100 %', 'limitLabel' => '87 654 F', 'typeActe' => 'maternite_simple',
                'rate' => 100, 'ceiling' => 87654, 'ceilingPeriod' => 'par_evenement'],
            ['code' => 'chambre', 'label' => 'Chambre (affichage seul)', 'rateLabel' => null, 'limitLabel' => '7 654 F / jour', 'typeActe' => null],
        ],
    ], $changes);
}

/** Every way an amount could be printed (plain, with a thousands separator). */
function amountSpellings(int $amount): array
{
    $out = [(string)$amount];
    foreach ([' ', '.', ',', "\u{00A0}", "\u{202F}"] as $sep) $out[] = number_format($amount, 0, ',', $sep);
    return array_values(array_unique($out));
}

/** Runs database/import_subscription_formulas.php: [exit code, output]. The output is masked (digits) when printed. */
function importCli(string $site, array $env, array $args): array
{
    $proc = proc_open(['php', 'database/import_subscription_formulas.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $site, array_merge(getenv(), $env));
    if (!is_resource($proc)) return [-1, ''];
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($proc), (string)$out];
}

/** CLI output safe to print in a failure message: every number of 3 digits or more masked. */
function masked(string $out): string
{
    return mb_substr(trim((string)preg_replace('/\d[\d  .,\x{00A0}\x{202F}]{2,}/u', '…', $out)), 0, 400);
}

// ── Run ─────────────────────────────────────────────────

require_once $site . '/src/core/Subscription/autoload.php';

$pdo = new PDO("mysql:host={$env['DB_HOST']};port={$env['DB_PORT']};dbname={$env['DB_NAME']};charset=utf8mb4", $env['DB_USER'], $env['DB_PASS'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);

// Piping the output (| head) must not kill the run before its cleanup.
if (function_exists('pcntl_signal')) pcntl_signal(SIGPIPE, SIG_IGN);

if (in_array('--cleanup', $argv, true)) {
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    $found = ['adherents' => [], 'applications' => [], 'users' => [], 'profiles' => [], 'formulas' => [], 'matrix' => [], 'adjustments' => [], 'orgs' => [], 'accessOrgs' => []];
    $queries = [
        'adherents' => "SELECT adherent_id FROM adherent_contacts WHERE email LIKE 'bo.%@example.test'",
        'users' => "SELECT id FROM users WHERE email LIKE 'bo.%@example.test' AND login LIKE 'bo.%'",
        'profiles' => "SELECT id FROM access_profiles WHERE name LIKE 'Test souscriptions %' AND description = 'Profil temporaire (test back-office)'",
        'formulas' => 'SELECT id FROM sub_formulas WHERE code LIKE \'test\\_bo%\' AND org_id = ' . (int)$orgId,
        'matrix' => "SELECT id FROM sub_matrix WHERE version LIKE 'BO-TEST-%' AND is_active = 0",
        'adjustments' => "SELECT id FROM sub_adjustments WHERE note LIKE 'Test back-office %'",
        'orgs' => "SELECT id FROM organizations WHERE slug LIKE 'test-bo-import-%' AND name LIKE 'Test import barèmes %'",
        'accessOrgs' => "SELECT id FROM organizations WHERE slug LIKE 'test-bo-acces-%' AND name LIKE 'Test BO acces %'",
    ];
    foreach ($queries as $key => $sql) $found[$key] = array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    $activeTest = $pdo->query("SELECT COUNT(*) FROM sub_matrix WHERE version LIKE 'BO-TEST-%' AND is_active = 1")->fetchColumn();
    if ($activeTest) echo "A BO-TEST matrix version is still active: re-activate the right version in Barèmes de cotation › Matrice first.\n";
    cleanup($pdo, $site, $orgId, $found, ['settings' => null, 'matrixActive' => null, 'matrixTouched' => false]);
    foreach ($found as $key => $ids) echo "$key: " . count($ids) . "\n";
    $invoiceLeft = invoiceLeftovers($pdo);
    invoiceCleanup($pdo, $invoiceLeft);
    foreach ($invoiceLeft as $key => $ids) echo "invoice test $key: " . count($ids) . "\n";
    exit(0);
}

$scratch = sys_get_temp_dir() . '/ikarange-test-backoffice-' . getmypid();
@mkdir($scratch, 0700, true);
$serverLog = $scratch . '/server.log';
$server = null;
$stamp = date('YmdHis') . bin2hex(random_bytes(2));
$created = ['adherents' => [], 'applications' => [], 'users' => [], 'profiles' => [], 'formulas' => [], 'matrix' => [], 'adjustments' => [], 'orgs' => [], 'accessOrgs' => []];
$restore = ['settings' => null, 'matrixActive' => null, 'matrixTouched' => false];

try {
    step('Local server and organization');
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    ok($orgId > 0, "organization of the online subscription (#$orgId)");
    if (!SubscriptionSetup::installed($pdo)) fatal('subscription tables missing: run database/install_mobile_api.php (see dev/test-subscription-flow.php)');
    $missingColumns = [];
    foreach (BAREME_COLUMNS as $table => $columns) {
        foreach ($columns as $column) {
            if (!$pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column))->fetch()) $missingColumns[] = "$table.$column";
        }
    }
    if ($missingColumns) fatal('barème columns missing (' . implode(', ', $missingColumns) . '): run php legacy/ikarange/database/install_mobile_api.php');
    ok(SubscriptionSetup::upgradeSchema($pdo) === [], 'barème columns present: upgradeSchema() has nothing to add (idempotent)');
    $service = new SubscriptionApplications($pdo, $orgId, 'fr');
    $stmt = $pdo->prepare('SELECT setting, value, updated_by FROM sub_settings WHERE org_id = ?');
    $stmt->execute([$orgId]);
    $restore['settings'] = $stmt->fetchAll();
    // The queue / decision checks need applications that wait for staff: no acceptance at submission during the run.
    $pdo->prepare("INSERT INTO sub_settings (org_id, setting, value) VALUES (?, 'autoApprove', 'false') ON DUPLICATE KEY UPDATE value = VALUES(value)")->execute([$orgId]);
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

    step('Gestion des accès: rights enforced on the server');
    // Fictional accounts of this run (logins bo.*, e-mails bo.*@example.test, profiles "Test souscriptions …": --cleanup finds them).
    $testProfile = function (string $label, array $keys) use ($pdo, $orgId, &$created): int {
        $pdo->prepare('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([$orgId, "Test souscriptions $label", 'Profil temporaire (test back-office)', json_encode($keys)]);
        $created['profiles'][] = $id = (int)$pdo->lastInsertId();
        return $id;
    };
    $userId = function (string $login) use ($pdo): int {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE login = ?');
        $stmt->execute([$login]);
        return (int)$stmt->fetchColumn();
    };
    $userRow = function (int $id) use ($pdo): array {
        $stmt = $pdo->prepare('SELECT role, profile_id, is_active FROM users WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: [];
    };
    $logins = fn(array $r) => array_column($r['json']['data'] ?? [], 'login');
    $managerProfile = $testProfile("acces-manager $stamp", ['dashboard', 'adherents', 'utilisateurs-prestataires', 'acces']);
    $newUser("bo.orgadmin.$stamp", 'administrateur', null);
    $newUser("bo.manager.$stamp", 'gestionnaire', $managerProfile);
    $newUser("bo.super.$stamp", 'administrateur', null);
    $superId = $userId("bo.super.$stamp");
    $pdo->prepare('UPDATE users SET is_super = 1 WHERE id = ?')->execute([$superId]);
    $orgAdmin = staffLogin("bo.orgadmin.$stamp", $tempPassword);
    $manager = staffLogin("bo.manager.$stamp", $tempPassword);
    $super = staffLogin("bo.super.$stamp", $tempPassword);
    ok($orgAdmin !== null && $manager !== null && $super !== null, 'temporary org administrator, access manager (profile with "Gestion des accès") and super administrator signed in');
    $noPermId = $userId("bo.noperm.$stamp");
    $managerId = $userId("bo.manager.$stamp");
    $orgAdminId = $userId("bo.orgadmin.$stamp");

    // Without "acces": page, APIs, self-promotion, menu, assistant
    $r = $noPerm->page('/gestion-acces');
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/', 'gestionnaire without "acces": /gestion-acces → redirect to the dashboard');
    foreach (['/api/acces/users', '/api/acces/profiles', '/api/acces/journal'] as $api) {
        $r = $noPerm->get($api);
        ok($r['status'] === 403, "gestionnaire without \"acces\": $api → 403", why($r));
    }
    $r = $noPerm->post("/api/acces/users/$noPermId", ['full_name' => 'Test', 'login' => "bo.noperm.$stamp", 'role' => 'administrateur']);
    ok($r['status'] === 403 && ($userRow($noPermId)['role'] ?? '') === 'gestionnaire', 'self-promotion to administrateur → 403, role unchanged', why($r));
    $r = $noPerm->post('/api/acces/profiles', ['name' => "Test souscriptions pirate $stamp", 'permissions' => ['acces']]);
    ok($r['status'] === 403, 'gestionnaire without "acces": profile creation → 403', why($r));
    foreach (['/utilisateurs-prestataires', '/compagnies-assurance'] as $page) {
        $r = $noPerm->page($page);
        ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/', "page $page without the permission → dashboard");
    }
    foreach (['/api/utilisateurs-prestataires', '/api/compagnies'] as $api) {
        $r = $noPerm->get($api);
        ok($r['status'] === 403, "$api without the permission → 403", why($r));
    }
    $r = $noPerm->page('/');
    ok($r['status'] === 200 && !str_contains($r['body'], 'href="/gestion-acces"') && str_contains($r['body'], 'href="/"'), 'menu hides Gestion des accès, keeps the dashboard');
    $r = $noPerm->post('/api/assistant', ['query' => 'gestion des acces']);
    ok(!isset($r['json']['link']) && str_contains((string)($r['json']['message'] ?? ''), "pas accès"), 'assistant: no link to a page the user cannot open', why($r));
    $r = $orgAdmin->post('/api/assistant', ['query' => 'gestion des acces']);
    ok(($r['json']['link'] ?? '') === '/gestion-acces', 'assistant: the administrator gets the /gestion-acces link');

    // Menu = accessModules(): same order for everyone, "Assureurs" for super administrators only
    $r = $orgAdmin->page('/');
    preg_match('#<ul class="ik-nav">(.*?)</ul>#s', $r['body'], $nav);
    preg_match_all('#<a href="([^"]*)">#', $nav[1] ?? '', $m);
    $expectedMenu = ['/', '/tiers-payant', '/entreprises', '/adherents', '/prestataires', '/utilisateurs-prestataires', '/prises-en-charge', '/ordonnances',
        '/teleconsultations', '/factures-prestataires', '/factures-entreprises', '/primes-budget', '/statistiques', '/rapports', '/remboursements',
        '/souscriptions', '/applications-mobiles', '/compagnies-assurance', '/nomenclature-actes', '/medicaments', '/gestion-acces'];
    $menuHrefs = $m[1] ?? [];
    ok($menuHrefs === $expectedMenu, 'administrator menu: every module in order, no Assureurs', implode(' ', $menuHrefs));
    $r = $super->page('/');
    ok(str_contains($r['body'], 'href="/assureurs"'), 'super administrator menu: Assureurs');

    // With "acces" but not administrator: only within his own modules, never an administrator nor "Gestion des accès"
    $r = $manager->page('/gestion-acces');
    ok($r['status'] === 200 && str_contains($r['body'], 'gestionAccesPage') && str_contains($r['body'], '"isAdmin":false'), 'access manager: /gestion-acces renders (not administrator)');
    $r = $manager->get('/api/acces/users');
    ok($r['status'] === 200 && in_array("bo.manager.$stamp", $logins($r), true) && !in_array("bo.super.$stamp", $logins($r), true), 'access manager: user list, super administrator hidden', why($r));
    $r = $orgAdmin->get('/api/acces/users');
    $listed = $r['json']['data'] ?? [];
    $selfRow = array_values(array_filter($listed, fn($u) => $u['login'] === "bo.orgadmin.$stamp"))[0] ?? [];
    ok($r['status'] === 200 && !in_array("bo.super.$stamp", $logins($r), true) && !array_filter($listed, fn($u) => !empty($u['is_super'])),
        'org administrator: no super administrator in the list', why($r));
    ok(($selfRow['is_self'] ?? false) === true && ($selfRow['can_delete'] ?? true) === false, 'own card flagged "is_self", not deletable');
    ok($orgAdmin->post("/api/acces/users/$superId", ['full_name' => 'Pirate', 'password' => 'motdepasse-pirate'])['status'] === 404
        && $orgAdmin->delete("/api/acces/users/$superId")['status'] === 404, 'org administrator: super administrator account → 404 (no edit, no password reset, no delete)');
    ok($manager->page('/utilisateurs-prestataires')['status'] === 200 && $manager->get('/api/utilisateurs-prestataires')['status'] === 200
        && $manager->get('/api/compagnies')['status'] === 403, 'profile permissions: utilisateurs-prestataires allowed, compagnies refused');
    $r = $manager->post('/api/acces/users', ['full_name' => 'Test admin', 'login' => "bo.pirate.$stamp", 'password' => 'motdepasse-1234', 'email' => "bo.pirate.$stamp@example.test", 'role' => 'administrateur']);
    ok($r['status'] === 403 && !$userId("bo.pirate.$stamp"), 'access manager cannot create an administrateur', why($r));
    $r = $manager->post('/api/acces/users', ['full_name' => 'Test', 'login' => "bo.pirate.$stamp", 'password' => 'motdepasse-1234', 'email' => "bo.pirate.$stamp@example.test",
        'role' => 'gestionnaire', 'profile_id' => $managerProfile]);
    ok($r['status'] === 403 && !$userId("bo.pirate.$stamp"), 'access manager cannot assign a profile containing "Gestion des accès"', why($r));
    $r = $manager->post('/api/acces/profiles', ['name' => "Test souscriptions pirate $stamp", 'permissions' => ['dashboard', 'acces']]);
    ok($r['status'] === 403, 'access manager cannot create a profile with "Gestion des accès"', why($r));
    $r = $manager->post('/api/acces/profiles', ['name' => "Test souscriptions pirate $stamp", 'permissions' => ['dashboard', 'statistiques']]);
    ok($r['status'] === 403, 'access manager cannot grant a module he does not have', why($r));
    $r = $manager->post("/api/acces/profiles/$managerProfile", ['name' => "Test souscriptions acces-manager $stamp", 'permissions' => ['dashboard', 'adherents', 'acces', 'compagnies']]);
    ok($r['status'] === 403, 'access manager cannot widen his own profile', why($r));
    $r = $manager->post('/api/acces/profiles', ['name' => "Test souscriptions subset $stamp", 'description' => 'Profil temporaire (test back-office)', 'permissions' => ['dashboard', 'adherents']]);
    $subsetProfile = (int)($r['json']['id'] ?? 0);
    if ($subsetProfile) $created['profiles'][] = $subsetProfile;
    ok($r['status'] === 200 && $subsetProfile > 0, 'access manager creates a profile within his own modules', why($r));
    $r = $manager->post('/api/acces/users', ['full_name' => 'Test agent', 'login' => "bo.agent.$stamp", 'password' => 'court', 'role' => 'gestionnaire']);
    ok($r['status'] === 422, 'password shorter than 8 characters → 422', why($r));
    $r = $manager->post('/api/acces/users', ['full_name' => 'Test agent', 'login' => "bo.agent.$stamp", 'password' => $tempPassword, 'email' => "bo.agent.$stamp@example.test",
        'role' => 'gestionnaire', 'profile_id' => $subsetProfile], false);
    ok($r['status'] === 403 && !$userId("bo.agent.$stamp"), 'write without the CSRF token → 403');
    $r = $manager->post('/api/acces/users', ['full_name' => 'Test agent', 'login' => "bo.agent.$stamp", 'password' => $tempPassword, 'email' => "bo.agent.$stamp@example.test",
        'role' => 'gestionnaire', 'profile_id' => $subsetProfile]);
    $agentId = (int)($r['json']['id'] ?? 0);
    if ($agentId) $created['users'][] = $agentId;
    ok($r['status'] === 200 && $agentId > 0 && (int)($userRow($agentId)['profile_id'] ?? 0) === $subsetProfile, 'access manager creates a gestionnaire with that profile', why($r));
    $r = $manager->post("/api/acces/users/$orgAdminId", ['full_name' => 'Pirate', 'login' => "bo.orgadmin.$stamp", 'password' => 'motdepasse-pirate']);
    ok($r['status'] === 403, 'access manager cannot edit (reset the password of) an administrateur', why($r));
    ok($manager->delete("/api/acces/users/$orgAdminId")['status'] === 403 && ($userRow($orgAdminId)['is_active'] ?? 0) == 1, 'access manager cannot delete an administrateur');
    $r = $manager->post("/api/acces/users/$managerId", ['full_name' => 'Test manager', 'login' => "bo.manager.$stamp", 'role' => 'administrateur', 'profile_id' => $managerProfile]);
    ok(in_array($r['status'], [403, 422], true) && ($userRow($managerId)['role'] ?? '') === 'gestionnaire', 'access manager cannot promote himself', why($r));
    $r = $manager->post("/api/acces/users/$managerId", ['full_name' => 'Test manager', 'login' => "bo.manager.$stamp", 'role' => 'gestionnaire', 'profile_id' => $subsetProfile]);
    ok($r['status'] === 422 && (int)($userRow($managerId)['profile_id'] ?? 0) === $managerProfile, 'nobody changes his own profile', why($r));
    $r = $manager->post("/api/acces/users/$agentId", ['full_name' => 'Test agent', 'login' => "bo.agent.$stamp", 'role' => 'superviseur', 'profile_id' => $subsetProfile]);
    ok($r['status'] === 422, 'unknown role → 422', why($r));

    // Org administrator: self-protection, unknown / foreign profile, login unique across all organizations and account kinds
    $r = $orgAdmin->post("/api/acces/users/$orgAdminId", ['full_name' => 'Test admin', 'login' => "bo.orgadmin.$stamp", 'role' => 'gestionnaire']);
    ok($r['status'] === 422 && ($userRow($orgAdminId)['role'] ?? '') === 'administrateur', 'an administrator cannot demote himself', why($r));
    $r = $orgAdmin->post("/api/acces/users/$orgAdminId", ['full_name' => 'Test admin', 'login' => "bo.orgadmin.$stamp", 'role' => 'administrateur', 'is_active' => 0]);
    ok($r['status'] === 422 && ($userRow($orgAdminId)['is_active'] ?? 0) == 1, 'nobody deactivates himself', why($r));
    ok($orgAdmin->delete("/api/acces/users/$orgAdminId")['status'] === 422, 'nobody deletes himself');
    $r = $orgAdmin->post('/api/acces/users', ['full_name' => 'Test', 'login' => "bo.agent.$stamp", 'password' => $tempPassword, 'role' => 'gestionnaire']);
    ok($r['status'] === 422, 'login already used → 422', why($r));
    $r = $orgAdmin->post('/api/acces/users', ['full_name' => 'Test', 'login' => "bo.ghost.$stamp", 'password' => $tempPassword, 'role' => 'gestionnaire', 'profile_id' => 99999999]);
    ok($r['status'] === 422 && !$userId("bo.ghost.$stamp"), 'unknown profile_id → 422', why($r));

    // New insurer (super administrator): random password shown once, three default profiles, journal; isolation and last administrator
    $r = $super->post('/api/assureurs', ['name' => "Test BO acces $stamp"]);
    $newOrg = (int)($r['json']['id'] ?? 0);
    if ($newOrg) $created['accessOrgs'][] = $newOrg;
    $newAdminLogin = (string)($r['json']['admin_login'] ?? '');
    $newAdminPassword = (string)($r['json']['admin_password'] ?? '');
    ok($r['status'] === 200 && $newOrg > 0 && strlen($newAdminPassword) >= 16 && $newAdminPassword !== 'admin123'
        && ($r['json']['profiles'] ?? []) === ['Administrateur', 'Gestionnaire', 'Consultation'], 'new insurer: random administrator password, three default profiles', why($r));
    $stmt = $pdo->prepare('SELECT password_hash, role FROM users WHERE login = ? AND org_id = ?');
    $stmt->execute([$newAdminLogin, $newOrg]);
    $newAdmin = $stmt->fetch() ?: [];
    ok(($newAdmin['role'] ?? '') === 'administrateur' && password_verify($newAdminPassword, (string)($newAdmin['password_hash'] ?? '')), 'stored hashed (password_verify)');
    $stmt = $pdo->prepare('SELECT name, permissions FROM access_profiles WHERE org_id = ? ORDER BY id');
    $stmt->execute([$newOrg]);
    $newProfiles = array_column($stmt->fetchAll(), 'permissions', 'name');
    ok(count($newProfiles) === 3 && in_array('acces', json_decode($newProfiles['Administrateur'] ?? '[]', true), true)
        && !in_array('acces', json_decode($newProfiles['Gestionnaire'] ?? '[]', true), true)
        && json_decode($newProfiles['Consultation'] ?? '[]', true) === ['dashboard', 'statistiques', 'rapports'], 'default profiles stored for the new organization');
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM access_audit WHERE org_id = ?');
    $stmt->execute([$newOrg]);
    ok((int)$stmt->fetchColumn() === 4, 'new insurer journaled (administrator + 3 profiles)');
    $r = $orgAdmin->post('/api/acces/users', ['full_name' => 'Test', 'login' => $newAdminLogin, 'password' => $tempPassword, 'role' => 'gestionnaire']);
    ok($r['status'] === 422, 'login of another organization → 422 (not a 500)', why($r));
    $foreignProfile = (int)$pdo->query('SELECT id FROM access_profiles WHERE org_id = ' . $newOrg . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    $r = $orgAdmin->post("/api/acces/users/$agentId", ['full_name' => 'Test agent', 'login' => "bo.agent.$stamp", 'role' => 'gestionnaire', 'profile_id' => $foreignProfile]);
    ok($r['status'] === 422 && (int)($userRow($agentId)['profile_id'] ?? 0) === $subsetProfile, 'profile of another organization → 422', why($r));
    $newOrgAdmin = staffLogin($newAdminLogin, $newAdminPassword);
    $r = $newOrgAdmin ? $newOrgAdmin->get('/api/acces/users') : ['status' => 0];
    ok($r['status'] === 200 && $logins($r) === [$newAdminLogin], 'the new administrator signs in and sees only his organization', why($r));
    $newAdminId = $userId($newAdminLogin);
    $r = $super->post('/api/switch-org', ['org_id' => $newOrg]);
    ok($r['status'] === 200, 'super administrator switches to the new organization', why($r));
    $r = $super->post("/api/acces/users/$newAdminId", ['full_name' => "Admin Test BO acces $stamp", 'login' => $newAdminLogin, 'role' => 'gestionnaire']);
    ok($r['status'] === 422 && ($userRow($newAdminId)['role'] ?? '') === 'administrateur', 'the last active administrator of an organization cannot be demoted', why($r));
    ok($super->delete("/api/acces/users/$newAdminId")['status'] === 422 && $userId($newAdminLogin) === $newAdminId, '… nor deleted');
    $super->post('/api/switch-org', ['org_id' => 0]);

    // Session refresh: role, profile and deactivation take effect at the next request
    $r = $orgAdmin->post("/api/acces/users/$noPermId", ['full_name' => "Test back-office bo.noperm.$stamp", 'login' => "bo.noperm.$stamp", 'role' => 'administrateur']);
    ok($r['status'] === 200 && $noPerm->get('/api/acces/users')['status'] === 200, 'promotion to administrateur applies to the open session', why($r));
    $r = $orgAdmin->post("/api/acces/users/$noPermId", ['full_name' => "Test back-office bo.noperm.$stamp", 'login' => "bo.noperm.$stamp", 'role' => 'gestionnaire']);
    ok($r['status'] === 200 && $noPerm->get('/api/acces/users')['status'] === 403, 'demotion applies to the open session', why($r));
    $r = $orgAdmin->post("/api/acces/users/$managerId", ['full_name' => "Test back-office bo.manager.$stamp", 'login' => "bo.manager.$stamp", 'role' => 'gestionnaire', 'profile_id' => $subsetProfile]);
    ok($r['status'] === 200 && $manager->get('/api/acces/users')['status'] === 403, 'profile change applies to the open session (Gestion des accès withdrawn)', why($r));
    $agent = staffLogin("bo.agent.$stamp", $tempPassword);
    ok($agent !== null && $agent->get('/api/adherents')['status'] === 200, 'the new gestionnaire signs in');
    $r = $orgAdmin->post("/api/acces/users/$agentId", ['full_name' => 'Test agent', 'login' => "bo.agent.$stamp", 'role' => 'gestionnaire', 'profile_id' => $subsetProfile,
        'is_active' => 0, 'password' => 'nouveau-mot-de-passe-1']);
    ok($r['status'] === 200 && $agent && $agent->get('/api/adherents')['status'] === 401, 'deactivated account: its open session → 401', why($r));
    $r = $agent ? $agent->page('/') : ['status' => 0, 'headers' => []];
    ok($r['status'] === 302 && ($r['headers']['location'] ?? '') === '/login', 'deactivated account: pages → /login');
    ok(staffLogin("bo.agent.$stamp", 'nouveau-mot-de-passe-1') === null, 'deactivated account cannot sign in');

    // Permission keys: whitelist, legacy spellings (in code and as the idempotent upgrade step)
    $r = $orgAdmin->post('/api/acces/profiles', ['name' => "Test souscriptions keys $stamp", 'description' => 'Profil temporaire (test back-office)',
        'permissions' => ['dashboard', 'assureurs', 'n-importe-quoi', 'factures-entreprises', 'dashboard']]);
    $keysProfile = (int)($r['json']['id'] ?? 0);
    if ($keysProfile) $created['profiles'][] = $keysProfile;
    $stored = json_decode((string)$pdo->query("SELECT permissions FROM access_profiles WHERE id = $keysProfile")->fetchColumn(), true);
    ok($r['status'] === 200 && $stored === ['dashboard', 'factures-ent'], 'profile keys: unknown and super-admin-only keys dropped, legacy key mapped, no duplicate', why($r));
    $legacyProfile = $testProfile("legacy $stamp", ['dashboard', 'factures-prestataires']);
    $newUser("bo.legacy.$stamp", 'gestionnaire', $legacyProfile);
    $legacy = staffLogin("bo.legacy.$stamp", $tempPassword);
    ok($legacy !== null && str_contains($legacy->page('/')['body'], 'href="/factures-prestataires"'), 'legacy key "factures-prestataires" grants the invoice menu (userPermissions alias)');
    require_once $site . '/src/core/PlatformSchema.php';
    $fixes = PlatformSchema::dataFixes($pdo);
    $stored = json_decode((string)$pdo->query("SELECT permissions FROM access_profiles WHERE id = $legacyProfile")->fetchColumn(), true);
    ok(in_array("access_profiles#$legacyProfile permissions", $fixes, true) && $stored === ['dashboard', 'factures-prest'], 'PlatformSchema::dataFixes rewrites the legacy key');
    ok(!in_array("access_profiles#$legacyProfile permissions", PlatformSchema::dataFixes($pdo), true), 'dataFixes is idempotent');

    // New modules for the existing administrator profiles (upgrade step), other profiles untouched
    $adminProfiles = [];
    foreach (['admin' => ['dashboard', 'pec', 'medicaments'], 'acces' => ['dashboard', 'acces'], 'gest' => ['dashboard', 'pec']] as $k => $keys) {
        $pdo->prepare('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([$orgId, ($k === 'admin' ? 'Administrateur test ' : ($k === 'acces' ? 'Responsable accès test ' : 'Gestionnaire test ')) . $stamp, 'Profil temporaire (test back-office)', json_encode($keys)]);
        $created['profiles'][] = $adminProfiles[$k] = (int)$pdo->lastInsertId();
    }
    $grants = PlatformSchema::grantNewModulesToAdministrators($pdo);
    $keysOf = fn(int $id): array => json_decode((string)$pdo->query("SELECT permissions FROM access_profiles WHERE id = $id")->fetchColumn(), true);
    $line = fn(int $id): ?string => array_values(array_filter($grants, fn($g) => str_starts_with($g, "access_profiles#$id ")))[0] ?? null;
    ok($keysOf($adminProfiles['admin']) === ['dashboard', 'pec', 'medicaments', 'nomenclature', 'ordonnances', 'teleconsultations']
        && str_ends_with((string)$line($adminProfiles['admin']), ': + nomenclature, ordonnances, teleconsultations'),
        'upgrade: an "Administrateur…" profile gets only the missing new modules, and the change is printed');
    ok($keysOf($adminProfiles['acces']) === ['dashboard', 'acces', 'nomenclature', 'medicaments', 'ordonnances', 'teleconsultations'],
        'upgrade: a profile holding "Gestion des accès" gets the new modules');
    ok($keysOf($adminProfiles['gest']) === ['dashboard', 'pec'] && $line($adminProfiles['gest']) === null, 'upgrade: other profiles are left as they are');
    $again = PlatformSchema::dataFixes($pdo);
    ok(!array_filter($again, fn($g) => preg_match('/^access_profiles#(' . implode('|', $adminProfiles) . ') /', $g)), 'upgrade: granting the new modules is idempotent');

    // An account named in the history (here: an annual adjustment it recorded) is deactivated, not deleted
    $newUser("bo.history.$stamp", 'gestionnaire', null);
    $historyId = $userId("bo.history.$stamp");
    $pdo->prepare("INSERT INTO sub_adjustments (org_id, period_start, period_end, decision, note, created_by) VALUES (?, '2001-01-01', '2001-12-31', 'maintien', ?, ?)")
        ->execute([$orgId, "Test back-office acces $stamp", $historyId]);
    $created['adjustments'][] = (int)$pdo->lastInsertId();
    $r = $orgAdmin->delete("/api/acces/users/$historyId");
    ok($r['status'] === 200 && !empty($r['json']['deactivated']) && $userId("bo.history.$stamp") === $historyId && (int)($userRow($historyId)['is_active'] ?? 1) === 0,
        'account named in the history: deactivated instead of deleted', why($r));
    // Delete, then the journal
    $r = $orgAdmin->delete("/api/acces/users/$agentId");
    ok($r['status'] === 200 && empty($r['json']['deactivated']) && !$userId("bo.agent.$stamp"), 'delete an account without history', why($r));
    $r = $orgAdmin->get('/api/acces/journal');
    $journal = $r['json']['data'] ?? [];
    $mine = array_values(array_filter($journal, fn($j) => $j['target_type'] === 'user' && (int)$j['target_id'] === $agentId));
    $actions = array_column(array_reverse($mine), 'action');
    ok($r['status'] === 200 && count($journal) <= 200 && $actions === ['create', 'deactivate', 'delete'], 'journal: create, deactivate, delete of the account', implode(',', $actions));
    $deactivation = array_values(array_filter($mine, fn($j) => $j['action'] === 'deactivate'))[0] ?? [];
    ok(($deactivation['fields']['password'] ?? null) === ['changed' => true] && ($deactivation['fields']['is_active']['to'] ?? null) === 0
        && str_contains($deactivation['actor'] ?? '', "bo.orgadmin.$stamp"), 'journal: changed fields and author (password only as "changed")');
    $managerChange = array_values(array_filter($journal, fn($j) => $j['target_type'] === 'user' && (int)$j['target_id'] === $managerId))[0] ?? [];
    ok(isset($managerChange['fields']['profile']['from'], $managerChange['fields']['profile']['to']), 'journal: profile change of a user');
    $profileEntry = array_values(array_filter($journal, fn($j) => $j['target_type'] === 'profile' && (int)$j['target_id'] === $subsetProfile))[0] ?? [];
    ok(($profileEntry['action'] ?? '') === 'create' && ($profileEntry['fields']['permissions']['added'] ?? null) === ['dashboard', 'adherents'], 'journal: profile creation with its modules');
    ok(!preg_match('/\$2[aby]\$|\$argon2/', $r['body']) && !str_contains($r['body'], $tempPassword) && !str_contains($r['body'], 'nouveau-mot-de-passe-1'),
        'journal never holds a password or a hash');
    ok(!array_filter($journal, fn($j) => str_contains($j['target'], $newAdminLogin)), 'journal limited to the organization');
    $r = $manager->get('/api/acces/journal');
    ok($r['status'] === 403, 'journal needs "acces"', why($r));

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
    ok(($r['json']['counts']['submitted'] ?? 0) >= 3 && count($r['json']['counts']) === 8 && array_key_exists('refund', $r['json']['counts']), 'counts per status (every status present, plus refund)');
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
    // Insurer rule: case 4 refuses the beneficiary; staff may still accept them with the family excluded.
    ok($n1['medicalCase'] === 4 && $n1['accepted'] === false && $n1['premium'] === 0, 'family at level 4 → beneficiary refused (case 4)');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m1' => ['accepted' => true, 'families' => ['coeur' => ['level' => 4]]]]]]);
    $n1 = memberOf($r['json']['data']['assessment'], 'm1');
    ok($n1['accepted'] === true && in_array($coeurLabel, $n1['exclusions'], true), 'case 4 accepted by staff → family excluded (special conditions)');
    // Case 3: one flat surcharge (setting medicalSurchargeRate), whatever rate is sent for the family.
    $medicalRate = (int)(new SubscriptionSettings($pdo, $orgId))->get('medicalSurchargeRate');
    $r = $admin->post("/api/souscriptions/$appA/preview", ['decision' => ['members' => ['m2' => ['families' => ['poumons' => ['level' => 3, 'rate' => 20]]]]]]);
    $n2 = memberOf($r['json']['data']['assessment'], 'm2');
    $p2 = memberOf($view['assessment'], 'm2');
    ok($n2['medicalCase'] === 3 && $n2['medicalSurchargeRate'] === $medicalRate && $n2['surchargeRate'] === $p2['surchargeRate'] - $p2['medicalSurchargeRate'] + $medicalRate
        && $n2['premium'] === (int)round($p2['basePremium'] * (100 + $n2['surchargeRate']) / 100), "family raised to level 3 by staff → flat case-3 surcharge ($medicalRate %)");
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

    step('Claims on the online contract: GET /api/baremes/lookup (DESIGN §9)');
    // Expected values come from the formula as stored in the database (whatever barème is loaded), never printed.
    $spouseA = (int)$pdo->query("SELECT dependent_id FROM adherent_links WHERE policy_id = $policyA AND relation = 'spouse'")->fetchColumn();
    $snapshotA = SubSupport::decode($pdo->query("SELECT snapshot FROM mobile_policies WHERE id = $policyA")->fetchColumn());
    $formulaA = $service->catalog()->formula((int)($snapshotA['formula']['id'] ?? 0));
    $coverA = SubscriptionCoverage::forMember($pdo, $spouseA);
    ok($spouseA > 0 && $formulaA !== null && ($coverA['policyId'] ?? 0) === $policyA, 'the spouse is covered by contract A, whose formula is in the barème');
    $linesA = claimLines($formulaA['guarantees'] ?? [], (int)($coverA['coverageRate'] ?? 0));
    if ($linesA) {
        $wrong = [];
        foreach ($linesA as $line) {
            $r = $admin->get(lookupQuery($spouseA, $line['typeActe']));
            $j = is_array($r['json']) ? $r['json'] : [];
            // No prise en charge yet for the spouse: the whole ceiling is available (per event, per year or per 2 years).
            if ($r['status'] !== 200 || ($j['has_bareme'] ?? null) !== true || ($j['contrat_en_ligne'] ?? null) !== true || ($j['source'] ?? null) !== 'contrat_en_ligne'
                || (float)($j['taux_couverture'] ?? -1) !== (float)$line['rate'] || !array_key_exists('plafond_acte', $j) || $j['plafond_acte'] !== $line['ceiling']
                || ($j['periode_plafond'] ?? null) !== $line['ceilingPeriod'] || ($j['libelle'] ?? null) !== $line['label']
                || !array_key_exists('disponible_plafond', $j) || $j['disponible_plafond'] !== $line['ceiling'] || !is_array($j['alertes'] ?? null)) {
                $wrong[] = $line['typeActe'] . ' (HTTP ' . $r['status'] . ')';
            }
        }
        ok(!$wrong, count($linesA) . ' claim line(s) of the formula: rate, ceiling, period, label and available ceiling of the contract (source contrat_en_ligne)', implode(', ', $wrong));
    } else {
        echo "  (the formula of contract A has no claim line: dev/test-subscription-flow.php checks a fictional schedule)\n";
    }
    $absentType = null;
    foreach (['autre', 'optique', 'dentaire', 'imagerie', 'analyse', 'pharmacie', 'chirurgie', 'hospitalisation', 'consultation'] as $type) {
        if (!in_array($type, array_column($linesA, 'typeActe'), true)) { $absentType = $type; break; }
    }
    if ($absentType !== null) {
        $company = $pdo->prepare('SELECT b.taux_couverture FROM baremes b JOIN adherents a ON a.entreprise_id = b.entreprise_id AND a.org_id = b.org_id
                                  WHERE a.id = ? AND b.type_acte = ? AND b.is_active = 1');
        $company->execute([$spouseA, $absentType]);
        $companyRate = $company->fetchColumn();
        $r = $admin->get(lookupQuery($spouseA, $absentType));
        $j = is_array($r['json']) ? $r['json'] : [];
        ok($r['status'] === 200 && ($j['contrat_en_ligne'] ?? null) === true && ($companyRate === false
                ? ($j['has_bareme'] ?? null) === false && (float)($j['taux_couverture'] ?? -1) === (float)($coverA['coverageRate'] ?? -2)
                : ($j['has_bareme'] ?? null) === true && ($j['source'] ?? null) === 'entreprise' && (float)$j['taux_couverture'] === (float)$companyRate),
            "type of care without a contract line ($absentType): company barème, else the coverage rate of the contract", why($r));
    }
    // Family limit: a synthetic approved prise en charge of the spouse equal to the limit (removed right after).
    $familyLimitA = $formulaA['familyLimit'] ?? null;
    ok(array_key_exists('familyLimit', $coverA ?? []) && $coverA['familyLimit'] === $familyLimitA, 'family limit of the contract = family limit of the formula');
    $familyAlerts = fn(int $adherentId) => array_values(array_filter((array)($admin->get(lookupQuery($adherentId, 'consultation'))['json']['alertes'] ?? []),
        fn($a) => str_contains((string)$a, 'Plafond annuel de la famille')));
    ok($familyAlerts($spouseA) === [], 'no family-limit alert before any prise en charge');
    $prestataire = (int)$pdo->query('SELECT id FROM prestataires ORDER BY org_id = ' . (int)$orgId . ' DESC, id LIMIT 1')->fetchColumn();
    if ($familyLimitA && $prestataire && !empty($coverA['startDate'])) {
        $pecId = insertPec($pdo, $orgId, $spouseA, $prestataire, 'PEC-BO-TEST-' . $stamp, (int)$familyLimitA, 'approuvee', (string)$coverA['startDate']);
        try {
            $alerts = $familyAlerts($spouseA);
            ok(count($alerts) === 1 && str_starts_with($alerts[0], 'Plafond annuel de la famille atteint'), 'family limit reached → alert for staff');
            $alerts = $familyAlerts($adherentA);
            ok(count($alerts) === 1 && str_starts_with($alerts[0], 'Plafond annuel de la famille atteint'), "the spouse's care counts for the whole family (alert on the principal too)");
        } finally {
            $pdo->prepare('DELETE FROM prises_en_charge WHERE id = ?')->execute([$pecId]);
        }
        ok($familyAlerts($spouseA) === [], 'alert gone with the prise en charge');
    } elseif (!$familyLimitA) {
        echo "  (the formula of contract A has no family limit: no alert expected, checked above)\n";
    } else {
        echo "  (no provider in the local database: family-limit alert not checked here)\n";
    }
    // A company-plan member with a company barème line: unchanged (source entreprise).
    $companyMember = $pdo->prepare("SELECT a.id, b.type_acte, b.taux_couverture, b.plafond_acte FROM adherents a JOIN entreprises e ON e.id = a.entreprise_id
            JOIN baremes b ON b.entreprise_id = a.entreprise_id AND b.org_id = a.org_id AND b.is_active = 1
            LEFT JOIN mobile_online_subscribers s ON s.adherent_id = a.id
        WHERE a.org_id = ? AND a.statut = 'actif' AND s.adherent_id IS NULL AND e.raison_sociale <> ? AND b.type_acte NOT LIKE 'maternite\\_%' ORDER BY a.id, b.id LIMIT 1");
    $companyMember->execute([$orgId, SubscriptionSetup::ONLINE_COMPANY]);
    $companyMember = $companyMember->fetch();
    if ($companyMember) {
        $r = $admin->get(lookupQuery((int)$companyMember['id'], $companyMember['type_acte']));
        $j = is_array($r['json']) ? $r['json'] : [];
        ok($r['status'] === 200 && ($j['has_bareme'] ?? null) === true && ($j['source'] ?? null) === 'entreprise' && ($j['contrat_en_ligne'] ?? null) === false
            && (float)$j['taux_couverture'] === (float)$companyMember['taux_couverture']
            && $j['plafond_acte'] === ($companyMember['plafond_acte'] !== null ? (int)$companyMember['plafond_acte'] : null), 'company-plan member: company barème line as before (source entreprise)', why($r));
    } else {
        echo "  (no company-plan member with a barème line in the local database: skipped)\n";
    }

    step('Prises en charge by staff on the online contract: POST /api/pec, POST /api/pec/{id} (fictional schedule on contract A, restored after)');
    $pecProvider = (int)$pdo->query('SELECT id FROM prestataires WHERE org_id = ' . (int)$orgId . ' ORDER BY id LIMIT 1')->fetchColumn();
    if (!$pecProvider) {
        echo "  (no provider in the organization: POST /api/pec not checked here)\n";
    } else {
        $originalSnapshotA = (string)$pdo->query("SELECT snapshot FROM mobile_policies WHERE id = $policyA")->fetchColumn();
        $fictionalA = SubSupport::decode($originalSnapshotA);
        $schedLine = fn(string $code, string $label, string $type, int $rate, int $ceiling, string $period) => ['code' => $code, 'label' => $label, 'rateLabel' => null,
            'limitLabel' => null, 'description' => null, 'typeActe' => $type, 'rate' => $rate, 'ceiling' => $ceiling, 'ceilingPeriod' => $period];
        $fictionalA['formula']['guarantees'] = [
            $schedLine('consultation', 'Consultations (test BO)', 'consultation', 60, 23456, 'par_an'),
            $schedLine('suivi', 'Suivi pré/post-natal (test BO)', 'maternite_suivi', 100, 34567, 'par_an'),
            $schedLine('cesarienne', 'Accouchement chirurgical (test BO)', 'maternite_chirurgicale', 90, 45678, 'par_evenement'),
        ];
        $staffPecs = [];
        $pdo->prepare('UPDATE mobile_policies SET snapshot = ? WHERE id = ?')->execute([json_encode($fictionalA, JSON_UNESCAPED_UNICODE), $policyA]);
        try {
            $storedPec = function (int $id) use ($pdo): array {
                $stmt = $pdo->prepare('SELECT type_acte, sous_type_acte, taux_couverture, part_ipm, part_adherent FROM prises_en_charge WHERE id = ?');
                $stmt->execute([$id]);
                $row = $stmt->fetch() ?: [];
                return $row ? [$row['type_acte'], $row['sous_type_acte'], (float)$row['taux_couverture'], (int)$row['part_ipm'], (int)$row['part_adherent']] : [];
            };
            $createPec = function (array $body) use ($admin, $spouseA, $pecProvider, $today, &$staffPecs): array {
                $r = $admin->post('/api/pec', $body + ['adherent_id' => $spouseA, 'prestataire_id' => $pecProvider, 'date_soins' => $today,
                    'motif' => 'Test back-office (fictif)', 'statut' => 'en_attente']);
                $id = (int)($r['json']['id'] ?? 0);
                if ($id) $staffPecs[] = $id;
                return [$r, $id];
            };
            // [type_acte, sous_type_acte, rate, part IPM, part adhérent] of an amount on the consultation line (60 %).
            $onConsultation = function (int $amount, ?int $partIpm = null): array {
                $partIpm ??= (int)round($amount * 60 / 100);
                return ['consultation', null, 60.0, $partIpm, $amount - $partIpm];
            };
            // Sous-types exist only for maternité (and must be one of its 4): any other is dropped before the barème lookup.
            [$r, $id] = $createPec(['type_acte' => 'consultation', 'sous_type_acte' => 'maternite_chirurgicale', 'montant_total' => 12345]);
            ok($r['status'] === 201 && $storedPec($id) === $onConsultation(12345),
                'consultation sent with a maternité sous-type: sous-type dropped, consultation line of the contract (not the delivery line)', why($r));
            [$r, $id] = $createPec(['type_acte' => 'maternite', 'sous_type_acte' => 'maternite_suivi', 'montant_total' => 13579]);
            ok($r['status'] === 201 && $storedPec($id) === ['maternite', 'maternite_suivi', 100.0, 13579, 0], 'maternité + maternite_suivi: kept, suivi pré/post-natal line', why($r));
            $suiviPec = $id;
            [$r, $id] = $createPec(['type_acte' => 'maternite', 'sous_type_acte' => 'maternite_inconnue', 'montant_total' => 1234, 'taux_couverture' => 50]);
            ok($r['status'] === 201 && array_slice($storedPec($id), 0, 2) === ['maternite', null], 'maternité + unknown sous-type: sous-type dropped (stored NULL)', why($r));
            [$r, $id] = $createPec(['type_acte' => 'pharmacie', 'sous_type_acte' => 'maternite_suivi', 'montant_total' => 1234, 'taux_couverture' => 50]);
            ok($r['status'] === 201 && array_slice($storedPec($id), 0, 2) === ['pharmacie', null], 'pharmacie + maternite_suivi: sous-type dropped (stored NULL)', why($r));
            // pec/update normalises too, including the sous-type already stored when only the type changes.
            $r = $admin->post("/api/pec/$suiviPec", ['type_acte' => 'consultation', 'montant_total' => 12345]);
            ok($r['status'] === 200 && $storedPec($suiviPec) === $onConsultation(12345), 'update to consultation: the stored maternite_suivi sous-type dropped, consultation line', why($r));

            // Editing an approved prise en charge: it does not count against its own ceiling (per-year consultation line, 60 %).
            $ceiling = 23456;
            [$r, $approved] = $createPec(['type_acte' => 'consultation', 'montant_total' => 31115, 'statut' => 'approuvee']);
            $first = $onConsultation(31115);
            ok($r['status'] === 201 && $first[3] < $ceiling && $storedPec($approved) === $first, 'approved consultation: 60 % of the amount, below the ceiling', why($r));
            $r = $admin->post("/api/pec/$approved", ['observations' => 'Modifiée par le test back-office (fictif)']);
            ok($r['status'] === 200 && $storedPec($approved) === $first,
                'edit of the approved prise en charge: same part IPM (its own amount is not counted as consumed)', why($r) . ' ' . json_encode($storedPec($approved)));
            [$r, $second] = $createPec(['type_acte' => 'consultation', 'montant_total' => 11111, 'statut' => 'approuvee']);
            $capped = $onConsultation(11111, $ceiling - $first[3]);
            ok($r['status'] === 201 && $capped[3] < (int)round(11111 * 60 / 100) && $storedPec($second) === $capped, 'another consultation: capped to what is left of the ceiling', why($r));
            $r = $admin->post("/api/pec/$second", ['montant_total' => 11111]);
            ok($r['status'] === 200 && $storedPec($second) === $capped, 'edit of the capped one: the other approved prise en charge still counts', why($r));
        } finally {
            if ($staffPecs) $pdo->prepare('DELETE FROM prises_en_charge WHERE id IN (' . implode(',', array_fill(0, count($staffPecs), '?')) . ')')->execute($staffPecs);
            $pdo->prepare('UPDATE mobile_policies SET snapshot = ? WHERE id = ?')->execute([$originalSnapshotA, $policyA]);
        }
    }

    step('Invoices: status ↔ paid amount, payment date, statements, provider endpoint (fictional providers, companies, amounts)');
    invoiceStep($pdo, $admin, $orgId, $stamp, $env, $repo, $port, $scratch);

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
    // Fictional barème: a family limit and a benefit schedule whose lines carry the claim keys (DESIGN §3).
    $formulaBody = ['name' => "Formule test BO $stamp", 'code' => "test_bo_$stamp", 'tagline' => 'Test', 'description' => 'Formule fictive du test back-office',
        'coverageRate' => 70, 'territorialities' => [['code' => 'SN', 'label' => 'Sénégal']], 'annualLimit' => 1000000, 'familyLimit' => 2340000, 'feesAmount' => 5000,
        'maxDependents' => 3, 'exclusions' => ['Esthétique'], 'deductibleLabel' => 'Aucune', 'highlight' => false, 'provisional' => true, 'isActive' => false,
        'sortOrder' => 99, 'prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 60, 'amount' => 100000], ['beneficiary' => 'child', 'ageMin' => 0, 'ageMax' => 25, 'amount' => 40000]],
        'guarantees' => [
            ['label' => 'Consultations', 'rateLabel' => '70 %', 'limitLabel' => '200 000 F / an', 'description' => '', 'typeActe' => 'consultation', 'rate' => '', 'ceiling' => 200000, 'ceilingPeriod' => 'par_an'],
            ['label' => 'Hospitalisation', 'rateLabel' => '100 %', 'limitLabel' => 'Frais réels', 'typeActe' => 'hospitalisation', 'rate' => 100, 'ceiling' => '', 'ceilingPeriod' => 'par_evenement'],
            ['label' => 'Accouchement chirurgical', 'rateLabel' => '90 %', 'limitLabel' => '245 000 F', 'typeActe' => 'maternite_chirurgicale', 'rate' => '90', 'ceiling' => '245000', 'ceilingPeriod' => 'par_evenement'],
            ['label' => 'Chambre', 'rateLabel' => '', 'limitLabel' => '15 000 F / jour', 'typeActe' => '', 'rate' => 50, 'ceiling' => 15000, 'ceilingPeriod' => ''],
        ]];
    // '' → null: rate of the formula, frais réels (period dropped); no type of care → display only (nothing kept).
    $expectedClaims = [
        ['typeActe' => 'consultation', 'rate' => null, 'ceiling' => 200000, 'ceilingPeriod' => 'par_an'],
        ['typeActe' => 'hospitalisation', 'rate' => 100, 'ceiling' => null, 'ceilingPeriod' => null],
        ['typeActe' => 'maternite_chirurgicale', 'rate' => 90, 'ceiling' => 245000, 'ceilingPeriod' => 'par_evenement'],
        ['typeActe' => null, 'rate' => null, 'ceiling' => null, 'ceilingPeriod' => null],
    ];
    $storedClaims = function (int $id) use ($pdo, $orgId): array {
        $stmt = $pdo->prepare('SELECT type_acte AS typeActe, rate, ceiling, ceiling_period AS ceilingPeriod FROM sub_formula_guarantees WHERE formula_id = ? AND org_id = ? ORDER BY sort_order, id');
        $stmt->execute([$id, $orgId]);
        return $stmt->fetchAll();
    };
    $storedFamilyLimit = function (int $id) use ($pdo): mixed {
        $stmt = $pdo->prepare('SELECT family_limit FROM sub_formulas WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetchColumn();
    };
    $r = $admin->post('/api/baremes-cotation/formulas', $formulaBody);
    $formulaId = (int)($r['json']['id'] ?? 0);
    if ($formulaId) $created['formulas'][] = $formulaId;
    ok($r['status'] === 201 && $formulaId > 0 && count($r['json']['data']['prices']) === 2 && count($r['json']['data']['guarantees']) === 4
        && $r['json']['data']['isActive'] === false && $r['json']['data']['provisional'] === true, 'create (prices, guarantees, inactive, provisional)', why($r));
    $data = $r['json']['data'] ?? [];
    ok(array_key_exists('familyLimit', $data) && $data['familyLimit'] === 2340000 && $storedFamilyLimit($formulaId) === 2340000, 'family limit saved (familyLimit ↔ sub_formulas.family_limit)');
    ok(claimKeys($data['guarantees'] ?? []) === $expectedClaims, 'claim keys of the guarantees returned as saved (rate / ceiling int or null, display-only line all null)');
    ok($storedClaims($formulaId) === $expectedClaims, 'claim keys stored in sub_formula_guarantees (type_acte, rate, ceiling, ceiling_period)');
    ok(array_column($data['guarantees'] ?? [], 'limitLabel') === ['200 000 F / an', 'Frais réels', '245 000 F', '15 000 F / jour']
        && ($data['guarantees'][3]['label'] ?? '') === 'Chambre', 'display texts of the guarantees kept');
    $update = ['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 55, 'amount' => 100000], ['beneficiary' => 'principal', 'ageMin' => 56, 'ageMax' => 70, 'amount' => 150000],
        ['beneficiary' => 'spouse', 'ageMin' => 0, 'ageMax' => 70, 'amount' => 90000]], 'name' => "Formule test BO $stamp (modifiée)", 'provisional' => false] + $formulaBody;
    $r = $admin->post("/api/baremes-cotation/formulas/$formulaId", $update);
    ok($r['status'] === 200 && count($r['json']['data']['prices']) === 3 && str_ends_with($r['json']['data']['name'], '(modifiée)') && $r['json']['data']['provisional'] === false, 'update (price table replaced)', why($r));
    ok(claimKeys($r['json']['data']['guarantees'] ?? []) === $expectedClaims && ($r['json']['data']['familyLimit'] ?? null) === 2340000, 'update: family limit and claim lines round-trip unchanged');
    $optics = [['label' => 'Optique', 'rateLabel' => '60 %', 'limitLabel' => '100 000 F tous les 2 ans', 'typeActe' => 'optique', 'rate' => 60, 'ceiling' => 100000, 'ceilingPeriod' => 'par_2_ans']];
    $r = $admin->post("/api/baremes-cotation/formulas/$formulaId", ['familyLimit' => '', 'guarantees' => $optics] + $update);
    $data = $r['json']['data'] ?? [];
    ok($r['status'] === 200 && array_key_exists('familyLimit', $data) && $data['familyLimit'] === null && $storedFamilyLimit($formulaId) === null, "empty family limit → none (null)", why($r));
    $opticsClaims = [['typeActe' => 'optique', 'rate' => 60, 'ceiling' => 100000, 'ceilingPeriod' => 'par_2_ans']];
    ok(claimKeys($data['guarantees'] ?? []) === $opticsClaims && $storedClaims($formulaId) === $opticsClaims, 'guarantees replaced (optics every 2 years)');
    $line = fn(array $changes) => [$changes + $optics[0]];
    $invalid = [
        'negative family limit' => [['familyLimit' => -5], 'Plafond annuel par famille invalide.'],
        'family limit not a number' => [['familyLimit' => 'beaucoup'], 'Plafond annuel par famille invalide.'],
        'unknown type of care' => [['guarantees' => $line(['typeActe' => 'massage'])], "Garantie : type d'acte inconnu."],
        'type of care used twice' => [['guarantees' => [$optics[0], ['label' => 'Lunettes enfant'] + $optics[0]]], 'est utilisé deux fois.'],
        'rate over 100' => [['guarantees' => $line(['rate' => 120])], 'Garantie : taux entre 0 et 100.'],
        'negative ceiling' => [['guarantees' => $line(['ceiling' => -1])], 'Garantie : plafond invalide.'],
        'ceiling without period' => [['guarantees' => $line(['ceilingPeriod' => ''])], 'Garantie : période du plafond requise (par événement, par an ou tous les 2 ans).'],
        'unknown period' => [['guarantees' => $line(['ceilingPeriod' => 'par_mois'])], 'Garantie : période du plafond requise (par événement, par an ou tous les 2 ans).'],
        // INT columns: 2147483647 at most (checked as sent, before any cast).
        'family limit over the INT maximum' => [['familyLimit' => 2147483648], 'Plafond annuel par famille invalide.'],
        'ceiling over the INT maximum' => [['guarantees' => $line(['ceiling' => 2147483648])], 'Garantie : plafond invalide.'],
        'ceiling as a huge string' => [['guarantees' => $line(['ceiling' => '99999999999'])], 'Garantie : plafond invalide.'],
        'price over the INT maximum' => [['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 70, 'amount' => 2147483648]]], 'Tarif : montant invalide.'],
        'annual limit over the INT maximum' => [['annualLimit' => 1e30], 'Plafond annuel invalide.'],
        'fees over the INT maximum' => [['feesAmount' => '2147483648'], "Frais d'adhésion invalides."],
    ];
    foreach ($invalid as $label => [$changes, $message]) {
        $r = $admin->post("/api/baremes-cotation/formulas/$formulaId", $changes + $update);
        ok($r['status'] === 422 && ($r['json']['code'] ?? '') === 'invalid_request' && str_contains((string)($r['json']['error'] ?? ''), $message), "$label → 422", why($r));
    }
    $r = $admin->get('/api/baremes-cotation/formulas');
    $row = findRow($r['json']['data'] ?? [], $formulaId);
    ok($row !== null && array_key_exists('familyLimit', $row) && $row['familyLimit'] === null && claimKeys($row['guarantees']) === $opticsClaims && count($row['prices']) === 3,
        'nothing stored by the refused updates');
    $r = $admin->post('/api/baremes-cotation/formulas', ['code' => "test_bo3_$stamp", 'guarantees' => $line(['rate' => 150])] + $formulaBody);
    $count = $pdo->prepare('SELECT COUNT(*) FROM sub_formulas WHERE code = ?');
    $count->execute(["test_bo3_$stamp"]);
    ok($r['status'] === 422 && (int)$count->fetchColumn() === 0, 'invalid claim line on create → 422, no formula created', why($r));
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

    // Public catalogue (DESIGN §5.2): familyLimit added, guarantees unchanged for the apps.
    $r = http('GET', '/api/mobile/v1/products');
    $limitsMatch = $r['status'] === 200 && is_array($r['json']) && $r['json'] !== [];
    $displayOnly = true;
    foreach ((array)$r['json'] as $p) {
        $stored = $service->catalog()->formulaByPublicId((string)($p['id'] ?? ''));
        if (!is_array($p) || !array_key_exists('familyLimit', $p) || !$stored || $p['familyLimit'] !== $stored['familyLimit']) $limitsMatch = false;
        foreach ((array)($p['guarantees'] ?? []) as $g) {
            $keys = array_keys((array)$g);
            sort($keys);
            if ($keys !== ['code', 'description', 'label', 'limitLabel', 'rateLabel']) $displayOnly = false;
        }
    }
    ok($limitsMatch, 'GET products: familyLimit of every formula (int or null, as stored)', why($r));
    ok($displayOnly && !str_contains($r['body'], '"typeActe"') && !str_contains($r['body'], '"ceilingPeriod"'),
        'GET products: guarantees keep exactly code, label, rateLabel, limitLabel, description (no claim key)');

    step('Barèmes de cotation: import of a barème (TEMPORARY organization, made-up formulas)');
    // importFormulas() retires the provisional formulas of the organization it runs on: never the real one here.
    $realFormulas = function () use ($pdo, $orgId): array {
        $stmt = $pdo->prepare('SELECT f.id, f.code, f.name, f.is_active, f.provisional, f.family_limit, f.updated_at,
                (SELECT COUNT(*) FROM sub_formula_prices p WHERE p.formula_id = f.id) AS prices,
                (SELECT COUNT(*) FROM sub_formula_guarantees g WHERE g.formula_id = f.id) AS guarantees
            FROM sub_formulas f WHERE f.org_id = ? ORDER BY f.id');
        $stmt->execute([$orgId]);
        return $stmt->fetchAll();
    };
    $realBefore = $realFormulas();
    $pdo->prepare('INSERT INTO organizations (name, slug, is_active) VALUES (?, ?, 0)')->execute(["Test import barèmes $stamp", "test-bo-import-$stamp"]);
    $tempOrg = (int)$pdo->lastInsertId();
    $created['orgs'][] = $tempOrg;
    ok($tempOrg > 0 && $tempOrg !== $orgId, "temporary organization #$tempOrg (inactive)");
    $tempCatalog = new SubscriptionCatalog($pdo, $tempOrg);
    $seed = fn(string $code, bool $provisional) => $tempCatalog->saveFormula(importEntry($code, "Formule $code", ['provisional' => $provisional, 'sortOrder' => 50]));
    $seed('test_bo_imp_a', true);
    $seed('test_bo_imp_old', true);
    $usedId = $seed('test_bo_imp_used', true);
    $seed('test_bo_imp_staff', false);
    // An application refers to test_bo_imp_used: retired by deactivation (kept for history).
    $pdo->prepare("INSERT INTO sub_applications (org_id, adherent_id, status, formula_id, data) VALUES (?, 0, 'cancelled', ?, '{}')")->execute([$tempOrg, $usedId]);
    $tempState = fn() => array_map(fn($f) => [$f['code'], $f['name'], $f['isActive'], $f['provisional'], $f['familyLimit'], count($f['prices']), claimKeys($f['guarantees'])],
        $tempCatalog->formulas(false));
    $stateBefore = $tempState();
    $importError = function (array $formulas) use ($tempCatalog): ?string {
        try {
            $tempCatalog->importFormulas($formulas);
            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    };
    $file = [
        importEntry('test_bo_imp_a', 'Formule A importée', ['sortOrder' => 7, 'familyLimit' => 2222222]),
        importEntry('test_bo_imp_b', 'Formule B importée'),
    ];
    $names = fn(?string $error, string $code) => $error !== null && (str_contains($error, $code) || preg_match('/\b2\b/', $error) === 1); // code or position
    $error = $importError([$file[0], importEntry('test_bo_imp_b', 'Formule B', ['familyLimit' => -1])]);
    ok($names($error, 'test_bo_imp_b') && str_contains((string)$error, 'Plafond annuel par famille invalide.') && $tempState() === $stateBefore,
        'one invalid formula: error naming it, nothing written (the valid one neither)', (string)$error);
    $error = $importError([$file[0], importEntry('test_bo_imp_b', 'B', ['guarantees' => [['label' => 'X', 'typeActe' => 'massage']]])]);
    ok($names($error, 'test_bo_imp_b') && str_contains((string)$error, "type d'acte inconnu") && $tempState() === $stateBefore, 'invalid claim line: nothing written', (string)$error);
    $error = $importError([$file[0], importEntry('test_bo_imp_a', 'Doublon')]);
    ok($names($error, 'test_bo_imp_a') && $tempState() === $stateBefore, 'same code twice in the file: refused, nothing written', (string)$error);
    $error = $importError([]);
    ok($error !== null && $tempState() === $stateBefore, 'empty barème refused');

    $result = $tempCatalog->importFormulas($file);
    $retired = $result['retired'] ?? [];
    sort($retired);
    ok(($result['created'] ?? null) === 1 && ($result['updated'] ?? null) === 1 && $retired === ['test_bo_imp_old', 'test_bo_imp_used'] && ($result['kept'] ?? null) === ['test_bo_imp_staff'],
        'import: 1 created, 1 updated, provisional formulas retired, the non-provisional one kept', json_encode(['created' => $result['created'] ?? null, 'updated' => $result['updated'] ?? null,
            'retired' => $retired, 'kept' => $result['kept'] ?? null]));
    $byCode = array_column($tempCatalog->formulas(false), null, 'code');
    $a = $byCode['test_bo_imp_a'] ?? [];
    $importedClaims = [['typeActe' => 'consultation', 'rate' => null, 'ceiling' => 98765, 'ceilingPeriod' => 'par_an'],
        ['typeActe' => 'maternite_simple', 'rate' => 100, 'ceiling' => 87654, 'ceilingPeriod' => 'par_evenement'],
        ['typeActe' => null, 'rate' => null, 'ceiling' => null, 'ceilingPeriod' => null]];
    ok(($a['name'] ?? '') === 'Formule A importée' && ($a['familyLimit'] ?? null) === 2222222 && ($a['provisional'] ?? null) === false && ($a['sortOrder'] ?? null) === 7
        && count($a['prices'] ?? []) === 2 && claimKeys($a['guarantees'] ?? []) === $importedClaims,
        'updated formula: name, family limit, prices and schedule replaced, sortOrder from the file');
    ok(($byCode['test_bo_imp_b']['sortOrder'] ?? null) === 2 && ($byCode['test_bo_imp_b']['isActive'] ?? null) === true, 'created formula: sortOrder = position in the file');
    ok(!isset($byCode['test_bo_imp_old']), 'retired provisional formula without application: deleted');
    ok(isset($byCode['test_bo_imp_used']) && $byCode['test_bo_imp_used']['isActive'] === false, 'retired provisional formula used by an application: deactivated, kept for history');
    ok(($byCode['test_bo_imp_staff']['isActive'] ?? null) === true && ($byCode['test_bo_imp_staff']['name'] ?? '') === 'Formule test_bo_imp_staff', 'non-provisional formula absent from the file: unchanged');
    ok(!$tempCatalog->hasProvisional(), 'no active provisional formula left');
    $again = $tempCatalog->importFormulas($file);
    ok(($again['created'] ?? null) === 0 && ($again['updated'] ?? null) === 2 && in_array('test_bo_imp_staff', $again['kept'] ?? [], true), 'same file again: everything updated, nothing created');

    $missing = "$scratch/absent-bareme.json";
    $broken = "$scratch/bareme-casse.json";
    $good = "$scratch/bareme-fictif.json";
    file_put_contents($broken, '[{"code": ');
    file_put_contents($good, json_encode($file, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    foreach (['missing file' => $missing, 'invalid JSON' => $broken] as $label => $path) {
        try {
            $tempCatalog->importFile($path);
            ok(false, "importFile: $label refused");
        } catch (InvalidArgumentException) {
            ok(true, "importFile: $label refused (InvalidArgumentException)");
        }
    }
    $fromFile = $tempCatalog->importFile($good);
    ok(($fromFile['updated'] ?? null) === 2, 'importFile: JSON list of formulas');

    // CLI importer, on the temporary organization only (--org, and SUBSCRIPTION_ORG_ID for the default).
    $cliFile = "$scratch/bareme-cli.json";
    $cliFormulas = [importEntry('test_bo_imp_cli', 'Formule CLI (fictive)', ['annualLimit' => 1234567, 'familyLimit' => 7654321])];
    file_put_contents($cliFile, json_encode($cliFormulas, JSON_UNESCAPED_UNICODE));
    $amounts = [1234567, 7654321, 123457, 65432, 4444, 98765, 87654, 7654];
    $leaks = fn(string $out) => array_values(array_filter($amounts, fn($a) => (bool)array_filter(amountSpellings($a), fn($s) => str_contains($out, $s))));
    $pdo->prepare('UPDATE organizations SET is_active = 1 WHERE id = ?')->execute([$tempOrg]);
    try {
        $cliEnv = $env + ['SUBSCRIPTION_ORG_ID' => (string)$tempOrg];
        [$code, $out] = importCli($site, $cliEnv, [$cliFile, "--org=$tempOrg", '--dry-run']);
        $stateAfterDry = $tempState();
        ok($code === 0 && str_contains($out, 'test_bo_imp_cli') && !$leaks($out), 'CLI --dry-run: valid, formula listed, no amount printed', "exit $code: " . masked($out));
        ok(!isset(array_column($tempCatalog->formulas(false), null, 'code')['test_bo_imp_cli']) && $realFormulas() === $realBefore, 'CLI --dry-run writes nothing');
        file_put_contents($broken, json_encode([importEntry('test_bo_imp_cli', 'Formule CLI', ['familyLimit' => -1])]));
        [$code, $out] = importCli($site, $cliEnv, [$broken, "--org=$tempOrg"]);
        ok($code === 1 && str_contains($out, 'Plafond annuel par famille invalide.') && $tempState() === $stateAfterDry, 'CLI with an invalid formula: exit 1, nothing imported', "exit $code: " . masked($out));
        if ($realFormulas() === $realBefore) {
            [$code, $out] = importCli($site, $cliEnv, [$cliFile, "--org=$tempOrg"]);
            $cli = array_column($tempCatalog->formulas(false), null, 'code')['test_bo_imp_cli'] ?? null;
            ok($code === 0 && $cli !== null && ($cli['familyLimit'] ?? null) === 7654321 && str_contains($out, "#$tempOrg"), 'CLI import into the organization given by --org', "exit $code: " . masked($out));
            ok(str_contains($out, 'Formule CLI (fictive)') && str_contains($out, 'Grille fictive du test back-office') && !$leaks($out),
                'CLI output: code, name, source and counts only (no amount, rate or ceiling)', 'amounts printed: ' . count($leaks($out)));
        }
    } finally {
        $pdo->prepare('UPDATE organizations SET is_active = 0 WHERE id = ?')->execute([$tempOrg]);
    }

    // A key left out of the file takes the default of a new formula, not the stored value: an update equals a fresh import.
    $fullEntry = importEntry('test_bo_imp_def', 'Formule défauts (fictive)', ['tagline' => 'Accroche fictive', 'description' => 'Description fictive',
        'exclusions' => ['Esthétique (fictif)'], 'deductibleLabel' => 'Franchise fictive', 'highlight' => true, 'isActive' => false, 'sortOrder' => 9]);
    $minimalEntry = ['code' => 'test_bo_imp_def', 'name' => 'Formule défauts (fictive)', 'territorialities' => [['code' => 'SN', 'label' => 'Sénégal']],
        'prices' => [['beneficiary' => 'principal', 'ageMin' => 18, 'ageMax' => 70, 'amount' => 54321]]];
    $storedDef = function () use ($tempCatalog): ?array {
        $f = array_column($tempCatalog->formulas(false), null, 'code')['test_bo_imp_def'] ?? null;
        if ($f !== null) unset($f['id'], $f['publicId']);
        return $f;
    };
    $defaults = ['tagline' => null, 'description' => null, 'coverageRate' => 0, 'annualLimit' => null, 'familyLimit' => null, 'feesAmount' => 0, 'maxDependents' => 0,
        'exclusions' => [], 'deductibleLabel' => null, 'highlight' => false, 'provisional' => true, 'isActive' => true, 'sortOrder' => 1, 'guarantees' => []];
    // Fields of the stored formula equal to their default (strict comparison).
    $atDefault = fn(?array $f) => array_keys(array_filter($defaults, fn($value, $key) => is_array($f) && array_key_exists($key, $f) && $f[$key] === $value, ARRAY_FILTER_USE_BOTH));
    $r1 = $tempCatalog->importFormulas([$fullEntry]);
    $full = $storedDef();
    ok(($r1['created'] ?? null) === 1 && $full !== null && $atDefault($full) === [],
        'import of a complete formula: no field at its default (the check below is not vacuous)', json_encode($atDefault($full)));
    $r2 = $tempCatalog->importFormulas([$minimalEntry]);
    $afterUpdate = $storedDef();
    ok(($r2['updated'] ?? null) === 1 && $afterUpdate !== null && $atDefault($afterUpdate) === array_keys($defaults) && count($afterUpdate['prices']) === 1,
        'same code again with only code, name, territorialities and prices: every other field back to its default (not the stored value)',
        'not at default: ' . json_encode(array_values(array_diff(array_keys($defaults), $atDefault($afterUpdate)))));
    $removed = $tempCatalog->deleteFormula((int)(array_column($tempCatalog->formulas(false), null, 'code')['test_bo_imp_def']['id'] ?? 0));
    $r3 = $tempCatalog->importFormulas([$minimalEntry]);
    ok($removed === 'deleted' && ($r3['created'] ?? null) === 1 && $storedDef() === $afterUpdate, 'update with keys left out = fresh import of the same file (every field, prices and schedule)');

    // GET /api/baremes/lookup for a member of another organization (the spouse of contract A, moved to the temporary
    // organization for the check): no contract data, the same reply as for an unknown member.
    $unknownMember = (int)$pdo->query('SELECT COALESCE(MAX(id), 0) + 1000 FROM adherents')->fetchColumn();
    $pdo->prepare('UPDATE adherents SET org_id = ? WHERE id = ?')->execute([$tempOrg, $spouseA]);
    try {
        $stillCovered = SubscriptionCoverage::forMember($pdo, $spouseA) !== null;
        foreach (['consultation', 'maternite_suivi', 'optique'] as $type) {
            $elsewhere = $admin->get(lookupQuery($spouseA, $type));
            $unknown = $admin->get(lookupQuery($unknownMember, $type));
            ok($stillCovered && $elsewhere['status'] === 200 && is_array($elsewhere['json']) && $elsewhere['json'] === $unknown['json']
                && !array_key_exists('contrat_en_ligne', $elsewhere['json']) && !array_key_exists('alertes', $elsewhere['json']) && !str_contains($elsewhere['body'], (string)$coverA['number']),
                "lookup ($type) for a member of another organization with an online contract: no contract data (same reply as an unknown member)", why($elsewhere));
        }
    } finally {
        $pdo->prepare('UPDATE adherents SET org_id = ? WHERE id = ?')->execute([$orgId, $spouseA]);
    }
    $back = $admin->get(lookupQuery($spouseA, 'consultation'));
    ok(($back['json']['contrat_en_ligne'] ?? null) === true, 'back in the organization: the contract applies again', why($back));
    ok($realFormulas() === $realBefore, 'formulas of the real organization untouched by the import tests');

    step('Barèmes de cotation: settings');
    $r = $admin->get('/api/baremes-cotation/settings');
    $settings = $r['json']['data'] ?? [];
    ok($r['status'] === 200 && !array_diff(['ageRules', 'medicalCases', 'medicalSurchargeRate', 'autoApprove', 'maxSpouses', 'adultAge', 'biometrics', 'documentRules', 'waitingPeriods', 'spAdjustment', 'notifyEmails', 'paymentLinkDays', 'memberNumberPrefix'], array_keys($settings)), 'every setting', why($r));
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
    $r = $admin->post('/api/baremes-cotation/settings', ['medicalSurchargeRate' => 501]);
    ok($r['status'] === 422 && str_contains($r['json']['error'] ?? '', 'cas 3'), 'case-3 surcharge over 500 % → 422');
    $rate = (int)$settings['medicalSurchargeRate'];
    $r = $admin->post('/api/baremes-cotation/settings', ['medicalSurchargeRate' => $rate === 500 ? 499 : $rate + 1, 'autoApprove' => !$settings['autoApprove']]);
    ok($r['status'] === 200 && $r['json']['data']['medicalSurchargeRate'] === ($rate === 500 ? 499 : $rate + 1) && $r['json']['data']['autoApprove'] === !$settings['autoApprove'],
        'case-3 surcharge and automatic acceptance updated', why($r));
    ok(($r['json']['data']['medicalCases'][3]['rate'] ?? null) === ($rate === 500 ? 499 : $rate + 1), 'medicalSurchargeRate kept in step with case 3 of medicalCases');
    $r = $admin->get('/api/baremes-cotation/settings');
    ok(in_array('photo', array_column($r['json']['documents'] ?? [], 'key'), true) && in_array('vaccins', array_column($r['json']['documents'] ?? [], 'key'), true),
        'settings API: the documents of documentRules with their labels', why($r));
    $r = $admin->post('/api/baremes-cotation/settings', array_intersect_key($settings, array_flip(['ageRules', 'medicalCases', 'medicalSurchargeRate', 'autoApprove', 'maxSpouses', 'adultAge', 'biometrics', 'documentRules', 'waitingPeriods', 'spAdjustment', 'notifyEmails', 'paymentLinkDays', 'memberNumberPrefix'])));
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
                 '/ajustement-annuel' => 'adjustmentPage', '/applications-mobiles' => 'href="/souscriptions"', '/gestion-acces' => '"key":"souscriptions"'] as $page => $marker) {
        $r = $admin->page($page);
        ok($r['status'] === 200 && str_contains($r['body'], $marker) && !preg_match('/(Warning|Notice|Deprecated|Fatal error|Parse error)\b.*?\bon line\b/', $r['body']), "page $page");
    }
    $r = $admin->page('/baremes-cotation');
    ok(str_contains($r['body'], 'Plafond annuel par famille') && str_contains($r['body'], 'maternite_chirurgicale') && str_contains($r['body'], 'par_2_ans'),
        'barèmes page: family limit and the claim columns of the guarantees (type of care, period)');
    ok(str_contains($r['body'], '<option value="maternite_suivi">') && str_contains($r['body'], 'Maternit&eacute; (sans sous-type)'),
        'barèmes page: "Suivi pré/post-natal" type of care, bare maternité labelled "sans sous-type"');
    ok(str_contains($r['body'], 'x-model="settings.medicalCases[n].action"') && str_contains($r['body'], 'x-model="settings.autoApprove"'),
        'barèmes page › Paramètres: action per medical case and automatic acceptance');
    ok(str_contains($r['body'], 'settings.documentRules[d.key].required') && str_contains($r['body'], 'settings.biometrics.bmi.review')
        && str_contains($r['body'], 'settings.biometrics.bloodPressure[t.k][0]'), 'barèmes page › Paramètres: documents demandés and biometric thresholds');
    ok(str_contains($r['body'], 'x-model.number="settings.maxSpouses"') && str_contains($r['body'], 'x-model.number="settings.adultAge"'),
        'barèmes page › Paramètres: most spouses and age of majority');
    $r = $admin->page("/souscriptions/$appA");
    ok(str_contains($r['body'], 'app.autoApproved') && str_contains($r['body'], 'auto_approved:'), 'detail page: "acceptée automatiquement" marker and event label');
    $r = $admin->page('/prises-en-charge');
    ok($r['status'] === 200 && str_contains($r['body'], '<option value="maternite_suivi">'), 'prises en charge page: "Suivi pré/post-natal" maternité sous-type');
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
    $r = $admin->get("/api/baremes-cotation/matrix/export?format=json&id=$sampleId");
    $exported = json_decode($r['body'], true);
    ok($r['status'] === 200 && str_starts_with($r['headers']['content-disposition'] ?? '', 'attachment') && ($exported['items'] ?? null) == $sample['items']
        && ($exported['families'] ?? null) == $sample['families'], 'export JSON (format=json, same content)');
    // Excel / CSV (the default format is xlsx): the file read back gives the same families and items.
    require_once "$site/src/core/Spreadsheet.php";
    $sheetFiles = [];
    foreach (['xlsx' => 'export', 'csv' => 'export?format=csv'] as $format => $query) {
        $r = $admin->get("/api/baremes-cotation/matrix/$query" . (str_contains($query, '?') ? '&' : '?') . "id=$sampleId");
        $type = $r['headers']['content-type'] ?? '';
        $sheetFiles[$format] = "$scratch/matrice-export.$format";
        file_put_contents($sheetFiles[$format], $r['body']);
        $sheet = ['data' => [], 'errors' => ['unreadable']];
        try {
            $sheet = SubscriptionMatrix::fromSheetRows(Spreadsheet::read($sheetFiles[$format]));
        } catch (InvalidArgumentException $e) {
            $sheet['errors'] = [$e->getMessage()];
        }
        ok($r['status'] === 200 && str_starts_with($type, $format === 'xlsx' ? Spreadsheet::XLSX_MIME : 'text/csv')
            && str_contains($r['headers']['content-disposition'] ?? '', "attachment; filename=\"matrice-BO-TEST-$stamp.$format\"")
            && ($r['headers']['cache-control'] ?? '') === 'private, no-store' && ($r['headers']['x-content-type-options'] ?? '') === 'nosniff'
            && str_starts_with($r['body'], $format === 'xlsx' ? "PK\x03\x04" : "\xEF\xBB\xBF"), "export $format (type, file name, no-store)", why($r));
        ok(!$sheet['errors'] && ($sheet['data']['items'] ?? null) == $sample['items'] && ($sheet['data']['families'] ?? null) == $sample['families']
            && ($sheet['data']['version'] ?? null) === "BO-TEST-$stamp", "export $format read back: same families and items", count($sheet['errors']) . ' error(s)');
    }
    $r = $admin->get("/api/baremes-cotation/matrix/export?format=pdf&id=$sampleId");
    ok($r['status'] === 422, 'export: unknown format → 422', why($r));
    $r = $admin->get('/api/baremes-cotation/matrix/export?format=xlsx&id=999999999');
    ok($r['status'] === 404, 'export: unknown version → 404', why($r));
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
    // Re-import of the exported Excel and CSV files (the CSV under another version name): new active versions with the
    // same families and items.
    $previousId = $importId;
    foreach (['xlsx' => Spreadsheet::XLSX_MIME, 'csv' => 'text/csv'] as $format => $mime) {
        $version = $format === 'csv' ? "BO-TEST-CSV-$stamp" : "BO-TEST-$stamp";
        if ($format === 'csv') file_put_contents($sheetFiles['csv'], str_replace(";BO-TEST-$stamp\r\n", ";$version\r\n", (string)file_get_contents($sheetFiles['csv'])));
        $r = $admin->upload('/api/baremes-cotation/matrix/import', ['file' => new CURLFile($sheetFiles[$format], $mime, "matrice-modifiee.$format")]);
        $newId = (int)($r['json']['id'] ?? 0);
        if ($newId) $created['matrix'][] = $newId;
        $active = $service->matrix()->active();
        ok($r['status'] === 201 && $newId > $previousId && ($active['id'] ?? 0) === $newId && ($active['version'] ?? '') === $version
            && str_contains((string)$active['source'], "matrice-modifiee.$format") && ($active['data']['items'] ?? null) == $sample['items']
            && ($active['data']['families'] ?? null) == $sample['families'], "import the exported $format file: new active version, same content", why($r));
        $previousId = max($previousId, $newId);
    }
    // A file with an invalid value: refused with the line and the item, never the value; nothing saved.
    // tabac row: Identifiant;Affection;Groupe;Règle;Famille;Niv. 3;Niv. 2 possible… → the "Niv. 2 possible" cell gets a made-up word.
    $bad = (string)preg_replace('/^(tabac;(?:[^;]*;){5})Non;/m', '${1}peut-etre-xyz;', (string)file_get_contents($sheetFiles['csv']));
    file_put_contents("$scratch/matrice-erreur.csv", $bad);
    $r = $admin->upload('/api/baremes-cotation/matrix/import', ['file' => new CURLFile("$scratch/matrice-erreur.csv", 'text/csv', 'matrice-erreur.csv')]);
    if (!empty($r['json']['id'])) $created['matrix'][] = (int)$r['json']['id'];
    $error = (string)($r['json']['error'] ?? '');
    ok($r['status'] === 422 && preg_match('/Ligne \d+ \(tabac\) : « Niv\. 2 possible » doit valoir Oui ou Non/u', $error) === 1 && !str_contains($error, 'peut-etre-xyz')
        && ($service->matrix()->active()['id'] ?? 0) === $previousId, 'invalid Excel/CSV value → 422 with line and item, value not echoed, nothing saved', why($r));
    file_put_contents("$scratch/ancien.xls", "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 1024));
    $r = $admin->upload('/api/baremes-cotation/matrix/import', ['file' => new CURLFile("$scratch/ancien.xls", 'application/vnd.ms-excel', 'ancien.xls')]);
    if (!empty($r['json']['id'])) $created['matrix'][] = (int)$r['json']['id'];
    ok($r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), '.xlsx'), 'old .xls refused (save as .xlsx or CSV)', why($r));
    $r = $admin->upload('/api/baremes-cotation/matrix/import', []);
    ok($r['status'] === 422 && ($r['json']['error'] ?? '') === 'Fichier Excel (.xlsx) ou CSV requis.', 'import without a file → 422', why($r));
    $r = $admin->page('/baremes-cotation');
    ok(str_contains($r['body'], 'Importer un fichier Excel/CSV') && str_contains($r['body'], 'export?format=csv') && str_contains($r['body'], 'T&eacute;l&eacute;charger le mod&egrave;le')
        && !str_contains($r['body'], 'Importer un fichier JSON'), 'barèmes page: Excel/CSV import, Excel and CSV export, template link');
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
    stopServer($server);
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
        // Settings and the active matrix are restored, test formulas and the temporary organization removed, even when the test data is kept.
        if (($orgId ?? 0)) cleanup($pdo, $site, $orgId, ['adherents' => [], 'applications' => [], 'users' => [], 'profiles' => [], 'formulas' => $created['formulas'],
            'matrix' => [], 'adjustments' => [], 'orgs' => $created['orgs']], $restore);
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
        $pdo->prepare("DELETE FROM prises_en_charge WHERE adherent_id IN ($in)")->execute($ids);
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
    // Gestion des accès: journal entries about (or by) the test accounts and profiles, temporary insurers of the access tests.
    try {
        foreach (['user' => 'users', 'profile' => 'profiles'] as $type => $key) {
            $list = array_values(array_unique(array_map('intval', $created[$key])));
            if (!$list) continue;
            $in = implode(',', array_fill(0, count($list), '?'));
            $pdo->prepare("DELETE FROM access_audit WHERE target_type = ? AND target_id IN ($in)")->execute([$type, ...$list]);
            if ($type === 'user') $pdo->prepare("DELETE FROM access_audit WHERE actor_user_id IN ($in)")->execute($list);
        }
        foreach (array_unique(array_map('intval', $created['accessOrgs'] ?? [])) as $tempOrg) {
            $stmt = $pdo->prepare("SELECT 1 FROM organizations WHERE id = ? AND slug LIKE 'test-bo-acces-%'");
            $stmt->execute([$tempOrg]);
            if ($tempOrg <= 0 || $tempOrg === $orgId || !$stmt->fetchColumn()) continue;
            foreach (['access_audit', 'users', 'access_profiles'] as $table) $pdo->prepare("DELETE FROM $table WHERE org_id = ?")->execute([$tempOrg]);
            $pdo->prepare('DELETE FROM organizations WHERE id = ?')->execute([$tempOrg]);
        }
    } catch (PDOException $e) {
        echo '  access cleanup: ' . $e->getMessage() . "\n";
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
    // Temporary organizations of the import tests (never the organization of the online subscription).
    foreach (array_unique(array_map('intval', $created['orgs'] ?? [])) as $tempOrg) {
        if ($tempOrg <= 0 || $tempOrg === $orgId) continue;
        foreach (['sub_formula_prices', 'sub_formula_guarantees', 'sub_formulas', 'sub_applications', 'sub_settings', 'sub_matrix'] as $table) {
            $pdo->prepare("DELETE FROM $table WHERE org_id = ?")->execute([$tempOrg]);
        }
        $pdo->prepare("DELETE FROM organizations WHERE id = ? AND slug LIKE 'test-bo-import-%'")->execute([$tempOrg]);
    }
    $pdo->exec("DELETE FROM prises_en_charge WHERE numero LIKE 'PEC-BO-TEST-%'");
    if ($orgId && $restore['settings'] !== null) {
        // Set off for the run: removed unless the organization had its own value (put back below).
        $pdo->prepare("DELETE FROM sub_settings WHERE org_id = ? AND setting = 'autoApprove'")->execute([$orgId]);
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

// ── Invoices: status ↔ paid amount, payment date, statements, provider endpoint ──

/**
 * Figures of each page of a printed statement (entities decoded): covered total ("Part prise en charge"), paid
 * ("Montant déjà réglé"), net (NET À PAYER), prestation count (footer), detail rows, period, "Réglée le" date and the
 * label of the first signature block. Missing values are false.
 */
function statementPages(string $html): array
{
    $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $chunks = explode('<div class="page">', $text);
    array_shift($chunks);
    $pages = [];
    foreach ($chunks as $chunk) {
        $amount = fn(string $label) => preg_match('/' . $label . '[^<]*:<\/td>\s*<td class="amount">([^<]*)FCFA/u', $chunk, $m)
            ? (int)preg_replace('/\D/', '', $m[1]) : false;
        $pages[] = [
            'covered'   => $amount('Part prise en charge'),
            'paid'      => $amount('Montant déjà réglé'),
            'net'       => $amount('NET À PAYER'),
            'count'     => preg_match('/(\d+) prestation\(s\)/u', $chunk, $m) ? (int)$m[1] : false,
            'rows'      => preg_match_all('/<tr>\s*<td>\d{2}\/\d{2}\/\d{4}<\/td>/u', $chunk),
            'period'    => preg_match('/Période: ([\d\/]+|—) - ([\d\/]+|—)/u', $chunk, $m) ? [$m[1], $m[2]] : false,
            'settled'   => preg_match('/Réglée le (\d{2}\/\d{2}\/\d{4})/u', $chunk, $m) ? $m[1] : null,
            'signature' => preg_match('/Signature & cachet ([^:<]+):<\/div>/u', $chunk, $m) ? $m[1] : false,
        ];
    }
    return $pages;
}

/** First page of a statement response (all values false when the page is missing). */
function statementPage(array $response): array
{
    return statementPages($response['body'])[0]
        ?? array_fill_keys(['covered', 'paid', 'net', 'count', 'rows', 'period', 'settled', 'signature'], false);
}

/**
 * Invoices (Daouda, 2026-11-16): "Payée" ↔ paid amount and payment date on provider and company invoices, the printed
 * statements (paid amount, NET À PAYER, company and period of a portal invoice, "Réglée le", signature term('payeur')
 * on both brands), the reimbursement report, and the provider endpoint GET /api/tiers-payant/factures (scoping).
 * Fictional companies, members, providers and amounts; everything is removed at the end (invoiceCleanup()).
 */
function invoiceStep(PDO $pdo, Staff $admin, int $orgId, string $stamp, array $env, string $repo, int $port, string $scratch): void
{
    $fx = ['prestataires' => [], 'entreprises' => [], 'adherents' => [], 'users' => []];
    $assurPlus = null;
    try {
        $brands = require "$repo/legacy/ikarange/config/brands.php";
        [$payeurIk, $payeurAp] = [$brands['ikarange']['terms']['payeur'] ?? null, $brands['assurplus']['terms']['payeur'] ?? null];
        ok($payeurIk === 'IPM' && $payeurAp === 'Compagnie', 'term payeur: "IPM" on I\'KARANGE, "Compagnie" on Assur Plus');

        // The rules themselves (src/core/Invoices.php), without the server: [total, paid, statut, date kept] → [paid, statut, date]
        require_once "$repo/legacy/ikarange/src/core/Invoices.php";
        $t = '2026-03-31';
        $wrong = [];
        foreach ([[[50000, 0, 'payee', null], [50000, 'payee', $t]], [[50000, 50000, 'validee', null], [50000, 'payee', $t]],
                     [[50000, 70000, 'en_attente', null], [50000, 'payee', $t]], [[50000, 20000, 'en_attente', '2026-01-01'], [20000, 'partiel', null]],
                     [[50000, 20000, 'validee', null], [20000, 'partiel', null]], [[50000, 0, 'partiel', null], [0, 'partiel', null]],
                     [[50000, 0, 'validee', null], [0, 'validee', null]], [[50000, 50000, 'payee', '2026-01-15'], [50000, 'payee', '2026-01-15']],
                     [[50000, -5, 'en_attente', null], [0, 'en_attente', null]], [[0, 0, 'payee', null], [0, 'payee', $t]]] as [$in, $expected]) {
            if (Invoices::normalisePayment($in[0], $in[1], $in[2], $in[3], $t) !== $expected) $wrong[] = json_encode($in);
        }
        ok(!$wrong, 'Invoices::normalisePayment: "Payée" ↔ paid amount, "Partiel", payment date kept / set / cleared', implode(' ', $wrong));
        $legacy = ['statut' => 'payee', 'montant_total' => '12345', 'montant_paye' => '0'];
        $partial = ['statut' => 'partiel', 'montant_total' => '100', 'montant_paye' => '30'];
        ok(Invoices::effectivePaid($legacy) === 12345 && Invoices::remaining($legacy) === 0 && Invoices::effectivePaid($partial) === 30 && Invoices::remaining($partial) === 70,
            'Invoices::effectivePaid / remaining: "Payée" stored with 0 counts as fully paid');
        ok(Invoices::statementPeriod(['date_facture' => '2026-05-31']) === ['2026-02-28', '2026-05-31']
            && Invoices::statementPeriod(['periode_debut' => '2026-01-01', 'date_facture' => '2026-02-10']) === ['2026-01-01', '2026-02-10']
            && Invoices::statementPeriod(['observations' => 'période du 2026-01-01 au 2026-01-31']) === ['2026-01-01', '2026-01-31'],
            'Invoices::statementPeriod: period columns, then the observations, then 3 months before the invoice date (month ends kept)');
        $threw = 0;
        foreach ([['montant_total' => 100, 'montant_paye' => 101], ['montant_total' => 'abc'], ['montant_total' => 10, 'statut' => 'x'],
                     ['montant_total' => 10, 'statut' => 'payee', 'date_paiement' => '2026-04-01'], ['montant_total' => 10, 'date_echeance' => '31/12/2026']] as $in) {
            try { Invoices::paymentFields($in, [], $t); } catch (InvalidArgumentException) { $threw++; }
        }
        ok($threw === 5, 'Invoices::paymentFields refuses an amount above the total, a non-number, an unknown status, a future payment date, a non-ISO date');
        $refused = function (array $in, array $existing = [], bool $allow = true) use ($t): bool {
            try { Invoices::paymentFields($in, $existing, $t, $allow); return false; } catch (InvalidArgumentException) { return true; }
        };
        $base = ['montant_total' => 1000, 'montant_paye' => 0, 'statut' => 'en_attente'];
        $rej = Invoices::paymentFields(['statut' => 'rejetee', 'motif_rejet' => "  Pièce\n manquante "], $base, $t, true);
        ok($rej['statut'] === 'rejetee' && $rej['motif_rejet'] === 'Pièce manquante' && $rej['montant_paye'] === 0 && $rej['date_paiement'] === null
            && Invoices::paymentFields(['statut' => 'validee'], $base, $t, true)['motif_rejet'] === null
            && Invoices::remaining(['statut' => 'rejetee', 'montant_total' => 1000, 'montant_paye' => 0]) === 0,
            'Invoices: "Rejetée" with its reason (spaces folded), nothing paid, nothing left to pay; other statuses have no reason');
        ok($refused(['statut' => 'rejetee', 'motif_rejet' => 'Pièce manquante'], $base, false) && $refused(['statut' => 'rejetee'], $base)
            && $refused(['statut' => 'rejetee', 'motif_rejet' => str_repeat('x', 501)], $base)
            && $refused(['statut' => 'rejetee', 'motif_rejet' => 'Pièce manquante'], ['statut' => 'partiel', 'montant_total' => 1000, 'montant_paye' => 300])
            && $refused(['statut' => 'rejetee', 'motif_rejet' => 'Pièce manquante'], ['statut' => 'payee', 'montant_total' => 1000, 'montant_paye' => 1000])
            && $refused(['statut' => 'rejetee', 'motif_rejet' => 'Pièce manquante', 'montant_paye' => 10], $base)
            && $refused(['statut' => 'en_attente'], ['statut' => 'rejetee', 'motif_rejet' => 'x x x', 'montant_total' => 1000, 'montant_paye' => 0]),
            'Invoices: "Rejetée" refused for company invoices, without a reason or with one too long, once paid in part or in full, with an amount paid; final once rejected');

        $today = date('Y-m-d');
        $day = fn(int $offset): string => date('Y-m-d', strtotime(sprintf('%s %+d days', $today, $offset)));
        $dmy = fn(string $ymd): string => date('d/m/Y', strtotime($ymd));
        $insert = function (string $sql, array $params) use ($pdo): int {
            $pdo->prepare($sql)->execute($params);
            return (int)$pdo->lastInsertId();
        };
        $password = bin2hex(random_bytes(12));
        foreach (['1', '2'] as $n) {
            $fx['entreprises'][$n] = $insert('INSERT INTO entreprises (org_id, raison_sociale) VALUES (?, ?)', [$orgId, "Test BO factures $n $stamp (fictif)"]);
            $fx['adherents'][$n] = $insert('INSERT INTO adherents (org_id, entreprise_id, nom, prenom, matricule) VALUES (?, ?, ?, ?, ?)',
                [$orgId, $fx['entreprises'][$n], 'TESTFACTURE', "Membre$n", "BO-FACT-$n-$stamp"]);
        }
        foreach (['a', 'b'] as $n) {
            $fx['prestataires'][$n] = $insert("INSERT INTO prestataires (org_id, nom, type, statut) VALUES (?, ?, 'clinique', 'agree')",
                [$orgId, 'Test BO prestataire ' . strtoupper($n) . " $stamp (fictif)"]);
            $fx['users'][$n] = $insert('INSERT INTO utilisateurs_prestataires (org_id, prestataire_id, login, password_hash, nom_complet, is_active) VALUES (?, ?, ?, ?, ?, 1)',
                [$orgId, $fx['prestataires'][$n], "bo.presta.$n.$stamp", password_hash($password, PASSWORD_DEFAULT), 'Test BO ' . strtoupper($n) . ' (fictif)']);
        }
        [$pa, $pb, $e1, $e2, $m1, $m2] = [$fx['prestataires']['a'], $fx['prestataires']['b'], $fx['entreprises']['1'], $fx['entreprises']['2'],
            $fx['adherents']['1'], $fx['adherents']['2']];
        // Prises en charge of provider A (made-up amounts, test markers): company 1 inside / before the period of the
        // portal invoice, company 2 inside it, and an approved one far back for the generation.
        foreach ([[1, $m1, 30000, 'facturee', -30], [2, $m1, 20000, 'facturee', -20], [3, $m1, 5000, 'facturee', -60],
                     [4, $m2, 7000, 'facturee', -25], [5, $m2, 4000, 'approuvee', -95]] as [$n, $member, $amount, $statut, $offset]) {
            insertPec($pdo, $orgId, $member, $pa, "PEC-BO-TEST-F$n-$stamp", $amount, $statut, $day($offset));
        }
        [$d1, $d2] = [$day(-40), $day(-10)];
        $marker = "Note interne BO-TEST $stamp";
        $invoice = function (array $cols) use ($pdo, $orgId, $today): int {
            $cols += ['org_id' => $orgId, 'montant_paye' => 0, 'statut' => 'en_attente', 'date_facture' => $today];
            $pdo->prepare('INSERT INTO factures_prestataires (' . implode(', ', array_keys($cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($cols));
            return (int)$pdo->lastInsertId();
        };
        // F1 as the portal submits it (one company, a period), F3 saved "Payée" with paid 0 before the fix (the reported
        // production case), F4 of provider B.
        $f1 = $invoice(['numero' => "FACT-BOT1-$stamp", 'prestataire_id' => $pa, 'entreprise_id' => $e1, 'montant_total' => 50000,
            'periode_debut' => $d1, 'periode_fin' => $d2, 'observations' => $marker]);
        $f3 = $invoice(['numero' => "FPRS-BOT3-$stamp", 'prestataire_id' => $pa, 'montant_total' => 12345, 'statut' => 'payee', 'observations' => $marker]);
        $f4 = $invoice(['numero' => "FACT-BOT4-$stamp", 'prestataire_id' => $pb, 'entreprise_id' => $e2, 'montant_total' => 7000,
            'periode_debut' => $d1, 'periode_fin' => $d2, 'observations' => $marker]);
        $docId = $insert('INSERT INTO facture_prestataire_documents (facture_id, nom_fichier, chemin, taille, type_mime) VALUES (?, ?, ?, 10, ?)',
            [$f1, 'justificatif-test.pdf', "factures-prestataires/bo-test-$stamp-absent.pdf", 'application/pdf']);
        ok($f1 && $f3 && $f4 && $docId, 'fictional companies, members, providers (with portal accounts), prises en charge and invoices');

        $stored = function (string $table, int $id) use ($pdo): array {
            $stmt = $pdo->prepare("SELECT montant_paye, statut, date_paiement FROM $table WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            return $row ? [(int)$row['montant_paye'], $row['statut'], $row['date_paiement']] : [];
        };
        $fp = fn(int $id) => $stored('factures_prestataires', $id);
        $fe = fn(int $id) => $stored('factures_entreprises', $id);
        // The body the back-office modal sends for F1.
        $modal = fn(array $changes) => $changes + ['prestataire_id' => $pa, 'montant_total' => 50000, 'montant_paye' => 0, 'date_facture' => $today,
            'date_echeance' => '', 'statut' => 'en_attente', 'date_paiement' => '', 'observations' => $marker];

        // Provider invoices: status ↔ paid amount ↔ payment date
        $r = $admin->post('/api/factures-prestataires', ['prestataire_id' => $pa, 'montant_total' => 40000, 'montant_paye' => 0, 'date_facture' => $today,
            'date_echeance' => '', 'statut' => 'payee', 'date_paiement' => '', 'observations' => $marker]);
        $f2 = (int)($r['json']['id'] ?? 0);
        ok($r['status'] === 201 && $f2 > 0 && ($r['json']['statut'] ?? '') === 'payee' && ($r['json']['montant_paye'] ?? null) === 40000
            && ($r['json']['date_paiement'] ?? null) === $today && $fp($f2) === [40000, 'payee', $today], 'new provider invoice "Payée" with paid 0 → paid = total, payment date today', why($r));
        $r = $admin->post("/api/factures-prestataires/$f1", $modal(['statut' => 'payee']));
        ok($r['status'] === 200 && $fp($f1) === [50000, 'payee', $today], 'reported case: status set to "Payée", paid left at 0 → paid = total, payment date today', why($r));
        $pg = statementPage($admin->page("/api/factures-prestataires/$f1/etat"));
        ok($pg['count'] === 2 && $pg['rows'] === 2 && $pg['covered'] === 50000 && $pg['period'] === [$dmy($d1), $dmy($d2)],
            'statement of a portal invoice: its company and period only (not the other company, not before the period)', json_encode($pg));
        ok($pg['paid'] === 50000 && $pg['net'] === 0 && $pg['settled'] === $dmy($today), 'statement of the paid invoice: "Montant déjà réglé" = total, NET À PAYER 0, "Réglée le" today', json_encode($pg));
        ok($pg['signature'] === $payeurIk, 'statement signature "Signature & cachet IPM" on I\'KARANGE (term payeur)', json_encode($pg['signature']));

        $r = $admin->post("/api/factures-prestataires/$f1", $modal(['statut' => 'validee', 'montant_paye' => 20000]));
        ok($r['status'] === 200 && ($r['json']['statut'] ?? '') === 'partiel' && $fp($f1) === [20000, 'partiel', null],
            'partial amount with "Validée" → "Partiel", payment date cleared (no longer paid)', why($r));
        $pg = statementPage($admin->page("/api/factures-prestataires/$f1/etat"));
        ok($pg['paid'] === 20000 && $pg['net'] === 30000 && $pg['settled'] === null, 'statement of the partly paid invoice: NET À PAYER = covered total − paid, no payment date', json_encode($pg));
        $r = $admin->post("/api/factures-prestataires/$f1", $modal(['statut' => 'partiel', 'montant_paye' => 50000]));
        ok($r['status'] === 200 && $fp($f1) === [50000, 'payee', $today], 'paid amount = total → "Payée", payment date today', why($r));
        $paidOn = $day(-3);
        $r = $admin->post("/api/factures-prestataires/$f1", $modal(['statut' => 'payee', 'montant_paye' => 50000, 'date_paiement' => $paidOn]));
        ok($r['status'] === 200 && $fp($f1) === [50000, 'payee', $paidOn], 'payment date entered by staff stored', why($r));
        $r = $admin->post("/api/factures-prestataires/$f1", $modal(['statut' => 'payee', 'montant_paye' => 50000, 'observations' => "$marker (modifiée)"]));
        ok($r['status'] === 200 && $fp($f1) === [50000, 'payee', $paidOn], 'a later edit of the paid invoice keeps its payment date', why($r));
        foreach (['paid above the total' => ['montant_paye' => 60000, 'statut' => 'partiel'], 'unknown status' => ['statut' => 'remboursee'],
                     'payment date in the future' => ['statut' => 'payee', 'montant_paye' => 50000, 'date_paiement' => $day(5)],
                     'negative total' => ['montant_total' => -5], 'impossible invoice date' => ['date_facture' => '2026-02-30']] as $label => $changes) {
            $r = $admin->post("/api/factures-prestataires/$f1", $modal($changes));
            ok($r['status'] === 422 && $fp($f1) === [50000, 'payee', $paidOn], "$label → 422, invoice unchanged", why($r));
        }
        $r = $admin->post("/api/factures-prestataires/$f1", $modal(['statut' => 'payee', 'montant_paye' => 50000, 'prestataire_id' => 999999999]));
        $owner = (int)$pdo->query('SELECT prestataire_id FROM factures_prestataires WHERE id = ' . $f1)->fetchColumn();
        ok($r['status'] === 404 && $owner === $pa, 'moving the invoice to a provider outside the organization → 404, unchanged', why($r));

        // Rows saved "Payée" with paid 0 before the fix: read as fully paid everywhere, without a data fix
        $r = $admin->get('/api/factures-prestataires?search=' . rawurlencode("FPRS-BOT3-$stamp"));
        $row = $r['json']['data'][0] ?? [];
        ok($r['status'] === 200 && (int)($row['montant_paye_effectif'] ?? -1) === 12345 && (int)($row['reste_a_payer'] ?? -1) === 0 && (int)($row['montant_paye'] ?? -1) === 0,
            'list: a "Payée" invoice stored with paid 0 shows paid = total and nothing left (stored amount untouched)', why($r));
        $pg = statementPage($admin->page("/api/factures-prestataires/$f3/etat"));
        ok($pg['paid'] === 12345 && $pg['net'] === 0 && $pg['settled'] === null, 'its statement: "Montant déjà réglé" = total, NET À PAYER 0, no invented payment date', json_encode($pg));
        $r = $admin->get('/api/rapports/remboursements?prestataire_id=' . $pa);
        $report = array_column($r['json']['data'] ?? [], null, 'numero');
        ok($r['status'] === 200 && (int)($report["FPRS-BOT3-$stamp"]['montant_paye'] ?? -1) === 12345 && (int)($report["FPRS-BOT3-$stamp"]['reste_a_payer'] ?? -1) === 0,
            'reimbursement report: same paid amount and balance', why($r));
        $r = $admin->post("/api/factures-prestataires/$f3", ['observations' => "$marker (modifiée)"]);
        ok($r['status'] === 200 && $fp($f3) === [12345, 'payee', null], 'editing it stores paid = total; the payment date stays unknown', why($r));
        $pages = statementPages($admin->page("/api/factures-prestataires/etat-global?ids=$f1,$f3")['body']);
        ok(count($pages) === 2 && !array_filter($pages, fn($p) => $p['net'] !== 0 || $p['signature'] !== $payeurIk),
            'global statement: both pages paid (NET À PAYER 0), signature term payeur', json_encode($pages));

        // Generation: the period goes into the invoice columns, the statement lists that period
        $r = $admin->post('/api/factures-prestataires/generate', ['date_debut' => $day(-10), 'date_fin' => $day(-100), 'prestataire_id' => $pa]);
        ok($r['status'] === 422, 'generation with the start after the end → 422', why($r));
        $r = $admin->post('/api/factures-prestataires/generate', ['date_debut' => $day(-100), 'date_fin' => $day(-90), 'prestataire_id' => $pa]);
        $stmt = $pdo->prepare("SELECT id, periode_debut, periode_fin, montant_total FROM factures_prestataires WHERE prestataire_id = ? AND numero LIKE 'FPRS-%' AND periode_debut IS NOT NULL");
        $stmt->execute([$pa]);
        $generated = $stmt->fetchAll();
        $g = (int)($generated[0]['id'] ?? 0);
        ok($r['status'] === 200 && ($r['json']['count'] ?? 0) === 1 && count($generated) === 1 && $generated[0]['periode_debut'] === $day(-100)
            && $generated[0]['periode_fin'] === $day(-90) && (int)$generated[0]['montant_total'] === 4000, 'generation for one provider: period stored in the invoice columns', why($r));
        $pg = statementPage($admin->page("/api/factures-prestataires/$g/etat"));
        ok($pg['count'] === 1 && $pg['covered'] === 4000 && $pg['net'] === 4000, 'statement of the generated invoice: the prises en charge of its period', json_encode($pg));

        // Company invoices: same rules
        $obs = "Facture auto-générée pour la période du $d1 au $d2 (test BO, fictif)";
        $companyBody = fn(array $changes) => $changes + ['entreprise_id' => $e1, 'montant_total' => 50000, 'montant_paye' => 0, 'date_facture' => $today,
            'date_echeance' => '', 'statut' => 'en_attente', 'date_paiement' => '', 'observations' => $obs];
        $r = $admin->post('/api/factures-entreprises', $companyBody(['statut' => 'payee']));
        $c1 = (int)($r['json']['id'] ?? 0);
        $c1Numero = (string)($r['json']['numero'] ?? '');
        ok($r['status'] === 201 && $c1 > 0 && $fe($c1) === [50000, 'payee', $today], 'company invoice "Payée" with paid 0 → paid = total, payment date today', why($r));
        $pg = statementPage($admin->page("/api/factures-entreprises/$c1/etat"));
        ok($pg['count'] === 2 && $pg['covered'] === 50000 && $pg['paid'] === 50000 && $pg['net'] === 0 && $pg['settled'] === $dmy($today) && $pg['signature'] === $payeurIk,
            'company statement: covered total of its members in the period, paid, NET À PAYER 0, "Réglée le", signature term payeur', json_encode($pg));
        $r = $admin->post("/api/factures-entreprises/$c1", $companyBody(['statut' => 'en_attente', 'montant_paye' => 10000]));
        ok($r['status'] === 200 && ($r['json']['statut'] ?? '') === 'partiel' && $fe($c1) === [10000, 'partiel', null], 'company invoice: partial amount → "Partiel", payment date cleared', why($r));
        $pages = statementPages($admin->page("/api/factures-entreprises/etat-global?ids=$c1")['body']);
        ok(count($pages) === 1 && $pages[0]['paid'] === 10000 && $pages[0]['net'] === 40000 && $pages[0]['settled'] === null,
            'company global statement: paid 10 000, NET À PAYER 40 000', json_encode($pages));
        $r = $admin->post("/api/factures-entreprises/$c1", ['montant_paye' => 90000]);
        ok($r['status'] === 422 && $fe($c1) === [10000, 'partiel', null], 'company invoice: paid above the total → 422, unchanged', why($r));
        $r = $admin->get('/api/factures-entreprises?search=' . rawurlencode($c1Numero));
        $row = $r['json']['data'][0] ?? [];
        ok($r['status'] === 200 && (int)($row['montant_paye_effectif'] ?? -1) === 10000 && (int)($row['reste_a_payer'] ?? -1) === 40000, 'company list: paid and balance', why($r));

        // Assur Plus brand (same code, same session store): the statements are signed by the "Compagnie"
        $apPort = $port + 3;
        $apLog = "$scratch/assurplus-server.log";
        $assurPlus = proc_open(['php', '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_reporting=-1', '-S', "127.0.0.1:$apPort", "$repo/legacy/assurplus/index.php"],
            [0 => ['pipe', 'r'], 1 => ['file', $apLog, 'w'], 2 => ['file', $apLog, 'a']], $apPipes, $repo, array_merge(getenv(), $env, ['APP_URL' => "http://127.0.0.1:$apPort"]));
        $apUp = false;
        for ($i = 0; $i < 50 && !$apUp && is_resource($assurPlus); $i++) {
            usleep(100000);
            $apUp = http('GET', "http://127.0.0.1:$apPort/login")['status'] === 200;
        }
        if (ok($apUp, "Assur Plus entry point answers on port $apPort")) {
            $ap = fn(string $path) => http('GET', "http://127.0.0.1:$apPort$path", null, ['jar' => $admin->jar]);
            $signatures = [statementPage($ap("/api/factures-prestataires/$f1/etat"))['signature'], statementPage($ap("/api/factures-entreprises/$c1/etat"))['signature']];
            foreach (statementPages($ap("/api/factures-prestataires/etat-global?ids=$f1,$f3")['body']) as $p) $signatures[] = $p['signature'];
            foreach (statementPages($ap("/api/factures-entreprises/etat-global?ids=$c1")['body']) as $p) $signatures[] = $p['signature'];
            ok(count($signatures) === 5 && array_unique($signatures) === [$payeurAp], 'Assur Plus: the 4 statements are signed "Signature & cachet Compagnie"', json_encode($signatures));
            preg_match_all('/PHP (Warning|Notice|Deprecated|Fatal error|Parse error)[^\n]*/', (string)@file_get_contents($apLog), $m);
            ok(!$m[0], 'Assur Plus server: no PHP warning or error', implode(' | ', array_slice(array_unique($m[0]), 0, 3)));
        }

        // Provider endpoint: GET /api/tiers-payant/factures
        $r = http('GET', '/api/tiers-payant/factures', null, ['headers' => ['Accept: application/json']]);
        ok($r['status'] === 401, 'provider invoices without a session → 401', why($r));
        $r = $admin->get('/api/tiers-payant/factures');
        ok($r['status'] === 401, 'provider invoices with a staff session only → 401', why($r));
        $provA = staffLogin("bo.presta.a.$stamp", $password);
        $provB = staffLogin("bo.presta.b.$stamp", $password);
        ok($provA !== null && $provB !== null, 'two fictional providers signed in through the login API');
        if (!$provA || !$provB) return;
        $r = $provA->get('/api/tiers-payant/factures');
        $list = array_column($r['json']['data'] ?? [], null, 'id');
        $ids = array_keys($list);
        sort($ids);
        $expected = [$f1, $f2, $f3, $g];
        sort($expected);
        ok($r['status'] === 200 && $ids === $expected, "provider A sees its own invoices, not provider B's", why($r) . ' ' . json_encode($ids));
        ok(!str_contains($r['body'], 'observations') && !str_contains($r['body'], 'Note interne') && !str_contains($r['body'], "bo-test-$stamp-absent")
            && !str_contains($r['body'], 'chemin'), 'no staff notes and no storage path in the answer');
        $a1 = $list[$f1] ?? [];
        ok(($a1['statut'] ?? '') === 'payee' && ($a1['statut_label'] ?? '') === 'Payée' && ($a1['montant_total'] ?? null) === 50000 && ($a1['montant_paye'] ?? null) === 50000
            && ($a1['reste'] ?? null) === 0 && ($a1['date_paiement'] ?? null) === $paidOn && ($a1['entreprise_nom'] ?? '') === "Test BO factures 1 $stamp (fictif)"
            && ($a1['periode_debut'] ?? '') === $d1 && ($a1['periode_fin'] ?? '') === $d2, 'invoice: status and French label, paid, balance, payment date, company, period', json_encode($a1));
        ok(($a1['nb_docs'] ?? 0) === 1 && ($a1['documents'] ?? null) === [['id' => $docId, 'nom_fichier' => 'justificatif-test.pdf']], 'its documents (id and file name only)');
        $a3 = $list[$f3] ?? [];
        ok(($a3['montant_paye'] ?? null) === 12345 && ($a3['reste'] ?? null) === 0 && array_key_exists('date_paiement', $a3) && $a3['date_paiement'] === null,
            'invoice saved "Payée" with 0 before the fix: paid = total for the provider too', json_encode($a3));
        $ag = $list[$g] ?? [];
        ok(($ag['statut_label'] ?? '') === 'En attente' && ($ag['montant_paye'] ?? null) === 0 && ($ag['reste'] ?? null) === 4000
            && array_key_exists('date_paiement', $ag) && $ag['date_paiement'] === null,
            'unpaid invoice: "En attente", nothing paid, balance = total', json_encode($ag));
        $summary = $r['json']['summary'] ?? [];
        ok(($summary['montant_total'] ?? null) === 50000 + 40000 + 12345 + 4000 && ($summary['montant_paye'] ?? null) === 50000 + 40000 + 12345 && ($summary['reste'] ?? null) === 4000
            && ($summary['par_statut'] ?? null) === ['en_attente' => 1, 'validee' => 0, 'partiel' => 0, 'payee' => 3, 'rejetee' => 0], 'summary: totals and count per status', json_encode($summary));
        $r = $provA->get('/api/tiers-payant/factures?statut=en_attente');
        ok($r['status'] === 200 && array_column($r['json']['data'] ?? [], 'id') === [$g], 'status filter', why($r));
        $r = $provA->get('/api/tiers-payant/factures?statut=remboursee');
        ok($r['status'] === 422, 'unknown status filter → 422', why($r));
        $r = $provB->get('/api/tiers-payant/factures');
        $b = $r['json']['data'] ?? [];
        ok($r['status'] === 200 && array_column($b, 'id') === [$f4] && ($b[0]['statut_label'] ?? '') === 'En attente' && ($b[0]['reste'] ?? null) === 7000,
            'provider B sees only its own invoice', why($r));
        $r = $provB->page("/api/tiers-payant/facture-doc/$docId");
        ok($r['status'] === 403, "provider B cannot open provider A's document → 403", why($r));
        $r = $provA->page("/api/tiers-payant/facture-doc/$docId");
        ok($r['status'] === 404, "provider A passes the owner check of its document (fictional file absent → 404)", why($r));
        $pdo->prepare('UPDATE utilisateurs_prestataires SET is_active = 0 WHERE id = ?')->execute([$fx['users']['a']]);
        $r = $provA->get('/api/tiers-payant/factures');
        ok($r['status'] === 401, 'portal account deactivated → 401 at the next request', why($r));

        // Data fix database/fix_paid_invoices.php: old "Payée" rows with less than the total paid (both families)
        $fixP = $invoice(['numero' => "FPRS-BOFIX-$stamp", 'prestataire_id' => $pa, 'montant_total' => 9000, 'statut' => 'payee', 'observations' => $marker]);
        $fixE = $insert("INSERT INTO factures_entreprises (org_id, numero, entreprise_id, montant_total, montant_paye, date_facture, statut) VALUES (?, ?, ?, 8000, 0, ?, 'payee')",
            [$orgId, "FENT-BOFIX-$stamp", $e1, $today]);
        $mine = fn(array $rows) => array_values(array_filter($rows, fn($r) => in_array($r['numero'], ["FPRS-BOFIX-$stamp", "FENT-BOFIX-$stamp"], true)));
        $found = $mine(Invoices::unsettledPaidRows($pdo, $orgId));
        ok(count($found) === 2 && $found[0]['montant_paye'] === 0 && !array_filter(Invoices::unsettledPaidRows($pdo, $orgId), fn($r) => $r['id'] === $f1 && $r['table'] === 'factures_prestataires'),
            'data fix: finds the "Payée" invoices of both families with less than the total paid, nothing else');
        $cli = function (string $args) use ($repo): string {
            exec('cd ' . escapeshellarg("$repo/legacy/ikarange") . ' && ' . escapeshellarg(PHP_BINARY) . " database/fix_paid_invoices.php $args 2>&1", $out, $code);
            return "exit $code\n" . implode("\n", $out);
        };
        $dry = $cli("--org=$orgId");
        ok(str_starts_with($dry, "exit 0\nDRY RUN") && str_contains($dry, "FPRS-BOFIX-$stamp") && str_contains($dry, "FENT-BOFIX-$stamp")
            && $fp($fixP)[0] === 0 && $fe($fixE)[0] === 0, 'data fix: the dry run (default) lists the rows and changes nothing', $dry);
        $run = $cli("--org=$orgId --apply");
        ok(str_starts_with($run, "exit 0\nAPPLY") && preg_match('/Changed: [1-9]\d* row/', $run) && $fp($fixP) === [9000, 'payee', null] && $fe($fixE) === [8000, 'payee', null],
            'data fix: --apply sets paid = total, payment date left unknown', $run);
        ok(!$mine(Invoices::unsettledPaidRows($pdo, $orgId)) && str_contains($cli("--org=$orgId --apply"), 'Nothing to fix.'), 'data fix: idempotent');

        foreach (['/factures-prestataires', '/factures-entreprises'] as $page) {
            $r = $admin->page($page);
            ok($r['status'] === 200 && str_contains($r['body'], 'onStatutChange()') && str_contains($r['body'], 'form.date_paiement')
                && str_contains($r['body'], 'paidOf(item)'), "page $page: status ↔ paid amount in the modal, payment date, effective paid amount in the list");
        }
    } finally {
        stopServer($assurPlus);
        invoiceCleanup($pdo, $fx);
    }
}

/** Removes what invoiceStep() created: invoices (and their documents), prises en charge, accounts, members, providers, companies. */
function invoiceCleanup(PDO $pdo, array $fx): void
{
    $ids = fn(string $key) => array_values(array_unique(array_map('intval', $fx[$key] ?? [])));
    $in = fn(array $list) => implode(',', array_fill(0, count($list), '?'));
    [$providers, $companies, $members, $users] = [$ids('prestataires'), $ids('entreprises'), $ids('adherents'), $ids('users')];
    if ($providers) {
        $pdo->prepare('DELETE FROM factures_prestataires WHERE prestataire_id IN (' . $in($providers) . ')')->execute($providers); // documents: ON DELETE CASCADE
        $pdo->prepare('DELETE FROM prises_en_charge WHERE prestataire_id IN (' . $in($providers) . ')')->execute($providers);
    }
    if ($companies) {
        $pdo->prepare('DELETE FROM factures_entreprises WHERE entreprise_id IN (' . $in($companies) . ')')->execute($companies);
        $pdo->prepare('DELETE FROM factures_prestataires WHERE entreprise_id IN (' . $in($companies) . ')')->execute($companies);
    }
    if ($members) {
        $pdo->prepare('DELETE FROM prises_en_charge WHERE adherent_id IN (' . $in($members) . ')')->execute($members);
        $pdo->prepare('DELETE FROM adherents WHERE id IN (' . $in($members) . ')')->execute($members);
    }
    if ($users) $pdo->prepare('DELETE FROM utilisateurs_prestataires WHERE id IN (' . $in($users) . ')')->execute($users);
    if ($providers) {
        $pdo->prepare('DELETE FROM utilisateurs_prestataires WHERE prestataire_id IN (' . $in($providers) . ')')->execute($providers);
        $pdo->prepare('DELETE FROM prestataires WHERE id IN (' . $in($providers) . ')')->execute($providers);
    }
    if ($companies) $pdo->prepare('DELETE FROM entreprises WHERE id IN (' . $in($companies) . ')')->execute($companies);
}

/** What an interrupted invoiceStep() left, found by its markers (--cleanup). */
function invoiceLeftovers(PDO $pdo): array
{
    $column = fn(string $sql) => array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    return [
        'prestataires' => $column("SELECT id FROM prestataires WHERE nom LIKE 'Test BO prestataire % (fictif)'"),
        'entreprises'  => $column("SELECT id FROM entreprises WHERE raison_sociale LIKE 'Test BO factures % (fictif)'"),
        'adherents'    => $column("SELECT id FROM adherents WHERE matricule LIKE 'BO-FACT-%' AND nom = 'TESTFACTURE'"),
        'users'        => $column("SELECT id FROM utilisateurs_prestataires WHERE login LIKE 'bo.presta.%'"),
    ];
}

$count = count($failures);
echo "\n" . ($count === 0 ? 'PASS' : 'FAIL') . ": $passed check(s) passed, $count failed\n";
foreach ($failures as $failure) echo "  - $failure\n";
echo "Server log: $serverLog\n";
exit($count === 0 ? 0 : 1);
