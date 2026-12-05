<?php

/**
 * POST /api/factures-prestataires/{id}
 * Update an existing facture prestataire. Status, paid amount and payment date are kept consistent
 * (src/core/Invoices.php): "Payée" sets the paid amount to the total (bug of 2026-11: it stayed at 0), a paid amount
 * equal to the total sets "Payée", a partial amount sets "Partiel"; the payment date is set when the invoice becomes
 * paid and cleared when it no longer is. Answers the values saved.
 */

require_once basePath('src/core/Invoices.php');

$user = requireAuth();

if (!verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}

$id  = (int)($_GET['id'] ?? 0);
$oid = orgId();

if (!$id) {
    jsonResponse(['error' => 'ID requis'], 400);
}

// Verify record exists and belongs to org
$stmt = db()->prepare('SELECT * FROM factures_prestataires WHERE id = ? AND org_id = ?');
$stmt->execute([$id, $oid]);
$existing = $stmt->fetch();

if (!$existing) {
    jsonResponse(['error' => 'Facture introuvable'], 404);
}

$input = jsonInput();

$prestataire_id = (int)($input['prestataire_id'] ?? $existing['prestataire_id']);
$observations   = trim((string)($input['observations'] ?? ($existing['observations'] ?? '')));

try {
    $fields = Invoices::paymentFields($input, $existing);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 422);
}

if (!$prestataire_id) {
    jsonResponse(['error' => 'Le prestataire est requis'], 422);
}
if ($prestataire_id !== (int)$existing['prestataire_id']) {
    $stmt = db()->prepare('SELECT id FROM prestataires WHERE id = ? AND org_id = ?');
    $stmt->execute([$prestataire_id, $oid]);
    if (!$stmt->fetch()) {
        jsonResponse(['error' => 'Prestataire introuvable'], 404);
    }
}

$stmt = db()->prepare('
    UPDATE factures_prestataires
    SET prestataire_id = ?, montant_total = ?, montant_paye = ?, date_paiement = ?,
        date_facture = ?, date_echeance = ?, statut = ?, observations = ?
    WHERE id = ? AND org_id = ?
');
$stmt->execute([
    $prestataire_id, $fields['montant_total'], $fields['montant_paye'], $fields['date_paiement'],
    $fields['date_facture'], $fields['date_echeance'], $fields['statut'], $observations,
    $id, $oid,
]);

jsonResponse([
    'ok'            => true,
    'statut'        => $fields['statut'],
    'montant_paye'  => $fields['montant_paye'],
    'date_paiement' => $fields['date_paiement'],
]);
