<?php
/**
 * Unit tests of the underwriting engine (docs/subscription/DESIGN.md §2, §3, §5.6) — pure PHP, no database.
 *
 *   php legacy/ikarange/tests/subscription_engine_test.php
 *
 * Uses the committed public questionnaire and a SAMPLE matrix defined below with made-up rates: never the insurer's
 * confidential values (config/subscription/matrix.local.json is not read here).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
require_once $root . '/src/core/Subscription/autoload.php';

const TODAY = '2026-11-15';

// ── Tiny assertion helpers ──────────────────────────────

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = [];
$GLOBALS['current'] = '';

function test(string $name, callable $fn): void
{
    $GLOBALS['current'] = $name;
    try {
        $fn();
    } catch (Throwable $e) {
        $GLOBALS['failed'][] = "$name: exception " . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    }
}

function check(bool $condition, string $message): void
{
    if ($condition) {
        $GLOBALS['passed']++;
    } else {
        $GLOBALS['failed'][] = $GLOBALS['current'] . ': ' . $message;
    }
}

function same(mixed $expected, mixed $actual, string $message): void
{
    check($expected === $actual, $message . ' (expected ' . json_encode($expected, JSON_UNESCAPED_UNICODE) . ', got ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . ')');
}

function contains(array $haystack, string $needle, string $message): void
{
    $found = false;
    foreach ($haystack as $item) {
        if (str_contains(is_string($item) ? $item : json_encode($item, JSON_UNESCAPED_UNICODE), $needle)) $found = true;
    }
    check($found, $message . ' (looking for "' . $needle . '" in ' . json_encode($haystack, JSON_UNESCAPED_UNICODE) . ')');
}

// ── Fixtures (SAMPLE values, not the insurer's) ─────────

function sampleMatrix(): array
{
    return [
        'version' => 'SAMPLE-TEST',
        'source' => 'tests/subscription_engine_test.php (made-up values)',
        'confidential' => false,
        'rules' => ['maxSurchargedFamilies' => 2],
        'families' => ['coeur' => 'Cœur', 'poumons' => 'Poumons', 'yeux' => 'Yeux', 'metabolique' => 'Maladies métaboliques',
            'peau' => 'Peau', 'sang' => 'Sang', 'os' => 'Os et articulations', 'cancers' => 'Autres cancers – SIDA',
            'gynecologie' => 'Gynécologie', 'lifestyle' => 'Mode de vie', 'history' => 'Antécédents'],
        'items' => [
            'tabac' => ['family' => 'lifestyle', 'level3Rate' => 12],
            'alcool' => ['family' => 'lifestyle', 'level3Rate' => 8],
            'hospitalisation' => ['family' => 'history', 'level3Rate' => 4],
            'operation' => ['family' => 'history', 'level3Rate' => 6],
            'hypertension' => ['family' => 'coeur', 'level3Rate' => 18],
            'palpitations' => ['family' => 'coeur', 'level2Allowed' => true, 'level3Rate' => 11],
            'asthme' => ['family' => 'poumons', 'level2Allowed' => true, 'level3Rate' => 7],
            'bronchite' => ['family' => 'poumons', 'level3Rate' => 9],
            'glaucome' => ['family' => 'yeux', 'level3Rate' => 13],
            'diabete' => ['family' => 'metabolique', 'level3Rate' => 22],
            'eczema' => ['family' => 'peau', 'level3Rate' => 3],
            'drepanocytose' => ['family' => 'sang', 'exclusion' => true],
            'arthrose' => ['family' => 'os', 'level3Rate' => 16],
            'sida' => ['family' => 'cancers', 'toDefine' => true],
            'grossesse' => ['family' => 'gynecologie', 'level2Allowed' => true, 'level3Rate' => 5],
        ],
    ];
}

function sampleFormula(bool $provisional = false): array
{
    return [
        'id' => 9, 'publicId' => 'frm_9', 'code' => 'sample', 'name' => 'Formule test', 'coverageRate' => 80,
        'territorialities' => [['code' => 'SN', 'label' => 'Sénégal']], 'annualLimit' => 2000000, 'feesAmount' => 5000,
        'maxDependents' => 5, 'exclusions' => [], 'deductibleLabel' => null, 'highlight' => false, 'provisional' => $provisional,
        'isActive' => true, 'sortOrder' => 1,
        'prices' => [
            ['beneficiary' => 'principal', 'ageMin' => 18, 'ageMax' => 45, 'amount' => 100000],
            ['beneficiary' => 'principal', 'ageMin' => 46, 'ageMax' => 70, 'amount' => 200000],
            ['beneficiary' => 'spouse', 'ageMin' => 18, 'ageMax' => 70, 'amount' => 80000],
            ['beneficiary' => 'child', 'ageMin' => 0, 'ageMax' => 25, 'amount' => 40000],
        ],
        'guarantees' => [],
    ];
}

/** Every required answer "no" / plausible, so only what a test adds changes the result. */
function cleanAnswers(string $gender, int $age): array
{
    $answers = [
        ['questionId' => 'profession', 'value' => 'Comptable'],
        ['questionId' => 'tabac', 'value' => 'false'],
        ['questionId' => 'alcool', 'value' => 'false'],
        ['questionId' => 'heightCm', 'value' => '170'],
        ['questionId' => 'weightKg', 'value' => '65'],
        ['questionId' => 'hospitalisation', 'value' => 'false'],
        ['questionId' => 'operation', 'value' => 'false'],
    ];
    foreach (['coeur', 'poumons', 'orl', 'yeux', 'reins', 'metabolique', 'peau', 'sang', 'os', 'nerveux', 'malformations', 'cancers', 'autres'] as $q) {
        $answers[] = ['questionId' => $q, 'value' => 'false'];
    }
    if ($gender === 'F' && $age >= 12) {
        $answers[] = ['questionId' => 'gynecologie', 'value' => 'false'];
        $answers[] = ['questionId' => 'grossesse', 'value' => 'false'];
    }
    return $answers;
}

