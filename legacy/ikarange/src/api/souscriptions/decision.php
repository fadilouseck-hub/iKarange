<?php

/**
 * Staff actions on an application (DESIGN §1 step 9–10, §7). The action is the last segment of the path:
 *   POST /api/souscriptions/{id}/approve       {decision, note?}
 *   POST /api/souscriptions/{id}/request-info  {message}
 *   POST /api/souscriptions/{id}/reject        {reason}
 *   POST /api/souscriptions/{id}/resend-link   {}
 *   POST /api/souscriptions/{id}/payment       {method: cash|transfer|cheque, reference, date: Y-m-d, amount}
 *   POST /api/souscriptions/{id}/refunded      {reference}  (refund owed, paid back outside the platform)
 * → {ok: true, data: staffView}. Business errors: {error, code, fields} (409 invalid status, 422 validation…).
 * E-mails and in-app notifications are sent by the service.
 */

require __DIR__ . '/_guard.php';

subTry(function () use ($userId) {
    $id = subRouteId();
    $action = basename((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH));
    $input = jsonInput();
    $service = subService();

    switch ($action) {
        case 'approve':
            $decision = is_array($input['decision'] ?? null) ? $input['decision'] : [];
            $note = isset($input['note']) && is_string($input['note']) ? $input['note'] : null;
            $service->approve($id, $decision, $note, $userId);
            break;
        case 'request-info':
            $service->requestInfo($id, (string)($input['message'] ?? ''), $userId);
            break;
        case 'reject':
            $service->reject($id, (string)($input['reason'] ?? ''), $userId);
            break;
        case 'resend-link':
            $service->resendPaymentLink($id, $userId);
            break;
        case 'payment':
            $amount = $input['amount'] ?? null;
            if (!is_numeric($amount) || (int)$amount != $amount) {
                throw new SubscriptionException(422, 'invalid_request', 'Montant invalide.', ['amount' => 'Montant invalide.']);
            }
            $service->recordManualPayment($id, (string)($input['method'] ?? ''), (string)($input['reference'] ?? ''),
                (string)($input['date'] ?? ''), (int)$amount, $userId);
            break;
        case 'refunded':
            $service->markRefunded($id, (string)($input['reference'] ?? ''), $userId);
            break;
        default:
            jsonResponse(['error' => 'Action inconnue'], 404);
    }
    jsonResponse(['ok' => true, 'data' => $service->staffView($id)]);
});
