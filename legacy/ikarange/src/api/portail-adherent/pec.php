<?php

/**
 * GET /api/portail-adherent/pec
 * Return adherent's PEC history, with the act of the nomenclature (code, label) when one was chosen and the ordonnance
 * numero (ordonnance_numero) when the prise en charge comes from a pharmacy dispensing. Staff notes
 * (observations: flags for staff, author) are not sent to the member.
 */

$au = requireAdherent();
$oid = adherentOrgId();
$aid = (int)$au['id'];

$stmt = db()->prepare('
    SELECT p.id, p.numero, p.type_acte, p.sous_type_acte, p.acte_code, p.acte_libelle, p.date_soins,
           p.montant_total, p.part_ipm, p.part_adherent, p.taux_couverture,
           p.statut, p.motif, p.created_at,
           pr.nom as prestataire_nom, o.numero as ordonnance_numero
    FROM prises_en_charge p
    LEFT JOIN prestataires pr ON pr.id = p.prestataire_id
    LEFT JOIN ordonnances o ON o.id = p.ordonnance_id AND o.org_id = p.org_id
    WHERE p.adherent_id = ? AND p.org_id = ?
    ORDER BY p.date_soins DESC
    LIMIT 100
');
$stmt->execute([$aid, $oid]);

jsonResponse(['data' => $stmt->fetchAll()]);
