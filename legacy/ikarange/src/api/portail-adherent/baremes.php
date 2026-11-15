<?php

/**
 * GET /api/portail-adherent/baremes
 * Return enterprise baremes with consumption data for the adherent.
 * When the enterprise has none and the adherent is covered by an online contract, the contract's schedule lines in
 * the same row shape (docs/subscription/DESIGN.md §9).
 */

$au = requireAdherent();
$oid = adherentOrgId();
$aid = (int)$au['id'];
$eid = (int)$au['entreprise_id'];

// Get enterprise baremes
$stmt = db()->prepare('SELECT * FROM baremes WHERE entreprise_id = ? AND org_id = ? AND is_active = 1 ORDER BY type_acte');
$stmt->execute([$eid, $oid]);
$baremes = $stmt->fetchAll();

// Online-subscription contract: its schedule (formula order); any error leaves the list as it was.
if (!$baremes) {
    try {
        require_once basePath('src/core/Subscription/autoload.php');
        $online = SubscriptionCoverage::forMember(db(), $aid);
        foreach ($online['schedule'] ?? [] as $line) {
            $row = SubscriptionCoverage::baremeFor($online, $line['typeActe']);
            if ($row === null) continue;
            $row['id'] = 'contrat-' . $row['type_acte']; // unique key for the portal's list
            $baremes[] = $row;
        }
    } catch (Throwable $e) {
        error_log('portail-adherent/baremes online contract: ' . $e->getMessage());
        $baremes = [];
    }
}

// Add consumption data for each
foreach ($baremes as &$b) {
    $b['consomme'] = calculerConsommationActe($aid, $oid, $b['type_acte'], $b);
    $b['disponible'] = $b['plafond_acte'] ? max(0, (int)$b['plafond_acte'] - $b['consomme']) : null;
}

jsonResponse(['data' => $baremes]);
