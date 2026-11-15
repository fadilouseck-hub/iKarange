<?php

/**
 * Cover of a member by an online contract (DESIGN §9): used by the mobile API (claims), the provider portal
 * (eligibility screen, prises en charge) and the back-office. Company-plan members have no online contract: every
 * method returns null / [] for them, so their behaviour is unchanged.
 *
 *   $cover = SubscriptionCoverage::forMember($pdo, $adherentId);          // null when not covered online
 *   SubscriptionCoverage::runningWaitingPeriods($cover, '2027-01-10');   // periods not over at that date
 *   SubscriptionCoverage::waitingPeriodFlag($cover, 'optique', '2027-01-10');
 *       // "Dans le délai d'attente : Lunetterie (6 mois, jusqu'au 15/05/2027)" or null
 *   SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite_simple');
 *       // the contract's line for that act in the shape of a `baremes` row (lookupBareme()), or null
 *   SubscriptionCoverage::familyLimitFlag($pdo, $cover, '2027-01-10');
 *       // "Plafond annuel de la famille bientôt atteint : reste … sur …" (contract year of that date) or null
 */
final class SubscriptionCoverage
{
    /** Claim / care types → waiting-period code (dentaire only when the description mentions a prosthesis). */
    private const TYPE_PERIODS = ['optique' => 'optique', 'maternite' => 'maternite'];

    /** Ceiling periods of a schedule line (legacy baremes.periode_plafond, SubscriptionCatalog::CEILING_PERIODS). */
    private const CEILING_PERIODS = ['par_evenement', 'par_an', 'par_2_ans'];

