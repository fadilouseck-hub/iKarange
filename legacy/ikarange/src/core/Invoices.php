<?php

/**
 * Provider and company invoices (factures_prestataires, factures_entreprises): status ↔ paid amount, payment date,
 * and the figures of the printed statements (etat.php / etat-global.php of both families).
 *
 * Rules, the same for both families (normalisePayment()):
 *  - statut 'payee'             → paid = total (a lower amount is raised to the total);
 *  - total > 0 and paid ≥ total → statut 'payee';
 *  - 0 < paid < total while 'en_attente' or 'validee' → statut 'partiel';
 *  - paid stays within [0, total] (the APIs refuse a larger amount before calling this);
 *  - date_paiement: the date the invoice became 'payee' (kept while it stays 'payee'), cleared when it is not 'payee'.
 * 'rejetee' (provider invoices only, paymentFields(..., allowRejection: true)): reason required (motif_rejet), nothing
 * paid, only from 'en_attente' or 'validee', and final (the provider submits a corrected invoice); nothing is left to
 * pay on it. releasePecs() puts its prises en charge back to "to invoice".
 * Rows saved before these rules (statut 'payee' with paid 0) are read through effectivePaid() / paidSql(): every
 * display shows them as fully paid; database/fix_paid_invoices.php stores the amount (unsettledPaidRows / settlePaidRows).
 *
 * No dependency on the rest of the site (no db(), no jsonResponse()): usable from the CLI and the tests.
 */
final class Invoices
{
    public const STATUTS = ['en_attente', 'validee', 'partiel', 'payee', 'rejetee'];

    /** Statuses an invoice can be rejected from (nothing paid yet). */
    public const REJECTABLE_FROM = ['en_attente', 'validee'];

    /** Length bounds of the rejection reason. */
    public const MOTIF_MIN = 3;
    public const MOTIF_MAX = 500;

    /** Labels shown to providers (portal "Mes factures"). The back office keeps its own short labels. */
    public const STATUT_LABELS = [
        'en_attente' => 'En attente',
        'validee'    => 'Validée',
        'partiel'    => 'Partiellement payée',
        'payee'      => 'Payée',
        'rejetee'    => 'Rejetée',
    ];

    /** Statuses of the prises en charge listed on a statement. */
    public const STATEMENT_PEC_STATUTS = ['approuvee', 'facturee', 'reglee'];

    /** Statement window of an invoice that has no period: the invoice date and this many months before it. */
    public const FALLBACK_PERIOD_MONTHS = 3;

    public static function isStatut(string $statut): bool
    {
        return in_array($statut, self::STATUTS, true);
    }

