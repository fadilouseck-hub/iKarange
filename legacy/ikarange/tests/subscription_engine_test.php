<?php
/**
 * Unit tests of the underwriting engine (docs/subscription/DESIGN.md §2, §3, §5.6, §9) — pure PHP, no MySQL.
 *
 *   php legacy/ikarange/tests/subscription_engine_test.php
 *
 * Uses the committed public questionnaire and a SAMPLE matrix defined below with made-up rates: never the insurer's
 * confidential values (config/subscription/matrix.local.json and formulas.local.json are not read here). The barème
 * tests (formula validation and integer bounds, contract schedule lines and sous-types, family limit per contract
 * year) use made-up amounts too; the online-cover test
 * runs SubscriptionCoverage on an in-memory SQLite database (skipped when pdo_sqlite is not available).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;

$root = dirname(__DIR__);
require_once $root . '/src/core/Subscription/autoload.php';

const TODAY = '2026-11-15';

// ── Tiny assertion helpers ──────────────────────────────

$GLOBALS['passed'] = 0;
$GLOBALS['failed'] = [];
$GLOBALS['skipped'] = [];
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

// ── Barème fixtures (made-up amounts, not the insurer's) ─

/** A cover as SubscriptionCoverage::forMember() returns it (rates already resolved), with a fictional schedule. */
function sampleCover(?array $schedule = null): array
{
    return ['policyId' => 1, 'number' => 'ASP-2026-000042', 'adherentId' => 12, 'principalId' => 10, 'coverageRate' => 80,
        'startDate' => '2026-11-01', 'endDate' => '2027-10-31', 'formulaName' => 'Formule test', 'annualLimit' => 500000, 'familyLimit' => 100000,
        'memberIds' => [10, 11, 12], 'waitingPeriods' => [],
        'schedule' => $schedule ?? [
            ['typeActe' => 'consultation', 'label' => 'Consultations (test)', 'rate' => 80, 'ceiling' => 20000, 'ceilingPeriod' => 'par_an'],
            ['typeActe' => 'maternite', 'label' => 'Maternité (test)', 'rate' => 100, 'ceiling' => 60000, 'ceilingPeriod' => 'par_an'],
            ['typeActe' => 'maternite_chirurgicale', 'label' => 'Accouchement chirurgical (test)', 'rate' => 100, 'ceiling' => 300000, 'ceilingPeriod' => 'par_evenement'],
            ['typeActe' => 'hospitalisation', 'label' => 'Hospitalisation (test)', 'rate' => 90, 'ceiling' => null, 'ceilingPeriod' => null],
            ['typeActe' => 'optique', 'label' => 'Optique (test)', 'rate' => 70, 'ceiling' => 50000, 'ceilingPeriod' => 'par_2_ans'],
        ]];
}

/** A benefit-schedule line in the SubscriptionCatalog input format (claim line on consultations by default). */
function guaranteeLine(array $changes = []): array
{
    return array_replace(['code' => 'consultation', 'label' => 'Consultations (test)', 'rateLabel' => '80 %', 'limitLabel' => '20 000 F / an',
        'description' => '', 'typeActe' => 'consultation', 'rate' => null, 'ceiling' => 20000, 'ceilingPeriod' => 'par_an'], $changes);
}

/** A formula in the SubscriptionCatalog input format (formulas.provisional.json keys + the barème keys). */
function formulaInput(array $changes = [], ?array $guarantees = null): array
{
    return array_replace([
        'code' => 'test_validation', 'name' => 'Formule validation (test)', 'coverageRate' => 80,
        'territorialities' => [['code' => 'SN', 'label' => 'Sénégal']], 'annualLimit' => 500000, 'familyLimit' => 1340000, 'feesAmount' => 5000,
        'maxDependents' => 5, 'provisional' => false,
        'prices' => [['beneficiary' => 'principal', 'ageMin' => 18, 'ageMax' => 70, 'amount' => 100000], ['beneficiary' => 'child', 'ageMin' => 0, 'ageMax' => 25, 'amount' => 40000]],
        'guarantees' => $guarantees ?? [
            guaranteeLine(),
            guaranteeLine(['code' => 'hospitalisation', 'label' => 'Hospitalisation (test)', 'typeActe' => 'hospitalisation', 'rate' => 100, 'ceiling' => null, 'ceilingPeriod' => null]),
            guaranteeLine(['code' => 'chambre', 'label' => 'Chambre (affichage seul)', 'typeActe' => null, 'rate' => null, 'ceiling' => null, 'ceilingPeriod' => null]),
        ],
    ], $changes);
}

