<?php

/**
 * GET /api/souscriptions/{id}
 * Everything the detail page shows (SubscriptionApplications::staffView) plus what the decision editor needs:
 * familyOptions (pathology families that staff can set to a level 1–4) and manualMethods.
 * Documents are listed without any storage path: they are downloaded through /api/souscriptions/{id}/documents/{doc}.
 */

require __DIR__ . '/_guard.php';

subTry(function () {
    $service = subService();
    $view = $service->staffView(subRouteId());

    // Pathology families for the decision editor: those of the active matrix, else the questionnaire's disease
    // questions (the engine's families when no matrix is loaded). Lifestyle and history are not families.
    $options = [];
    $matrix = $service->matrix()->activeData();
    foreach ((array)($matrix['families'] ?? []) as $id => $label) {
        if (!in_array($id, ['lifestyle', 'history'], true)) $options[$id] = $label;
    }
    foreach (SubscriptionQuestionnaire::load()['sections'] ?? [] as $section) {
        if (($section['id'] ?? '') !== 'diseases') continue;
        foreach ($section['questions'] ?? [] as $q) {
            if (($q['kind'] ?? '') === 'pathologies' && !isset($options[$q['id']])) $options[$q['id']] = $q['label'];
        }
    }
    $view['familyOptions'] = array_map(fn($id, $label) => ['id' => (string)$id, 'label' => $label], array_keys($options), $options);
    $view['manualMethods'] = SubscriptionApplications::MANUAL_METHODS;
    $view['onlineMethods'] = SubscriptionApplications::ONLINE_METHODS;
    $view['today'] = date('Y-m-d');

    jsonResponse(['data' => $view]);
});
