<?php

/**
 * Default online-subscription settings of an organization (docs/subscription/DESIGN.md §3).
 * Copied into sub_settings the first time an organization uses online subscription; staff change them in the
 * back-office (Barèmes de cotation › Paramètres). Nothing confidential here: the insurer's per-pathology rates live
 * in sub_matrix only.
 */
return [
    // Ages at the subscription date (renewal limit stored for renewals, which are not automated yet).
    'ageRules' => [
        'maxSubscriptionAge' => 60,
        'maxRenewalAge' => 70,
        'surchargeFromAge' => 56,
        'surchargeToAge' => 70,
        'surchargeRate' => 25,
    ],
    // Medical questionnaire: a beneficiary's case is the highest level declared (1–4); each case has an action:
    // none, surcharge (flat rate %, once per beneficiary), review (sent to the insurer) or refuse (beneficiary refused).
    'medicalCases' => [
        '1' => ['action' => 'none'],
        '2' => ['action' => 'none'],
        '3' => ['action' => 'surcharge', 'rate' => 25],
        '4' => ['action' => 'refuse'],
    ],
    // Former single case-3 rate, kept in step with medicalCases[3].rate: used only to build medicalCases for an
    // organization that stored this value before medicalCases existed.
    'medicalSurchargeRate' => 25,
    // An application that needs no medical review is accepted at submission and goes straight to payment.
    'autoApprove' => true,
    // An application waiting for the insurer can be paid at once: the payment is held until the decision (approved:
    // activated, a top-up or a refund for the difference; refused or cancelled: refunded in full, by staff).
    'payBeforeReview' => true,
    // Beneficiaries: most spouses on one application (polygamous households; the formula's maxDependents still caps
    // spouses + children), and the age of majority, which picks the adult or minor documents and the adult biometric
    // checks (falls back to questionnaire.json adultAge, then 18, when absent).
    'maxSpouses' => 4,
    'adultAge' => 18,
    // Adult biometric checks (labels stay in code). BMI thresholds in kg/m²; blood pressure [systolic, diastolic] in
    // mmHg, either value reaching the threshold counts. "review" sends the beneficiary to the insurer's medical review.
    'biometrics' => [
        'bmi' => ['underweight' => 18.5, 'overweight' => 25, 'obese' => 30, 'review' => 40],
        'bloodPressure' => ['high' => [140, 90], 'veryHigh' => [160, 100], 'review' => [180, 110]],
    ],
    // Documents required to submit: keys are questionnaire documents[].kind and the ids of the questions of kind
    // "document". A kind absent here keeps the questionnaire's own "required".
    'documentRules' => [
        'photo' => ['required' => false],
        'identity' => ['required' => false],
        'birth_certificate' => ['required' => false],
        'vaccination' => ['required' => false],
        'vaccins' => ['required' => false],
    ],
    // Counted from the contract start date (payment date). Claims inside the period are flagged for staff.
    // labelEn: shown to members using the apps in English.
    'waitingPeriods' => [
        ['code' => 'optique', 'label' => 'Lunetterie', 'months' => 6, 'labelEn' => 'Eyewear'],
        ['code' => 'maternite', 'label' => 'Maternité', 'months' => 10, 'labelEn' => 'Maternity'],
        ['code' => 'prothese', 'label' => 'Prothèses', 'months' => 10, 'labelEn' => 'Prostheses'],
        ['code' => 'chronique', 'label' => 'Maladies chroniques', 'months' => 12, 'labelEn' => 'Chronic diseases'],
    ],
    // Annual adjustment: S/P ratio (claims / premiums, %) → proposed majoration. rate null = révision tarifaire.
    'spAdjustment' => [
        ['min' => 0, 'max' => 64, 'rate' => 0, 'label' => '0 – 64 %'],
        ['min' => 65, 'max' => 79, 'rate' => 15, 'label' => '65 – 79 %'],
        ['min' => 80, 'max' => 89, 'rate' => 30, 'label' => '80 – 89 %'],
        ['min' => 90, 'max' => 99, 'rate' => 45, 'label' => '90 – 99 %'],
        ['min' => 100, 'max' => 109, 'rate' => 60, 'label' => '100 – 109 %'],
        ['min' => 110, 'max' => 119, 'rate' => 75, 'label' => '110 – 119 %'],
        ['min' => 120, 'max' => 129, 'rate' => 90, 'label' => '120 – 129 %'],
        ['min' => 130, 'max' => null, 'rate' => null, 'label' => '≥ 130 % : révision tarifaire'],
    ],
    // Insurer recipients of "new application" and "contract activated" e-mails (fallback: organizations.contact_email).
    'notifyEmails' => [],
    'paymentLinkDays' => 15,
    'memberNumberPrefix' => 'ASP',
];
