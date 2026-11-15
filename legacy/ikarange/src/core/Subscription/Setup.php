<?php

/**
 * Seeding and organization helpers of the online subscription. Idempotent; called by
 * database/install_mobile_api.php and lazily on first use (SubscriptionApplications constructor, public endpoints).
 *
 *  - settings defaults (config/subscription/defaults.php) → sub_settings (missing keys only);
 *  - provisional formulas (config/subscription/formulas.provisional.json) → sub_formulas when the org has none;
 *  - the confidential matrix (config/subscription/matrix.local.json, git-ignored) → sub_matrix, only for the
 *    organization that runs the online subscription (resolveOrgId) and only when it has no matrix at all yet.
 */
final class SubscriptionSetup
{
    public const ONLINE_COMPANY = 'Particuliers — souscription en ligne';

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
        $done['formulas'] = (new SubscriptionCatalog($pdo, $orgId))->seedFromFile($root . '/config/subscription/formulas.provisional.json');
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
