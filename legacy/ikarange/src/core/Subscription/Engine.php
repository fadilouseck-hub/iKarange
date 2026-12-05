<?php

/**
 * Underwriting engine (DESIGN §2 and §3). Pure: no database, no clock except the subscription date given.
 *
 *   $engine = new UnderwritingEngine($questionnaire, $matrixData (null = not loaded), $settings, 'fr', '2026-11-15');
 *   $result = $engine->assess(['members' => […], 'general' => […]], $formula, $decision, $final);
 *   $result['assessment'];   // staff view: per member levels, rates, families, flags, checks, needsReview
 *   $result['estimate'];     // public Estimate (§5.6): no per-item level, no matrix value
 *
 * Staff decision overrides ($decision), all optional:
 *   {"members": {"m1": {"accepted": true|false,
 *                       "families": {"coeur": {"level": 1|2|3|4, "rate": 20}},   // level 3 without rate = proposed / matrix rate
 *                       "extraRate": 5,                                          // percentage points, may be negative
 *                       "exclusions": ["Drépanocytose"]}},                       // replaces the proposed list when given
 *    "note": "…"}
 * When staff set family levels for a member, every family at level 3 is charged (the "2 families" limit only
 * applies to the automatic proposal). A family set to level 4 is excluded (its label joins the exclusions).
 */
final class UnderwritingEngine
{
    /** Short labels of boolean questions used as matrix items (lifestyle, history, pregnancy). */
    private const ITEM_LABELS = [
        'tabac' => ['Tabac', 'Tobacco'],
        'alcool' => ['Alcool', 'Alcohol'],
        'hospitalisation' => ['Hospitalisation', 'Hospital stay'],
        'operation' => ['Opération chirurgicale', 'Surgery'],
        'grossesse' => ['Grossesse', 'Pregnancy'],
    ];
    /** Families used when no matrix is loaded (or an item has no rule). */
    private const FALLBACK_FAMILIES = ['tabac' => 'lifestyle', 'alcool' => 'lifestyle', 'hospitalisation' => 'history',
        'operation' => 'history', 'grossesse' => 'gynecologie'];
    /** Families that are not pathology families: their rates add up and do not count in the 2-family limit. */
    private const NON_PATHOLOGY_FAMILIES = ['lifestyle', 'history'];

    private array $memberIndex;
    private array $generalIndex;
    private string $today;

    public function __construct(private array $questionnaire, private ?array $matrix, private array $settings, private string $lang = 'fr', ?string $today = null)
    {
        $this->memberIndex = SubscriptionQuestionnaire::memberIndex($questionnaire);
        $this->generalIndex = SubscriptionQuestionnaire::generalIndex($questionnaire);
        $this->today = $today ?? date('Y-m-d');
        if ($this->matrix !== null && empty($this->matrix['items'])) $this->matrix = null;
    }

    /** Annual barème price for a beneficiary type and age (ages inclusive), or null when no row matches. */
    public static function price(?array $formula, string $relation, ?int $age): ?int
    {
        if (!$formula || $age === null) return null;
        foreach ($formula['prices'] ?? [] as $p) {
            if ($p['beneficiary'] === $relation && $age >= (int)$p['ageMin'] && $age <= (int)$p['ageMax']) return (int)$p['amount'];
        }
        return null;
    }

    public function matrixLoaded(): bool
    {
        return $this->matrix !== null;
    }

