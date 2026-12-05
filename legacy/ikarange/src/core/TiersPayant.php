<?php

/**
 * Tiers payant (provider portal) rules shared by the portal APIs, the back-office prise en charge forms, the pharmacy
 * dispensing of ordonnances and the closing of teleconsultations:
 *
 *   computePecShares(db(), $adherentId, $orgId, 'consultation', '', '2026-11-16', 25000, ['description' => $motif])
 *       → taux, part IPM / adhérent with the annual and per-act ceilings, alerts (see TiersPayant::shares())
 *   requirePrestataireActif()            portal session re-checked against the database (account active, provider
 *                                        agréé); refreshes prestataire_type / prestataire_statut in the session
 *   requirePrestataireType(['pharmacie']) same, plus the provider type (403 otherwise)
 *   TiersPayant::acteForPec(...)          the nomenclature act chosen in a form, checked (org, active, type)
 *   TiersPayant::tariffCheck(...)         amount above the act's tariff: flag (default), cap or refuse (staff setting
 *                                         tariffPolicy($pdo, $orgId), Nomenclature des actes; env TP_DEPASSEMENT_TARIF fallback)
 *
 * Load with require_once basePath('src/core/TiersPayant.php') (needs src/bootstrap.php: db(), lookupBareme(),
 * calculerConsommationActe(), requirePrestataire()).
 */
require_once __DIR__ . '/PlatformSettings.php';

final class TiersPayant
{
    /** Types of care of a prise en charge (prises_en_charge.type_acte ENUM), in the portal's order, with their labels. */
    public const TYPES_ACTE = [
        'consultation' => 'Consultation', 'hospitalisation' => 'Hospitalisation', 'pharmacie' => 'Pharmacie',
        'analyse' => 'Analyse', 'imagerie' => 'Imagerie', 'chirurgie' => 'Chirurgie', 'dentaire' => 'Dentaire',
        'optique' => 'Optique', 'maternite' => 'Maternité', 'autre' => 'Autre',
    ];

    /** Maternité sub-types (separate lines of the online contracts' schedule). */
    public const SOUS_TYPES_MATERNITE = [
        'maternite_simple' => 'Accouchement simple', 'maternite_multiple' => 'Accouchement multiple',
        'maternite_chirurgicale' => 'Accouchement chirurgical', 'maternite_suivi' => 'Suivi pré/post-natal',
    ];

    /** Provider types (prestataires.type ENUM) with their labels. */
    public const PRESTATAIRE_TYPES = [
        'clinique' => 'Clinique', 'hopital' => 'Hôpital', 'pharmacie' => 'Pharmacie', 'laboratoire' => 'Laboratoire',
        'centre_imagerie' => "Centre d'imagerie", 'dentiste' => 'Dentiste',
    ];

    /**
     * Coverage rate of a portal prise en charge when neither a barème line nor an online contract applies. Unchanged
     * behaviour of the portal (the back-office lookup uses entreprises.taux_prise_en_charge instead: open question).
     */
    public const TAUX_PAR_DEFAUT = 70;

    /** Statuses whose part IPM counts against the ceilings. */
    public const STATUTS_CONSOMMES = ['approuvee', 'facturee', 'reglee'];

    /**
     * What happens when the amount entered is above the tariff of the chosen act (env TP_DEPASSEMENT_TARIF):
     *   signaler  (default) accepted, flagged in the observations for staff (like the waiting-period flag)
     *   plafonner the amount is brought down to the tariff (flagged too)
     *   refuser   422
     * The insurer's rule is unknown (open question): the default is the safest one that changes nothing for providers.
     */
    public const TARIF_POLICIES = ['signaler', 'plafonner', 'refuser'];

    public const FLAG_TARIF = '[TARIF NOMENCLATURE]';
    public const FLAG_DELAI = "[DÉLAI D'ATTENTE]";

    public const MSG_SESSION = 'Session expirée, veuillez vous reconnecter';
    public const MSG_NON_AGREE = "Votre établissement n'est plus agréé (suspendu ou résilié) : cette opération est impossible. Contactez le gestionnaire.";

