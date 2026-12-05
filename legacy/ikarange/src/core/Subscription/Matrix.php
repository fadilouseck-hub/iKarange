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
 *
 * Spreadsheet format (Excel .xlsx or CSV, back-office import/export and the CLI importer): one sheet "Matrice" made of
 * three blocks, in any order, blank rows ignored, the title row ignored —
 *   "Paramètre | Valeur": Version, Source, Familles majorées au maximum (rules.maxSurchargedFamilies), Confidentiel
 *       (Oui/Non), "Règle <key>" for any other rules key;
 *   "Famille | Libellé": every family (also the ones no item uses: the engine names families with these labels);
 *   "Identifiant | Affection | Groupe | Règle | Famille | Niv. 3 : taux % | Niv. 2 possible | Exclusion (niv. 4) |
 *       À définir": one row per questionnaire item (bulletin order), then items unknown to the questionnaire.
 *       Affection and Groupe are informative. Règle Non = no rule for the item (its other cells are ignored; empty =
 *       Oui when a rate or a flag is filled). Famille: an id of the families block (or its label). Rate: integer
 *       0-500, "12 %" and "12,0" accepted, empty = none. Flags: Oui/O/X/1/Vrai or Non/N/0/Faux/empty, anything else is
 *       an error. Headers are matched case- and accent-insensitively, with aliases.
 * toSheetRows()/exportFile() write it, fromSheetRows()/readFile() read it (row errors name the line and the item,
 * never a value). JSON files are still read by readFile().
 */
final class SubscriptionMatrix
{
    public const SHEET_NAME = 'Matrice';
    public const SHEET_TITLE = 'Matrice médicale — données confidentielles de l\'assureur';
    /** Header of the affections block, as exported (also the editor's column labels). */
    public const SHEET_ITEM_HEADER = ['Identifiant', 'Affection', 'Groupe', 'Règle', 'Famille', 'Niv. 3 : taux %', 'Niv. 2 possible',
        'Exclusion (niv. 4)', 'À définir'];
    /** Families of the yes/no questions scored as matrix items (same as the engine's fallback families). */
    public const BOOLEAN_ITEM_FAMILIES = ['tabac' => 'lifestyle', 'alcool' => 'lifestyle', 'hospitalisation' => 'history',
        'operation' => 'history', 'grossesse' => 'gynecologie'];
    private const SECTION_GROUPS = ['lifestyle' => 'Mode de vie', 'history' => 'Antécédents'];
    private const SHEET_ITEM_COLUMNS = [
        'id' => ['Identifiant', 'Identifiant affection', 'Code affection', 'Id', 'Code'],
        'label' => ['Affection', 'Libellé affection', 'Pathologie'],
        'group' => ['Groupe', 'Question', 'Rubrique'],
        'rule' => ['Règle', 'Dans la matrice', 'Règle présente', 'Active'],
        'family' => ['Famille', 'Famille de pathologies', 'Code famille', 'Identifiant famille'],
        'level3Rate' => ['Niv. 3 : taux %', 'Taux niveau 3', 'Taux niveau 3 (%)', 'Niveau 3 taux', 'Taux niv. 3', 'Taux de niveau 3', 'Taux %', 'Taux'],
        'level2Allowed' => ['Niv. 2 possible', 'Niveau 2 possible', 'Niveau 2', 'Niv. 2'],
        'exclusion' => ['Exclusion (niv. 4)', 'Exclusion', 'Exclusion (niveau 4)', 'Niveau 4', 'Niv. 4'],
        'toDefine' => ['À définir', 'A definir', 'À définir par l\'assureur'],
    ];
    private const SHEET_FLAGS = ['level2Allowed' => 'Niv. 2 possible', 'exclusion' => 'Exclusion (niv. 4)', 'toDefine' => 'À définir'];
    private const SHEET_MAX_ERRORS = 50;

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

    /**
     * Reads, validates and imports a matrix file (Excel .xlsx, CSV or JSON) as the new active version.
     * @throws InvalidArgumentException
     */
    public function importFile(string $path, ?int $userId = null, ?string $source = null): int
    {
        return $this->save(self::readFile($path), $source ?? ('import ' . basename($path)), $userId);
    }

