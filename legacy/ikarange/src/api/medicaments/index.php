<?php

/**
 * Catalogue des médicaments (back-office, permission "medicaments"; table medicaments, see src/core/Medicaments.php).
 *
 *   GET    /api/medicaments?q=&statut=actif|inactif&famille=&page=&per_page=
 *          → {data: [{id, code, nom, dci, forme, dosage, conditionnement, famille, prix, is_active, libelle, nb_lignes, created_at,
 *             updated_at}], total, page, pages, per_page, compteurs: {total, actifs, inactifs}, familles: [{famille, n}]}
 *   GET    /api/medicaments/{id}
 *   POST   /api/medicaments          {code (empty = next MED-00001…), nom, dci, forme, dosage, conditionnement, famille, prix, is_active}
 *          → 201 {ok, id, code}
 *   POST   /api/medicaments/{id}     same fields (missing ones keep their value); {is_active} alone activates / deactivates
 *   DELETE /api/medicaments/{id}     only when no ordonnance line uses it (409 otherwise: deactivate it instead)
 *
 * Every query is scoped by the staff organization; writes need the CSRF token.
 */

require_once basePath('src/core/Spreadsheet.php');
require_once basePath('src/core/TiersPayant.php');
require_once basePath('src/core/Medicaments.php');

requirePermission('medicaments');
$method = requestMethod();
$id = (int)($_GET['id'] ?? 0);
$oid = orgId();
$pdo = db();

