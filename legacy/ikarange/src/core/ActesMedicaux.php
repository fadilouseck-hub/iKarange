<?php

/**
 * Nomenclature of medical acts (table actes_medicaux): one line per act of the organization with its type of care
 * (prises_en_charge.type_acte), an optional maternité sub-type and its tariff in FCFA. The tariffs are the insurer's
 * data: they are loaded by staff (form, or an Excel / CSV file through /nomenclature-actes), never kept in the repository.
 *
 * File format (Excel .xlsx or CSV, one header row, then one act per row; header labels matched without regard to case
 * or accents, aliases accepted; the header may sit below a title, within the first 20 rows):
 *   Code | Libellé | Type d'acte | Sous-type | Tarif (FCFA) | Actif
 *   Code, Libellé, Type d'acte and Tarif are required columns; Sous-type and Actif are optional.
 *   - Code: the key of the act (upsert), letters without accents, digits, spaces and . _ - / + ( ), 30 characters at
 *     most, compared without regard to case. A code twice in the file is an error.
 *   - Type d'acte: the label or the key of a type of care ("Consultation", "analyse", "Maternité"…), plural accepted;
 *     a maternité sub-type label ("Accouchement simple") also sets the type to maternité.
 *   - Tarif: whole FCFA ("12 500", "12500", "12.500", "12 500 F"); empty = no tariff (0: nothing is prefilled).
 *     Decimals ("12,5") and negative values are refused.
 *   - Actif: Oui / Non (empty or no column: new acts active, existing ones unchanged).
 * Import = preview (counts, row errors, sample of changes) then apply, in one transaction, only when the file has no
 * error. Optionally, the active acts absent from the file are deactivated (never deleted: prises en charge keep their
 * snapshot of code and label).
 */
final class ActesMedicaux
{
    /** Canonical key → header labels (the first one is written by the export). */
    public const COLUMNS = [
        'code' => ['Code', 'Code acte', "Code de l'acte", 'Code de la prestation', 'Référence', 'Réf', 'Ref'],
        'libelle' => ['Libellé', "Libellé de l'acte", 'Libellé acte', 'Acte', 'Désignation', 'Intitulé', 'Prestation', 'Nom'],
        'type_acte' => ["Type d'acte", 'Type acte', 'Type', 'Type de soins', 'Catégorie', 'Famille'],
        'sous_type_acte' => ['Sous-type', "Sous-type d'acte", 'Sous type acte'],
        'montant' => ['Tarif (FCFA)', 'Tarif', 'Tarif FCFA', 'Tarif (F CFA)', 'Montant', 'Montant (FCFA)', 'Prix', 'Prix (FCFA)', 'Coût', 'Prix unitaire'],
        'actif' => ['Actif', 'Active'],
    ];
    public const REQUIRED = ['code', 'libelle', 'type_acte', 'montant'];

    public const SHEET_NAME = 'Nomenclature';
    public const MAX_CODE = 30;
    public const MAX_LIBELLE = 255;
    /** decimal(12,0) */
    public const MAX_MONTANT = 999999999999;
    /** Row errors listed at most (then "… N autre(s)"). */
    public const MAX_ERRORS = 100;

