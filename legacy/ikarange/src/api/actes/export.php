<?php

/**
 * GET /api/actes/export?format=xlsx|csv[&modele=1] — the organization's nomenclature des actes as a file (permission
 * "nomenclature"), in the import format (src/core/ActesMedicaux.php). modele=1 (or no act yet): the header only, to fill
 * in and import. The tariffs are the insurer's data: private, never cached.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/ActesMedicaux.php');

requirePermission('nomenclature');
$oid = orgId();

$format = strtolower(trim((string)($_GET['format'] ?? 'xlsx')));
if (!in_array($format, ['xlsx', 'csv'], true)) jsonResponse(['error' => 'Format inconnu (xlsx ou csv)'], 422);

$rows = !empty($_GET['modele']) ? [array_values(ActesMedicaux::header())] : ActesMedicaux::exportRows(db(), $oid);
$template = count($rows) <= 1;
$name = ($template ? 'modele-nomenclature-actes' : 'nomenclature-actes-' . date('Ymd')) . '.' . $format;
Spreadsheet::send($format === 'csv' ? Spreadsheet::toCsv($rows) : ActesMedicaux::toXlsx($rows), $name);
