<?php
/**
 * Imports the insurer's medicine price list into the catalogue (table medicaments) of one organization: upsert by code
 * (NOART), else by name + dosage + form + packaging. The prices are the insurer's CONFIDENTIAL data: keep the file
 * outside the repository (never commit it, nor any CSV / SQL derived from it). No price is ever printed.
 *
 * Usage (from the site root):
 *   php database/import_medicaments.php /path/outside/the/repo/medicaments.xlsx [--org=ID] [--apply] [--desactiver-absents]
 *     path                 Excel (.xlsx) or CSV file: the insurer's list as it is ("Famille d'actes | NOART | LIBART |
 *                          P. PUBLIC | Nomenclature") or the back-office format (Code | Nom | … | Prix (FCFA) | Actif)
 *     --org=ID             organization (default: SUBSCRIPTION_ORG_ID, else slug "assurplus", else the first active one)
 *     --apply              write; without it the file is only checked (counts printed, nothing written)
 *     --desactiver-absents deactivate the active medicines missing from the file (never deleted)
 *
 * Same rules as Médicaments › "Importer un fichier Excel/CSV" (src/core/Medicaments.php): all or nothing, row errors
 * name the line and the code. Variables already set in the environment win over .env.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
$path = null;
$orgId = 0;
$apply = false;
$deactivate = false;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--org=(\d+)$/', $arg, $m)) $orgId = (int)$m[1];
    elseif ($arg === '--apply') $apply = true;
    elseif ($arg === '--desactiver-absents') $deactivate = true;
    elseif ($arg === '--help' || $arg === '-h') {
        echo "Usage: php database/import_medicaments.php path.xlsx|path.csv [--org=ID] [--apply] [--desactiver-absents]\n";
        exit(0);
    } elseif (!str_starts_with($arg, '--') && $path === null) $path = $arg;
    else {
        fwrite(STDERR, "Unknown argument: $arg\n");
        exit(1);
    }
}
if ($path === null || !is_file($path)) {
    fwrite(STDERR, "File not found" . ($path !== null ? ": $path" : ' (give the path of the .xlsx / .csv file)') . "\n");
    exit(1);
}
$real = realpath($path);
if ($real !== false && str_starts_with($real, realpath(dirname($root, 2)) . DIRECTORY_SEPARATOR)
    && !str_contains($real, DIRECTORY_SEPARATOR . 'AI-Collaboration' . DIRECTORY_SEPARATOR)) {
    echo "  warning: the file is inside the repository; keep the insurer's price list outside it (never commit it).\n";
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
require_once $root . '/src/core/Medicaments.php';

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
    if (!$stmt->fetch()) {
        fwrite(STDERR, "Organization #$orgId not found.\n");
        exit(1);
    }
} else {
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    if ($orgId <= 0) {
        fwrite(STDERR, "No active organization: give --org=ID.\n");
        exit(1);
    }
}
$stmt = $pdo->prepare('SELECT name FROM organizations WHERE id = ?');
$stmt->execute([$orgId]);
$orgName = (string)$stmt->fetchColumn();

try {
    $rows = Spreadsheet::read($path, basename($path), ['maxBytes' => 20 * 1024 * 1024]);
    $parsed = Medicaments::fromRows($rows);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, "  error: " . $e->getMessage() . "\nUnreadable file: nothing imported.\n");
    exit(1);
}
$plan = Medicaments::plan($pdo, $orgId, $parsed['records'], $deactivate, $parsed['columns']);
$errors = array_merge($parsed['errors'], $plan['errors']);

printf("Organization #%d %s — file %s (header on line %d, columns: %s)\n", $orgId, $orgName, basename($path), $parsed['headerLine'], implode(', ', $parsed['columns']));
printf("  rows read: %d · added: %d · updated: %d · unchanged: %d · skipped (total lines): %d · to deactivate: %d · errors: %d\n",
    count($parsed['records']) + count($parsed['errors']) + $parsed['skipped'], count($plan['create']), count($plan['update']),
    $plan['unchanged'], $parsed['skipped'], count($plan['deactivate']), count($errors));
$families = [];
foreach ($parsed['records'] as $r) $families[$r['famille'] ?? '(sans famille)'] = ($families[$r['famille'] ?? '(sans famille)'] ?? 0) + 1;
ksort($families);
foreach ($families as $f => $n) echo "    $f: $n\n";
foreach (array_slice($errors, 0, 50) as $error) fwrite(STDERR, "  error: $error\n");
if ($errors) {
    fwrite(STDERR, count($errors) . " error(s): nothing imported.\n");
    exit(1);
}
if (!$apply) {
    echo "Checked only: run again with --apply to write.\n";
    exit(0);
}
if (!$parsed['records']) {
    fwrite(STDERR, "No medicine in the file.\n");
    exit(1);
}
$done = Medicaments::apply($pdo, $orgId, $plan);
printf("Imported: %d added, %d updated, %d deactivated.\n", $done['nouveaux'], $done['modifies'], $done['desactives']);