/** A member born so that they are $age on TODAY. */
function member(string $ref, string $relation, int $age, string $gender = 'F', array $changes = [], string $first = 'Awa'): array
{
    $birth = (new DateTimeImmutable(TODAY))->modify("-$age years")->modify('-10 days')->format('Y-m-d');
    $answers = [];
    foreach (cleanAnswers($gender, $age) as $answer) $answers[$answer['questionId']] = $answer;
    foreach ($changes as $answer) $answers[$answer['questionId']] = $answer;
    return ['ref' => $ref, 'relation' => $relation, 'firstName' => $first, 'lastName' => 'Test', 'birthDate' => $birth, 'gender' => $gender,
        'answers' => array_values($answers)];
}

function engine(?array $matrix = null, bool $noMatrix = false): UnderwritingEngine
{
    return new UnderwritingEngine(SubscriptionQuestionnaire::load(dirname(__DIR__)), $noMatrix ? null : ($matrix ?? sampleMatrix()),
        SubscriptionSettings::defaults(), 'fr', TODAY);
}

function assess(array $members, array $decision = [], bool $final = false, ?UnderwritingEngine $engine = null, ?array $formula = null): array
{
    return ($engine ?? engine())->assess(['members' => $members, 'general' => []], $formula ?? sampleFormula(), $decision, $final);
}

function yes(string $question, array $items = [], string $detail = 'depuis 2020'): array
{
    $answer = ['questionId' => $question, 'value' => 'true', 'detail' => $detail];
    if ($items) $answer['items'] = $items;
    return $answer;
}

function familyOf(array $member, string $family): ?array
{
    foreach ($member['families'] as $f) {
        if ($f['family'] === $family) return $f;
    }
    return null;
}

// ── Tests ───────────────────────────────────────────────

test('clean adult: standard, barème price + fees', function () {
    $r = assess([member('m1', 'principal', 30)]);
    $m = $r['assessment']['members'][0];
    same('standard', $r['assessment']['decision'], 'decision');
    same(false, $m['needsReview'], 'needsReview');
    same(100000, $m['basePremium'], 'base premium from the barème');
    same(0, $m['surchargeRate'], 'no surcharge');
    same(100000, $m['premium'], 'premium');
    same(105000, $r['assessment']['totalPremium'], 'total = premium + fees');
    same(105000, $r['estimate']['totalPremium'], 'estimate total');
    same('standard', $r['estimate']['decision'], 'estimate decision');
    same(false, $r['estimate']['final'], 'not final');
    contains(array_column($r['estimate']['messages'], 'text'), "Estimation sous réserve de validation par l'assureur", 'estimate message');
});

test('age limit 60 at subscription', function () {
    $r = assess([member('m1', 'principal', 61)]);
    $m = $r['assessment']['members'][0];
    same(false, $m['eligible'], 'over 60 is ineligible');
    same('ineligible', $r['assessment']['decision'], 'application decision');
    same(false, $r['estimate']['eligible'], 'estimate not eligible');
    contains([$m['ineligibleReason']], "Limite d'âge de souscription : 60 ans", 'reason');
    same(0, $m['premium'], 'no premium for an ineligible member');
    same(0, $r['assessment']['totalPremium'], 'no fees when nobody is accepted');
    $r = assess([member('m1', 'principal', 60)]);
    same(true, $r['assessment']['members'][0]['eligible'], '60 is still eligible');
    $r = assess([member('m1', 'principal', 40), member('m2', 'spouse', 63, 'M', [], 'Moussa')]);
    same('ineligible', $r['assessment']['decision'], 'one ineligible beneficiary makes the application ineligible');
    same(105000, $r['assessment']['totalPremium'], 'only accepted members are priced');
});

test('age surcharge 25 % from 56 to 70', function () {
    $r = assess([member('m1', 'principal', 57)]);
    $m = $r['assessment']['members'][0];
    same(25, $m['ageSurchargeRate'], 'age surcharge');
    same(25, $m['surchargeRate'], 'rate');
    same(250000, $m['premium'], '200 000 × 1.25');
    same('surcharge', $r['assessment']['decision'], 'decision');
    contains(array_column($r['estimate']['members'][0]['surcharges'], 'label'), 'Âge (56–70 ans)', 'age line in the estimate');
    $r = assess([member('m1', 'principal', 55)]);
    same(0, $r['assessment']['members'][0]['ageSurchargeRate'], 'no age surcharge at 55');
});

test('lifestyle and history rates add up (outside the family limit)', function () {
    $r = assess([member('m1', 'principal', 30, 'M', [yes('tabac'), yes('alcool'), yes('hospitalisation'), yes('operation')])]);
    $m = $r['assessment']['members'][0];
    same(12 + 8 + 4 + 6, $m['surchargeRate'], 'sum of lifestyle + history rates');
    same(130000, $m['premium'], '100 000 × 1.30');
    same(false, $m['needsReview'], 'no review');
    same([], $m['families'], 'no pathology family');
    same('surcharge', $r['estimate']['decision'], 'decision surcharge');
    same(['Tabac', 'Alcool', 'Hospitalisation', 'Opération chirurgicale'], array_column($r['estimate']['members'][0]['surcharges'], 'label'), 'labels');
});

