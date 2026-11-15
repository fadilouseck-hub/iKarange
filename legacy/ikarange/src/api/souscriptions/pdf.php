<?php

/**
 * GET /api/souscriptions/{id}/contrat  — contract PDF (conditions particulières) of an active contract
 * GET /api/souscriptions/{id}/facture  — invoice PDF (after payment)
 * The copies issued at activation are served when they exist (stored encrypted).
 */

require __DIR__ . '/_guard.php';

subTry(function () {
    $service = subService();
    $app = $service->find(subRouteId());
    $policy = $app && $app['policy_id'] ? $service->policy((int)$app['policy_id']) : null;
    if (!$policy || $policy['status'] !== 'active') {
        jsonResponse(['error' => 'Document disponible après le paiement (contrat actif).'], 404);
    }
    $kind = basename((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
    if ($kind === 'facture') {
        $pdf = $service->invoicePdf((int)$policy['id']);
        $stmt = db()->prepare('SELECT number FROM sub_invoices WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$policy['id'], orgId()]);
        $name = ($stmt->fetchColumn() ?: 'Facture-' . $policy['number']) . '.pdf';
    } else {
        $pdf = $service->contractPdf((int)$policy['id']);
        $name = 'Conditions-particulieres-' . $policy['number'] . '.pdf';
    }
    if ($pdf === null) {
        jsonResponse(['error' => 'Document introuvable'], 404);
    }
    header('Content-Type: application/pdf');
    header('Content-Length: ' . strlen($pdf));
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $name) . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    echo $pdf;
    exit;
});
