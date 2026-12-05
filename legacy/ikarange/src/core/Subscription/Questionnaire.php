<?php

/**
 * The public medical questionnaire of the bulletin d'adhésion (config/subscription/questionnaire.json, DESIGN §5.3)
 * and the answer rules (§5.4). Pure functions: no database.
 *
 * The JSON holds the bulletin's French wording in `label`, `title`, `detailLabel`, `help` and `text`, and the English
 * translation next to each in `labelEn`, `titleEn`, … ; localize() picks the language (labels follow
 * Accept-Language, DESIGN §5) and removes the translation keys, so the public shape stays the one of §5.3.
 */
final class SubscriptionQuestionnaire
{
    /** Keys translated with a sibling "<key>En" in questionnaire.json. */
    private const LOCALIZED_KEYS = ['label', 'title', 'detailLabel', 'help', 'text'];

    /** The committed questionnaire. */
    public static function load(?string $root = null): array
    {
        static $cache = [];
        $file = ($root ?? dirname(__DIR__, 3)) . '/config/subscription/questionnaire.json';
        if (!isset($cache[$file])) {
            $data = json_decode((string)@file_get_contents($file), true);
            if (!is_array($data)) throw new RuntimeException('config/subscription/questionnaire.json is missing or invalid.');
            $cache[$file] = $data;
        }
        return $cache[$file];
    }

    /**
     * The questionnaire in $lang: every `<key>En` translation replaces `<key>` when $lang is 'en' (French kept when a
     * translation is missing), then the translation keys are removed. Works on any part of the questionnaire.
     */
    public static function localize(array $node, string $lang): array
    {
        foreach (self::LOCALIZED_KEYS as $key) {
            if (!array_key_exists($key . 'En', $node)) continue;
            $translation = $node[$key . 'En'];
            if ($lang === 'en' && is_string($translation) && trim($translation) !== '') $node[$key] = $translation;
            unset($node[$key . 'En']);
        }
        foreach ($node as $k => $value) {
            if (is_array($value)) $node[$k] = self::localize($value, $lang);
        }
        return $node;
    }

    /** GET subscription/questionnaire: the questionnaire in $lang with `rules` taken from the organization's settings. */
    public static function publicJson(array $questionnaire, array $settings, string $lang = 'fr'): array
    {
        $questionnaire = self::localize($questionnaire, $lang);
        $age = $settings['ageRules'];
        $questionnaire['adultAge'] = self::adultAge($questionnaire, $settings);
        $questionnaire['rules'] = [
            'maxSubscriptionAge' => (int)$age['maxSubscriptionAge'],
            'maxSpouses' => (int)($settings['maxSpouses'] ?? SubscriptionApplications::MAX_SPOUSES),
            'maxRenewalAge' => (int)$age['maxRenewalAge'],
            'ageSurcharge' => ['fromAge' => (int)$age['surchargeFromAge'], 'toAge' => (int)$age['surchargeToAge'], 'rate' => (int)$age['surchargeRate']],
            'waitingPeriods' => array_map(fn($p) => ['code' => (string)$p['code'], 'label' => SubscriptionSettings::waitingPeriodLabel($p, $lang), 'months' => (int)$p['months']],
                array_values((array)$settings['waitingPeriods'])),
        ];
        return $questionnaire;
    }

    /** @return list<array> questions answered per beneficiary, each with its `section` id */
    public static function memberQuestions(array $questionnaire): array
    {
        $out = [];
        foreach ($questionnaire['sections'] ?? [] as $section) {
            foreach ($section['questions'] ?? [] as $q) $out[] = $q + ['section' => $section['id'] ?? ''];
        }
        return $out;
    }

    /** @return array<string,array> questionId → question (member questions) */
    public static function memberIndex(array $questionnaire): array
    {
        $index = [];
        foreach (self::memberQuestions($questionnaire) as $q) $index[$q['id']] = $q;
        return $index;
    }