test('pathology level 3 and level 2 proposal', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension'])])]);
    $m = $r['assessment']['members'][0];
    $f = familyOf($m, 'coeur');
    same(3, $f['finalLevel'], 'hypertension → level 3');
    same(18, $f['finalRate'], 'family rate');
    same(18, $m['surchargeRate'], 'member rate');
    same(118000, $m['premium'], 'premium');

    $r = assess([member('m1', 'principal', 30, 'F', [yes('poumons', ['asthme'])])]);
    $m = $r['assessment']['members'][0];
    same(2, familyOf($m, 'poumons')['finalLevel'], 'level 2 allowed → proposed level 2');
    same(0, $m['surchargeRate'], 'level 2: no surcharge');
    same('standard', $r['assessment']['decision'], 'still standard');
    same(2, $m['items'][0]['level'], 'item level 2 in the staff view');

    $r = assess([member('m1', 'principal', 30, 'F', [yes('poumons', ['asthme', 'bronchite'])])]);
    $f = familyOf($r['assessment']['members'][0], 'poumons');
    same(3, $f['finalLevel'], 'family level = highest item level');
    same(9, $f['finalRate'], 'family rate = highest level-3 rate');
});

test('exclusion (level 4)', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('sang', ['drepanocytose'])])]);
    $m = $r['assessment']['members'][0];
    same(['Drépanocytose'], $m['exclusions'], 'excluded pathology');
    same(4, $m['items'][0]['level'], 'item level 4');
    same(0, $m['surchargeRate'], 'no rate for an exclusion');
    same('surcharge', $r['assessment']['decision'], 'an exclusion makes the decision "surcharge"');
    same(['Drépanocytose'], $r['estimate']['members'][0]['exclusions'], 'exclusion in the estimate');
});

test('toDefine and unknown items → review', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('cancers', ['sida'])])]);
    $m = $r['assessment']['members'][0];
    same(true, $m['needsReview'], 'toDefine → needsReview');
    same('review', $r['assessment']['decision'], 'decision review');
    same('review', $m['items'][0]['level'], 'item level "à évaluer"');
    contains(array_column($r['estimate']['messages'], 'text'), "étudié par l'assureur", 'estimate says the file will be reviewed');
    $r = assess([member('m1', 'principal', 30, 'F', [yes('orl', ['otite'])])]);
    same(true, $r['assessment']['members'][0]['needsReview'], 'item missing from the matrix → review');
});

test('more than 2 pathology families → review, the proposal keeps the 2 highest', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome']), yes('metabolique', ['diabete']), yes('os', ['arthrose'])])]);
    $m = $r['assessment']['members'][0];
    same(true, $m['needsReview'], 'review');
    contains($m['reviewReasons'], 'Plus de 2 familles de pathologies : étude par le médecin-conseil', 'reason');
    same(22 + 18, $m['surchargeRate'], 'only the 2 highest rates are charged (diabète 22, cœur 18)');
    $charged = array_values(array_map(fn($f) => $f['family'], array_filter($m['families'], fn($f) => $f['charged'])));
    sort($charged);
    same(['coeur', 'metabolique'], $charged, 'charged families');
    same('review', $r['assessment']['decision'], 'decision');
    // Exactly two families: no review.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome'])])]);
    same(false, $r['assessment']['members'][0]['needsReview'], '2 families is fine');
    same(31, $r['assessment']['members'][0]['surchargeRate'], '18 + 13');
});

test('matrix not loaded → review, no surcharge, "Tarification par l\'assureur"', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('tabac'), yes('coeur', ['hypertension'])])], [], false, engine(null, true));
    $m = $r['assessment']['members'][0];
    same(false, $r['assessment']['matrixLoaded'], 'matrix not loaded');
    same(true, $m['needsReview'], 'review');
    same(0, $m['surchargeRate'], 'no surcharge computed');
    same('review', $r['assessment']['decision'], 'decision');
    contains(array_column($r['estimate']['messages'], 'text'), "Tarification par l'assureur", 'estimate message');
    // Even a clean file goes to review.
    $r = assess([member('m1', 'principal', 30)], [], false, engine(null, true));
    same('review', $r['assessment']['decision'], 'clean file without matrix → review');
    // An empty matrix counts as not loaded.
    $r = assess([member('m1', 'principal', 30)], [], false, engine(['families' => [], 'items' => []]));
    same(false, $r['assessment']['matrixLoaded'], 'empty matrix = not loaded');
});

