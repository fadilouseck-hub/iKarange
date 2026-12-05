<?php

/**
 * POST /api/factures-entreprises
 * Create a new facture entreprise. Status, paid amount and payment date are kept consistent (src/core/Invoices.php):
 * "Payée" sets the paid amount to the total, a paid amount equal to the total sets "Payée".
 */

require_once basePath('src/core/Invoices.php');

$user = requireAuth();

if (!verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}

$input = jsonInput();
$oid = orgId();

$entreprise_id = (int)($input['entreprise_id'] ?? 0);
$observations  = trim((string)($input['observations'] ?? ''));

// Validation
$errors = [];
if (!$entreprise_id) $errors[] = term('entreprise_requise');
try {
    $fields = Invoices::paymentFields($input);
    if ($fields['montant_total'] <= 0) $errors[] = 'Le montant total est requis';
} catch (InvalidArgumentException $e) {
    $errors[] = $e->getMessage();
}

if ($errors) {
    jsonResponse(['error' => implode(', ', $errors)], 422);
}

// Verify entreprise belongs to org
$stmt = db()->prepare('SELECT id FROM entreprises WHERE id = ? AND org_id = ?');
$stmt->execute([$entreprise_id, $oid]);
if (!$stmt->fetch()) {
    jsonResponse(['error' => term('entreprise_introuvable')], 404);
}

// Generate numero
$numero = generateNumero('FENT');

$stmt = db()->prepare('
    INSERT INTO factures_entreprises
        (org_id, numero, entreprise_id, montant_total, montant_paye, date_paiement,
         date_facture, date_echeance, statut, observations)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
');
$stmt->execute([
    $oid, $numero, $entreprise_id, $fields['montant_total'], $fields['montant_paye'], $fields['date_paiement'],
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