    /** @return array<string,array> questionId → question (general questions) */
    public static function generalIndex(array $questionnaire): array
    {
        $index = [];
        foreach ($questionnaire['general'] ?? [] as $q) $index[$q['id']] = $q + ['section' => 'general'];
        return $index;
    }

    /**
     * A question applies when `sex` (if set) matches and age ≥ `minAge` (if set). Unknown sex / age: questions that
     * depend on them do not apply yet (the missing birth date / sex is reported instead).
     */
    public static function applies(array $q, ?string $gender, ?int $age): bool
    {
        if (!empty($q['sex']) && $gender !== $q['sex']) return false;
        if (isset($q['minAge']) && $q['minAge'] !== null && ($age === null || $age < (int)$q['minAge'])) return false;
        return true;
    }

    /**
     * Normalized answer {questionId, value, items?, detail?}, or null when the value is empty or not acceptable
     * for the question kind. Unknown kinds are treated as text (forward compatibility).
     */
    public static function normalizeAnswer(array $q, array $raw): ?array
    {
        $value = $raw['value'] ?? null;
        if (is_bool($value)) $value = $value ? 'true' : 'false';
        if (is_int($value) || is_float($value)) $value = (string)$value;
        if (!is_string($value)) return null;
        $value = trim($value);
        if ($value === '') return null;
        $detail = isset($raw['detail']) && is_scalar($raw['detail']) ? mb_substr(trim((string)$raw['detail']), 0, 500) : '';
        $out = ['questionId' => (string)$q['id']];

        switch ($q['kind'] ?? 'text') {
            case 'boolean':
            case 'pathologies':
                $bool = match (strtolower($value)) { 'true', '1', 'oui', 'yes' => 'true', 'false', '0', 'non', 'no' => 'false', default => null };
                if ($bool === null) return null;
                $out['value'] = $bool;
                if (($q['kind'] ?? '') === 'pathologies') {
                    $allowed = array_column($q['items'] ?? [], 'id');
                    $items = [];
                    foreach ((array)($raw['items'] ?? []) as $item) {
                        if (is_string($item) && in_array($item, $allowed, true) && !in_array($item, $items, true)) $items[] = $item;
                    }
                    $out['items'] = $bool === 'true' ? $items : [];
                }
                break;
            case 'number':
                $number = str_replace([' ', ','], ['', '.'], $value);
                if (!is_numeric($number)) return null;
                $out['value'] = (string)(0 + $number);
                break;
            case 'choice':
                if (!in_array($value, array_column($q['options'] ?? [], 'code'), true)) return null;
                $out['value'] = $value;
                break;
            case 'blood_pressure':
                $bp = self::parseBloodPressure($value);
                if ($bp === null) return null;
                $out['value'] = $bp[0] . '/' . $bp[1];
                break;
            default:
                $out['value'] = mb_substr($value, 0, 500);
        }
        if ($detail !== '') $out['detail'] = $detail;
        return $out;
    }

    /** [systolic, diastolic] in mmHg; "12/8" (cmHg) is multiplied by 10. Null when not plausible. */
    public static function parseBloodPressure(string $value): ?array
    {
        if (!preg_match('#^\s*(\d{1,3}(?:[.,]\d)?)\s*[/-]\s*(\d{1,3}(?:[.,]\d)?)\s*$#', $value, $m)) return null;
        $sys = (float)str_replace(',', '.', $m[1]);
        $dia = (float)str_replace(',', '.', $m[2]);
        if ($sys < 30 && $dia < 30) {
            $sys *= 10;
            $dia *= 10;
        }
        $sys = (int)round($sys);
        $dia = (int)round($dia);
        if ($sys < 50 || $sys > 300 || $dia < 20 || $dia > 200 || $dia >= $sys) return null;
        return [$sys, $dia];
    }