test('BMI flags', function () {
    $bmi = fn(string $h, string $w) => assess([member('m1', 'principal', 30, 'F', [['questionId' => 'heightCm', 'value' => $h], ['questionId' => 'weightKg', 'value' => $w]])])['assessment']['members'][0];
    $m = $bmi('170', '50');
    contains(array_column($m['flags'], 'label'), 'Maigreur', 'BMI 17.3');
    $m = $bmi('170', '80');
    contains(array_column($m['flags'], 'label'), 'Surpoids', 'BMI 27.7');
    same(false, $m['needsReview'], 'overweight is informative');
    $m = $bmi('170', '100');
    contains(array_column($m['flags'], 'label'), 'Obésité', 'BMI 34.6');
    same(false, $m['needsReview'], 'obesity is informative');
    $m = $bmi('160', '110');
    contains(array_column($m['flags'], 'label'), 'Obésité sévère', 'BMI 43');
    same(true, $m['needsReview'], 'severe obesity → review');
    same(0, $m['surchargeRate'], 'no automatic surcharge for BMI');
    // Child: informative (Z-score).
    $r = assess([member('m1', 'principal', 30), member('m2', 'child', 8, 'M', [['questionId' => 'heightCm', 'value' => '120'], ['questionId' => 'weightKg', 'value' => '60']], 'Ali')]);
    $child = $r['assessment']['members'][1];
    contains(array_column($child['flags'], 'label'), 'Z-score', 'child BMI flag is informative');
    same(false, $child['needsReview'], 'no review from a child BMI');
});

test('blood pressure flags and normalization', function () {
    $ta = fn(string $value) => assess([member('m1', 'principal', 30, 'F', [['questionId' => 'bloodPressure', 'value' => $value]])])['assessment']['members'][0];
    $m = $ta('12/8');
    contains(array_column($m['flags'], 'label'), 'Tension 120/80 : normale', '"12/8" is normalized ×10');
    $m = $ta('145/85');
    contains(array_column($m['flags'], 'label'), 'élevée', '≥ 140/90');
    same(false, $m['needsReview'], 'high is informative');
    $m = $ta('165/95');
    contains(array_column($m['flags'], 'label'), 'très élevée', '≥ 160/100');
    $m = $ta('185/115');
    contains(array_column($m['flags'], 'label'), 'alerte médicale', '≥ 180/110');
    same(true, $m['needsReview'], 'medical alert → review');
    same(null, SubscriptionQuestionnaire::parseBloodPressure('80/120'), 'diastolic above systolic is rejected');
    same([120, 80], SubscriptionQuestionnaire::parseBloodPressure('120 / 80'), 'spaces');
});

test('consistency checks', function () {
    // Pregnancy declared for a man: ignored and flagged.
    $r = assess([member('m1', 'principal', 30, 'M', [yes('grossesse')])]);
    $m = $r['assessment']['members'][0];
    same(['pregnancy_ignored'], array_values(array_intersect(array_column($m['checks'], 'code'), ['pregnancy_ignored'])), 'pregnancy flagged');
    same(0, $m['surchargeRate'], 'pregnancy of a man is not priced');
    same([], $m['items'], 'no item from an ignored answer');
    // Pregnancy for a woman: level 2 proposal.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('grossesse', [], '3 mois')])]);
    same(2, $r['assessment']['members'][0]['items'][0]['level'] ?? null, 'pregnancy → level 2 for a woman');
    // SS electrophoresis without drépanocytose.
    $r = assess([member('m1', 'principal', 30, 'F', [['questionId' => 'electrophoresis', 'value' => 'SS']])]);
    $m = $r['assessment']['members'][0];
    contains(array_column($m['checks'], 'code'), 'electrophoresis_ss', 'SS alert');
    same(true, $m['needsReview'], 'alert → review');
    $r = assess([member('m1', 'principal', 30, 'F', [['questionId' => 'electrophoresis', 'value' => 'SS'], yes('sang', ['drepanocytose'])])]);
    check(!in_array('electrophoresis_ss', array_column($r['assessment']['members'][0]['checks'], 'code'), true), 'no SS alert when drépanocytose is declared');
    // "Yes" without details.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('hospitalisation', [], '')])]);
    $m = $r['assessment']['members'][0];
    contains(array_column($m['checks'], 'code'), 'detail_missing', 'missing details warning');
    same(false, $m['needsReview'], 'a warning does not force review');
    // Height out of range: error → review.
    $r = assess([member('m1', 'principal', 30, 'F', [['questionId' => 'heightCm', 'value' => '260']])]);
    $m = $r['assessment']['members'][0];
    contains(array_column($m['checks'], 'code'), 'heightCm_range', 'height out of range');
    same(true, $m['needsReview'], 'error → review');
    // Pathology "yes" without any item.
    $r = assess([member('m1', 'principal', 30, 'F', [['questionId' => 'coeur', 'value' => 'true', 'detail' => 'x']])]);
    contains(array_column($r['assessment']['members'][0]['checks'], 'code'), 'yes_without_item', 'yes without item');
    // General question with a missing detail.
    $r = engine()->assess(['members' => [member('m1', 'principal', 30)], 'general' => [['questionId' => 'otherInsurance', 'value' => 'true']]], sampleFormula());
    contains(array_column($r['assessment']['checks'], 'code'), 'detail_missing', 'general detail missing');
});

