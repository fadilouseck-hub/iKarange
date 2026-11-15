<?php
/**
 * Imports the insurer's CONFIDENTIAL barème (formulas, premiums, limits, benefit schedule with rates and ceilings)
 * into sub_formulas / sub_formula_prices / sub_formula_guarantees. The whole file is validated first; nothing is
 * imported when a formula has an error. No amount, rate or ceiling is ever printed.
 *
 *  - formulas are matched by code within the organization: created or updated (prices and guarantees replaced);
 *  - the organization's other provisional formulas are retired (deleted, or deactivated when an application refers
 *    to them); its other non-provisional formulas are kept as they are;
 *  - the columns of the barème added after the first release of the 011 tables are added first when missing
 *    (SubscriptionSetup::upgradeSchema).
 *
 * Usage (from the site root):
 *   php database/import_subscription_formulas.php [path] [--org=ID] [--dry-run]
 *     path       default config/subscription/formulas.local.json (git-ignored, uploaded separately, never committed)
 *     --org=ID   organization (default: SUBSCRIPTION_ORG_ID, else slug "assurplus", else the first active one)
 *     --dry-run  validate only (no database access)
 *
 * Format: a JSON list of formulas with the keys of config/subscription/formulas.provisional.json plus familyLimit and,
 * per guarantee, typeActe / rate / ceiling / ceilingPeriod (see src/core/Subscription/Catalog.php); an optional
 * `source` string per formula is printed and otherwise ignored. Variables already set in the environment win over .env.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$path = null;
$orgId = 0;
$dryRun = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--org=(\d+)$/', $arg, $m)) $orgId = (int)$m[1];
    elseif ($arg === '--dry-run') $dryRun = true;
    elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php database/import_subscription_formulas.php [path] [--org=ID] [--dry-run]\n"
            . "  path       default config/subscription/formulas.local.json (confidential, never committed)\n"
            . "  --org=ID   organization (default: SUBSCRIPTION_ORG_ID, else slug \"assurplus\", else the first active one)\n"
            . "  --dry-run  validate the file only (no database access)\n";
        exit(0);
    } elseif (!str_starts_with($arg, '--') && $path === null) $path = $arg;
    else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(1);
    }
}
$path ??= $root . '/config/subscription/formulas.local.json';
if (!is_file($path)) {
    fwrite(STDERR, "Barème file not found: $path\n");
    exit(1);
}

$envFile = $root . '/.env';
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') continue;
        [$k, $v] = array_pad(explode('=', $line, 2), 2, '');
        $k = trim($k);
        if ($k !== '' && getenv($k) === false) putenv("$k=" . trim($v));
    }
}

require_once $root . '/src/core/Subscription/autoload.php';

// 1. Validation of the whole file (pure: no database)
try {
    $formulas = SubscriptionCatalog::readFile($path);
    $codes = SubscriptionCatalog::validateImport($formulas);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, '  error: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Nothing imported.\n");
    exit(1);
}
printf("Valid barème: %d formula(s).\n", count($formulas));
foreach ($formulas as $index => $formula) {
    $guarantees = (array)($formula['guarantees'] ?? []);
    $claimLines = count(array_filter($guarantees, fn($g) => trim((string)($g['typeActe'] ?? '')) !== ''));
    printf("  %-12s %-24s %d price row(s), %d guarantee line(s), %d claim line(s)%s%s\n",
        $codes[$index], trim((string)($formula['name'] ?? '')), count((array)$formula['prices']), count($guarantees), $claimLines,
        filter_var($formula['provisional'] ?? true, FILTER_VALIDATE_BOOLEAN) ? ' [provisional]' : '',
        is_string($formula['source'] ?? null) && trim($formula['source']) !== '' ? ' — source: ' . trim($formula['source']) : '');
}
if ($dryRun) {
    echo "Dry run: nothing imported.\n";
    exit(0);
}

// 2. Import
try {
    $pdo = new PDO(
        'mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('DB_PORT') ?: '3306') . ';dbname=' . (getenv('DB_NAME') ?: 'ikarange') . ';charset=utf8mb4',
        getenv('DB_USER') ?: 'root',
        getenv('DB_PASS') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
    );
    if (!SubscriptionSetup::installed($pdo)) {
        fwrite(STDERR, "The online-subscription tables are missing: run php database/install_mobile_api.php first.\n");
        exit(1);
    }
    if ($orgId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM organizations WHERE id = ?');
        $stmt->execute([$orgId]);
        if (!$stmt->fetchColumn()) {
            fwrite(STDERR, "Organization #$orgId not found.\n");
            exit(1);
        }
    } else {
        $orgId = SubscriptionSetup::resolveOrgId($pdo);
        if ($orgId <= 0) {
            fwrite(STDERR, "No active organization.\n");
            exit(1);
        }
    }
    $added = SubscriptionSetup::upgradeSchema($pdo);
    echo $added ? 'Schema: added ' . implode(', ', $added) . "\n" : "Schema: up to date\n";
    $catalog = new SubscriptionCatalog($pdo, $orgId);
    $result = $catalog->importFile($path);
} catch (Throwable $e) {
    fwrite(STDERR, '  error: ' . $e->getMessage() . "\n");
    fwrite(STDERR, "Import failed: fix the error and run the script again (formulas are matched by code, so a new run completes it).\n");
    exit(1);
}
$list = fn(array $codes) => $codes ? implode(', ', $codes) : 'none';
printf("Imported into organization #%d: %d created, %d updated; provisional formulas retired: %s; other formulas kept: %s.\n",
    $orgId, $result['created'], $result['updated'], $list($result['retired']), $list($result['kept']));
echo $catalog->hasProvisional()
    ? "Warning: the organization still has active provisional formulas (the apps show \"Tarif provisoire\").\n"
    : "No provisional formula left: the apps show the insurer's barème.\n";
