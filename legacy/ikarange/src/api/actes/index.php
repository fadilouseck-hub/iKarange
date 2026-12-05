<?php

/**
 * Nomenclature des actes (back-office, permission "nomenclature"; table actes_medicaux, see src/core/ActesMedicaux.php).
 *
 *   GET    /api/actes?q=&type_acte=&statut=actif|inactif&page=&per_page=
 *          → {data: [{id, code, libelle, type_acte, sous_type_acte, montant, is_active, nb_pec, created_at, updated_at}],
 *             total, page, pages, per_page, compteurs: {total, actifs, inactifs, test_actifs}}
 *          test_actifs: active fictional acts (code "TEST-…", database/samples/actes-test.csv)
 *   GET    /api/actes?usage=pec&type_acte=&q=   active acts for the prise en charge forms of the back-office
 *          (permission "pec" or "nomenclature") → {data: [{id, code, libelle, type_acte, sous_type_acte, montant}]}
 *   POST   /api/actes          {code, libelle, type_acte, sous_type_acte, montant, is_active} → 201 {ok, id}
 *   POST   /api/actes/{id}     same fields (missing ones keep their value); {is_active} alone activates / deactivates
 *   DELETE /api/actes/{id}     only when no prise en charge uses the act (409 otherwise: deactivate it instead)
 *
 * Every query is scoped by the staff organization; writes need the CSRF token.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/ActesMedicaux.php');

$method = requestMethod();
$id = (int)($_GET['id'] ?? 0);

// Read-only list for the prise en charge forms: staff who enter prises en charge may not manage the nomenclature.
if ($method === 'GET' && ($_GET['usage'] ?? '') === 'pec') {
    requireAuth();
    if (!hasPermission('pec') && !hasPermission('nomenclature')) jsonResponse(['error' => 'Accès refusé'], 403);
    $oid = orgId();
    $where = ['org_id = ?', 'is_active = 1'];
    $params = [$oid];
    $type = trim((string)($_GET['type_acte'] ?? ''));
    if ($type !== '') {
        if (!isset(TiersPayant::TYPES_ACTE[$type])) jsonResponse(['error' => "Type d'acte invalide"], 422);
        $where[] = 'type_acte = ?';
        $params[] = $type;
    }
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(code LIKE ? OR libelle LIKE ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($params, $like, $like);
    }
    $stmt = db()->prepare('SELECT id, code, libelle, type_acte, sous_type_acte, montant FROM actes_medicaux WHERE ' . implode(' AND ', $where) . ' ORDER BY libelle, code LIMIT 1000');
    $stmt->execute($params);
    $rows = array_map(fn($r) => ['id' => (int)$r['id'], 'code' => $r['code'], 'libelle' => $r['libelle'], 'type_acte' => $r['type_acte'],
        'sous_type_acte' => $r['sous_type_acte'], 'montant' => (int)$r['montant']], $stmt->fetchAll());
    jsonResponse(['data' => $rows]);
}

requirePermission('nomenclature');
$oid = orgId();
$pdo = db();

/** The act of the organization or 404. */
$find = function (int $id) use ($pdo, $oid): array {
    $stmt = $pdo->prepare('SELECT * FROM actes_medicaux WHERE id = ? AND org_id = ?');
    $stmt->execute([$id, $oid]);
    $row = $stmt->fetch();
    if (!$row) jsonResponse(['error' => 'Acte introuvable'], 404);
    return $row;
};
$usage = function (int $id) use ($pdo, $oid): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM prises_en_charge WHERE org_id = ? AND acte_id = ?');
    $stmt->execute([$oid, $id]);
    return (int)$stmt->fetchColumn();
};
$codeTaken = function (string $code, int $exceptId = 0) use ($pdo, $oid): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM actes_medicaux WHERE org_id = ? AND code = ? AND id <> ?');
    $stmt->execute([$oid, $code, $exceptId]);
    return (int)$stmt->fetchColumn() > 0;
};

