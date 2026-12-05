<?php

/**
 * Validity of the ordonnances (permission "ordonnances"), per organization:
 *   GET  /api/ordonnances/reglages → {validiteJours, max, setting: null | {value, updatedAt, updatedBy}}
 *   POST /api/ordonnances/reglages {validiteJours: 1-730} → {ok, validiteJours}
 * Applies to the ordonnances issued from then on (the expiry date is fixed when an ordonnance is written).
 * Without a saved setting the environment default applies (ORDONNANCE_VALIDITE_JOURS, else 90 days).
 */

require_once basePath('src/core/Ordonnances.php');

$user = requirePermission('ordonnances');
$oid = orgId();
$pdo = db();

if (requestMethod() === 'POST') {
    if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
    try {
        PlatformSettings::set($pdo, $oid, 'ordonnance_validite_jours', jsonInput()['validiteJours'] ?? null, (int)$user['id'] ?: null);
    } catch (InvalidArgumentException) {
        jsonResponse(['error' => 'Durée de validité invalide (1 à ' . Ordonnances::VALIDITE_JOURS_MAX . ' jours)'], 422);
    }
    jsonResponse(['ok' => true, 'validiteJours' => Ordonnances::validiteJours($pdo, $oid)]);
}

jsonResponse([
    'validiteJours' => Ordonnances::validiteJours($pdo, $oid),
    'max'           => Ordonnances::VALIDITE_JOURS_MAX,
    'setting'       => PlatformSettings::info($pdo, $oid, 'ordonnance_validite_jours'),
]);