/** The medication of the organization or 404. */
$find = function (int $id) use ($pdo, $oid): array {
    $stmt = $pdo->prepare('SELECT * FROM medicaments WHERE id = ? AND org_id = ?');
    $stmt->execute([$id, $oid]);
    $row = $stmt->fetch();
    if (!$row) jsonResponse(['error' => 'Médicament introuvable'], 404);
    return $row;
};
/** Ordonnance lines (of the organization) that use the medication. */
$usage = function (int $id) use ($pdo, $oid): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM ordonnance_lignes l JOIN ordonnances o ON o.id = l.ordonnance_id WHERE o.org_id = ? AND l.medicament_id = ?');
    $stmt->execute([$oid, $id]);
    return (int)$stmt->fetchColumn();
};
$codeTaken = function (string $code, int $exceptId = 0) use ($pdo, $oid): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM medicaments WHERE org_id = ? AND code = ? AND id <> ?');
    $stmt->execute([$oid, $code, $exceptId]);
    return (int)$stmt->fetchColumn() > 0;
};
$row = fn(array $r) => Medicaments::apiRow($r) + ['is_active' => (int)$r['is_active'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at']];

if ($method === 'GET') {
    if ($id) jsonResponse($row($find($id)) + ['nb_lignes' => $usage($id)]);
    $where = ['org_id = ?'];
    $params = [$oid];
    $q = Medicaments::clean($_GET['q'] ?? '');
    if ($q !== '') {
        $where[] = '(code LIKE ? OR nom LIKE ? OR dci LIKE ?)';
        $like = '%' . addcslashes($q, '%_\\') . '%';
        array_push($params, $like, $like, $like);
    }
    $statut = is_string($_GET['statut'] ?? null) ? trim($_GET['statut']) : '';
    if ($statut === 'actif') $where[] = 'is_active = 1';
    elseif ($statut === 'inactif') $where[] = 'is_active = 0';
    elseif ($statut !== '') jsonResponse(['error' => 'Statut invalide'], 422);
    $famille = Medicaments::clean($_GET['famille'] ?? '');
    if ($famille === '-') $where[] = "(famille IS NULL OR famille = '')";
    elseif ($famille !== '') { $where[] = 'famille = ?'; $params[] = $famille; }
    $whereSql = implode(' AND ', $where);

    $perPage = max(10, min(200, (int)($_GET['per_page'] ?? 50)));
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM medicaments WHERE $whereSql");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($pages, (int)($_GET['page'] ?? 1)));
    $stmt = $pdo->prepare("SELECT * FROM medicaments WHERE $whereSql ORDER BY nom, dosage, code LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // How many ordonnance lines use each medication of the page (one grouped query).
    $counts = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        $stmt = $pdo->prepare('SELECT l.medicament_id, COUNT(*) AS n FROM ordonnance_lignes l JOIN ordonnances o ON o.id = l.ordonnance_id
            WHERE o.org_id = ? AND l.medicament_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') GROUP BY l.medicament_id');
        $stmt->execute([$oid, ...$ids]);
        foreach ($stmt->fetchAll() as $c) $counts[(int)$c['medicament_id']] = (int)$c['n'];
    }
    $data = array_map(fn($r) => $row($r) + ['nb_lignes' => $counts[(int)$r['id']] ?? 0], $rows);

    $stmt = $pdo->prepare('SELECT COUNT(*) AS total, COALESCE(SUM(is_active = 1), 0) AS actifs FROM medicaments WHERE org_id = ?');
    $stmt->execute([$oid]);
    $c = $stmt->fetch();
    $stmt = $pdo->prepare("SELECT COALESCE(famille, '') AS famille, COUNT(*) AS n FROM medicaments WHERE org_id = ? GROUP BY COALESCE(famille, '') ORDER BY famille");
    $stmt->execute([$oid]);
    $familles = array_map(fn($f) => ['famille' => $f['famille'], 'n' => (int)$f['n']], $stmt->fetchAll());
    jsonResponse([
        'data' => $data, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage,
        'compteurs' => ['total' => (int)$c['total'], 'actifs' => (int)$c['actifs'], 'inactifs' => (int)$c['total'] - (int)$c['actifs']],
        'familles' => $familles,
    ]);
}

if (!verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);

if ($method === 'DELETE') {
    if (!$id) jsonResponse(['error' => 'ID requis'], 400);
    $existing = $find($id);
    $n = $usage($id);
    if ($n > 0) {
        jsonResponse(['error' => "Ce médicament figure sur $n ligne(s) d'ordonnance : il ne peut pas être supprimé. Désactivez-le pour qu'il ne soit plus proposé."], 409);
    }
    $pdo->prepare('DELETE FROM medicaments WHERE id = ? AND org_id = ?')->execute([$id, $oid]);
    jsonResponse(['ok' => true, 'message' => 'Médicament « ' . $existing['code'] . ' » supprimé']);
}

if ($method !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);

$input = jsonInput();

// Activate / deactivate only.
if ($id && array_keys($input) === ['is_active']) {
    $find($id);
    $active = filter_var($input['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($active === null) jsonResponse(['error' => 'Valeur « actif » invalide'], 422);
    $pdo->prepare('UPDATE medicaments SET is_active = ? WHERE id = ? AND org_id = ?')->execute([$active ? 1 : 0, $id, $oid]);
    jsonResponse(['ok' => true, 'is_active' => $active ? 1 : 0, 'message' => $active ? 'Médicament activé' : 'Médicament désactivé : il n\'est plus proposé sur les ordonnances']);
}

$existing = $id ? $find($id) : null;
$merged = [];
foreach (['code', 'nom', 'dci', 'forme', 'dosage', 'conditionnement', 'famille', 'prix', 'is_active'] as $f) {
    $merged[$f] = array_key_exists($f, $input) ? $input[$f] : ($existing[$f] ?? null);
}
if ($existing && !array_key_exists('prix', $input)) $merged['prix'] = (int)$existing['prix'];
if ($merged['prix'] === null) $merged['prix'] = '';
if ($merged['is_active'] === null) $merged['is_active'] = true;
foreach (['code', 'nom', 'dci', 'forme', 'dosage', 'conditionnement', 'famille', 'prix', 'is_active'] as $f) {
    if ($merged[$f] !== null && !is_scalar($merged[$f])) jsonResponse(['error' => 'Valeur invalide : ' . $f], 422);
}
$check = Medicaments::check($merged);
if ($check['errors']) jsonResponse(['error' => ucfirst(implode(', ', $check['errors']))], 422);
$data = $check['data'];
if ($existing && $data['code'] === '') jsonResponse(['error' => 'Le code est requis'], 422);
if ($data['code'] !== '' && $codeTaken($data['code'], $id)) jsonResponse(['error' => 'Le code « ' . $data['code'] . ' » existe déjà dans le catalogue'], 422);

$values = [$data['nom'], $data['dci'], $data['forme'], $data['dosage'], $data['conditionnement'], $data['famille'], $data['prix'], $data['is_active'] === false ? 0 : 1];
try {
    if ($existing) {
        $pdo->prepare('UPDATE medicaments SET code = ?, nom = ?, dci = ?, forme = ?, dosage = ?, conditionnement = ?, famille = ?, prix = ?, is_active = ? WHERE id = ? AND org_id = ?')
            ->execute([$data['code'], ...$values, $id, $oid]);
        jsonResponse(['ok' => true, 'id' => $id, 'code' => $data['code'], 'message' => 'Médicament mis à jour']);
    }
    $insert = $pdo->prepare('INSERT INTO medicaments (org_id, code, nom, dci, forme, dosage, conditionnement, famille, prix, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $generated = $data['code'] === '';
    for ($attempt = 1; ; $attempt++) {
        $code = $generated ? Medicaments::generatedCode(Medicaments::nextNumber($pdo, $oid)) : $data['code'];
        try {
            $insert->execute([$oid, $code, ...$values]);
            break;
        } catch (PDOException $e) {
            // Two staff members adding at the same moment drew the same MED-… number: take the next one.
            if (!$generated || $e->getCode() !== '23000' || $attempt >= 5) throw $e;
        }
    }
    jsonResponse(['ok' => true, 'id' => (int)$pdo->lastInsertId(), 'code' => $code, 'message' => 'Médicament ajouté (code ' . $code . ')'], 201);
} catch (PDOException $e) {
    if ($e->getCode() === '23000') jsonResponse(['error' => 'Le code « ' . $data['code'] . ' » existe déjà dans le catalogue'], 422);
    error_log('api/medicaments: ' . $e->getMessage());
    jsonResponse(['error' => "Erreur lors de l'enregistrement du médicament"], 500);
}
