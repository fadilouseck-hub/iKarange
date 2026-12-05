<?php

/**
 * GET /api/tiers-payant/medicaments?q=
 * Active medications of the catalogue of the provider's organization, for the prescription lines (autocomplete) of the
 * prescribers and the pharmacies (Ordonnances::PRESCRIBER_TYPES, DISPENSER_TYPES): q of 2 characters or more, matched on
 * code (exact code first), name and DCI → {data: [{id, code, nom, dci, forme, dosage, conditionnement, famille, prix, libelle}] (30 at most),
 * tronque}. Prices are for the providers (prescriber, pharmacy); the member's apps never receive them (care.php).
 * An empty list is normal (catalogue not loaded yet): the prescriber then writes the name as free text.
 */

require_once basePath('src/core/Ordonnances.php');

requirePrestataireType(array_merge(Ordonnances::PRESCRIBER_TYPES, Ordonnances::DISPENSER_TYPES), false);
$oid = prestaOrgId();

$q = Medicaments::clean($_GET['q'] ?? '');
if (mb_strlen($q) < 2) jsonResponse(['data' => [], 'tronque' => false]);
if (mb_strlen($q) > 100) $q = mb_substr($q, 0, 100);

$limit = 30;
$like = '%' . addcslashes($q, '%_\\') . '%';
$prefix = addcslashes($q, '%_\\') . '%';
// Names starting with the text first, then the other matches.
$stmt = db()->prepare('SELECT id, code, nom, dci, forme, dosage, conditionnement, famille, prix FROM medicaments
    WHERE org_id = ? AND is_active = 1 AND (code LIKE ? OR nom LIKE ? OR dci LIKE ?)
    ORDER BY (code = ?) DESC, (nom LIKE ?) DESC, nom, dosage, code LIMIT ' . ($limit + 1));
$stmt->execute([$oid, $like, $like, $like, $q, $prefix]);
$rows = $stmt->fetchAll();

jsonResponse([
    'data' => array_map([Medicaments::class, 'apiRow'], array_slice($rows, 0, $limit)),
    'tronque' => count($rows) > $limit,
]);
