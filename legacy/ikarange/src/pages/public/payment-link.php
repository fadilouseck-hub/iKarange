<?php

/**
 * Public payment-link pages of the online subscription (DESIGN §5.8), sent by e-mail at approval:
 *   GET  /assurplus/paiement/{token}         amount, contract number, choice of the payment method;
 *   POST /assurplus/paiement/{token}         creates the mobile_payments row and redirects to the checkout (the
 *                                             server's TEST page while no payment provider is connected);
 *   GET  /assurplus/paiement/{token}/retour  result (paid / not paid, retry).
 * The token (64 hex) is the only credential; only its SHA-256 is stored (sub_payment_links). Valid
 * `paymentLinkDays` days; a new link sent by staff revokes the previous ones. Mobile-friendly, French.
 * Called from src/router.php (the {id} routes only accept numbers).
 */

require_once basePath('src/core/Subscription/autoload.php');

function paymentLinkPage(string $token, bool $isReturn, string $method): never
{
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex');
    $pdo = db();
    $service = null;
    if (SubscriptionSetup::installed($pdo)) {
        $stmt = $pdo->prepare('SELECT org_id FROM sub_payment_links WHERE token_hash = ?');
        $stmt->execute([hash('sha256', $token)]);
        $orgId = (int)$stmt->fetchColumn();
        if ($orgId > 0) $service = new SubscriptionApplications($pdo, $orgId, 'fr');
    }
    $found = $service?->paymentLink($token);
    if (!$found) {
        paymentLinkRender('Lien de paiement invalide', '<div class="card"><h1>Lien de paiement invalide</h1>'
            . '<p>Ce lien de paiement n\'existe pas. Vérifiez que vous avez copié le lien complet reçu par e-mail.</p></div>', 404);
    }
    $policy = $found['policy'];
    $app = $found['application'];
    $selfUrl = '/assurplus/paiement/' . $token;

    if ($isReturn) {
        if ($method !== 'GET') paymentLinkRender('Méthode non autorisée', '<div class="card"><p>Méthode non autorisée.</p></div>', 405);
        paymentLinkResult($service, $found, $selfUrl);
    }

    $error = null;
    if ($method === 'POST' && $found['state'] === 'valid') {
        $choice = (string)($_POST['method'] ?? '');
        try {
            $created = $service->createLinkPayment($token, $choice, (string)($_POST['phone'] ?? ''));
            header('Location: ' . $created['checkoutUrl'], true, 303);
            exit;
        } catch (SubscriptionException $e) {
            $error = $e->getMessage();
        }
    } elseif ($method !== 'GET' && $method !== 'POST') {
        paymentLinkRender('Méthode non autorisée', '<div class="card"><p>Méthode non autorisée.</p></div>', 405);
    }

    // Amount due: the premium, less a payment held before the decision (then this link is for the balance).
    $amount = SubSupport::money($service->amountDue($policy));
    $summary = paymentLinkSummary($service, $found);
    switch ($found['state']) {
        case 'paid':
            paymentLinkRender('Contrat déjà payé', '<div class="card ok"><h1>Contrat déjà payé</h1><p>Le contrat '
                . e($policy['number']) . ' est payé et actif. Votre carte est disponible dans l\'application pour chaque bénéficiaire.</p></div>' . $summary);
        case 'expired':
        case 'revoked':
            paymentLinkRender('Lien expiré', '<div class="card warn"><h1>Ce lien n\'est plus valable</h1><p>'
                . ($found['state'] === 'expired' ? 'Le délai de paiement de ce lien est dépassé.' : 'Un nouveau lien de paiement vous a été envoyé : utilisez le plus récent.')
                . ' Vous pouvez payer depuis l\'application ' . e(Mailer::fromName()) . ' ou demander un nouveau lien à votre assureur.</p></div>' . $summary, 410);
        case 'cancelled':
            paymentLinkRender('Lien annulé', '<div class="card warn"><h1>Ce lien n\'est plus valable</h1><p>Ce contrat n\'est plus en attente de paiement. '
                . 'Contactez votre assureur pour toute question.</p></div>', 410);
    }

    $methods = SubscriptionApplications::ONLINE_METHODS;
    $selected = (string)($_POST['method'] ?? 'wave');
    $radios = '';
    foreach ($methods as $code => $label) {
        $radios .= '<label class="method"><input type="radio" name="method" value="' . e($code) . '"' . ($selected === $code ? ' checked' : '') . '> '
            . e($label) . '</label>';
    }
    $expires = SubSupport::frDate(substr((string)$found['link']['expires_at'], 0, 10));
    $body = '<div class="banner">MODE TEST — aucun débit réel : la page de paiement est simulée tant que les comptes Wave, Orange Money et carte ne sont pas ouverts.</div>'
        . '<div class="card"><div class="muted">' . ($service->paidAmount((int)$policy['id']) > 0 ? 'Complément de cotisation à régler' : 'Cotisation annuelle à régler') . '</div><div class="amount">' . e($amount) . '</div>' . paymentLinkRows($service, $found)
        . '<div class="muted small">Lien valable jusqu\'au ' . e($expires) . '.</div></div>'
        . ($error !== null ? '<div class="card err" role="alert">' . e($error) . '</div>' : '')
        . '<form method="post" class="card" action="' . e($selfUrl) . '"><h2>Moyen de paiement</h2>' . $radios
        . '<label class="field">Numéro Wave / Orange Money<input type="tel" name="phone" inputmode="tel" autocomplete="tel" placeholder="77 123 45 67" value="'
        . e((string)($_POST['phone'] ?? '')) . '"></label><div class="muted small">Le numéro n\'est pas demandé pour un paiement par carte.</div>'
        . '<button type="submit">Payer ' . e($amount) . '</button></form>'
        . '<p class="muted small">Vous pouvez aussi payer depuis l\'application ' . e(Mailer::fromName()) . ' (Ma demande de souscription). '
        . 'Votre contrat est activé dès réception du paiement : vous recevrez votre facture et vos conditions particulières par e-mail.</p>';
    paymentLinkRender('Paiement de votre cotisation — ' . $policy['number'], $body);
}

