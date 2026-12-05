<?php

/**
 * GET /api/portail-adherent/ordonnances
 * The member's own ordonnances (member session: its organization and adherent id), 100 most recent: numero, dates,
 * prescriber (establishment and doctor), status (expiry computed), lines with what is left to collect, and where they
 * were dispensed. No prices and no staff data.
 */

require_once basePath('src/core/Ordonnances.php');

$au = requireAdherent();
$oid = adherentOrgId();
$aid = (int)$au['id'];
$pdo = db();

$stmt = $pdo->prepare('SELECT o.id, o.numero, o.statut, o.date_prescription, o.date_expiration, o.prescripteur_nom, o.observations,
        p.nom AS prestataire_nom
    FROM ordonnances o
    LEFT JOIN prestataires p ON p.id = o.prestataire_id AND p.org_id = o.org_id
    WHERE o.adherent_id = ? AND o.org_id = ?
    ORDER BY o.date_prescription DESC, o.id DESC
    LIMIT 100');
$stmt->execute([$aid, $oid]);
$rows = $stmt->fetchAll();
$ids = array_map(fn($r) => (int)$r['id'], $rows);
$lines = Ordonnances::lignesFor($pdo, $ids);

$dispensings = [];
if ($ids) {
    $stmt = $pdo->prepare('SELECT d.ordonnance_id, DATE(MIN(d.created_at)) AS date, p.nom AS pharmacie_nom
        FROM ordonnance_delivrances d LEFT JOIN prestataires p ON p.id = d.pharmacie_id
        WHERE d.ordonnance_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
        GROUP BY d.ordonnance_id, d.pec_id, p.nom ORDER BY MIN(d.id)');
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $d) $dispensings[(int)$d['ordonnance_id']][] = ['date' => $d['date'], 'pharmacie_nom' => $d['pharmacie_nom']];
}

$today = date('Y-m-d');
$data = array_map(fn($o) => Ordonnances::apiFields($o, $today) + [
    'prestataire_nom' => $o['prestataire_nom'],
    'observations' => $o['observations'],
    'lignes' => array_map(fn($l) => ['id' => $l['id'], 'libelle' => $l['libelle'], 'posologie' => $l['posologie'],
        'quantite_prescrite' => $l['quantite_prescrite'], 'quantite_delivree' => $l['quantite_delivree'], 'reste' => $l['reste']], $lines[(int)$o['id']] ?? []),
    'delivrances' => $dispensings[(int)$o['id']] ?? [],
], $rows);

jsonResponse(['data' => $data, 'total' => count($data)]);
