<?php

/**
 * GET /api/factures-entreprises
 * List factures entreprises with optional search. montant_paye is the stored amount; montant_paye_effectif and
 * reste_a_payer read a "Payée" invoice as fully paid (Invoices::paidSql, rows saved with 0 before the fix).
 */

require_once basePath('src/core/Invoices.php');

$user = requireAuth();
$oid = orgId();

$search = trim($_GET['search'] ?? '');

$where = ['fe.org_id = ?'];
$params = [$oid];

if ($search) {
    $where[] = '(fe.numero LIKE ? OR e.raison_sociale LIKE ?)';
    $s = "%$search%";
    $params = array_merge($params, [$s, $s]);
}

$whereClause = implode(' AND ', $where);

$stmt = db()->prepare("
    SELECT fe.*,
           " . Invoices::paidSql('fe') . " AS montant_paye_effectif,
           " . Invoices::remainingSql('fe') . " AS reste_a_payer,
           e.raison_sociale AS entreprise_nom
    FROM factures_entreprises fe
    LEFT JOIN entreprises e ON e.id = fe.entreprise_id
    WHERE $whereClause
    ORDER BY fe.created_at DESC
");
$stmt->execute($params);
$rows = $stmt->fetchAll();

jsonResponse([
    'data'  => $rows,
    'total' => count($rows),
]);