    /**
     * Reads a matrix file: JSON (sniffed from the content, or a .json name) or a spreadsheet (.xlsx / CSV, see the
     * format above). Not validated against the questionnaire: call validate() next.
     * @param string|null $name the uploaded file's original name
     * @param array|null $warnings receives the spreadsheet remarks (rows ignored…), value-free
     * @return array the matrix data
     * @throws InvalidArgumentException French; spreadsheet row errors joined with "\n"
     */
    public static function readFile(string $path, ?string $name = null, ?array &$warnings = null): array
    {
        $warnings = [];
        if (!is_file($path) || !is_readable($path)) throw new InvalidArgumentException('Fichier de matrice introuvable.');
        $head = (string)file_get_contents($path, false, null, 0, 512);
        $text = ltrim(str_starts_with($head, "\xEF\xBB\xBF") ? substr($head, 3) : $head);
        $ext = strtolower(pathinfo((string)($name ?: $path), PATHINFO_EXTENSION));
        if (str_starts_with($text, '{') || ($ext === 'json' && !str_starts_with($head, "PK\x03\x04"))) {
            $json = (string)file_get_contents($path);
            $data = json_decode(str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json, true);
            if (!is_array($data)) throw new InvalidArgumentException('Fichier de matrice : JSON invalide.');
            return $data;
        }
        self::requireSpreadsheet();
        $sheet = self::fromSheetRows(Spreadsheet::read($path, $name));
        if ($sheet['errors']) throw new InvalidArgumentException(implode("\n", $sheet['errors']));
        $warnings = $sheet['warnings'];
        return $sheet['data'];
    }

    /**
     * The matrix (or, when $data is null, an empty template: every questionnaire item with Règle = Non and the
     * default families) as an Excel or CSV file.
     * @param string $format 'xlsx' | 'csv'
     * @return string the file's bytes
     */
    public static function exportFile(?array $data, array $questionnaire, string $format): string
    {
        self::requireSpreadsheet();
        $sheet = self::buildSheet($data, $questionnaire);
        $rows = $sheet['rows'];
        if ($format === 'csv') return Spreadsheet::toCsv($rows);
        if ($format !== 'xlsx') throw new InvalidArgumentException('Format d\'export inconnu (xlsx ou csv).');
        $opts = ['title' => [0], 'bold' => $sheet['headers'], 'widths' => [0 => 30, 1 => 44, 2 => 30, 3 => 9, 4 => 16, 5 => 15, 6 => 15, 7 => 18, 8 => 11]];
        $lists = [];
        if ($sheet['confidentialRow'] !== null) $lists[] = 'B' . ($sheet['confidentialRow'] + 1);
        $header = $sheet['itemHeader'];
        $last = count($rows);
        if ($last > $header + 1) {
            $from = $header + 2;
            $opts['autoFilter'] = 'A' . ($header + 1) . ':I' . $last;
            // Drop-down Oui/Non on Règle and the flags, a few rows further for items added by hand.
            $lists[] = "D$from:D" . ($last + 50);
            $lists[] = "G$from:I" . ($last + 50);
        }
        $opts['lists'] = [['range' => implode(' ', $lists), 'values' => ['Oui', 'Non']]];
        return Spreadsheet::toXlsx($rows, self::SHEET_NAME, $opts);
    }

    /** The spreadsheet rows of a matrix (null = empty template), see the format above. @return list<list<string|int>> */
    public static function toSheetRows(?array $data, array $questionnaire): array
    {
        return self::buildSheet($data, $questionnaire)['rows'];
    }

