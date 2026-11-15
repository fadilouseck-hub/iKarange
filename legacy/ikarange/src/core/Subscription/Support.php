<?php

/**
 * Shared helpers of the online-subscription core (docs/subscription/DESIGN.md).
 * No dependency on the HTTP layer: callers (mobile API, back-office, CLI) pass a PDO, an organization id and a
 * language ('fr' default, 'en').
 */

/**
 * A business error with its HTTP status, error code and per-field messages. The mobile API turns it into
 * {error:{code,message,fields}}; the back-office into {error, code, fields}.
 */
final class SubscriptionException extends RuntimeException
{
    /** @param array<string,string> $fields */
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}

final class SubSupport
{
    public const STATUSES = ['draft', 'submitted', 'info_requested', 'approved', 'active', 'rejected', 'cancelled'];
    public const EDITABLE = ['draft', 'info_requested'];

    /** French or English text. */
    public static function t(string $lang, string $fr, string $en): string
    {
        return $lang === 'en' ? $en : $fr;
    }

    /** Whole years between a Y-m-d birth date and $at (default today), or null when the date is not valid. */
    public static function age(?string $birthDate, ?string $at = null): ?int
    {
        $birth = self::date($birthDate);
        if ($birth === null) return null;
        $ref = new DateTimeImmutable($at ?: 'today');
        if ($birth > $ref) return null;
        return (int)$birth->diff($ref)->y;
    }

    /** A strict Y-m-d date, or null. */
    public static function date(?string $value): ?DateTimeImmutable
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** $start + $months, as Y-m-d; the day is kept within the target month (31/08 + 6 months → 28/02 or 29/02). */
    public static function addMonths(string $start, int $months): string
    {
        $date = new DateTimeImmutable($start);
        $first = $date->modify('first day of this month')->modify('+' . $months . ' months');
        $day = min((int)$date->format('j'), (int)$first->format('t'));
        return $first->setDate((int)$first->format('Y'), (int)$first->format('n'), $day)->format('Y-m-d');
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    public static function decode(mixed $json): array
    {
        if (is_array($json)) return $json;
        $data = is_string($json) && $json !== '' ? json_decode($json, true) : null;
        return is_array($data) ? $data : [];
    }

    /** Base URL of the site for links in e-mails and redirects (APP_URL, else the request host). */
    public static function appUrl(): string
    {
        $url = trim((string)(getenv('APP_URL') ?: ''));
        if ($url !== '') return rtrim($url, '/');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $local = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host);
        return ($local ? 'http://' : 'https://') . $host;
    }

    /** a***@gmail.com */
    public static function maskEmail(?string $email): ?string
    {
        if (!$email || !str_contains($email, '@')) return null;
        [$local, $domain] = explode('@', $email, 2);
        return mb_substr($local, 0, 1) . '***@' . $domain;
    }

    /** +221XXXXXXXXX for Senegalese numbers (same rule as the mobile API's mPhone), the input otherwise. */
    public static function phone(?string $raw): string
    {
        $digits = preg_replace('/\D+/', '', (string)$raw);
        if (str_starts_with($digits, '00221')) $digits = substr($digits, 5);
        if (strlen($digits) === 12 && str_starts_with($digits, '221')) $digits = substr($digits, 3);
        return strlen($digits) === 9 ? '+221' . $digits : trim((string)$raw);
    }

    public static function money(int $amount): string
    {
        return number_format($amount, 0, ',', ' ') . ' FCFA';
    }

    /** dd/mm/yyyy for documents and e-mails. */
    public static function frDate(?string $day): string
    {
        $date = $day ? DateTimeImmutable::createFromFormat('!Y-m-d', substr($day, 0, 10)) : false;
        return $date ? $date->format('d/m/Y') : '';
    }

    public static function relationLabel(string $relation, string $lang = 'fr'): string
    {
        return match ($relation) {
            'principal' => self::t($lang, 'Assuré principal', 'Main policyholder'),
            'spouse' => self::t($lang, 'Conjoint(e)', 'Spouse'),
            'child' => self::t($lang, 'Enfant', 'Child'),
            default => $relation,
        };
    }

    /** {code, label} of an application status. */
    public static function status(string $code, string $lang = 'fr'): array
    {
        $labels = [
            'draft' => ['Brouillon', 'Draft'],
            'submitted' => ["En cours d'étude", 'Under review'],
            'info_requested' => ['Informations demandées', 'Information requested'],
            'approved' => ['Acceptée — en attente de paiement', 'Approved — awaiting payment'],
            'active' => ['Contrat actif', 'Contract active'],
            'rejected' => ['Refusée', 'Rejected'],
            'cancelled' => ['Annulée', 'Cancelled'],
        ];
        [$fr, $en] = $labels[$code] ?? [$code, $code];
        return ['code' => $code, 'label' => self::t($lang, $fr, $en)];
    }

    public static function memberName(array $member, string $lang = 'fr'): string
    {
        $name = trim(((string)($member['firstName'] ?? '')) . ' ' . ((string)($member['lastName'] ?? '')));
        return $name !== '' ? $name : self::relationLabel((string)($member['relation'] ?? ''), $lang);
    }

    /** First name for messages ("Questionnaire de Awa"), falling back to the relation. */
    public static function memberShortName(array $member, string $lang = 'fr'): string
    {
        $first = trim((string)($member['firstName'] ?? ''));
        return $first !== '' ? $first : self::relationLabel((string)($member['relation'] ?? ''), $lang);
    }
}
