<?php

/**
 * Rule for an amount above the tariff of the chosen act (permission "nomenclature"), per organization:
 *   GET  /api/actes/politique → {policy, labels: {signaler, plafonner, refuser}, setting: null | {value, updatedAt, updatedBy}}
 *   POST /api/actes/politique {policy: signaler|plafonner|refuser} → {ok, policy}
 * Without a saved setting the environment default applies (TP_DEPASSEMENT_TARIF, else "signaler").
 * Used by every prise en charge form (back office, provider portal, teleconsultation).
 */

require_once basePath('src/core/TiersPayant.php');

$user = requirePermission('nomenclature');
$oid = orgId();
$pdo = db();

if (requestMethod() === 'POST') {
    if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
    $policy = trim((string)(jsonInput()['policy'] ?? ''));
    try {
        PlatformSettings::set($pdo, $oid, 'tp_depassement_tarif', $policy, (int)$user['id'] ?: null);
    } catch (InvalidArgumentException) {
        jsonResponse(['error' => 'Règle de dépassement invalide'], 422);
    }
    jsonResponse(['ok' => true, 'policy' => TiersPayant::tariffPolicy($pdo, $oid)]);
}

jsonResponse([
    'policy'  => TiersPayant::tariffPolicy($pdo, $oid),
    'labels'  => TiersPayant::TARIF_POLICY_LABELS,
    'setting' => PlatformSettings::info($pdo, $oid, 'tp_depassement_tarif'),
]);