    /**
     * Reads the spreadsheet rows back into the matrix data (not validated: call validate() next).
     * @param list<list<string>> $rows as returned by Spreadsheet::read()
     * @return array{data: array, errors: list<string>, warnings: list<string>} messages name the line and the item,
     *         never a value
     */
    public static function fromSheetRows(array $rows): array
    {
        self::requireSpreadsheet();
        $errors = [];
        $warnings = [];
        $params = [];
        $meta = ['version' => null, 'source' => null, 'confidential' => true];
        $rules = [];
        $families = [];
        $familyLines = [];
        $itemRows = [];
        $itemLines = [];
        $seen = ['params' => false, 'families' => false, 'items' => false];
        $state = null;
        $itemMap = [];
        $paramWords = ['parametre', 'parametres'];
        $valueWords = ['valeur', 'valeurs'];
        $familyWords = ['famille', 'familles', 'identifiant famille', 'code famille', 'id famille'];
        $familyLabelWords = ['libelle', 'libelle famille', 'nom', 'nom famille', 'intitule'];

        foreach ($rows as $index => $row) {
            $line = (int)$index + 1;
            $cells = array_map(fn($cell) => trim((string)$cell), array_values((array)$row));
            if (implode('', $cells) === '') continue;
            $first = Spreadsheet::normalizeLabel($cells[0] ?? '');
            $second = Spreadsheet::normalizeLabel($cells[1] ?? '');
            if (in_array($first, $paramWords, true) && in_array($second, $valueWords, true)) {
                $state = 'params';
                $seen['params'] = true;
                continue;
            }
            if (in_array($first, $familyWords, true) && in_array($second, $familyLabelWords, true)) {
                $state = 'families';
                $seen['families'] = true;
                continue;
            }
            $map = Spreadsheet::mapHeader($cells, self::SHEET_ITEM_COLUMNS);
            if (isset($map['id'], $map['family']) && array_intersect(['rule', 'level3Rate', 'level2Allowed', 'exclusion', 'toDefine'], array_keys($map))) {
                $state = 'items';
                $seen['items'] = true;
                $itemMap = $map;
                continue;
            }

            if ($state === 'params') {
                $key = $cells[0] ?? '';
                $value = $cells[1] ?? '';
                $normalized = Spreadsheet::normalizeLabel($key);
                $ruleKey = null;
                if (preg_match('/^r[eè]gle\s+(\S.*)$/iu', $key, $m)) {
                    $ruleKey = trim($m[1]);
                    if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,59}$/', $ruleKey)) {
                        $errors[] = "Ligne $line : nom de règle invalide (lettres, chiffres et _).";
                        continue;
                    }
                    if ($ruleKey === 'maxSurchargedFamilies') $ruleKey = null;
                }
                $param = match (true) {
                    $ruleKey !== null => 'rule:' . $ruleKey,
                    $normalized === 'version' => 'version',
                    $normalized === 'source' => 'source',
                    in_array($normalized, ['familles majorees au maximum', 'nombre maximum de familles majorees', 'max familles majorees',
                        'maxsurchargedfamilies', 'regle maxsurchargedfamilies'], true) => 'maxSurchargedFamilies',
                    in_array($normalized, ['confidentiel', 'confidential', 'donnees confidentielles'], true) => 'confidential',
                    default => null,
                };
                if ($param === null) {
                    $warnings[] = "Ligne $line : paramètre non reconnu (ignoré).";
                    continue;
                }
                if (isset($params[$param])) {
                    $errors[] = "Ligne $line : paramètre en double (déjà ligne {$params[$param]}).";
                    continue;
                }
                $params[$param] = $line;
                if ($param === 'version' || $param === 'source') {
                    if ($value !== '') $meta[$param] = $value;
                } elseif ($param === 'maxSurchargedFamilies') {
                    if ($value === '') continue;
                    $number = Spreadsheet::parseNumber($value);
                    if ($number === null || abs($number - round($number)) > 1e-9 || $number < 0 || $number > 20) {
                        $errors[] = "Ligne $line : « Familles majorées au maximum » doit être un entier de 0 à 20.";
                        continue;
                    }
                    $rules['maxSurchargedFamilies'] = (int)round($number);
                } elseif ($param === 'confidential') {
                    $flag = Spreadsheet::parseBool($value);
                    if ($flag === null) {
                        $errors[] = "Ligne $line : « Confidentiel » doit valoir Oui ou Non.";
                        continue;
                    }
                    if ($value !== '') $meta['confidential'] = $flag;
                } else {
                    $rules[substr($param, 5)] = self::sheetValue($value);
                }
                continue;
            }

