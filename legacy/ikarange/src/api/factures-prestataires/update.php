<?php

/**
 * POST /api/factures-prestataires/{id}
 * Update an existing facture prestataire. Status, paid amount and payment date are kept consistent
 * (src/core/Invoices.php): "Payée" sets the paid amount to the total (bug of 2026-11: it stayed at 0), a paid amount
 * equal to the total sets "Payée", a partial amount sets "Partiel"; the payment date is set when the invoice becomes
 * paid and cleared when it no longer is. Answers the values saved.
 * "Rejetée" (statut rejetee + motif_rejet, required): from En attente / Validée only, nothing paid, final; the reason is
 * shown to the provider ("Mes factures") and the invoice's prises en charge go back to "to invoice"
 * (Invoices::releasePecs(), count in pec_liberees) so the provider can submit a corrected invoice.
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
    $fields = Invoices::paymentFields($input, $existing, null, true);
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

$rejecting = $fields['statut'] === 'rejetee' && $existing['statut'] !== 'rejetee';
if ($fields['statut'] === 'rejetee' && $prestataire_id !== (int)$existing['prestataire_id']) {
    jsonResponse(['error' => "Le prestataire d'une facture rejetée ne peut pas être changé"], 422);
}

$pdo = db();
$pdo->beginTransaction();
try {
    $stmt = $pdo->prepare('
        UPDATE factures_prestataires
        SET prestataire_id = ?, montant_total = ?, montant_paye = ?, date_paiement = ?,
            date_facture = ?, date_echeance = ?, statut = ?, motif_rejet = ?, observations = ?
        WHERE id = ? AND org_id = ? AND statut = ?
    ');
    $stmt->execute([
        $prestataire_id, $fields['montant_total'], $fields['montant_paye'], $fields['date_paiement'],
        $fields['date_facture'], $fields['date_echeance'], $fields['statut'], $fields['motif_rejet'], $observations,
        $id, $oid, $existing['statut'],
    ]);
    if ($stmt->rowCount() === 0) {
        // Changed by someone else since it was read (e.g. rejected or paid meanwhile): nothing saved.
        $check = $pdo->prepare('SELECT statut FROM factures_prestataires WHERE id = ? AND org_id = ?');
        $check->execute([$id, $oid]);
        if ($check->fetchColumn() !== $existing['statut']) {
            $pdo->rollBack();
            jsonResponse(['error' => 'La facture a été modifiée entre-temps : rechargez la page.'], 409);
        }
    }
    $released = $rejecting ? Invoices::releasePecs($pdo, $existing) : 0;
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

jsonResponse([
    'ok'            => true,
    'statut'        => $fields['statut'],
    'montant_paye'  => $fields['montant_paye'],
    'date_paiement' => $fields['date_paiement'],
    'motif_rejet'   => $fields['motif_rejet'],
    'pec_liberees'  => $released,
]);
