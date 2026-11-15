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
 */
final class SubscriptionCoverage
{
    /** Claim / care types → waiting-period code (dentaire only when the description mentions a prosthesis). */
    private const TYPE_PERIODS = ['optique' => 'optique', 'maternite' => 'maternite'];

    /**
     * The active online contract covering a member (principal or dependant):
     * {policyId, number, adherentId, principalId, coverageRate, startDate, endDate, formulaName,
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
        return [
            'policyId' => (int)$policy['id'],
            'number' => $policy['number'],
            'adherentId' => $adherentId,
            'principalId' => (int)$policy['adherent_id'],
            'coverageRate' => (int)$policy['coverage_rate'],
            'startDate' => $policy['start_date'],
            'endDate' => $policy['end_date'],
            'formulaName' => (string)($snapshot['formula']['name'] ?? ''),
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

    private static function text(array $w): string
    {
        return "Dans le délai d'attente : " . $w['label'] . ' (' . $w['months'] . " mois, jusqu'au " . SubSupport::frDate($w['endDate']) . ')';
    }
}
