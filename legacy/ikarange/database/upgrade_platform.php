<?php
/**
 * Adds the November 2026 platform extensions to an existing database (additive only, idempotent):
 * the 012 tables (actes_medicaux, medicaments, ordonnances, ordonnance_lignes, ordonnance_delivrances,
 * teleconsultations, teleconsultation_signaux, access_audit), the new columns of prises_en_charge and factures_*, and
 * the data fixes (access profiles: legacy invoice permission keys → menu keys; administrator profiles — name starting
 * with "Admin", or holding "Gestion des accès" — get the new modules nomenclature, medicaments, ordonnances,
 * teleconsultations; other profiles are left for Gestion des accès). Prints every profile it changed.
 * database/install_mobile_api.php does the same as part of its run; this script does only this step.
 *
 * Usage (from the site root):  php database/upgrade_platform.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = dirname(__DIR__);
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
require_once $root . '/src/core/PlatformSchema.php';
$pdo = new PDO(
    'mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('DB_PORT') ?: '3306') . ';dbname=' . (getenv('DB_NAME') ?: 'ikarange') . ';charset=utf8mb4',
    getenv('DB_USER') ?: 'root',
    getenv('DB_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);
try {
    $tables = PlatformSchema::createTables($pdo, __DIR__);
    $added = PlatformSchema::upgradeColumns($pdo);
    $fixed = PlatformSchema::dataFixes($pdo);
} catch (Throwable $e) {
    fwrite(STDERR, 'Upgrade failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo 'Tables: ' . implode(', ', $tables) . "\n";
echo $added ? 'Columns added: ' . implode(', ', $added) . "\n" : "Columns: up to date\n";
echo $fixed ? "Data fixed:\n  - " . implode("\n  - ", $fixed) . "\n" : "Data: up to date\n";
