<?php

/**
 * Barèmes de cotation (DESIGN §3): formulas of an organization with their price table and guarantees.
 *
 * A formula, as returned by formulas() / formula():
 *   {id, publicId: "frm_2", code, name, tagline, description, coverageRate, territorialities: [{code,label}],
 *    annualLimit, familyLimit, feesAmount, maxDependents, exclusions: [string], deductibleLabel, highlight, provisional,
 *    isActive, sortOrder, prices: [{beneficiary, ageMin, ageMax, amount}],
 *    guarantees: [{code, label, rateLabel, limitLabel, description, typeActe, rate, ceiling, ceilingPeriod}]}
 *
 *  - annualLimit / familyLimit: XOF per person / per family (principal + dependants) per contract year, null = none;
 *  - a guarantee is a line of the benefit schedule. rateLabel / limitLabel are the texts shown to the applicant. When
 *    typeActe is set (TYPE_ACTES: the prises_en_charge type_acte or maternité sous_type_acte it applies to, unique in
 *    the formula), the line is also a claim line of online contracts: rate (%, null = coverageRate of the formula),
 *    ceiling (XOF, null = frais réels) and ceilingPeriod (CEILING_PERIODS, required with a ceiling). Without typeActe
 *    the line is display only and rate / ceiling / ceilingPeriod are null. The public Product (publicProduct) keeps
 *    the display keys only.
 *
 * CRUD for the back-office: saveFormula($data, $id = null) (same keys; prices / guarantees replaced when given),
 * setPrices(), setGuarantees(), deleteFormula(). validateFormula() runs the same checks without writing.
 * Import of the insurer's barème (config/subscription/formulas.local.json, confidential and git-ignored, same keys):
 * importFile() / importFormulas() upsert by code and retire the provisional formulas; seedFromFile() only seeds an
 * organization without formulas. Errors: InvalidArgumentException with a French message.
 */
final class SubscriptionCatalog
{
    public const BENEFICIARIES = ['principal', 'spouse', 'child'];

    /**
     * prises_en_charge.type_acte values plus the maternité sous_type_acte values (src/pages/prises-en-charge.php;
     * maternite_suivi = suivi pré/post-natal). 'maternite' alone is the line of a maternité PEC without sous-type.
     */
    public const TYPE_ACTES = ['consultation', 'analyse', 'pharmacie', 'hospitalisation', 'imagerie', 'dentaire',
        'chirurgie', 'optique', 'maternite', 'maternite_simple', 'maternite_multiple', 'maternite_chirurgicale', 'maternite_suivi', 'autre'];

    /** Period of a guarantee ceiling (legacy baremes.periode_plafond). */
    public const CEILING_PERIODS = ['par_evenement', 'par_an', 'par_2_ans'];

    /** Largest value of the signed INT columns (amounts, limits, ceilings): checked before any write. */
    private const INT_MAX = 2147483647;

    public function __construct(private PDO $pdo, private int $orgId) {}

