<?php

/**
 * The insurer's CONFIDENTIAL underwriting matrix (DESIGN §2, §7): rates, levels and exclusions per questionnaire item.
 * Staff with the "souscriptions" permission only; never sent to the apps. Every save is a new version that becomes
 * the active one (older versions can be re-activated).
 *
 * GET  /api/baremes-cotation/matrix               → {data: {active|null, versions, items, warnings}}
 *        items: the questionnaire's scored items [{id, label, questionId, questionLabel, section, defaultFamily}]
 * POST /api/baremes-cotation/matrix               {data: matrix, version?} → new active version {ok, id, warnings}
 * POST /api/baremes-cotation/matrix/import        multipart "file": Excel (.xlsx) or CSV in the spreadsheet format of
 *        SubscriptionMatrix (a JSON file in the format below is still accepted) → {ok, id, warnings}; 422 with the row
 *        errors (line + item, never a value) joined by "\n"
 * GET  /api/baremes-cotation/matrix/export?format=xlsx|csv|json&id=
 *        file of a version (default: the active one; format default xlsx). Without any version (no id, no active
 *        matrix), xlsx/csv return the empty template (every questionnaire item, Règle = Non) and json 404.
 * POST /api/baremes-cotation/matrix/{id}/activate → {ok}
 *
 * JSON format: {"version", "source", "rules": {"maxSurchargedFamilies": 2}, "families": {"coeur": "Cœur", …},
 *               "items": {"<item id>": {"family", "level3Rate", "level2Allowed", "exclusion", "toDefine"}}}
 */

require __DIR__ . '/../souscriptions/_guard.php';

const SUB_MATRIX_MAX_FILE = 2 * 1024 * 1024;

subTry(function () use ($userId) {
    $matrix = subService()->matrix();
    $questionnaire = SubscriptionQuestionnaire::load();
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $method = requestMethod();

    if ($method === 'GET' && str_ends_with($path, '/export')) {
        $format = strtolower(trim((string)($_GET['format'] ?? 'xlsx')));
        if (!in_array($format, ['xlsx', 'csv', 'json'], true)) throw new InvalidArgumentException('Format d\'export inconnu (xlsx, csv ou json).');
        $id = (int)($_GET['id'] ?? 0);
        $version = $id ? $matrix->version($id) : $matrix->active();
        if (!$version && ($id || $format === 'json')) jsonResponse(['error' => $id ? 'Version de matrice introuvable' : 'Aucune matrice à exporter'], 404);
        if ($version) {
            $data = $version['data'];
            $data['version'] = $data['version'] ?? $version['version'];
            $name = 'matrice-' . (preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$version['version']) ?: $version['id']);
        } else {
            $data = null;
            $name = 'matrice-modele';
        }
        if ($format === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . $name . '.json"');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $bytes = SubscriptionMatrix::exportFile($data, $questionnaire, $format);
        Spreadsheet::send($bytes, $name . '.' . $format);
    }

    if ($method === 'GET') {
        $active = $matrix->active();
        jsonResponse(['data' => [
            'active' => $active,
            'versions' => $matrix->versions(),
            'items' => SubscriptionMatrix::scoredItems($questionnaire),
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
        $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new InvalidArgumentException('Fichier trop volumineux (2 Mo maximum).');
        if (!$file || $error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new InvalidArgumentException('Fichier Excel (.xlsx) ou CSV requis.');
        }
        if ($file['size'] > SUB_MATRIX_MAX_FILE) throw new InvalidArgumentException('Fichier trop volumineux (2 Mo maximum).');
        $name = mb_substr(basename((string)($file['name'] ?? 'matrice.xlsx')), 0, 120);
        $sheetWarnings = [];
        $data = SubscriptionMatrix::readFile($file['tmp_name'], $name, $sheetWarnings);
        $check = SubscriptionMatrix::validate($data, $questionnaire);
        if ($check['errors']) throw new InvalidArgumentException(implode("\n", $check['errors']));
        $id = $matrix->save($data, 'import ' . $name . ' (back-office)', $userId);
        jsonResponse(['ok' => true, 'id' => $id, 'warnings' => array_merge($sheetWarnings, $check['warnings'])], 201);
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
