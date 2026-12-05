<?php

/**
 * Ordonnances of the Tiers payant portal (src/core/Ordonnances.php). Scoped by the provider's organization and provider.
 *
 *   GET  /api/tiers-payant/ordonnances[?adherent_id=]
 *        prescriber (clinique, hôpital, dentiste): the ordonnances it wrote (200 most recent) →
 *          {vue: 'prescripteur', data: [{id, numero, date_prescription, date_expiration, statut, statut_affiche, statut_label,
 *           badge, prescripteur_nom, observations, adherent: {id, nom, prenom, matricule}, lignes: [{id, libelle, posologie,
 *           quantite_prescrite, quantite_delivree, reste}], annulable}]}
 *        pharmacy: its dispensings (one row per prise en charge created, 100 most recent) →
 *          {vue: 'pharmacie', data: [{pec_id, pec_numero, pec_statut, date, montant_total, part_ipm, part_adherent,
 *           ordonnance: {id, numero, statut_label, badge}, adherent: {nom, prenom, matricule}, lignes: [{libelle, quantite, prix_unitaire}]}]}
 *   POST /api/tiers-payant/ordonnances  (prescriber, agréé)  {adherent_id, lignes: [{medicament_id | libelle, posologie,
 *        quantite}], prescripteur_nom, observations, teleconsultation_id} → 201 {ok, id, numero, date_expiration, print_url}
 *   POST /api/tiers-payant/ordonnances/{id}/annuler  (the prescriber; nothing dispensed yet) {motif} → {ok, statut}
 * Writes need the CSRF token.
 */

require_once basePath('src/core/Ordonnances.php');

$method = requestMethod();
$pdo = db();
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

$respondError = function (Throwable $e, string $what): never {
    if ($e instanceof OrdonnanceError) jsonResponse(['error' => $e->getMessage()], $e->getCode() ?: 422);
    error_log("api/tiers-payant/ordonnances $what: " . $e->getMessage());
    jsonResponse(['error' => "Erreur lors de l'enregistrement de l'ordonnance"], 500);
};

