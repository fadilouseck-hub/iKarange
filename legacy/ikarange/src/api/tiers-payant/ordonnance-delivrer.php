<?php

/**
 * POST /api/tiers-payant/ordonnances/{id}/delivrer
 * Pharmacy (agréée) only. Body: {lignes: [{ligne_id, quantite, prix_unitaire}]} (quantite 0 = not dispensed now;
 * prix_unitaire empty = the reference price, required for free-text lines). One transaction (Ordonnances::dispense()):
 * quantities checked against what is left under SELECT … FOR UPDATE, one prise en charge (type pharmacie, en_attente,
 * motif "Ordonnance ORD-…", shares computePecShares()), the dispensing rows, the ordonnance status.
 * → 201 {ok, pec: {id, numero, montant_total, taux, part_ipm, part_adherent}, ordonnance: {id, numero, statut, statut_label},
 *        signale, alertes, receipt_url}
 * Errors: 404 (not of the organization), 409 (cancelled / fully dispensed / expired / more than what is left / member
 * inactive), 422 (input).
 */

require_once basePath('src/core/Ordonnances.php');

if (requestMethod() !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);
$presta = requirePrestataireType(Ordonnances::DISPENSER_TYPES);
if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) jsonResponse(['error' => 'Ordonnance introuvable'], 404);

try {
    $done = Ordonnances::dispense(db(), $presta + ['org_id' => prestaOrgId()], $id, jsonInput());
} catch (OrdonnanceError $e) {
    jsonResponse(['error' => $e->getMessage()], $e->getCode() ?: 422);
} catch (PDOException $e) {
    error_log('api/tiers-payant/ordonnance-delivrer: ' . $e->getMessage());
    // Lock wait timeout / deadlock: another dispensing of the same ordonnance was being saved.
    $busy = in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true);
    jsonResponse(['error' => $busy ? "L'ordonnance est en cours de délivrance sur un autre poste : rechargez-la puis réessayez." : 'Erreur lors de la délivrance : rien n\'a été enregistré.'],
        $busy ? 409 : 500);
}

jsonResponse([
    'ok' => true,
    'pec' => $done['pec'],
    'ordonnance' => $done['ordonnance'],
    'signale' => $done['signale'],
    'alertes' => $done['alertes'],
    'receipt_url' => '/api/tiers-payant/pec-receipt/' . $done['pec']['id'],
    'message' => 'Délivrance enregistrée : prise en charge ' . $done['pec']['numero'] . ' créée',
], 201);
