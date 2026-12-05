<?php

/**
 * GET /api/tiers-payant/factures
 * The signed-in provider's invoices for the portal ("Mes factures"): status, amounts paid and remaining, payment date,
 * attached documents. Read-only. Optional ?statut=en_attente|validee|partiel|payee|rejetee.
 *
 * Scoped by the provider session: its organization (prestaOrgId()) and its prestataire_id; a deactivated portal account
 * gets 401. Staff notes (observations) and storage paths are never returned. A "Payée" invoice reads as fully paid
 * (Invoices::effectivePaid) even when it was saved with a paid amount of 0 before the fix. Documents open through
 * GET /api/tiers-payant/facture-doc/{id}, which checks the owner.
 *
 * Answer: {data: [{id, numero, entreprise_nom, periode_debut, periode_fin, date_facture, date_echeance, montant_total,
 *          montant_paye, reste, statut, statut_label, motif_rejet (reason of a rejected invoice, else null), date_paiement, nb_docs, documents: [{id, nom_fichier}],
 *          created_at, updated_at}], total, summary: {montant_total, montant_paye, reste, par_statut: {statut: n}}}
 */

require_once basePath('src/core/Invoices.php');

if (requestMethod() !== 'GET') {
    jsonResponse(['error' => 'Méthode non autorisée'], 405);
}

$presta = requirePrestataire();
$oid    = prestaOrgId();
$pid    = (int)($presta['prestataire_id'] ?? 0);

// The session can outlive the account: the portal user must still be active, on this provider and organization.
$stmt = db()->prepare('
    SELECT 1
    FROM utilisateurs_prestataires up
    JOIN prestataires p ON p.id = up.prestataire_id
    WHERE up.id = ? AND up.prestataire_id = ? AND up.org_id = ? AND p.org_id = ? AND up.is_active = 1
');
$stmt->execute([(int)($presta['id'] ?? 0), $pid, $oid, $oid]);
if (!$oid || !$pid || !$stmt->fetchColumn()) {
    jsonResponse(['error' => 'Session expirée, veuillez vous reconnecter'], 401);
}

$where  = ['fp.org_id = ?', 'fp.prestataire_id = ?'];
$params = [$oid, $pid];
$statut = trim((string)($_GET['statut'] ?? ''));
if ($statut !== '') {
    if (!Invoices::isStatut($statut)) {
        jsonResponse(['error' => 'Statut de facture invalide'], 422);
    }
    $where[]  = 'fp.statut = ?';
    $params[] = $statut;
}

$stmt = db()->prepare('
    SELECT fp.id, fp.numero, fp.entreprise_id, e.raison_sociale AS entreprise_nom,
           fp.periode_debut, fp.periode_fin, fp.date_facture, fp.date_echeance,
           fp.montant_total, fp.montant_paye, fp.statut, fp.motif_rejet, fp.date_paiement, fp.created_at, fp.updated_at
    FROM factures_prestataires fp
    LEFT JOIN entreprises e ON e.id = fp.entreprise_id AND e.org_id = fp.org_id
    WHERE ' . implode(' AND ', $where) . '
    ORDER BY fp.created_at DESC, fp.id DESC
    LIMIT 1000
');
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Documents of these invoices, in one query.
$documents = [];
$ids = array_map(fn($r) => (int)$r['id'], $rows);
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare("SELECT id, facture_id, nom_fichier FROM facture_prestataire_documents WHERE facture_id IN ($in) ORDER BY id");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $doc) {
        $documents[(int)$doc['facture_id']][] = ['id' => (int)$doc['id'], 'nom_fichier' => (string)$doc['nom_fichier']];
    }
}

$data = [];
$summary = ['montant_total' => 0, 'montant_paye' => 0, 'reste' => 0, 'par_statut' => array_fill_keys(Invoices::STATUTS, 0)];
foreach ($rows as $row) {
    $paid = Invoices::effectivePaid($row);
    $left = Invoices::remaining($row);
    $docs = $documents[(int)$row['id']] ?? [];
    $data[] = [
        'id'             => (int)$row['id'],
        'numero'         => (string)$row['numero'],
        'entreprise_id'  => $row['entreprise_id'] !== null ? (int)$row['entreprise_id'] : null,
        'entreprise_nom' => $row['entreprise_nom'],
        'periode_debut'  => $row['periode_debut'],
        'periode_fin'    => $row['periode_fin'],
        'date_facture'   => $row['date_facture'],
        'date_echeance'  => $row['date_echeance'],
        'montant_total'  => (int)$row['montant_total'],
        'montant_paye'   => $paid,
        'reste'          => $left,
        'statut'         => (string)$row['statut'],
        'statut_label'   => Invoices::STATUT_LABELS[$row['statut']] ?? (string)$row['statut'],
        'motif_rejet'    => $row['statut'] === 'rejetee' ? $row['motif_rejet'] : null,
        'date_paiement'  => $row['statut'] === 'payee' ? $row['date_paiement'] : null,
        'nb_docs'        => count($docs),
        'documents'      => $docs,
        'created_at'     => $row['created_at'],
        'updated_at'     => $row['updated_at'],
    ];
    if ($row['statut'] !== 'rejetee') $summary['montant_total'] += (int)$row['montant_total']; // a rejected invoice is not owed
    $summary['montant_paye']  += $paid;
    $summary['reste']         += $left;
    if (isset($summary['par_statut'][$row['statut']])) $summary['par_statut'][$row['statut']]++;
}

jsonResponse(['data' => $data, 'total' => count($data), 'summary' => $summary]);
