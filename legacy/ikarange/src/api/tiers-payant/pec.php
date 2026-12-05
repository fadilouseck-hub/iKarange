<?php

/**
 * POST /api/tiers-payant/pec
 * Create a prise en charge from the prestataire portal (statut en_attente: staff approve it in the back-office).
 *
 * Body: {adherent_id, type_acte, sous_type_acte (maternité of online contracts), acte_id (nomenclature act, 0/empty =
 * "Autre (hors nomenclature)"), date_soins (Y-m-d, not in the future), montant_total, motif}.
 * Shares: computePecShares() (src/core/TiersPayant.php) — the same computation as the form preview
 * (GET /api/tiers-payant/lookup). The chosen act is stored as a snapshot (acte_id, acte_code, acte_libelle); an amount
 * above its tariff follows TiersPayant::tariffPolicy() (default: accepted, flagged in the observations for staff).
 * Only an active portal account of an agréé provider may create one.
 */

require_once basePath('src/core/TiersPayant.php');

$presta = requirePrestataireActif();
$oid    = prestaOrgId();

if (!verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}

$input = jsonInput();

$adherent_id     = (int)($input['adherent_id'] ?? 0);
$type_acte       = trim((string)($input['type_acte'] ?? 'consultation'));
$sous_type_acte  = trim((string)($input['sous_type_acte'] ?? ''));
$date_soins      = trim((string)($input['date_soins'] ?? ''));
$montant_total   = (int)($input['montant_total'] ?? 0);
$motif           = trim((string)($input['motif'] ?? ''));
$acte_id         = (int)($input['acte_id'] ?? 0);

// Sub-types exist only for maternité: any other is dropped, so the barème line and the ceiling's consumption key
// always belong to the type of care.
$sous_type_acte = TiersPayant::normaliseSousType($type_acte, $sous_type_acte);

// Validation
$errors = [];
if (!$adherent_id)   $errors[] = "L'adhérent est requis";
if (!$date_soins)    $errors[] = 'La date des soins est requise';
elseif ($dateError = TiersPayant::dateSoinsError($date_soins)) $errors[] = $dateError;
if ($montant_total <= 0) $errors[] = 'Le montant doit être supérieur à 0';

if ($errors) {
    jsonResponse(['error' => implode(', ', $errors)], 422);
}

if (!isset(TiersPayant::TYPES_ACTE[$type_acte])) {
    jsonResponse(['error' => 'Type d\'acte invalide'], 422);
}

// Verify adherent belongs to org and is active
$stmt = db()->prepare('SELECT id, plafond_annuel FROM adherents WHERE id = ? AND org_id = ? AND statut = \'actif\'');
$stmt->execute([$adherent_id, $oid]);
$adherent = $stmt->fetch();
if (!$adherent) {
    jsonResponse(['error' => 'Adhérent introuvable ou inactif'], 404);
}

// Act of the nomenclature (optional): same organization, active, of this type of care.
try {
    $acte = TiersPayant::acteForPec(db(), $oid, $acte_id, $type_acte, $sous_type_acte);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 422);
}
$tariff = TiersPayant::tariffCheck($acte, $montant_total, TiersPayant::tariffPolicy(db(), $oid));
if ($tariff['error'] !== null) {
    jsonResponse(['error' => $tariff['error']], 422);
}
$montant_total = $tariff['montant'];

$shares = computePecShares(db(), $adherent_id, $oid, $type_acte, $sous_type_acte, $date_soins, $montant_total,
    ['description' => trim($motif . ' ' . ($acte['libelle'] ?? ''))]);

// Observations for staff: waiting period of an online contract, amount above the act's tariff.
$observations = 'Cree via portail prestataire par ' . ($presta['nom_complet'] ?? $presta['login']);
if ($shares['delai_attente'] !== null) $observations = TiersPayant::FLAG_DELAI . ' ' . $shares['delai_attente'] . "\n" . $observations;
$observations = TiersPayant::withFlag($observations, $tariff['flag']);

// Generate numero
$numero = generateNumero('PEC');

$stmt = db()->prepare('
    INSERT INTO prises_en_charge
        (org_id, numero, adherent_id, prestataire_id, type_acte, sous_type_acte, acte_id, acte_code, acte_libelle, date_soins,
         montant_total, taux_couverture, part_ipm, part_adherent, motif, statut, observations)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'en_attente\', ?)
');
$stmt->execute([
    $oid, $numero, $adherent_id, $presta['prestataire_id'],
    $type_acte, $sous_type_acte ?: null, $acte['id'] ?? null, $acte['code'] ?? null, $acte['libelle'] ?? null,
    $date_soins, $montant_total, $shares['taux'],
    $shares['part_ipm'], $shares['part_adherent'], $motif,
    $observations
]);

jsonResponse([
    'ok'            => true,
    'id'            => (int)db()->lastInsertId(),
    'numero'        => $numero,
    'taux'          => $shares['taux'],
    'montant_total' => $montant_total,
    'part_ipm'      => $shares['part_ipm'],
    'part_adherent' => $shares['part_adherent'],
    'signale'       => $tariff['flag'] !== null || $shares['delai_attente'] !== null,
    'message'       => 'Prise en charge créée avec succès'
], 201);