    /**
     * The whole application: staff assessment + public estimate.
     * @param array $data {members: [...], general: [...]} (answers normalized or raw)
     */
    public function assess(array $data, ?array $formula, array $decision = [], bool $final = false): array
    {
        $members = [];
        foreach (array_values((array)($data['members'] ?? [])) as $member) {
            if (!is_array($member)) continue;
            $override = (array)($decision['members'][$member['ref'] ?? ''] ?? []);
            $members[] = $this->assessMember($member, $formula, $override, $final);
        }

        $checks = [];
        foreach (SubscriptionQuestionnaire::normalizeAnswers($this->generalIndex, $data['general'] ?? []) as $answer) {
            $q = $this->generalIndex[$answer['questionId']];
            if ($answer['value'] === 'true' && !empty($q['detailLabel']) && empty($answer['detail'])) {
                $checks[] = $this->check('warning', 'detail_missing', $q['label'] . ' : ' . $this->t('précisions manquantes', 'details missing') . ' (' . $q['detailLabel'] . ')');
            }
        }

        $included = array_filter($members, fn($m) => $m['accepted']);
        $fees = $formula ? [['label' => $this->t("Frais d'adhésion", 'Membership fees'), 'amount' => (int)$formula['feesAmount']]] : [];
        $total = array_sum(array_column($included, 'premium')) + ($included ? array_sum(array_column($fees, 'amount')) : 0);

        // Ineligible and not decided by staff (staff may accept or refuse the person explicitly).
        $ineligible = array_filter($members, fn($m) => !$m['eligible'] && !$m['staffAccepted'] && !$m['refusedByStaff']);
        $review = array_filter($members, fn($m) => $m['needsReview'] && $m['accepted']);
        $surcharged = array_filter($included, fn($m) => $m['surchargeRate'] > 0 || $m['exclusions']);
        if ($final) {
            $decisionCode = $surcharged ? 'surcharge' : 'standard';
        } else {
            $decisionCode = $ineligible ? 'ineligible' : ($review ? 'review' : ($surcharged ? 'surcharge' : 'standard'));
        }
        $reviewReasons = [];
        foreach ($members as $m) {
            foreach ($m['reviewReasons'] as $reason) $reviewReasons[] = $m['fullName'] . ' : ' . $reason;
        }
        $provisional = $formula ? (bool)$formula['provisional'] : true;

        $assessment = [
            'computedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'subscriptionDate' => $this->today,
            'final' => $final,
            'decision' => $decisionCode,
            'eligible' => !$ineligible || $final,
            'needsReview' => (bool)$review,
            'reviewReasons' => $reviewReasons,
            'matrixLoaded' => $this->matrixLoaded(),
            'matrixVersion' => $this->matrix['version'] ?? null,
            'provisionalPricing' => $provisional,
            'formula' => $formula ? ['id' => $formula['id'], 'publicId' => $formula['publicId'], 'name' => $formula['name'], 'coverageRate' => $formula['coverageRate']] : null,
            'members' => $members,
            'checks' => $checks,
            'fees' => $fees,
            'totalPremium' => $total,
        ];
        return ['assessment' => $assessment, 'estimate' => $this->estimate($assessment, $final)];
    }

