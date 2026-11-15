<?php

/**
 * Annual S/P adjustment of the online-subscription portfolio (DESIGN §3, §7 "Ajustement annuel").
 *
 * Over a period (dates inclusive), for the contracts created from applications of the organization:
 *  - premiums = succeeded payments (online checkout + manual payments recorded by staff, both in mobile_payments)
 *               completed in the period;
 *  - claims   = remboursements.montant_rembourse (statut valide / paye) + prises_en_charge.part_ipm
 *               (statut approuvee / facturee / reglee) of the members of those contracts (principals and
 *               dependants), by date of care in the period;
 *  - ratio    = claims / premiums × 100, bracket and proposed majoration from settings.spAdjustment.
 *
 *   $sp = new SubscriptionAdjustment($pdo, $orgId);
 *   $result = $sp->compute('2026-01-01', '2026-12-31');
 *   $sp->record($result, 15, 'majoration', 'Validé en comité', $userId);
 */
final class SubscriptionAdjustment
{
    public function __construct(private PDO $pdo, private int $orgId) {}

    /**
     * @return array{periodStart:string, periodEnd:string, premiums:int, claims:int, ratio:?float,
     *               bracket:?array{min:int,max:?int,rate:?int,label:string}, proposedRate:?int, revision:bool, details:array}
     * @throws InvalidArgumentException
     */
    public function compute(string $from, string $to): array
    {
        $start = SubSupport::date($from);
        $end = SubSupport::date($to);
        if (!$start || !$end || $start > $end) throw new InvalidArgumentException('Période invalide (AAAA-MM-JJ, début ≤ fin).');
        [$from, $to] = [$start->format('Y-m-d'), $end->format('Y-m-d')];

        $policies = $this->pdo->prepare('SELECT DISTINCT p.id, p.adherent_id FROM sub_applications s JOIN mobile_policies p ON p.id = s.policy_id
            WHERE s.org_id = ? AND s.policy_id IS NOT NULL');
        $policies->execute([$this->orgId]);
        $rows = $policies->fetchAll(PDO::FETCH_ASSOC);
        $policyIds = array_map('intval', array_column($rows, 'id'));
        $members = array_map('intval', array_column($rows, 'adherent_id'));
        if ($policyIds) {
            $in = implode(',', array_fill(0, count($policyIds), '?'));
            $links = $this->pdo->prepare("SELECT dependent_id FROM adherent_links WHERE policy_id IN ($in)");
            $links->execute($policyIds);
            $members = array_values(array_unique([...$members, ...array_map('intval', $links->fetchAll(PDO::FETCH_COLUMN))]));
        }

        $online = $manual = $remb = $pec = 0;
        $paymentsCount = 0;
        if ($policyIds) {
            $in = implode(',', array_fill(0, count($policyIds), '?'));
            $stmt = $this->pdo->prepare("SELECT method, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM mobile_payments
                WHERE status = 'succeeded' AND policy_id IN ($in) AND DATE(completed_at) BETWEEN ? AND ? GROUP BY method");
            $stmt->execute([...$policyIds, $from, $to]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $paymentsCount += (int)$r['n'];
                if (isset(SubscriptionApplications::MANUAL_METHODS[$r['method']])) $manual += (int)$r['total'];
                else $online += (int)$r['total'];
            }
        }
        if ($members) {
            $in = implode(',', array_fill(0, count($members), '?'));
            $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(montant_rembourse), 0) FROM remboursements
                WHERE org_id = ? AND adherent_id IN ($in) AND statut IN ('valide', 'paye') AND date_soins BETWEEN ? AND ?");
            $stmt->execute([$this->orgId, ...$members, $from, $to]);
            $remb = (int)$stmt->fetchColumn();
            $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(part_ipm), 0) FROM prises_en_charge
                WHERE org_id = ? AND adherent_id IN ($in) AND statut IN ('approuvee', 'facturee', 'reglee') AND date_soins BETWEEN ? AND ?");
            $stmt->execute([$this->orgId, ...$members, $from, $to]);
            $pec = (int)$stmt->fetchColumn();
        }
        $premiums = $online + $manual;
        $claims = $remb + $pec;
        $ratio = $premiums > 0 ? round($claims * 100 / $premiums, 2) : null;
        $bracket = $ratio !== null ? self::bracket((array)(new SubscriptionSettings($this->pdo, $this->orgId))->get('spAdjustment'), $ratio) : null;

        return [
            'periodStart' => $from,
            'periodEnd' => $to,
            'premiums' => $premiums,
            'claims' => $claims,
            'ratio' => $ratio,
            'bracket' => $bracket,
            'proposedRate' => $bracket['rate'] ?? null,
            'revision' => $bracket !== null && $bracket['rate'] === null,
            'details' => [
                'contracts' => count($policyIds), 'members' => count($members), 'payments' => $paymentsCount,
                'onlinePayments' => $online, 'manualPayments' => $manual, 'reimbursements' => $remb, 'directBilling' => $pec,
            ],
        ];
    }

    /** The bracket of a ratio: min ≤ ratio < max + 1 (max null = no upper bound). */
    public static function bracket(array $brackets, float $ratio): ?array
    {
        foreach ($brackets as $b) {
            if ($ratio >= (float)$b['min'] && ($b['max'] === null || $ratio < (float)$b['max'] + 1)) return $b;
        }
        return null;
    }

    /** Stores the decision for a computed period. Returns the sub_adjustments id. */
    public function record(array $computed, ?int $decidedRate, string $decision, ?string $note, ?int $userId): int
    {
        $decision = trim($decision);
        if ($decision === '') throw new InvalidArgumentException('Décision requise.');
        if ($decidedRate !== null && ($decidedRate < 0 || $decidedRate > 500)) throw new InvalidArgumentException('Majoration décidée invalide (0 à 500 %).');
        $this->pdo->prepare('INSERT INTO sub_adjustments (org_id, period_start, period_end, premiums, claims, ratio, bracket, proposed_rate, decided_rate, decision, note, details, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $computed['periodStart'], $computed['periodEnd'], $computed['premiums'], $computed['claims'], $computed['ratio'],
                $computed['bracket']['label'] ?? null, $computed['proposedRate'], $decidedRate, mb_substr($decision, 0, 30),
                $note !== null && trim($note) !== '' ? trim($note) : null, SubSupport::json($computed['details']), $userId]);
        return (int)$this->pdo->lastInsertId();
    }

    /** Recorded decisions, newest first. */
    public function history(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare('SELECT a.*, u.full_name AS user_name FROM sub_adjustments a LEFT JOIN users u ON u.id = a.created_by
            WHERE a.org_id = ? ORDER BY a.id DESC LIMIT ' . max(1, min(500, $limit)));
        $stmt->execute([$this->orgId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
