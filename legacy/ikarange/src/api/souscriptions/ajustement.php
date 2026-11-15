<?php

/**
 * Annual S/P adjustment of the online-subscription portfolio (DESIGN §3, §7 "Ajustement annuel").
 *
 * GET  /api/souscriptions/ajustement?from=Y-m-d&to=Y-m-d   (default: the last 12 months)
 *   → {data: SubscriptionAdjustment::compute() + {brackets, contracts: [per-contract breakdown]}, history: [...]}
 * POST /api/souscriptions/ajustement  {from, to, decision: majoration|revision_tarifaire, decidedRate?, note?}
 *   The period is recomputed on the server, then the decision is stored in sub_adjustments. → {ok, id}
 *
 * Per-contract breakdown, same rules as compute(): succeeded payments completed in the period; claims of the
 * contract's members (principal + dependants) by date of care in the period. A member's claims are counted once,
 * on their latest contract, so the breakdown adds up to the portfolio totals.
 */

require __DIR__ . '/_guard.php';

const SUB_ADJUSTMENT_DECISIONS = ['majoration' => 'Majoration', 'revision_tarifaire' => 'Révision tarifaire'];

function subAdjustmentPeriod(array $source): array
{
    $to = trim((string)($source['to'] ?? '')) ?: date('Y-m-d');
    $from = trim((string)($source['from'] ?? ''));
    if ($from === '' && ($end = SubSupport::date($to))) {
        $from = $end->modify('-12 months')->modify('+1 day')->format('Y-m-d');
    }
    return [$from, $to];
}

/** @return list<array> one row per contract issued from an application of the organization */
function subAdjustmentContracts(PDO $pdo, int $orgId, string $from, string $to): array
{
    $stmt = $pdo->prepare("SELECT DISTINCT p.id, p.number, p.adherent_id, p.status, p.start_date, p.end_date, p.total_premium,
            s.id AS application_id, s.number AS application_number, a.prenom, a.nom,
            JSON_UNQUOTE(JSON_EXTRACT(p.snapshot, '$.formula.name')) AS formula
        FROM sub_applications s
        JOIN mobile_policies p ON p.id = s.policy_id
        JOIN adherents a ON a.id = p.adherent_id AND a.org_id = s.org_id
        WHERE s.org_id = ? AND s.policy_id IS NOT NULL
        ORDER BY p.id");
    $stmt->execute([$orgId]);
    $contracts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$contracts) return [];
    $ids = array_map('intval', array_column($contracts, 'id'));
    $in = implode(',', array_fill(0, count($ids), '?'));

    // Members of each contract; a member belongs to their latest contract for the claims.
    $members = [];
    foreach ($contracts as $c) $members[(int)$c['id']] = [(int)$c['adherent_id']];
    $stmt = $pdo->prepare("SELECT policy_id, dependent_id FROM adherent_links WHERE policy_id IN ($in)");
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $link) $members[(int)$link['policy_id']][] = (int)$link['dependent_id'];
    $owner = [];
    foreach ($members as $policyId => $list) {
        foreach ($list as $memberId) $owner[$memberId] = max($owner[$memberId] ?? 0, $policyId);
    }

    $paid = [];
    $stmt = $pdo->prepare("SELECT policy_id, COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM mobile_payments
        WHERE status = 'succeeded' AND policy_id IN ($in) AND DATE(completed_at) BETWEEN ? AND ? GROUP BY policy_id");
    $stmt->execute([...$ids, $from, $to]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $paid[(int)$r['policy_id']] = ['count' => (int)$r['n'], 'total' => (int)$r['total']];

    $claims = [];
    if ($owner) {
        $memberIds = array_keys($owner);
        $min = implode(',', array_fill(0, count($memberIds), '?'));
        $queries = [
            'reimbursements' => "SELECT adherent_id, COALESCE(SUM(montant_rembourse), 0) AS total FROM remboursements
                WHERE org_id = ? AND adherent_id IN ($min) AND statut IN ('valide', 'paye') AND date_soins BETWEEN ? AND ? GROUP BY adherent_id",
            'directBilling' => "SELECT adherent_id, COALESCE(SUM(part_ipm), 0) AS total FROM prises_en_charge
                WHERE org_id = ? AND adherent_id IN ($min) AND statut IN ('approuvee', 'facturee', 'reglee') AND date_soins BETWEEN ? AND ? GROUP BY adherent_id",
        ];
        foreach ($queries as $kind => $sql) {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$orgId, ...$memberIds, $from, $to]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $policyId = $owner[(int)$r['adherent_id']];
                $claims[$policyId][$kind] = ($claims[$policyId][$kind] ?? 0) + (int)$r['total'];
            }
        }
    }

    return array_map(function (array $c) use ($members, $paid, $claims) {
        $id = (int)$c['id'];
        $premiums = $paid[$id]['total'] ?? 0;
        $reimbursements = $claims[$id]['reimbursements'] ?? 0;
        $direct = $claims[$id]['directBilling'] ?? 0;
        $total = $reimbursements + $direct;
        return [
            'policyId' => $id, 'number' => $c['number'], 'status' => $c['status'],
            'applicationId' => (int)$c['application_id'], 'applicationNumber' => $c['application_number'],
            'holder' => trim($c['prenom'] . ' ' . $c['nom']), 'formula' => $c['formula'],
            'startDate' => $c['start_date'], 'endDate' => $c['end_date'], 'annualPremium' => (int)$c['total_premium'],
            'members' => count(array_unique($members[$id] ?? [])),
            'premiums' => $premiums, 'payments' => $paid[$id]['count'] ?? 0,
            'reimbursements' => $reimbursements, 'directBilling' => $direct, 'claims' => $total,
            'ratio' => $premiums > 0 ? round($total * 100 / $premiums, 2) : null,
        ];
    }, $contracts);
}

