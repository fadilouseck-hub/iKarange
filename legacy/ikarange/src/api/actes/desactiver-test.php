<?php

/**
 * POST /api/actes/desactiver-test — deactivates the fictional test acts of the organization (code starting with
 * "TEST-", loaded from database/samples/actes-test.csv until the insurer's list arrives). Permission "nomenclature",
 * CSRF. Never deletes: prises en charge keep their snapshot. Answer: {ok, desactives, message}.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/ActesMedicaux.php');

if (requestMethod() !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);
requirePermission('nomenclature');
if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);

$n = ActesMedicaux::deactivateTestCodes(db(), orgId());
jsonResponse(['ok' => true, 'desactives' => $n,
    'message' => $n ? $n . ' acte(s) de test (' . ActesMedicaux::TEST_PREFIX . '…) désactivé(s)' : 'Aucun acte de test actif']);
