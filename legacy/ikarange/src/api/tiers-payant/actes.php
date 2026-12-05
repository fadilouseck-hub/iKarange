<?php

/**
 * GET /api/tiers-payant/actes?type_acte=&sous_type_acte=&q=
 * Active acts of the nomenclature of the provider's organization, for the "Acte" field of the prise en charge form:
 * [{id, code, libelle, type_acte, sous_type_acte, montant}] (montant = tariff in FCFA, 0 = no tariff). Maternité with a
 * sub-type: the acts of that sub-type and those without one. An empty list is normal (catalogue not loaded yet): the
 * form then offers "Autre (hors nomenclature)" only.
 */

require_once basePath('src/core/TiersPayant.php');

requirePrestataireActif(false);
$oid = prestaOrgId();

$where = ['org_id = ?', 'is_active = 1'];
$params = [$oid];
$type = trim((string)($_GET['type_acte'] ?? ''));
if ($type !== '') {
    if (!isset(TiersPayant::TYPES_ACTE[$type])) jsonResponse(['error' => "Type d'acte invalide"], 422);
    $where[] = 'type_acte = ?';
    $params[] = $type;
    $sous = TiersPayant::normaliseSousType($type, trim((string)($_GET['sous_type_acte'] ?? '')));
    if ($sous !== '') {
        $where[] = '(sous_type_acte IS NULL OR sous_type_acte = ?)';
        $params[] = $sous;
    }
}
$q = trim((string)($_GET['q'] ?? ''));
if ($q !== '') {
    $where[] = '(code LIKE ? OR libelle LIKE ?)';
    $like = '%' . addcslashes($q, '%_\\') . '%';
    array_push($params, $like, $like);
}

$limit = 1000;
$stmt = db()->prepare('SELECT id, code, libelle, type_acte, sous_type_acte, montant FROM actes_medicaux WHERE '
    . implode(' AND ', $where) . ' ORDER BY libelle, code LIMIT ' . ($limit + 1));
$stmt->execute($params);
$rows = $stmt->fetchAll();
$more = count($rows) > $limit;
$data = array_map(fn($r) => [
    'id' => (int)$r['id'], 'code' => $r['code'], 'libelle' => $r['libelle'], 'type_acte' => $r['type_acte'],
    'sous_type_acte' => $r['sous_type_acte'], 'montant' => (int)$r['montant'],
], array_slice($rows, 0, $limit));

jsonResponse(['data' => $data, 'total' => count($data), 'tronque' => $more]);