subTry(function () use ($oid, $userId) {
    $pdo = db();
    $adjustment = new SubscriptionAdjustment($pdo, $oid);

    if (requestMethod() === 'POST') {
        $input = jsonInput();
        [$from, $to] = subAdjustmentPeriod($input);
        $computed = $adjustment->compute($from, $to);
        $decision = (string)($input['decision'] ?? '');
        if (!isset(SUB_ADJUSTMENT_DECISIONS[$decision])) {
            throw new SubscriptionException(422, 'invalid_request', 'Décision : majoration ou révision tarifaire.', ['decision' => 'Décision requise.']);
        }
        $rate = null;
        if ($decision === 'majoration') {
            $raw = $input['decidedRate'] ?? null;
            if (!is_numeric($raw) || (int)$raw != $raw) {
                throw new SubscriptionException(422, 'invalid_request', 'Majoration décidée : pourcentage entier requis.', ['decidedRate' => 'Pourcentage requis.']);
            }
            $rate = (int)$raw;
        }
        $note = isset($input['note']) && is_string($input['note']) ? mb_substr($input['note'], 0, 2000) : null;
        $id = $adjustment->record($computed, $rate, $decision, $note, $userId);
        jsonResponse(['ok' => true, 'id' => $id]);
    }

    [$from, $to] = subAdjustmentPeriod($_GET);
    $computed = $adjustment->compute($from, $to);
    $computed['brackets'] = (array)(new SubscriptionSettings($pdo, $oid))->get('spAdjustment');
    $computed['contracts'] = subAdjustmentContracts($pdo, $oid, $computed['periodStart'], $computed['periodEnd']);
    $history = array_map(function (array $h) {
        $h['details'] = $h['details'] !== null ? SubSupport::decode($h['details']) : null;
        $h['decisionLabel'] = SUB_ADJUSTMENT_DECISIONS[$h['decision']] ?? $h['decision'];
        return $h;
    }, $adjustment->history());
    jsonResponse(['data' => $computed, 'history' => $history, 'decisions' => SUB_ADJUSTMENT_DECISIONS]);
});
