<?php

/**
 * Seeding and organization helpers of the online subscription. Idempotent; called by
 * database/install_mobile_api.php and lazily on first use (SubscriptionApplications constructor, public endpoints).
 *
 *  - settings defaults (config/subscription/defaults.php) → sub_settings (missing keys only);
 *  - formulas → sub_formulas when the org has none: the insurer's barème (config/subscription/formulas.local.json,
 *    confidential and git-ignored; checked first as the importer does, SubscriptionCatalog::validateImport) for the
 *    organization that runs the online subscription (resolveOrgId), else (other organizations, file absent or invalid:
 *    nothing written from it) the provisional formulas (config/subscription/formulas.provisional.json).
 *    An org that already has formulas is updated with database/import_subscription_formulas.php (or the back-office);
 *  - the confidential matrix (config/subscription/matrix.local.json, git-ignored) → sub_matrix, only for the
 *    organization that runs the online subscription (resolveOrgId) and only when it has no matrix at all yet.
 *
 * upgradeSchema() adds the columns introduced after the first release of the 011 tables (installs that already ran
 * 011; the CREATE TABLE statements of database/011_subscription_underwriting.sql have them for fresh installs).
 */
final class SubscriptionSetup
{
    public const ONLINE_COMPANY = 'Particuliers — souscription en ligne';

    /**
     * Columns added to the 011 tables after their first release: table → column → definition (same as in
     * database/011_subscription_underwriting.sql, plus the position). Added in this order, so each AFTER exists.
     */
    private const UPGRADE_COLUMNS = [
        'sub_formulas' => [
            'family_limit' => "int DEFAULT NULL COMMENT 'XOF per family (principal + dependants) per contract year, NULL = none' AFTER `annual_limit`",
        ],
        'sub_formula_guarantees' => [
            'type_acte' => "varchar(50) DEFAULT NULL COMMENT 'prises_en_charge type_acte or sous_type_acte this line applies to (claims), NULL = display only' AFTER `limit_label`",
            'rate' => "int DEFAULT NULL COMMENT 'reimbursement %, NULL = coverage rate of the formula' AFTER `type_acte`",
            'ceiling' => "int DEFAULT NULL COMMENT 'XOF, NULL = frais réels (no ceiling)' AFTER `rate`",
            'ceiling_period' => "varchar(20) DEFAULT NULL COMMENT 'par_evenement | par_an | par_2_ans, NULL when ceiling is NULL' AFTER `ceiling`",
        ],
        // Payment before the insurer's decision: refund owed after a refusal, a cancellation or a lower accepted premium.
        'sub_applications' => [
            'refund_amount' => "int DEFAULT NULL COMMENT 'XOF owed back to the applicant (manual refund)' AFTER `policy_id`",
            'refund_due_at' => "datetime DEFAULT NULL AFTER `refund_amount`",
            'refunded_at' => "datetime DEFAULT NULL AFTER `refund_due_at`",
            'refunded_by' => "int DEFAULT NULL AFTER `refunded_at`",
            'refund_reference' => "varchar(60) DEFAULT NULL AFTER `refunded_by`",
        ],
    ];

    private static array $ensured = [];

    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * The organization of the online subscription: env SUBSCRIPTION_ORG_ID (active), else the organization with
     * slug "assurplus", else the first active organization. 0 when there is none.
     */
    public static function resolveOrgId(PDO $pdo): int
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $env = (int)(getenv('SUBSCRIPTION_ORG_ID') ?: 0);
        if ($env > 0) {
            $stmt = $pdo->prepare('SELECT id FROM organizations WHERE id = ? AND is_active = 1');
            $stmt->execute([$env]);
            if ($id = (int)$stmt->fetchColumn()) return $cache = $id;
        }
        $id = (int)$pdo->query("SELECT id FROM organizations WHERE slug = 'assurplus' AND is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
        if ($id) return $cache = $id;
        return $cache = (int)$pdo->query('SELECT id FROM organizations WHERE is_active = 1 ORDER BY id LIMIT 1')->fetchColumn();
    }

