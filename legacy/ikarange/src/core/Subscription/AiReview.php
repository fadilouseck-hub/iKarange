<?php

/**
 * Optional AI consistency note on a submitted application (DESIGN §8). OFF unless SUBSCRIPTION_AI_REVIEW=1 and
 * ANTHROPIC_API_KEY are set. It never decides and never blocks a submission: it runs after the response is sent
 * (shutdown), and any failure is only recorded in sub_applications.ai_review.
 *
 * Pseudonymized payload: per beneficiary the relation, age, sex and the structured answers (yes/no, selected
 * conditions, numbers, choices, blood pressure). No name, no contact, no document, no free text (details and text
 * answers can contain names). Same HTTPS pattern as src/api/mobile/assistant.php (no Composer on this site).
 */
final class SubscriptionAiReview
{
    private const API_URL = 'https://api.anthropic.com/v1/messages';
    private const DEFAULT_MODEL = 'claude-opus-5-5';
    private const TIMEOUT = 25;

    public static function enabled(): bool
    {
        return getenv('SUBSCRIPTION_AI_REVIEW') === '1' && self::key() !== null;
    }

    private static function key(): ?string
    {
        $key = trim((string)(getenv('ANTHROPIC_API_KEY') ?: ''));
        return $key !== '' ? $key : null;
    }

    /** Runs the review after the HTTP response is sent (no effect when disabled). */
    public static function schedule(PDO $pdo, int $orgId, int $applicationId): void
    {
        if (!self::enabled()) return;
        register_shutdown_function(function () use ($pdo, $orgId, $applicationId) {
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            try {
                self::run($pdo, $orgId, $applicationId);
            } catch (Throwable $e) {
                error_log('subscription ai review: ' . $e->getMessage());
            }
        });
    }

    /** The pseudonymized summary sent to the model. */
    public static function payload(array $application, array $questionnaire): array
    {
        $memberIndex = SubscriptionQuestionnaire::memberIndex($questionnaire);
        $generalIndex = SubscriptionQuestionnaire::generalIndex($questionnaire);
        $structured = function (array $index, array $answers): array {
            $out = [];
            foreach (SubscriptionQuestionnaire::describeAnswers($index, $answers) as $a) {
                if ($a['kind'] === 'text' || !in_array($a['kind'], ['boolean', 'pathologies', 'number', 'choice', 'blood_pressure'], true)) continue;
                $line = ['question' => $a['label'], 'answer' => $a['valueLabel']];
                if ($a['items']) $line['conditions'] = array_column($a['items'], 'label');
                $out[] = $line;
            }
            return $out;
        };
        $members = [];
        foreach ($application['data']['members'] ?? [] as $index => $m) {
            $members[] = [
                'beneficiary' => 'B' . ($index + 1),
                'relation' => $m['relation'] ?? '',
                'age' => SubSupport::age($m['birthDate'] ?? null),
                'sex' => $m['gender'] ?? null,
                'answers' => $structured($memberIndex, $m['answers'] ?? []),
            ];
        }
        return ['beneficiaries' => $members, 'generalAnswers' => $structured($generalIndex, $application['data']['general'] ?? [])];
    }

    /** Calls the model and stores {model, note, createdAt} or {error, createdAt}. Returns what was stored. */
    public static function run(PDO $pdo, int $orgId, int $applicationId): ?array
    {
        if (!self::enabled()) return null;
        $stmt = $pdo->prepare('SELECT * FROM sub_applications WHERE id = ? AND org_id = ?');
        $stmt->execute([$applicationId, $orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['data'] = SubSupport::decode($row['data']);
        $payload = self::payload($row, SubscriptionQuestionnaire::load());
        $model = getenv('ASSISTANT_MODEL') ?: self::DEFAULT_MODEL;
        $system = "Tu aides le service souscription d'un assureur santé (Sénégal) à relire le questionnaire médical d'une demande d'adhésion. "
            . "Les données sont pseudonymisées. Rédige en français une note courte (5 à 10 lignes, texte brut, sans Markdown) pour le gestionnaire : "
            . "incohérences entre réponses (par exemple âge, sexe, grossesse, mesures, antécédents), réponses à vérifier ou à faire préciser. "
            . "Tu ne décides rien : pas d'avis d'acceptation, de refus ni de tarif. Si rien n'est à signaler, dis-le en une phrase.";
        [$status, $response] = self::post([
            'Content-Type: application/json',
            'x-api-key: ' . self::key(),
            'anthropic-version: 2023-06-01',
            // If the model declines a request, the API retries it on its recommended fallback model.
            'anthropic-beta: server-side-fallback-2026-07-01',
        ], [
            'model' => $model,
            'max_tokens' => 2000,
            'output_config' => ['effort' => 'low'],
            'fallbacks' => 'default',
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => "Demande d'adhésion (JSON) :\n" . SubSupport::json($payload)]],
        ]);
        $text = '';
        if ($status === 200 && ($response['stop_reason'] ?? '') !== 'refusal') {
            foreach ($response['content'] ?? [] as $block) {
                if (($block['type'] ?? '') === 'text') $text .= $block['text'];
            }
        }
        $text = trim($text);
        $result = $text !== ''
            ? ['model' => $response['model'] ?? $model, 'note' => mb_substr($text, 0, 4000), 'createdAt' => gmdate('Y-m-d\TH:i:s\Z')]
            : ['error' => $status === 200 ? 'Aucune note produite.' : 'Service indisponible (HTTP ' . $status . ').', 'createdAt' => gmdate('Y-m-d\TH:i:s\Z')];
        $pdo->prepare('UPDATE sub_applications SET ai_review = ? WHERE id = ? AND org_id = ?')->execute([SubSupport::json($result), $applicationId, $orgId]);
        return $result;
    }

    /** POSTs JSON; returns [status, decoded body]. Status 0 = request failed. */
    private static function post(array $headers, array $body): array
    {
        $url = getenv('ASSISTANT_API_URL') ?: self::API_URL;
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => self::TIMEOUT]);
            $response = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($response === false) return [0, []];
        } else {
            $context = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $json,
                'timeout' => self::TIMEOUT, 'ignore_errors' => true]]);
            $response = @file_get_contents($url, false, $context);
            if ($response === false) return [0, []];
            // PHP 8.4+: http_get_last_response_headers() replaces the deprecated $http_response_header.
            $responseHeaders = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
            $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0] ?? '', $m) ? (int)$m[1] : 0;
        }
        $decoded = json_decode((string)$response, true);
        return [$status, is_array($decoded) ? $decoded : []];
    }
}