    /** One beneficiary (staff view). */
    public function assessMember(array $member, ?array $formula, array $override = [], bool $final = false): array
    {
        $rules = $this->settings['ageRules'];
        $ref = (string)($member['ref'] ?? '');
        $relation = (string)($member['relation'] ?? 'principal');
        $gender = in_array($member['gender'] ?? null, ['F', 'M'], true) ? $member['gender'] : null;
        $age = SubSupport::age($member['birthDate'] ?? null, $this->today);
        $fullName = SubSupport::memberName($member, $this->lang);
        $checks = [];
        $flags = [];
        $reviewReasons = [];

        // Eligibility (age at the subscription date).
        $eligible = true;
        $ineligibleReason = null;
        if ($age === null) {
            $checks[] = $this->check('warning', 'birth_date', $this->t('Date de naissance manquante ou invalide.', 'Missing or invalid birth date.'));
        } elseif ($age > (int)$rules['maxSubscriptionAge']) {
            $eligible = false;
            $ineligibleReason = $this->t("Limite d'âge de souscription : ", 'Subscription age limit: ') . (int)$rules['maxSubscriptionAge'] . ' ' . $this->t('ans', 'years');
        }

        // Answers → "yes" items.
        $answers = [];
        foreach (SubscriptionQuestionnaire::normalizeAnswers($this->memberIndex, $member['answers'] ?? []) as $answer) $answers[$answer['questionId']] = $answer;
        $yes = [];
        foreach ($answers as $qid => $answer) {
            $q = $this->memberIndex[$qid];
            if (!SubscriptionQuestionnaire::applies($q, $gender, $age)) {
                if ($qid === 'grossesse' && $answer['value'] === 'true') {
                    $checks[] = $this->check('warning', 'pregnancy_ignored', $this->t('Grossesse déclarée pour un homme ou un enfant : réponse ignorée.', 'Pregnancy declared for a man or a child: answer ignored.'));
                }
                unset($answers[$qid]);
                continue;
            }
            if ($answer['value'] !== 'true') continue;
            if (($q['kind'] ?? '') === 'pathologies') {
                if (!$answer['items']) $checks[] = $this->check('warning', 'yes_without_item', $q['label'] . ' : ' . $this->t('« oui » sans affection précisée.', '"yes" without any condition selected.'));
                $labels = array_column($q['items'] ?? [], 'label', 'id');
                foreach ($answer['items'] as $itemId) $yes[$itemId] = ['questionId' => $qid, 'label' => $labels[$itemId] ?? $itemId, 'section' => $q['section']];
            } elseif (($q['kind'] ?? '') === 'boolean') {
                $label = isset(self::ITEM_LABELS[$qid]) ? $this->t(...self::ITEM_LABELS[$qid]) : $q['label'];
                $yes[$qid] = ['questionId' => $qid, 'label' => $label, 'section' => $q['section']];
            }
            if (!empty($q['detailLabel']) && empty($answer['detail'])) {
                $checks[] = $this->check('warning', 'detail_missing', $q['label'] . ' : ' . $this->t('précisions manquantes', 'details missing') . ' (' . $q['detailLabel'] . ')');
            }
        }

        // Items → levels (matrix).
        $items = [];
        $lifestyle = [];
        $families = [];
        $exclusions = [];
        if (!$this->matrixLoaded()) {
            $reviewReasons[] = $this->t('Matrice de tarification non chargée : tarification par l\'assureur.', 'Pricing matrix not loaded: priced by the insurer.');
        }
        foreach ($yes as $itemId => $info) {
            $rule = $this->matrix['items'][$itemId] ?? null;
            $family = $rule['family'] ?? (self::FALLBACK_FAMILIES[$itemId] ?? ($info['section'] === 'diseases' ? $info['questionId'] : $info['section']));
            $item = ['itemId' => $itemId, 'questionId' => $info['questionId'], 'label' => $info['label'], 'family' => $family,
                'familyLabel' => $this->familyLabel($family), 'level' => null, 'rate' => 0, 'level3Rate' => $rule['level3Rate'] ?? null,
                'exclusion' => false, 'toDefine' => false, 'note' => null];
            if (!$this->matrixLoaded()) {
                $item['level'] = 'review';
            } elseif ($rule === null) {
                $item['level'] = 'review';
                $item['toDefine'] = true;
                $item['note'] = $this->t('Affection non répertoriée dans la matrice.', 'Condition not listed in the matrix.');
                $reviewReasons[] = $info['label'] . ' : ' . $this->t('non répertoriée dans la matrice (à évaluer).', 'not listed in the matrix (to assess).');
            } elseif (!empty($rule['exclusion'])) {
                $item['level'] = 4;
                $item['exclusion'] = true;
                $exclusions[] = $info['label'];
            } elseif (!empty($rule['toDefine'])) {
                $item['level'] = 'review';
                $item['toDefine'] = true;
                $reviewReasons[] = $info['label'] . ' : ' . $this->t('taux à définir (à évaluer).', 'rate to be defined (to assess).');
            } elseif (!empty($rule['level2Allowed'])) {
                $item['level'] = 2;
            } elseif (isset($rule['level3Rate'])) {
                $item['level'] = 3;
                $item['rate'] = (int)$rule['level3Rate'];
            } else {
                $item['level'] = 'review';
                $item['toDefine'] = true;
                $reviewReasons[] = $info['label'] . ' : ' . $this->t('sans valeur dans la matrice (à évaluer).', 'no value in the matrix (to assess).');
            }
            $items[] = $item;

            if (in_array($family, self::NON_PATHOLOGY_FAMILIES, true)) {
                if ($item['level'] === 3) $lifestyle[] = ['itemId' => $itemId, 'label' => $info['label'], 'family' => $family, 'rate' => $item['rate']];
                continue;
            }
            $families[$family] ??= ['family' => $family, 'label' => $this->familyLabel($family), 'level' => 1, 'rate' => 0, 'items' => [], 'review' => false, 'exclusions' => []];
            $families[$family]['items'][] = $itemId;
            if ($item['level'] === 'review') $families[$family]['review'] = true;
            if ($item['level'] === 4) $families[$family]['exclusions'][] = $info['label'];
            if (is_int($item['level']) && $item['level'] <= 3) {
                $families[$family]['level'] = max($families[$family]['level'], $item['level']);
                if ($item['level'] === 3) $families[$family]['rate'] = max($families[$family]['rate'], $item['rate']);
            }
        }

        // Limit of N pathology families with a surcharge (proposal).
        $maxFamilies = (int)($this->matrix['rules']['maxSurchargedFamilies'] ?? 2);
        $level3 = array_filter($families, fn($f) => $f['level'] === 3);
        uasort($level3, fn($a, $b) => $b['rate'] <=> $a['rate']);
        $proposedCharged = array_slice(array_keys($level3), 0, $maxFamilies);
        if (count($level3) > $maxFamilies) {
            $reviewReasons[] = sprintf($this->t('Plus de %d familles de pathologies : étude par le médecin-conseil.', 'More than %d pathology families: review by the medical adviser.'), $maxFamilies);
        }

        // Staff overrides of family levels.
        $familyOverrides = is_array($override['families'] ?? null) ? $override['families'] : [];
        $staffFamilies = $familyOverrides !== [];
        $finalFamilies = [];
        foreach (array_unique([...array_keys($families), ...array_keys($familyOverrides)]) as $family) {
            $proposed = $families[$family] ?? ['family' => $family, 'label' => $this->familyLabel($family), 'level' => 1, 'rate' => 0, 'items' => [], 'review' => false, 'exclusions' => []];
            $o = is_array($familyOverrides[$family] ?? null) ? $familyOverrides[$family] : null;
            $level = $o !== null && isset($o['level']) ? max(1, min(4, (int)$o['level'])) : $proposed['level'];
            $rate = 0;
            if ($level === 3) {
                if ($o !== null && isset($o['rate']) && is_numeric($o['rate'])) $rate = max(0, (int)$o['rate']);
                elseif ($proposed['rate'] > 0) $rate = $proposed['rate'];
                else $rate = $this->familyMatrixRate($family, $proposed['items']);
            }
            $charged = $level === 3 && ($staffFamilies ? true : in_array($family, $proposedCharged, true));
            $finalFamilies[] = $proposed + [
                'proposedLevel' => $proposed['level'], 'proposedRate' => $proposed['rate'],
            ] + ['finalLevel' => $level, 'finalRate' => $charged ? $rate : 0, 'charged' => $charged, 'overridden' => $o !== null];
        }

        // Medical case = highest level declared (matrix items, lifestyle included, and staff family levels).
        // The action of each case comes from the medicalCases setting: none, surcharge (one flat rate), review or refuse.
        // A family level set by staff replaces the levels proposed for that family's items.
        $overridden = array_column(array_filter($finalFamilies, fn($f) => $f['overridden']), 'finalLevel', 'family');
        $levels = [1];
        foreach ($items as $item) {
            if (!isset($overridden[$item['family']]) && is_int($item['level'])) $levels[] = $item['level'];
        }
        foreach ($overridden as $level) $levels[] = (int)$level;
        $case = max($levels);
        $caseRules = SubscriptionSettings::medicalCases($this->settings);
        $caseAction = $caseRules[$case]['action'];
        if ($caseAction === 'refuse' && $eligible) {
            $caseLabels = array_column(array_filter($finalFamilies, fn($f) => $f['finalLevel'] === $case), 'label');
            if ($case === 4) $caseLabels = array_merge($exclusions, $caseLabels);
            $caseLabels = array_values(array_unique($caseLabels));
            $eligible = false;
            $ineligibleReason = sprintf($this->t('Souscription refusée (questionnaire médical, cas %d)', 'Application refused (medical questionnaire, case %d)'), $case)
                . ($caseLabels ? ' : ' . implode(', ', $caseLabels) : '') . '.';
        } elseif ($caseAction === 'review') {
            $reviewReasons[] = sprintf($this->t('Questionnaire médical (cas %d)', 'Medical questionnaire (case %d)'), $case);
        }
        // Surcharge of the case; when the case is refused or reviewed, that of the highest lower case declared that
        // carries one (charged if staff accept the beneficiary).
        $chargedCase = null;
        if ($caseAction === 'surcharge') {
            $chargedCase = $case;
        } elseif (in_array($caseAction, ['refuse', 'review'], true)) {
            foreach (array_unique($levels) as $level) {
                if ($level < $case && $caseRules[$level]['action'] === 'surcharge' && ($chargedCase === null || $level > $chargedCase)) $chargedCase = $level;
            }
        }

        // Rates.
        $ageRate = ($age !== null && $age >= (int)$rules['surchargeFromAge'] && $age <= (int)$rules['surchargeToAge']) ? (int)$rules['surchargeRate'] : 0;
        $extraRate = isset($override['extraRate']) && is_numeric($override['extraRate']) ? (int)$override['extraRate'] : 0;
        $medicalRate = $chargedCase !== null ? (int)$caseRules[$chargedCase]['rate'] : 0;
        $surcharges = [];
        if ($medicalRate > 0) $surcharges[] = ['label' => sprintf($this->t('Questionnaire médical (cas %d)', 'Medical questionnaire (case %d)'), $chargedCase), 'rate' => $medicalRate, 'kind' => 'medical'];
        if ($ageRate > 0) $surcharges[] = ['label' => sprintf($this->t('Âge (%d–%d ans)', 'Age (%d–%d)'), (int)$rules['surchargeFromAge'], (int)$rules['surchargeToAge']), 'rate' => $ageRate, 'kind' => 'age'];
        if ($extraRate !== 0) $surcharges[] = ['label' => $this->t('Majoration complémentaire', 'Additional loading'), 'rate' => $extraRate, 'kind' => 'extra'];
        $rate = max(0, array_sum(array_column($surcharges, 'rate')));

        // Exclusions.
        $proposedExclusions = array_values(array_unique($exclusions));
        $finalExclusions = $proposedExclusions;
        foreach ($finalFamilies as $f) {
            if ($f['finalLevel'] === 4) $finalExclusions[] = $f['label'];
        }
        if (is_array($override['exclusions'] ?? null)) {
            $finalExclusions = array_map(fn($e) => mb_substr(trim((string)$e), 0, 255), $override['exclusions']);
        }
        $finalExclusions = array_values(array_unique(array_filter($finalExclusions, fn($e) => $e !== '')));

        // Biometrics (informative flags) and consistency checks.
        [$bioFlags, $bioChecks, $bioReview] = $this->biometrics($answers, $age);
        $flags = array_merge($flags, $bioFlags);
        $checks = array_merge($checks, $bioChecks);
        $reviewReasons = array_merge($reviewReasons, $bioReview);
        if (($answers['electrophoresis']['value'] ?? null) === 'SS' && !isset($yes['drepanocytose'])) {
            $checks[] = $this->check('alert', 'electrophoresis_ss', $this->t('Électrophorèse SS sans drépanocytose déclarée.', 'SS electrophoresis without sickle-cell disease declared.'));
        }
        foreach ($checks as $c) {
            if (in_array($c['level'], ['alert', 'error'], true)) $reviewReasons[] = $c['text'];
        }

        // Price.
        $base = self::price($formula, $relation, $age);
        $priceMissing = $base === null;
        if ($priceMissing) {
            $reviewReasons[] = $this->t('Tarif manquant', 'Missing price') . ($age !== null ? ' (' . SubSupport::relationLabel($relation, $this->lang) . ', ' . $age . ' ' . $this->t('ans', 'years') . ')' : '') . '.';
        }
        $base ??= 0;

        $staffAccepted = array_key_exists('accepted', $override) && $override['accepted'] !== null ? (bool)$override['accepted'] : null;
        $accepted = $staffAccepted ?? $eligible;
        $premium = $accepted ? (int)round($base * (100 + $rate) / 100) : 0;
        $reviewReasons = array_values(array_unique($reviewReasons));

        return [
            'ref' => $ref,
            'relation' => $relation,
            'relationLabel' => SubSupport::relationLabel($relation, $this->lang),
            'fullName' => $fullName,
            'gender' => $gender,
            'birthDate' => $member['birthDate'] ?? null,
            'age' => $age,
            'eligible' => $eligible,
            'ineligibleReason' => $ineligibleReason,
            'accepted' => $accepted,
            'staffAccepted' => $staffAccepted === true,
            'refusedByStaff' => $staffAccepted === false,
            'basePremium' => $base,
            'priceMissing' => $priceMissing,
            'items' => $items,
            'lifestyle' => $lifestyle,
            'families' => $finalFamilies,
            'medicalCase' => $case,
            'medicalSurchargeRate' => $medicalRate,
            'ageSurchargeRate' => $ageRate,
            'extraRate' => $extraRate,
            'surchargeRate' => $accepted ? $rate : 0,
            'surcharges' => $accepted ? $surcharges : [],
            'surchargeAmount' => $accepted ? $premium - $base : 0,
            'premium' => $premium,
            'proposedExclusions' => $proposedExclusions,
            'exclusions' => $accepted ? $finalExclusions : [],
            'flags' => $flags,
            'checks' => $checks,
            'needsReview' => $reviewReasons !== [],
            'reviewReasons' => $reviewReasons,
        ];
    }

