<?php

/**
 * Bootstrap – load env, config, DB, session, core services, helpers.
 */

// ── Env loader ──────────────────────────────────────────
function loadEnv(string $path): void
{
    if (!is_file($path)) return;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        [$key, $val] = array_pad(explode('=', $line, 2), 2, '');
        $val = trim($val);
        if (!getenv($key)) {
            putenv("$key=$val");
            $_ENV[$key] = $val;
        }
    }
}

$basePath = dirname(__DIR__);
loadEnv($basePath . '/.env');

// ── Config ──────────────────────────────────────────────
$appConfig = require $basePath . '/config/app.php';
$dbConfig  = require $basePath . '/config/database.php';

date_default_timezone_set($appConfig['timezone']);

// ── Database ────────────────────────────────────────────
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;

    $cfg = $GLOBALS['dbConfig'];
    $dsn = "mysql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['name']};charset={$cfg['charset']}";
    try {
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    } catch (PDOException $e) {
        if (php_sapi_name() === 'cli') {
            echo "Database connection failed: {$e->getMessage()}\nRun: php install.php\n";
            exit(1);
        }
        http_response_code(503);
        $dbName = htmlspecialchars($cfg['name']);
        echo "<!DOCTYPE html><html><head><meta charset=\"UTF-8\"><meta name=\"viewport\" content=\"width=device-width\"><title>Setup</title>";
        echo "<style>body{font-family:system-ui;max-width:500px;margin:4rem auto;padding:1rem;text-align:center;}h1{font-size:1.5rem;}code{background:#f3f4f6;padding:2px 6px;border-radius:4px;font-size:0.9rem;}</style>";
        echo "</head><body><p style=\"font-size:3rem;\">&#x1F6E0;</p>";
        echo "<h1>Base de donn&eacute;es introuvable</h1>";
        echo "<p>Cr&eacute;ez une base MySQL <code>{$dbName}</code> puis ex&eacute;cutez :</p>";
        echo "<p><code>php install.php</code></p>";
        echo "</body></html>";
        exit;
    }
    return $pdo;
}

// ── Session ─────────────────────────────────────────────
function startSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;

    $cfg = $GLOBALS['appConfig']['session'];
    session_name($cfg['name']);
    session_set_cookie_params([
        'lifetime' => $cfg['lifetime'],
        'path'     => '/',
        'secure'   => $cfg['secure'],
        'httponly'  => $cfg['httponly'],
        'samesite' => $cfg['samesite'],
    ]);
    session_start();
}

startSession();

