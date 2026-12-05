<?php

/**
 * Columns added to existing I'KARANGE tables by the November 2026 extensions (acts nomenclature, ordonnances,
 * teleconsultations, invoice payment date). The new tables themselves are in database/012_platform_extensions.sql.
 *
 * Idempotent: SHOW COLUMNS … LIKE, then ALTER TABLE … ADD COLUMN for what is missing (MySQL and MariaDB).
 * Run by database/install_mobile_api.php and database/upgrade_platform.php. Never drops a column; the only change of an
 * existing column is adding a value to an ENUM (ENUM_VALUES: invoice status 'rejetee').
 */
final class PlatformSchema
{
    public const MIGRATION = '012_platform_extensions.sql';

    private const COLUMNS = [
        'prises_en_charge' => [
            'acte_id' => "int DEFAULT NULL COMMENT 'actes_medicaux.id chosen in the form, NULL = outside the nomenclature' AFTER `sous_type_acte`",
            'acte_code' => "varchar(30) DEFAULT NULL COMMENT 'snapshot of actes_medicaux.code' AFTER `acte_id`",
            'acte_libelle' => "varchar(255) DEFAULT NULL COMMENT 'snapshot of actes_medicaux.libelle' AFTER `acte_code`",
            'ordonnance_id' => "int DEFAULT NULL COMMENT 'ordonnances.id when created by a pharmacy dispensing' AFTER `acte_libelle`",
            'teleconsultation_id' => "int DEFAULT NULL COMMENT 'teleconsultations.id when created from a teleconsultation' AFTER `ordonnance_id`",
        ],
        'medicaments' => [
            'famille' => "varchar(60) DEFAULT NULL COMMENT 'product family of the insurer list, e.g. PPH - Pharmacie' AFTER `conditionnement`",
        ],
        'factures_prestataires' => [
            'date_paiement' => "date DEFAULT NULL COMMENT 'date the invoice was fully paid' AFTER `montant_paye`",
            'motif_rejet' => "varchar(500) DEFAULT NULL COMMENT 'reason given to the provider when statut = rejetee' AFTER `statut`",
        ],
        'factures_entreprises' => [
            'date_paiement' => "date DEFAULT NULL COMMENT 'date the invoice was fully paid' AFTER `montant_paye`",
        ],
    ];

    /** ENUM columns that must offer a value: table => [column, value, full new definition]. */
    private const ENUM_VALUES = [
        'factures_prestataires' => ['statut', 'rejetee', "ENUM('en_attente','validee','partiel','payee','rejetee') NOT NULL DEFAULT 'en_attente'"],
    ];

    /** Creates the 012 tables (CREATE TABLE IF NOT EXISTS only). @return list<string> statements run */
    public static function createTables(PDO $pdo, string $databaseDir): array
    {
        $sql = (string)file_get_contents(rtrim($databaseDir, '/') . '/' . self::MIGRATION);
        $sql = (string)preg_replace('/^--.*$/m', '', $sql);
        $run = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            if (!preg_match('/^CREATE TABLE IF NOT EXISTS\s+`?(\w+)`?/i', $statement, $m)) {
                throw new RuntimeException('Refusing non-additive statement in ' . self::MIGRATION);
            }
            $pdo->exec($statement);
            $run[] = $m[1];
        }
        return $run;
    }

    /** Adds the missing columns. A table that does not exist is skipped. @return list<string> "table.column" added */
    public static function upgradeColumns(PDO $pdo): array
    {
        $added = [];
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                try {
                    $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote(addcslashes($column, '%_')));
                } catch (PDOException) {
                    continue 2;
                }
                if ($stmt === false) continue 2;
                if ($stmt->fetchAll()) continue;
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                $added[] = "$table.$column";
            }
        }
        foreach (self::ENUM_VALUES as $table => [$column, $value, $definition]) {
            try {
                $row = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote($column))->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException) {
                continue;
            }
            if (!$row || str_contains((string)$row['Type'], "'$value'")) continue;
            $pdo->exec("ALTER TABLE `$table` MODIFY COLUMN `$column` $definition");
            $added[] = "$table.$column ('$value')";
        }
        return $added;
    }

    /** Old permission spellings stored by database/002_seed.sql → module keys of the menu (same map as legacyPermissionKeys()). */
    private const LEGACY_PERMISSION_KEYS = ['factures-prestataires' => 'factures-prest', 'factures-entreprises' => 'factures-ent'];

    /**
     * Idempotent data corrections. Today: access profiles still holding the legacy invoice keys get the menu keys
     * (order kept, duplicates removed); rows already fixed are not touched. @return list<string> what was changed
     */
    public static function dataFixes(PDO $pdo): array
    {
        $fixed = [];
        $conditions = [];
        foreach (array_keys(self::LEGACY_PERMISSION_KEYS) as $legacy) $conditions[] = 'permissions LIKE ' . $pdo->quote('%"' . $legacy . '"%');
        try {
            $rows = $pdo->query('SELECT id, permissions FROM access_profiles WHERE ' . implode(' OR ', $conditions))->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException) {
            return $fixed; // no access_profiles table
        }
        // Only rows still holding a legacy key (MySQL JSON and MariaDB LONGTEXT alike): re-running changes nothing.
        $update = $pdo->prepare('UPDATE access_profiles SET permissions = ? WHERE id = ? AND (' . implode(' OR ', $conditions) . ')');
        foreach ($rows as $row) {
            $keys = json_decode((string)$row['permissions'], true);
            if (!is_array($keys)) continue;
            $mapped = [];
            foreach ($keys as $key) {
                if (!is_string($key)) continue;
                $mapped[self::LEGACY_PERMISSION_KEYS[$key] ?? $key] = true;
            }
            $mapped = array_keys($mapped);
            if ($mapped === $keys) continue;
            $update->execute([json_encode($mapped), (int)$row['id']]);
            if ($update->rowCount() > 0) $fixed[] = 'access_profiles#' . (int)$row['id'] . ' permissions';
        }
        return $fixed;
    }
}