    // ── Public estimate ─────────────────────────────────

    private function estimate(array $a, bool $final): array
    {
        $rules = $this->settings['ageRules'];
        $messages = [];
        $messages[] = $final
            ? ['level' => 'success', 'text' => $this->t("Tarif validé par l'assureur.", 'Price confirmed by the insurer.')]
            : ['level' => 'info', 'text' => $this->t("Estimation sous réserve de validation par l'assureur.", 'Estimate subject to the insurer\'s approval.')];
        if ($a['provisionalPricing']) {
            $messages[] = ['level' => 'warning', 'text' => $this->t("Tarif provisoire : barème en attente de l'assureur.", "Provisional price: the insurer's rates are pending.")];
        }
        if (!$final && !$a['matrixLoaded']) {
            $messages[] = ['level' => 'info', 'text' => $this->t("Tarification par l'assureur : le montant définitif vous sera communiqué après l'étude de votre dossier.", 'Priced by the insurer: the final amount will be given after your file is reviewed.')];
        } elseif (!$final && $a['decision'] === 'review') {
            $messages[] = ['level' => 'info', 'text' => $this->t("Votre dossier sera étudié par l'assureur avant validation du tarif.", 'Your file will be reviewed by the insurer before the price is confirmed.')];
        }
        if (!$final && $a['decision'] === 'ineligible') {
            // Generic on purpose: the reason (age, medical case 4…) is shown on the beneficiary's own card.
            $refused = count(array_filter($a['members'], fn($m) => !$m['eligible'] && !$m['staffAccepted'] && !$m['refusedByStaff']));
            $messages[] = ['level' => 'error', 'text' => $refused > 1
                ? sprintf($this->t('Souscription suspendue pour %d bénéficiaires.', 'Subscription suspended for %d beneficiaries.'), $refused)
                : $this->t('Souscription suspendue pour un des bénéficiaires.', 'Subscription suspended for one of the beneficiaries.')];
        }

        $members = [];
        foreach ($a['members'] as $m) {
            $memberMessages = [];
            if (!$m['eligible'] && !$m['staffAccepted']) $memberMessages[] = ['level' => 'error', 'text' => (string)$m['ineligibleReason']];
            elseif ($m['refusedByStaff']) $memberMessages[] = ['level' => 'error', 'text' => $this->t("Bénéficiaire non retenu par l'assureur.", 'Beneficiary not accepted by the insurer.')];
            if ($m['age'] === null) $memberMessages[] = ['level' => 'warning', 'text' => $this->t('Date de naissance manquante.', 'Missing birth date.')];
            if ($m['priceMissing'] && $m['accepted']) $memberMessages[] = ['level' => 'warning', 'text' => $this->t("Tarif manquant : tarification par l'assureur.", 'Missing price: priced by the insurer.')];
            if (!$final && $m['needsReview'] && $m['accepted']) $memberMessages[] = ['level' => 'info', 'text' => $this->t("Étude complémentaire par l'assureur.", 'Further review by the insurer.')];
            $members[] = [
                'ref' => $m['ref'],
                'fullName' => $m['fullName'],
                'relationLabel' => $m['relationLabel'],
                'age' => $m['age'],
                'eligible' => $m['accepted'],
                // No price row for this beneficiary ("Tarif manquant"): the amounts are unknown, not zero.
                'basePremium' => $m['priceMissing'] ? null : $m['basePremium'],
                'surchargeRate' => $m['surchargeRate'],
                'surchargeAmount' => $m['surchargeAmount'],
                'premium' => $m['priceMissing'] && $m['accepted'] ? null : $m['premium'],
                'surcharges' => array_map(fn($s) => ['label' => $s['label'], 'rate' => $s['rate']], $m['surcharges']),
                'exclusions' => $m['exclusions'],
                'messages' => $memberMessages,
            ];
        }
        return [
            'final' => $final,
            'provisionalPricing' => $a['provisionalPricing'],
            'decision' => $a['decision'],
            'eligible' => $a['eligible'],
            'messages' => $messages,
            'members' => $members,
            'fees' => $a['fees'],
            'totalPremium' => $a['totalPremium'],
            'periodLabel' => $this->t('par an', 'per year'),
            'waitingPeriods' => array_map(fn($p) => SubscriptionSettings::waitingPeriodLine($p, $this->lang), (array)$this->settings['waitingPeriods']),
        ];
    }

