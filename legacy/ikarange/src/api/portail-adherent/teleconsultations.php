<?php

/**
 * GET /api/portail-adherent/teleconsultations
 * The member's own teleconsultations (member session: its organization and adherent id), 100 most recent: numero, date
 * and time, duration, provider (establishment, doctor), motif, status (expiry computed), whether it can be joined now
 * (phase 'ouvert' → "Rejoindre", same call screen through /api/portail-adherent/teleconsultations/{id}/signal) and the
 * external meeting link while it is open. No compte rendu, no join token, no staff data.
 */

require_once basePath('src/core/Teleconsultations.php');

$au = requireAdherent();
$stmt = db()->prepare('SELECT t.*, p.nom AS prestataire_nom FROM teleconsultations t
    LEFT JOIN prestataires p ON p.id = t.prestataire_id AND p.org_id = t.org_id
    WHERE t.adherent_id = ? AND t.org_id = ?
    ORDER BY t.date_rdv DESC, t.id DESC LIMIT 100');
$stmt->execute([(int)$au['id'], adherentOrgId()]);
$now = time();
$data = array_map(function (array $t) use ($now) {
    $f = Teleconsultations::apiFields($t, $now);
    return [
        'id' => $f['id'], 'numero' => $f['numero'], 'date_rdv' => $f['date_rdv'], 'duree_minutes' => $f['duree_minutes'],
        'statut' => $f['statut'], 'statut_affiche' => $f['statut_affiche'], 'statut_label' => $f['statut_label'], 'badge' => $f['badge'],
        'phase' => $f['phase'], 'ouverture' => $f['ouverture'], 'fermeture' => $f['fermeture'],
        'prestataire_nom' => $t['prestataire_nom'], 'medecin_nom' => $t['medecin_nom'], 'motif' => $t['motif'],
        'lien_externe' => $f['phase'] === 'ouvert' ? $t['lien_externe'] : null,
        'message' => Teleconsultations::etat($t, $now)['message'],
    ];
}, $stmt->fetchAll());
jsonResponse(['data' => $data, 'total' => count($data)]);