            if ($state === 'families') {
                $id = mb_strtolower($cells[0] ?? '', 'UTF-8');
                $label = $cells[1] ?? '';
                if (!preg_match('/^[a-z0-9_]{1,40}$/', $id)) {
                    $errors[] = "Ligne $line : identifiant de famille invalide (minuscules, chiffres et _, 40 caractères au plus).";
                    continue;
                }
                if ($label === '') {
                    $errors[] = "Ligne $line : libellé de la famille « $id » manquant.";
                    continue;
                }
                if (isset($families[$id])) {
                    if ($families[$id] !== $label) $errors[] = "Ligne $line : famille « $id » déjà définie ligne {$familyLines[$id]} avec un autre libellé.";
                    continue;
                }
                $families[$id] = $label;
                $familyLines[$id] = $line;
                continue;
            }

            if ($state === 'items') {
                $cell = fn(string $key) => isset($itemMap[$key]) ? ($cells[$itemMap[$key]] ?? '') : '';
                $id = mb_strtolower($cell('id'), 'UTF-8');
                $filled = false;
                foreach (['rule', 'family', 'level3Rate', 'level2Allowed', 'exclusion', 'toDefine'] as $key) {
                    if ($cell($key) !== '') $filled = true;
                }
                if ($id === '') {
                    if ($filled) $errors[] = "Ligne $line : identifiant de l'affection manquant.";
                    continue;
                }
                if (!preg_match('/^[a-z0-9_]{1,60}$/', $id)) {
                    $errors[] = "Ligne $line : identifiant d'affection invalide (minuscules, chiffres et _, 60 caractères au plus).";
                    continue;
                }
                if (isset($itemLines[$id])) {
                    $errors[] = "Ligne $line : affection « $id » en double (déjà ligne {$itemLines[$id]}).";
                    continue;
                }
                $itemLines[$id] = $line;
                $where = "Ligne $line ($id)";
                $rowErrors = [];
                $rate = null;
                if ($cell('level3Rate') !== '') {
                    $number = Spreadsheet::parseNumber($cell('level3Rate'), true);
                    if ($number === null || abs($number - round($number)) > 1e-9 || $number < 0 || $number > 500) {
                        $rowErrors[] = "$where : « Niv. 3 : taux % » doit être un entier de 0 à 500.";
                    } else {
                        $rate = (int)round($number);
                    }
                }
                $flags = [];
                foreach (self::SHEET_FLAGS as $key => $label) {
                    $flag = Spreadsheet::parseBool($cell($key));
                    if ($flag === null) $rowErrors[] = "$where : « $label » doit valoir Oui ou Non.";
                    elseif ($flag) $flags[$key] = true;
                }
                // Empty Règle: a rule when a rate is entered or a flag is set (or unreadable, to report it).
                $ruleCell = $cell('rule');
                $enabled = $ruleCell === '' ? ($cell('level3Rate') !== '' || $flags || $rowErrors) : Spreadsheet::parseBool($ruleCell);
                if ($enabled === null) {
                    $rowErrors[] = "$where : « Règle » doit valoir Oui ou Non.";
                } elseif ($enabled === false) {
                    // No rule for this item: the other cells are not imported (and their errors do not block the import).
                    if ($cell('level3Rate') !== '' || $flags || $rowErrors) $warnings[] = "$where : Règle = Non, les valeurs de la ligne sont ignorées.";
                    continue;
                }
                if ($rowErrors) {
                    array_push($errors, ...$rowErrors);
                    continue;
                }
                if ($cell('family') === '') {
                    $errors[] = "$where : famille manquante.";
                    continue;
                }
                $itemRows[$id] = ['line' => $line, 'family' => $cell('family'), 'rate' => $rate, 'flags' => $flags];
            }
        }

        if (!$seen['families']) $errors[] = 'Bloc « Famille | Libellé » introuvable : partez du modèle exporté depuis le back-office.';
        if (!$seen['items']) $errors[] = 'Tableau des affections introuvable (en-tête « Identifiant | … | Famille | Niv. 3 : taux % … »).';

        // Families by id, or by label when the cell holds the label (unambiguous only).
        $byLabel = [];
        foreach ($families as $familyId => $label) $byLabel[Spreadsheet::normalizeLabel($label)][] = $familyId;
        $items = [];
        foreach ($itemRows as $id => $item) {
            $family = mb_strtolower($item['family'], 'UTF-8');
            if (!isset($families[$family])) {
                $candidates = $byLabel[Spreadsheet::normalizeLabel($item['family'])] ?? [];
                $family = count($candidates) === 1 ? $candidates[0] : null;
            }
            if ($family === null) {
                if ($seen['families']) $errors[] = "Ligne {$item['line']} ($id) : famille absente du bloc « Famille | Libellé ».";
                continue;
            }
            $rule = ['family' => $family];
            if ($item['rate'] !== null) $rule['level3Rate'] = $item['rate'];
            $items[$id] = $rule + $item['flags'];
        }

        if (count($errors) > self::SHEET_MAX_ERRORS) {
            $more = count($errors) - self::SHEET_MAX_ERRORS;
            $errors = array_slice($errors, 0, self::SHEET_MAX_ERRORS);
            $errors[] = "… et $more autre(s) erreur(s).";
        }
        $data = [
            'version' => $meta['version'],
            'source' => $meta['source'],
            'confidential' => $meta['confidential'],
            'rules' => $rules,
            'families' => $families,
            'items' => $items,
        ];
        return ['data' => $data, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Scored questionnaire items, in bulletin order: the pathology items and the yes/no questions used as matrix items.
     * @return list<array{id:string, label:string, questionId:string, questionLabel:string, section:string, defaultFamily:string}>
     */
    public static function scoredItems(array $questionnaire): array
    {
        $items = [];
        foreach (SubscriptionQuestionnaire::memberQuestions($questionnaire) as $q) {
            if (($q['kind'] ?? '') === 'pathologies') {
                foreach ($q['items'] ?? [] as $item) {
                    $items[] = ['id' => $item['id'], 'label' => $item['label'], 'questionId' => $q['id'], 'questionLabel' => $q['label'],
                        'section' => $q['section'], 'defaultFamily' => $q['id']];
                }
            } elseif (($q['kind'] ?? '') === 'boolean' && isset(self::BOOLEAN_ITEM_FAMILIES[$q['id']])) {
                $items[] = ['id' => $q['id'], 'label' => $q['label'], 'questionId' => $q['id'], 'questionLabel' => $q['label'],
                    'section' => $q['section'], 'defaultFamily' => self::BOOLEAN_ITEM_FAMILIES[$q['id']]];
            }
        }
        return $items;
    }

    /**
     * Families of a matrix without data: one per pathology question (its label), then "lifestyle" and "history".
     * @return array<string,string>
     */
    public static function defaultFamilies(array $questionnaire): array
    {
        $questions = SubscriptionQuestionnaire::memberIndex($questionnaire);
        $families = [];
        foreach (self::scoredItems($questionnaire) as $item) {
            $id = $item['defaultFamily'];
            $families[$id] ??= self::SECTION_GROUPS[$id] ?? ($questions[$id]['label'] ?? $id);
        }
        return self::orderFamilies($families, $questionnaire);
    }

    /** Families in bulletin order (pathology questions, then lifestyle and history, then the others as given). */
    private static function orderFamilies(array $families, array $questionnaire): array
    {
        $order = [];
        foreach (self::scoredItems($questionnaire) as $item) {
            if ($item['section'] === 'diseases' && $item['questionId'] === $item['defaultFamily']) $order[$item['questionId']] ??= count($order);
        }
        $order += ['lifestyle' => count($order), 'history' => count($order) + 1];
        $keys = array_keys($families);
        $position = array_flip($keys);
        usort($keys, fn($a, $b) => [$order[$a] ?? PHP_INT_MAX, $position[$a]] <=> [$order[$b] ?? PHP_INT_MAX, $position[$b]]);
        $sorted = [];
        foreach ($keys as $key) $sorted[$key] = $families[$key];
        return $sorted;
    }

    /** @return array{rows: list<list<string|int>>, headers: list<int>, itemHeader: int, confidentialRow: int|null} */
    private static function buildSheet(?array $data, array $questionnaire): array
    {
        $data ??= [];
        $families = is_array($data['families'] ?? null) && $data['families'] ? $data['families'] : self::defaultFamilies($questionnaire);
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        $rules = is_array($data['rules'] ?? null) ? $data['rules'] : [];
        $max = $rules['maxSurchargedFamilies'] ?? 2;

        $rows = [[self::SHEET_TITLE], []];
        $headers = [count($rows)];
        $rows[] = ['Paramètre', 'Valeur'];
        $rows[] = ['Version', (string)($data['version'] ?? '')];
        $rows[] = ['Source', (string)($data['source'] ?? '')];
        $rows[] = ['Familles majorées au maximum', is_numeric($max) ? (int)$max : 2];
        $confidentialRow = count($rows);
        $rows[] = ['Confidentiel', ($data['confidential'] ?? true) ? 'Oui' : 'Non'];
        foreach ($rules as $key => $value) {
            if ($key !== 'maxSurchargedFamilies') $rows[] = ['Règle ' . $key, self::sheetScalar($value)];
        }
        $rows[] = [];
        $headers[] = count($rows);
        $rows[] = ['Famille', 'Libellé'];
        foreach (self::orderFamilies($families, $questionnaire) as $id => $label) $rows[] = [(string)$id, (string)$label];
        $rows[] = [];
        $itemHeader = count($rows);
        $headers[] = $itemHeader;
        $rows[] = self::SHEET_ITEM_HEADER;
        $known = [];
        foreach (self::scoredItems($questionnaire) as $item) {
            $known[$item['id']] = true;
            $group = $item['section'] === 'diseases' ? $item['questionLabel'] : (self::SECTION_GROUPS[$item['section']] ?? $item['section']);
            $rule = $items[$item['id']] ?? null;
            $rows[] = self::sheetItemRow($item['id'], $item['label'], $group, is_array($rule) ? $rule : null, $item['defaultFamily']);
        }
        foreach ($items as $id => $rule) {
            if (!isset($known[$id])) $rows[] = self::sheetItemRow((string)$id, '', 'Hors questionnaire', is_array($rule) ? $rule : [], '');
        }
        return ['rows' => $rows, 'headers' => $headers, 'itemHeader' => $itemHeader, 'confidentialRow' => $confidentialRow];
    }

    private static function sheetItemRow(string $id, string $label, string $group, ?array $rule, string $defaultFamily): array
    {
        if ($rule === null) return [$id, $label, $group, 'Non', $defaultFamily, '', '', '', ''];
        $rate = $rule['level3Rate'] ?? null;
        $row = [$id, $label, $group, 'Oui', (string)($rule['family'] ?? ''), is_numeric($rate) ? (int)$rate : ''];
        foreach (array_keys(self::SHEET_FLAGS) as $flag) $row[] = !empty($rule[$flag]) ? 'Oui' : 'Non';
        return $row;
    }

    /** A rules value as a cell: numbers as numbers, booleans Oui/Non, arrays as JSON. */
    private static function sheetScalar(mixed $value): string|int|float
    {
        if (is_int($value) || is_float($value)) return $value;
        if (is_bool($value)) return $value ? 'Oui' : 'Non';
        if ($value === null) return '';
        if (is_array($value)) return (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return (string)$value;
    }

    /** Inverse of sheetScalar() for "Règle <key>" rows. */
    private static function sheetValue(string $value): mixed
    {
        if ($value === '') return null;
        if (preg_match('/^-?\d{1,15}$/', $value)) return (int)$value;
        if (preg_match('/^-?\d+([.,]\d+)?$/', $value)) return (float)str_replace(',', '.', $value);
        $flag = Spreadsheet::parseBool($value);
        if ($flag !== null) return $flag;
        if (($value[0] === '[' || $value[0] === '{') && is_array($decoded = json_decode($value, true))) return $decoded;
        return $value;
    }

    /** Spreadsheet.php is loaded only when a spreadsheet is read or written (not by autoload.php: the mobile API never needs it). */
    private static function requireSpreadsheet(): void
    {
        if (class_exists('Spreadsheet', false)) return;
        $file = dirname(__DIR__) . '/Spreadsheet.php';
        if (!is_file($file)) throw new InvalidArgumentException('Import/export Excel indisponible sur ce serveur (src/core/Spreadsheet.php manquant).');
        require_once $file;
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
