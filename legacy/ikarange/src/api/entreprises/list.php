<?php

/**
 * GET /api/entreprises
 * Returns paginated list of entreprises for the current organization.
 * Supports ?search= parameter (searches raison_sociale, ninea).
 * Each row also has nb_adherents: its members in the same organization (button "Bénéficiaires" of the list page).
 */

$user = requireAuth();
$oid  = orgId();

$search = trim($_GET['search'] ?? '');

$where  = 'WHERE e.org_id = ?';
$params = [$oid];

if ($search !== '') {
    $where  .= ' AND (e.raison_sociale LIKE ? OR e.ninea LIKE ?)';
    $like    = "%$search%";
    $params[] = $like;
    $params[] = $like;
}

// Total count
$stmt = db()->prepare("SELECT COUNT(*) FROM entreprises e $where");
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();

// Data
$stmt = db()->prepare("
    SELECT e.*,
           (SELECT COUNT(*) FROM adherents a WHERE a.entreprise_id = e.id AND a.org_id = e.org_id) AS nb_adherents
    FROM entreprises e
    $where
    ORDER BY e.raison_sociale ASC
");
$stmt->execute($params);
$rows = $stmt->fetchAll();
foreach ($rows as &$row) $row['nb_adherents'] = (int)$row['nb_adherents'];
unset($row);

jsonResponse([
    'data'  => $rows,
    'total' => $total,
]);
