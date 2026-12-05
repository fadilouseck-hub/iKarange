<?php

/**
 * POST /api/pec/{id}
 * Update an existing prise en charge.
 * acte_id (optional): act of the nomenclature (0 = none). Not sent: the act is kept, unless the type of care changes
 * (then it no longer applies and is removed). The act already on the prise en charge stays accepted even when it was
 * deactivated since. An amount or act change above the act's tariff follows TiersPayant::tariffPolicy().
 */

require_once basePath('src/core/TiersPayant.php');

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
$stmt = db()->prepare('SELECT * FROM prises_en_charge WHERE id = ? AND org_id = ?');
$stmt->execute([$id, $oid]);
$existing = $stmt->fetch();

if (!$existing) {
    jsonResponse(['error' => 'Prise en charge introuvable'], 404);
}

$input = jsonInput();

$adherent_id     = (int)($input['adherent_id'] ?? $existing['adherent_id']);
$prestataire_id  = (int)($input['prestataire_id'] ?? $existing['prestataire_id']);
$type_acte       = trim($input['type_acte'] ?? $existing['type_acte']);
$sous_type_acte  = trim($input['sous_type_acte'] ?? ($existing['sous_type_acte'] ?? ''));
$date_soins      = trim($input['date_soins'] ?? ($existing['date_soins'] ?? ''));
$montant_total   = (int)($input['montant_total'] ?? $existing['montant_total']);
$taux_couverture = (float)($input['taux_couverture'] ?? $existing['taux_couverture']);
$motif           = trim($input['motif'] ?? ($existing['motif'] ?? ''));
$statut          = trim($input['statut'] ?? $existing['statut']);
$observations    = trim($input['observations'] ?? ($existing['observations'] ?? ''));

// Sub-types exist only for maternité: any other is dropped, so the barème line and the ceiling's consumption key
// always belong to the type of care.
$sous_type_acte = TiersPayant::normaliseSousType($type_acte, $sous_type_acte);

if (!isset(TiersPayant::TYPES_ACTE[$type_acte])) jsonResponse(['error' => "Type d'acte invalide"], 422);
if ($date_soins !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date_soins, $dm) || !checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]))) {
    jsonResponse(['error' => 'Date des soins invalide (format AAAA-MM-JJ attendu)'], 422);
}

// A changed member or provider must belong to the organization too.
if ($adherent_id !== (int)$existing['adherent_id']) {
    $stmt = db()->prepare('SELECT id FROM adherents WHERE id = ? AND org_id = ?');
    $stmt->execute([$adherent_id, $oid]);
    if (!$stmt->fetch()) jsonResponse(['error' => 'Adhérent introuvable'], 404);
}
if ($prestataire_id !== (int)$existing['prestataire_id']) {
    $stmt = db()->prepare('SELECT id FROM prestataires WHERE id = ? AND org_id = ?');
    $stmt->execute([$prestataire_id, $oid]);
    if (!$stmt->fetch()) jsonResponse(['error' => 'Prestataire introuvable'], 404);
}

// Act of the nomenclature.
$existingActe = (int)($existing['acte_id'] ?? 0);
if (array_key_exists('acte_id', $input)) {
    $acte_id = (int)$input['acte_id'];
} else {
    $acte_id = $type_acte === $existing['type_acte'] ? $existingActe : 0;
}
if ($acte_id > 0 && $acte_id === $existingActe && $type_acte === $existing['type_acte']) {
    // Same act: the stored snapshot is kept as it is (the act may have been renamed or deactivated since); its current
    // tariff is only used for the tariff check.
    $acte = ['id' => $existingActe, 'code' => $existing['acte_code'], 'libelle' => $existing['acte_libelle'], 'montant' => 0];
    $stmt = db()->prepare('SELECT montant FROM actes_medicaux WHERE id = ? AND org_id = ?');
    $stmt->execute([$existingActe, $oid]);
    $acte['montant'] = (int)($stmt->fetchColumn() ?: 0);
} else {
    try {
        $acte = TiersPayant::acteForPec(db(), $oid, $acte_id, $type_acte, $sous_type_acte, $existingActe);
    } catch (InvalidArgumentException $e) {
        jsonResponse(['error' => $e->getMessage()], 422);
    }
}
if ($acte_id !== $existingActe || $montant_total !== (int)$existing['montant_total']) {
    $tariff = TiersPayant::tariffCheck($acte, $montant_total, TiersPayant::tariffPolicy(db(), $oid));
    if ($tariff['error'] !== null) jsonResponse(['error' => $tariff['error']], 422);
    $montant_total = $tariff['montant'];
    $observations = TiersPayant::withFlag($observations, $tariff['flag']);
}

// Bareme lookup — override taux and enforce ceilings
$bareme = lookupBareme($adherent_id, $oid, $type_acte, $sous_type_acte);
if ($bareme) {
    $taux_couverture = (float)$bareme['taux_couverture'];
}

// Calculate parts
$part_ipm = (int)round($montant_total * $taux_couverture / 100);
$part_adherent = $montant_total - $part_ipm;

// Enforce act-specific ceiling
if ($bareme && $bareme['plafond_acte'] !== null) {
    $plafond_acte = (int)$bareme['plafond_acte'];
    $baremeKey = $sous_type_acte ?: $type_acte;

    if ($bareme['periode_plafond'] === 'par_evenement') {
        if ($part_ipm > $plafond_acte) {
            $part_ipm = $plafond_acte;
            $part_adherent = $montant_total - $part_ipm;
        }
    } else {
        // This prise en charge is left out: once approved, it must not count against its own ceiling.
        $consomme = calculerConsommationActe($adherent_id, $oid, $baremeKey, $bareme, $date_soins, $id);
        $disponible = max(0, $plafond_acte - $consomme);
        if ($part_ipm > $disponible) {
            $part_ipm = $disponible;
            $part_adherent = $montant_total - $part_ipm;
        }
    }
}

$stmt = db()->prepare('
    UPDATE prises_en_charge
    SET adherent_id = ?, prestataire_id = ?, type_acte = ?, sous_type_acte = ?, acte_id = ?, acte_code = ?, acte_libelle = ?,
        date_soins = ?, montant_total = ?, taux_couverture = ?, part_ipm = ?, part_adherent = ?,
        motif = ?, statut = ?, observations = ?
    WHERE id = ? AND org_id = ?
');
$stmt->execute([
    $adherent_id, $prestataire_id, $type_acte, $sous_type_acte ?: null, $acte['id'] ?? null, $acte['code'] ?? null, $acte['libelle'] ?? null,
    $date_soins ?: null,
    $montant_total, $taux_couverture, $part_ipm, $part_adherent,
    $motif, $statut, $observations,
    $id, $oid,
]);

jsonResponse(['ok' => true]);
