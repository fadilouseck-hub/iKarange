<?php

require_once __DIR__ . '/ActesMedicaux.php'; // parseMontant(), normaliseCode(), codeKey(): same cell rules as the acts

/**
 * Medication catalogue (table medicaments): one line per medication of the organization with its unit price in FCFA,
 * used by the ordonnances (prescription lines, price check at the pharmacy). The prices are the insurer's data: they
 * are loaded by staff (form, or an Excel / CSV file through /medicaments), never kept in the repository.
 *
 * File format (Excel .xlsx or CSV, one header row, then one medication per row; header labels matched without regard to
 * case or accents, aliases accepted; the header may sit below a title, within the first 20 rows):
 *   Code | Nom | DCI | Forme | Dosage | Conditionnement | Famille | Prix (FCFA) | Actif
 *   Nom and Prix are required columns; the others are optional. The insurer's own list is accepted as it is:
 *   "Famille d'actes | NOART | LIBART | P. PUBLIC | Nomenclature" (NOART = Code, LIBART = Nom, P. PUBLIC = Prix,
 *   Famille d'actes = Famille; unknown columns such as Nomenclature, and empty columns, are ignored).
 *   - Famille: product family, e.g. "PPH - Pharmacie", "SVAC - Vaccins", "PCONT - Contraceptif" (60 characters at most).
 *   - A row whose name starts with "Total" and has no family is a total line: skipped and counted (ignores).
 *   - Code: the key of the medication (upsert), letters without accents, digits, spaces and . _ - / + ( ), 40
 *     characters at most, compared without regard to case. Empty (or no Code column): the medication is matched by its
 *     name + dosage + form + packaging (compared without case, accents or spaces); a new one gets the next free code
 *     MED-00001, MED-00002… of the organization.
 *   - Prix: whole FCFA ("1 250", "1250", "1.250", "1 250 F"); empty = no price (0: the pharmacy enters it).
 *     Decimals and negative values are refused.
 *   - Actif: Oui / Non (empty or no column: new medications active, existing ones unchanged).
 * Import = preview (counts, row errors, sample of changes) then apply, in one transaction, only when the file has no
 * error. Optionally, the active medications absent from the file are deactivated (never deleted: the ordonnances keep
 * their snapshot of the name and price).
 *
 * Why the packaging is part of the match: presentations of one medicine (box of 8 / box of 16) are distinct products
 * with distinct prices; without it, a file without codes listing both would be refused as duplicates.
 */
final class Medicaments
{
    /** Canonical key → header labels (the first one is written by the export). */
    public const COLUMNS = [
        'code' => ['Code', 'Code médicament', 'Code produit', 'Référence', 'Réf', 'Ref', 'Code CIP', 'CIP', 'NOART', 'No art', 'N° article', 'Code article'],
        'nom' => ['Nom', 'Désignation', 'Nom commercial', 'Médicament', 'Libellé', 'Produit', 'Spécialité', 'Dénomination', 'Nom du médicament',
                  'LIBART', 'Libellé article'],
        'dci' => ['DCI', 'Molécule', 'Principe actif', 'Dénomination commune', 'Dénomination commune internationale'],
        'forme' => ['Forme', 'Forme galénique', 'Forme pharmaceutique'],
        'dosage' => ['Dosage', 'Concentration'],
        'conditionnement' => ['Conditionnement', 'Présentation', 'Boîte'],
        'famille' => ['Famille', "Famille d'actes", 'Famille de produits', 'Catégorie'],
        'prix' => ['Prix (FCFA)', 'Prix', 'Prix FCFA', 'Prix (F CFA)', 'Prix unitaire', 'Prix unitaire (FCFA)', 'Prix public', 'Prix de vente', 'PU', 'Tarif', 'Tarif (FCFA)', 'Montant',
                   'P. PUBLIC', 'P public', 'Prix public (FCFA)'],
        'actif' => ['Actif', 'Active'],
    ];
    public const REQUIRED = ['nom', 'prix'];

    public const SHEET_NAME = 'Médicaments';
    public const MAX_CODE = 40;
    public const MAX_NOM = 255;
    public const MAX_DCI = 255;
    /** forme, dosage, conditionnement: varchar(100) */
    public const MAX_DETAIL = 100;
    public const MAX_FAMILLE = 60;
    public const MAX_PRIX = ActesMedicaux::MAX_MONTANT;
    public const MAX_ERRORS = ActesMedicaux::MAX_ERRORS;

