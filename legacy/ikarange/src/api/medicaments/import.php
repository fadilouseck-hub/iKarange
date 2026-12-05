<?php

/**
 * POST /api/medicaments/import — catalogue des médicaments from an Excel (.xlsx) or CSV file (permission "medicaments").
 * Multipart fields: file; mode = "preview" (default: nothing is written) or "apply"; desactiver_absents = 1 to deactivate
 * the active medications that are not in the file. Format: src/core/Medicaments.php (Code, Nom, DCI, Forme, Dosage,
 * Conditionnement, Famille, Prix, Actif; the insurer's list NOART / LIBART / P. PUBLIC / Famille d'actes as it is; upsert by code, else by name + dosage + form + packaging; codes MED-00001… generated).
 *
 * Answer (both modes): {ok, mode, fichier, lignes, nouveaux, modifies, inchanges, ignores (total lines skipped), desactives,
 *   codes_generes, erreurs: [..],
 *   apercu: [{ligne, code, nom, action: ajout|modification|desactivation, changements: [..], code_genere}] (first 50)}
 * "apply" with row errors → 422 {error, erreurs} and nothing is written (all or nothing, one transaction).
 * Row errors give the line and the code, never the price.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/Medicaments.php');

if (requestMethod() !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);
requirePermission('medicaments');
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
$name = mb_substr(basename((string)($file['name'] ?? 'medicaments.xlsx')), 0, 120);

try {
    $rows = Spreadsheet::read((string)$file['tmp_name'], $name, ['maxBytes' => $maxBytes]);
    $parsed = Medicaments::fromRows($rows);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 422);
}

$plan = Medicaments::plan($pdo, $oid, $parsed['records'], $deactivateMissing, $parsed['columns']);
$errors = array_merge($parsed['errors'], $plan['errors']);
usort($errors, fn($a, $b) => (int)preg_replace('/^Ligne (\d+).*$/s', '$1', $a) <=> (int)preg_replace('/^Ligne (\d+).*$/s', '$1', $b));

$apercu = [];
foreach ($plan['create'] as $r) {
    $apercu[] = ['ligne' => $r['line'], 'code' => $r['code'], 'nom' => Medicaments::libelle($r), 'action' => 'ajout', 'changements' => [], 'code_genere' => !empty($r['code_genere'])];
}
foreach ($plan['update'] as $r) {
    $apercu[] = ['ligne' => $r['line'], 'code' => $r['code'], 'nom' => Medicaments::libelle($r), 'action' => 'modification', 'changements' => $r['changes'], 'code_genere' => false];
}
usort($apercu, fn($a, $b) => $a['ligne'] <=> $b['ligne']);
foreach ($plan['deactivate'] as $r) {
    $apercu[] = ['ligne' => null, 'code' => $r['code'], 'nom' => $r['nom'], 'action' => 'desactivation', 'changements' => [], 'code_genere' => false];
}

$summary = [
    'ok' => true,
    'mode' => $mode,
    'fichier' => $name,
    'lignes' => count($parsed['records']) + count($parsed['errors']),
    'nouveaux' => count($plan['create']),
    'modifies' => count($plan['update']),
    'inchanges' => $plan['unchanged'],
    'ignores' => $parsed['skipped'], // total lines of the price list
    'desactives' => count($plan['deactivate']),
    'codes_generes' => count(array_filter($plan['create'], fn($r) => !empty($r['code_genere']))),
    'erreurs' => Medicaments::capErrors($errors),
    'nb_erreurs' => count($errors),
    'colonnes' => $parsed['columns'],
    'apercu' => array_slice($apercu, 0, 50),
];

if ($mode === 'preview') jsonResponse($summary);

if ($errors) {
    jsonResponse(['error' => 'Le fichier contient ' . count($errors) . ' erreur(s) : rien n\'a été importé. Corrigez le fichier puis recommencez.',
        'erreurs' => $summary['erreurs']], 422);
}
if (!$parsed['records']) jsonResponse(['error' => 'Aucun médicament dans le fichier.'], 422);

try {
    $done = Medicaments::apply($pdo, $oid, $plan);
} catch (PDOException $e) {
    error_log('api/medicaments/import: ' . $e->getMessage());
    jsonResponse(['error' => $e->getCode() === '23000'
        ? 'Un code du fichier a été ajouté entre-temps par un autre utilisateur : relancez l\'import.'
        : "Erreur lors de l'import : rien n'a été importé."], $e->getCode() === '23000' ? 409 : 500);
}
jsonResponse(array_merge($summary, $done, ['message' => $done['nouveaux'] . ' médicament(s) ajouté(s), ' . $done['modifies'] . ' modifié(s)'
    . ($done['desactives'] ? ', ' . $done['desactives'] . ' désactivé(s)' : '')]));
