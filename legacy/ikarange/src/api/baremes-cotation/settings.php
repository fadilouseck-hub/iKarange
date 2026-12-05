<?php

/**
 * Online-subscription settings of the organization (DESIGN §3): ageRules, medicalCases, autoApprove, maxSpouses, adultAge,
 * biometrics, documentRules, waitingPeriods, spAdjustment,
 * notifyEmails, paymentLinkDays, memberNumberPrefix.
 *
 * GET  /api/baremes-cotation/settings → {data: {key: value}, defaults: {key: value}, documents: [{key, label, appliesTo}]}
 *      (documents: the rows of documentRules, labels from the questionnaire)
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

    $questionnaire = SubscriptionQuestionnaire::load();
    $documents = array_map(fn($d) => ['key' => (string)$d['kind'], 'label' => (string)$d['label'], 'appliesTo' => (string)($d['appliesTo'] ?? 'all')], $questionnaire['documents'] ?? []);
    foreach (SubscriptionQuestionnaire::memberQuestions($questionnaire) as $q) {
        if (($q['kind'] ?? '') === 'document') $documents[] = ['key' => (string)$q['id'], 'label' => $q['label'] . ' (question)', 'appliesTo' => 'all'];
    }
    jsonResponse(['data' => $settings->all(), 'defaults' => SubscriptionSettings::defaults(), 'documents' => $documents]);
});