    /** @return list<array> formulas of the organization, ordered for display */
    public function formulas(bool $activeOnly = true): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_formulas WHERE org_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order, id');
        $stmt->execute([$this->orgId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return [];
        $ids = array_column($rows, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $prices = [];
        $stmt = $this->pdo->prepare("SELECT * FROM sub_formula_prices WHERE org_id = ? AND formula_id IN ($in) ORDER BY FIELD(beneficiary, 'principal', 'spouse', 'child'), age_min, id");
        $stmt->execute([$this->orgId, ...$ids]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $prices[$p['formula_id']][] = ['beneficiary' => $p['beneficiary'], 'ageMin' => (int)$p['age_min'], 'ageMax' => (int)$p['age_max'], 'amount' => (int)$p['amount']];
        }
        $guarantees = [];
        $stmt = $this->pdo->prepare("SELECT * FROM sub_formula_guarantees WHERE org_id = ? AND formula_id IN ($in) ORDER BY sort_order, id");
        $stmt->execute([$this->orgId, ...$ids]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $g) {
            // `?? null`: a site whose schema is not upgraded yet (SubscriptionSetup::upgradeSchema) still reads its formulas.
            $guarantees[$g['formula_id']][] = ['code' => $g['code'], 'label' => $g['label'], 'rateLabel' => $g['rate_label'],
                'limitLabel' => $g['limit_label'], 'description' => $g['description'], 'typeActe' => $g['type_acte'] ?? null,
                'rate' => isset($g['rate']) ? (int)$g['rate'] : null, 'ceiling' => isset($g['ceiling']) ? (int)$g['ceiling'] : null,
                'ceilingPeriod' => $g['ceiling_period'] ?? null];
        }
        return array_map(fn($row) => $this->map($row, $prices[$row['id']] ?? [], $guarantees[$row['id']] ?? []), $rows);
    }

    /** One formula of the organization (active or not), or null. */
    public function formula(int $id): ?array
    {
        foreach ($this->formulas(false) as $formula) {
            if ($formula['id'] === $id) return $formula;
        }
        return null;
    }

    /** "frm_2" → formula (active only), or null. */
    public function formulaByPublicId(string $publicId): ?array
    {
        if (!preg_match('/^frm_(\d+)$/', $publicId, $m)) return null;
        $formula = $this->formula((int)$m[1]);
        return $formula && $formula['isActive'] ? $formula : null;
    }

    public function hasProvisional(): bool
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sub_formulas WHERE org_id = ? AND is_active = 1 AND provisional = 1');
        $stmt->execute([$this->orgId]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Creates ($id null) or updates a formula. `prices` and `guarantees`, when present, replace the existing ones.
     * @return int the formula id
     * @throws InvalidArgumentException
     */
    public function saveFormula(array $data, ?int $id = null): int
    {
        $current = $id !== null ? $this->formula($id) : null;
        if ($id !== null && !$current) throw new InvalidArgumentException('Formule introuvable.');
        $f = self::normalize($data + ($current ?? []));
        // Every check before the first write.
        $prices = array_key_exists('prices', $data) ? self::checkPrices((array)$data['prices']) : null;
        $guarantees = array_key_exists('guarantees', $data) ? self::checkGuarantees((array)$data['guarantees']) : null;
        $this->pdo->beginTransaction();
        try {
            $values = [$f['code'], $f['name'], $f['tagline'], $f['description'], $f['coverageRate'], SubSupport::json($f['territorialities']),
                $f['annualLimit'], $f['familyLimit'], $f['feesAmount'], $f['maxDependents'], SubSupport::json($f['exclusions']), $f['deductibleLabel'],
                (int)$f['highlight'], (int)$f['provisional'], (int)$f['isActive'], $f['sortOrder']];
            $duplicate = $this->pdo->prepare('SELECT id FROM sub_formulas WHERE org_id = ? AND code = ? AND id <> ?');
            $duplicate->execute([$this->orgId, $f['code'], $id ?? 0]);
            if ($duplicate->fetchColumn()) throw new InvalidArgumentException('Ce code de formule existe déjà.');
            if ($id === null) {
                $this->pdo->prepare('INSERT INTO sub_formulas (code, name, tagline, description, coverage_rate, territorialities, annual_limit, family_limit,
                        fees_amount, max_dependents, exclusions, deductible_label, highlight, provisional, is_active, sort_order, org_id)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$values, $this->orgId]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $this->pdo->prepare('UPDATE sub_formulas SET code = ?, name = ?, tagline = ?, description = ?, coverage_rate = ?, territorialities = ?,
                        annual_limit = ?, family_limit = ?, fees_amount = ?, max_dependents = ?, exclusions = ?, deductible_label = ?, highlight = ?,
                        provisional = ?, is_active = ?, sort_order = ? WHERE id = ? AND org_id = ?')->execute([...$values, $id, $this->orgId]);
            }
            if ($prices !== null) $this->writePrices($id, $prices);
            if ($guarantees !== null) $this->writeGuarantees($id, $guarantees);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Replaces the price table of a formula. @throws InvalidArgumentException */
    public function setPrices(int $formulaId, array $prices): void
    {
        if (!$this->formula($formulaId)) throw new InvalidArgumentException('Formule introuvable.');
        $rows = self::checkPrices($prices);
        $this->pdo->beginTransaction();
        try {
            $this->writePrices($formulaId, $rows);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Replaces the guarantees of a formula. @throws InvalidArgumentException */
    public function setGuarantees(int $formulaId, array $guarantees): void
    {
        if (!$this->formula($formulaId)) throw new InvalidArgumentException('Formule introuvable.');
        $rows = self::checkGuarantees($guarantees);
        $this->pdo->beginTransaction();
        try {
            $this->writeGuarantees($formulaId, $rows);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Deletes a formula, or deactivates it when an application refers to it (kept for history). Returns 'deleted' | 'deactivated'. */
    public function deleteFormula(int $id): string
    {
        if (!$this->formula($id)) throw new InvalidArgumentException('Formule introuvable.');
        $used = $this->pdo->prepare('SELECT COUNT(*) FROM sub_applications WHERE org_id = ? AND formula_id = ?');
        $used->execute([$this->orgId, $id]);
        if ((int)$used->fetchColumn() > 0) {
            $this->pdo->prepare('UPDATE sub_formulas SET is_active = 0 WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
            return 'deactivated';
        }
        $this->pdo->beginTransaction();
        $this->pdo->prepare('DELETE FROM sub_formula_prices WHERE formula_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->prepare('DELETE FROM sub_formula_guarantees WHERE formula_id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->prepare('DELETE FROM sub_formulas WHERE id = ? AND org_id = ?')->execute([$id, $this->orgId]);
        $this->pdo->commit();
        return 'deleted';
    }

    /**
     * The public Product (DESIGN §5.2): the old fields plus provisional, annualLimit, familyLimit, prices, feesAmount.
     * Guarantees keep their display keys only (the claim schedule — typeActe, rate, ceiling, ceilingPeriod — stays internal).
     * @param list<string> $waitingPeriods "Lunetterie : 6 mois" lines (from the settings)
     */
    public static function publicProduct(array $f, array $waitingPeriods): array
    {
        $amounts = array_column($f['prices'], 'amount');
        $principal = array_column(array_filter($f['prices'], fn($p) => $p['beneficiary'] === 'principal'), 'amount');
        return [
            'id' => $f['publicId'],
            'name' => $f['name'],
            'tagline' => $f['tagline'],
            'description' => $f['description'],
            'premiumFrom' => $principal ? min($principal) : ($amounts ? min($amounts) : null),
            'highlight' => $f['highlight'],
            'guarantees' => array_map(fn($g) => ['code' => $g['code'], 'label' => $g['label'], 'rateLabel' => $g['rateLabel'] ?? null,
                'limitLabel' => $g['limitLabel'] ?? null, 'description' => $g['description'] ?? null], $f['guarantees']),
            'coverageRates' => [$f['coverageRate']],
            'territorialities' => $f['territorialities'],
            'exclusions' => $f['exclusions'],
            'waitingPeriods' => array_values($waitingPeriods),
            'deductibleLabel' => $f['deductibleLabel'],
            'maxDependents' => $f['maxDependents'],
            'provisional' => $f['provisional'],
            'annualLimit' => $f['annualLimit'],
            'familyLimit' => $f['familyLimit'] ?? null,
            'prices' => $f['prices'],
            'feesAmount' => $f['feesAmount'],
        ];
    }

    /**
     * Seeds formulas from a JSON file (config/subscription/formulas.provisional.json, or the confidential
     * formulas.local.json) when the org has none. Every formula is checked first: nothing is added when one is invalid.
     * Returns the count added. @throws InvalidArgumentException
     */
    public function seedFromFile(string $file): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM sub_formulas WHERE org_id = ?');
        $count->execute([$this->orgId]);
        if ((int)$count->fetchColumn() > 0 || !is_file($file)) return 0;
        $formulas = json_decode((string)file_get_contents($file), true);
        if (!is_array($formulas)) return 0;
        foreach (array_values($formulas) as $index => $formula) {
            if (!is_array($formula)) throw new InvalidArgumentException('Formule ' . ($index + 1) . ' : objet attendu.');
            self::validateFormula($formula);
        }
        $added = 0;
        foreach (array_values($formulas) as $index => $formula) {
            $formula['sortOrder'] = $formula['sortOrder'] ?? $index + 1;
            $this->saveFormula($formula);
            $added++;
        }
        return $added;
    }

    /**
     * The checks of saveFormula() without writing anything: formula fields, then `prices` / `guarantees` when present.
     * @throws InvalidArgumentException
     */
    public static function validateFormula(array $data): void
    {
        self::normalize($data);
        if (array_key_exists('prices', $data)) self::checkPrices((array)$data['prices']);
        if (array_key_exists('guarantees', $data)) self::checkGuarantees((array)$data['guarantees']);
    }

    /**
     * Pure check of a barème to import (importFormulas): a non-empty list of formulas, each valid (validateFormula)
     * with at least one price row, codes unique in the list.
     * @return list<string> the formula codes (normalized), in list order
     * @throws InvalidArgumentException naming the formula: "Formule 2 (karangue) : …"
     */
    public static function validateImport(array $formulas): array
    {
        if (!$formulas || !array_is_list($formulas)) throw new InvalidArgumentException('Le barème doit être une liste de formules.');
        $codes = [];
        foreach ($formulas as $index => $formula) {
            $rawCode = is_array($formula) && is_string($formula['code'] ?? null) ? trim($formula['code']) : '';
            $ref = 'Formule ' . ($index + 1) . ($rawCode !== '' ? " ($rawCode)" : '');
            try {
                if (!is_array($formula)) throw new InvalidArgumentException('objet attendu.');
                if (empty($formula['prices']) || !is_array($formula['prices'])) throw new InvalidArgumentException('au moins un tarif est requis.');
                if (array_key_exists('guarantees', $formula) && $formula['guarantees'] !== null && !is_array($formula['guarantees'])) {
                    throw new InvalidArgumentException('liste des garanties invalide.');
                }
                self::validateFormula($formula);
                $code = self::normalize($formula)['code'];
                if (in_array($code, $codes, true)) throw new InvalidArgumentException("le code « $code » apparaît deux fois.");
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException($ref . ' : ' . $e->getMessage(), 0, $e);
            }
            $codes[] = $code;
        }
        return $codes;
    }

    /** The formulas of a barème file (JSON list, format of importFormulas). @throws InvalidArgumentException */
    public static function readFile(string $file): array
    {
        if (!is_file($file)) throw new InvalidArgumentException('Fichier du barème introuvable : ' . basename($file));
        $formulas = json_decode((string)file_get_contents($file), true);
        if (!is_array($formulas)) throw new InvalidArgumentException('Fichier du barème invalide (JSON attendu) : ' . basename($file));
        return $formulas;
    }

    /**
     * Imports the insurer's barème (config/subscription/formulas.local.json, read by importFile()):
     *  1. every formula is checked first (validateImport): nothing is written when one is invalid;
     *  2. upsert by code within the organization (saveFormula, prices and guarantees replaced; sortOrder from the
     *     list, else its position; a key left out takes the default of a new formula, not the stored value);
     *  3. the organization's other provisional formulas are retired (deleteFormula: deleted, or deactivated when an
     *     application refers to them); its other non-provisional formulas are left as they are.
     * Each formula is saved in its own transaction (saveFormula).
     * @return array{created:int, updated:int, retired:list<string>, kept:list<string>} retired / kept: formula codes
     * @throws InvalidArgumentException
     */
    public function importFormulas(array $formulas): array
    {
        $codes = self::validateImport($formulas);
        $existing = [];
        foreach ($this->formulas(false) as $formula) $existing[$formula['code']] = $formula['id'];
        $result = ['created' => 0, 'updated' => 0, 'retired' => [], 'kept' => []];
        foreach ($formulas as $index => $formula) {
            $code = $codes[$index];
            $formula['code'] = $code;
            $formula['sortOrder'] = $formula['sortOrder'] ?? $index + 1;
            $formula['guarantees'] = $formula['guarantees'] ?? [];
            // A key left out of the file takes the default of a new formula (normalize()), not the stored value:
            // an update gives the same formula as a fresh import. name / territorialities / prices are required.
            $formula += ['tagline' => null, 'description' => null, 'coverageRate' => 0, 'annualLimit' => null, 'familyLimit' => null,
                'feesAmount' => 0, 'maxDependents' => 0, 'exclusions' => [], 'deductibleLabel' => null,
                'highlight' => false, 'provisional' => true, 'isActive' => true];
            $this->saveFormula($formula, $existing[$code] ?? null);
            $result[isset($existing[$code]) ? 'updated' : 'created']++;
        }
        foreach ($this->formulas(false) as $formula) {
            if (in_array($formula['code'], $codes, true)) continue;
            if ($formula['provisional']) {
                $this->deleteFormula($formula['id']);
                $result['retired'][] = $formula['code'];
            } else {
                $result['kept'][] = $formula['code'];
            }
        }
        return $result;
    }

    /** importFormulas() from a JSON file. @throws InvalidArgumentException (missing file, invalid JSON or formula) */
    public function importFile(string $file): array
    {
        return $this->importFormulas(self::readFile($file));
    }

    // ── Internals ───────────────────────────────────────

    private function map(array $row, array $prices, array $guarantees): array
    {
        return [
            'id' => (int)$row['id'],
            'publicId' => 'frm_' . (int)$row['id'],
            'code' => $row['code'],
            'name' => $row['name'],
            'tagline' => $row['tagline'],
            'description' => $row['description'],
            'coverageRate' => (int)$row['coverage_rate'],
            'territorialities' => SubSupport::decode($row['territorialities']),
            'annualLimit' => $row['annual_limit'] !== null ? (int)$row['annual_limit'] : null,
            'familyLimit' => isset($row['family_limit']) ? (int)$row['family_limit'] : null,
            'feesAmount' => (int)$row['fees_amount'],
            'maxDependents' => (int)$row['max_dependents'],
            'exclusions' => SubSupport::decode($row['exclusions']),
            'deductibleLabel' => $row['deductible_label'],
            'highlight' => (bool)$row['highlight'],
            'provisional' => (bool)$row['provisional'],
            'isActive' => (bool)$row['is_active'],
            'sortOrder' => (int)$row['sort_order'],
            'prices' => $prices,
            'guarantees' => $guarantees,
        ];
    }

    /** Validated formula fields. @throws InvalidArgumentException */
    private static function normalize(array $d): array
    {
        $name = trim((string)($d['name'] ?? ''));
        if ($name === '') throw new InvalidArgumentException('Nom de la formule requis.');
        $code = strtolower(trim((string)($d['code'] ?? '')));
        if ($code === '') {
            // Accents removed by hand (iconv transliteration differs between systems), then anything else → "_".
            $ascii = strtr(mb_strtolower($name), ['à' => 'a', 'â' => 'a', 'ä' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
                'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'œ' => 'oe', 'æ' => 'ae']);
            $code = mb_substr(trim((string)preg_replace('/[^a-z0-9]+/', '_', $ascii), '_'), 0, 40);
        }
        if (!preg_match('/^[a-z0-9_-]{1,40}$/', $code)) throw new InvalidArgumentException('Code de formule invalide (lettres, chiffres, _ ou -).');
        $rate = $d['coverageRate'] ?? 0;
        if (!is_numeric($rate) || (int)$rate < 0 || (int)$rate > 100) throw new InvalidArgumentException('Taux de couverture entre 0 et 100.');
        $territories = [];
        foreach ((array)($d['territorialities'] ?? []) as $t) {
            $tCode = strtoupper(trim((string)($t['code'] ?? '')));
            $label = trim((string)($t['label'] ?? ''));
            if ($tCode === '' || $label === '') throw new InvalidArgumentException('Territorialité : code et libellé requis.');
            $territories[] = ['code' => mb_substr($tCode, 0, 20), 'label' => mb_substr($label, 0, 80)];
        }
        if (!$territories) throw new InvalidArgumentException('Au moins une territorialité est requise.');
        // Amounts are compared as given, not after (int): a huge float wraps around when cast.
        $limit = $d['annualLimit'] ?? null;
        if ($limit !== null && $limit !== '' && (!is_numeric($limit) || $limit < 0 || $limit > self::INT_MAX)) throw new InvalidArgumentException('Plafond annuel invalide.');
        $familyLimit = $d['familyLimit'] ?? null;
        if ($familyLimit !== null && $familyLimit !== '' && (!is_numeric($familyLimit) || $familyLimit < 0 || $familyLimit > self::INT_MAX)) {
            throw new InvalidArgumentException('Plafond annuel par famille invalide.');
        }
        $fees = $d['feesAmount'] ?? 0;
        if (!is_numeric($fees) || $fees < 0 || $fees > self::INT_MAX) throw new InvalidArgumentException("Frais d'adhésion invalides.");
        $maxDependents = $d['maxDependents'] ?? 0;
        if (!is_numeric($maxDependents) || (int)$maxDependents < 0 || (int)$maxDependents > 30) throw new InvalidArgumentException("Nombre maximal d'ayants droit entre 0 et 30.");
        return [
            'code' => $code,
            'name' => mb_substr($name, 0, 120),
            'tagline' => ($t = trim((string)($d['tagline'] ?? ''))) !== '' ? mb_substr($t, 0, 255) : null,
            'description' => ($t = trim((string)($d['description'] ?? ''))) !== '' ? $t : null,
            'coverageRate' => (int)$rate,
            'territorialities' => $territories,
            'annualLimit' => $limit === null || $limit === '' ? null : (int)$limit,
            'familyLimit' => $familyLimit === null || $familyLimit === '' ? null : (int)$familyLimit,
            'feesAmount' => (int)$fees,
            'maxDependents' => (int)$maxDependents,
            'exclusions' => array_values(array_filter(array_map(fn($e) => mb_substr(trim((string)$e), 0, 255), (array)($d['exclusions'] ?? [])))),
            'deductibleLabel' => ($t = trim((string)($d['deductibleLabel'] ?? ''))) !== '' ? mb_substr($t, 0, 255) : null,
            'highlight' => filter_var($d['highlight'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'provisional' => filter_var($d['provisional'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'isActive' => filter_var($d['isActive'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'sortOrder' => max(-self::INT_MAX - 1, min(self::INT_MAX, (int)($d['sortOrder'] ?? 0))),
        ];
    }

    /**
     * Validated price rows [beneficiary, ageMin, ageMax, amount] (no overlapping age bands for a beneficiary).
     * @throws InvalidArgumentException
     */
    private static function checkPrices(array $prices): array
    {
        $rows = [];
        foreach ($prices as $p) {
            $beneficiary = (string)($p['beneficiary'] ?? '');
            if (!in_array($beneficiary, self::BENEFICIARIES, true)) throw new InvalidArgumentException('Tarif : bénéficiaire principal, spouse ou child attendu.');
            $min = $p['ageMin'] ?? 0;
            $max = $p['ageMax'] ?? 120;
            $amount = $p['amount'] ?? null;
            if (!is_numeric($min) || !is_numeric($max) || (int)$min < 0 || (int)$max > 120 || (int)$min > (int)$max) {
                throw new InvalidArgumentException("Tarif : tranche d'âge invalide.");
            }
            if (!is_numeric($amount) || $amount < 0 || $amount > self::INT_MAX) throw new InvalidArgumentException('Tarif : montant invalide.');
            foreach ($rows as $r) {
                if ($r[0] === $beneficiary && (int)$min <= $r[2] && (int)$max >= $r[1]) {
                    throw new InvalidArgumentException("Tarif : tranches d'âge qui se chevauchent pour le même bénéficiaire.");
                }
            }
            $rows[] = [$beneficiary, (int)$min, (int)$max, (int)$amount];
        }
        return $rows;
    }

    /**
     * Validated guarantee rows [code, label, rateLabel, limitLabel, description, typeActe, rate, ceiling, ceilingPeriod].
     * Without typeActe the line is display only (rate / ceiling / ceilingPeriod null); with it, rate null = coverage
     * rate of the formula, ceiling null = frais réels, and a ceiling needs its period.
     * @throws InvalidArgumentException
     */
    private static function checkGuarantees(array $guarantees): array
    {
        $rows = [];
        $types = [];
        foreach (array_values($guarantees) as $index => $g) {
            $label = trim((string)($g['label'] ?? ''));
            if ($label === '') throw new InvalidArgumentException('Garantie : libellé requis.');
            $code = trim((string)($g['code'] ?? '')) ?: 'g' . ($index + 1);
            $text = fn(string $key, int $max) => ($v = trim((string)($g[$key] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
            $type = strtolower(trim((string)($g['typeActe'] ?? '')));
            $rate = $ceiling = $period = null;
            if ($type === '') {
                $type = null;
            } else {
                if (!in_array($type, self::TYPE_ACTES, true)) throw new InvalidArgumentException("Garantie : type d'acte inconnu.");
                if (isset($types[$type])) throw new InvalidArgumentException("Garantie : le type d'acte « $type » est utilisé deux fois.");
                $types[$type] = true;
                $rate = self::optionalInt($g['rate'] ?? null, 0, 100, 'Garantie : taux entre 0 et 100.');
                $ceiling = self::optionalInt($g['ceiling'] ?? null, 0, self::INT_MAX, 'Garantie : plafond invalide.');
                if ($ceiling !== null) {
                    $period = trim((string)($g['ceilingPeriod'] ?? ''));
                    if (!in_array($period, self::CEILING_PERIODS, true)) {
                        throw new InvalidArgumentException('Garantie : période du plafond requise (par événement, par an ou tous les 2 ans).');
                    }
                }
            }
            $rows[] = [mb_substr($code, 0, 40), mb_substr($label, 0, 255), $text('rateLabel', 60), $text('limitLabel', 255), $text('description', 2000),
                $type, $rate, $ceiling, $period];
        }
        return $rows;
    }

    /** null or '' → null, else a whole number in [$min, $max] ($max null = no maximum). @throws InvalidArgumentException */
    private static function optionalInt(mixed $value, int $min, ?int $max, string $error): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) return null;
        if (!is_numeric($value) || (int)$value != $value || (int)$value < $min || ($max !== null && (int)$value > $max)) {
            throw new InvalidArgumentException($error);
        }
        return (int)$value;
    }

    /** Replaces the price table with rows checked by checkPrices(). */
    private function writePrices(int $formulaId, array $rows): void
    {
        $this->pdo->prepare('DELETE FROM sub_formula_prices WHERE formula_id = ? AND org_id = ?')->execute([$formulaId, $this->orgId]);
        $insert = $this->pdo->prepare('INSERT INTO sub_formula_prices (org_id, formula_id, beneficiary, age_min, age_max, amount) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($rows as $r) $insert->execute([$this->orgId, $formulaId, ...$r]);
    }

    /** Replaces the guarantees with rows checked by checkGuarantees() (sort order = position). */
    private function writeGuarantees(int $formulaId, array $rows): void
    {
        $this->pdo->prepare('DELETE FROM sub_formula_guarantees WHERE formula_id = ? AND org_id = ?')->execute([$formulaId, $this->orgId]);
        $insert = $this->pdo->prepare('INSERT INTO sub_formula_guarantees (org_id, formula_id, code, label, rate_label, limit_label, description,
                type_acte, rate, ceiling, ceiling_period, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as $index => $r) $insert->execute([$this->orgId, $formulaId, ...$r, $index]);
    }
}
