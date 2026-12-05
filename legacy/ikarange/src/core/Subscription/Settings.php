<?php

/**
 * Online-subscription settings of an organization (sub_settings), with defaults from
 * config/subscription/defaults.php: ageRules, medicalSurchargeRate (case 3), autoApprove, maxSpouses, adultAge, waitingPeriods (label in French, optional labelEn), spAdjustment,
 * notifyEmails, paymentLinkDays, memberNumberPrefix (DESIGN §3).
 *
 *   $settings = new SubscriptionSettings($pdo, $orgId);
 *   $settings->all();                       // every setting, defaults filled in
 *   $settings->get('ageRules');
 *   $settings->set('notifyEmails', ['souscription@assureur.example'], $userId);   // validated, throws InvalidArgumentException
 */
final class SubscriptionSettings
{
    private ?array $cache = null;

    public function __construct(private PDO $pdo, private int $orgId) {}

    /** The defaults file (keys and default values). */
    public static function defaults(): array
    {
        static $defaults = null;
        return $defaults ??= require dirname(__DIR__, 3) . '/config/subscription/defaults.php';
    }

    /** Every setting: stored values over the defaults. */
    public function all(): array
    {
        if ($this->cache !== null) return $this->cache;
        $values = self::defaults();
        $stmt = $this->pdo->prepare('SELECT setting, value FROM sub_settings WHERE org_id = ?');
        $stmt->execute([$this->orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!array_key_exists($row['setting'], $values)) continue;
            $decoded = json_decode((string)$row['value'], true);
            if ($decoded !== null || $row['value'] === 'null') {
                $values[$row['setting']] = is_array($values[$row['setting']]) && is_array($decoded) && !array_is_list($values[$row['setting']])
                    ? $decoded + $values[$row['setting']]
                    : $decoded;
            }
        }
        return $this->cache = $values;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** Validates and stores one setting. @throws InvalidArgumentException */
    public function set(string $key, mixed $value, ?int $userId = null): void
    {
        $value = self::validate($key, $value);
        $this->pdo->prepare('INSERT INTO sub_settings (org_id, setting, value, updated_by) VALUES (?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)')
            ->execute([$this->orgId, $key, SubSupport::json($value), $userId]);
        $this->cache = null;
    }

    /** Inserts the missing defaults (idempotent). Returns the number of settings added. */
    public function seedDefaults(): int
    {
        $added = 0;
        $insert = $this->pdo->prepare('INSERT IGNORE INTO sub_settings (org_id, setting, value) VALUES (?, ?, ?)');
        foreach (self::defaults() as $key => $value) {
            $insert->execute([$this->orgId, $key, SubSupport::json($value)]);
            $added += $insert->rowCount();
        }
        $this->cache = null;
        return $added;
    }

    /** The normalized value, or InvalidArgumentException with a French message. */
    public static function validate(string $key, mixed $value): mixed
    {
        $int = function (mixed $v, string $label, int $min, int $max): int {
            if (!is_numeric($v) || (int)$v != $v || (int)$v < $min || (int)$v > $max) {
                throw new InvalidArgumentException("$label : nombre entier entre $min et $max attendu.");
            }
            return (int)$v;
        };
        switch ($key) {
            case 'ageRules':
                if (!is_array($value)) throw new InvalidArgumentException("Règles d'âge invalides.");
                $rules = [
                    'maxSubscriptionAge' => $int($value['maxSubscriptionAge'] ?? null, 'Âge maximal de souscription', 0, 120),
                    'maxRenewalAge' => $int($value['maxRenewalAge'] ?? null, 'Âge maximal de renouvellement', 0, 120),
                    'surchargeFromAge' => $int($value['surchargeFromAge'] ?? null, 'Majoration à partir de', 0, 120),
                    'surchargeToAge' => $int($value['surchargeToAge'] ?? null, "Majoration jusqu'à", 0, 120),
                    'surchargeRate' => $int($value['surchargeRate'] ?? null, "Taux de majoration d'âge", 0, 500),
                ];
                if ($rules['surchargeFromAge'] > $rules['surchargeToAge']) throw new InvalidArgumentException("Tranche d'âge de majoration invalide.");
                return $rules;
            case 'waitingPeriods':
                if (!is_array($value) || !array_is_list($value)) throw new InvalidArgumentException("Délais d'attente invalides.");
                $periods = [];
                foreach ($value as $period) {
                    $code = trim((string)($period['code'] ?? ''));
                    $label = trim((string)($period['label'] ?? ''));
                    $labelEn = trim((string)($period['labelEn'] ?? ''));
                    if (!preg_match('/^[a-z0-9_]{2,30}$/', $code) || $label === '') throw new InvalidArgumentException("Délai d'attente : code et libellé requis.");
                    $periods[] = ['code' => $code, 'label' => mb_substr($label, 0, 80), 'months' => $int($period['months'] ?? null, "Délai d'attente « $label »", 0, 60)]
                        + ($labelEn !== '' ? ['labelEn' => mb_substr($labelEn, 0, 80)] : []);
                }
                return $periods;
            case 'spAdjustment':
                if (!is_array($value) || !array_is_list($value) || !$value) throw new InvalidArgumentException('Tranches S/P invalides.');
                $brackets = [];
                foreach ($value as $bracket) {
                    $min = $int($bracket['min'] ?? null, 'Tranche S/P (min)', 0, 10000);
                    $max = ($bracket['max'] ?? null) === null || $bracket['max'] === '' ? null : $int($bracket['max'], 'Tranche S/P (max)', $min, 10000);
                    $rate = ($bracket['rate'] ?? null) === null || $bracket['rate'] === '' ? null : $int($bracket['rate'], 'Majoration S/P', 0, 500);
                    $label = trim((string)($bracket['label'] ?? '')) ?: ($max === null ? "≥ $min %" : "$min – $max %");
                    $brackets[] = ['min' => $min, 'max' => $max, 'rate' => $rate, 'label' => mb_substr($label, 0, 80)];
                }
                usort($brackets, fn($a, $b) => $a['min'] <=> $b['min']);
                return $brackets;
            case 'notifyEmails':
                $list = is_string($value) ? preg_split('/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY) : $value;
                if (!is_array($list)) throw new InvalidArgumentException('Adresses e-mail invalides.');
                $emails = [];
                foreach ($list as $email) {
                    $email = strtolower(trim((string)$email));
                    if ($email === '') continue;
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException("Adresse e-mail invalide : $email");
                    $emails[] = $email;
                }
                return array_values(array_unique($emails));
            case 'paymentLinkDays':
                return $int($value, 'Validité du lien de paiement (jours)', 1, 90);
            case 'medicalSurchargeRate':
                return $int($value, 'Surprime du cas 3 (questionnaire médical)', 0, 500);
            case 'autoApprove':
                return filter_var($value, FILTER_VALIDATE_BOOLEAN);
            case 'maxSpouses':
                return $int($value, 'Nombre maximal de conjoint(e)s', 1, 10);
            case 'adultAge':
                return $int($value, 'Âge de la majorité', 10, 25);
            case 'memberNumberPrefix':
                $prefix = strtoupper(trim((string)$value));
                if (!preg_match('/^[A-Z0-9]{2,6}$/', $prefix)) throw new InvalidArgumentException("Préfixe des numéros d'adhérent : 2 à 6 lettres ou chiffres.");
                return $prefix;
        }
        throw new InvalidArgumentException("Paramètre inconnu : $key");
    }

    /** "Lunetterie : 6 mois" lines ("Eyewear: 6 months" in English). */
    public function waitingPeriodLabels(string $lang = 'fr'): array
    {
        return array_map(fn($p) => self::waitingPeriodLine($p, $lang), (array)$this->get('waitingPeriods'));
    }

    /**
     * Label of a waiting period {code, label, labelEn?, months} in $lang. In English: `labelEn`, else the default
     * English label of the same code while the French label is the default one, else the French label.
     */
    public static function waitingPeriodLabel(array $period, string $lang = 'fr'): string
    {
        $label = (string)($period['label'] ?? '');
        if ($lang !== 'en') return $label;
        if (trim((string)($period['labelEn'] ?? '')) !== '') return (string)$period['labelEn'];
        foreach ((array)(self::defaults()['waitingPeriods'] ?? []) as $default) {
            if (($default['code'] ?? null) === ($period['code'] ?? null) && ($default['label'] ?? null) === $label && !empty($default['labelEn'])) return $default['labelEn'];
        }
        return $label;
    }

    /** "Lunetterie : 6 mois" / "Eyewear: 6 months". */
    public static function waitingPeriodLine(array $period, string $lang = 'fr'): string
    {
        $months = (int)($period['months'] ?? 0);
        return $lang === 'en'
            ? self::waitingPeriodLabel($period, 'en') . ': ' . $months . ' ' . ($months === 1 ? 'month' : 'months')
            : self::waitingPeriodLabel($period, 'fr') . ' : ' . $months . ' mois';
    }
}
