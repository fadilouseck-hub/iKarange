<?php

/**
 * Ordonnances (back-office, permission "ordonnances", read-only; src/core/Ordonnances.php). Scoped by the staff organization.
 *
 *   GET /api/ordonnances?q=&statut=emise|partiellement_delivree|delivree|annulee|expiree&prestataire_id=&date_debut=&date_fin=&page=&per_page=
 *       q: numero, member (name, first name, matricule), prescriber name, doctor; dates: date of prescription (Y-m-d)
 *       → {data: [{id, numero, date_prescription, date_expiration, statut, statut_affiche, statut_label, badge, prescripteur_nom,
 *          adherent: {id, nom, prenom, matricule, entreprise_nom}, prestataire: {id, nom, type}, nb_lignes, quantite_prescrite,
 *          quantite_delivree, nb_delivrances}], total, page, pages, per_page, compteurs: {statut: n}, prestataires: [{id, nom}]}
 *   GET /api/ordonnances/{id}
 *       → the ordonnance + observations, teleconsultation numero, lines (with the medication code and the price snapshot),
 *         dispensings [{id, date, pharmacie, utilisateur, ligne_id, libelle, quantite, prix_unitaire, montant, pec: {id, numero, statut}}]
 */

require_once basePath('src/core/Ordonnances.php');

requirePermission('ordonnances');
if (requestMethod() !== 'GET') jsonResponse(['error' => 'Méthode non autorisée'], 405);
$oid = orgId();
$pdo = db();
$id = (int)($_GET['id'] ?? 0);
$today = date('Y-m-d');