    // ── Internals ───────────────────────────────────────

    /** [flags, checks, reviewReasons] from height, weight and blood pressure. */
    private function biometrics(array $answers, ?int $age): array
    {
        $flags = [];
        $checks = [];
        $review = [];
        $adult = $age === null || $age >= SubscriptionQuestionnaire::adultAge($this->questionnaire, $this->settings);
        $number = function (string $qid) use ($answers, &$checks): ?float {
            if (!isset($answers[$qid])) return null;
            $q = $this->memberIndex[$qid];
            $v = (float)$answers[$qid]['value'];
            if ((isset($q['min']) && $v < $q['min']) || (isset($q['max']) && $v > $q['max'])) {
                $checks[] = $this->check('error', $qid . '_range', sprintf($this->t('%s hors limites : %s %s (attendu %s–%s).', '%s out of range: %s %s (expected %s–%s).'),
                    $q['label'], $answers[$qid]['value'], $q['unit'] ?? '', $q['min'] ?? '…', $q['max'] ?? '…'));
                return null;
            }
            return $v;
        };
        $height = $number('heightCm');
        $weight = $number('weightKg');
        // Thresholds: biometrics setting (Barèmes de cotation › Paramètres).
        $thresholds = SubscriptionSettings::biometrics($this->settings);
        if ($height && $weight) {
            $bmi = round($weight / (($height / 100) ** 2), 1);
            if ($adult) {
                $b = $thresholds['bmi'];
                [$level, $label] = match (true) {
                    $bmi < (float)$b['underweight'] => ['warning', $this->t('Maigreur', 'Underweight')],
                    $bmi < (float)$b['overweight'] => ['info', $this->t('Corpulence normale', 'Normal weight')],
                    $bmi < (float)$b['obese'] => ['warning', $this->t('Surpoids', 'Overweight')],
                    $bmi < (float)$b['review'] => ['warning', $this->t('Obésité', 'Obesity')],
                    default => ['alert', $this->t('Obésité sévère', 'Severe obesity')],
                };
                $flags[] = ['code' => 'bmi', 'level' => $level, 'label' => 'IMC ' . number_format($bmi, 1, ',', '') . ' : ' . $label, 'value' => $bmi];
                if ($level === 'alert') $review[] = 'IMC ' . number_format($bmi, 1, ',', '') . ' : ' . $label . '.';
            } else {
                $flags[] = ['code' => 'bmi', 'level' => 'info', 'label' => 'IMC ' . number_format($bmi, 1, ',', '') . ' : ' . $this->t('enfant, à apprécier selon les courbes de croissance (Z-score).', 'child, to read on growth charts (Z-score).'), 'value' => $bmi];
            }
        }
        if (isset($answers['bloodPressure'])) {
            $bp = SubscriptionQuestionnaire::parseBloodPressure($answers['bloodPressure']['value']);
            if ($bp) {
                [$sys, $dia] = $bp;
                $p = $thresholds['bloodPressure'];
                $reaches = fn(array $pair) => $sys >= (int)$pair[0] || $dia >= (int)$pair[1];
                [$level, $label] = match (true) {
                    $reaches($p['review']) => ['alert', $this->t('alerte médicale', 'medical alert')],
                    $reaches($p['veryHigh']) => ['warning', $this->t('très élevée', 'very high')],
                    $reaches($p['high']) => ['warning', $this->t('élevée', 'high')],
                    default => ['info', $this->t('normale', 'normal')],
                };
                $text = $this->t('Tension ', 'Blood pressure ') . "$sys/$dia : $label";
                $flags[] = ['code' => 'blood_pressure', 'level' => $level, 'label' => $text, 'value' => "$sys/$dia"];
                if ($level === 'alert') $review[] = $text . '.';
            }
        }
        return [$flags, $checks, $review];
    }