    /**
     * The active online contract covering a member (principal or dependant):
     * {policyId, number, adherentId, principalId, coverageRate, startDate, endDate, formulaName,
     *  annualLimit (per person, int|null), familyLimit (int|null),
     *  schedule: [{typeActe, label, rate, ceiling, ceilingPeriod}] (claim lines of the formula; [] for contracts
     *  approved before the barèmes), memberIds (principal + dependants of the contract),
     *  waitingPeriods: [{code, label, months, endDate}]}, or null.
     */
    public static function forMember(PDO $pdo, int $adherentId): ?array
    {
        if (!SubscriptionSetup::installed($pdo)) return null;
        $stmt = $pdo->prepare("SELECT p.* FROM mobile_policies p WHERE p.status = 'active' AND (p.adherent_id = ?
            OR p.id = (SELECT policy_id FROM adherent_links WHERE dependent_id = ?)) ORDER BY p.id DESC LIMIT 1");
        $stmt->execute([$adherentId, $adherentId]);
        $policy = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$policy) return null;
        $snapshot = SubSupport::decode($policy['snapshot']);
        if ((int)($snapshot['version'] ?? 0) < 2) return null; // contract of the former test journey
        $formula = (array)($snapshot['formula'] ?? []);
        $links = $pdo->prepare('SELECT dependent_id FROM adherent_links WHERE policy_id = ? ORDER BY dependent_id');
        $links->execute([(int)$policy['id']]);
        $memberIds = array_values(array_unique(array_merge([(int)$policy['adherent_id']], array_map('intval', $links->fetchAll(PDO::FETCH_COLUMN)))));
        return [
            'policyId' => (int)$policy['id'],
            'number' => $policy['number'],
            'adherentId' => $adherentId,
            'principalId' => (int)$policy['adherent_id'],
            'coverageRate' => (int)$policy['coverage_rate'],
            'startDate' => $policy['start_date'],
            'endDate' => $policy['end_date'],
            'formulaName' => (string)($formula['name'] ?? ''),
            'annualLimit' => self::intOrNull($formula['annualLimit'] ?? null),
            'familyLimit' => self::intOrNull($formula['familyLimit'] ?? null),
            'schedule' => self::schedule((array)($formula['guarantees'] ?? []), (int)$policy['coverage_rate']),
            'memberIds' => $memberIds,
            'waitingPeriods' => array_values(array_map(fn($w) => [
                'code' => (string)($w['code'] ?? ''), 'label' => (string)($w['label'] ?? ''), 'months' => (int)($w['months'] ?? 0),
                'endDate' => $w['endDate'] ?? null,
            ], (array)($snapshot['waitingPeriods'] ?? []))),
        ];
    }

    /** Waiting periods not over at $date (Y-m-d), each with a French `text` for staff and providers. */
    public static function runningWaitingPeriods(array $cover, string $date): array
    {
        $out = [];
        foreach ($cover['waitingPeriods'] as $w) {
            if (!empty($w['endDate']) && $date < $w['endDate']) $out[] = $w + ['text' => self::text($w)];
        }
        return $out;
    }

    /**
     * French flag when care of $type at $date falls inside a waiting period: optique → Lunetterie,
     * maternite → Maternité, dentaire with "prothèse" in the description → Prothèses. Chronic diseases cannot be
     * detected from the type of care (staff check them). Null when nothing applies.
     */
    public static function waitingPeriodFlag(array $cover, string $type, string $date, string $description = ''): ?string
    {
        $codes = [];
        if (isset(self::TYPE_PERIODS[$type])) $codes[] = self::TYPE_PERIODS[$type];
        // Accents removed by hand: iconv transliteration differs between systems (macOS gives "proth`ese").
        $plain = str_replace(['è', 'é', 'ê', 'ë'], 'e', mb_strtolower($description));
        if ($type === 'dentaire' && str_contains($plain, 'prothese')) $codes[] = 'prothese';
        foreach (self::runningWaitingPeriods($cover, $date) as $w) {
            if (in_array($w['code'], $codes, true)) return $w['text'];
        }
        return null;
    }

    /**
     * The contract's schedule line for a claim in the shape of a legacy `baremes` row (what lookupBareme() returns,
     * so the claim endpoints and calculerConsommationActe() use it unchanged): the line of $sousTypeActe when given
     * and present, else the line of $typeActe, else null (the caller falls back to the company barème / formula rate).
     * A sub-type that does not belong to the type (maternite → maternite_simple…) is ignored.
     */
    public static function baremeFor(array $cover, string $typeActe, string $sousTypeActe = ''): ?array
    {
        // Defence in depth: the claim endpoints already drop sub-types of another type (no line picked across types).
        if ($sousTypeActe !== '' && !str_starts_with($sousTypeActe, $typeActe . '_')) $sousTypeActe = '';
        $line = null;
        foreach ($sousTypeActe !== '' ? [$sousTypeActe, $typeActe] : [$typeActe] as $key) {
            foreach ((array)($cover['schedule'] ?? []) as $l) {
                if (($l['typeActe'] ?? null) === $key) { $line = $l; break 2; }
            }
        }
        if ($line === null) return null;
        $ceiling = self::intOrNull($line['ceiling'] ?? null);
        return [
            'id' => null,
            'type_acte' => $line['typeActe'],
            'libelle' => (string)($line['label'] ?? ''),
            'taux_couverture' => (float)($line['rate'] ?? ($cover['coverageRate'] ?? 0)),
            'plafond_acte' => $ceiling,
            'periode_plafond' => $ceiling !== null ? ($line['ceilingPeriod'] ?? null) : null,
            'plafond_par' => 'beneficiaire',
            'is_active' => 1,
            'source' => 'contrat_en_ligne',
            'contrat' => $cover['number'] ?? null,
        ];
    }

    /**
     * The contract year containing $date (Y-m-d; today when empty or invalid) as [start, end] (Y-m-d, both included):
     * start = the contract start date + N years (largest N >= 0 with start <= $date), end = start + 1 year - 1 day,
     * so a tacitly renewed contract gets a new window every year (year 1 = the stored start and end dates). A date
     * before the start gives the first year. Null when the contract has no start date.
     */
    public static function contractYear(array $cover, string $date = ''): ?array
    {
        $startDate = substr((string)($cover['startDate'] ?? ''), 0, 10);
        if (!self::isDate($startDate)) return null;
        if (!self::isDate($date)) $date = date('Y-m-d');
        $base = new DateTimeImmutable($startDate);
        // Same arithmetic as the stored end date (start +1 year -1 day): contiguous windows, 29 February included.
        $years = max(0, (int)substr($date, 0, 4) - (int)$base->format('Y'));
        while ($years > 0 && $base->modify('+' . $years . ' years')->format('Y-m-d') > $date) $years--;
        return [
            $base->modify('+' . $years . ' years')->format('Y-m-d'),
            $base->modify('+' . ($years + 1) . ' years -1 day')->format('Y-m-d'),
        ];
    }

    /**
     * Amount already covered for the whole family of the contract (principal + dependants): part IPM of the approved,
     * billed or settled prises en charge with a date of care inside the contract year containing $date (Y-m-d,
     * default today; see contractYear()). 0 when the contract has no start date.
     */
    public static function familyConsumption(PDO $pdo, array $cover, string $date = ''): int
    {
        $ids = array_values(array_unique(array_map('intval', (array)($cover['memberIds'] ?? []))));
        $year = self::contractYear($cover, $date);
        if (!$ids || $year === null) return 0;
        $sql = 'SELECT COALESCE(SUM(part_ipm), 0) FROM prises_en_charge WHERE adherent_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ")
            AND statut IN ('approuvee', 'facturee', 'reglee') AND date_soins >= ? AND date_soins <= ?";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([...$ids, $year[0], $year[1]]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * French flag for staff and providers when the family limit of the contract is reached or 80 % consumed in the
     * contract year containing $date (Y-m-d, default today); null when the formula has no family limit, the contract
     * has no start date or below 80 %. Informative: claims are not capped on it.
     */
    public static function familyLimitFlag(PDO $pdo, array $cover, string $date = ''): ?string
    {
        $limit = (int)($cover['familyLimit'] ?? 0);
        if ($limit <= 0 || self::contractYear($cover, $date) === null) return null;
        $consumed = self::familyConsumption($pdo, $cover, $date);
        if ($consumed >= $limit) {
            return 'Plafond annuel de la famille atteint : ' . SubSupport::money($consumed) . ' consommés sur ' . SubSupport::money($limit);
        }
        if ($consumed * 5 >= $limit * 4) {
            return 'Plafond annuel de la famille bientôt atteint : reste ' . SubSupport::money($limit - $consumed) . ' sur ' . SubSupport::money($limit);
        }
        return null;
    }

    /**
     * Claim lines of the snapshot guarantees (typeActe set; the first line wins for a type): rate defaults to the
     * contract's coverage rate, ceiling null = frais réels. A ceiling without a known period counts per year.
     */
    private static function schedule(array $guarantees, int $coverageRate): array
    {
        $out = [];
        foreach ($guarantees as $g) {
            if (!is_array($g)) continue;
            $type = trim((string)($g['typeActe'] ?? ''));
            if ($type === '' || isset($out[$type])) continue;
            $ceiling = self::intOrNull($g['ceiling'] ?? null);
            $period = $ceiling !== null ? (string)($g['ceilingPeriod'] ?? '') : null;
            if ($ceiling !== null && !in_array($period, self::CEILING_PERIODS, true)) $period = 'par_an';
            $out[$type] = [
                'typeActe' => $type, 'label' => (string)($g['label'] ?? ''),
                'rate' => self::intOrNull($g['rate'] ?? null) ?? $coverageRate,
                'ceiling' => $ceiling, 'ceilingPeriod' => $period,
            ];
        }
        return array_values($out);
    }

    private static function isDate(string $value): bool
    {
        return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private static function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' || !is_numeric($value) ? null : (int)$value;
    }

    private static function text(array $w): string
    {
        return "Dans le délai d'attente : " . $w['label'] . ' (' . $w['months'] . " mois, jusqu'au " . SubSupport::frDate($w['endDate']) . ')';
    }
}
