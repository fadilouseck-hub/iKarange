<?php

/**
 * Staff settings of the platform modules, per organization (table platform_settings, 012). Each setting has a default
 * from the environment (the former .env variable) and a built-in default; a value saved by staff wins.
 *
 *   tp_depassement_tarif       amount above the act's tariff: signaler | plafonner | refuser (Nomenclature des actes)
 *   ordonnance_validite_jours  days an ordonnance stays valid, 1-730 (Ordonnances)
 *
 * No dependency on the rest of the site (PDO given): usable from the CLI and the tests. Before upgrade_platform.php
 * has created the table, reads fall back to the defaults and writes fail.
 */
final class PlatformSettings
{
    /** key => [env variable, built-in default, validator returning the clean value or null] */
    private static function definitions(): array
    {
        return [
            'tp_depassement_tarif' => ['TP_DEPASSEMENT_TARIF', 'signaler',
                fn($v) => in_array($v = strtolower(trim((string)$v)), ['signaler', 'plafonner', 'refuser'], true) ? $v : null],
            'ordonnance_validite_jours' => ['ORDONNANCE_VALIDITE_JOURS', '90',
                fn($v) => preg_match('/^\d{1,3}$/', $v = trim((string)$v)) && (int)$v >= 1 && (int)$v <= 730 ? (string)(int)$v : null],
        ];
    }

    /** The organization's value, else the environment's, else the built-in default (always a valid value). */
    public static function get(?PDO $pdo, ?int $orgId, string $key): string
    {
        [$env, $default, $valid] = self::definition($key);
        if ($pdo !== null && $orgId !== null) {
            try {
                $stmt = $pdo->prepare('SELECT value FROM platform_settings WHERE org_id = ? AND setting_key = ?');
                $stmt->execute([$orgId, $key]);
                $stored = $stmt->fetchColumn();
                if ($stored !== false && ($clean = $valid($stored)) !== null) return $clean;
            } catch (PDOException) {
                // table not there yet: defaults
            }
        }
        $fromEnv = getenv($env);
        return $fromEnv !== false && ($clean = $valid($fromEnv)) !== null ? $clean : $default;
    }

    /** Saves a value (who and when are kept). @throws InvalidArgumentException invalid value */
    public static function set(PDO $pdo, int $orgId, string $key, mixed $value, ?int $userId): string
    {
        [, , $valid] = self::definition($key);
        $clean = is_scalar($value) ? $valid((string)$value) : null;
        if ($clean === null) throw new InvalidArgumentException('Valeur invalide');
        $pdo->prepare('INSERT INTO platform_settings (org_id, setting_key, value, updated_by) VALUES (?, ?, ?, ?)
                       ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP')
            ->execute([$orgId, $key, $clean, $userId]);
        return $clean;
    }

    /** {value, updatedAt, updatedBy (name)} of a value saved by staff, or null when the default applies. */
    public static function info(PDO $pdo, int $orgId, string $key): ?array
    {
        self::definition($key);
        try {
            $stmt = $pdo->prepare('SELECT s.value, s.updated_at, u.full_name FROM platform_settings s LEFT JOIN users u ON u.id = s.updated_by
                                   WHERE s.org_id = ? AND s.setting_key = ?');
            $stmt->execute([$orgId, $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return null;
        }
        return $row ? ['value' => $row['value'], 'updatedAt' => $row['updated_at'], 'updatedBy' => $row['full_name']] : null;
    }

    private static function definition(string $key): array
    {
        $all = self::definitions();
        if (!isset($all[$key])) throw new InvalidArgumentException("Unknown platform setting $key");
        return $all[$key];
    }
}