/** Message of the InvalidArgumentException thrown by validateFormula(), null when the formula is valid. */
function validationError(array $data): ?string
{
    try {
        SubscriptionCatalog::validateFormula($data);
        return null;
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
}

/** $row[$key], or "(absent)" when the key is missing (`??` cannot tell a null value from a missing key). */
function field(?array $row, string $key): mixed
{
    return is_array($row) && array_key_exists($key, $row) ? $row[$key] : '(absent)';
}

/** Rows with their keys sorted (compares lists of lines whatever the key order). */
function keySorted(?array $rows): ?array
{
    if ($rows === null) return null;
    return array_map(function ($row) {
        ksort($row);
        return $row;
    }, array_values($rows));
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

test('case 3: one flat surcharge, item rates do not add up', function () {
    $r = assess([member('m1', 'principal', 30, 'M', [yes('tabac'), yes('alcool'), yes('hospitalisation'), yes('operation')])]);
    $m = $r['assessment']['members'][0];
    same(3, $m['medicalCase'], 'highest level declared');
    same(25, $m['surchargeRate'], 'flat case-3 surcharge (insurer rule)');
    same(125000, $m['premium'], '100 000 × 1.25');
    same(false, $m['needsReview'], 'no review');
    same([], $m['families'], 'no pathology family');
    same('surcharge', $r['estimate']['decision'], 'decision surcharge');
    same(['Questionnaire médical (cas 3)'], array_column($r['estimate']['members'][0]['surcharges'], 'label'), 'one line, no rate per item');
});

test('pathology level 3 and level 2 proposal', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension'])])]);
    $m = $r['assessment']['members'][0];
    $f = familyOf($m, 'coeur');
    same(3, $f['finalLevel'], 'hypertension → level 3');
    same(18, $f['finalRate'], 'family rate');
    same(25, $m['surchargeRate'], 'member rate: flat case 3');
    same(125000, $m['premium'], 'premium');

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

test('case 4 (level 4): beneficiary refused; staff may still accept with the exclusion', function () {
    $r = assess([member('m1', 'principal', 30, 'F', [yes('sang', ['drepanocytose'])])]);
    $m = $r['assessment']['members'][0];
    same(4, $m['items'][0]['level'], 'item level 4');
    same(false, $m['eligible'], 'refused');
    same([], $m['exclusions'], 'nothing to exclude on a refused beneficiary');
    same('ineligible', $r['assessment']['decision'], 'decision ineligible');
    contains(array_column($r['estimate']['members'][0]['messages'], 'text'), 'cas 4', 'refusal shown to the applicant');
    $r = assess([member('m1', 'principal', 30, 'F', [yes('sang', ['drepanocytose'])])], ['members' => ['m1' => ['accepted' => true]]], true);
    same(['Drépanocytose'], $r['assessment']['members'][0]['exclusions'], 'accepted by staff: pathology excluded');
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
    same(25, $m['surchargeRate'], 'flat case 3, however many families');
    $charged = array_values(array_map(fn($f) => $f['family'], array_filter($m['families'], fn($f) => $f['charged'])));
    sort($charged);
    same(['coeur', 'metabolique'], $charged, 'charged families');
    same('review', $r['assessment']['decision'], 'decision');
    // Exactly two families: no review.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome'])])]);
    same(false, $r['assessment']['members'][0]['needsReview'], '2 families is fine');
    same(25, $r['assessment']['members'][0]['surchargeRate'], 'flat case 3');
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
    same(125000, $r['assessment']['members'][0]['premium'], '100 000 × 1.25');
    same(25000, $r['estimate']['members'][0]['surchargeAmount'], 'surcharge amount');
});

test('staff overrides', function () {
    $members = [member('m1', 'principal', 30, 'F', [yes('poumons', ['asthme']), yes('sang', ['drepanocytose'])]), member('m2', 'spouse', 64, 'M', [], 'Moussa'),
        member('m3', 'child', 10, 'M', [], 'Ali')];
    // Raise asthme to level 3 (matrix rate), extra rate, accept the over-age spouse, refuse the child, replace exclusions.
    $decision = ['members' => [
        'm1' => ['accepted' => true, 'families' => ['poumons' => ['level' => 3]], 'extraRate' => 5, 'exclusions' => ['Drépanocytose', 'Asthme sévère']],
        'm2' => ['accepted' => true],
        'm3' => ['accepted' => false],
    ]];
    $r = assess($members, $decision, true);
    [$m1, $m2, $m3] = $r['assessment']['members'];
    same(3, familyOf($m1, 'poumons')['finalLevel'], 'family raised to 3');
    same(7, familyOf($m1, 'poumons')['finalRate'], 'matrix level-3 rate used');
    same(30, $m1['surchargeRate'], 'flat case 3 (25) + extra 5');
    same(['Drépanocytose', 'Asthme sévère'], $m1['exclusions'], 'staff exclusions replace the proposal');
    same(true, $m2['accepted'], 'over-age spouse accepted by staff');
    same(80000 + 20000, $m2['premium'], 'accepted spouse priced with the age surcharge (64 → +25 %)');
    same(false, $m3['accepted'], 'child refused');
    same(0, $m3['premium'], 'refused member not priced');
    same(130000 + 100000 + 5000, $r['assessment']['totalPremium'], 'total of accepted members + fees');
    same('surcharge', $r['assessment']['decision'], 'final decision');
    same(true, $r['estimate']['final'], 'final estimate');
    same(false, $r['estimate']['members'][2]['eligible'], 'refused child shown as not eligible');
    contains(array_column($r['estimate']['members'][2]['messages'], 'text'), "non retenu par l'assureur", 'refusal message');

    // Family set to level 4 → refused (or accepted with the exclusion), level 1 → removes a surcharge.
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome'])])],
        ['members' => ['m1' => ['families' => ['coeur' => ['level' => 3], 'yeux' => ['level' => 4]]]]], true);
    same(false, $r['assessment']['members'][0]['accepted'], 'family at level 4: refused');
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome'])])],
        ['members' => ['m1' => ['accepted' => true, 'families' => ['coeur' => ['level' => 3], 'yeux' => ['level' => 4]]]]], true);
    $m = $r['assessment']['members'][0];
    same(25, $m['surchargeRate'], 'flat case 3');
    same(['Yeux'], $m['exclusions'], 'accepted by staff: family at level 4 is excluded');
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension'])])], ['members' => ['m1' => ['families' => ['coeur' => ['level' => 1]]]]], true);
    same(0, $r['assessment']['members'][0]['surchargeRate'], 'level 1: no surcharge');
    same('standard', $r['assessment']['decision'], 'standard after override');

    // Staff family levels charge every level-3 family (the 2-family limit only applies to the proposal).
    $r = assess([member('m1', 'principal', 30, 'F', [yes('coeur', ['hypertension']), yes('yeux', ['glaucome']), yes('metabolique', ['diabete'])])],
        ['members' => ['m1' => ['families' => ['coeur' => ['level' => 3], 'yeux' => ['level' => 3], 'metabolique' => ['level' => 3]]]]], true);
    same(25, $r['assessment']['members'][0]['surchargeRate'], 'three families at level 3: still one flat surcharge');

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

// ── Spreadsheet import / export (src/core/Spreadsheet.php, matrix Excel/CSV format) ──

require_once $root . '/src/core/Spreadsheet.php';

/** A temporary file with $bytes, removed at the end of the run. */
function tempSheet(string $bytes, string $ext): string
{
    static $dir = null;
    if ($dir === null) {
        $dir = sys_get_temp_dir() . '/ik-sheet-test-' . getmypid();
        @mkdir($dir, 0700, true);
        register_shutdown_function(function () use ($dir) {
            foreach (glob("$dir/*") ?: [] as $file) @unlink($file);
            @rmdir($dir);
        });
    }
    $path = $dir . '/f' . bin2hex(random_bytes(4)) . '.' . $ext;
    file_put_contents($path, $bytes);
    return $path;
}

/** Deep key sort (MySQL JSON does not keep the key order: only the content is compared). */
function deepSorted(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    ksort($value);
    return array_map('deepSorted', $value);
}

/** Message of the InvalidArgumentException thrown by $fn, null when none. */
function errorOf(callable $fn): ?string
{
    try {
        $fn();
        return null;
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
}

/** An .xlsx archive made of the given parts (ZipArchive). */
function zipParts(array $parts): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'ikz');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($parts as $name => $content) $zip->addFromString($name, $content);
    $zip->close();
    $bytes = (string)file_get_contents($tmp);
    unlink($tmp);
    return $bytes;
}

/** Matrix data read from an import file built from CSV text (rows joined with "\n"). */
function sheetImport(string $csv): array
{
    return SubscriptionMatrix::fromSheetRows(Spreadsheet::parseCsv($csv));
}

const SHEET_HEAD = "Paramètre;Valeur\nVersion;T-1\n\nFamille;Libellé\ncoeur;Cœur\nlifestyle;Mode de vie\nhistory;Antécédents\n\n"
    . "Identifiant;Affection;Groupe;Règle;Famille;Niv. 3 : taux %;Niv. 2 possible;Exclusion (niv. 4);À définir\n";

test('matrix spreadsheet: lossless round trip through CSV and XLSX', function () {
    $q = SubscriptionQuestionnaire::load(dirname(__DIR__));
    $data = sampleMatrix();
    // Beyond the sample: a family no item uses, an item unknown to the questionnaire, a 0 rate, extra rules keys,
    // a label that starts like a formula and needs escaping.
    $data['families']['vide'] = 'Famille sans affection';
    $data['families']['coeur'] = '=Cœur & <vaisseaux> "test"';
    $data['items']['hors_test'] = ['family' => 'history', 'exclusion' => true, 'toDefine' => true];
    $data['items']['tabac']['level3Rate'] = 0;
    $data['rules'] += ['seuilTest' => 3, 'noteTest' => 'texte libre', 'ratioTest' => 1.5, 'activeTest' => true];
    $want = deepSorted(SubscriptionMatrix::validate($data)['data']);
    $formats = class_exists('ZipArchive') ? ['csv', 'xlsx'] : ['csv'];
    if (!class_exists('ZipArchive')) $GLOBALS['skipped'][] = 'matrix XLSX round trip (no ZipArchive)';
    foreach ($formats as $format) {
        $bytes = SubscriptionMatrix::exportFile($data, $q, $format);
        $warnings = null;
        $read = SubscriptionMatrix::readFile(tempSheet($bytes, $format), "matrice.$format", $warnings);
        same($want, deepSorted(SubscriptionMatrix::validate($read)['data']), "$format: validate(read(export(d))) == validate(d)");
        same([], $warnings, "$format: no remark");
        same([], SubscriptionMatrix::validate($read, $q)['errors'], "$format: valid with the questionnaire");
    }
    $csv = SubscriptionMatrix::exportFile($data, $q, 'csv');
    check(str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, "\r\n") && str_contains($csv, "Paramètre;Valeur\r\n"), 'CSV: UTF-8 BOM, CRLF, ";"');
    check(str_contains($csv, "\"'=Cœur & <vaisseaux> \"\"test\"\"\""), 'CSV: a text starting with "=" is prefixed with "\'" (formula injection)');
    $rows = SubscriptionMatrix::toSheetRows($data, $q);
    same(SubscriptionMatrix::SHEET_TITLE, $rows[0][0], 'title row');
    $header = array_search(SubscriptionMatrix::SHEET_ITEM_HEADER, $rows, true);
    check(is_int($header), 'affections header row');
    $ids = array_column(array_slice($rows, $header + 1), 0);
    same(array_column(SubscriptionMatrix::scoredItems($q), 'id'), array_slice($ids, 0, -1), 'every questionnaire item, in bulletin order');
    same('hors_test', end($ids), 'items unknown to the questionnaire last');
    $byId = array_column(array_slice($rows, $header + 1), null, 0);
    same(['tabac', 'Fumez-vous ?', 'Mode de vie', 'Oui', 'lifestyle', 0, 'Non', 'Non', 'Non'], $byId['tabac'], 'rule row (0 is a real rate)');
    $withoutRule = array_values(array_diff($ids, array_keys($data['items'])))[0];
    same(['Non', '', '', '', ''], array_merge(array_slice($byId[$withoutRule], 3, 1), array_slice($byId[$withoutRule], 5)), 'item without rule: Règle = Non, no value');
    same('Hors questionnaire', $byId['hors_test'][2], 'unknown item group');

    // XLSX details: numbers as numbers, header rows bold, drop-down Oui/Non, the pure-PHP zip writer.
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        $zip->open(tempSheet(SubscriptionMatrix::exportFile($data, $q, 'xlsx'), 'xlsx'));
        $sheet = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        check(str_contains($sheet, '<formula1>&quot;Oui,Non&quot;</formula1>') && str_contains($sheet, '<autoFilter ref="A'), 'xlsx: Oui/Non list and filter on the affections');
        check(!str_contains($sheet, '<f>') && !str_contains($sheet, '<f '), 'xlsx: no formula cell');
        $pure = Spreadsheet::toXlsx($rows, 'Matrice', ['pureZip' => true]);
        $asText = array_map(fn($r) => array_map(fn($v) => (string)$v, $r), $rows);
        same(SubscriptionMatrix::fromSheetRows($asText)['data'], SubscriptionMatrix::fromSheetRows(Spreadsheet::read(tempSheet($pure, 'xlsx')))['data'],
            'xlsx written without ext-zip reads back the same');
    }

    // Template (no matrix yet): every item without rule, the default families; importing it unchanged is refused.
    $template = SubscriptionMatrix::toSheetRows(null, $q);
    $header = array_search(SubscriptionMatrix::SHEET_ITEM_HEADER, $template, true);
    same(['Non'], array_values(array_unique(array_column(array_slice($template, $header + 1), 3))), 'template: Règle = Non everywhere');
    $pathologyQuestions = count(array_filter(SubscriptionQuestionnaire::memberQuestions($q), fn($x) => ($x['kind'] ?? '') === 'pathologies'));
    same($pathologyQuestions + 2, count(SubscriptionMatrix::defaultFamilies($q)), 'template: one family per pathology question + lifestyle + history');
    check(!isset(SubscriptionMatrix::defaultFamilies($q)['grossesse']), 'template: no "grossesse" family (scored in gynecologie)');
    $read = SubscriptionMatrix::readFile(tempSheet(SubscriptionMatrix::exportFile(null, $q, 'csv'), 'csv'), 'modele.csv');
    contains(SubscriptionMatrix::validate($read)['errors'], '« items » manquant', 'template imported unchanged → no rule → refused');

    // JSON is still accepted (by name or by content), invalid JSON is reported as before.
    same(deepSorted($data), deepSorted(SubscriptionMatrix::readFile(tempSheet(json_encode($data, JSON_UNESCAPED_UNICODE), 'json'), 'matrice.json')), 'JSON file');
    same(deepSorted($data), deepSorted(SubscriptionMatrix::readFile(tempSheet(json_encode($data), 'xlsx'), 'mal-nommee.xlsx')), 'JSON content whatever the name');
    same('Fichier de matrice : JSON invalide.', errorOf(fn() => SubscriptionMatrix::readFile(tempSheet('{not json', 'json'), 'casse.json')), 'invalid JSON');
});

