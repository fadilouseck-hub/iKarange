<?php

/**
 * Online-subscription settings of the organization (DESIGN §3): ageRules, medicalSurchargeRate, autoApprove, waitingPeriods, spAdjustment,
 * notifyEmails, paymentLinkDays, memberNumberPrefix.
 *
 * GET  /api/baremes-cotation/settings → {data: {key: value}, defaults: {key: value}}
 * POST /api/baremes-cotation/settings {key: value, …} → every key is validated first, then all are stored
 *      (nothing is stored when one is invalid) → {ok, data}
 */

require __DIR__ . '/../souscriptions/_guard.php';

subTry(function () use ($userId) {
    $settings = subService()->settings();
    $keys = array_keys(SubscriptionSettings::defaults());

    if (requestMethod() === 'POST') {
        $input = jsonInput();
        $values = [];
        foreach ($input as $key => $value) {
            if (!in_array($key, $keys, true)) throw new InvalidArgumentException("Paramètre inconnu : $key");
            $values[$key] = SubscriptionSettings::validate($key, $value);
        }
        if (!$values) throw new InvalidArgumentException('Aucun paramètre à enregistrer.');
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($values as $key => $value) $settings->set($key, $value, $userId);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        jsonResponse(['ok' => true, 'data' => (new SubscriptionSettings($pdo, orgId()))->all()]);
    }

    jsonResponse(['data' => $settings->all(), 'defaults' => SubscriptionSettings::defaults()]);
});
