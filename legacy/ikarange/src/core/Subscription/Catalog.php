<?php

/**
 * Barèmes de cotation (DESIGN §3): formulas of an organization with their price table and guarantees.
 *
 * A formula, as returned by formulas() / formula():
 *   {id, publicId: "frm_2", code, name, tagline, description, coverageRate, territorialities: [{code,label}],
 *    annualLimit, feesAmount, maxDependents, exclusions: [string], deductibleLabel, highlight, provisional,
 *    isActive, sortOrder, prices: [{beneficiary, ageMin, ageMax, amount}],
 *    guarantees: [{code, label, rateLabel, limitLabel, description}]}
 *
 * CRUD for the back-office: saveFormula($data, $id = null) (same keys; prices / guarantees replaced when given),
 * setPrices(), setGuarantees(), deleteFormula(). Errors: InvalidArgumentException with a French message.
 */
final class SubscriptionCatalog
{
    public const BENEFICIARIES = ['principal', 'spouse', 'child'];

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
            $guarantees[$g['formula_id']][] = ['code' => $g['code'], 'label' => $g['label'], 'rateLabel' => $g['rate_label'],
                'limitLabel' => $g['limit_label'], 'description' => $g['description']];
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
        $this->pdo->beginTransaction();
        try {
            $values = [$f['code'], $f['name'], $f['tagline'], $f['description'], $f['coverageRate'], SubSupport::json($f['territorialities']),
                $f['annualLimit'], $f['feesAmount'], $f['maxDependents'], SubSupport::json($f['exclusions']), $f['deductibleLabel'],
                (int)$f['highlight'], (int)$f['provisional'], (int)$f['isActive'], $f['sortOrder']];
            $duplicate = $this->pdo->prepare('SELECT id FROM sub_formulas WHERE org_id = ? AND code = ? AND id <> ?');
            $duplicate->execute([$this->orgId, $f['code'], $id ?? 0]);
            if ($duplicate->fetchColumn()) throw new InvalidArgumentException('Ce code de formule existe déjà.');
            if ($id === null) {
                $this->pdo->prepare('INSERT INTO sub_formulas (code, name, tagline, description, coverage_rate, territorialities, annual_limit, fees_amount,
                        max_dependents, exclusions, deductible_label, highlight, provisional, is_active, sort_order, org_id)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([...$values, $this->orgId]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $this->pdo->prepare('UPDATE sub_formulas SET code = ?, name = ?, tagline = ?, description = ?, coverage_rate = ?, territorialities = ?,
                        annual_limit = ?, fees_amount = ?, max_dependents = ?, exclusions = ?, deductible_label = ?, highlight = ?, provisional = ?,
                        is_active = ?, sort_order = ? WHERE id = ? AND org_id = ?')->execute([...$values, $id, $this->orgId]);
            }
            if (array_key_exists('prices', $data)) $this->writePrices($id, (array)$data['prices']);
            if (array_key_exists('guarantees', $data)) $this->writeGuarantees($id, (array)$data['guarantees']);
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
        $this->pdo->beginTransaction();
        try {
            $this->writePrices($formulaId, $prices);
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
        $this->pdo->beginTransaction();
        try {
            $this->writeGuarantees($formulaId, $guarantees);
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
     * The public Product (DESIGN §5.2): the old fields plus provisional, annualLimit, prices, feesAmount.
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
            'guarantees' => $f['guarantees'],
            'coverageRates' => [$f['coverageRate']],
            'territorialities' => $f['territorialities'],
            'exclusions' => $f['exclusions'],
            'waitingPeriods' => array_values($waitingPeriods),
            'deductibleLabel' => $f['deductibleLabel'],
            'maxDependents' => $f['maxDependents'],
            'provisional' => $f['provisional'],
            'annualLimit' => $f['annualLimit'],
            'prices' => $f['prices'],
            'feesAmount' => $f['feesAmount'],
        ];
    }

    /** Seeds formulas from a JSON file (config/subscription/formulas.provisional.json) when the org has none. Returns the count added. */
    public function seedFromFile(string $file): int
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM sub_formulas WHERE org_id = ?');
        $count->execute([$this->orgId]);
        if ((int)$count->fetchColumn() > 0 || !is_file($file)) return 0;
        $formulas = json_decode((string)file_get_contents($file), true);
        if (!is_array($formulas)) return 0;
        $added = 0;
        foreach (array_values($formulas) as $index => $formula) {
            $formula['sortOrder'] = $formula['sortOrder'] ?? $index + 1;
            $this->saveFormula($formula);
            $added++;
        }
        return $added;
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
        $limit = $d['annualLimit'] ?? null;
        if ($limit !== null && $limit !== '' && (!is_numeric($limit) || (int)$limit < 0)) throw new InvalidArgumentException('Plafond annuel invalide.');
        $fees = $d['feesAmount'] ?? 0;
        if (!is_numeric($fees) || (int)$fees < 0) throw new InvalidArgumentException("Frais d'adhésion invalides.");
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
            'feesAmount' => (int)$fees,
            'maxDependents' => (int)$maxDependents,
            'exclusions' => array_values(array_filter(array_map(fn($e) => mb_substr(trim((string)$e), 0, 255), (array)($d['exclusions'] ?? [])))),
            'deductibleLabel' => ($t = trim((string)($d['deductibleLabel'] ?? ''))) !== '' ? mb_substr($t, 0, 255) : null,
            'highlight' => filter_var($d['highlight'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'provisional' => filter_var($d['provisional'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'isActive' => filter_var($d['isActive'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'sortOrder' => (int)($d['sortOrder'] ?? 0),
        ];
    }

    private function writePrices(int $formulaId, array $prices): void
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
            if (!is_numeric($amount) || (int)$amount < 0) throw new InvalidArgumentException('Tarif : montant invalide.');
            foreach ($rows as $r) {
                if ($r[0] === $beneficiary && (int)$min <= $r[2] && (int)$max >= $r[1]) {
                    throw new InvalidArgumentException("Tarif : tranches d'âge qui se chevauchent pour le même bénéficiaire.");
                }
            }
            $rows[] = [$beneficiary, (int)$min, (int)$max, (int)$amount];
        }
        $this->pdo->prepare('DELETE FROM sub_formula_prices WHERE formula_id = ? AND org_id = ?')->execute([$formulaId, $this->orgId]);
        $insert = $this->pdo->prepare('INSERT INTO sub_formula_prices (org_id, formula_id, beneficiary, age_min, age_max, amount) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($rows as $r) $insert->execute([$this->orgId, $formulaId, ...$r]);
    }

    private function writeGuarantees(int $formulaId, array $guarantees): void
    {
        $this->pdo->prepare('DELETE FROM sub_formula_guarantees WHERE formula_id = ? AND org_id = ?')->execute([$formulaId, $this->orgId]);
        $insert = $this->pdo->prepare('INSERT INTO sub_formula_guarantees (org_id, formula_id, code, label, rate_label, limit_label, description, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (array_values($guarantees) as $index => $g) {
            $label = trim((string)($g['label'] ?? ''));
            if ($label === '') throw new InvalidArgumentException('Garantie : libellé requis.');
            $code = trim((string)($g['code'] ?? '')) ?: 'g' . ($index + 1);
            $text = fn(string $key, int $max) => ($v = trim((string)($g[$key] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
            $insert->execute([$this->orgId, $formulaId, mb_substr($code, 0, 40), mb_substr($label, 0, 255), $text('rateLabel', 60), $text('limitLabel', 255), $text('description', 2000), $index]);
        }
    }
}