test('pricing: per beneficiary type and age band, missing price → review', function () {
    $r = assess([member('m1', 'principal', 50), member('m2', 'spouse', 48, 'M', [], 'Moussa'), member('m3', 'child', 10, 'M', [], 'Ali')]);
    $members = $r['assessment']['members'];
    same([200000, 80000, 40000], array_column($members, 'basePremium'), 'barème per beneficiary');
    same(200000 + 80000 + 40000 + 5000, $r['assessment']['totalPremium'], 'total with fees once');
    $r = assess([member('m1', 'principal', 30), member('m2', 'child', 26, 'M', [], 'Ali')]);
    $child = $r['assessment']['members'][1];
    same(true, $child['priceMissing'], 'no child price at 26');
    same(true, $child['needsReview'], 'missing price → review');
    contains($child['reviewReasons'], 'Tarif manquant', 'reason');
    same('review', $r['assessment']['decision'], 'decision review');
    contains(array_column($r['estimate']['members'][1]['messages'], 'text'), 'Tarif manquant', 'estimate member message');
    same(null, $r['estimate']['members'][1]['basePremium'], 'estimate: unknown base premium is null, not 0');
    same(null, $r['estimate']['members'][1]['premium'], 'estimate: unknown premium is null, not 0');
    same(0, $r['estimate']['members'][1]['surchargeAmount'], 'estimate: surcharge amount stays an integer');
    same(100000, $r['estimate']['members'][0]['premium'], 'estimate: priced beneficiary unchanged');
    $refused = engine()->assess(['members' => [member('m1', 'principal', 30), member('m2', 'child', 26, 'M', [], 'Ali')], 'general' => []], sampleFormula(),
        ['members' => ['m2' => ['accepted' => false]]], true);
    same(0, $refused['estimate']['members'][1]['premium'], 'estimate: refused beneficiary without price → premium 0');
    same(null, UnderwritingEngine::price(sampleFormula(), 'principal', 17), 'no principal price below 18');
    same(100000, UnderwritingEngine::price(sampleFormula(), 'principal', 45), 'inclusive upper bound');
    same(200000, UnderwritingEngine::price(sampleFormula(), 'principal', 46), 'next band');
    // Provisional barème.
    $r = assess([member('m1', 'principal', 30)], [], false, null, sampleFormula(true));
    same(true, $r['estimate']['provisionalPricing'], 'provisional pricing flag');
    contains(array_column($r['estimate']['messages'], 'text'), 'Tarif provisoire', 'provisional message');
    // Rounding: base × (100 + rate) / 100.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('peau', ['eczema'])])]);
    same(103000, $r['assessment']['members'][0]['premium'], '100 000 × 1.03');
    same(3000, $r['estimate']['members'][0]['surchargeAmount'], 'surcharge amount');
});

test('staff overrides', function () {
    $members = [member('m1', 'principal', 30, 'F', [yes('poumons', ['asthme']), yes('sang', ['drepanocytose'])]), member('m2', 'spouse', 64, 'M', [], 'Moussa'),
        member('m3', 'child', 10, 'M', [], 'Ali')];
    // Raise asthme to level 3 (matrix rate), extra rate, accept the over-age spouse, refuse the child, replace exclusions.
    $decision = ['members' => [
        'm1' => ['families' => ['poumons' => ['level' => 3]], 'extraRate' => 5, 'exclusions' => ['Drépanocytose', 'Asthme sévère']],
        'm2' => ['accepted' => true],
        'm3' => ['accepted' => false],
    ]];
    $r = assess($members, $decision, true);
    [$m1, $m2, $m3] = $r['assessment']['members'];
    same(3, familyOf($m1, 'poumons')['finalLevel'], 'family raised to 3');
    same(7, familyOf($m1, 'poumons')['finalRate'], 'matrix level-3 rate used');
    same(12, $m1['surchargeRate'], '7 + extra 5');
    same(['Drépanocytose', 'Asthme sévère'], $m1['exclusions'], 'staff exclusions replace the proposal');
    same(true, $m2['accepted'], 'over-age spouse accepted by staff');
    same(80000 + 20000, $m2['premium'], 'accepted spouse priced with the age surcharge (64 → +25 %)');
    same(false, $m3['accepted'], 'child refused');
    same(0, $m3['premium'], 'refused member not priced');
    same(112000 + 100000 + 5000, $r['assessment']['totalPremium'], 'total of accepted members + fees');
    same('surcharge', $r['assessment']['decision'], 'final decision');
    same(true, $r['estimate']['final'], 'final estimate');
    same(false, $r['estimate']['members'][2]['eligible'], 'refused child shown as not eligible');
    contains(array_column($r['estimate']['members'][2]['messages'], 'text'), "non retenu par l'assureur", 'refusal message');

    // Explicit rate, level 4 → exclusion, level 1 → removes a surcharge.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome'])])],
        ['members' => ['m1' => ['families' => ['coeur' => ['level' => 3, 'rate' => 30], 'yeux' => ['level' => 4]]]]], true);
    $m = $r['assessment']['members'][0];
    same(30, $m['surchargeRate'], 'explicit staff rate');
    same(['Yeux'], $m['exclusions'], 'family at level 4 is excluded');
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension'])])], ['members' => ['m1' => ['families' => ['coeur' => ['level' => 1]]]]], true);
    same(0, $r['assessment']['members'][0]['surchargeRate'], 'level 1: no surcharge');
    same('standard', $r['assessment']['decision'], 'standard after override');

    // Staff family levels charge every level-3 family (the 2-family limit only applies to the proposal).
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome']), yes('metabolique', ['diabete'])])],
        ['members' => ['m1' => ['families' => ['coeur' => ['level' => 3], 'yeux' => ['level' => 3], 'metabolique' => ['level' => 3]]]]], true);
    same(18 + 13 + 22, $r['assessment']['members'][0]['surchargeRate'], 'three families charged by staff decision');

    // Negative extra rate never makes the rate negative.
    $r = assess([member('m1', 'principal', 30)], ['members' => ['m1' => ['extraRate' => -10]]], true);
    same(0, $r['assessment']['members'][0]['surchargeRate'], 'rate floor 0');
});