    /** Generated codes: MED-00001, MED-00002… (next free number of the organization). */
    public const CODE_PREFIX = 'MED-';
    public const CODE_DIGITS = 5;

    public const CODE_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9 ._\/+()-]{0,39})$/';
    public const MSG_CODE = 'code invalide (40 caractères au plus : lettres sans accents, chiffres, espaces et . _ - / + ( ) )';

    // ── Values ──────────────────────────────────────────

    /** Trimmed text with inner spaces collapsed ('' when empty or not a scalar, e.g. an array sent instead of a text). */
    public static function clean(mixed $value): string
    {
        if (!is_scalar($value)) return '';
        return trim((string)preg_replace('/\s+/u', ' ', (string)$value));
    }

    /** Optional columns that tell two presentations of a medicine apart (with the name). */
    public const IDENTITY_PARTS = ['dosage', 'forme', 'conditionnement'];

    /**
     * Key of a medication without code: name + dosage + form + packaging, without case, accents or spaces. $parts: the
     * columns compared (a file without the Conditionnement column matches on name + dosage + form only).
     */
    public static function identityKey(string $nom, ?string $dosage, ?string $forme, ?string $conditionnement, array $parts = self::IDENTITY_PARTS): string
    {
        $part = fn(?string $v) => str_replace(' ', '', Spreadsheet::normalizeLabel((string)$v));
        $values = ['dosage' => $dosage, 'forme' => $forme, 'conditionnement' => $conditionnement];
        $key = $part($nom);
        foreach (self::IDENTITY_PARTS as $p) $key .= '|' . (in_array($p, $parts, true) ? $part($values[$p]) : '*');
        return $key;
    }

    /** "Paracétamol 500 mg, comprimé (boîte de 16)": the text of a prescription line (snapshot), 255 characters at most. */
    public static function libelle(array $m): string
    {
        $text = self::clean(trim(($m['nom'] ?? '') . ' ' . ($m['dosage'] ?? '')));
        if (self::clean($m['forme'] ?? '') !== '') $text .= ', ' . self::clean($m['forme']);
        if (self::clean($m['conditionnement'] ?? '') !== '') $text .= ' (' . self::clean($m['conditionnement']) . ')';
        return mb_substr($text, 0, 255);
    }

    /** Generated code number N → "MED-0000N". */
    public static function generatedCode(int $n): string
    {
        return self::CODE_PREFIX . str_pad((string)$n, self::CODE_DIGITS, '0', STR_PAD_LEFT);
    }

    /** Number of a generated code ("med-00012" → 12), null for any other code. */
    public static function generatedNumber(string $code): ?int
    {
        return preg_match('/^' . preg_quote(self::CODE_PREFIX, '/') . '(\d{1,9})$/i', trim($code), $m) ? (int)$m[1] : null;
    }

    /** Next free generated number of the organization (after MED-… codes of the database and of $alsoTaken). */
    public static function nextNumber(PDO $pdo, int $orgId, array $alsoTaken = []): int
    {
        $stmt = $pdo->prepare('SELECT code FROM medicaments WHERE org_id = ? AND code LIKE ?');
        $stmt->execute([$orgId, self::CODE_PREFIX . '%']);
        $max = 0;
        foreach ([...$stmt->fetchAll(PDO::FETCH_COLUMN), ...$alsoTaken] as $code) {
            $n = self::generatedNumber((string)$code);
            if ($n !== null && $n > $max) $max = $n;
        }
        return $max + 1;
    }

    /**
     * Checks one medication (form or file row). $input: code ('' = to generate), nom, dci, forme, dosage, conditionnement,
     * famille, prix (int or text), is_active (optional).
     * @return array{data:?array, errors:list<string>} data: code ('' when none), nom, dci|null, forme|null, dosage|null,
     *   conditionnement|null, famille|null, prix (int), is_active (bool|null when not given)
     */
    public static function check(array $input): array
    {
        $errors = [];
        $code = ActesMedicaux::normaliseCode((string)($input['code'] ?? ''));
        if ($code !== '' && (strlen($code) > self::MAX_CODE || !preg_match(self::CODE_PATTERN, $code))) $errors[] = self::MSG_CODE;

        $nom = self::clean($input['nom'] ?? '');
        if ($nom === '') $errors[] = 'nom manquant';
        elseif (mb_strlen($nom) > self::MAX_NOM) $errors[] = 'nom trop long (' . self::MAX_NOM . ' caractères au plus)';

        $details = [];
        foreach (['dci' => [self::MAX_DCI, 'DCI'], 'forme' => [self::MAX_DETAIL, 'forme'], 'dosage' => [self::MAX_DETAIL, 'dosage'],
                     'conditionnement' => [self::MAX_DETAIL, 'conditionnement'], 'famille' => [self::MAX_FAMILLE, 'famille']] as $key => [$max, $label]) {
            $value = self::clean($input[$key] ?? '');
            if (mb_strlen($value) > $max) $errors[] = "$label trop long ($max caractères au plus)";
            $details[$key] = $value !== '' ? $value : null;
        }

        $prixIn = $input['prix'] ?? '';
        if (is_int($prixIn)) $prix = $prixIn >= 0 && $prixIn <= self::MAX_PRIX ? $prixIn : null;
        elseif (is_float($prixIn)) $prix = $prixIn >= 0 && $prixIn <= self::MAX_PRIX && floor($prixIn) === $prixIn ? (int)$prixIn : null;
        elseif ($prixIn === null) $prix = 0;
        else $prix = ActesMedicaux::parseMontant((string)$prixIn);
        if ($prix === null) $errors[] = 'prix invalide (montant entier en FCFA, positif ou vide)';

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
        return ['data' => ['code' => $code, 'nom' => $nom] + $details + ['prix' => $prix, 'is_active' => $active], 'errors' => []];
    }

    // ── File import ─────────────────────────────────────

    /**
     * Rows of a spreadsheet (Spreadsheet::read()) → medications. Errors name the line (and the code when readable),
     * never the price. Two rows for the same medication (same code, or same name / dosage / form / packaging when one
     * of them has no code) are an error. columns: the canonical columns the file has (pass them to plan()).
     * @return array{records:list<array>, errors:list<string>, headerLine:int, columns:list<string>, skipped:int}
     * @throws InvalidArgumentException header row not found
     */
    public static function fromRows(array $rows): array
    {
        $sheet = Spreadsheet::records($rows, self::COLUMNS, self::REQUIRED);
        $parts = array_values(array_intersect(self::IDENTITY_PARTS, array_keys($sheet['columns'])));
        $records = [];
        $errors = [];
        $seenCode = [];
        $seenIdentity = []; // identity → [line, hasCode]
        $skipped = 0;
        foreach ($sheet['records'] as $record) {
            $values = $record['values'];
            $line = $record['line'];
            if (self::isTotalRow($values)) {
                $skipped++;
                continue;
            }
            $check = self::check([
                'code' => $values['code'] ?? '', 'nom' => $values['nom'] ?? '', 'dci' => $values['dci'] ?? '', 'forme' => $values['forme'] ?? '',
                'dosage' => $values['dosage'] ?? '', 'conditionnement' => $values['conditionnement'] ?? '', 'famille' => $values['famille'] ?? '',
                'prix' => $values['prix'] ?? '',
                'is_active' => array_key_exists('actif', $values) ? $values['actif'] : null,
            ]);
            $code = ActesMedicaux::normaliseCode((string)($values['code'] ?? ''));
            $where = 'Ligne ' . $line . ($code !== '' && preg_match(self::CODE_PATTERN, $code) ? ' (code ' . $code . ')' : '');
            if ($check['errors']) {
                $errors[] = $where . ' : ' . implode(', ', $check['errors']);
                continue;
            }
            $data = $check['data'];
            if ($data['code'] !== '') {
                $key = ActesMedicaux::codeKey($data['code']);
                if (isset($seenCode[$key])) {
                    $errors[] = $where . ' : code déjà présent à la ligne ' . $seenCode[$key];
                    continue;
                }
            }
            $identity = self::identityKey($data['nom'], $data['dosage'], $data['forme'], $data['conditionnement'], $parts);
            if (isset($seenIdentity[$identity]) && ($data['code'] === '' || !$seenIdentity[$identity][1])) {
                $errors[] = $where . ' : même médicament (nom, dosage, forme et conditionnement) qu\'à la ligne ' . $seenIdentity[$identity][0]
                    . ' : indiquez un code différent pour chacun, ou supprimez le doublon';
                continue;
            }
            if ($data['code'] !== '') $seenCode[ActesMedicaux::codeKey($data['code'])] = $line;
            $seenIdentity[$identity] ??= [$line, $data['code'] !== ''];
            $records[] = $data + ['line' => $line, 'identity' => $identity];
        }
        return ['records' => $records, 'errors' => $errors, 'headerLine' => $sheet['headerLine'], 'columns' => array_keys($sheet['columns']),
            'skipped' => $skipped];
    }

    /** A total line of a price list: name starting with "Total" (or "Totaux"), no family. */
    public static function isTotalRow(array $values): bool
    {
        $nom = Spreadsheet::normalizeLabel((string)($values['nom'] ?? ''));
        return preg_match('/^tota(l|ux)\b/', $nom) === 1 && self::clean($values['famille'] ?? '') === '';
    }

    /**
     * What importing $records would change. A record with a code updates the medication of that code (or creates it);
     * one without code updates the single medication with the same name / dosage / form / packaging that no code of the
     * file claims, or is created with the next generated code. Several matching medications → an error (give a code).
     * $columns: the columns of the file (fromRows()['columns'], null = all): an optional column the file does not have
     * (DCI, Forme, Dosage, Conditionnement) keeps its value on the medications updated, and is not compared to match.
     * @return array{create:list<array>, update:list<array>, unchanged:int, deactivate:list<array>, errors:list<string>}
     */
    public static function plan(PDO $pdo, int $orgId, array $records, bool $deactivateMissing = false, ?array $columns = null): array
    {
        $columns ??= array_keys(self::COLUMNS);
        $parts = array_values(array_intersect(self::IDENTITY_PARTS, $columns));
        $absent = array_values(array_diff(['dci', 'forme', 'dosage', 'conditionnement', 'famille'], $columns));
        $stmt = $pdo->prepare('SELECT id, code, nom, dci, forme, dosage, conditionnement, famille, prix, is_active FROM medicaments WHERE org_id = ?');
        $stmt->execute([$orgId]);
        $byCode = [];
        $byIdentity = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byCode[ActesMedicaux::codeKey($row['code'])] = $row;
            $byIdentity[self::identityKey($row['nom'], $row['dosage'], $row['forme'], $row['conditionnement'], $parts)][] = $row;
        }
        $claimed = []; // codeKey of existing rows matched by a code of the file
        foreach ($records as $r) {
            if ($r['code'] !== '' && isset($byCode[ActesMedicaux::codeKey($r['code'])])) $claimed[ActesMedicaux::codeKey($r['code'])] = true;
        }
        $fileCodes = array_values(array_filter(array_map(fn($r) => $r['code'], $records)));
        $next = self::nextNumber($pdo, $orgId, $fileCodes);

        $plan = ['create' => [], 'update' => [], 'unchanged' => 0, 'deactivate' => [], 'errors' => []];
        $matched = [];
        foreach ($records as $r) {
            $old = null;
            if ($r['code'] !== '') {
                $old = $byCode[ActesMedicaux::codeKey($r['code'])] ?? null;
            } else {
                $candidates = array_values(array_filter($byIdentity[$r['identity']] ?? [], fn($row) => !isset($claimed[ActesMedicaux::codeKey($row['code'])])));
                if (count($candidates) > 1) {
                    $plan['errors'][] = 'Ligne ' . $r['line'] . ' : plusieurs médicaments du catalogue portent ce nom, ce dosage, cette forme et ce conditionnement (codes '
                        . implode(', ', array_map(fn($c) => $c['code'], $candidates)) . ') : indiquez le code';
                    continue;
                }
                $old = $candidates[0] ?? null;
                if ($old === null) {
                    $r['code'] = self::generatedCode($next++);
                    $r['code_genere'] = true;
                }
            }
            if ($old === null) {
                $plan['create'][] = $r + ['is_active_final' => $r['is_active'] ?? true];
                continue;
            }
            $matched[(int)$old['id']] = true;
            if ($r['code'] === '') $r['code'] = $old['code'];
            foreach ($absent as $k) $r[$k] = $old[$k];
            $changes = [];
            if ($old['code'] !== $r['code']) $changes[] = 'code';
            if ($old['nom'] !== $r['nom']) $changes[] = 'nom';
            foreach (['dci' => 'DCI', 'forme' => 'forme', 'dosage' => 'dosage', 'conditionnement' => 'conditionnement', 'famille' => 'famille'] as $k => $label) {
                if ((string)$old[$k] !== (string)$r[$k]) $changes[] = $label;
            }
            if ((int)$old['prix'] !== (int)$r['prix']) $changes[] = 'prix';
            $active = $r['is_active'] ?? ((int)$old['is_active'] === 1);
            if ((int)$old['is_active'] !== (int)$active) $changes[] = $active ? 'réactivé' : 'désactivé';
            if ($changes) $plan['update'][] = $r + ['id' => (int)$old['id'], 'is_active_final' => $active, 'changes' => $changes];
            else $plan['unchanged']++;
        }
        if ($deactivateMissing) {
            foreach ($byCode as $row) {
                if (!isset($matched[(int)$row['id']]) && (int)$row['is_active'] === 1) {
                    $plan['deactivate'][] = ['id' => (int)$row['id'], 'code' => $row['code'], 'nom' => $row['nom']];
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
            $insert = $pdo->prepare('INSERT INTO medicaments (org_id, code, nom, dci, forme, dosage, conditionnement, famille, prix, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($plan['create'] as $r) {
                $insert->execute([$orgId, $r['code'], $r['nom'], $r['dci'], $r['forme'], $r['dosage'], $r['conditionnement'], $r['famille'] ?? null, $r['prix'], $r['is_active_final'] ? 1 : 0]);
            }
            $update = $pdo->prepare('UPDATE medicaments SET code = ?, nom = ?, dci = ?, forme = ?, dosage = ?, conditionnement = ?, famille = ?, prix = ?, is_active = ? WHERE id = ? AND org_id = ?');
            foreach ($plan['update'] as $r) {
                $update->execute([$r['code'], $r['nom'], $r['dci'], $r['forme'], $r['dosage'], $r['conditionnement'], $r['famille'] ?? null, $r['prix'], $r['is_active_final'] ? 1 : 0, $r['id'], $orgId]);
            }
            $deactivate = $pdo->prepare('UPDATE medicaments SET is_active = 0 WHERE id = ? AND org_id = ?');
            foreach ($plan['deactivate'] as $r) $deactivate->execute([$r['id'], $orgId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['nouveaux' => count($plan['create']), 'modifies' => count($plan['update']), 'desactives' => count($plan['deactivate'])];
    }

    public static function capErrors(array $errors): array
    {
        return ActesMedicaux::capErrors($errors);
    }

    // ── Export ──────────────────────────────────────────

    /** Official header of the file. */
    public static function header(): array
    {
        return array_map(fn(array $labels) => $labels[0], self::COLUMNS);
    }

    /** Header + one row per medication of the organization (name order). @return list<list<mixed>> */
    public static function exportRows(PDO $pdo, int $orgId): array
    {
        $stmt = $pdo->prepare('SELECT code, nom, dci, forme, dosage, conditionnement, famille, prix, is_active FROM medicaments WHERE org_id = ? ORDER BY nom, dosage, code');
        $stmt->execute([$orgId]);
        $rows = [array_values(self::header())];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $rows[] = [$m['code'], $m['nom'], (string)$m['dci'], (string)$m['forme'], (string)$m['dosage'], (string)$m['conditionnement'],
                (string)$m['famille'], (int)$m['prix'], (int)$m['is_active'] === 1];
        }
        return $rows;
    }

    /** .xlsx bytes of rows (bold frozen header, filter, Oui / Non list for Actif). */
    public static function toXlsx(array $rows): string
    {
        $last = max(2, count($rows) + 500);
        return Spreadsheet::toXlsx($rows, self::SHEET_NAME, [
            'bold' => [0], 'freeze' => 1, 'autoFilter' => 'A1:I' . max(2, count($rows)),
            'widths' => [0 => 12, 1 => 34, 2 => 26, 3 => 16, 4 => 12, 5 => 22, 6 => 20, 7 => 12, 8 => 8],
            'lists' => [['range' => 'I2:I' . $last, 'values' => ['Oui', 'Non']]],
        ]);
    }

    // ── Rows for the APIs ───────────────────────────────

    /** A medicaments row as the APIs send it (ints, libelle). */
    public static function apiRow(array $r): array
    {
        return [
            'id' => (int)$r['id'], 'code' => $r['code'], 'nom' => $r['nom'], 'dci' => $r['dci'], 'forme' => $r['forme'],
            'dosage' => $r['dosage'], 'conditionnement' => $r['conditionnement'], 'famille' => $r['famille'] ?? null, 'prix' => (int)$r['prix'],
            'libelle' => self::libelle($r),
        ];
    }
}