    /** Highest level-3 rate of the matrix among the given items of a family (used when staff raise a family to level 3). */
    private function familyMatrixRate(string $family, array $itemIds): int
    {
        $rate = 0;
        foreach ($itemIds as $id) {
            $rule = $this->matrix['items'][$id] ?? null;
            if ($rule && ($rule['family'] ?? '') === $family && isset($rule['level3Rate'])) $rate = max($rate, (int)$rule['level3Rate']);
        }
        return $rate;
    }

    private function familyLabel(string $family): string
    {
        // The matrix names its families in French: in English the questionnaire's (translated) label is used.
        if ($this->lang === 'en' && isset($this->memberIndex[$family])) return $this->memberIndex[$family]['label'];
        if (isset($this->matrix['families'][$family])) return $this->matrix['families'][$family];
        if (isset($this->memberIndex[$family])) return $this->memberIndex[$family]['label'];
        return match ($family) {
            'lifestyle' => $this->t('Mode de vie', 'Lifestyle'),
            'history' => $this->t('Antécédents', 'History'),
            default => $family,
        };
    }

    private function check(string $level, string $code, string $text): array
    {
        return ['level' => $level, 'code' => $code, 'text' => $text];
    }

    private function t(string $fr, string $en): string
    {
        return $this->lang === 'en' ? $en : $fr;
    }
}