    /** Label of a type of care ('maternite' → 'Maternité'); unknown values are returned as they are. */
    public static function typeLabel(?string $type): string
    {
        return self::TYPES_ACTE[(string)$type] ?? (string)$type;
    }

    public static function sousTypeLabel(?string $sousType): string
    {
        return self::SOUS_TYPES_MATERNITE[(string)$sousType] ?? (string)$sousType;
    }

    /** Sub-type kept only for maternité and one of the 4 known values, else ''. */
    public static function normaliseSousType(string $type, string $sousType): string
    {
        return $type === 'maternite' && isset(self::SOUS_TYPES_MATERNITE[$sousType]) ? $sousType : '';
    }

    /** "CODE — Libellé" of a prise en charge's act snapshot, '' when none. */
    public static function acteText(?string $code, ?string $libelle): string
    {
        $code = trim((string)$code);
        $libelle = trim((string)$libelle);
        if ($code === '' && $libelle === '') return '';
        return $code !== '' && $libelle !== '' ? $code . ' — ' . $libelle : ($code !== '' ? $code : $libelle);
    }

    /**
     * Date of care check: Y-m-d, a real date, not after today (server time zone). Null when valid, else a French
     * message. An empty value is refused by the callers that require one.
     */
    public static function dateSoinsError(string $date, ?string $today = null): ?string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            return 'Date des soins invalide (format AAAA-MM-JJ attendu)';
        }
        if ($date > ($today ?? date('Y-m-d'))) return 'La date des soins ne peut pas être dans le futur';
        return null;
    }

    // ── Shares of a prise en charge ─────────────────────

    /**
     * Rate and shares of a prise en charge, exactly as POST /api/tiers-payant/pec stores them (extracted from it):
     *   rate: the barème line (online contract schedule first, then the company barème: lookupBareme()), else the online
     *         contract's rate, else TAUX_PAR_DEFAUT;
     *   part IPM = round(montant × rate / 100), capped at what is left of the member's annual limit (adherents.
     *         plafond_annuel, 0 = unlimited; consumption of the YEAR OF THE DATE OF CARE) and at the act ceiling of the
     *         barème line (per event, or what is left for the year / 2 years: calculerConsommationActe()).
     * Consumption = part IPM of the approved, billed and settled prises en charge (pending ones do not count).
     *
     * $opts: description (motif and act label: waiting-period detection, e.g. dental prosthesis), excludePecId (a
     *        prise en charge left out of the consumption, the one being edited).
     * @return array{taux:float, part_ipm:int, part_adherent:int, part_ipm_brute:int, source:string, bareme:?array,
     *   bareme_libelle:?string, plafond_annuel:int, consomme_annuel:int, disponible_annuel:?int, plafond_acte:?int,
     *   periode_plafond:?string, consomme_acte:int, disponible_acte:?int, plafonnement:list<string>,
     *   delai_attente:?string, alertes:list<string>, contrat_en_ligne:bool}
     * @throws InvalidArgumentException when the member is not in the organization
     */
    public static function shares(PDO $pdo, int $adherentId, int $orgId, string $type, string $sousType, string $dateSoins, int $montant, array $opts = []): array
    {
        $stmt = $pdo->prepare('SELECT plafond_annuel FROM adherents WHERE id = ? AND org_id = ?');
        $stmt->execute([$adherentId, $orgId]);
        $adherent = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$adherent) throw new InvalidArgumentException('Adhérent introuvable');
        $sousType = self::normaliseSousType($type, $sousType);
        $montant = max(0, $montant);
        $excludePecId = (int)($opts['excludePecId'] ?? 0);

        $bareme = lookupBareme($adherentId, $orgId, $type, $sousType);
        $taux = $bareme ? (float)$bareme['taux_couverture'] : (float)self::TAUX_PAR_DEFAUT;
        $source = $bareme ? (string)($bareme['source'] ?? 'entreprise') : 'defaut';

        // Online-subscription contracts (docs/subscription/DESIGN.md §9): the formula's coverage rate, and care inside a
        // waiting period is accepted but flagged for staff. Company-plan members: nothing changes.
        require_once basePath('src/core/Subscription/autoload.php');
        $online = SubscriptionCoverage::forMember($pdo, $adherentId);
        $delai = null;
        $alertes = [];
        if ($online) {
            if (!$bareme) {
                $taux = (float)$online['coverageRate'];
                $source = 'contrat_en_ligne_taux';
            }
            $delai = SubscriptionCoverage::waitingPeriodFlag($online, $type, $dateSoins, trim((string)($opts['description'] ?? '')) . ' ' . $sousType);
            if ($delai !== null) $alertes[] = $delai;
            try {
                $family = SubscriptionCoverage::familyLimitFlag($pdo, $online, $dateSoins);
                if ($family !== null) $alertes[] = $family;
            } catch (Throwable $e) {
                error_log('TiersPayant::shares family limit: ' . $e->getMessage());
            }
        }

        // Annual limit of the member: consumption of the year of the date of care.
        $year = (int)substr($dateSoins, 0, 4) ?: (int)date('Y');
        $params = [$adherentId, $orgId, $year];
        $exclude = '';
        if ($excludePecId > 0) {
            $exclude = ' AND id <> ?';
            $params[] = $excludePecId;
        }
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(part_ipm), 0) FROM prises_en_charge
            WHERE adherent_id = ? AND org_id = ? AND statut IN ('approuvee', 'facturee', 'reglee') AND YEAR(date_soins) = ?$exclude");
        $stmt->execute($params);
        $consomme = (int)$stmt->fetchColumn();
        $plafond = (int)$adherent['plafond_annuel'];
        $disponible = $plafond > 0 ? max(0, $plafond - $consomme) : null;

        $partIpm = (int)round($montant * $taux / 100);
        $brute = $partIpm;
        $plafonnement = [];
        if ($disponible !== null && $partIpm > $disponible) {
            $partIpm = $disponible;
            $plafonnement[] = 'annuel';
            $alertes[] = 'Part plafonnée au plafond annuel disponible (' . self::money($disponible) . ')';
        }

        // Act ceiling of the barème line.
        $plafondActe = null;
        $consommeActe = 0;
        $disponibleActe = null;
        if ($bareme && $bareme['plafond_acte'] !== null) {
            $plafondActe = (int)$bareme['plafond_acte'];
            if ($bareme['periode_plafond'] === 'par_evenement') {
                $disponibleActe = $plafondActe;
            } else {
                $consommeActe = calculerConsommationActe($adherentId, $orgId, $sousType ?: $type, $bareme, $dateSoins, $excludePecId);
                $disponibleActe = max(0, $plafondActe - $consommeActe);
            }
            if ($partIpm > $disponibleActe) {
                $partIpm = $disponibleActe;
                $plafonnement[] = 'acte';
                $period = ['par_evenement' => ' par acte', 'par_an' => ' par an', 'par_2_ans' => ' sur 2 ans'][(string)$bareme['periode_plafond']] ?? '';
                $alertes[] = 'Part plafonnée au plafond « ' . (string)($bareme['libelle'] ?? self::typeLabel($type)) . ' » (' . self::money($plafondActe) . $period
                    . ($bareme['periode_plafond'] !== 'par_evenement' ? ', disponible ' . self::money($disponibleActe) : '') . ')';
            }
        }

        return [
            'taux' => $taux,
            'part_ipm' => $partIpm,
            'part_adherent' => $montant - $partIpm,
            'part_ipm_brute' => $brute,
            'source' => $source,
            'bareme' => $bareme ?: null,
            'bareme_libelle' => $bareme ? (string)($bareme['libelle'] ?? '') : null,
            'plafond_annuel' => $plafond,
            'consomme_annuel' => $consomme,
            'disponible_annuel' => $disponible,
            'plafond_acte' => $plafondActe,
            'periode_plafond' => $bareme['periode_plafond'] ?? null,
            'consomme_acte' => $consommeActe,
            'disponible_acte' => $disponibleActe,
            'plafonnement' => $plafonnement,
            'delai_attente' => $delai,
            'alertes' => $alertes,
            'contrat_en_ligne' => (bool)$online,
        ];
    }

    // ── Nomenclature act of a prise en charge ───────────

    /**
     * The act chosen in a prise en charge form: same organization, active (unless it is $keepId, the act already on the
     * prise en charge being edited), of the type of care, and of the maternité sub-type when both have one.
     * Null when $acteId <= 0 ("Autre (hors nomenclature)").
     * @throws InvalidArgumentException French, 422
     */
    public static function acteForPec(PDO $pdo, int $orgId, int $acteId, string $type, string $sousType = '', int $keepId = 0): ?array
    {
        if ($acteId <= 0) return null;
        $stmt = $pdo->prepare('SELECT id, code, libelle, type_acte, sous_type_acte, montant, is_active FROM actes_medicaux WHERE id = ? AND org_id = ?');
        $stmt->execute([$acteId, $orgId]);
        $acte = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$acte || ((int)$acte['is_active'] !== 1 && $acteId !== $keepId)) {
            throw new InvalidArgumentException("Acte introuvable ou désactivé dans la nomenclature");
        }
        if ($acte['type_acte'] !== $type) {
            throw new InvalidArgumentException("L'acte choisi n'appartient pas au type d'acte « " . self::typeLabel($type) . ' »');
        }
        if ($sousType !== '' && !empty($acte['sous_type_acte']) && $acte['sous_type_acte'] !== $sousType) {
            throw new InvalidArgumentException("L'acte choisi correspond au sous-type « " . self::sousTypeLabel($acte['sous_type_acte']) . ' »');
        }
        $acte['id'] = (int)$acte['id'];
        $acte['montant'] = (int)$acte['montant'];
        return $acte;
    }

    /** Labels of the tariff policies (staff setting in Nomenclature des actes). */
    public const TARIF_POLICY_LABELS = [
        'signaler'  => 'Accepter et signaler au gestionnaire',
        'plafonner' => 'Ramener le montant au tarif',
        'refuser'   => 'Refuser la prise en charge',
    ];

    /**
     * Policy for an amount above the act's tariff (TARIF_POLICIES): the organization's staff setting (Nomenclature des
     * actes, PlatformSettings 'tp_depassement_tarif'), else env TP_DEPASSEMENT_TARIF, else 'signaler'.
     */
    public static function tariffPolicy(?PDO $pdo = null, ?int $orgId = null): string
    {
        return PlatformSettings::get($pdo, $orgId, 'tp_depassement_tarif');
    }

    /**
     * Amount of a prise en charge against the tariff of its act (no act or a tariff of 0 = nothing to check).
     * @return array{montant:int, flag:?string, error:?string} flag: line for the observations; error: 422 message
     */
    public static function tariffCheck(?array $acte, int $montant, ?string $policy = null): array
    {
        $tarif = (int)($acte['montant'] ?? 0);
        if (!$acte || $tarif <= 0 || $montant <= $tarif) return ['montant' => $montant, 'flag' => null, 'error' => null];
        $policy ??= self::tariffPolicy();
        $what = 'acte ' . (string)$acte['code'] . ' : ' . self::money($montant) . ' pour un tarif de ' . self::money($tarif);
        if ($policy === 'refuser') {
            return ['montant' => $montant, 'flag' => null, 'error' => 'Montant supérieur au tarif de la nomenclature (' . $what . ')'];
        }
        if ($policy === 'plafonner') {
            return ['montant' => $tarif, 'flag' => self::FLAG_TARIF . ' Montant ramené au tarif de la nomenclature (' . $what . ')', 'error' => null];
        }
        return ['montant' => $montant, 'flag' => self::FLAG_TARIF . ' Montant supérieur au tarif de la nomenclature (' . $what . ')', 'error' => null];
    }

    /** $observations with $flag on its first line, unless the same flag line is already there. */
    public static function withFlag(string $observations, ?string $flag): string
    {
        if ($flag === null || $flag === '' || str_contains($observations, $flag)) return $observations;
        return $observations === '' ? $flag : $flag . "\n" . $observations;
    }

    // ── Provider session ────────────────────────────────

    /**
     * The portal account of the session as it is now in the database (active account, same organization and provider),
     * with its provider's name, type and status; null when the account was deactivated, deleted or moved. Cached for
     * the request.
     */
    public static function providerRow(PDO $pdo, array $session): ?array
    {
        static $cache = [];
        $key = (int)($session['id'] ?? 0) . ':' . (int)($session['org_id'] ?? 0) . ':' . (int)($session['prestataire_id'] ?? 0);
        if (array_key_exists($key, $cache)) return $cache[$key];
        $stmt = $pdo->prepare('SELECT up.id, up.login, up.nom_complet, p.id AS prestataire_id, p.nom AS prestataire_nom, p.type, p.statut
            FROM utilisateurs_prestataires up
            JOIN prestataires p ON p.id = up.prestataire_id AND p.org_id = up.org_id
            WHERE up.id = ? AND up.org_id = ? AND up.prestataire_id = ? AND up.is_active = 1');
        $stmt->execute([(int)($session['id'] ?? 0), (int)($session['org_id'] ?? 0), (int)($session['prestataire_id'] ?? 0)]);
        return $cache[$key] = ($stmt->fetch(PDO::FETCH_ASSOC) ?: null);
    }

    /** Session data of the account and its provider (stored at login, refreshed by requirePrestataireActif()). */
    public static function sessionFields(array $row): array
    {
        return [
            'prestataire_nom' => $row['prestataire_nom'],
            'nom_complet' => $row['nom_complet'],
            'prestataire_type' => $row['type'],
            'prestataire_statut' => $row['statut'],
        ];
    }

    public static function typesText(array $types): string
    {
        return implode(', ', array_map(fn($t) => self::PRESTATAIRE_TYPES[$t] ?? $t, $types));
    }

    /** "12 500 F". */
    public static function money(int|float $amount): string
    {
        return number_format((float)$amount, 0, ',', ' ') . ' F';
    }
}