    /** 'Y-m-d' of a real calendar date, else null. */
    public static function validDate(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) return null;
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $value : null;
    }

    /**
     * Status, paid amount and payment date kept consistent.
     *
     * @param string|null $currentDatePaiement the payment date to keep if the invoice is (still) paid: the date sent by
     *                                         staff, else the one already stored; null → $today
     * @param string|null $today               'Y-m-d' (tests); default the current date
     * @return array{0:int, 1:string, 2:?string} [paid, statut, date_paiement]
     * @throws InvalidArgumentException unknown statut
     */
    public static function normalisePayment(int $total, int $paid, string $statut, ?string $currentDatePaiement, ?string $today = null): array
    {
        if (!self::isStatut($statut)) {
            throw new InvalidArgumentException('Statut de facture invalide');
        }
        $total = max(0, $total);
        $paid = min(max(0, $paid), $total);
        if ($statut === 'rejetee') {
            return [0, 'rejetee', null];
        }

        if ($statut === 'payee') {
            $paid = $total;
        } elseif ($total > 0 && $paid >= $total) {
            $statut = 'payee';
        } elseif ($paid > 0 && in_array($statut, ['en_attente', 'validee'], true)) {
            $statut = 'partiel';
        }

        $date = null;
        if ($statut === 'payee') {
            $date = self::validDate($currentDatePaiement) ?? self::validDate($today) ?? date('Y-m-d');
        }
        return [$paid, $statut, $date];
    }

    /**
     * Validated and normalised fields of a create ($existing = []) or an update (keys missing from $input keep the
     * stored values) of either family, from the JSON body of the back office.
     *
     * date_paiement: the date sent (must not be in the future), else the stored one while the invoice stays paid,
     * else today when it becomes paid. An invoice already 'payee' before payment dates were recorded keeps an unknown
     * date (null) rather than getting today's.
     *
     * 'rejetee' only with $allowRejection (provider invoices): see the class comment; motif_rejet from the body, else
     * the stored one. motif_rejet is null for every other status.
     *
     * @return array{montant_total:int, montant_paye:int, statut:string, date_paiement:?string, date_facture:?string,
     *               date_echeance:?string, motif_rejet:?string}
     * @throws InvalidArgumentException French message, for a 422 answer
     */
    public static function paymentFields(array $input, array $existing = [], ?string $today = null, bool $allowRejection = false): array
    {
        $today = self::validDate($today) ?? date('Y-m-d');
        $total = self::amount($input, $existing, 'montant_total', 'Le montant total');
        $paid = self::amount($input, $existing, 'montant_paye', 'Le montant payé');
        $statut = $input['statut'] ?? $existing['statut'] ?? 'en_attente';
        $statut = is_string($statut) ? trim($statut) : '';
        if (!self::isStatut($statut) || ($statut === 'rejetee' && !$allowRejection)) {
            throw new InvalidArgumentException('Statut de facture invalide');
        }
        $before = $existing['statut'] ?? null;
        if ($before === 'rejetee' && $statut !== 'rejetee') {
            throw new InvalidArgumentException('Facture rejetée : elle ne peut plus changer de statut. Le prestataire soumet une nouvelle facture.');
        }
        $motif = null;
        if ($statut === 'rejetee') {
            if ($before !== null && $before !== 'rejetee' && !in_array($before, self::REJECTABLE_FROM, true)) {
                throw new InvalidArgumentException('Une facture déjà payée en tout ou partie ne peut pas être rejetée');
            }
            if ($paid > 0 && $before !== 'rejetee') {
                throw new InvalidArgumentException('Une facture rejetée ne peut pas avoir de montant payé');
            }
            $paid = 0;
            $motif = $input['motif_rejet'] ?? $existing['motif_rejet'] ?? '';
            $motif = is_string($motif) ? trim(preg_replace('/\s+/u', ' ', $motif) ?? '') : '';
            if (mb_strlen($motif) < self::MOTIF_MIN) {
                throw new InvalidArgumentException('Indiquez le motif du rejet');
            }
            if (mb_strlen($motif) > self::MOTIF_MAX) {
                throw new InvalidArgumentException('Le motif du rejet ne peut pas dépasser ' . self::MOTIF_MAX . ' caractères');
            }
        }
        if ($paid > $total) {
            throw new InvalidArgumentException('Le montant payé (' . self::money($paid) . ') dépasse le montant total (' . self::money($total) . ')');
        }

        $dates = [];
        foreach (['date_facture' => 'Date de facture invalide', 'date_echeance' => "Date d'échéance invalide"] as $key => $message) {
            $value = $input[$key] ?? $existing[$key] ?? null;
            $value = is_string($value) ? trim($value) : $value;
            if ($value === null || $value === '') {
                $dates[$key] = null;
            } elseif (($dates[$key] = self::validDate($value)) === null) {
                throw new InvalidArgumentException($message);
            }
        }

        $requested = $input['date_paiement'] ?? null;
        $requested = is_string($requested) ? trim($requested) : $requested;
        if ($requested === '') $requested = null;
        if ($requested !== null) {
            $requested = self::validDate($requested);
            if ($requested === null) throw new InvalidArgumentException('Date de paiement invalide');
            if ($requested > $today) throw new InvalidArgumentException('La date de paiement ne peut pas être dans le futur');
        }
        $wasPaid = ($existing['statut'] ?? null) === 'payee';
        $keep = $requested ?? ($wasPaid ? self::validDate($existing['date_paiement'] ?? null) : null);
        [$paid, $statut, $datePaiement] = self::normalisePayment($total, $paid, $statut, $keep, $today);
        if ($statut === 'payee' && $wasPaid && $keep === null) {
            $datePaiement = null; // paid before payment dates were recorded: unknown, not today
        }

        return [
            'montant_total' => $total,
            'montant_paye'  => $paid,
            'statut'        => $statut,
            'date_paiement' => $datePaiement,
            'date_facture'  => $dates['date_facture'],
            'date_echeance' => $dates['date_echeance'],
            'motif_rejet'   => $motif,
        ];
    }

    /**
     * Puts the prises en charge of a rejected provider invoice back to "to invoice" ('facturee' → 'approuvee'), so the
     * provider can submit a corrected invoice: the provider's prises en charge of the invoice's period (and company,
     * when it has one), like statement(). Only for an invoice with a period (portal or generated invoices): without
     * one, nothing is changed. Returns the number of prises en charge released.
     */
    public static function releasePecs(PDO $pdo, array $facture): int
    {
        $start = self::validDate($facture['periode_debut'] ?? null);
        $end = self::validDate($facture['periode_fin'] ?? null);
        if ($start === null && $end === null) return 0;
        [$start, $end] = self::statementPeriod($facture);
        $where = ["pec.org_id = ?", "pec.prestataire_id = ?", "pec.statut = 'facturee'"];
        $params = [(int)$facture['org_id'], (int)$facture['prestataire_id']];
        if (!empty($facture['entreprise_id'])) {
            $where[] = 'pec.adherent_id IN (SELECT a.id FROM adherents a WHERE a.entreprise_id = ? AND a.org_id = pec.org_id)';
            $params[] = (int)$facture['entreprise_id'];
        }
        if ($start !== null) { $where[] = 'pec.date_soins >= ?'; $params[] = $start; }
        if ($end !== null) { $where[] = 'pec.date_soins <= ?'; $params[] = $end; }
        $stmt = $pdo->prepare("UPDATE prises_en_charge pec SET pec.statut = 'approuvee' WHERE " . implode(' AND ', $where));
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    /** Amount actually settled: a 'payee' invoice counts as fully paid even when its stored amount is lower. */
    public static function effectivePaid(array $row): int
    {
        $paid = max(0, (int)($row['montant_paye'] ?? 0));
        $total = max(0, (int)($row['montant_total'] ?? 0));
        return ($row['statut'] ?? '') === 'payee' ? max($paid, $total) : $paid;
    }

    /** What is left to pay on the invoice amount: 0 when 'payee'. */
    public static function remaining(array $row): int
    {
        if (in_array($row['statut'] ?? '', ['payee', 'rejetee'], true)) return 0;
        return max(0, (int)($row['montant_total'] ?? 0) - self::effectivePaid($row));
    }

    /** Invoice tables of both families (data fix below). */
    public const TABLES = ['factures_prestataires', 'factures_entreprises'];

    /**
     * Rows saved before the payment rules: statut 'payee' with less than the total paid (database/fix_paid_invoices.php).
     * @return list<array{table:string, id:int, org_id:int, numero:string, montant_total:int, montant_paye:int}>
     */
    public static function unsettledPaidRows(PDO $pdo, ?int $orgId = null): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $sql = "SELECT id, org_id, numero, montant_total, montant_paye FROM $table WHERE statut = 'payee' AND montant_paye < montant_total"
                . ($orgId ? ' AND org_id = ' . (int)$orgId : '') . ' ORDER BY org_id, id';
            foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[] = ['table' => $table, 'id' => (int)$r['id'], 'org_id' => (int)$r['org_id'], 'numero' => (string)$r['numero'],
                    'montant_total' => (int)$r['montant_total'], 'montant_paye' => (int)$r['montant_paye']];
            }
        }
        return $rows;
    }

    /**
     * Sets montant_paye = montant_total on those rows, in one transaction. The payment date stays as stored (unknown
     * for rows saved before it was recorded). Only rows still matching are changed: re-running changes nothing.
     * @param list<array{table:string, id:int}> $rows from unsettledPaidRows() @return int rows changed
     */
    public static function settlePaidRows(PDO $pdo, array $rows): int
    {
        $changed = 0;
        $pdo->beginTransaction();
        try {
            foreach ($rows as $r) {
                if (!in_array($r['table'], self::TABLES, true)) throw new InvalidArgumentException('Invalid table');
                $stmt = $pdo->prepare("UPDATE {$r['table']} SET montant_paye = montant_total WHERE id = ? AND statut = 'payee' AND montant_paye < montant_total");
                $stmt->execute([(int)$r['id']]);
                $changed += $stmt->rowCount();
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $changed;
    }

    /** SQL expression of effectivePaid() for a table alias (e.g. "f"). */
    public static function paidSql(string $alias): string
    {
        $a = self::alias($alias);
        return "(CASE WHEN $a.statut = 'payee' THEN GREATEST($a.montant_paye, $a.montant_total) ELSE $a.montant_paye END)";
    }

    /** SQL expression of remaining() for a table alias. */
    public static function remainingSql(string $alias): string
    {
        $a = self::alias($alias);
        return "(CASE WHEN $a.statut IN ('payee', 'rejetee') THEN 0 ELSE GREATEST($a.montant_total - $a.montant_paye, 0) END)";
    }

    /**
     * Dates of the prises en charge a statement lists: [start|null, end|null] (null = open bound).
     *  1. the invoice's period columns (portal invoices, generated provider invoices), the end defaulting to the
     *     invoice date (nothing after it can be on the invoice);
     *  2. "YYYY-MM-DD au YYYY-MM-DD" in the observations (invoices generated before the period columns);
     *  3. the invoice date and FALLBACK_PERIOD_MONTHS months before it.
     */
    public static function statementPeriod(array $facture): array
    {
        $start = self::validDate($facture['periode_debut'] ?? null);
        $end = self::validDate($facture['periode_fin'] ?? null);
        if ($start !== null || $end !== null) {
            return [$start, $end ?? self::validDate($facture['date_facture'] ?? null)];
        }
        if (preg_match('/(\d{4}-\d{2}-\d{2})\s+au\s+(\d{4}-\d{2}-\d{2})/', (string)($facture['observations'] ?? ''), $m)
            && self::validDate($m[1]) !== null && self::validDate($m[2]) !== null) {
            return [$m[1], $m[2]];
        }
        $end = self::validDate($facture['date_facture'] ?? null) ?? date('Y-m-d');
        // Same day N months before, the last day of that month when it is shorter (31 May → 28/29 February).
        [$y, $m, $d] = array_map('intval', explode('-', $end));
        $first = (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->modify('-' . self::FALLBACK_PERIOD_MONTHS . ' months');
        $start = $first->setDate((int)$first->format('Y'), (int)$first->format('m'), min($d, (int)$first->format('t')));
        return [$start->format('Y-m-d'), $end];
    }

    /**
     * Figures of a printed statement.
     *
     * $family 'prestataire': the provider's prises en charge in the period, restricted to the invoice's company when
     * it has one (portal invoices are per company). 'entreprise': the prises en charge of the company's members.
     * The detail is recomputed from the prises en charge (no link between a prise en charge and an invoice); the
     * covered total ("Part prise en charge") is the base of NET À PAYER = 0 when 'payee', else max(0, base − paid).
     *
     * @param array $facture the invoice row (org_id, statut, montant_total, montant_paye, date_paiement, period, …)
     * @return array{dateDebut:?string, dateFin:?string, prestations:list<array>, totalMontant:int, totalPartIpm:int,
     *               totalPartAdherent:int, montantPaye:int, netAPayer:int, datePaiement:?string, nbPrestations:int,
     *               nbAdherents:int}
     */
    public static function statement(PDO $pdo, string $family, array $facture): array
    {
        [$start, $end] = self::statementPeriod($facture);
        $where = ['pec.org_id = ?'];
        $params = [(int)$facture['org_id']];
        if ($family === 'prestataire') {
            $where[] = 'pec.prestataire_id = ?';
            $params[] = (int)$facture['prestataire_id'];
            if (!empty($facture['entreprise_id'])) {
                $where[] = 'a.entreprise_id = ?';
                $params[] = (int)$facture['entreprise_id'];
            }
        } elseif ($family === 'entreprise') {
            $where[] = 'a.entreprise_id = ?';
            $params[] = (int)$facture['entreprise_id'];
        } else {
            throw new InvalidArgumentException('Unknown invoice family');
        }
        $where[] = "pec.statut IN ('" . implode("', '", self::STATEMENT_PEC_STATUTS) . "')";
        if ($start !== null) {
            $where[] = 'pec.date_soins >= ?';
            $params[] = $start;
        }
        if ($end !== null) {
            $where[] = 'pec.date_soins <= ?';
            $params[] = $end;
        }
        $stmt = $pdo->prepare('
            SELECT pec.date_soins, pec.type_acte, pec.montant_total, pec.part_ipm, pec.part_adherent,
                   CONCAT(UPPER(a.nom), \' \', a.prenom) AS adherent_nom, a.matricule
            FROM prises_en_charge pec
            LEFT JOIN adherents a ON a.id = pec.adherent_id
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY pec.date_soins DESC, pec.id DESC
        ');
        $stmt->execute($params);
        $prestations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $totalMontant = $totalPartIpm = $totalPartAdherent = 0;
        foreach ($prestations as $p) {
            $totalMontant += (int)$p['montant_total'];
            $totalPartIpm += (int)$p['part_ipm'];
            $totalPartAdherent += (int)$p['part_adherent'];
        }
        $paid = self::effectivePaid($facture);
        $isPaid = ($facture['statut'] ?? '') === 'payee';

        return [
            'dateDebut'         => $start,
            'dateFin'           => $end,
            'prestations'       => $prestations,
            'totalMontant'      => $totalMontant,
            'totalPartIpm'      => $totalPartIpm,
            'totalPartAdherent' => $totalPartAdherent,
            'montantPaye'       => $paid,
            'netAPayer'         => $isPaid || ($facture['statut'] ?? '') === 'rejetee' ? 0 : max(0, $totalPartIpm - $paid),
            'datePaiement'      => $isPaid ? self::validDate($facture['date_paiement'] ?? null) : null,
            'nbPrestations'     => count($prestations),
            'nbAdherents'       => count(array_unique(array_column($prestations, 'adherent_nom'))),
        ];
    }

    /** Whole F CFA amount of the body: missing or empty → the stored value / 0; refused when not a number or negative. */
    private static function amount(array $input, array $existing, string $key, string $label): int
    {
        $value = $input[$key] ?? $existing[$key] ?? 0;
        if (is_string($value)) $value = trim($value);
        if ($value === '') return 0;
        if (is_bool($value) || !is_numeric($value)) {
            throw new InvalidArgumentException("$label est invalide");
        }
        $amount = (float)$value;
        if ($amount < 0) throw new InvalidArgumentException("$label ne peut pas être négatif");
        if ($amount > 999999999999) throw new InvalidArgumentException("$label est trop élevé");
        return (int)round($amount);
    }

    private static function money(int $amount): string
    {
        return number_format($amount, 0, ',', ' ') . ' F';
    }

    private static function alias(string $alias): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('Invalid SQL alias');
        }
        return $alias;
    }
}