if ($method === 'GET') {
    if ($id) {
        $row = $find($id);
        $row['nb_pec'] = $usage($id);
        jsonResponse($row);
    }
    $where = ['org_id = ?'];
    $params = [$oid];
    $q = trim((string)($_GET['q'] ?? ''));
    if ($q !== '') {
        $where[] = '(code LIKE ? OR libelle LIKE ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($params, $like, $like);
    }
    $type = trim((string)($_GET['type_acte'] ?? ''));
    if ($type !== '') {
        if (!isset(TiersPayant::TYPES_ACTE[$type])) jsonResponse(['error' => "Type d'acte invalide"], 422);
        $where[] = 'type_acte = ?';
        $params[] = $type;
    }
    $statut = trim((string)($_GET['statut'] ?? ''));
    if ($statut === 'actif') $where[] = 'is_active = 1';
    elseif ($statut === 'inactif') $where[] = 'is_active = 0';
    elseif ($statut !== '') jsonResponse(['error' => 'Statut invalide'], 422);
    $whereSql = implode(' AND ', $where);

    $perPage = max(10, min(200, (int)($_GET['per_page'] ?? 50)));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM actes_medicaux WHERE $whereSql");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $stmt = $pdo->prepare("SELECT id, code, libelle, type_acte, sous_type_acte, montant, is_active, created_at, updated_at
        FROM actes_medicaux WHERE $whereSql ORDER BY code LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // How many prises en charge use each act of the page (one grouped query).
    $counts = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $stmt = $pdo->prepare('SELECT acte_id, COUNT(*) AS n FROM prises_en_charge WHERE org_id = ? AND acte_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY acte_id');
        $stmt->execute([$oid, ...$ids]);
        foreach ($stmt->fetchAll() as $c) $counts[(int)$c['acte_id']] = (int)$c['n'];
    }
    $data = array_map(fn($r) => [
        'id' => (int)$r['id'], 'code' => $r['code'], 'libelle' => $r['libelle'], 'type_acte' => $r['type_acte'],
        'sous_type_acte' => $r['sous_type_acte'], 'montant' => (int)$r['montant'], 'is_active' => (int)$r['is_active'],
        'nb_pec' => $counts[(int)$r['id']] ?? 0, 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
    ], $rows);

    $stmt = $pdo->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(is_active = 1), 0) AS actifs FROM actes_medicaux WHERE org_id = ?');
    $stmt->execute([$oid]);
    $c = $stmt->fetch();
    $testActifs = ActesMedicaux::activeTestCount($pdo, $oid);
    jsonResponse([
        'data' => $data, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
        'compteurs' => ['total' => (int)$c['total'], 'actifs' => (int)$c['actifs'], 'inactifs' => (int)$c['total'] - (int)$c['actifs'],
            'test_actifs' => $testActifs],
    ]);
}

if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);

if ($method === 'DELETE') {
    if (!$id) jsonResponse(['error' => 'ID requis'], 400);
    $row = $find($id);
    $n = $usage($id);
    if ($n > 0) {
        jsonResponse(['error' => "Cet acte est utilisé par $n prise(s) en charge : il ne peut pas être supprimé. Désactivez-le pour qu'il ne soit plus proposé."], 409);
    }
    $pdo->prepare('DELETE FROM actes_medicaux WHERE id = ? AND org_id = ?')->execute([$id, $oid]);
    jsonResponse(['ok' => true, 'message' => 'Acte « ' . $row['code'] . ' » supprimé']);
}

if ($method !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);

$input = jsonInput();

// Activate / deactivate only.
if ($id && array_keys($input) === ['is_active']) {
    $find($id);
    $active = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($active === null) jsonResponse(['error' => 'Valeur « actif » invalide'], 422);
    $pdo->prepare('UPDATE actes_medicaux SET is_active = ? WHERE id = ? AND org_id = ?')->execute([$active ? 1 : 0, $id, $oid]);
    jsonResponse(['ok' => true, 'is_active' => $active ? 1 : 0, 'message' => $active ? 'Acte activé' : 'Acte désactivé : il n\'est plus proposé dans les formulaires']);
}

$existing = $id ? $find($id) : null;
$fields = ['code', 'libelle', 'type_acte', 'sous_type_acte', 'montant', 'is_active'];
$merged = [];
foreach ($fields as $f) {
    $merged[$f] = array_key_exists($f, $input) ? $input[$f] : ($existing[$f] ?? null);
}
if ($existing && !array_key_exists('montant', $input)) $merged['montant'] = (int)$existing['montant'];
if ($merged['montant'] === null) $merged['montant'] = '';
if ($merged['is_active'] === null) $merged['is_active'] = true;
$check = ActesMedicaux::check($merged);
if ($check['errors']) jsonResponse(['error' => ucfirst(implode(', ', $check['errors']))], 422);
$data = $check['data'];
if ($codeTaken($data['code'], $id)) jsonResponse(['error' => 'Le code « ' . $data['code'] . ' » existe déjà dans la nomenclature'], 422);

try {
    if ($existing) {
        $pdo->prepare('UPDATE actes_medicaux SET code = ?, libelle = ?, type_acte = ?, sous_type_acte = ?, montant = ?, is_active = ? WHERE id = ? AND org_id = ?')
            ->execute([$data['code'], $data['libelle'], $data['type_acte'], $data['sous_type_acte'], $data['montant'], $data['is_active'] === false ? 0 : 1, $id, $oid]);
        jsonResponse(['ok' => true, 'id' => $id, 'message' => 'Acte mis à jour']);
    }
    $pdo->prepare('INSERT INTO actes_medicaux (org_id, code, libelle, type_acte, sous_type_acte, montant, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$oid, $data['code'], $data['libelle'], $data['type_acte'], $data['sous_type_acte'], $data['montant'], $data['is_active'] === false ? 0 : 1]);
    jsonResponse(['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'message' => 'Acte ajouté'], 201);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') jsonResponse(['error' => 'Le code « ' . $data['code'] . ' » existe déjà dans la nomenclature'], 422);
    error_log('api/actes: ' . $e->getMessage());
    jsonResponse(['error' => "Erreur lors de l'enregistrement de l'acte"], 500);
}
