<?php

/**
 * Teleconsultations of the Tiers payant portal (src/core/Teleconsultations.php): clinics and hospitals only
 * (Teleconsultations::PROVIDER_TYPES), scoped by the provider's organization and provider.
 *
 *   GET  /api/tiers-payant/teleconsultations[?adherent_id=]
 *        → {data: [{id, numero, date_rdv, duree_minutes, statut, statut_affiche, statut_label, badge, phase, ouverture, fermeture,
 *           medecin_nom, motif, lien_externe, lien_patient ('/visio/<token>' while it can still be joined), compte_rendu,
 *           started_at, ended_at, date_soins, adherent: {id, nom, prenom, matricule, entreprise_nom, categorie, statut},
 *           pec: {id, numero, statut}|null, ordonnances: [{id, numero}], peut: {demarrer, terminer, annuler, absent,
 *           compte_rendu, prise_en_charge}}], total}   (300 most recent appointments)
 *   POST /api/tiers-payant/teleconsultations  (agréé)  {adherent_id, date_rdv 'Y-m-d H:i', duree_minutes, motif, medecin_nom,
 *        lien_externe} → 201 {ok, id, numero, teleconsultation: <row as above>}
 *   POST /api/tiers-payant/teleconsultations/{id}  {action: demarrer (agréé) | terminer | annuler | absent | compte_rendu
 *        | prise_en_charge (agréé), compte_rendu, acte_id, montant_total, motif} → {ok, teleconsultation, [pec, receipt_url, signale]}
 * Writes need the CSRF token.
 */

require_once basePath('src/core/Teleconsultations.php');

$method = requestMethod();
$pdo = db();
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

