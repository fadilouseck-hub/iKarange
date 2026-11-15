<?php

/**
 * The insurer's CONFIDENTIAL underwriting matrix (sub_matrix), versioned per organization: saving creates a new
 * version and makes it the only active one. Never sent to the apps, never committed.
 *
 * Data format (same as config/subscription/matrix.local.json):
 *   {"version": "…", "source": "…", "rules": {"maxSurchargedFamilies": 2},
 *    "families": {"coeur": "Cœur", …, "lifestyle": "Mode de vie", "history": "Antécédents"},
 *    "items": {"<questionnaire item id>": {"family": "coeur", "level3Rate": 20, "level2Allowed": true,
 *              "exclusion": true, "toDefine": true}, …}}
 */
final class SubscriptionMatrix
{
    public function __construct(private PDO $pdo, private int $orgId) {}

    /** The active version: {id, version, data, source, createdAt, createdBy}, or null when no matrix is loaded. */
    public function active(): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_matrix WHERE org_id = ? AND is_active = 1 ORDER BY id DESC LIMIT 1');
        $stmt->execute([$this->orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->map($row, true) : null;
    }

    /** The active matrix data, or null. */
    public function activeData(): ?array
    {
        return $this->active()['data'] ?? null;
    }

    /** Every version, newest first, without the data. */
    public function versions(): array
    {
        $stmt = $this->pdo->prepare('SELECT id, org_id, version, is_active, source, created_by, created_at, JSON_LENGTH(data, \'$.items\') AS items FROM sub_matrix WHERE org_id = ? ORDER BY id DESC');
        $stmt->execute([$this->orgId]);
        return array_map(fn($row) => $this->map($row, false) + ['items' => (int)$row['items']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** One version with its data (for export / comparison), or null. */
    public function version(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_matrix WHERE org_id = ? AND id = ?');
        $stmt->execute([$this->orgId, $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->map($row, true) : null;
    }

    /**
     * Validates and stores a new active version. Returns the new id.
     * @throws InvalidArgumentException with every validation error (joined)
     */
    public function save(array $data, string $source, ?int $userId = null): int
    {
        $check = self::validate($data);
        if ($check['errors']) throw new InvalidArgumentException(implode("\n", $check['errors']));
        $data = $check['data'];
        $version = mb_substr(trim((string)($data['version'] ?? '')) ?: 'V-' . date('Y-m-d-His'), 0, 60);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE sub_matrix SET is_active = 0 WHERE org_id = ?')->execute([$this->orgId]);
            $this->pdo->prepare('INSERT INTO sub_matrix (org_id, version, data, is_active, source, created_by) VALUES (?, ?, ?, 1, ?, ?)')
                ->execute([$this->orgId, $version, SubSupport::json($data), mb_substr($source, 0, 255), $userId]);
            $id = (int)$this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Makes an older version active again. */
    public function activate(int $id): void
    {
        if (!$this->version($id)) throw new InvalidArgumentException('Version de matrice introuvable.');
        $this->pdo->beginTransaction();
        $this->pdo->prepare('UPDATE sub_matrix SET is_active = (id = ?) WHERE org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->commit();
    }

    /** Reads, validates and imports a matrix JSON file as the new active version. @throws InvalidArgumentException */
    public function importFile(string $path, ?int $userId = null, ?string $source = null): int
    {
        if (!is_file($path) || !is_readable($path)) throw new InvalidArgumentException('Fichier de matrice introuvable.');
        $data = json_decode((string)file_get_contents($path), true);
        if (!is_array($data)) throw new InvalidArgumentException('Fichier de matrice : JSON invalide.');
        return $this->save($data, $source ?? ('import ' . basename($path)), $userId);
    }

    /**
     * Structural validation (no business values are checked against anything).
     * @param array|null $questionnaire when given, items unknown to the questionnaire and questionnaire items missing
     *                                  from the matrix are reported as warnings
     * @return array{errors: list<string>, warnings: list<string>, data: array} data = normalized matrix
     */
    public static function validate(array $data, ?array $questionnaire = null): array
    {
        $errors = [];
        $warnings = [];
        $families = $data['families'] ?? null;
        $items = $data['items'] ?? null;
        if (!is_array($families) || !$families) $errors[] = 'Matrice : « families » manquant (identifiant → libellé).';
        if (!is_array($items) || !$items) $errors[] = 'Matrice : « items » manquant (affection → règle).';
        if ($errors) return ['errors' => $errors, 'warnings' => $warnings, 'data' => $data];

        $normalizedFamilies = [];
        foreach ($families as $id => $label) {
            if (!is_string($id) || !preg_match('/^[a-z0-9_]{1,40}$/', $id) || !is_string($label) || trim($label) === '') {
                $errors[] = "Famille invalide : « $id ».";
                continue;
            }
            $normalizedFamilies[$id] = trim($label);
        }
        $normalizedItems = [];
        foreach ($items as $id => $rule) {
            if (!is_string($id) || !preg_match('/^[a-z0-9_]{1,60}$/', $id) || !is_array($rule)) {
                $errors[] = "Affection invalide : « $id ».";
                continue;
            }
            $family = (string)($rule['family'] ?? '');
            if (!isset($normalizedFamilies[$family])) {
                $errors[] = "Affection « $id » : famille inconnue « $family ».";
                continue;
            }
            $clean = ['family' => $family];
            if (array_key_exists('level3Rate', $rule) && $rule['level3Rate'] !== null) {
                if (!is_numeric($rule['level3Rate']) || (int)$rule['level3Rate'] != $rule['level3Rate'] || (int)$rule['level3Rate'] < 0 || (int)$rule['level3Rate'] > 500) {
                    $errors[] = "Affection « $id » : taux de niveau 3 invalide (entier de 0 à 500).";
                    continue;
                }
                $clean['level3Rate'] = (int)$rule['level3Rate'];
            }
            foreach (['level2Allowed', 'exclusion', 'toDefine'] as $flag) {
                if (!empty($rule[$flag])) $clean[$flag] = true;
            }
            if (!isset($clean['level3Rate']) && empty($clean['exclusion']) && empty($clean['toDefine']) && empty($clean['level2Allowed'])) {
                $warnings[] = "Affection « $id » : aucune valeur (traitée comme « à évaluer »).";
            }
            $normalizedItems[$id] = $clean;
        }
        $rules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
        $maxFamilies = $rules['maxSurchargedFamilies'] ?? 2;
        if (!is_numeric($maxFamilies) || (int)$maxFamilies < 0 || (int)$maxFamilies > 20) {
            $errors[] = 'Règle maxSurchargedFamilies invalide.';
            $maxFamilies = 2;
        }

        if ($questionnaire !== null) {
            $known = [];
            foreach (SubscriptionQuestionnaire::memberQuestions($questionnaire) as $q) {
                if (($q['kind'] ?? '') === 'pathologies') {
                    foreach ($q['items'] ?? [] as $item) $known[$item['id']] = true;
                } elseif (($q['kind'] ?? '') === 'boolean') {
                    $known[$q['id']] = true;
                }
            }
            foreach ($normalizedItems as $id => $_) {
                if (!isset($known[$id])) $warnings[] = "Affection « $id » absente du questionnaire (ignorée).";
            }
            foreach (SubscriptionQuestionnaire::memberQuestions($questionnaire) as $q) {
                foreach (($q['kind'] ?? '') === 'pathologies' ? $q['items'] ?? [] : [] as $item) {
                    if (!isset($normalizedItems[$item['id']])) $warnings[] = "Affection « {$item['id']} » sans règle dans la matrice (étude par l'assureur).";
                }
            }
        }

        $normalized = [
            'version' => isset($data['version']) ? mb_substr((string)$data['version'], 0, 60) : null,
            'source' => isset($data['source']) ? mb_substr((string)$data['source'], 0, 255) : null,
            'confidential' => (bool)($data['confidential'] ?? true),
            'rules' => ['maxSurchargedFamilies' => (int)$maxFamilies] + $rules,
            'families' => $normalizedFamilies,
            'items' => $normalizedItems,
        ];
        return ['errors' => $errors, 'warnings' => $warnings, 'data' => $normalized];
    }

    private function map(array $row, bool $withData): array
    {
        $out = [
            'id' => (int)$row['id'],
            'version' => $row['version'],
            'isActive' => (bool)$row['is_active'],
            'source' => $row['source'],
            'createdBy' => $row['created_by'] !== null ? (int)$row['created_by'] : null,
            'createdAt' => $row['created_at'],
        ];
        if ($withData) $out['data'] = SubSupport::decode($row['data']);
        return $out;
    }
}