test('the estimate never exposes item levels or the matrix', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('poumons', ['asthme'])])]);
    $json = json_encode($r['estimate'], JSON_UNESCAPED_UNICODE);
    foreach (['level3Rate', 'level2Allowed', 'toDefine', '"items"', '"families"', 'proposedLevel', 'matrixVersion', 'SAMPLE-TEST'] as $secret) {
        check(!str_contains($json, $secret), "estimate leaks $secret");
    }
    $keys = array_keys($r['estimate']['members'][0]);
    sort($keys);
    same(['age', 'basePremium', 'eligible', 'exclusions', 'fullName', 'messages', 'premium', 'ref', 'relationLabel', 'surchargeAmount', 'surchargeRate', 'surcharges'], $keys, 'estimate member keys (DESIGN §5.6)');
    $keys = array_keys($r['estimate']);
    sort($keys);
    same(['decision', 'eligible', 'fees', 'final', 'members', 'messages', 'periodLabel', 'provisionalPricing', 'totalPremium', 'waitingPeriods'], $keys, 'estimate keys');
    same(['Lunetterie : 6 mois', 'Maternité : 10 mois', 'Prothèses : 10 mois', 'Maladies chroniques : 12 mois'], $r['estimate']['waitingPeriods'], 'waiting periods');
});

test('questionnaire answers normalization (§5.4)', function () {
    $q = SubscriptionQuestionnaire::load(dirname(__DIR__));
    $index = SubscriptionQuestionnaire::memberIndex($q);
    $answers = SubscriptionQuestionnaire::normalizeAnswers($index, [
        ['questionId' => 'coeur', 'value' => 'true', 'items' => ['hypertension', 'not_an_item', 'hypertension'], 'detail' => ' 2019 '],
        ['questionId' => 'poumons', 'value' => 'false', 'items' => ['asthme']],
        ['questionId' => 'bloodPressure', 'value' => '13/9'],
        ['questionId' => 'heightCm', 'value' => '172,5'],
        ['questionId' => 'bloodGroup', 'value' => 'Z+'],
        ['questionId' => 'unknown', 'value' => 'x'],
        ['questionId' => 'tabac', 'value' => true],
    ]);
    $byId = array_column($answers, null, 'questionId');
    same(['hypertension'], $byId['coeur']['items'], 'unknown and duplicate items dropped');
    same('2019', $byId['coeur']['detail'], 'detail trimmed');
    same([], $byId['poumons']['items'], 'no items on "false"');
    same('130/90', $byId['bloodPressure']['value'], 'cmHg normalized');
    same('172.5', $byId['heightCm']['value'], 'decimal comma');
    check(!isset($byId['bloodGroup']), 'invalid option dropped');
    check(!isset($byId['unknown']), 'unknown question dropped');
    same('true', $byId['tabac']['value'], 'boolean value');
    // Unknown kind → text.
    $answer = SubscriptionQuestionnaire::normalizeAnswer(['id' => 'future', 'kind' => 'signature'], ['value' => 'abc']);
    same('abc', $answer['value'] ?? null, 'unknown kind treated as text');
    // Applicability.
    same(false, SubscriptionQuestionnaire::applies($index['grossesse'], 'M', 30), 'pregnancy does not apply to men');
    same(false, SubscriptionQuestionnaire::applies($index['grossesse'], 'F', 10), 'nor under 12');
    same(true, SubscriptionQuestionnaire::applies($index['grossesse'], 'F', 12), 'applies at 12');
    same(false, SubscriptionQuestionnaire::applies($index['profession'], 'F', 17), 'profession from 18');
    // Documents per age.
    same(['photo', 'identity', 'vaccination'], array_column(SubscriptionQuestionnaire::documentsFor($q, 18), 'kind'), 'adult documents');
    same(['photo', 'birth_certificate', 'vaccination'], array_column(SubscriptionQuestionnaire::documentsFor($q, 17), 'kind'), 'minor documents');
});

test('matrix validation', function () {
    $check = SubscriptionMatrix::validate(sampleMatrix(), SubscriptionQuestionnaire::load(dirname(__DIR__)));
    same([], $check['errors'], 'sample matrix is valid');
    contains($check['warnings'], 'sans règle dans la matrice', 'questionnaire items missing from the sample are reported');
    $bad = sampleMatrix();
    $bad['items']['hypertension']['family'] = 'nope';
    $bad['items']['tabac']['level3Rate'] = 'dix';
    $check = SubscriptionMatrix::validate($bad);
    same(2, count($check['errors']), 'unknown family and invalid rate');
    same(['errors' => ['Matrice : « families » manquant (identifiant → libellé).', 'Matrice : « items » manquant (affection → règle).']],
        ['errors' => SubscriptionMatrix::validate([])['errors']], 'empty matrix');
});