test('matrix spreadsheet: strict values, aliases and row errors (never the value)', function () {
    // Header aliases, accents/case ignored, Règle inferred, family given by its label, "12 %", Non flags.
    $r = sheetImport("Matrice (titre ignoré)\n\nparametre;VALEUR\nversion;T-2\nConfidentiel;non\nRègle seuilTest;4\n\n"
        . "famille;libelle\nCOEUR;Cœur\nlifestyle;Mode de vie\n\nIdentifiant;Dans la matrice;Famille;Taux niveau 3 (%);Exclusion;A definir\n"
        . "tabac;Oui;lifestyle;12 %;Non;\nhypertension;;coeur;\u{202F}7,0;non;NON\nasthme;Non;coeur;9;;\npalpitations;x;Cœur;0;;\nglaucome;;;;;\n");
    same([], $r['errors'], 'aliases: no error');
    same(['tabac' => ['family' => 'lifestyle', 'level3Rate' => 12], 'hypertension' => ['family' => 'coeur', 'level3Rate' => 7],
        'palpitations' => ['family' => 'coeur', 'level3Rate' => 0]], $r['data']['items'], 'rules read ("Non" is false, empty Règle with a rate = Oui, label → family id)');
    same(['T-2', false, ['seuilTest' => 4]], [$r['data']['version'], $r['data']['confidential'], $r['data']['rules']], 'parameters');
    same(1, count($r['warnings']), 'Règle = Non with values: one remark');
    contains($r['warnings'], 'Ligne 15 (asthme)', 'remark names the line and the item');

    $errorOf = fn(string $row) => implode("\n", sheetImport(SHEET_HEAD . $row . "\n")['errors']);
    foreach (['peut-être' => 'Exclusion (niv. 4)', 'VRAI?' => 'Exclusion (niv. 4)'] as $bad => $column) {
        $error = $errorOf("tabac;;;Oui;lifestyle;;;$bad;");
        check(str_contains($error, 'Ligne 10 (tabac)') && str_contains($error, "« $column » doit valoir Oui ou Non") && !str_contains($error, $bad), "flag \"$bad\" refused, value not echoed");
    }
    foreach (['0,2', 'dix', '600', '-1', '12.5'] as $bad) {
        $error = $errorOf("tabac;;;Oui;lifestyle;$bad;;;");
        check(str_contains($error, 'Ligne 10 (tabac) : « Niv. 3 : taux % » doit être un entier de 0 à 500') && !str_contains($error, $bad), "rate \"$bad\" refused, value not echoed");
    }
    same(['tabac' => ['family' => 'lifestyle', 'level3Rate' => 12]], sheetImport(SHEET_HEAD . "tabac;;;Oui;lifestyle;12,0;;;\n")['data']['items'], 'rate "12,0" = 12');
    $error = $errorOf("tabac;;;Oui;inconnue;5;;;");
    check(str_contains($error, 'Ligne 10 (tabac) : famille absente du bloc') && !str_contains($error, 'inconnue'), 'unknown family refused (value not echoed)');
    check(str_contains($errorOf("tabac;;;peut-être;lifestyle;5;;;"), '« Règle » doit valoir Oui ou Non'), 'Règle must be Oui/Non');
    check(str_contains($errorOf("tabac;;;Oui;;5;;;"), 'famille manquante'), 'missing family');
    check(str_contains($errorOf("tabac;;;Oui;lifestyle;5;;;\ntabac;;;Oui;lifestyle;6;;;"), 'Ligne 11 : affection « tabac » en double (déjà ligne 10)'), 'duplicate item');
    check(str_contains($errorOf("Tabac Fort;;;Oui;lifestyle;5;;;"), 'Ligne 10 : identifiant d\'affection invalide'), 'invalid item id');
    check(str_contains(implode("\n", sheetImport(str_replace("history;Antécédents\n", "history;Antécédents\ncoeur;Autre libellé\n", SHEET_HEAD))['errors']),
        'famille « coeur » déjà définie ligne 5 avec un autre libellé'), 'family defined twice with two labels');
    check(str_contains(implode("\n", sheetImport("Identifiant;Règle;Famille;Niv. 3 : taux %\ntabac;Oui;lifestyle;5\n")['errors']), 'Bloc « Famille | Libellé » introuvable'), 'families block required');
    check(str_contains(implode("\n", sheetImport("Famille;Libellé\ncoeur;Cœur\n")['errors']), 'Tableau des affections introuvable'), 'affections table required');
    check(str_contains(implode("\n", sheetImport(str_replace('Version;T-1', "Version;T-1\nVersion;T-2", SHEET_HEAD))['errors']), 'paramètre en double'), 'duplicate parameter');
    check(str_contains(implode("\n", sheetImport(str_replace('Version;T-1', 'Familles majorées au maximum;3,5', SHEET_HEAD))['errors']), 'entier de 0 à 20'), 'maxSurchargedFamilies integer 0-20');
    // readFile() joins the row errors; .xls (OLE) is refused with a clear message.
    $error = errorOf(fn() => SubscriptionMatrix::readFile(tempSheet("\xEF\xBB\xBF" . SHEET_HEAD . "tabac;;;Oui;lifestyle;dix;;;\n", 'csv'), 'm.csv'));
    check($error !== null && str_contains($error, 'Ligne 10 (tabac)') && !str_contains($error, 'dix'), 'readFile: row errors');
    $error = errorOf(fn() => SubscriptionMatrix::readFile(tempSheet("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 600), 'xls'), 'ancien.xls'));
    check($error !== null && str_contains($error, '.xlsx'), 'readFile: .xls refused (save as .xlsx or CSV)');
});

test('spreadsheet reader/writer: encodings, separators, foreign xlsx, refused formats', function () {
    // CSV: Windows-1252 with ',' (French Excel "CSV" in ANSI), UTF-16 with BOM and tabs, old Mac CR, quotes, NBSP.
    same([['Identifiant', 'À définir', 'Libellé'], ['coeur', 'Oui', 'Cœur']],
        Spreadsheet::parseCsv(mb_convert_encoding("Identifiant,À définir,Libellé\r\ncoeur,Oui,Cœur\r\n", 'Windows-1252', 'UTF-8')), 'Windows-1252 + ","');
    same([['a', 'é'], ['c', 'd']], Spreadsheet::parseCsv("\xFF\xFE" . mb_convert_encoding("a\té\r\nc\td\r\n", 'UTF-16LE', 'UTF-8')), 'UTF-16LE with BOM, tabs');
    same([['a', 'b'], ['c', 'd']], Spreadsheet::parseCsv("a;b\rc;d\r"), 'CR line endings');
    same([['x;y', "deux\nlignes", 'il dit "oui"'], [], [], ['z']], Spreadsheet::parseCsv("\"x;y\";\"deux\nlignes\";\"il dit \"\"oui\"\"\"\n\n;\nz\n"), 'quotes, separator and line break inside a cell, blank rows');
    same([['x', 'y']], Spreadsheet::parseCsv("\u{00A0} x \u{00A0};y;;\n"), 'cells trimmed (also NBSP), trailing empty cells dropped');
    $csv = Spreadsheet::toCsv([['=1+1', '+x', '-5', '@a', 'ok', 3, 1.5, true, null]]);
    same("\xEF\xBB\xBF'=1+1;'+x;'-5;'@a;ok;3;1,5;Oui;\r\n", $csv, 'CSV writer: formula injection guard, decimal comma, Oui/Non');
    same([['=1+1', '+x', '-5', '@a', 'ok', '3', '1,5', 'Oui']], Spreadsheet::parseCsv($csv), 'the guard is removed on import');
    same('Fichier trop long : 2 lignes maximum.', errorOf(fn() => Spreadsheet::parseCsv("a\nb\nc\n", ['maxRows' => 2])), 'row cap');
    same(Spreadsheet::MSG_TOO_MANY_CELLS, errorOf(fn() => Spreadsheet::parseCsv("a;b\nc;d\ne\n", ['maxCells' => 4])), 'cell cap (CSV)');

    // Header mapping and values.
    $columns = ['code' => ['Code', 'Code acte'], 'libelle' => ['Libellé', 'Désignation'], 'tarif' => ['Tarif', 'Prix (F CFA)']];
    same(['code' => 1, 'libelle' => 2, 'tarif' => 3], Spreadsheet::mapHeader(['N°', ' CODE ACTE ', 'designation', 'Prix (F CFA)', 'Code'], $columns), 'mapHeader: aliases, case, accents, first match wins');
    $records = Spreadsheet::records([['Catalogue des actes'], [], ['Code', 'Libellé', 'Tarif'], ['A1', 'Consultation', '5 000'], [], ['A2', 'Visite']], $columns, ['code', 'libelle']);
    same([3, [['line' => 4, 'values' => ['code' => 'A1', 'libelle' => 'Consultation', 'tarif' => '5 000']], ['line' => 6, 'values' => ['code' => 'A2', 'libelle' => 'Visite', 'tarif' => '']]]],
        [$records['headerLine'], $records['records']], 'records: header found under a title, spreadsheet line numbers, blank rows skipped');
    contains([(string)errorOf(fn() => Spreadsheet::records([['Nom', 'Prix']], $columns, ['code', 'libelle']))], '« Code », « Libellé »', 'records: missing columns named');
    same([true, true, true, false, false, false, null, null], array_map([Spreadsheet::class, 'parseBool'], ['OUI', ' x ', 'Vrai', 'Faux', '', 'n', 'peut-être', '✓']), 'parseBool strict');
    same([1234.5, 1234.0, 12.0, 1234.56, 1234567.0, 0.2, null, null], [Spreadsheet::parseNumber('1 234,5'), Spreadsheet::parseNumber("1\u{202F}234"),
        Spreadsheet::parseNumber('12 %', true), Spreadsheet::parseNumber('1.234,56'), Spreadsheet::parseNumber('1,234,567'), Spreadsheet::parseNumber('0,2'),
        Spreadsheet::parseNumber('abc'), Spreadsheet::parseNumber('')], 'parseNumber');
    same(['A', 'Z', 'AA', 'ZZ', 'AAA'], array_map([Spreadsheet::class, 'columnName'], [0, 25, 26, 701, 702]), 'column names');
    same([0, 25, 26, 701, 702], array_map([Spreadsheet::class, 'columnIndex'], ['A', 'Z', 'AA', 'ZZ', 'AAA']), 'column indexes');

    // Refused formats.
    contains([(string)errorOf(fn() => Spreadsheet::read(tempSheet("<html><table><tr><td>x</td></tr></table></html>", 'xls'), 'export.xls'))], 'pas un vrai classeur', 'HTML "Excel" export refused');
    same(Spreadsheet::MSG_UNKNOWN, errorOf(fn() => Spreadsheet::read(tempSheet("\x00\x01\x02binaire", 'csv'), 'x.csv')), 'binary file refused');
    same('Fichier vide.', errorOf(fn() => Spreadsheet::read(tempSheet('', 'csv'))), 'empty file refused');
    if (!class_exists('ZipArchive')) {
        $GLOBALS['skipped'][] = 'xlsx reader tests (no ZipArchive)';
        return;
    }
    same(Spreadsheet::MSG_ODS, errorOf(fn() => Spreadsheet::read(tempSheet(zipParts(['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => '<x/>']), 'ods'))), '.ods refused');

    // A workbook as other tools write it: hidden first sheet, sheet and shared strings found through the relationships,
    // rich text + phonetic runs, cells without "r", float noise, boolean, formula (cached value), error, far column.
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $sheet = fn(string $data) => '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="' . $main . '"><sheetData>' . $data . '</sheetData></worksheet>';
    $parts = [
        '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
        '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="' . $rel . '/officeDocument" Target="/xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0"?><workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets><sheet name="Listes" sheetId="2" state="hidden" r:id="rB"/><sheet name="Données" sheetId="1" r:id="rA"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rA" Type="' . $rel . '/worksheet" Target="feuilles/donnees.xml"/><Relationship Id="rB" Type="' . $rel . '/worksheet" Target="feuilles/listes.xml"/>'
            . '<Relationship Id="rS" Type="' . $rel . '/sharedStrings" Target="../xl/textes.xml"/></Relationships>',
        'xl/textes.xml' => '<?xml version="1.0"?><sst xmlns="' . $main . '"><si><t>Code</t></si><si><r><rPr><b/></rPr><t>Li</t></r><r><t xml:space="preserve">bellé </t></r><rPh sb="0" eb="1"><t>ignoré</t></rPh></si></sst>',
        'xl/feuilles/donnees.xml' => $sheet('<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            . '<row r="3"><c t="inlineStr"><is><t>X1</t></is></c><c><v>11.999999999999998</v></c><c r="E3" t="b"><v>1</v></c>'
            . '<c r="F3" t="str"><f>A3&amp;"!"</f><v>X1!</v></c><c r="AA3" t="inlineStr"><is><r><t>riche</t></r><r><t xml:space="preserve"> texte</t></r></is></c></row>'
            . '<row><c r="A4" t="e"><v>#N/A</v></c><c r="B4"><v>0.5</v></c></row>'),
        'xl/feuilles/listes.xml' => $sheet('<row r="1"><c r="A1" t="inlineStr"><is><t>Oui</t></is></c></row>'),
    ];
    $path = tempSheet(zipParts($parts), 'xlsx');
    $rows = Spreadsheet::read($path, 'autre-outil.xlsx');
    same(['Code', 'Libellé'], $rows[0] ?? null, 'shared strings: rich-text runs joined, phonetic run ignored, trimmed');
    same([], $rows[1] ?? null, 'missing row = []');
    same(['X1', '12', '', '', '1', 'X1!'], array_slice($rows[2] ?? [], 0, 6), 'cells without r, float noise, boolean, formula cached value');
    same('riche texte', $rows[2][26] ?? null, 'column AA');
    same(['#N/A', '0.5'], $rows[3] ?? null, 'row without r follows the previous one; error cell; decimal');
    same([['Oui']], Spreadsheet::read($path, null, ['sheet' => 'listes']), 'sheet chosen by name');
    contains([(string)errorOf(fn() => Spreadsheet::read($path, null, ['maxPartBytes' => 200]))], 'trop volumineux une fois décompressé', 'zip-bomb guard (uncompressed size)');
    same(Spreadsheet::MSG_TOO_MANY_CELLS, errorOf(fn() => Spreadsheet::read($path, null, ['maxCells' => 5])), 'cell cap (xlsx)');
    same([['Oui']], Spreadsheet::read($path, null, ['maxRows' => 2, 'sheet' => 'Listes']), 'row cap: a smaller sheet is read');
    contains([(string)errorOf(fn() => Spreadsheet::read($path, null, ['maxRows' => 2]))], 'Fichier trop long', 'row cap (xlsx)');
    $parts['xl/feuilles/donnees.xml'] = '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "aaaaaaaa">]><worksheet xmlns="' . $main . '"><sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>&a;</t></is></c></row></sheetData></worksheet>';
    contains([(string)errorOf(fn() => Spreadsheet::read(tempSheet(zipParts($parts), 'xlsx')))], 'DTD', 'part with a DTD refused (entity expansion)');
    $parts['xl/feuilles/donnees.xml'] = $sheet('<row r="1"><c r="A1" t="inlineStr"><is><t>x</t></is></c></row><row r="5"><c r="A5"');
    contains([(string)errorOf(fn() => Spreadsheet::read(tempSheet(zipParts($parts), 'xlsx')))], 'XML invalide', 'truncated sheet refused');
    contains([(string)errorOf(fn() => Spreadsheet::read(tempSheet("PK\x03\x04" . str_repeat('x', 100), 'xlsx')))], 'endommagée', 'broken archive refused');

    // Writer: cell types, escaping, sheet name, frozen header, and the file reads back.
    $written = Spreadsheet::toXlsx([['Code', 'Libellé'], ['A1', '<b>&"\'' . "\x01"], ['=2+2', 15000, 2.5, true]], 'Actes/Tarifs: 2026', ['bold' => [0], 'freeze' => 1]);
    same([['Code', 'Libellé'], ['A1', '<b>&"\''], ['=2+2', '15000', '2.5', 'Oui']], Spreadsheet::read(tempSheet($written, 'xlsx')), 'xlsx writer round trip (control character dropped, text never a formula)');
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
    $r = $engineEn->assess(['members' => [member('m1', 'principal', 30, 'F', [yes('tabac'), yes('coeur', ['hypertension']), yes('sang', ['drepanocytose'])])], 'general' => []], sampleFormula(),
        ['members' => ['m1' => ['accepted' => true]]], true);
    $m = $r['estimate']['members'][0];
    contains(array_column($m['surcharges'], 'label'), 'Medical questionnaire (case 3)', 'English surcharge line');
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

test('barème of an online contract: baremeFor() (shape of a legacy baremes row)', function () {
    $cover = sampleCover();
    $row = SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite_chirurgicale');
    same('maternite_chirurgicale', $row['type_acte'] ?? null, 'sous-type line first');
    same('Accouchement chirurgical (test)', $row['libelle'] ?? null, 'label of the line');
    same(100.0, $row['taux_couverture'] ?? null, 'rate as a float (like the DECIMAL of baremes)');
    same(300000, $row['plafond_acte'] ?? null, 'ceiling of the line (int)');
    same('par_evenement', $row['periode_plafond'] ?? null, 'period of the line');
    $keys = array_keys((array)$row);
    sort($keys);
    same(['contrat', 'id', 'is_active', 'libelle', 'periode_plafond', 'plafond_acte', 'plafond_par', 'source', 'taux_couverture', 'type_acte'], $keys, 'keys of the row');
    same([null, 'beneficiaire', 1, 'contrat_en_ligne', 'ASP-2026-000042'], [field($row, 'id'), field($row, 'plafond_par'), field($row, 'is_active'), field($row, 'source'), field($row, 'contrat')],
        'id null (not a baremes row), per beneficiary, active, source, contract number');

    $row = SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite_simple');
    same('maternite', $row['type_acte'] ?? null, 'sous-type without a line → line of the parent type');
    same(60000, $row['plafond_acte'] ?? null, 'ceiling of the parent line');
    same('par_an', $row['periode_plafond'] ?? null, 'period of the parent line');
    same('consultation', SubscriptionCoverage::baremeFor($cover, 'consultation')['type_acte'] ?? null, 'type without sous-type');
    same('consultation', SubscriptionCoverage::baremeFor($cover, 'consultation', '')['type_acte'] ?? null, 'empty sous-type = none');
    same(null, SubscriptionCoverage::baremeFor($cover, 'dentaire'), 'type without a line → null (the company barème applies)');
    same(null, SubscriptionCoverage::baremeFor($cover, 'dentaire', 'maternite_multiple'), 'sous-type of another type ignored, the type has no line → null');
    // A sous-type is used only when it belongs to the type (maternite → maternite_…): never a line of another type.
    $row = SubscriptionCoverage::baremeFor($cover, 'consultation', 'maternite_chirurgicale');
    same(['consultation', 20000, 'par_an'], [field($row, 'type_acte'), field($row, 'plafond_acte'), field($row, 'periode_plafond')],
        'sous-type of another type (consultation + maternite_chirurgicale) ignored → line of the type');
    same(null, SubscriptionCoverage::baremeFor($cover, 'dentaire', 'maternite_chirurgicale'), 'sous-type of another type with a line of its own ignored → null for a type without line');
    same('consultation', SubscriptionCoverage::baremeFor($cover, 'consultation', 'consultation')['type_acte'] ?? null, 'the type itself as sous-type → line of the type');
    same('maternite', SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite')['type_acte'] ?? null, "'maternite' as sous-type of maternite → the maternite line");
    // Pré/post-natal: its own line (maternite_suivi); without one, the maternite line (PEC of an older client without sous-type).
    $suivi = ['typeActe' => 'maternite_suivi', 'label' => 'Suivi pré/post-natal (test)', 'rate' => 100, 'ceiling' => 25000, 'ceilingPeriod' => 'par_an'];
    $row = SubscriptionCoverage::baremeFor(sampleCover([...sampleCover()['schedule'], $suivi]), 'maternite', 'maternite_suivi');
    same(['maternite_suivi', 'Suivi pré/post-natal (test)', 25000, 'par_an'], [field($row, 'type_acte'), field($row, 'libelle'), field($row, 'plafond_acte'), field($row, 'periode_plafond')],
        'maternite + maternite_suivi → the suivi line');
    same('maternite', SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite_suivi')['type_acte'] ?? null, 'no suivi line → line of the parent type');
    same(null, SubscriptionCoverage::baremeFor(sampleCover([$suivi]), 'maternite'), 'maternité PEC without sous-type and no maternite line → null (coverage rate of the contract, no ceiling)');
    same(null, SubscriptionCoverage::baremeFor(sampleCover([$suivi]), 'consultation', 'maternite_suivi'), 'maternite_suivi never applies to another type');
    same(null, SubscriptionCoverage::baremeFor(sampleCover([]), 'consultation'), 'contract without schedule (approved before the barèmes) → null');
    same('par_2_ans', SubscriptionCoverage::baremeFor($cover, 'optique')['periode_plafond'] ?? null, 'optics every 2 calendar years');

    // Frais réels: no ceiling, hence no period, even if the line carries one.
    $row = SubscriptionCoverage::baremeFor($cover, 'hospitalisation');
    same([null, null, 90.0], [field($row, 'plafond_acte'), field($row, 'periode_plafond'), field($row, 'taux_couverture')], 'frais réels: plafond_acte and periode_plafond null');
    $row = SubscriptionCoverage::baremeFor(sampleCover([['typeActe' => 'hospitalisation', 'label' => 'Hospitalisation', 'rate' => 90, 'ceiling' => null, 'ceilingPeriod' => 'par_an']]), 'hospitalisation');
    same(null, field($row, 'periode_plafond'), 'no period without a ceiling');

    // Rate: the contract coverage rate when the line has none (forMember resolves it; baremeFor too, defensively).
    $row = SubscriptionCoverage::baremeFor(sampleCover([['typeActe' => 'pharmacie', 'label' => 'Pharmacie', 'rate' => null, 'ceiling' => 30000, 'ceilingPeriod' => 'par_an']]), 'pharmacie');
    same(80.0, $row['taux_couverture'] ?? null, 'line without a rate → coverage rate of the contract');
    $row = SubscriptionCoverage::baremeFor(sampleCover([['typeActe' => 'pharmacie', 'label' => 'Pharmacie', 'rate' => 0, 'ceiling' => 30000, 'ceilingPeriod' => 'par_an']]), 'pharmacie');
    same(0.0, $row['taux_couverture'] ?? null, 'a rate of 0 % is kept (not replaced by the coverage rate)');
});

test('formula validation without writing: validateFormula()', function () {
    same(['consultation', 'analyse', 'pharmacie', 'hospitalisation', 'imagerie', 'dentaire', 'chirurgie', 'optique', 'maternite', 'maternite_simple',
        'maternite_multiple', 'maternite_chirurgicale', 'maternite_suivi', 'autre'], SubscriptionCatalog::TYPE_ACTES, 'types of care (type_acte + maternité sous-types)');
    same(['par_evenement', 'par_an', 'par_2_ans'], SubscriptionCatalog::CEILING_PERIODS, 'ceiling periods (baremes.periode_plafond)');
    same(null, validationError(formulaInput()), 'valid formula with claim and display-only lines');
    $noFamily = formulaInput();
    unset($noFamily['familyLimit']);
    same(null, validationError($noFamily), 'familyLimit is optional');

    // Family limit: like annualLimit.
    foreach ([[null, null], ['', null], [0, null], ['2340000', null], [-1, 'Plafond annuel par famille invalide.'],
                 ['beaucoup', 'Plafond annuel par famille invalide.']] as [$value, $error]) {
        same($error, validationError(formulaInput(['familyLimit' => $value])), 'familyLimit ' . json_encode($value));
    }

    // Type of care.
    foreach (SubscriptionCatalog::TYPE_ACTES as $type) {
        same(null, validationError(formulaInput([], [guaranteeLine(['typeActe' => $type])])), "typeActe $type accepted");
    }
    same(null, validationError(formulaInput([], [guaranteeLine(['typeActe' => ''])])), "typeActe '' = display only");
    // Pré/post-natal care has its own line (maternite_suivi); the bare maternite line (PEC without sous-type) stays valid beside it.
    same(null, validationError(formulaInput([], [
        guaranteeLine(['code' => 'suivi', 'label' => 'Suivi pré/post-natal (test)', 'typeActe' => 'maternite_suivi', 'rate' => 100, 'ceiling' => 25000, 'ceilingPeriod' => 'par_an']),
        guaranteeLine(['code' => 'maternite', 'label' => 'Maternité (test)', 'typeActe' => 'maternite', 'rate' => 80, 'ceiling' => null, 'ceilingPeriod' => null]),
        guaranteeLine(['code' => 'accouchement', 'label' => 'Accouchement simple (test)', 'typeActe' => 'maternite_simple', 'rate' => 100, 'ceiling' => 135000, 'ceilingPeriod' => 'par_evenement']),
    ])), 'maternite_suivi line accepted beside the maternite and maternite_simple lines');
    same(null, validationError(formulaInput([], [guaranteeLine(['typeActe' => ' Maternite_Suivi '])])), 'typeActe trimmed and lower-cased (maternite_suivi)');
    $suiviTwice = validationError(formulaInput([], [guaranteeLine(['typeActe' => 'maternite_suivi']), guaranteeLine(['code' => 'suivi2', 'label' => 'Suivi (bis)', 'typeActe' => 'maternite_suivi'])]));
    check(is_string($suiviTwice) && str_contains($suiviTwice, '« maternite_suivi » est utilisé deux fois.'), 'maternite_suivi used twice → refused (got ' . json_encode($suiviTwice, JSON_UNESCAPED_UNICODE) . ')');
    same("Garantie : type d'acte inconnu.", validationError(formulaInput([], [guaranteeLine(['typeActe' => 'massage'])])), 'unknown type of care');
    $twice = validationError(formulaInput([], [guaranteeLine(), guaranteeLine(['code' => 'consultation2', 'label' => 'Autres consultations (test)'])]));
    check(is_string($twice) && str_starts_with($twice, "Garantie : le type d'acte « ") && str_ends_with($twice, ' » est utilisé deux fois.'),
        'type of care used twice → "le type d\'acte « … » est utilisé deux fois." (got ' . json_encode($twice, JSON_UNESCAPED_UNICODE) . ')');
    same(null, validationError(formulaInput([], [guaranteeLine(['typeActe' => null, 'code' => 'a', 'label' => 'A']), guaranteeLine(['typeActe' => null, 'code' => 'b', 'label' => 'B'])])),
        'several display-only lines are fine');

    // Rate: '' / null = coverage rate of the formula, else 0..100.
    foreach ([[null, null], ['', null], [0, null], [100, null], ['85', null], [101, 'Garantie : taux entre 0 et 100.'], [-1, 'Garantie : taux entre 0 et 100.'],
                 ['abc', 'Garantie : taux entre 0 et 100.']] as [$value, $error]) {
        same($error, validationError(formulaInput([], [guaranteeLine(['rate' => $value])])), 'rate ' . json_encode($value));
    }

    // Ceiling: '' / null = frais réels (the period is then ignored), else an amount >= 0 with a period.
    foreach ([[0, 'par_an', null], ['', 'par_an', null], [null, 'par_evenement', null], [null, null, null], ['135000', 'par_evenement', null],
                 [-1, 'par_an', 'Garantie : plafond invalide.'], ['abc', 'par_an', 'Garantie : plafond invalide.']] as [$ceiling, $period, $error]) {
        same($error, validationError(formulaInput([], [guaranteeLine(['ceiling' => $ceiling, 'ceilingPeriod' => $period])])), 'ceiling ' . json_encode($ceiling) . ' / ' . json_encode($period));
    }
    $periodError = 'Garantie : période du plafond requise (par événement, par an ou tous les 2 ans).';
    foreach ([null, '', 'par_mois'] as $period) {
        same($periodError, validationError(formulaInput([], [guaranteeLine(['ceiling' => 1000, 'ceilingPeriod' => $period])])), 'ceiling without a valid period ' . json_encode($period));
    }
    foreach (SubscriptionCatalog::CEILING_PERIODS as $period) {
        same(null, validationError(formulaInput([], [guaranteeLine(['ceiling' => 1000, 'ceilingPeriod' => $period])])), "period $period accepted");
    }

    // Display-only line (no type of care): rate / ceiling / period are ignored (stored NULL).
    same(null, validationError(formulaInput([], [guaranteeLine(['typeActe' => null, 'rate' => 50, 'ceiling' => 15000, 'ceilingPeriod' => null])])),
        'display-only line: a ceiling without period is ignored');
    same(null, validationError(formulaInput([], [guaranteeLine(['typeActe' => '', 'rate' => 50, 'ceiling' => 15000, 'ceilingPeriod' => ''])])),
        "display-only line (typeActe '') ignored the same way");

    // The formula, price and label checks of saveFormula() run too.
    same('Nom de la formule requis.', validationError(formulaInput(['name' => ''])), 'name required');
    same('Plafond annuel invalide.', validationError(formulaInput(['annualLimit' => -1])), 'annual limit');
    same('Taux de couverture entre 0 et 100.', validationError(formulaInput(['coverageRate' => 120])), 'coverage rate');
    $overlap = validationError(formulaInput(['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 50, 'amount' => 1], ['beneficiary' => 'principal', 'ageMin' => 40, 'ageMax' => 70, 'amount' => 2]]]));
    check(is_string($overlap) && str_contains($overlap, 'chevauchent'), 'overlapping age bands rejected without a database (got ' . json_encode($overlap, JSON_UNESCAPED_UNICODE) . ')');
    same('Tarif : montant invalide.', validationError(formulaInput(['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 70, 'amount' => -5]]])), 'price amount');
    same('Garantie : libellé requis.', validationError(formulaInput([], [guaranteeLine(['label' => ' '])])), 'guarantee label required');

    // Integer bounds: the amounts go to INT columns, so 2147483647 is the largest accepted (checked as given: a huge
    // float or numeric string must not wrap around when cast to int).
    $intMax = 2147483647;
    $bounds = [
        'ceiling' => [fn($v) => formulaInput([], [guaranteeLine(['ceiling' => $v])]), 'Garantie : plafond invalide.'],
        'annualLimit' => [fn($v) => formulaInput(['annualLimit' => $v]), 'Plafond annuel invalide.'],
        'familyLimit' => [fn($v) => formulaInput(['familyLimit' => $v]), 'Plafond annuel par famille invalide.'],
        'feesAmount' => [fn($v) => formulaInput(['feesAmount' => $v]), "Frais d'adhésion invalides."],
        'price amount' => [fn($v) => formulaInput(['prices' => [['beneficiary' => 'principal', 'ageMin' => 0, 'ageMax' => 70, 'amount' => $v]]]), 'Tarif : montant invalide.'],
    ];
    foreach ($bounds as $label => [$input, $error]) {
        same(null, validationError($input($intMax)), "$label 2147483647 (INT maximum) accepted");
        same(null, validationError($input((string)$intMax)), "$label \"2147483647\" accepted");
        foreach ([$intMax + 1, '2147483648', '99999999999', 1e30, '1e30', -1e19] as $value) {
            same($error, validationError($input($value)), "$label " . json_encode($value) . ' refused');
        }
    }
    $overflow = null;
    try {
        SubscriptionCatalog::validateImport([formulaInput(['code' => 'test_ok']), formulaInput(['code' => 'test_overflow'], [guaranteeLine(['ceiling' => $intMax + 1])])]);
    } catch (InvalidArgumentException $e) {
        $overflow = $e->getMessage();
    }
    same('Formule 2 (test_overflow) : Garantie : plafond invalide.', $overflow, 'validateImport: a ceiling over the INT maximum is refused, naming the formula');
});

test('public Product: familyLimit, guarantees without the claim keys (DESIGN §5.2)', function () {
    $f = sampleFormula() + ['tagline' => 'Test', 'description' => null, 'familyLimit' => 1340000];
    $f['guarantees'] = [
        ['code' => 'consultation', 'label' => 'Consultations (test)', 'rateLabel' => '80 %', 'limitLabel' => '20 000 F / an', 'description' => null,
            'typeActe' => 'consultation', 'rate' => null, 'ceiling' => 20000, 'ceilingPeriod' => 'par_an'],
        ['code' => 'chambre', 'label' => 'Chambre (affichage seul)', 'rateLabel' => null, 'limitLabel' => '10 000 F / jour', 'description' => 'Par jour',
            'typeActe' => null, 'rate' => null, 'ceiling' => null, 'ceilingPeriod' => null],
    ];
    $p = SubscriptionCatalog::publicProduct($f, ['Lunetterie : 6 mois']);
    same(1340000, field($p, 'familyLimit'), 'familyLimit');
    $keys = array_keys($p);
    sort($keys);
    same(['annualLimit', 'coverageRates', 'deductibleLabel', 'description', 'exclusions', 'familyLimit', 'feesAmount', 'guarantees', 'highlight', 'id', 'maxDependents',
        'name', 'premiumFrom', 'prices', 'provisional', 'tagline', 'territorialities', 'waitingPeriods'], $keys, 'Product keys: the former ones + familyLimit');
    foreach ($p['guarantees'] as $i => $g) {
        $keys = array_keys($g);
        sort($keys);
        same(['code', 'description', 'label', 'limitLabel', 'rateLabel'], $keys, "guarantee $i: display keys only");
    }
    same(['Consultations (test)', '20 000 F / an', 'Par jour'], [$p['guarantees'][0]['label'] ?? null, $p['guarantees'][0]['limitLabel'] ?? null, $p['guarantees'][1]['description'] ?? null],
        'display texts unchanged');
    check(!str_contains((string)json_encode($p), 'typeActe') && !str_contains((string)json_encode($p), 'ceilingPeriod'), 'no claim key in the public JSON');
    same(null, field(SubscriptionCatalog::publicProduct(['familyLimit' => null] + $f, []), 'familyLimit'), 'no family limit → null');
});

test('online cover from the contract snapshot: schedule, members, family limit (in-memory SQLite)', function () {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        $GLOBALS['skipped'][] = 'online cover (pdo_sqlite not available)';
        return;
    }
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec('CREATE TABLE sub_applications (id INTEGER PRIMARY KEY)');
    $db->exec('CREATE TABLE mobile_policies (id INTEGER PRIMARY KEY, adherent_id INTEGER, number TEXT, coverage_rate INTEGER, snapshot TEXT, status TEXT, start_date TEXT, end_date TEXT)');
    $db->exec('CREATE TABLE adherent_links (dependent_id INTEGER PRIMARY KEY, principal_id INTEGER, relation TEXT, policy_id INTEGER)');
    $db->exec('CREATE TABLE prises_en_charge (id INTEGER PRIMARY KEY, org_id INTEGER, numero TEXT, adherent_id INTEGER, type_acte TEXT, sous_type_acte TEXT,
        date_soins TEXT, montant_total INTEGER, part_ipm INTEGER, statut TEXT)');
    $line = fn(string $code, string $label, ?string $type, ?int $rate, ?int $ceiling, ?string $period) => ['code' => $code, 'label' => $label, 'rateLabel' => null,
        'limitLabel' => null, 'description' => null, 'typeActe' => $type, 'rate' => $rate, 'ceiling' => $ceiling, 'ceilingPeriod' => $period];
    $snapshot = ['version' => 2, 'coverageRate' => 75, 'waitingPeriods' => [], 'formula' => ['id' => 9, 'code' => 'sample', 'name' => 'Formule test', 'coverageRate' => 75,
        'annualLimit' => 500000, 'familyLimit' => 100000, 'guarantees' => [
            $line('chambre', 'Chambre (affichage seul)', null, null, null, null),
            $line('consultation', 'Consultations (test)', 'consultation', null, 20000, 'par_an'),
            $line('accouchement', 'Accouchement simple (test)', 'maternite_simple', 100, 135000, 'par_evenement'),
            $line('hospitalisation', 'Hospitalisation (test)', 'hospitalisation', 90, null, null),
        ]]];
    // Contract approved before the barèmes: guarantees without claim keys, no family limit.
    $old = ['version' => 2, 'waitingPeriods' => [], 'formula' => ['id' => 8, 'name' => 'Ancienne formule', 'coverageRate' => 70, 'annualLimit' => 300000,
        'guarantees' => [['code' => 'g1', 'label' => 'Consultations', 'rateLabel' => '70 %', 'limitLabel' => null, 'description' => null]]]];
    $insert = $db->prepare('INSERT INTO mobile_policies (id, adherent_id, number, coverage_rate, snapshot, status, start_date, end_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $insert->execute([1, 10, 'ASP-2026-000001', 75, json_encode($snapshot), 'active', '2026-11-01', '2027-10-31']);
    $insert->execute([2, 20, 'ASP-2026-000002', 70, json_encode($old), 'active', '2026-01-01', '2026-12-31']);
    $insert->execute([3, 30, 'ASP-2026-000003', 75, json_encode($snapshot), 'pending_payment', null, null]);
    $db->exec("INSERT INTO adherent_links (dependent_id, principal_id, relation, policy_id) VALUES (11, 10, 'spouse', 1), (12, 10, 'child', 1), (21, 20, 'child', 2)");

    $cover = SubscriptionCoverage::forMember($db, 12);
    same([1, 12, 10], [field($cover, 'policyId'), field($cover, 'adherentId'), field($cover, 'principalId')], 'the child is covered by contract 1');
    $ids = (array)field($cover, 'memberIds');
    sort($ids);
    same([10, 11, 12], $ids, 'memberIds: the principal and the dependants linked to the contract');
    same([500000, 100000], [field($cover, 'annualLimit'), field($cover, 'familyLimit')], 'limits per person and per family of the snapshot');
    same(keySorted([
        ['typeActe' => 'consultation', 'label' => 'Consultations (test)', 'rate' => 75, 'ceiling' => 20000, 'ceilingPeriod' => 'par_an'],
        ['typeActe' => 'maternite_simple', 'label' => 'Accouchement simple (test)', 'rate' => 100, 'ceiling' => 135000, 'ceilingPeriod' => 'par_evenement'],
        ['typeActe' => 'hospitalisation', 'label' => 'Hospitalisation (test)', 'rate' => 90, 'ceiling' => null, 'ceilingPeriod' => null],
    ]), keySorted($cover['schedule'] ?? null), 'schedule: claim lines only, rate of the contract when the line has none');
    same(75.0, SubscriptionCoverage::baremeFor($cover, 'consultation')['taux_couverture'] ?? null, 'baremeFor on the cover: coverage rate for the line without rate');
    same('maternite_simple', SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite_simple')['type_acte'] ?? null, 'baremeFor on the cover: sous-type line');
    same(null, SubscriptionCoverage::baremeFor($cover, 'maternite', 'maternite_multiple'), 'no line for the sous-type nor for maternite');
    $fromPrincipal = (array)field(SubscriptionCoverage::forMember($db, 10), 'memberIds');
    sort($fromPrincipal);
    same($ids, $fromPrincipal, 'same members from the principal');

    $oldCover = SubscriptionCoverage::forMember($db, 21);
    same([2, [], null, 300000], [field($oldCover, 'policyId'), field($oldCover, 'schedule'), field($oldCover, 'familyLimit'), field($oldCover, 'annualLimit')],
        'contract approved before the barèmes: empty schedule, no family limit');
    same(null, SubscriptionCoverage::forMember($db, 30), 'contract not active → no cover');
    same(null, SubscriptionCoverage::forMember($db, 99), 'not covered online → null');

    // Family limit: approved, billed or settled care of the family inside the contract year of the date of care
    // (contract 1: year 1 = 2026-11-01 … 2027-10-31, year 2 = 2027-11-01 … 2028-10-31). Explicit dates: never today.
    $n = 0;
    $pec = function (int $adherentId, string $statut, int $part, string $date) use ($db, &$n): void {
        $db->prepare("INSERT INTO prises_en_charge (org_id, numero, adherent_id, type_acte, date_soins, montant_total, part_ipm, statut) VALUES (1, ?, ?, 'consultation', ?, ?, ?, ?)")
            ->execute(['PEC-T-' . ++$n, $adherentId, $date, $part, $part, $statut]);
    };
    $consumed = fn(string $date = '2027-03-01', ?array $c = null) => SubscriptionCoverage::familyConsumption($db, $c ?? $cover, $date);
    $flag = fn(?array $c = null, string $date = '2027-03-01') => SubscriptionCoverage::familyLimitFlag($db, $c ?? $cover, $date);
    same([0, null], [$consumed(), $flag()], 'nothing consumed');
    $pec(11, 'approuvee', 50000, '2026-11-01');
    $pec(12, 'facturee', 29999, '2027-03-15');
    same([79999, null], [$consumed(), $flag()], 'just below 80 %: no flag');
    $pec(10, 'reglee', 1, '2027-04-01');
    same('Plafond annuel de la famille bientôt atteint : reste ' . SubSupport::money(20000) . ' sur ' . SubSupport::money(100000), $flag(), '80 % of the family limit');
    $pec(10, 'rejetee', 90000, '2027-04-01');
    $pec(11, 'en_attente', 90000, '2027-04-01');
    $pec(12, 'approuvee', 90000, '2026-10-31');
    $pec(12, 'approuvee', 90000, '2027-11-01');
    $pec(21, 'approuvee', 90000, '2027-04-01');
    $pec(99, 'approuvee', 90000, '2027-04-01');
    same(80000, $consumed(), 'rejected / pending care, care outside the contract year and other families do not count');
    $pec(11, 'approuvee', 20000, '2027-10-31');
    same('Plafond annuel de la famille atteint : ' . SubSupport::money(100000) . ' consommés sur ' . SubSupport::money(100000), $flag(), 'limit reached (end date included)');
    $pec(12, 'reglee', 5000, '2027-05-02');
    same('Plafond annuel de la famille atteint : ' . SubSupport::money(105000) . ' consommés sur ' . SubSupport::money(100000), $flag(), 'limit exceeded');
    same([105000, 105000, 105000], [$consumed('2026-11-01'), $consumed('2027-10-31'), $consumed('2026-10-15')],
        'year 1 from its first to its last day; a date before the start counts as year 1');

    // Renewal: year 2 starts from zero (only the care dated in year 2 counts), year 1 is unchanged.
    same(90000, $consumed('2027-11-01'), 'year 2: only the care of year 2 (2027-11-01)');
    same('Plafond annuel de la famille bientôt atteint : reste ' . SubSupport::money(10000) . ' sur ' . SubSupport::money(100000), $flag(null, '2028-06-01'),
        'year 2: its own flag (90 %), not the exceeded limit of year 1');
    $pec(10, 'approuvee', 10000, '2028-10-31');
    $pec(11, 'approuvee', 70000, '2028-11-01');
    same([100000, 100000], [$consumed('2027-11-01'), $consumed('2028-10-31')], 'year 2: last day included, care of year 3 left out');
    same('Plafond annuel de la famille atteint : ' . SubSupport::money(100000) . ' consommés sur ' . SubSupport::money(100000), $flag(null, '2028-10-31'), 'year 2: limit reached');
    same([70000, null], [$consumed('2029-01-15'), $flag(null, '2029-01-15')], 'year 3: 70 % consumed, no flag');
    same(105000, $consumed('2027-10-31'), 'year 1 unchanged by the care of the later years');
    same($consumed(date('Y-m-d')), SubscriptionCoverage::familyConsumption($db, $cover), 'no date → the contract year of today');
    same($consumed(date('Y-m-d')), $consumed('pas-une-date'), 'invalid date → the contract year of today');
    same([0, null], [$consumed('2027-03-01', ['startDate' => null] + $cover), $flag(['startDate' => null] + $cover)], 'contract without a start date → 0, no flag');
    same(null, $flag(['familyLimit' => null] + $cover), 'no family limit → no flag');
    same(null, $flag($oldCover), 'contract approved before the barèmes → no flag');
});

test('contract year of an online contract: contractYear() (renewals)', function () {
    $cover = sampleCover(); // start 2026-11-01
    foreach ([['2026-11-01', ['2026-11-01', '2027-10-31']], ['2027-10-31', ['2026-11-01', '2027-10-31']], ['2027-11-01', ['2027-11-01', '2028-10-31']],
                 ['2028-02-29', ['2027-11-01', '2028-10-31']], ['2030-02-15', ['2029-11-01', '2030-10-31']], ['2026-01-01', ['2026-11-01', '2027-10-31']]] as [$date, $year]) {
        same($year, SubscriptionCoverage::contractYear($cover, $date), "contract year of $date");
    }
    same(null, SubscriptionCoverage::contractYear(['startDate' => null] + $cover, '2027-01-01'), 'no start date → null');
    same(null, SubscriptionCoverage::contractYear(['startDate' => '2026-02-30'] + $cover, '2027-01-01'), 'invalid start date → null');
    same(['2026-11-01', '2027-10-31'], SubscriptionCoverage::contractYear(['startDate' => '2026-11-01 00:00:00'] + $cover, '2027-01-01'), 'start as a DATETIME');
    $today = SubscriptionCoverage::contractYear($cover);
    check(is_array($today) && $today[0] <= date('Y-m-d') && date('Y-m-d') <= $today[1], 'no date → the year containing today (got ' . json_encode($today) . ')');
    same($today, SubscriptionCoverage::contractYear($cover, '2027-02-30'), 'invalid date → the year containing today');

    // Every day of 6 years, for a 29 February start and a 1st of the month start: the year contains the day, the
    // windows follow each other without gap nor overlap, year 1 ends on the stored end date (start + 1 year - 1 day).
    foreach (['2024-02-29', '2026-11-01', '2027-01-31'] as $start) {
        $c = ['startDate' => $start] + $cover;
        $bad = [];
        $previous = null;
        for ($day = new DateTimeImmutable($start); $day < (new DateTimeImmutable($start))->modify('+6 years'); $day = $day->modify('+1 day')) {
            $d = $day->format('Y-m-d');
            $year = SubscriptionCoverage::contractYear($c, $d);
            if (!is_array($year) || $year[0] > $d || $d > $year[1]) $bad[] = $d;
            if ($previous !== null && $year !== $previous && $year[0] !== (new DateTimeImmutable($previous[1]))->modify('+1 day')->format('Y-m-d')) $bad[] = "gap $d";
            $previous = $year;
        }
        same([], array_slice($bad, 0, 5), "start $start: every day in its year, contiguous windows");
        same([$start, (new DateTimeImmutable($start))->modify('+1 year -1 day')->format('Y-m-d')], SubscriptionCoverage::contractYear($c, $start), "start $start: year 1 = start … stored end date");
    }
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
foreach ($GLOBALS['skipped'] as $skipped) echo "SKIP $skipped\n";
printf("%d assertion(s) passed, %d failed\n", $GLOBALS['passed'], count($failed));
exit($failed ? 1 : 0);