    /**
     * Seeds what is missing for the organization (once per request unless $force).
     * @return array{settings:int, formulas:int, matrix:?int} what was added
     */
    public static function ensure(PDO $pdo, int $orgId, bool $force = false): array
    {
        if (!$force && isset(self::$ensured[$orgId])) return self::$ensured[$orgId];
        $root = self::root();
        $done = ['settings' => 0, 'formulas' => 0, 'matrix' => null];
        $done['settings'] = (new SubscriptionSettings($pdo, $orgId))->seedDefaults();
        $catalog = new SubscriptionCatalog($pdo, $orgId);
        $formulasFile = $root . '/config/subscription/formulas.local.json';
        if (is_file($formulasFile) && $orgId === self::resolveOrgId($pdo)) {
            $count = $pdo->prepare('SELECT COUNT(*) FROM sub_formulas WHERE org_id = ?');
            $count->execute([$orgId]);
            if ((int)$count->fetchColumn() === 0) {
                try {
                    // The importer's checks first (codes unique, price rows…): nothing is written from an invalid file.
                    SubscriptionCatalog::validateImport(SubscriptionCatalog::readFile($formulasFile));
                    $done['formulas'] = $catalog->seedFromFile($formulasFile);
                } catch (InvalidArgumentException $e) {
                    error_log('subscription formulas seeding (formulas.local.json): ' . $e->getMessage());
                }
            }
        }
        if ($done['formulas'] === 0) $done['formulas'] = $catalog->seedFromFile($root . '/config/subscription/formulas.provisional.json');
        $matrixFile = $root . '/config/subscription/matrix.local.json';
        if ($orgId === self::resolveOrgId($pdo) && is_file($matrixFile)) {
            $count = $pdo->prepare('SELECT COUNT(*) FROM sub_matrix WHERE org_id = ?');
            $count->execute([$orgId]);
            if ((int)$count->fetchColumn() === 0) {
                try {
                    $done['matrix'] = (new SubscriptionMatrix($pdo, $orgId))->importFile($matrixFile, null, 'matrix.local.json (import automatique)');
                } catch (InvalidArgumentException $e) {
                    error_log('subscription matrix import: ' . $e->getMessage());
                }
            }
        }
        return self::$ensured[$orgId] = $done;
    }

    /**
     * Adds the missing UPGRADE_COLUMNS (ALTER TABLE … ADD COLUMN after SHOW COLUMNS … LIKE: MySQL and MariaDB).
     * A table that does not exist yet is skipped (the 011 migration creates it with every column).
     * @return list<string> "table.column" added
     */
    public static function upgradeSchema(PDO $pdo): array
    {
        $added = [];
        foreach (self::UPGRADE_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                try {
                    $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE " . $pdo->quote(addcslashes($column, '%_')));
                } catch (PDOException) {
                    continue 2; // no such table
                }
                if ($stmt === false) continue 2;
                if ($stmt->fetchAll()) continue;
                $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                $added[] = "$table.$column";
            }
        }
        return $added;
    }

    /** The organization's company for online members ("Particuliers — souscription en ligne"), created on demand. */
    public static function onlineCompanyId(PDO $pdo, int $orgId): int
    {
        $stmt = $pdo->prepare('SELECT id FROM entreprises WHERE org_id = ? AND raison_sociale = ? ORDER BY id LIMIT 1');
        $stmt->execute([$orgId, self::ONLINE_COMPANY]);
        $id = (int)$stmt->fetchColumn();
        if ($id) return $id;
        $pdo->prepare("INSERT INTO entreprises (org_id, raison_sociale, secteur_activite, adresse, nombre_employes, taux_cotisation, taux_prise_en_charge, date_adhesion, statut)
                       VALUES (?, ?, 'Particuliers', 'Souscription en ligne (application mobile) — couverture définie par chaque contrat', 0, 0, 0, ?, 'actif')")
            ->execute([$orgId, self::ONLINE_COMPANY, date('Y-m-d')]);
        return (int)$pdo->lastInsertId();
    }

    /** True when the 011 tables exist (old installs answer the legacy behaviour instead of a 500). */
    public static function installed(PDO $pdo): bool
    {
        static $installed = null;
        if ($installed !== null) return $installed;
        try {
            $pdo->query('SELECT 1 FROM sub_applications LIMIT 1');
            return $installed = true;
        } catch (PDOException) {
            return $installed = false;
        }
    }
}