if ($id) {
    $stmt = $pdo->prepare('SELECT o.*, a.nom, a.prenom, a.matricule, e.raison_sociale AS entreprise_nom, p.nom AS prestataire_nom, p.type AS prestataire_type,
            up.nom_complet AS utilisateur_nom, t.numero AS teleconsultation_numero
        FROM ordonnances o
        LEFT JOIN adherents a ON a.id = o.adherent_id AND a.org_id = o.org_id
        LEFT JOIN entreprises e ON e.id = a.entreprise_id
        LEFT JOIN prestataires p ON p.id = o.prestataire_id AND p.org_id = o.org_id
        LEFT JOIN utilisateurs_prestataires up ON up.id = o.utilisateur_prestataire_id AND up.org_id = o.org_id
        LEFT JOIN teleconsultations t ON t.id = o.teleconsultation_id AND t.org_id = o.org_id
        WHERE o.id = ? AND o.org_id = ?');
    $stmt->execute([$id, $oid]);
    $o = $stmt->fetch();
    if (!$o) jsonResponse(['error' => 'Ordonnance introuvable'], 404);
    $lines = Ordonnances::lignesFor($pdo, [$id])[$id] ?? [];
    $meds = Ordonnances::medicamentsFor($pdo, $oid, $lines);
    foreach ($lines as &$l) $l['medicament_code'] = $l['medicament_id'] ? ($meds[$l['medicament_id']]['code'] ?? null) : null;
    unset($l);
    $stmt = $pdo->prepare('SELECT d.id, d.created_at, d.ligne_id, d.quantite, d.prix_unitaire, d.pec_id, l.libelle, ph.nom AS pharmacie_nom,
            up.nom_complet AS utilisateur_nom, pec.numero AS pec_numero, pec.statut AS pec_statut
        FROM ordonnance_delivrances d
        JOIN ordonnance_lignes l ON l.id = d.ligne_id
        LEFT JOIN prestataires ph ON ph.id = d.pharmacie_id AND ph.org_id = ?
        LEFT JOIN utilisateurs_prestataires up ON up.id = d.utilisateur_prestataire_id AND up.org_id = ?
        LEFT JOIN prises_en_charge pec ON pec.id = d.pec_id AND pec.org_id = ?
        WHERE d.ordonnance_id = ? ORDER BY d.id');
    $stmt->execute([$oid, $oid, $oid, $id]);
    $delivrances = array_map(fn($d) => [
        'id' => (int)$d['id'], 'date' => $d['created_at'], 'pharmacie' => $d['pharmacie_nom'], 'utilisateur' => $d['utilisateur_nom'],
        'ligne_id' => (int)$d['ligne_id'], 'libelle' => $d['libelle'], 'quantite' => (int)$d['quantite'], 'prix_unitaire' => (int)$d['prix_unitaire'],
        'montant' => (int)$d['quantite'] * (int)$d['prix_unitaire'],
        'pec' => $d['pec_id'] ? ['id' => (int)$d['pec_id'], 'numero' => $d['pec_numero'], 'statut' => $d['pec_statut']] : null,
    ], $stmt->fetchAll());
    jsonResponse(Ordonnances::apiFields($o, $today) + [
        'observations' => $o['observations'], 'created_at' => $o['created_at'], 'utilisateur' => $o['utilisateur_nom'],
        'teleconsultation_numero' => $o['teleconsultation_numero'],
        'adherent' => ['id' => (int)$o['adherent_id'], 'nom' => $o['nom'], 'prenom' => $o['prenom'], 'matricule' => $o['matricule'], 'entreprise_nom' => $o['entreprise_nom']],
        'prestataire' => ['id' => (int)$o['prestataire_id'], 'nom' => $o['prestataire_nom'], 'type' => $o['prestataire_type'],
            'type_label' => TiersPayant::PRESTATAIRE_TYPES[$o['prestataire_type'] ?? ''] ?? ''],
        'lignes' => $lines,
        'delivrances' => $delivrances,
    ]);
}

// ── List ──
$where = ['o.org_id = ?'];
$params = [$oid];
$q = Medicaments::clean($_GET['q'] ?? '');
if ($q !== '') {
    $like = '%' . addcslashes($q, '%_\\') . '%';
    $conds = ['o.numero LIKE ?', 'a.nom LIKE ?', 'a.prenom LIKE ?', 'a.matricule LIKE ?', "CONCAT(a.nom, ' ', a.prenom) LIKE ?", "CONCAT(a.prenom, ' ', a.nom) LIKE ?",
        'p.nom LIKE ?', 'o.prescripteur_nom LIKE ?'];
    $params = array_merge($params, array_fill(0, count($conds), $like));
    $numero = Ordonnances::normaliseNumero($q);
    if ($numero !== null) {
        $conds[] = 'o.numero = ?';
        $params[] = $numero;
    }
    $where[] = '(' . implode(' OR ', $conds) . ')';
}
$statut = is_string($_GET['statut'] ?? null) ? trim($_GET['statut']) : '';
if ($statut !== '') {
    if (!isset(Ordonnances::STATUT_LABELS[$statut])) jsonResponse(['error' => 'Statut invalide'], 422);
    if ($statut === 'expiree') {
        $where[] = "o.statut IN ('emise', 'partiellement_delivree') AND o.date_expiration < ?";
        $params[] = $today;
    } elseif (in_array($statut, ['emise', 'partiellement_delivree'], true)) {
        $where[] = 'o.statut = ? AND (o.date_expiration IS NULL OR o.date_expiration >= ?)';
        array_push($params, $statut, $today);
    } else {
        $where[] = 'o.statut = ?';
        $params[] = $statut;
    }
}
$prestataireId = (int)($_GET['prestataire_id'] ?? 0);
if ($prestataireId > 0) {
    $where[] = 'o.prestataire_id = ?';
    $params[] = $prestataireId;
}
foreach (['date_debut' => '>=', 'date_fin' => '<='] as $key => $op) {
    $value = is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
    if ($value === '') continue;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || !strtotime($value)) jsonResponse(['error' => 'Date invalide (AAAA-MM-JJ)'], 422);
    $where[] = "o.date_prescription $op ?";
    $params[] = $value;
}
$whereSql = implode(' AND ', $where);
$from = 'FROM ordonnances o
    LEFT JOIN adherents a ON a.id = o.adherent_id AND a.org_id = o.org_id
    LEFT JOIN entreprises e ON e.id = a.entreprise_id
    LEFT JOIN prestataires p ON p.id = o.prestataire_id AND p.org_id = o.org_id';

$perPage = max(10, min(200, (int)($_GET['per_page'] ?? 50)));
$stmt = $pdo->prepare("SELECT COUNT(*) $from WHERE $whereSql");
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
$stmt = $pdo->prepare("SELECT o.*, a.nom, a.prenom, a.matricule, e.raison_sociale AS entreprise_nom, p.nom AS prestataire_nom, p.type AS prestataire_type
    $from WHERE $whereSql ORDER BY o.date_prescription DESC, o.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$stmt->execute($params);
$rows = $stmt->fetchAll();

$sums = [];
if ($rows) {
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT ordonnance_id, COUNT(*) AS n, SUM(quantite_prescrite) AS qp, SUM(quantite_delivree) AS qd FROM ordonnance_lignes WHERE ordonnance_id IN ($in) GROUP BY ordonnance_id");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $s) $sums[(int)$s['ordonnance_id']] = ['n' => (int)$s['n'], 'qp' => (int)$s['qp'], 'qd' => (int)$s['qd'], 'nd' => 0];
    $stmt = $pdo->prepare("SELECT ordonnance_id, COUNT(DISTINCT pec_id) AS n FROM ordonnance_delivrances WHERE ordonnance_id IN ($in) GROUP BY ordonnance_id");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $s) if (isset($sums[(int)$s['ordonnance_id']])) $sums[(int)$s['ordonnance_id']]['nd'] = (int)$s['n'];
}
$data = array_map(function ($o) use ($sums, $today) {
    $s = $sums[(int)$o['id']] ?? ['n' => 0, 'qp' => 0, 'qd' => 0, 'nd' => 0];
    return Ordonnances::apiFields($o, $today) + [
        'adherent' => ['id' => (int)$o['adherent_id'], 'nom' => $o['nom'], 'prenom' => $o['prenom'], 'matricule' => $o['matricule'], 'entreprise_nom' => $o['entreprise_nom']],
        'prestataire' => ['id' => (int)$o['prestataire_id'], 'nom' => $o['prestataire_nom'], 'type' => $o['prestataire_type']],
        'nb_lignes' => $s['n'], 'quantite_prescrite' => $s['qp'], 'quantite_delivree' => $s['qd'], 'nb_delivrances' => $s['nd'],
    ];
}, $rows);

// Counts per status shown (whole organization), and the prescribers for the filter.
$stmt = $pdo->prepare("SELECT CASE WHEN statut IN ('emise', 'partiellement_delivree') AND date_expiration < ? THEN 'expiree' ELSE statut END AS s, COUNT(*) AS n
    FROM ordonnances WHERE org_id = ? GROUP BY s");
$stmt->execute([$today, $oid]);
$compteurs = array_fill_keys(array_keys(Ordonnances::STATUT_LABELS), 0);
foreach ($stmt->fetchAll() as $c) $compteurs[$c['s']] = (int)$c['n'];
$stmt = $pdo->prepare('SELECT DISTINCT p.id, p.nom FROM ordonnances o JOIN prestataires p ON p.id = o.prestataire_id AND p.org_id = o.org_id WHERE o.org_id = ? ORDER BY p.nom');
$stmt->execute([$oid]);
$prestataires = array_map(fn($p) => ['id' => (int)$p['id'], 'nom' => $p['nom']], $stmt->fetchAll());

jsonResponse([
    'data' => $data, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
    'compteurs' => $compteurs, 'prestataires' => $prestataires,
]);