    /**
     * Normalizes a list of raw answers against a question index; unknown questions and invalid values are dropped.
     * @return list<array>
     */
    public static function normalizeAnswers(array $index, mixed $answers): array
    {
        $out = [];
        foreach (is_array($answers) ? $answers : [] as $raw) {
            if (!is_array($raw) || !isset($raw['questionId']) || !is_string($raw['questionId'])) continue;
            $q = $index[$raw['questionId']] ?? null;
            if (!$q) continue;
            $answer = self::normalizeAnswer($q, $raw);
            if ($answer !== null) $out[$q['id']] = $answer;
        }
        return array_values($out);
    }

    /**
     * The questionnaire with the documentRules setting applied: documents[].required (by kind) and the `required` of the
     * questions of kind "document" (by question id). A kind absent from the rules keeps the questionnaire's value.
     */
    public static function withDocumentRules(array $questionnaire, array $settings): array
    {
        $rules = is_array($settings['documentRules'] ?? null) ? $settings['documentRules'] : [];
        foreach ($questionnaire['documents'] ?? [] as $i => $doc) {
            $rule = $rules[$doc['kind'] ?? ''] ?? null;
            if (is_array($rule) && array_key_exists('required', $rule)) $questionnaire['documents'][$i]['required'] = (bool)$rule['required'];
        }
        foreach ($questionnaire['sections'] ?? [] as $s => $section) {
            foreach ($section['questions'] ?? [] as $k => $q) {
                if (($q['kind'] ?? '') !== 'document') continue;
                $rule = $rules[$q['id'] ?? ''] ?? null;
                if (is_array($rule) && array_key_exists('required', $rule)) $questionnaire['sections'][$s]['questions'][$k]['required'] = (bool)$rule['required'];
            }
        }
        return $questionnaire;
    }

    /** Age of majority: the adultAge setting, else questionnaire.json adultAge, else 18. */
    public static function adultAge(array $questionnaire, array $settings = []): int
    {
        return (int)($settings['adultAge'] ?? $questionnaire['adultAge'] ?? 18);
    }

    /** Documents expected for one beneficiary of this age (unknown age → treated as an adult); $adultAge: the setting. */
    public static function documentsFor(array $questionnaire, ?int $age, ?int $adultAge = null): array
    {
        $adultAge ??= self::adultAge($questionnaire);
        return array_values(array_filter($questionnaire['documents'] ?? [], function ($doc) use ($age, $adultAge) {
            return match ($doc['appliesTo'] ?? 'all') {
                'adult' => $age === null || $age >= $adultAge,
                'minor' => $age !== null && $age < $adultAge,
                default => true,
            };
        }));
    }

    /** Label of a document kind, or null when the kind is unknown. */
    public static function documentLabel(array $questionnaire, string $kind): ?string
    {
        foreach ($questionnaire['documents'] ?? [] as $doc) {
            if ($doc['kind'] === $kind) return $doc['label'];
        }
        return null;
    }

    /**
     * Answers with their labels, for staff: [{questionId, section, label, kind, value, valueLabel, items:[{id,label}], detail}].
     */
    public static function describeAnswers(array $index, array $answers): array
    {
        $out = [];
        foreach ($answers as $answer) {
            $q = $index[$answer['questionId'] ?? ''] ?? null;
            if (!$q) continue;
            $value = (string)($answer['value'] ?? '');
            $valueLabel = match ($q['kind'] ?? 'text') {
                'boolean', 'pathologies' => $value === 'true' ? 'Oui' : 'Non',
                'choice' => (array_column($q['options'] ?? [], 'label', 'code')[$value] ?? $value),
                'number' => $value . (!empty($q['unit']) ? ' ' . $q['unit'] : ''),
                default => $value,
            };
            $itemLabels = array_column($q['items'] ?? [], 'label', 'id');
            $out[] = [
                'questionId' => $q['id'], 'section' => $q['section'] ?? '', 'label' => $q['label'], 'kind' => $q['kind'] ?? 'text',
                'value' => $value, 'valueLabel' => $valueLabel,
                'items' => array_map(fn($id) => ['id' => $id, 'label' => $itemLabels[$id] ?? $id], $answer['items'] ?? []),
                'detail' => $answer['detail'] ?? null,
            ];
        }
        return $out;
    }
}
