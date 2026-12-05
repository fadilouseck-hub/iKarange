<?php
/**
 * Installs the mobile API on an existing I'KARANGE site. Additive and idempotent:
 *  1. creates the mobile_* and sub_* tables (database/008_mobile_api.sql, 009_…, 010_…, 011_subscription_underwriting.sql
 *     — CREATE TABLE IF NOT EXISTS only);
 *  1a. adds the columns introduced after the first release of the 011 tables when missing (sites that already ran
 *     011: sub_formulas.family_limit and the claim schedule of sub_formula_guarantees — SubscriptionSetup::upgradeSchema,
 *     ALTER TABLE … ADD COLUMN only);
 *  1b. seeds the online subscription of its organization (settings defaults; formulas when it has none: the insurer's
 *     barème from config/subscription/formulas.local.json when that git-ignored file is present, else the provisional
 *     ones; the confidential matrix from config/subscription/matrix.local.json when present) — missing data only, see
 *     src/core/Subscription/Setup.php. An organization that already has formulas gets the barème with
 *     database/import_subscription_formulas.php (the installer says when provisional formulas are still active);
 *  2. adds the /api/mobile/v1 hook to src/router.php if missing (backup kept next to it);
 *  2b. adds the public legal pages (/assurplus/confidentialite, /assurplus/suppression-compte) to src/router.php;
 *  2c. adds the public payment-link pages (/assurplus/paiement/{token}) to src/router.php;
 *  3. adds MOBILE_SECRET to .env if missing (random, generated here, never printed).
 * Existing data and routes are not modified; existing tables only get the missing 011 columns of step 1a.
 *
 * Variables already set in the environment win over .env (same rule as src/bootstrap.php), so a local run with the
 * variables of dev/serve.sh uses the local database.
 *
 * The in-app assistant additionally needs ANTHROPIC_API_KEY in .env (added by the owner, never by this script);
 * without it the assistant answers "unavailable" and everything else works.
 *
 * Usage (on the server, from the site root):  php database/install_mobile_api.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$envFile = $root . '/.env';
if (!is_file($envFile)) {
    fwrite(STDERR, "No .env found in $root\n");
    exit(1);
}
$secretFromEnvironment = strlen((string)getenv('MOBILE_SECRET')) >= 32;
foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#') continue;
    [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
    $k = trim($k);
    if ($k !== '' && getenv($k) === false) putenv("$k=" . trim($v));
}

// 1. Tables
$pdo = new PDO(
    'mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('DB_PORT') ?: '3306') . ';dbname=' . (getenv('DB_NAME') ?: 'ikarange') . ';charset=utf8mb4',
    getenv('DB_USER') ?: 'root',
    getenv('DB_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
foreach (['008_mobile_api.sql', '009_feedback_assistant.sql', '010_online_subscription.sql', '011_subscription_underwriting.sql'] as $migration) {
    $sql = file_get_contents(__DIR__ . '/' . $migration);
    $sql = preg_replace('/^--.*$/m', '', $sql);
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if (!preg_match('/^CREATE TABLE IF NOT EXISTS/i', $statement)) {
            fwrite(STDERR, "Refusing non-additive statement\n");
            exit(1);
        }
        $pdo->exec($statement);
    }
}
$tables = $pdo->query("SHOW TABLES LIKE 'mobile\\_%'")->fetchAll(PDO::FETCH_COLUMN);
echo "Tables: " . implode(', ', $tables) . "\n";
$tables = array_merge($pdo->query("SHOW TABLES LIKE 'sub\\_%'")->fetchAll(PDO::FETCH_COLUMN),
    $pdo->query("SHOW TABLES LIKE 'adherent\\_%'")->fetchAll(PDO::FETCH_COLUMN));
echo "Online subscription tables: " . implode(', ', $tables) . "\n";

// 1a. Columns added to the 011 tables after their first release (no-op on fresh installs)
require_once $root . '/src/core/Subscription/autoload.php';
$added = SubscriptionSetup::upgradeSchema($pdo);
echo $added ? 'Schema: added ' . implode(', ', $added) . "\n" : "Schema: up to date\n";

// 1a'. Platform extensions (acts nomenclature, medication catalogue, ordonnances, teleconsultations, access audit,
// invoice payment date): 012 tables, then the new columns of existing tables. Additive only.
require_once $root . '/src/core/PlatformSchema.php';
$platformTables = PlatformSchema::createTables($pdo, __DIR__);
$platformAdded = PlatformSchema::upgradeColumns($pdo);
echo 'Platform tables: ' . implode(', ', $platformTables) . "\n";
echo $platformAdded ? 'Platform columns: added ' . implode(', ', $platformAdded) . "\n" : "Platform columns: up to date\n";
$platformFixed = PlatformSchema::dataFixes($pdo);
echo $platformFixed ? 'Platform data: fixed ' . implode(', ', $platformFixed) . "\n" : "Platform data: up to date\n";

// 1b. Online subscription seeding (idempotent: only what is missing)
$matrixFile = $root . '/config/subscription/matrix.local.json';
$formulasFile = $root . '/config/subscription/formulas.local.json';
$subscriptionOrg = SubscriptionSetup::resolveOrgId($pdo);
if ($subscriptionOrg > 0) {
    // The organization of the online subscription (SUBSCRIPTION_ORG_ID, else slug "assurplus", else the first active
    // one). Other organizations are seeded on first use (back-office Barèmes de cotation).
    $done = SubscriptionSetup::ensure($pdo, $subscriptionOrg, true);
    $matrix = (new SubscriptionMatrix($pdo, $subscriptionOrg))->active();
    printf("Online subscription (organization #%d): %d setting(s) added, %d formula(s) added, matrix %s\n",
        $subscriptionOrg, $done['settings'], $done['formulas'],
        $done['matrix'] ? 'imported' : ($matrix ? 'loaded (version ' . $matrix['version'] . ')' : 'NOT loaded'));
    if ((new SubscriptionCatalog($pdo, $subscriptionOrg))->hasProvisional()) {
        echo "Online subscription: organization #$subscriptionOrg still has provisional formulas (the apps show \"Tarif provisoire\").\n"
            . (is_file($formulasFile)
                ? "  The insurer's barème is present: php database/import_subscription_formulas.php --dry-run, then without --dry-run.\n"
                : '');
    }
} else {
    echo "Online subscription: no active organization, nothing seeded\n";
}
if (!is_file($matrixFile)) {
    echo "Reminder: the insurer's matrix (config/subscription/matrix.local.json) is confidential and never committed.\n"
        . "  Upload it separately, then: php database/import_subscription_matrix.php config/subscription/matrix.local.json\n"
        . "  Until then every application goes to staff review (\"Tarification par l'assureur\").\n";
}
if (!is_file($formulasFile)) {
    echo "Reminder: the insurer's barème (config/subscription/formulas.local.json: premiums, limits, ceilings) is confidential and never committed.\n"
        . "  Upload it separately, then: php database/import_subscription_formulas.php\n"
        . "  Until then the provisional formulas stay in place (\"Tarif provisoire\").\n";
}

// 2. Router hook
$routerFile = $root . '/src/router.php';
$router = file_get_contents($routerFile);
if (str_contains($router, "/api/mobile/v1/")) {
    echo "Router: hook already present\n";
} else {
    $anchor = "    // Static assets\n";
    $pos = strpos($router, $anchor);
    $end = $pos === false ? false : strpos($router, "    }\n", $pos);
    if ($end === false) {
        fwrite(STDERR, "Router: anchor not found, add the hook manually (see src/router.php in the repository)\n");
        exit(1);
    }
    $end += strlen("    }\n");
    $hook = "\n    // Mobile API (Assur Plus apps): token-authenticated, self-contained router.\n"
        . "    if (str_starts_with(\$path, '/api/mobile/v1/')) {\n"
        . "        require basePath('src/api/mobile/index.php');\n"
        . "        mobileRoute(\$path, \$method);\n"
        . "    }\n";
    copy($routerFile, $routerFile . '.bak-' . date('Ymd-His'));
    file_put_contents($routerFile, substr($router, 0, $end) . $hook . substr($router, $end));
    echo "Router: hook added (backup kept)\n";
}

// 2b. Public legal pages of the apps (privacy policy, account deletion: App Store / Google Play URLs)
$router = file_get_contents($routerFile);
if (str_contains($router, "'GET /assurplus/confidentialite'")) {
    echo "Router: legal pages already present\n";
} else {
    $anchor = "        // ── API – Auth ──\n";
    $pos = strpos($router, $anchor);
    if ($pos === false) {
        fwrite(STDERR, "Router: legal-pages anchor not found, add the /assurplus/* routes manually (see src/router.php in the repository)\n");
        exit(1);
    }
    $routes = "        // ── Public legal pages of the mobile apps (no login; Google Play / App Store URLs) ──\n"
        . "        'GET /assurplus/confidentialite'     => 'pages/public/privacy.php',\n"
        . "        'GET /assurplus/suppression-compte'  => 'pages/public/account-deletion.php',\n"
        . "        'POST /assurplus/suppression-compte' => 'pages/public/account-deletion.php',\n\n";
    copy($routerFile, $routerFile . '.bak-' . date('Ymd-His'));
    file_put_contents($routerFile, substr($router, 0, $pos) . $routes . substr($router, $pos));
    echo "Router: legal pages added (backup kept)\n";
}

// 2c. Public payment-link pages of the online subscription (e-mailed link; the token is not numeric, so it cannot
// go through the {id} routes)
$router = file_get_contents($routerFile);
if (str_contains($router, '/assurplus/paiement/')) {
    echo "Router: payment-link pages already present\n";
} else {
    $anchor = "        mobileRoute(\$path, \$method);\n    }\n";
    $pos = strpos($router, $anchor);
    if ($pos === false) {
        fwrite(STDERR, "Router: payment-link anchor not found, add the /assurplus/paiement hook manually (see src/router.php in the repository)\n");
        exit(1);
    }
    $pos += strlen($anchor);
    $hook = "\n    // Public payment links of the online subscription (e-mail): /assurplus/paiement/{token}[/retour].\n"
        . "    if (preg_match('#^/assurplus/paiement/([a-f0-9]{64})(/retour)?\$#', \$path, \$paymentLink)) {\n"
        . "        require basePath('src/pages/public/payment-link.php');\n"
        . "        paymentLinkPage(\$paymentLink[1], !empty(\$paymentLink[2]), \$method);\n"
        . "    }\n";
    copy($routerFile, $routerFile . '.bak-' . date('Ymd-His'));
    file_put_contents($routerFile, substr($router, 0, $pos) . $hook . substr($router, $pos));
    echo "Router: payment-link pages added (backup kept)\n";
}

// 3. Secret
$env = file_get_contents($envFile);
if (preg_match('/^MOBILE_SECRET=.{32,}$/m', $env)) {
    echo "MOBILE_SECRET: already set\n";
} elseif ($secretFromEnvironment) {
    echo "MOBILE_SECRET: set in the environment (.env not changed)\n";
} else {
    copy($envFile, $envFile . '.bak-' . date('Ymd-His'));
    file_put_contents($envFile, rtrim($env) . "\nMOBILE_SECRET=" . bin2hex(random_bytes(32)) . "\n");
    @chmod($envFile, 0600);
    echo "MOBILE_SECRET: generated (not displayed)\n";
}

echo "Mobile API installed.\n";
