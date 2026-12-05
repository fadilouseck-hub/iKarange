<?php
/**
 * Data fix for invoices saved as "Payée" before the payment rules (provider and company invoices): their stored
 * "montant déjà réglé" is below the total (often 0). Sets montant_paye = montant_total on those rows. The payment
 * date stays as stored (unknown for old rows). Displays already read them as paid; this makes the stored data agree.
 *
 * Dry run by default: lists the rows it would change (table, id, org, invoice number, amounts) and changes nothing.
 * Run it after a database backup, dry run first, then with --apply. Idempotent: re-running finds nothing.
 *
 * Usage (from the site root):  php database/fix_paid_invoices.php [--org=ID] [--apply]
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
require_once $root . '/src/core/Invoices.php';

$apply = in_array('--apply', $argv, true);
$orgId = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--org=(\d+)$/', $arg, $m)) $orgId = (int)$m[1];
    elseif ($arg !== '--apply') { fwrite(STDERR, "Unknown option $arg\nUsage: php database/fix_paid_invoices.php [--org=ID] [--apply]\n"); exit(2); }
}

try {
    $pdo = new PDO(
        'mysql:host=' . (getenv('DB_HOST') ?: '127.0.0.1') . ';port=' . (getenv('DB_PORT') ?: '3306') . ';dbname=' . (getenv('DB_NAME') ?: 'ikarange') . ';charset=utf8mb4',
        getenv('DB_USER') ?: 'root',
        getenv('DB_PASS') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $rows = Invoices::unsettledPaidRows($pdo, $orgId);
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo ($apply ? 'APPLY' : 'DRY RUN (nothing is changed; add --apply)') . ': invoices "Payée" with less than the total paid'
    . ($orgId ? " (org $orgId)" : '') . "\n";
if (!$rows) {
    echo "Nothing to fix.\n";
    exit(0);
}
$fmt = fn(int $n): string => number_format($n, 0, ',', ' ');
foreach ($rows as $r) {
    printf("  %-22s #%-6d org %-4d %-20s paid %s → %s\n", $r['table'], $r['id'], $r['org_id'], $r['numero'],
        $fmt($r['montant_paye']), $fmt($r['montant_total']));
}
$byTable = array_count_values(array_column($rows, 'table'));
echo count($rows) . ' row(s): ' . implode(', ', array_map(fn($t, $n) => "$t $n", array_keys($byTable), $byTable)) . "\n";
if (!$apply) exit(0);

try {
    $changed = Invoices::settlePaidRows($pdo, $rows);
} catch (Throwable $e) {
    fwrite(STDERR, 'Failed, nothing changed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo "Changed: $changed row(s).\n";