test('English labels (Accept-Language: en)', function () {
    $raw = SubscriptionQuestionnaire::load(dirname(__DIR__));
    // Every wording of the bulletin has its English translation next to it.
    $untranslated = [];
    foreach ($raw['sections'] as $section) {
        if (!isset($section['titleEn']) && $section['title'] !== 'Vaccinations') $untranslated[] = $section['id'];
        foreach ($section['questions'] as $q) {
            foreach (['label', 'detailLabel', 'help'] as $key) if (isset($q[$key]) && !isset($q[$key . 'En'])) $untranslated[] = $q['id'] . '.' . $key;
            foreach ($q['items'] ?? [] as $item) if (!isset($item['labelEn'])) $untranslated[] = $item['id'];
            foreach ($q['options'] ?? [] as $o) if ($o['code'] === 'unknown' && !isset($o['labelEn'])) $untranslated[] = $q['id'] . '.unknown';
        }
    }
    foreach ($raw['general'] as $q) foreach (['label', 'detailLabel'] as $key) if (isset($q[$key]) && !isset($q[$key . 'En'])) $untranslated[] = $q['id'] . '.' . $key;
    foreach ($raw['documents'] as $d) if (!isset($d['labelEn'])) $untranslated[] = $d['kind'];
    if (!isset($raw['declaration']['textEn'])) $untranslated[] = 'declaration';
    same([], $untranslated, 'every label translated');

    $settings = SubscriptionSettings::defaults();
    $fr = SubscriptionQuestionnaire::publicJson($raw, $settings, 'fr');
    $en = SubscriptionQuestionnaire::publicJson($raw, $settings, 'en');
    $translationKeys = function (array $node) use (&$translationKeys): int {
        $n = 0;
        foreach ($node as $k => $v) {
            if (is_string($k) && in_array($k, ['labelEn', 'titleEn', 'detailLabelEn', 'helpEn', 'textEn'], true)) $n++;
            if (is_array($v)) $n += $translationKeys($v);
        }
        return $n;
    };
    same(0, $translationKeys($fr) + $translationKeys($en), 'no translation key in the public JSON (same shape as DESIGN §5.3)');
    same('Mode de vie', $fr['sections'][0]['title'], 'French title');
    same('Lifestyle', $en['sections'][0]['title'], 'English title');
    $index = SubscriptionQuestionnaire::memberIndex($en);
    same('Do you smoke?', $index['tabac']['label'], 'English question');
    same('High blood pressure', array_column($index['coeur']['items'], 'label', 'id')['hypertension'], 'English item');
    same('Why and when?', $index['hospitalisation']['detailLabel'], 'English detail label');
    same("I don't know", array_column($index['bloodGroup']['options'], 'label', 'code')['unknown'], 'English option');
    same('Copy of the identity document', SubscriptionQuestionnaire::documentLabel($en, 'identity'), 'English document label');
    same("Copie de la pièce d'identité", SubscriptionQuestionnaire::documentLabel($fr, 'identity'), 'French document label');
    check(str_starts_with($en['declaration']['text'], 'I, the undersigned') && $en['declaration']['version'] === $fr['declaration']['version'], 'English declaration, same version');
    same(array_column(SubscriptionQuestionnaire::memberQuestions($fr), 'id'), array_column(SubscriptionQuestionnaire::memberQuestions($en), 'id'), 'same questions, same ids');
    same(['code' => 'optique', 'label' => 'Eyewear', 'months' => 6], $en['rules']['waitingPeriods'][0], 'English waiting period in the rules');
    same(['code' => 'optique', 'label' => 'Lunetterie', 'months' => 6], $fr['rules']['waitingPeriods'][0], 'French waiting period in the rules');

    // Engine in English: labels of surcharges, exclusions and waiting periods.
    $engineEn = new UnderwritingEngine(SubscriptionQuestionnaire::localize($raw, 'en'), sampleMatrix(), $settings, 'en', TODAY);
    $r = $engineEn->assess(['members' => [member('m1', 'principal', 30, 'F', [yes('tabac'), yes('coeur', ['hypertension']), yes('sang', ['drepanocytose'])])], 'general' => []], sampleFormula());
    $m = $r['estimate']['members'][0];
    contains(array_column($m['surcharges'], 'label'), 'Tobacco', 'English lifestyle surcharge');
    contains(array_column($m['surcharges'], 'label'), 'Heart', 'English family label (matrix families are named in French)');
    contains($m['exclusions'], 'Sickle-cell disease', 'English exclusion');
    same('Eyewear: 6 months', $r['estimate']['waitingPeriods'][0], 'English waiting period line');
    same('Lunetterie : 6 mois', SubscriptionSettings::waitingPeriodLine($settings['waitingPeriods'][0], 'fr'), 'French waiting period line');

    // Waiting-period labels: labelEn, else the default English label of an unchanged default, else French.
    same('Eyewear', SubscriptionSettings::waitingPeriodLabel(['code' => 'optique', 'label' => 'Lunetterie', 'months' => 6], 'en'), 'stored without labelEn → default English label');
    same('Lunettes', SubscriptionSettings::waitingPeriodLabel(['code' => 'optique', 'label' => 'Lunettes', 'months' => 6], 'en'), 'renamed by staff, no English → French label');
    same('Glasses', SubscriptionSettings::waitingPeriodLabel(['code' => 'optique', 'label' => 'Lunettes', 'labelEn' => 'Glasses', 'months' => 6], 'en'), 'English label set by staff');
    same('Eyewear: 1 month', SubscriptionSettings::waitingPeriodLine(['code' => 'optique', 'label' => 'Lunetterie', 'months' => 1], 'en'), 'singular month');
    same([['code' => 'optique', 'label' => 'Lunettes', 'months' => 6, 'labelEn' => 'Glasses'], ['code' => 'maternite', 'label' => 'Maternité', 'months' => 10]],
        SubscriptionSettings::validate('waitingPeriods', [['code' => 'optique', 'label' => 'Lunettes', 'labelEn' => ' Glasses ', 'months' => 6],
            ['code' => 'maternite', 'label' => 'Maternité', 'labelEn' => '', 'months' => 10]]), 'labelEn validated (optional)');
});