// ── CSRF ────────────────────────────────────────────────
function csrfToken(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrfField(): string
{
    return '<input type="hidden" name="_csrf" value="' . csrfToken() . '">';
}

function verifyCsrf(): bool
{
    $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return hash_equals(csrfToken(), $token);
}

// ── Auth helpers ────────────────────────────────────────
function authUser(): ?array
{
    return $_SESSION['user'] ?? null;
}

function requireAuth(): array
{
    $user = authUser();
    if (!$user) {
        if (isApiRequest()) {
            jsonResponse(['error' => 'Non autorisé'], 401);
        }
        header('Location: /login');
        exit;
    }
    return $user;
}

function orgId(): int
{
    // Super-admin can override org_id via session
    if (isSuperAdmin() && !empty($_SESSION['switch_org_id'])) {
        return (int)$_SESSION['switch_org_id'];
    }
    return (int)(authUser()['org_id'] ?? 0);
}

function currentOrgName(): string
{
    static $name = null;
    if ($name !== null) return $name;
    $stmt = db()->prepare('SELECT name FROM organizations WHERE id = ?');
    $stmt->execute([orgId()]);
    $name = orgDisplayName((string)($stmt->fetchColumn() ?: ''));
    return $name;
}

/**
 * Name of an organization as shown on screen and on printed documents. Both brands share one database, where the
 * platform's own organization is named after the I'KARANGE brand: on another brand (Assur Plus) that name is shown
 * as the current brand's name (config/brands.php). Any other organization keeps its own name. Plain text.
 */
function orgDisplayName(string $name): string
{
    static $default = null;
    if ($default === null) {
        $brands = require basePath('config/brands.php');
        $default = orgNameKey((string)($brands['ikarange']['name'] ?? ''));
    }
    if (brand('id') !== 'ikarange' && $default !== '' && orgNameKey($name) === $default) {
        return (string)brand('name');
    }
    return $name;
}

/** Comparison key of an organization name: letters and digits only, no accents, lower case ("I'Karangé" → "ikarange"). */
function orgNameKey(string $name): string
{
    $name = html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    return preg_replace('/[^a-z0-9]/', '', strtolower($ascii !== false ? $ascii : $name)) ?? '';
}

function allOrgs(): array
{
    if (!isSuperAdmin()) return [];
    $stmt = db()->query('SELECT id, name FROM organizations WHERE is_active = 1 ORDER BY name');
    return $stmt->fetchAll();
}

// ── Super-admin helpers ────────────────────────────────
function isSuperAdmin(): bool
{
    return (bool)(authUser()['is_super'] ?? false);
}

function requireSuperAdmin(): array
{
    $user = requireAuth();
    if (empty($user['is_super'])) {
        if (isApiRequest()) {
            jsonResponse(['error' => 'Acces refuse'], 403);
        }
        header('Location: /');
        exit;
    }
    return $user;
}

// ── Prestataire auth helpers ───────────────────────────
function prestaUser(): ?array
{
    return $_SESSION['prestataire_user'] ?? null;
}

function requirePrestataire(): array
{
    $pu = prestaUser();
    if (!$pu) {
        if (isApiRequest()) {
            jsonResponse(['error' => 'Non autorisé'], 401);
        }
        header('Location: /tiers-payant');
        exit;
    }
    return $pu;
}

function prestaOrgId(): int
{
    return (int)(prestaUser()['org_id'] ?? 0);
}

// ── Adherent auth helpers ─────────────────────────────
function adherentUser(): ?array
{
    return $_SESSION['adherent_user'] ?? null;
}

function requireAdherent(): array
{
    $au = adherentUser();
    if (!$au) {
        if (isApiRequest()) {
            jsonResponse(['error' => 'Non autorise'], 401);
        }
        header('Location: /portail-adherent');
        exit;
    }
    return $au;
}

function adherentOrgId(): int
{
    return (int)(adherentUser()['org_id'] ?? 0);
}

// ── Request helpers ─────────────────────────────────────
function isApiRequest(): bool
{
    return str_starts_with($_SERVER['REQUEST_URI'] ?? '', '/api/')
        || ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
}

function jsonResponse(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonInput(): array
{
    return json_decode(file_get_contents('php://input'), true) ?: [];
}

function requestMethod(): string
{
    return strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
}

function redirect(string $url): never
{
    header("Location: $url");
    exit;
}

// ── Misc ────────────────────────────────────────────────
function basePath(string $rel = ''): string
{
    return dirname(__DIR__) . ($rel ? '/' . ltrim($rel, '/') : '');
}

function e(string $str): string
{
    return htmlspecialchars($str, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function app(): App
{
    return App::getInstance();
}

/**
 * Website brand (config/brands.php): brand() = all its settings, brand('name') = one of them.
 * The brand is APP_BRAND (constant from the brand's entry point, else the environment variable); default ikarange.
 * The mobile API (/api/mobile/…) serves the mobile apps, whatever address they call: its brand is MOBILE_APP_BRAND,
 * default assurplus (the apps call ikarange.mcedge.sn/api/mobile/v1 but are the Assur Plus apps).
 */
function brand(?string $key = null): mixed
{
    static $brand = null;
    if ($brand === null) {
        $brands = require basePath('config/brands.php');
        $id = defined('APP_BRAND') ? (string)constant('APP_BRAND') : (string)(getenv('APP_BRAND') ?: '');
        if (!defined('APP_BRAND') && isMobileApiRequest()) {
            $id = (string)(getenv('MOBILE_APP_BRAND') ?: 'assurplus');
        }
        if (!isset($brands[$id])) $id = 'ikarange';
        $brand = $brands[$id] + ['id' => $id];
    }
    return $key === null ? $brand : ($brand[$key] ?? null);
}

/** Request to the mobile API (/api/mobile/…), served for the mobile apps. */
function isMobileApiRequest(): bool
{
    $path = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    return str_starts_with($path, '/api/mobile/');
}

/**
 * Business vocabulary of the current brand (config/brands.php 'terms'), e.g. term('entreprise') = "Entreprise" on
 * I'KARANGE, "Souscripteur" on Assur Plus. Unknown in the brand → the ikarange term → the key itself. Plain text.
 */
function term(string $key): string
{
    static $default = null;
    if ($default === null) {
        $brands = require basePath('config/brands.php');
        $default = $brands['ikarange']['terms'] ?? [];
    }
    return (string)(brand('terms')[$key] ?? $default[$key] ?? $key);
}

/**
 * term() as a JavaScript string literal (JSON with every HTML-sensitive character escaped): as is inside a <script>,
 * through e() inside an HTML attribute (Alpine expressions), e.g. x-text="<?= e(termJs('entreprise')) ?> + ' : '".
 */
function termJs(string $key): string
{
    return (string)json_encode(term($key), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
}

// ── Core Services ───────────────────────────────────────
require_once $basePath . '/src/core/App.php';

// ── Init App ────────────────────────────────────────────
$app = App::getInstance();

/**
 * Staff session = the users row, re-read on every request (role, profile, super administrator flag, organization,
 * active flag): a role or profile change, a deactivation or a deletion takes effect at the next request instead of
 * at the next login (the session cookie lasts 30 days). Missing or inactive user → the staff session ends (the
 * provider / member parts of the session, if any, are left alone).
 */
function refreshStaffSession(): void
{
    $user = $_SESSION['user'] ?? null;
    if (!is_array($user)) return;
    $row = false;
    if (!empty($user['id'])) {
        $stmt = db()->prepare('SELECT org_id, login, full_name, email, role, profile_id, is_active, is_super FROM users WHERE id = ?');
        $stmt->execute([(int)$user['id']]);
        $row = $stmt->fetch();
    }
    if (!$row || (int)$row['is_active'] !== 1) {
        unset($_SESSION['user'], $_SESSION['switch_org_id']);
        return;
    }
    $fresh = array_merge($user, [
        'org_id'     => (int)$row['org_id'],
        'login'      => $row['login'],
        'full_name'  => $row['full_name'],
        'email'      => $row['email'],
        'role'       => $row['role'],
        'profile_id' => $row['profile_id'] !== null ? (int)$row['profile_id'] : null,
        'is_super'   => (int)$row['is_super'],
    ]);
    if ($fresh !== $user) $_SESSION['user'] = $fresh;
    if (!$fresh['is_super']) unset($_SESSION['switch_org_id']);
}

refreshStaffSession();

// If authenticated, load org data
$_currentUser = authUser();
if ($_currentUser) {
    $app->loadOrg((int)$_currentUser['org_id']);
}

// ── Back-office modules (menu + access profiles) ────────
/**
 * Back-office modules, keyed by permission key: the single source of the sidebar (navItems(), same order) and of the
 * module list of the access profile editor (Gestion des accès). A profile stores a list of these keys.
 *   href   first page of the module        paths  other pages of the same module (moduleKeyForPath())
 *   hint   extra text in the profile editor super  super administrators only, never granted through a profile
 *   label  plain text; business words come from the brand vocabulary (term(): "Souscripteurs" on Assur Plus)
 */
function accessModules(): array
{
    return [
        'dashboard'      => ['href' => '/',                       'icon' => 'bx bx-grid-alt',        'label' => 'Tableau de bord'],
        'tiers-payant'   => ['href' => '/tiers-payant',           'icon' => 'bx bx-heart',           'label' => 'Tiers payant'],
        'entreprises'    => ['href' => '/entreprises',            'icon' => 'bx bx-buildings',       'label' => term('entreprises')],
        'adherents'      => ['href' => '/adherents',              'icon' => 'bx bx-group',           'label' => 'Adhérents'],
        'prestataires'   => ['href' => '/prestataires',           'icon' => 'bx bx-plus-medical',    'label' => 'Prestataires'],
        'utilisateurs-prestataires' => ['href' => '/utilisateurs-prestataires', 'icon' => 'bx bx-user-check', 'label' => 'Utilisateurs prestataires'],
        'pec'            => ['href' => '/prises-en-charge',       'icon' => 'bx bx-file',            'label' => 'Prises en charge'],
        'ordonnances'    => ['href' => '/ordonnances',            'icon' => 'bx bx-capsule',         'label' => 'Ordonnances'],
        'teleconsultations' => ['href' => '/teleconsultations',   'icon' => 'bx bx-video',           'label' => 'Téléconsultations'],
        'factures-prest' => ['href' => '/factures-prestataires',  'icon' => 'bx bx-receipt',         'label' => 'Factures prestataires'],
        'factures-ent'   => ['href' => '/factures-entreprises',   'icon' => 'bx bx-spreadsheet',     'label' => term('factures_entreprises')],
        'primes'         => ['href' => '/primes-budget',          'icon' => 'bx bx-wallet',          'label' => 'Primes & Budget'],
        'statistiques'   => ['href' => '/statistiques',           'icon' => 'bx bx-bar-chart-alt-2', 'label' => 'Statistiques'],
        'rapports'       => ['href' => '/rapports',               'icon' => 'bx bx-printer',         'label' => 'Rapports'],
        'remboursements' => ['href' => '/remboursements',         'icon' => 'bx bx-money',           'label' => 'Remboursements'],
        'souscriptions'  => ['href' => '/souscriptions',          'icon' => 'bx bx-file-find',       'label' => 'Souscriptions',
                             'hint' => 'demandes, barèmes de cotation, ajustement annuel', 'paths' => ['/baremes-cotation', '/ajustement-annuel']],
        'mobile-apps'    => ['href' => '/applications-mobiles',   'icon' => 'bx bx-mobile-alt',      'label' => 'Applications mobiles'],
        'compagnies'     => ['href' => '/compagnies-assurance',   'icon' => 'bx bx-shield-quarter',  'label' => "Compagnies d'assurance"],
        'nomenclature'   => ['href' => '/nomenclature-actes',     'icon' => 'bx bx-list-check',      'label' => 'Nomenclature des actes'],
        'medicaments'    => ['href' => '/medicaments',            'icon' => 'bx bx-first-aid',       'label' => 'Médicaments'],
        'acces'          => ['href' => '/gestion-acces',          'icon' => 'bx bx-lock-open-alt',   'label' => 'Gestion des accès',
                             'hint' => 'utilisateurs et profils'],
        'assureurs'      => ['href' => '/assureurs',              'icon' => 'bx bx-globe',           'label' => 'Assureurs', 'super' => true],
    ];
}

// ── Navigation helper ───────────────────────────────────
function navItems(): array
{
    $items = [];
    foreach (accessModules() as $key => $module) {
        if (!empty($module['super']) && !isSuperAdmin()) continue;
        $items[] = ['key' => $key, 'href' => $module['href'], 'icon' => $module['icon'], 'label' => $module['label']];
    }
    return $items;
}

// ── Permission helpers ──────────────────────────────────
/** Keys an access profile may hold: every module except the super-administrator-only ones, in menu order. */
function grantablePermissionKeys(): array
{
    return array_keys(array_filter(accessModules(), fn(array $m) => empty($m['super'])));
}

/** Old spellings still found in stored profiles (database/002_seed.sql) → current module key. */
function legacyPermissionKeys(): array
{
    return ['factures-prestataires' => 'factures-prest', 'factures-entreprises' => 'factures-ent'];
}

/**
 * Cleans a list of permission keys before it is stored in a profile: legacy spellings mapped, unknown and
 * super-administrator-only keys dropped, duplicates removed, menu order.
 */
function normalisePermissionKeys(array $keys): array
{
    $legacy = legacyPermissionKeys();
    $wanted = [];
    foreach ($keys as $key) {
        if (!is_string($key)) continue;
        $wanted[$legacy[$key] ?? $key] = true;
    }
    return array_values(array_filter(grantablePermissionKeys(), fn(string $k) => isset($wanted[$k])));
}

function userPermissions(): array
{
    $user = authUser();
    if (!$user) return [];

    // Super-admin and administrateur see everything
    if (!empty($user['is_super']) || $user['role'] === 'administrateur') {
        return ['*'];
    }

    // Load from access_profiles if user has a profile_id
    if (!empty($user['profile_id'])) {
        static $cache = null;
        if ($cache !== null) return $cache;

        $stmt = db()->prepare('SELECT permissions FROM access_profiles WHERE id = ? AND org_id = ? AND is_active = 1');
        $stmt->execute([$user['profile_id'], $user['org_id']]);
        $row = $stmt->fetch();
        $perms = $row ? (json_decode((string)$row['permissions'], true) ?: []) : [];
        $legacy = legacyPermissionKeys();
        $cache = array_values(array_unique(array_map(fn($k) => is_string($k) ? ($legacy[$k] ?? $k) : '', is_array($perms) ? $perms : [])));
        return $cache;
    }

    // gestionnaire with no profile: default to dashboard only
    return ['dashboard'];
}

function hasPermission(string $module): bool
{
    $perms = userPermissions();
    return in_array('*', $perms) || in_array($module, $perms);
}

/** Administrator of the current organization (role Administrateur) or super administrator: every module, manages access. */
function isOrgAdmin(): bool
{
    $user = authUser();
    return $user !== null && (!empty($user['is_super']) || ($user['role'] ?? '') === 'administrateur');
}

/**
 * Server-side module guard for back-office staff: signed in (401 / → /login) and holding the module permission
 * (accessModules() key). Without it: APIs answer 403 JSON {"error":"Accès refusé"}, pages redirect to the dashboard.
 * Returns the session user. Does not check CSRF: writes still call verifyCsrf().
 */
function requirePermission(string $key): array
{
    $user = requireAuth();
    if (!hasPermission($key)) {
        if (isApiRequest()) {
            jsonResponse(['error' => 'Accès refusé'], 403);
        }
        redirect('/');
    }
    return $user;
}

/** Module key of a back-office page path ('/souscriptions/12' → 'souscriptions'), null when it is no module page. */
function moduleKeyForPath(string $path): ?string
{
    $path = '/' . trim((string)parse_url($path, PHP_URL_PATH), '/');
    foreach (accessModules() as $key => $module) {
        foreach ([$module['href'], ...($module['paths'] ?? [])] as $href) {
            if ($href === '/' ? $path === '/' : ($path === $href || str_starts_with($path, $href . '/'))) return $key;
        }
    }
    return null;
}

/** Whether the signed-in staff user may open a module (dashboard always; super-admin-only modules for super admins). */
function canOpenModule(string $key): bool
{
    $module = accessModules()[$key] ?? null;
    if ($module === null || !authUser()) return false;
    if (!empty($module['super'])) return isSuperAdmin();
    return $key === 'dashboard' || hasPermission($key);
}

// ── Format helpers ──────────────────────────────────────
function formatMontant(int|float $amount): string
{
    return number_format($amount, 0, ',', ' ') . ' F';
}

function generateNumero(string $prefix): string
{
    return $prefix . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8));
}

// ── Bareme helpers ─────────────────────────────────────

/**
 * Look up bareme for an adherent's enterprise + act type.
 * Returns the bareme row or null.
 * Members covered by an online contract get the contract's schedule line first (onlineContractBareme()); when the
 * contract has no line for that act, or for every company-plan member, the enterprise barème as before.
 */
function lookupBareme(int $adherentId, int $orgId, string $typeActe, string $sousTypeActe = ''): ?array
{
    $online = onlineContractBareme($adherentId, $orgId, $typeActe, $sousTypeActe);
    if ($online !== null) return $online;

    $key = $sousTypeActe ?: $typeActe;

    $stmt = db()->prepare('
        SELECT b.* FROM baremes b
        JOIN adherents a ON a.entreprise_id = b.entreprise_id AND a.org_id = b.org_id
        WHERE a.id = ? AND a.org_id = ? AND b.type_acte = ? AND b.is_active = 1
    ');
    $stmt->execute([$adherentId, $orgId, $key]);
    $bareme = $stmt->fetch();

    // Fallback to parent type if sub-type not found
    if (!$bareme && $sousTypeActe) {
        $stmt->execute([$adherentId, $orgId, $typeActe]);
        $bareme = $stmt->fetch();
    }

    return $bareme ?: null;
}

/**
 * Schedule line of the member's online contract for this act (docs/subscription/DESIGN.md §9), in the shape of a
 * `baremes` row with source 'contrat_en_ligne', or null: subscription module absent, adherent of another org, no
 * active online contract, contract without schedule (approved before the barèmes) or act not in it. Never fails:
 * any error is logged and gives null, so lookupBareme() falls back to the enterprise barème.
 */
function onlineContractBareme(int $adherentId, int $orgId, string $typeActe, string $sousTypeActe = ''): ?array
{
    try {
        $autoload = basePath('src/core/Subscription/autoload.php');
        if (!is_file($autoload)) return null;
        $stmt = db()->prepare('SELECT 1 FROM adherents WHERE id = ? AND org_id = ?');
        $stmt->execute([$adherentId, $orgId]);
        if (!$stmt->fetchColumn()) return null;
        require_once $autoload;
        $cover = SubscriptionCoverage::forMember(db(), $adherentId);
        return $cover ? SubscriptionCoverage::baremeFor($cover, $typeActe, $sousTypeActe) : null;
    } catch (Throwable $e) {
        error_log('onlineContractBareme: ' . $e->getMessage());
        return null;
    }
}

/**
 * Calculate cumulative IPM consumption for a given act type within the bareme period.
 * For par_evenement: returns 0 (ceiling applies per single PEC, not cumulative).
 * $excludePecId: a prise en charge left out of the sum (the one being edited, so it does not count against itself).
 */
function calculerConsommationActe(int $adherentId, int $orgId, string $typeActe, array $bareme, string $dateSoins = '', int $excludePecId = 0): int
{
    if (!$bareme['plafond_acte'] || $bareme['periode_plafond'] === 'par_evenement') {
        return 0;
    }

    $params = [$orgId, $adherentId, $typeActe, $typeActe];

    // Period filter
    $periodeSql = '';
    $year = $dateSoins ? date('Y', strtotime($dateSoins)) : date('Y');

    if ($bareme['periode_plafond'] === 'par_an') {
        $periodeSql = 'AND YEAR(p.date_soins) = ?';
        $params[] = $year;
    } elseif ($bareme['periode_plafond'] === 'par_2_ans') {
        $periodeSql = 'AND YEAR(p.date_soins) >= ? AND YEAR(p.date_soins) <= ?';
        $params[] = $year - 1;
        $params[] = $year;
    }

    // Placed after the period filter in the SQL: its parameter is bound last.
    $excludeSql = '';
    if ($excludePecId > 0) {
        $excludeSql = 'AND p.id <> ?';
        $params[] = $excludePecId;
    }

    $sql = "
        SELECT COALESCE(SUM(p.part_ipm), 0) as consomme
        FROM prises_en_charge p
        WHERE p.org_id = ?
          AND p.adherent_id = ?
          AND (p.sous_type_acte = ? OR (p.sous_type_acte IS NULL AND p.type_acte = ?))
          AND p.statut IN ('approuvee', 'facturee', 'reglee')
          $periodeSql
          $excludeSql
    ";

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetch()['consomme'];
}
