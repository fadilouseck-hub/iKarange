<?php
/**
 * Imports a nomenclature of acts (table actes_medicaux) into one organization: upsert by code. The insurer's tariffs
 * are CONFIDENTIAL: keep its file outside the repository (never commit it, nor any CSV / SQL derived from it). No
 * tariff is ever printed. The committed fictional sample is database/samples/actes-test.csv (codes TEST-).
 *
 * Usage (from the site root):
 *   php database/import_actes.php [path.xlsx|path.csv] [--org=ID] [--apply] [--desactiver-absents] [--desactiver-test]
 *     path                 Excel (.xlsx) or CSV file: Code | Libellé | Type d'acte | Sous-type | Tarif (FCFA) | Actif
 *                          (the template of Nomenclature des actes › "Télécharger le modèle"); optional with
 *                          --desactiver-test alone
 *     --org=ID             organization (default: SUBSCRIPTION_ORG_ID, else slug "assurplus", else the first active one)
 *     --apply              write; without it nothing is written (counts printed)
 *     --desactiver-absents deactivate the active acts missing from the file (never deleted)
 *     --desactiver-test    deactivate the fictional test acts (code TEST-…), after the import
 *
 * Same rules as Nomenclature des actes › "Importer un fichier Excel/CSV" (src/core/ActesMedicaux.php): all or nothing,
 * row errors name the line and the code. Variables already set in the environment win over .env.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$usage = "Usage: php database/import_actes.php [path.xlsx|path.csv] [--org=ID] [--apply] [--desactiver-absents] [--desactiver-test]\n";
$path = null;
$orgId = 0;
$apply = false;
$deactivate = false;
$deactivateTest = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--org=(\d+)$/', $arg, $m)) $orgId = (int)$m[1];
    elseif ($arg === '--apply') $apply = true;
    elseif ($arg === '--desactiver-absents') $deactivate = true;
    elseif ($arg === '--desactiver-test') $deactivateTest = true;
    elseif ($arg === '--help' || $arg === '-h') { echo $usage; exit(0); }
    elseif (!str_starts_with($arg, '--') && $path === null) $path = $arg;
    else { fwrite(STDERR, "Unknown argument: $arg\n$usage"); exit(1); }
}
if ($path === null && !$deactivateTest) {
    fwrite(STDERR, "Give the path of the .xlsx / .csv file (or --desactiver-test alone).\n$usage");
    exit(1);
}
if ($path !== null && !is_file($path)) {
    fwrite(STDERR, "File not found: $path\n");
    exit(1);
}
if ($path !== null) {
    $real = realpath($path);
    $repo = realpath(dirname($root, 2));
    $sample = realpath(__DIR__ . '/samples');
    if ($real !== false && $repo !== false && str_starts_with($real, $repo . DIRECTORY_SEPARATOR)
        && !($sample !== false && str_starts_with($real, $sample . DIRECTORY_SEPARATOR))
        && !str_contains($real, DIRECTORY_SEPARATOR . 'AI-Collaboration' . DIRECTORY_SEPARATOR)) {
        echo "  warning: the file is inside the repository; keep the insurer's tariffs outside it (never commit them).\n";
    }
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
require_once $root . '/src/core/Spreadsheet.php';
require_once $root . '/src/core/PlatformSchema.php';
require_once $root . '/src/core/TiersPayant.php';
require_once $root . '/src/core/ActesMedicaux.php';

$pdo = new PDO(
    'mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('DB_PORT') ?: '3306') . ';dbname=' . (getenv('DB_NAME') ?: 'ikarange') . ';charset=utf8mb4',
    getenv('DB_USER') ?: 'root',
    getenv('DB_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
);
// The table and its columns (additive, idempotent): the same step as database/upgrade_platform.php.
PlatformSchema::createTables($pdo, __DIR__);
PlatformSchema::upgradeColumns($pdo);

if ($orgId > 0) {
    $stmt = $pdo->prepare('SELECT id FROM organizations WHERE id = ?');
    $stmt->execute([$orgId]);
    if (!$stmt->fetch()) { fwrite(STDERR, "Organization #$orgId not found.\n"); exit(1); }
} else {
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    if ($orgId <= 0) { fwrite(STDERR, "No active organization: give --org=ID.\n"); exit(1); }
}
$stmt = $pdo->prepare('SELECT name FROM organizations WHERE id = ?');
$stmt->execute([$orgId]);
printf("Organization #%d %s\n", $orgId, (string)$stmt->fetchColumn());

$plan = null;
if ($path !== null) {
    try {
        $rows = Spreadsheet::read($path, basename($path), ['maxBytes' => 20 * 1024 * 1024]);
        $parsed = ActesMedicaux::fromRows($rows);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, "  error: " . $e->getMessage() . "\nUnreadable file: nothing imported.\n");
        exit(1);
    }
    $plan = ActesMedicaux::plan($pdo, $orgId, $parsed['records'], $deactivate);
    printf("  file %s (header on line %d, columns: %s)\n", basename($path), $parsed['headerLine'], implode(', ', $parsed['columns']));
    printf("  rows read: %d · added: %d · updated: %d · unchanged: %d · to deactivate (absent): %d · errors: %d\n",
        count($parsed['records']) + count($parsed['errors']), count($plan['create']), count($plan['update']), $plan['unchanged'],
        count($plan['deactivate']), count($parsed['errors']));
    $types = [];
    foreach ($parsed['records'] as $r) $types[$r['type_acte']] = ($types[$r['type_acte']] ?? 0) + 1;
    foreach (TiersPayant::TYPES_ACTE as $key => $label) if (isset($types[$key])) echo "    $label: {$types[$key]}\n";
    foreach (array_slice($parsed['errors'], 0, 50) as $error) fwrite(STDERR, "  error: $error\n");
    if ($parsed['errors']) { fwrite(STDERR, count($parsed['errors']) . " error(s): nothing imported.\n"); exit(1); }
    if (!$parsed['records']) { fwrite(STDERR, "No act in the file.\n"); exit(1); }
}
if ($deactivateTest) {
    printf("  test acts (%s…) active: %d\n", ActesMedicaux::TEST_PREFIX, ActesMedicaux::activeTestCount($pdo, $orgId));
}
if (!$apply) {
    echo "Checked only: run again with --apply to write.\n";
    exit(0);
}
if ($plan !== null) {
    $done = ActesMedicaux::apply($pdo, $orgId, $plan);
    printf("Imported: %d added, %d updated, %d deactivated.\n", $done['nouveaux'], $done['modifies'], $done['desactives']);
}
if ($deactivateTest) {
    printf("Test acts deactivated: %d.\n", ActesMedicaux::deactivateTestCodes($pdo, $orgId));
}
