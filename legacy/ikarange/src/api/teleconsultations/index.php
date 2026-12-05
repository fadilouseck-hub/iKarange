<?php

/**
 * Teleconsultations (back-office, permission "teleconsultations", read-only; src/core/Teleconsultations.php). Scoped by
 * the staff organization. No video, no chat, never the member's join token or the room.
 *
 *   GET /api/teleconsultations?q=&statut=planifiee|en_cours|terminee|annulee|absent|expiree&prestataire_id=&date_debut=&date_fin=&page=&per_page=
 *       q: numero, member (name, first name, matricule), provider, doctor; dates: day of the appointment (Y-m-d)
 *       → {data: [{id, numero, date_rdv, duree_minutes, statut, statut_affiche, statut_label, badge, phase, ouverture, fermeture,
 *          medecin_nom, started_at, ended_at, adherent: {id, nom, prenom, matricule, entreprise_nom}, prestataire: {id, nom, type},
 *          pec: {id, numero, statut}|null, nb_ordonnances}], total, page, pages, per_page, compteurs: {statut: n}, prestataires: [{id, nom}]}
 *   GET /api/teleconsultations/{id}
 *       → the teleconsultation + motif, compte rendu, external link (yes / no), account that scheduled it, prise en charge,
 *         ordonnances written from it [{id, numero, statut_label, badge}]
 */

require_once basePath('src/core/Teleconsultations.php');
require_once basePath('src/core/Ordonnances.php');

requirePermission('teleconsultations');
if (requestMethod() !== 'GET') jsonResponse(['error' => 'Méthode non autorisée'], 405);
$oid = orgId();
$pdo = db();
$id = (int)($_GET['id'] ?? 0);
$now = time();
$nowSql = date('Y-m-d H:i:s', $now);
$from = 'FROM teleconsultations t
    LEFT JOIN adherents a ON a.id = t.adherent_id AND a.org_id = t.org_id
    LEFT JOIN entreprises e ON e.id = a.entreprise_id
    LEFT JOIN prestataires p ON p.id = t.prestataire_id AND p.org_id = t.org_id
    LEFT JOIN prises_en_charge pec ON pec.id = t.pec_id AND pec.org_id = t.org_id';
$columns = 't.id, t.org_id, t.numero, t.adherent_id, t.prestataire_id, t.utilisateur_prestataire_id, t.medecin_nom, t.date_rdv, t.duree_minutes, t.motif,
    t.statut, t.lien_externe, t.compte_rendu, t.pec_id, t.started_at, t.ended_at, t.created_at,
    a.nom, a.prenom, a.matricule, e.raison_sociale AS entreprise_nom, p.nom AS prestataire_nom, p.type AS prestataire_type,
    pec.numero AS pec_numero, pec.statut AS pec_statut';
$common = fn(array $t) => Teleconsultations::apiFields($t, $now) + [
    'adherent' => ['id' => (int)$t['adherent_id'], 'nom' => $t['nom'], 'prenom' => $t['prenom'], 'matricule' => $t['matricule'], 'entreprise_nom' => $t['entreprise_nom']],
    'prestataire' => ['id' => (int)$t['prestataire_id'], 'nom' => $t['prestataire_nom'], 'type' => $t['prestataire_type'],
        'type_label' => TiersPayant::PRESTATAIRE_TYPES[$t['prestataire_type'] ?? ''] ?? ''],
    'pec' => $t['pec_id'] && $t['pec_numero'] !== null ? ['id' => (int)$t['pec_id'], 'numero' => $t['pec_numero'], 'statut' => $t['pec_statut']] : null,
];

