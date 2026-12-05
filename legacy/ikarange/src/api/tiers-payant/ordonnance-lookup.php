<?php

/**
 * GET /api/tiers-payant/ordonnances/lookup?numero=ORD-XXXXXX
 * Pharmacy (agréée) only: the ordonnance of its organization with this numero (case, spaces and dashes ignored, "ORD"
 * optional) when it can still be dispensed → member, prescriber, lines with what is left and the reference unit price
 * (Ordonnances::pharmacyView()). Not found or of another organization → 404 (same answer); cancelled, fully dispensed or
 * expired → 409 with the reason and no detail; member no longer active → 409. Too many failed lookups in the session →
 * 429 (numeros cannot be guessed by trying).
 */

require_once basePath('src/core/Ordonnances.php');

requirePrestataireType(Ordonnances::DISPENSER_TYPES);
$oid = prestaOrgId();
$pdo = db();

if (Ordonnances::lookupThrottled()) {
    jsonResponse(['error' => 'Trop de numéros introuvables à la suite : réessayez dans quelques minutes.'], 429);
}

$raw = is_string($_GET['numero'] ?? null) ? trim($_GET['numero']) : '';
if ($raw === '') jsonResponse(['error' => "Saisissez le numéro de l'ordonnance (ORD-…)"], 422);
$numero = Ordonnances::normaliseNumero($raw);
$o = $numero !== null ? Ordonnances::findByNumero($pdo, $oid, $numero) : null;
if (!$o) {
    Ordonnances::lookupFailed();
    jsonResponse(['error' => $numero === null
        ? 'Numéro invalide : une ordonnance porte un numéro de la forme ORD-XXXXXX (6 caractères).'
        : "Ordonnance $numero introuvable : vérifiez le numéro."], 404);
}

if ($why = Ordonnances::nonDispensable($o)) {
    $shown = Ordonnances::statutAffiche($o);
    jsonResponse(['error' => $why[0], 'numero' => $o['numero'], 'statut' => $shown, 'statut_label' => Ordonnances::statutLabel($shown)], $why[1]);
}

$view = Ordonnances::pharmacyView($pdo, $o);
if (($view['adherent']['statut'] ?? '') !== 'actif') {
    jsonResponse(['error' => "L'adhérent de l'ordonnance {$o['numero']} n'est plus actif : délivrance impossible.", 'numero' => $o['numero']], 409);
}
jsonResponse($view);
