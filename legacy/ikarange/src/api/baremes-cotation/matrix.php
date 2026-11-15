<?php

/**
 * The insurer's CONFIDENTIAL underwriting matrix (DESIGN §2, §7): rates, levels and exclusions per questionnaire item.
 * Staff with the "souscriptions" permission only; never sent to the apps. Every save is a new version that becomes
 * the active one (older versions can be re-activated).
 *
 * GET  /api/baremes-cotation/matrix               → {data: {active|null, versions, items, warnings}}
 *        items: the questionnaire's scored items [{id, label, questionId, questionLabel, section, defaultFamily}]
 * POST /api/baremes-cotation/matrix               {data: matrix, version?} → new active version {ok, id, warnings}
 * POST /api/baremes-cotation/matrix/import        multipart "file" (JSON, same format) → {ok, id, warnings}
 * GET  /api/baremes-cotation/matrix/export?id=    JSON file of a version (default: the active one)
 * POST /api/baremes-cotation/matrix/{id}/activate → {ok}
 *
 * Format: {"version", "source", "rules": {"maxSurchargedFamilies": 2}, "families": {"coeur": "Cœur", …},
 *          "items": {"<item id>": {"family", "level3Rate", "level2Allowed", "exclusion", "toDefine"}}}
 */

require __DIR__ . '/../souscriptions/_guard.php';

const SUB_MATRIX_MAX_FILE = 2 * 1024 * 1024;

/** Scored questionnaire items (pathology items and yes/no questions used as matrix items). */
function subMatrixItems(array $questionnaire): array
{
    $fallback = ['tabac' => 'lifestyle', 'alcool' => 'lifestyle', 'hospitalisation' => 'history', 'operation' => 'history', 'grossesse' => 'gynecologie'];
    $items = [];
    foreach (SubscriptionQuestionnaire::memberQuestions($questionnaire) as $q) {
        if (($q['kind'] ?? '') === 'pathologies') {
            foreach ($q['items'] ?? [] as $item) {
                $items[] = ['id' => $item['id'], 'label' => $item['label'], 'questionId' => $q['id'], 'questionLabel' => $q['label'],
                    'section' => $q['section'], 'defaultFamily' => $q['id']];
            }
        } elseif (($q['kind'] ?? '') === 'boolean' && isset($fallback[$q['id']])) {
            $items[] = ['id' => $q['id'], 'label' => $q['label'], 'questionId' => $q['id'], 'questionLabel' => $q['label'],
                'section' => $q['section'], 'defaultFamily' => $fallback[$q['id']]];
        }
    }
    return $items;
}

subTry(function () use ($userId) {
    $matrix = subService()->matrix();
    $questionnaire = SubscriptionQuestionnaire::load();
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $method = requestMethod();

    if ($method === 'GET' && str_ends_with($path, '/export')) {
        $id = (int)($_GET['id'] ?? 0);
        $version = $id ? $matrix->version($id) : $matrix->active();
        if (!$version) jsonResponse(['error' => 'Aucune matrice à exporter'], 404);
        $data = $version['data'];
        $data['version'] = $data['version'] ?? $version['version'];
        $name = 'matrice-' . (preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$version['version']) ?: $version['id']) . '.json';
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($method === 'GET') {
        $active = $matrix->active();
        jsonResponse(['data' => [
            'active' => $active,
            'versions' => $matrix->versions(),
            'items' => subMatrixItems($questionnaire),
            'warnings' => $active ? SubscriptionMatrix::validate($active['data'], $questionnaire)['warnings'] : [],
        ]]);
    }
    if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);

    if (str_ends_with($path, '/activate')) {
        $matrix->activate(subRouteId());
        jsonResponse(['ok' => true]);
    }

    if (str_ends_with($path, '/import')) {
        $file = $_FILES['file'] ?? null;
        if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Fichier JSON requis.');
        }
        if ($file['size'] > SUB_MATRIX_MAX_FILE) throw new InvalidArgumentException('Fichier trop volumineux (2 Mo maximum).');
        $data = json_decode((string)file_get_contents($file['tmp_name']), true);
        if (!is_array($data)) throw new InvalidArgumentException('Fichier de matrice : JSON invalide.');
        $check = SubscriptionMatrix::validate($data, $questionnaire);
        if ($check['errors']) throw new InvalidArgumentException(implode("\n", $check['errors']));
        $name = mb_substr(basename((string)($file['name'] ?? 'matrice.json')), 0, 120);
        $id = $matrix->save($data, 'import ' . $name . ' (back-office)', $userId);
        jsonResponse(['ok' => true, 'id' => $id, 'warnings' => $check['warnings']], 201);
    }

    $input = jsonInput();
    $data = $input['data'] ?? null;
    if (!is_array($data)) throw new InvalidArgumentException('Matrice requise.');
    if (isset($input['version']) && is_string($input['version']) && trim($input['version']) !== '') $data['version'] = trim($input['version']);
    $check = SubscriptionMatrix::validate($data, $questionnaire);
    if ($check['errors']) throw new InvalidArgumentException(implode("\n", $check['errors']));
    $id = $matrix->save($data, 'back-office', $userId);
    jsonResponse(['ok' => true, 'id' => $id, 'warnings' => $check['warnings']], 201);
});
