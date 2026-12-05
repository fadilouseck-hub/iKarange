<?php

/**
 * POST /api/actes/import — nomenclature des actes from an Excel (.xlsx) or CSV file (permission "nomenclature").
 * Multipart fields: file; mode = "preview" (default: nothing is written) or "apply"; desactiver_absents = 1 to deactivate
 * the active acts that are not in the file. Format: src/core/ActesMedicaux.php (Code, Libellé, Type d'acte, Sous-type,
 * Tarif, Actif; upsert by code).
 *
 * Answer (both modes): {ok, mode, fichier, lignes, nouveaux, modifies, inchanges, desactives, erreurs: [..],
 *   apercu: [{ligne, code, libelle, action: ajout|modification|desactivation, changements: [..]}] (first 50)}
 * "apply" with row errors → 422 {error, erreurs} and nothing is written (all or nothing, one transaction).
 * Row errors give the line and the code, never the tariff.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/ActesMedicaux.php');

if (requestMethod() !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);
requirePermission('nomenclature');
if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
$oid = orgId();
$pdo = db();

$maxBytes = 5 * 1024 * 1024;

$mode = ($_POST['mode'] ?? 'preview') === 'apply' ? 'apply' : 'preview';
$deactivateMissing = in_array((string)($_POST['desactiver_absents'] ?? ''), ['1', 'true', 'on', 'oui'], true);

$file = $_FILES['file'] ?? null;
$error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    jsonResponse(['error' => 'Fichier trop volumineux pour le serveur : enregistrez-le au format CSV ou découpez-le.'], 422);
}
if (!$file || $error !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) {
    jsonResponse(['error' => 'Fichier Excel (.xlsx) ou CSV requis.'], 422);
}
if ((int)$file['size'] > $maxBytes) jsonResponse(['error' => 'Fichier trop volumineux (5 Mo maximum).'], 422);
$name = mb_substr(basename((string)($file['name'] ?? 'actes.xlsx')), 0, 120);

try {
    $rows = Spreadsheet::read((string)$file['tmp_name'], $name, ['maxBytes' => $maxBytes]);
    $parsed = ActesMedicaux::fromRows($rows);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 422);
}

$plan = ActesMedicaux::plan($pdo, $oid, $parsed['records'], $deactivateMissing);
$apercu = [];
foreach ($plan['create'] as $r) $apercu[] = ['ligne' => $r['line'], 'code' => $r['code'], 'libelle' => $r['libelle'], 'action' => 'ajout', 'changements' => []];
foreach ($plan['update'] as $r) $apercu[] = ['ligne' => $r['line'], 'code' => $r['code'], 'libelle' => $r['libelle'], 'action' => 'modification', 'changements' => $r['changes']];
usort($apercu, fn($a, $b) => $a['ligne'] <=> $b['ligne']);
foreach ($plan['deactivate'] as $r) $apercu[] = ['ligne' => null, 'code' => $r['code'], 'libelle' => $r['libelle'], 'action' => 'desactivation', 'changements' => []];

$summary = [
    'ok' => true,
    'mode' => $mode,
    'fichier' => $name,
    'lignes' => count($parsed['records']) + count($parsed['errors']),
    'nouveaux' => count($plan['create']),
    'modifies' => count($plan['update']),
    'inchanges' => $plan['unchanged'],
    'desactives' => count($plan['deactivate']),
    'erreurs' => ActesMedicaux::capErrors($parsed['errors']),
    'nb_erreurs' => count($parsed['errors']),
    'colonnes' => $parsed['columns'],
    'apercu' => array_slice($apercu, 0, 50),
];

if ($mode === 'preview') jsonResponse($summary);

if ($parsed['errors']) {
    jsonResponse(['error' => 'Le fichier contient ' . count($parsed['errors']) . ' erreur(s) : rien n\'a été importé. Corrigez le fichier puis recommencez.',
        'erreurs' => $summary['erreurs']], 422);
}
if (!$parsed['records']) jsonResponse(['error' => 'Aucun acte dans le fichier.'], 422);

try {
    $done = ActesMedicaux::apply($pdo, $oid, $plan);
} catch (PDOException $e) {
    error_log('api/actes/import: ' . $e->getMessage());
    jsonResponse(['error' => $e->getCode() === '23000'
        ? 'Un code du fichier a été ajouté entre-temps par un autre utilisateur : relancez l\'import.'
        : "Erreur lors de l'import : rien n'a été importé."], $e->getCode() === '23000' ? 409 : 500);
}
jsonResponse(array_merge($summary, $done, ['message' => $done['nouveaux'] . ' acte(s) ajouté(s), ' . $done['modifies'] . ' modifié(s)'
    . ($done['desactives'] ? ', ' . $done['desactives'] . ' désactivé(s)' : '')]));
