<?php
/**
 * Imports the insurer's CONFIDENTIAL underwriting matrix (rates, levels, exclusions per pathology) into sub_matrix
 * as a new active version (the previous versions are kept, inactive). The file is validated first; nothing is
 * imported when it has errors. No rate is ever printed.
 *
 * Usage (from the site root):
 *   php database/import_subscription_matrix.php [path] [--org=ID] [--dry-run]
 *     path       an Excel (.xlsx), CSV or JSON file; default config/subscription/matrix.local.json
 *                (config/subscription/*.local.* files are git-ignored, uploaded separately, never committed)
 *     --org=ID   organization (default: SUBSCRIPTION_ORG_ID, else slug "assurplus", else the first active one)
 *     --dry-run  validate only
 *
 * Format: see src/core/Subscription/Matrix.php (spreadsheet: the file exported by Barèmes de cotation › Matrice
 * médicale; JSON: the stored data). Variables already set in the environment win over .env.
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
        echo "Usage: php database/import_subscription_matrix.php [path.xlsx|path.csv|path.json] [--org=ID] [--dry-run]\n"
            . "  default path: config/subscription/matrix.local.json\n";
        exit(0);
    } elseif (!str_starts_with($arg, '--') && $path === null) $path = $arg;
    else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(1);
    }
}
$path ??= $root . '/config/subscription/matrix.local.json';
if (!is_file($path)) {
    fwrite(STDERR, "Matrix file not found: $path\n");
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

$sheetWarnings = [];
try {
    // .xlsx / .csv (Spreadsheet.php is loaded on demand) or JSON, sniffed from the content.
    $data = SubscriptionMatrix::readFile($path, basename($path), $sheetWarnings);
} catch (InvalidArgumentException $e) {
    foreach (explode("\n", $e->getMessage()) as $error) fwrite(STDERR, "  error: $error\n");
    fwrite(STDERR, "Unreadable matrix file: nothing imported.\n");
    exit(1);
}
$check = SubscriptionMatrix::validate($data, SubscriptionQuestionnaire::load($root));
foreach (array_merge($sheetWarnings, $check['warnings']) as $warning) echo "  warning: $warning\n";
if ($check['errors']) {
    foreach ($check['errors'] as $error) fwrite(STDERR, "  error: $error\n");
    fwrite(STDERR, count($check['errors']) . " error(s): nothing imported.\n");
    exit(1);
}
$items = $check['data']['items'];
$count = fn(string $flag) => count(array_filter($items, fn($rule) => !empty($rule[$flag])));
printf("Valid matrix%s: %d families, %d items (%d with a level-3 rate, %d level 2 allowed, %d exclusions, %d to define), max %d surcharged families.\n",
    $check['data']['version'] ? ' ' . $check['data']['version'] : '', count($check['data']['families']), count($items),
    count(array_filter($items, fn($rule) => isset($rule['level3Rate']))), $count('level2Allowed'), $count('exclusion'), $count('toDefine'),
    $check['data']['rules']['maxSurchargedFamilies']);
if ($dryRun) {
    echo "Dry run: nothing imported.\n";
    exit(0);
}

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
$matrix = new SubscriptionMatrix($pdo, $orgId);
$id = $matrix->save($check['data'], 'import ' . basename($path) . ' (CLI)');
$active = $matrix->active();
printf("Imported into organization #%d: matrix version %s is now active (sub_matrix #%d, %d version(s) kept).\n",
    $orgId, $active['version'], $id, count($matrix->versions()));
