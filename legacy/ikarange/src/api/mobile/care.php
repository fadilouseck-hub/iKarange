<?php

/**
 * Prescriptions (ordonnances) and teleconsultations for the insured apps — the member-portal tabs "Mes ordonnances"
 * and "Mes téléconsultations" (src/api/portail-adherent/), in the mobile API's camelCase/English shape.
 *
 * Prescriptions: number to show at the pharmacy, prescriber, lines with dosage and what is left to collect, where
 * they were dispensed. No prices (the pharmacy sees them, the member does not).
 * Teleconsultations: date, provider, doctor, status; while the call window is open, `joinURL` is the member's own
 * link (/visio/<token>, the same page as the link the provider sends) or the external meeting link.
 */

require_once basePath('src/core/Ordonnances.php');
require_once basePath('src/core/Teleconsultations.php');

function careStatus(string $code, array $labels): array
{
    $en = [
        'emise' => 'Issued', 'partiellement_delivree' => 'Partly dispensed', 'delivree' => 'Dispensed', 'annulee' => 'Cancelled',
        'expiree' => 'Expired', 'planifiee' => 'Scheduled', 'en_cours' => 'In progress', 'terminee' => 'Completed', 'absent' => 'Missed',
    ];
    $codes = [
        'emise' => 'issued', 'partiellement_delivree' => 'partially_dispensed', 'delivree' => 'dispensed', 'annulee' => 'cancelled',
        'expiree' => 'expired', 'planifiee' => 'scheduled', 'en_cours' => 'in_progress', 'terminee' => 'completed', 'absent' => 'missed',
    ];
    return mStatus($codes[$code] ?? $code, $labels[$code] ?? $code, $en[$code] ?? $code);
}

function carePrescriptions(array $a): array
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT o.id, o.numero, o.statut, o.date_prescription, o.date_expiration, o.prescripteur_nom, o.observations,
            p.nom AS prestataire_nom
        FROM ordonnances o LEFT JOIN prestataires p ON p.id = o.prestataire_id AND p.org_id = o.org_id
        WHERE o.adherent_id = ? AND o.org_id = ? ORDER BY o.date_prescription DESC, o.id DESC LIMIT 100');
    $stmt->execute([$a['id'], $a['org_id']]);
    $rows = $stmt->fetchAll();
    $ids = array_map(fn($r) => (int)$r['id'], $rows);
    $lines = Ordonnances::lignesFor($pdo, $ids);
    $dispensings = [];
    if ($ids) {
        $stmt = $pdo->prepare('SELECT d.ordonnance_id, DATE(MIN(d.created_at)) AS date, p.nom AS pharmacie_nom
            FROM ordonnance_delivrances d LEFT JOIN prestataires p ON p.id = d.pharmacie_id
            WHERE d.ordonnance_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
            GROUP BY d.ordonnance_id, d.pec_id, p.nom ORDER BY MIN(d.id)');
        $stmt->execute($ids);
        foreach ($stmt->fetchAll() as $d) $dispensings[(int)$d['ordonnance_id']][] = ['date' => mDay($d['date']), 'pharmacy' => $d['pharmacie_nom']];
    }
    $today = date('Y-m-d');
    return array_map(fn($o) => [
        'id' => 'ord_' . $o['id'],
        'number' => $o['numero'],
        'prescribedOn' => mDay($o['date_prescription']),
        'expiresOn' => mDay($o['date_expiration']),
        'status' => careStatus(Ordonnances::statutAffiche($o, $today), Ordonnances::STATUT_LABELS),
        'prescriber' => $o['prescripteur_nom'] ?: null,
        'provider' => $o['prestataire_nom'] ?: null,
        'notes' => $o['observations'] ?: null,
        'lines' => array_map(fn($l) => [
            'id' => 'ol_' . $l['id'], 'label' => $l['libelle'], 'dosage' => $l['posologie'] ?: null,
            'prescribed' => $l['quantite_prescrite'], 'dispensed' => $l['quantite_delivree'], 'remaining' => $l['reste'],
        ], $lines[(int)$o['id']] ?? []),
        'dispensings' => $dispensings[(int)$o['id']] ?? [],
    ], $rows);
}

function careTeleconsultations(array $a): array
{
    $stmt = db()->prepare('SELECT t.*, p.nom AS prestataire_nom FROM teleconsultations t
        LEFT JOIN prestataires p ON p.id = t.prestataire_id AND p.org_id = t.org_id
        WHERE t.adherent_id = ? AND t.org_id = ? ORDER BY t.date_rdv DESC, t.id DESC LIMIT 100');
    $stmt->execute([$a['id'], $a['org_id']]);
    $now = time();
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $origin = (preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host) ? 'http://' : 'https://') . $host;
    $phases = ['avant' => 'upcoming', 'ouvert' => 'open', 'ferme' => 'closed'];
    return array_map(function (array $t) use ($now, $origin, $phases) {
        $etat = Teleconsultations::etat($t, $now);
        $w = Teleconsultations::window($t);
        $open = $etat['phase'] === 'ouvert';
        $message = match ($etat['phase']) {
            'avant' => t('Vous pourrez rejoindre la téléconsultation à partir du ', 'You can join the teleconsultation from ')
                . Teleconsultations::frDateTime($w['ouverture']) . '.',
            'ferme' => match ($etat['statut_affiche']) {
                'terminee' => t('Téléconsultation terminée.', 'Teleconsultation completed.'),
                'annulee' => t('Téléconsultation annulée.', 'Teleconsultation cancelled.'),
                'absent' => t('Téléconsultation close (patient absent).', 'Teleconsultation closed (patient absent).'),
                default => t('Lien expiré : la téléconsultation est close.', 'Link expired: the teleconsultation is closed.'),
            },
            default => null,
        };
        return [
            'id' => 'tlc_' . $t['id'],
            'number' => $t['numero'],
            'scheduledAt' => gmdate('Y-m-d\TH:i:s\Z', $w['rdv']),
            'durationMinutes' => (int)$t['duree_minutes'],
            'opensAt' => gmdate('Y-m-d\TH:i:s\Z', $w['ouverture']),
            'closesAt' => gmdate('Y-m-d\TH:i:s\Z', $w['fermeture']),
            'phase' => $phases[$etat['phase']],
            'status' => careStatus($etat['statut_affiche'], Teleconsultations::STATUT_LABELS),
            'provider' => $t['prestataire_nom'] ?: null,
            'doctor' => $t['medecin_nom'] ?: null,
            'reason' => $t['motif'] ?: null,
            'message' => $message,
            'joinURL' => $open ? (($t['lien_externe'] ?? '') !== '' ? $t['lien_externe'] : $origin . '/visio/' . $t['join_token']) : null,
        ];
    }, $stmt->fetchAll());
}