    public const CODE_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9 ._\/+()-]{0,29})$/';
    public const MSG_CODE = 'code invalide (30 caractères au plus : lettres sans accents, chiffres, espaces et . _ - / + ( ) )';

    // ── Values ──────────────────────────────────────────

    /** Trimmed, inner spaces collapsed. */
    public static function normaliseCode(string $code): string
    {
        return trim((string)preg_replace('/\s+/u', ' ', $code));
    }

    /** Key used to compare codes (the database collation ignores case). */
    public static function codeKey(string $code): string
    {
        return strtolower(self::normaliseCode($code));
    }

    /**
     * Whole FCFA amount of a cell: '' → 0; "12 500", "12500", "12.500" / "12,500" (thousands), "12500,00", "12 500 F",
     * "12 500 FCFA" → 12500; decimals, negative or non-numeric values → null.
     */
    public static function parseMontant(string $value): ?int
    {
        $s = (string)preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', '', $value);
        $s = (string)preg_replace('/(?:f\.?cfa|fcfa|xof|cfa|f)$/i', '', $s);
        if ($s === '') return trim($value) === '' ? 0 : null;
        if (preg_match('/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})*$/', $s)) {
            $s = str_replace(['.', ','], '', $s);
        } elseif (preg_match('/^(\d+)[.,]0+$/', $s, $m)) {
            $s = $m[1];
        }
        if (!preg_match('/^\d{1,12}$/', $s)) return null;
        $n = (int)$s;
        return $n <= self::MAX_MONTANT ? $n : null;
    }

    /** Type of care from a cell (key, label, plural, or a maternité sub-type) → [type, sous-type|''], or null. */
    public static function typeFromCell(string $value): ?array
    {
        $n = Spreadsheet::normalizeLabel($value);
        if ($n === '') return null;
        foreach (TiersPayant::TYPES_ACTE as $key => $label) {
            foreach ([Spreadsheet::normalizeLabel($key), Spreadsheet::normalizeLabel($label)] as $candidate) {
                if ($n === $candidate || $n === $candidate . 's') return [$key, ''];
            }
        }
        $sous = self::sousTypeFromCell($value);
        return $sous ? ['maternite', $sous] : null;
    }

    /** Maternité sub-type from a cell (key or label, or the label without "Accouchement"): key, '' when empty, null when unknown. */
    public static function sousTypeFromCell(string $value): ?string
    {
        $n = Spreadsheet::normalizeLabel($value);
        if ($n === '') return '';
        foreach (TiersPayant::SOUS_TYPES_MATERNITE as $key => $label) {
            $short = trim((string)preg_replace('/^(accouchement|maternite)\s+/', '', Spreadsheet::normalizeLabel($label)));
            if (in_array($n, [Spreadsheet::normalizeLabel($key), Spreadsheet::normalizeLabel($label), $short, 'maternite ' . $short], true)) return $key;
        }
        return null;
    }

    /**
     * Checks one act (form or file row). $input: code, libelle, type_acte, sous_type_acte, montant (int or text),
     * is_active (optional). @return array{data:?array, errors:list<string>} data: code, libelle, type_acte,
     * sous_type_acte (null when none), montant (int), is_active (bool|null when not given)
     */
    public static function check(array $input): array
    {
        $errors = [];
        $code = self::normaliseCode((string)($input['code'] ?? ''));
        if ($code === '') $errors[] = 'code manquant';
        elseif (strlen($code) > self::MAX_CODE || !preg_match(self::CODE_PATTERN, $code)) $errors[] = self::MSG_CODE;

        $libelle = trim((string)preg_replace('/\s+/u', ' ', (string)($input['libelle'] ?? '')));
        if ($libelle === '') $errors[] = 'libellé manquant';
        elseif (mb_strlen($libelle) > self::MAX_LIBELLE) $errors[] = 'libellé trop long (' . self::MAX_LIBELLE . ' caractères au plus)';

        $type = null;
        $sousType = '';
        $typeIn = trim((string)($input['type_acte'] ?? ''));
        if ($typeIn === '') {
            $errors[] = "type d'acte manquant";
        } elseif (isset(TiersPayant::TYPES_ACTE[$typeIn])) {
            $type = $typeIn;
        } else {
            $found = self::typeFromCell($typeIn);
            if ($found) [$type, $sousType] = $found;
            else $errors[] = "type d'acte inconnu (valeurs possibles : " . implode(', ', TiersPayant::TYPES_ACTE) . ')';
        }

        $sousIn = trim((string)($input['sous_type_acte'] ?? ''));
        if ($sousIn !== '') {
            $sous = isset(TiersPayant::SOUS_TYPES_MATERNITE[$sousIn]) ? $sousIn : self::sousTypeFromCell($sousIn);
            if ($sous === null) {
                $errors[] = 'sous-type inconnu (valeurs possibles : ' . implode(', ', TiersPayant::SOUS_TYPES_MATERNITE) . ')';
            } elseif ($type !== null && $type !== 'maternite') {
                $errors[] = 'sous-type réservé au type Maternité';
            } elseif ($sousType !== '' && $sous !== $sousType) {
                $errors[] = "sous-type différent de celui du type d'acte";
            } else {
                $sousType = $sous;
            }
        }

        $montantIn = $input['montant'] ?? '';
        if (is_int($montantIn)) $montant = $montantIn >= 0 && $montantIn <= self::MAX_MONTANT ? $montantIn : null;
        elseif (is_float($montantIn)) $montant = $montantIn >= 0 && $montantIn <= self::MAX_MONTANT && floor($montantIn) === $montantIn ? (int)$montantIn : null;
        else $montant = self::parseMontant((string)$montantIn);
        if ($montant === null) $errors[] = 'tarif invalide (montant entier en FCFA, positif ou vide)';

        $active = $input['is_active'] ?? null;
        if ($active !== null && !is_bool($active)) {
            if (is_int($active) || in_array($active, ['0', '1'], true)) $active = (bool)(int)$active;
            else {
                $parsed = trim((string)$active) === '' ? null : Spreadsheet::parseBool((string)$active);
                if ($parsed === null && trim((string)$active) !== '') $errors[] = 'valeur « Actif » invalide (Oui ou Non)';
                $active = $parsed;
            }
        }

        if ($errors) return ['data' => null, 'errors' => $errors];
        return ['data' => [
            'code' => $code, 'libelle' => $libelle, 'type_acte' => $type, 'sous_type_acte' => $sousType !== '' ? $sousType : null,
            'montant' => $montant, 'is_active' => $active,
        ], 'errors' => []];
    }

    // ── File import ─────────────────────────────────────

    /**
     * Rows of a spreadsheet (Spreadsheet::read()) → acts. Errors name the line (and the code when readable), never
     * the tariff. @return array{records:list<array>, errors:list<string>, headerLine:int, columns:list<string>}
     * @throws InvalidArgumentException header row not found
     */
    public static function fromRows(array $rows): array
    {
        $sheet = Spreadsheet::records($rows, self::COLUMNS, self::REQUIRED);
        $records = [];
        $errors = [];
        $seen = [];
        foreach ($sheet['records'] as $record) {
            $values = $record['values'];
            $line = $record['line'];
            $check = self::check([
                'code' => $values['code'] ?? '', 'libelle' => $values['libelle'] ?? '', 'type_acte' => $values['type_acte'] ?? '',
                'sous_type_acte' => $values['sous_type_acte'] ?? '', 'montant' => $values['montant'] ?? '',
                'is_active' => array_key_exists('actif', $values) ? $values['actif'] : null,
            ]);
            $code = self::normaliseCode((string)($values['code'] ?? ''));
            $where = 'Ligne ' . $line . ($code !== '' && preg_match(self::CODE_PATTERN, $code) ? ' (code ' . $code . ')' : '');
            if ($check['errors']) {
                $errors[] = $where . ' : ' . implode(', ', $check['errors']);
                continue;
            }
            $key = self::codeKey($check['data']['code']);
            if (isset($seen[$key])) {
                $errors[] = $where . ' : code déjà présent à la ligne ' . $seen[$key];
                continue;
            }
            $seen[$key] = $line;
            $records[] = $check['data'] + ['line' => $line];
        }
        return ['records' => $records, 'errors' => $errors, 'headerLine' => $sheet['headerLine'], 'columns' => array_keys($sheet['columns'])];
    }

    /**
     * What importing $records would change: acts to create, acts to update (with the changed fields), unchanged count
     * and, when $deactivateMissing, the active acts absent from the file.
     * @return array{create:list<array>, update:list<array>, unchanged:int, deactivate:list<array>}
     */
    public static function plan(PDO $pdo, int $orgId, array $records, bool $deactivateMissing = false): array
    {
        $stmt = $pdo->prepare('SELECT id, code, libelle, type_acte, sous_type_acte, montant, is_active FROM actes_medicaux WHERE org_id = ?');
        $stmt->execute([$orgId]);
        $existing = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) $existing[self::codeKey($row['code'])] = $row;

        $plan = ['create' => [], 'update' => [], 'unchanged' => 0, 'deactivate' => []];
        $inFile = [];
        foreach ($records as $r) {
            $key = self::codeKey($r['code']);
            $inFile[$key] = true;
            $old = $existing[$key] ?? null;
            if ($old === null) {
                $plan['create'][] = $r + ['is_active_final' => $r['is_active'] ?? true];
                continue;
            }
            $changes = [];
            if ($old['code'] !== $r['code']) $changes[] = 'code';
            if ($old['libelle'] !== $r['libelle']) $changes[] = 'libellé';
            if ($old['type_acte'] !== $r['type_acte']) $changes[] = "type d'acte";
            if ((string)$old['sous_type_acte'] !== (string)$r['sous_type_acte']) $changes[] = 'sous-type';
            if ((int)$old['montant'] !== (int)$r['montant']) $changes[] = 'tarif';
            $active = $r['is_active'] ?? ((int)$old['is_active'] === 1);
            if ((int)$old['is_active'] !== (int)$active) $changes[] = $active ? 'réactivé' : 'désactivé';
            if ($changes) $plan['update'][] = $r + ['id' => (int)$old['id'], 'is_active_final' => $active, 'changes' => $changes];
            else $plan['unchanged']++;
        }
        if ($deactivateMissing) {
            foreach ($existing as $key => $row) {
                if (!isset($inFile[$key]) && (int)$row['is_active'] === 1) {
                    $plan['deactivate'][] = ['id' => (int)$row['id'], 'code' => $row['code'], 'libelle' => $row['libelle']];
                }
            }
        }
        return $plan;
    }

    /** Applies a plan in one transaction. @return array{nouveaux:int, modifies:int, desactives:int} */
    public static function apply(PDO $pdo, int $orgId, array $plan): array
    {
        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO actes_medicaux (org_id, code, libelle, type_acte, sous_type_acte, montant, is_active) VALUES (?, ?, ?, ?, ?, ?, ?)');
            foreach ($plan['create'] as $r) {
                $insert->execute([$orgId, $r['code'], $r['libelle'], $r['type_acte'], $r['sous_type_acte'], $r['montant'], $r['is_active_final'] ? 1 : 0]);
            }
            $update = $pdo->prepare('UPDATE actes_medicaux SET code = ?, libelle = ?, type_acte = ?, sous_type_acte = ?, montant = ?, is_active = ? WHERE id = ? AND org_id = ?');
            foreach ($plan['update'] as $r) {
                $update->execute([$r['code'], $r['libelle'], $r['type_acte'], $r['sous_type_acte'], $r['montant'], $r['is_active_final'] ? 1 : 0, $r['id'], $orgId]);
            }
            $deactivate = $pdo->prepare('UPDATE actes_medicaux SET is_active = 0 WHERE id = ? AND org_id = ?');
            foreach ($plan['deactivate'] as $r) $deactivate->execute([$r['id'], $orgId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['nouveaux' => count($plan['create']), 'modifies' => count($plan['update']), 'desactives' => count($plan['deactivate'])];
    }

    // ── Test acts ───────────────────────────────────────

    /**
     * Code prefix of the fictional acts (database/samples/actes-test.csv) loaded until the insurer's list arrives:
     * deactivateTestCodes() switches them off once the real list is imported (never deleted: prises en charge keep
     * their snapshot of code and label).
     */
    public const TEST_PREFIX = 'TEST-';

    /** Number of active acts whose code starts with TEST_PREFIX (any case). */
    public static function activeTestCount(PDO $pdo, int $orgId): int
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM actes_medicaux WHERE org_id = ? AND is_active = 1 AND UPPER(code) LIKE ?');
        $stmt->execute([$orgId, self::TEST_PREFIX . '%']);
        return (int)$stmt->fetchColumn();
    }

    /** Deactivates every active act whose code starts with TEST_PREFIX (any case). @return int acts deactivated */
    public static function deactivateTestCodes(PDO $pdo, int $orgId): int
    {
        $stmt = $pdo->prepare('UPDATE actes_medicaux SET is_active = 0 WHERE org_id = ? AND is_active = 1 AND UPPER(code) LIKE ?');
        $stmt->execute([$orgId, self::TEST_PREFIX . '%']);
        return $stmt->rowCount();
    }

    /** Errors capped at MAX_ERRORS, then "… N autre(s) erreur(s)". */
    public static function capErrors(array $errors): array
    {
        if (count($errors) <= self::MAX_ERRORS) return $errors;
        $rest = count($errors) - self::MAX_ERRORS;
        return [...array_slice($errors, 0, self::MAX_ERRORS), '… ' . $rest . ' autre(s) erreur(s)'];
    }

    // ── Export ──────────────────────────────────────────

    /** Official header of the file. */
    public static function header(): array
    {
        return array_map(fn(array $labels) => $labels[0], self::COLUMNS);
    }

    /** Header + one row per act of the organization (type order, then code). @return list<list<mixed>> */
    public static function exportRows(PDO $pdo, int $orgId): array
    {
        $stmt = $pdo->prepare('SELECT code, libelle, type_acte, sous_type_acte, montant, is_active FROM actes_medicaux WHERE org_id = ? ORDER BY code');
        $stmt->execute([$orgId]);
        $acts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $order = array_flip(array_keys(TiersPayant::TYPES_ACTE));
        usort($acts, fn($a, $b) => [($order[$a['type_acte']] ?? 99), strtolower($a['code'])] <=> [($order[$b['type_acte']] ?? 99), strtolower($b['code'])]);
        $rows = [array_values(self::header())];
        foreach ($acts as $a) {
            $rows[] = [$a['code'], $a['libelle'], TiersPayant::typeLabel($a['type_acte']),
                $a['sous_type_acte'] ? TiersPayant::sousTypeLabel($a['sous_type_acte']) : '', (int)$a['montant'], (int)$a['is_active'] === 1];
        }
        return $rows;
    }

    /** .xlsx bytes of rows (bold frozen header, filter, drop-down lists for type, sub-type and Actif). */
    public static function toXlsx(array $rows): string
    {
        $last = max(2, count($rows) + 500);
        return Spreadsheet::toXlsx($rows, self::SHEET_NAME, [
            'bold' => [0], 'freeze' => 1, 'autoFilter' => 'A1:F' . max(2, count($rows)),
            'widths' => [0 => 14, 1 => 52, 2 => 18, 3 => 24, 4 => 14, 5 => 8],
            'lists' => [
                ['range' => 'C2:C' . $last, 'values' => array_values(TiersPayant::TYPES_ACTE)],
                ['range' => 'D2:D' . $last, 'values' => array_values(TiersPayant::SOUS_TYPES_MATERNITE)],
                ['range' => 'F2:F' . $last, 'values' => ['Oui', 'Non']],
            ],
        ]);
    }
}