if ($id) {
    $stmt = $pdo->prepare("SELECT $columns, up.nom_complet AS utilisateur_nom $from
        LEFT JOIN utilisateurs_prestataires up ON up.id = t.utilisateur_prestataire_id AND up.org_id = t.org_id
        WHERE t.id = ? AND t.org_id = ?");
    $stmt->execute([$id, $oid]);
    $t = $stmt->fetch();
    if (!$t) jsonResponse(['error' => 'Téléconsultation introuvable'], 404);
    $stmt = $pdo->prepare('SELECT id, numero, statut, date_prescription, date_expiration, prescripteur_nom FROM ordonnances WHERE org_id = ? AND teleconsultation_id = ? ORDER BY id');
    $stmt->execute([$oid, $id]);
    $ordonnances = array_map(function ($o) {
        $f = Ordonnances::apiFields($o);
        return ['id' => $f['id'], 'numero' => $f['numero'], 'statut_label' => $f['statut_label'], 'badge' => $f['badge'], 'date_prescription' => $f['date_prescription']];
    }, $stmt->fetchAll());
    jsonResponse($common($t) + [
        'motif' => $t['motif'],
        'compte_rendu' => $t['compte_rendu'],
        'lien_externe' => $t['lien_externe'] !== null && $t['lien_externe'] !== '',
        'utilisateur' => $t['utilisateur_nom'],
        'created_at' => $t['created_at'],
        'ordonnances' => $ordonnances,
    ]);
}

// ── List ──
$where = ['t.org_id = ?'];
$params = [$oid];
$q = Teleconsultations::clean($_GET['q'] ?? '');
if ($q !== '') {
    $like = '%' . addcslashes(mb_substr($q, 0, 100), '%_\\') . '%';
    $conds = ['t.numero LIKE ?', 'a.nom LIKE ?', 'a.prenom LIKE ?', 'a.matricule LIKE ?', "CONCAT(a.nom, ' ', a.prenom) LIKE ?", "CONCAT(a.prenom, ' ', a.nom) LIKE ?",
        'p.nom LIKE ?', 't.medecin_nom LIKE ?'];
    $params = array_merge($params, array_fill(0, count($conds), $like));
    // Numero typed loosely: "tlc 7k4m2p", "7K4M2P".
    $loose = strtoupper((string)preg_replace('/[\s\-_.\/]+/u', '', $q));
    if (str_starts_with($loose, 'TLC')) $loose = substr($loose, 3);
    if (strlen($loose) === Teleconsultations::NUMERO_LENGTH && strspn($loose, Teleconsultations::NUMERO_ALPHABET) === Teleconsultations::NUMERO_LENGTH) {
        $conds[] = 't.numero = ?';
        $params[] = Teleconsultations::NUMERO_PREFIX . $loose;
    }
    $where[] = '(' . implode(' OR ', $conds) . ')';
}
$closing = 'DATE_ADD(t.date_rdv, INTERVAL (t.duree_minutes + ' . Teleconsultations::FERMETURE_APRES_MIN . ') MINUTE)';
$statut = is_string($_GET['statut'] ?? null) ? trim($_GET['statut']) : '';
if ($statut !== '') {
    if (!isset(Teleconsultations::STATUT_LABELS[$statut])) jsonResponse(['error' => 'Statut invalide'], 422);
    if ($statut === 'expiree') {
        $where[] = "t.statut IN ('planifiee', 'en_cours') AND $closing < ?";
        $params[] = $nowSql;
    } elseif (in_array($statut, ['planifiee', 'en_cours'], true)) {
        $where[] = "t.statut = ? AND $closing >= ?";
        array_push($params, $statut, $nowSql);
    } else {
        $where[] = 't.statut = ?';
        $params[] = $statut;
    }
}
$prestataireId = is_string($_GET['prestataire_id'] ?? null) ? (int)$_GET['prestataire_id'] : 0;
if ($prestataireId > 0) {
    $where[] = 't.prestataire_id = ?';
    $params[] = $prestataireId;
}
foreach (['date_debut' => '>=', 'date_fin' => '<='] as $key => $op) {
    $value = is_string($_GET[$key] ?? null) ? trim($_GET[$key]) : '';
    if ($value === '') continue;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) || !strtotime($value)) jsonResponse(['error' => 'Date invalide (AAAA-MM-JJ)'], 422);
    $where[] = "DATE(t.date_rdv) $op ?";
    $params[] = $value;
}
$whereSql = implode(' AND ', $where);

$perPage = max(10, min(200, (int)($_GET['per_page'] ?? 50)));
$stmt = $pdo->prepare("SELECT COUNT(*) $from WHERE $whereSql");
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
$stmt = $pdo->prepare("SELECT $columns $from WHERE $whereSql ORDER BY t.date_rdv DESC, t.id DESC LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$stmt->execute($params);
$rows = $stmt->fetchAll();
$nbOrd = [];
if ($rows) {
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $stmt = $pdo->prepare('SELECT teleconsultation_id, COUNT(*) AS n FROM ordonnances WHERE org_id = ? AND teleconsultation_id IN ('
        . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY teleconsultation_id');
    $stmt->execute([$oid, ...$ids]);
    foreach ($stmt->fetchAll() as $r) $nbOrd[(int)$r['teleconsultation_id']] = (int)$r['n'];
}
$data = array_map(fn($t) => $common($t) + ['nb_ordonnances' => $nbOrd[(int)$t['id']] ?? 0], $rows);

// Counts per status shown (whole organization), and the providers for the filter.
$stmt = $pdo->prepare("SELECT CASE WHEN t.statut IN ('planifiee', 'en_cours') AND $closing < ? THEN 'expiree' ELSE t.statut END AS s, COUNT(*) AS n
    FROM teleconsultations t WHERE t.org_id = ? GROUP BY s");
$stmt->execute([$nowSql, $oid]);
$compteurs = array_fill_keys(array_keys(Teleconsultations::STATUT_LABELS), 0);
foreach ($stmt->fetchAll() as $c) $compteurs[$c['s']] = (int)$c['n'];
$stmt = $pdo->prepare('SELECT DISTINCT p.id, p.nom FROM teleconsultations t JOIN prestataires p ON p.id = t.prestataire_id AND p.org_id = t.org_id WHERE t.org_id = ? ORDER BY p.nom');
$stmt->execute([$oid]);
$prestataires = array_map(fn($p) => ['id' => (int)$p['id'], 'nom' => $p['nom']], $stmt->fetchAll());

jsonResponse([
    'data' => $data, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
    'compteurs' => $compteurs, 'prestataires' => $prestataires,
]);