test('settings validation and S/P brackets', function () {
    $defaults = SubscriptionSettings::defaults();
    same(60, $defaults['ageRules']['maxSubscriptionAge'], 'default age limit');
    same('ASP', $defaults['memberNumberPrefix'], 'default prefix');
    same(15, $defaults['paymentLinkDays'], 'default link validity');
    same(['a@example.test', 'b@example.test'], SubscriptionSettings::validate('notifyEmails', 'A@example.test; b@example.test, a@example.test'), 'e-mail list');
    $threw = false;
    try { SubscriptionSettings::validate('memberNumberPrefix', 'TOO-LONG-PREFIX'); } catch (InvalidArgumentException) { $threw = true; }
    same(true, $threw, 'invalid prefix rejected');
    $brackets = $defaults['spAdjustment'];
    same(0, SubscriptionAdjustment::bracket($brackets, 64.9)['rate'], '64.9 % → 0');
    same(15, SubscriptionAdjustment::bracket($brackets, 65.0)['rate'], '65 % → 15');
    same(90, SubscriptionAdjustment::bracket($brackets, 129.99)['rate'], '129.99 % → 90');
    same(null, SubscriptionAdjustment::bracket($brackets, 130.0)['rate'], '≥ 130 % → révision tarifaire');
});

test('optional AI review: off by default, pseudonymized payload', function () {
    putenv('SUBSCRIPTION_AI_REVIEW');
    same(false, SubscriptionAiReview::enabled(), 'off unless SUBSCRIPTION_AI_REVIEW=1 and a key are set');
    $member = member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension'], 'Suivie par le Dr Diallo depuis 2019')], 'Mariètou');
    $member['lastName'] = 'Sarrfictif';
    $payload = SubscriptionAiReview::payload(['data' => ['members' => [$member], 'general' => [['questionId' => 'familyDoctor', 'value' => 'true', 'detail' => 'Dr Diallo, Plateau']]]],
        SubscriptionQuestionnaire::load(dirname(__DIR__)));
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
    foreach (['Mariètou', 'Sarrfictif', 'Diallo', 'Plateau', 'Comptable', $member['birthDate']] as $identifying) {
        check(!str_contains($json, $identifying), "payload leaks $identifying");
    }
    same('B1', $payload['beneficiaries'][0]['beneficiary'], 'pseudonym');
    same(30, $payload['beneficiaries'][0]['age'], 'age only');
    contains($payload['beneficiaries'][0]['answers'], 'Hypertension', 'structured answers kept');
});

test('waiting-period end dates', function () {
    same('2027-05-15', SubSupport::addMonths('2026-11-15', 6), '+6 months');
    same('2027-02-28', SubSupport::addMonths('2026-08-31', 6), 'end of month clamped');
    same('2028-02-29', SubSupport::addMonths('2027-04-30', 10), 'leap year');
    same('2027-11-15', SubSupport::addMonths('2026-11-15', 12), '+12 months');
    $cover = ['waitingPeriods' => [['code' => 'optique', 'label' => 'Lunetterie', 'months' => 6, 'endDate' => '2027-05-15'],
        ['code' => 'prothese', 'label' => 'Prothèses', 'months' => 10, 'endDate' => '2027-09-15']]];
    contains([SubscriptionCoverage::waitingPeriodFlag($cover, 'optique', '2027-05-14')], "Dans le délai d'attente : Lunetterie (6 mois, jusqu'au 15/05/2027)", 'inside');
    same(null, SubscriptionCoverage::waitingPeriodFlag($cover, 'optique', '2027-05-15'), 'over on the end date');
    same(null, SubscriptionCoverage::waitingPeriodFlag($cover, 'dentaire', '2027-01-01', 'Soins de carie'), 'dental care without prosthesis');
    check(SubscriptionCoverage::waitingPeriodFlag($cover, 'dentaire', '2027-01-01', 'Couronne / PROTHÈSE') !== null, 'dental prosthesis');
});

test('PDF writer: valid multi-page document with wrapping', function () {
    $pdf = new Pdf('Test é', 'pied');
    for ($i = 0; $i < 120; $i++) $pdf->text(str_repeat('Ligne longue à couper automatiquement ', 4) . $i);
    $pdf->table(['A', 'B'], [['x', 'y']], [250, 249]);
    $bytes = $pdf->output();
    check(str_starts_with($bytes, '%PDF-1.4'), 'PDF header');
    check(str_contains($bytes, '%%EOF'), 'PDF trailer');
    check(preg_match('#/Count (\d+)#', $bytes, $m) === 1 && (int)$m[1] >= 3, 'several pages');
    // xref offsets point at the objects.
    preg_match('/startxref\n(\d+)/', $bytes, $m);
    check(substr($bytes, (int)$m[1], 4) === 'xref', 'startxref offset');
});

// ── Report ──────────────────────────────────────────────

$failed = $GLOBALS['failed'];
foreach ($failed as $failure) fwrite(STDERR, "FAIL $failure\n");
printf("%d assertion(s) passed, %d failed\n", $GLOBALS['passed'], count($failed));
exit($failed ? 1 : 0);
