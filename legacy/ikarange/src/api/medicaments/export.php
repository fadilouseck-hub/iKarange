<?php

/**
 * GET /api/medicaments/export?format=xlsx|csv[&modele=1] — the organization's medication catalogue as a file (permission
 * "medicaments"), in the import format (src/core/Medicaments.php). modele=1 (or no medication yet): the header only, to
 * fill in and import. The prices are the insurer's data: private, never cached.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/Medicaments.php');

requirePermission('medicaments');
$oid = orgId();

$format = strtolower(trim((string)($_GET['format'] ?? 'xlsx')));
if (!in_array($format, ['xlsx', 'csv'], true)) jsonResponse(['error' => 'Format inconnu (xlsx ou csv)'], 422);

$rows = !empty($_GET['modele']) ? [array_values(Medicaments::header())] : Medicaments::exportRows(db(), $oid);
$template = count($rows) <= 1;
$name = ($template ? 'modele-catalogue-medicaments' : 'catalogue-medicaments-' . date('Ymd')) . '.' . $format;
Spreadsheet::send($format === 'csv' ? Spreadsheet::toCsv($rows) : Medicaments::toXlsx($rows), $name);