/** TiersPayant::shares() under the name used by the spec and the other endpoints. */
function computePecShares(PDO $pdo, int $adherentId, int $orgId, string $type, string $sousType, string $dateSoins, int $montant, array $opts = []): array
{
    return TiersPayant::shares($pdo, $adherentId, $orgId, $type, $sousType, $dateSoins, $montant, $opts);
}

/**
 * Provider portal guard re-checked on every call: signed in (401), account still active on the same provider and
 * organization (otherwise the portal session ends: 401 / → /login) and, when $agree, provider status 'agree'
 * (403 for a suspended or terminated provider). Refreshes prestataire_nom / prestataire_type / prestataire_statut in the
 * session and returns it.
 */
function requirePrestataireActif(bool $agree = true): array
{
    $session = requirePrestataire();
    $row = TiersPayant::providerRow(db(), $session);
    if ($row === null) {
        unset($_SESSION['prestataire_user']);
        if (isApiRequest()) jsonResponse(['error' => TiersPayant::MSG_SESSION], 401);
        redirect('/login');
    }
    $fresh = array_merge($session, TiersPayant::sessionFields($row));
    if ($fresh !== $session) $_SESSION['prestataire_user'] = $fresh;
    if ($agree && $row['statut'] !== 'agree') {
        if (isApiRequest()) jsonResponse(['error' => TiersPayant::MSG_NON_AGREE], 403);
        redirect('/tiers-payant');
    }
    return $fresh;
}

/** requirePrestataireActif() + the provider type must be one of $types (prestataires.type), else 403. */
function requirePrestataireType(array $types, bool $agree = true): array
{
    $session = requirePrestataireActif($agree);
    if (!in_array($session['prestataire_type'] ?? '', $types, true)) {
        $message = 'Fonction réservée aux établissements de type : ' . TiersPayant::typesText($types) . '.';
        if (isApiRequest()) jsonResponse(['error' => $message], 403);
        redirect('/tiers-payant');
    }
    return $session;
}
