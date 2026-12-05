<?php

/**
 * POST /api/factures-prestataires
 * Create a new facture prestataire. Status, paid amount and payment date are kept consistent (src/core/Invoices.php):
 * "Payée" sets the paid amount to the total, a paid amount equal to the total sets "Payée".
 */

require_once basePath('src/core/Invoices.php');

$user = requireAuth();

if (!verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}

$input = jsonInput();
$oid = orgId();

$prestataire_id = (int)($input['prestataire_id'] ?? 0);
$observations   = trim((string)($input['observations'] ?? ''));

// Validation
$errors = [];
if (!$prestataire_id) $errors[] = 'Le prestataire est requis';
try {
    $fields = Invoices::paymentFields($input);
    if ($fields['montant_total'] <= 0) $errors[] = 'Le montant total est requis';
} catch (InvalidArgumentException $e) {
    $errors[] = $e->getMessage();
}

if ($errors) {
    jsonResponse(['error' => implode(', ', $errors)], 422);
}

// Verify prestataire belongs to org
$stmt = db()->prepare('SELECT id FROM prestataires WHERE id = ? AND org_id = ?');
$stmt->execute([$prestataire_id, $oid]);
if (!$stmt->fetch()) {
    jsonResponse(['error' => 'Prestataire introuvable'], 404);
}

// Generate numero
$numero = generateNumero('FPRS');

$stmt = db()->prepare('
    INSERT INTO factures_prestataires
        (org_id, numero, prestataire_id, montant_total, montant_paye, date_paiement,
         date_facture, date_echeance, statut, observations)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
');
$stmt->execute([
    $oid, $numero, $prestataire_id, $fields['montant_total'], $fields['montant_paye'], $fields['date_paiement'],
    $fields['date_facture'], $fields['date_echeance'], $fields['statut'], $observations,
]);

jsonResponse([
    'ok'            => true,
    'id'            => (int)db()->lastInsertId(),
    'numero'        => $numero,
    'statut'        => $fields['statut'],
    'montant_paye'  => $fields['montant_paye'],
    'date_paiement' => $fields['date_paiement'],
], 201);