/** GET …/retour: the outcome of the last payment of the contract. */
function paymentLinkResult(SubscriptionApplications $service, array $found, string $selfUrl): never
{
    $policy = $service->policy((int)$found['policy']['id']);
    if ($policy && $policy['status'] === 'active') {
        $stmt = db()->prepare('SELECT number FROM sub_invoices WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$policy['id'], $service->orgId()]);
        $invoice = $stmt->fetchColumn();
        paymentLinkRender('Paiement reçu', '<div class="card ok"><h1>Paiement reçu — contrat actif</h1><p>Merci. Votre contrat <strong>' . e($policy['number'])
            . '</strong> est actif du ' . e(SubSupport::frDate($policy['start_date'])) . ' au ' . e(SubSupport::frDate($policy['end_date'])) . '.</p>'
            . ($invoice ? '<p>Facture ' . e((string)$invoice) . ' : vous la recevez par e-mail avec vos conditions particulières.</p>' : '')
            . '<p>Ouvrez l\'application ' . e(Mailer::fromName()) . ' : la carte de chaque bénéficiaire, avec son numéro d\'adhérent, y est disponible.</p></div>');
    }
    $payment = $service->latestPayment((int)$found['policy']['id']);
    $status = $payment['status'] ?? null;
    if ($status === 'pending') {
        paymentLinkRender('Paiement en cours', '<div class="card warn"><h1>Paiement en cours de confirmation</h1>'
            . '<p>Nous attendons la confirmation de l\'opérateur de paiement. Actualisez cette page dans quelques instants.</p>'
            . '<p><a class="button" href="' . e($selfUrl) . '/retour">Actualiser</a></p></div>');
    }
    $retry = $found['state'] === 'valid'
        ? '<p><a class="button" href="' . e($selfUrl) . '">Réessayer le paiement</a></p>'
        : '<p>Ce lien n\'est plus valable : payez depuis l\'application ou demandez un nouveau lien à votre assureur.</p>';
    paymentLinkRender('Paiement non abouti', '<div class="card err"><h1>Paiement non abouti</h1><p>Aucun montant n\'a été prélevé. Votre contrat '
        . e((string)$found['policy']['number']) . ' reste en attente de paiement.</p>' . $retry . '</div>', 200);
}

function paymentLinkRows(SubscriptionApplications $service, array $found): string
{
    $snapshot = SubSupport::decode($found['policy']['snapshot']);
    $rows = [
        'Contrat' => (string)$found['policy']['number'],
        'Demande' => (string)$found['application']['number'],
        'Formule' => (string)($snapshot['formula']['name'] ?? ''),
        'Bénéficiaires' => (string)count($snapshot['beneficiaries'] ?? []),
    ];
    $html = '';
    foreach ($rows as $label => $value) {
        if ($value !== '') $html .= '<div class="row"><span>' . e($label) . '</span><span>' . e($value) . '</span></div>';
    }
    return $html;
}

function paymentLinkSummary(SubscriptionApplications $service, array $found): string
{
    return '<div class="card"><div class="muted">Cotisation annuelle</div><div class="amount">' . e(SubSupport::money((int)$found['policy']['total_premium']))
        . '</div>' . paymentLinkRows($service, $found) . '</div>';
}

function paymentLinkRender(string $title, string $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . e($title) . ' — ' . e(Mailer::fromName()) . '</title><style>'
        . ':root{--bg:#f5f5f9;--card:#fff;--text:#0f1f1f;--muted:#4b5c5c;--accent:#1a3a3a;--on-accent:#fff;--ok:#e3f6ee;--warn:#fff1d6;--err:#fce4e2}'
        . '@media(prefers-color-scheme:dark){:root{--bg:#0b1414;--card:#152222;--text:#f1f6f5;--muted:#a9bdbb;--accent:#2dd4a8;--on-accent:#0e2222;--ok:#123a2c;--warn:#3a2c0e;--err:#3a1512}}'
        . '*{box-sizing:border-box}body{font-family:-apple-system,system-ui,Roboto,sans-serif;margin:0;background:var(--bg);color:var(--text)}'
        . 'header{padding:16px;text-align:center;font-weight:700;font-size:18px}main{max-width:460px;margin:0 auto;padding:0 16px 32px}'
        . '.banner{background:#9a5b00;color:#fff;padding:12px 16px;font-weight:600;border-radius:12px;margin-bottom:16px;font-size:14px}'
        . '.card{background:var(--card);border-radius:16px;padding:20px;margin-bottom:16px}.card.ok{background:var(--ok)}.card.warn{background:var(--warn)}.card.err{background:var(--err)}'
        . 'h1{font-size:20px;margin:0 0 8px}h2{font-size:17px;margin:0 0 12px}.amount{font-size:32px;font-weight:700;margin:8px 0 12px}'
        . '.row{display:flex;justify-content:space-between;gap:12px;padding:6px 0;color:var(--muted)}.row span:last-child{color:var(--text);font-weight:600;text-align:right}'
        . '.muted{color:var(--muted)}.small{font-size:13px;margin-top:8px}p{line-height:1.45}'
        . '.method{display:flex;align-items:center;gap:10px;padding:12px;border:1px solid rgba(127,127,127,.3);border-radius:12px;margin-bottom:8px;font-weight:600}'
        . '.field{display:block;margin-top:12px;font-weight:600}.field input{display:block;width:100%;margin-top:6px;padding:12px;font-size:17px;border-radius:10px;border:1px solid rgba(127,127,127,.4);background:transparent;color:var(--text)}'
        . 'button,.button{display:block;width:100%;margin-top:16px;padding:16px;border:0;border-radius:12px;font-size:17px;font-weight:600;background:var(--accent);color:var(--on-accent);text-align:center;text-decoration:none}'
        . '</style></head><body><header>' . e(Mailer::fromName()) . '</header><main>' . $body . '</main></body></html>';
    exit;
}