/** Rows of the provider's teleconsultations, as the portal shows them. */
$rowsFor = function (array $presta, array $where = [], array $params = []) use ($pdo): array {
    $now = time();
    $agree = ($presta['prestataire_statut'] ?? 'agree') === 'agree';
    $stmt = $pdo->prepare('SELECT t.*, a.nom, a.prenom, a.matricule, a.categorie, a.statut AS adherent_statut, e.raison_sociale AS entreprise_nom,
            pec.numero AS pec_numero, pec.statut AS pec_statut
        FROM teleconsultations t
        JOIN adherents a ON a.id = t.adherent_id AND a.org_id = t.org_id
        LEFT JOIN entreprises e ON e.id = a.entreprise_id AND e.org_id = a.org_id
        LEFT JOIN prises_en_charge pec ON pec.id = t.pec_id AND pec.org_id = t.org_id
        WHERE ' . implode(' AND ', array_merge(['t.org_id = ?', 't.prestataire_id = ?'], $where)) . '
        ORDER BY t.date_rdv DESC, t.id DESC LIMIT 300');
    $stmt->execute(array_merge([(int)$presta['org_id'], (int)$presta['prestataire_id']], $params));
    $rows = $stmt->fetchAll();
    $ordonnances = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $stmt = $pdo->prepare('SELECT id, numero, teleconsultation_id FROM ordonnances WHERE org_id = ? AND prestataire_id = ? AND teleconsultation_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
        $stmt->execute([(int)$presta['org_id'], (int)$presta['prestataire_id'], ...$ids]);
        foreach ($stmt->fetchAll() as $o) $ordonnances[(int)$o['teleconsultation_id']][] = ['id' => (int)$o['id'], 'numero' => $o['numero']];
    }
    return array_map(function (array $t) use ($now, $agree, $ordonnances) {
        $phase = Teleconsultations::phase($t, $now);
        return Teleconsultations::apiFields($t, $now) + [
            'motif' => $t['motif'],
            'lien_externe' => $t['lien_externe'],
            // The member's link, only while it can still be joined (never once it is closed).
            'lien_patient' => $phase !== 'ferme' ? '/visio/' . $t['join_token'] : null,
            'compte_rendu' => $t['compte_rendu'],
            'date_soins' => Teleconsultations::dateSoins($t),
            'adherent' => ['id' => (int)$t['adherent_id'], 'nom' => $t['nom'], 'prenom' => $t['prenom'], 'matricule' => $t['matricule'],
                'entreprise_nom' => $t['entreprise_nom'], 'categorie' => $t['categorie'], 'statut' => $t['adherent_statut']],
            'pec' => $t['pec_id'] && $t['pec_numero'] !== null ? ['id' => (int)$t['pec_id'], 'numero' => $t['pec_numero'], 'statut' => $t['pec_statut']] : null,
            'ordonnances' => $ordonnances[(int)$t['id']] ?? [],
            'peut' => Teleconsultations::peut($t, $agree, $now),
        ];
    }, $rows);
};
$rowById = function (array $presta, int $id) use ($rowsFor): ?array {
    return $rowsFor($presta, ['t.id = ?'], [$id])[0] ?? null;
};
$respondError = function (Throwable $e, string $what): never {
    if ($e instanceof TeleconsultationError) jsonResponse(['error' => $e->getMessage()], $e->getCode() ?: 422);
    error_log("api/tiers-payant/teleconsultations $what: " . $e->getMessage());
    jsonResponse(['error' => "Erreur lors de l'enregistrement de la téléconsultation"], 500);
};

if ($method === 'GET') {
    $presta = requirePrestataireType(Teleconsultations::PROVIDER_TYPES, false);
    Teleconsultations::purgeExpired($pdo, (int)$presta['org_id'], (int)$presta['prestataire_id']);
    $where = [];
    $params = [];
    $adherentId = is_string($_GET['adherent_id'] ?? null) ? (int)$_GET['adherent_id'] : 0;
    if ($adherentId > 0) {
        $where[] = 't.adherent_id = ?';
        $params[] = $adherentId;
    }
    $data = $rowsFor($presta, $where, $params);
    jsonResponse(['data' => $data, 'total' => count($data)]);
}

if ($method !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);

// ── Actions: POST /api/tiers-payant/teleconsultations/{id} ──
if (preg_match('#^/api/tiers-payant/teleconsultations/(\d+)$#', $path, $m)) {
    $input = jsonInput();
    $action = is_string($input['action'] ?? null) ? $input['action'] : '';
    // Starting a call and billing need an agréé provider; ending, cancelling, absent and the report do not.
    $presta = requirePrestataireType(Teleconsultations::PROVIDER_TYPES, in_array($action, ['demarrer', 'prise_en_charge'], true));
    if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
    $id = (int)$m[1];
    try {
        if ($action === 'prise_en_charge') {
            $done = Teleconsultations::createPec($pdo, $presta, $id, $input);
            jsonResponse([
                'ok' => true, 'pec' => $done['pec'], 'signale' => $done['signale'], 'alertes' => $done['alertes'],
                'receipt_url' => '/api/tiers-payant/pec-receipt/' . $done['pec']['id'],
                'teleconsultation' => $rowById($presta, $id),
                'message' => 'Prise en charge ' . $done['pec']['numero'] . ' créée',
            ], 201);
        }
        Teleconsultations::action($pdo, $presta, $id, $action, $input);
    } catch (Throwable $e) {
        $respondError($e, $action);
    }
    $messages = ['demarrer' => 'Téléconsultation démarrée', 'terminer' => 'Téléconsultation terminée', 'annuler' => 'Téléconsultation annulée',
        'absent' => 'Patient déclaré absent', 'compte_rendu' => 'Compte rendu enregistré'];
    jsonResponse(['ok' => true, 'teleconsultation' => $rowById($presta, $id), 'message' => $messages[$action] ?? 'Enregistré']);
}
if ($path !== '/api/tiers-payant/teleconsultations') jsonResponse(['error' => 'Non trouvé'], 404);

// ── Schedule ──
$presta = requirePrestataireType(Teleconsultations::PROVIDER_TYPES);
if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
try {
    $t = Teleconsultations::create($pdo, $presta, jsonInput());
} catch (Throwable $e) {
    $respondError($e, 'create');
}
jsonResponse([
    'ok' => true,
    'id' => (int)$t['id'],
    'numero' => $t['numero'],
    'teleconsultation' => $rowById($presta, (int)$t['id']),
    'message' => 'Téléconsultation ' . $t['numero'] . ' planifiée le ' . Teleconsultations::frDateTime((string)$t['date_rdv']),
], 201);