if ($method === 'GET') {
    $presta = requirePrestataireType(array_merge(Ordonnances::PRESCRIBER_TYPES, Ordonnances::DISPENSER_TYPES), false);
    $oid = prestaOrgId();
    $pid = (int)$presta['prestataire_id'];
    $today = date('Y-m-d');

    if (Ordonnances::canDispense($presta['prestataire_type'] ?? '')) {
        // The pharmacy's dispensings: one row per prise en charge it created from an ordonnance.
        $stmt = $pdo->prepare('SELECT d.pec_id, MIN(d.created_at) AS date, pec.numero AS pec_numero, pec.statut AS pec_statut, pec.montant_total,
                pec.part_ipm, pec.part_adherent, o.id AS ordonnance_id, o.numero, o.statut, o.date_prescription, o.date_expiration, o.prescripteur_nom,
                a.nom, a.prenom, a.matricule
            FROM ordonnance_delivrances d
            JOIN ordonnances o ON o.id = d.ordonnance_id AND o.org_id = ?
            JOIN prises_en_charge pec ON pec.id = d.pec_id AND pec.org_id = o.org_id
            JOIN adherents a ON a.id = o.adherent_id AND a.org_id = o.org_id
            WHERE d.pharmacie_id = ?
            GROUP BY d.pec_id, pec.numero, pec.statut, pec.montant_total, pec.part_ipm, pec.part_adherent, o.id, o.numero, o.statut,
                     o.date_prescription, o.date_expiration, o.prescripteur_nom, a.nom, a.prenom, a.matricule
            ORDER BY d.pec_id DESC LIMIT 100');
        $stmt->execute([$oid, $pid]);
        $rows = $stmt->fetchAll();
        $lines = [];
        if ($rows) {
            $ids = array_map(fn($r) => (int)$r['pec_id'], $rows);
            $stmt = $pdo->prepare('SELECT d.pec_id, l.libelle, d.quantite, d.prix_unitaire FROM ordonnance_delivrances d JOIN ordonnance_lignes l ON l.id = d.ligne_id
                WHERE d.pharmacie_id = ? AND d.pec_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY d.id');
            $stmt->execute([$pid, ...$ids]);
            foreach ($stmt->fetchAll() as $l) {
                $lines[(int)$l['pec_id']][] = ['libelle' => $l['libelle'], 'quantite' => (int)$l['quantite'], 'prix_unitaire' => (int)$l['prix_unitaire']];
            }
        }
        $data = array_map(function ($r) use ($lines, $today) {
            $o = ['id' => $r['ordonnance_id'], 'numero' => $r['numero'], 'statut' => $r['statut'], 'date_prescription' => $r['date_prescription'],
                'date_expiration' => $r['date_expiration'], 'prescripteur_nom' => $r['prescripteur_nom']];
            $f = Ordonnances::apiFields($o, $today);
            return [
                'pec_id' => (int)$r['pec_id'], 'pec_numero' => $r['pec_numero'], 'pec_statut' => $r['pec_statut'], 'date' => $r['date'],
                'montant_total' => (int)$r['montant_total'], 'part_ipm' => (int)$r['part_ipm'], 'part_adherent' => (int)$r['part_adherent'],
                'ordonnance' => ['id' => $f['id'], 'numero' => $f['numero'], 'statut_label' => $f['statut_label'], 'badge' => $f['badge']],
                'adherent' => ['nom' => $r['nom'], 'prenom' => $r['prenom'], 'matricule' => $r['matricule']],
                'lignes' => $lines[(int)$r['pec_id']] ?? [],
            ];
        }, $rows);
        jsonResponse(['vue' => 'pharmacie', 'data' => $data, 'total' => count($data)]);
    }

    // Prescriber: the ordonnances it wrote.
    $where = ['o.org_id = ?', 'o.prestataire_id = ?'];
    $params = [$oid, $pid];
    $adherentId = (int)($_GET['adherent_id'] ?? 0);
    if ($adherentId > 0) {
        $where[] = 'o.adherent_id = ?';
        $params[] = $adherentId;
    }
    $stmt = $pdo->prepare('SELECT o.*, a.nom, a.prenom, a.matricule FROM ordonnances o
        JOIN adherents a ON a.id = o.adherent_id AND a.org_id = o.org_id
        WHERE ' . implode(' AND ', $where) . ' ORDER BY o.id DESC LIMIT 200');
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $lines = Ordonnances::lignesFor($pdo, array_map(fn($r) => (int)$r['id'], $rows));
    $data = array_map(function ($o) use ($lines, $today) {
        $l = array_map(fn($x) => array_diff_key($x, ['prix_unitaire' => 1, 'medicament_id' => 1]), $lines[(int)$o['id']] ?? []);
        $delivered = array_sum(array_column($l, 'quantite_delivree'));
        return Ordonnances::apiFields($o, $today) + [
            'observations' => $o['observations'],
            'adherent' => ['id' => (int)$o['adherent_id'], 'nom' => $o['nom'], 'prenom' => $o['prenom'], 'matricule' => $o['matricule']],
            'lignes' => $l,
            'annulable' => $o['statut'] === 'emise' && $delivered === 0,
        ];
    }, $rows);
    jsonResponse(['vue' => 'prescripteur', 'data' => $data, 'total' => count($data)]);
}

if ($method !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);

// ── Cancel: POST /api/tiers-payant/ordonnances/{id}/annuler ──
if (preg_match('#^/api/tiers-payant/ordonnances/(\d+)/annuler$#', $path, $m)) {
    $presta = requirePrestataireType(Ordonnances::PRESCRIBER_TYPES, false);
    if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
    $input = jsonInput();
    $motif = mb_substr(Medicaments::clean($input['motif'] ?? ''), 0, 255);
    try {
        $done = Ordonnances::cancel($pdo, prestaOrgId(), (int)$presta['prestataire_id'], (int)$m[1], (string)($presta['nom_complet'] ?? $presta['login'] ?? ''), $motif);
    } catch (Throwable $e) {
        $respondError($e, 'cancel');
    }
    jsonResponse(['ok' => true, 'id' => $done['id'], 'numero' => $done['numero'], 'statut' => 'annulee', 'statut_label' => Ordonnances::statutLabel('annulee'),
        'message' => 'Ordonnance ' . $done['numero'] . ' annulée']);
}
if ($path !== '/api/tiers-payant/ordonnances') jsonResponse(['error' => 'Non trouvé'], 404);

// ── Create ──
$presta = requirePrestataireType(Ordonnances::PRESCRIBER_TYPES);
if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
try {
    $created = Ordonnances::create($pdo, $presta, jsonInput());
} catch (Throwable $e) {
    $respondError($e, 'create');
}
jsonResponse([
    'ok' => true,
    'id' => $created['id'],
    'numero' => $created['numero'],
    'date_prescription' => $created['date_prescription'],
    'date_expiration' => $created['date_expiration'],
    'nb_lignes' => $created['nb_lignes'],
    'print_url' => '/api/tiers-payant/ordonnance-print/' . $created['id'],
    'message' => 'Ordonnance ' . $created['numero'] . ' créée : valable jusqu\'au ' . Ordonnances::frDate($created['date_expiration']),
], 201);
