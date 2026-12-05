<?php

/**
 * Back-office access management (Gestion des accès): staff accounts, access profiles and their journal.
 *
 * Rules (enforced by api/acces/*; module keys and the menu come from accessModules() in src/bootstrap.php):
 *  - only the roles Administrateur and Gestionnaire can be given; an Administrateur sees every module;
 *  - a Gestionnaire who holds "Gestion des accès" may only manage accounts and profiles that stay within his own
 *    modules, never an Administrateur nor a profile that itself contains "Gestion des accès";
 *  - nobody changes his own role, profile or active flag, nor deletes himself; an organization keeps one active
 *    Administrateur; super administrators are invisible to organization administrators;
 *  - every create / update / deactivate / delete is written to access_audit (never a password or its hash).
 */
final class AccessControl
{
    /** Roles a staff account can be given. The others of the users.role enum are legacy: kept, shown read-only. */
    public const ASSIGNABLE_ROLES = ['administrateur', 'gestionnaire'];
    public const ROLE_LABELS = [
        'administrateur' => 'Administrateur', 'gestionnaire' => 'Gestionnaire',
        'prestataire' => 'Prestataire', 'entreprise' => 'Entreprise', 'adherent' => 'Adhérent',
    ];
    public const MIN_PASSWORD_LENGTH = 8;
    public const JOURNAL_LIMIT = 200;
    /** Module key that lets a profile manage access: only an Administrateur grants or edits it. */
    public const ACCESS_KEY = 'acces';
    /** Columns that keep the id of a staff user in history tables (no foreign key): such a user is deactivated, not deleted. */
    private const USER_REFERENCES = [
        'sub_applications' => 'decided_by',
        'sub_application_events' => 'user_id',
        'sub_adjustments' => 'created_by',
        'sub_matrix' => 'created_by',
        'sub_settings' => 'updated_by',
    ];
    /** Unambiguous characters for generated passwords (no 0/O, 1/l/I). */
    private const PASSWORD_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    /** ROLE_LABELS in the brand vocabulary (legacy role 'entreprise' = term('entreprise'): "Souscripteur" on Assur Plus). */
    public static function roleLabels(): array
    {
        return array_merge(self::ROLE_LABELS, ['entreprise' => term('entreprise')]);
    }

    /** Whether the actor's permissions (['*'] = all) include every key of $keys. */
    public static function covers(array $actorPermissions, array $keys): bool
    {
        if (in_array('*', $actorPermissions, true)) return true;
        return !array_diff($keys, $actorPermissions);
    }

    /** Decoded, normalised permission list of a stored profile (legacy keys mapped, unknown keys dropped). */
    public static function profileKeys(?string $json): array
    {
        $keys = $json ? json_decode($json, true) : [];
        return normalisePermissionKeys(is_array($keys) ? $keys : []);
    }

    /**
     * Whether a non-administrator holding "Gestion des accès" may manage (edit, assign, delete) something that grants
     * $keys: never the access key itself, and only modules he has. Administrators may manage everything.
     */
    public static function canManageKeys(bool $isAdmin, array $actorPermissions, array $keys): bool
    {
        if ($isAdmin) return true;
        return !in_array(self::ACCESS_KEY, $keys, true) && self::covers($actorPermissions, $keys);
    }

    /** Whether the login is already used by a staff account, a provider portal account or a member account. */
    public static function loginTaken(PDO $pdo, string $login, int $exceptUserId = 0): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM users WHERE login = ? AND id <> ? LIMIT 1');
        $stmt->execute([$login, $exceptUserId]);
        if ($stmt->fetchColumn()) return true;
        foreach (['utilisateurs_prestataires', 'adherents'] as $table) {
            try {
                $stmt = $pdo->prepare("SELECT 1 FROM `$table` WHERE login = ? LIMIT 1");
                $stmt->execute([$login]);
                if ($stmt->fetchColumn()) return true;
            } catch (PDOException) {
                // table or column absent on an old install: nothing to collide with
            }
        }
        return false;
    }

    /** Validation message for a new login, null when acceptable (3–100 characters, letters, digits, . _ @ -). */
    public static function loginError(string $login): ?string
    {
        if ($login === '') return "L'identifiant est obligatoire";
        if (!preg_match('/^[\p{L}\p{N}._@-]{3,100}$/u', $login)) {
            return "L'identifiant doit faire de 3 à 100 caractères, sans espace (lettres, chiffres, . _ @ -)";
        }
        return null;
    }

    public static function passwordError(string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            return 'Le mot de passe doit contenir au moins ' . self::MIN_PASSWORD_LENGTH . ' caractères';
        }
        return null;
    }

    /** Random password for a new account, shown once (16 unambiguous characters). */
    public static function randomPassword(int $length = 16): string
    {
        $alphabet = self::PASSWORD_ALPHABET;
        $max = strlen($alphabet) - 1;
        do {
            $password = '';
            for ($i = 0; $i < $length; $i++) $password .= $alphabet[random_int(0, $max)];
        } while (!preg_match('/\d/', $password) || !preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password));
        return $password;
    }

    /** History tables holding this staff user's id (the account must then be kept, deactivated). */
    public static function userReferences(PDO $pdo, int $userId): array
    {
        $found = [];
        foreach (self::USER_REFERENCES as $table => $column) {
            try {
                $stmt = $pdo->prepare("SELECT 1 FROM `$table` WHERE `$column` = ? LIMIT 1");
                $stmt->execute([$userId]);
                if ($stmt->fetchColumn()) $found[] = $table;
            } catch (PDOException) {
                // subscription module not installed
            }
        }
        return $found;
    }

    /** Active administrators of the organization other than $exceptUserId (super administrators not counted). */
    public static function otherActiveAdmins(PDO $pdo, int $orgId, int $exceptUserId): int
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE org_id = ? AND role = 'administrateur' AND is_active = 1 AND is_super = 0 AND id <> ?");
        $stmt->execute([$orgId, $exceptUserId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * The three profiles every new organization starts with (editable afterwards by its administrator).
     * @return list<array{name:string, description:string, permissions:list<string>}>
     */
    public static function defaultProfiles(): array
    {
        $all = grantablePermissionKeys();
        $operations = ['dashboard', 'entreprises', 'adherents', 'prestataires', 'pec', 'ordonnances', 'teleconsultations',
            'factures-prest', 'factures-ent', 'primes', 'statistiques', 'rapports', 'remboursements'];
        return [
            ['name' => 'Administrateur', 'description' => 'Tous les modules, y compris la gestion des accès.', 'permissions' => $all],
            ['name' => 'Gestionnaire', 'description' => 'Gestion courante : ' . term('entreprises_min') . ', adhérents, prestataires, prises en charge, factures, primes, remboursements, statistiques.',
                'permissions' => array_values(array_intersect($all, $operations))],
            ['name' => 'Consultation', 'description' => 'Lecture des indicateurs : tableau de bord, statistiques, rapports.',
                'permissions' => array_values(array_intersect($all, ['dashboard', 'statistiques', 'rapports']))],
        ];
    }

    /** Creates the default profiles of an organization. @return list<array{id:int, name:string, permissions:list<string>}> */
    public static function seedDefaultProfiles(PDO $pdo, int $orgId): array
    {
        $insert = $pdo->prepare('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, 1)');
        $created = [];
        foreach (self::defaultProfiles() as $profile) {
            $insert->execute([$orgId, $profile['name'], $profile['description'], json_encode($profile['permissions'])]);
            $created[] = ['id' => (int)$pdo->lastInsertId(), 'name' => $profile['name'], 'permissions' => $profile['permissions']];
        }
        return $created;
    }

    // ── Journal ─────────────────────────────────────────

    /** Name shown for the actor of a change (super administrators stay anonymous to organization staff). */
    public static function actorLabel(?array $actor): string
    {
        if (!$actor) return 'Système';
        if (!empty($actor['is_super'])) return 'Administrateur de la plateforme';
        $name = trim((string)($actor['full_name'] ?? ''));
        $login = (string)($actor['login'] ?? '');
        return $name !== '' ? ($login !== '' ? "$name ($login)" : $name) : ($login !== '' ? $login : 'Utilisateur #' . (int)($actor['id'] ?? 0));
    }

    /**
     * Writes one journal entry. $fields: field => ['from' => …, 'to' => …] (or ['changed' => true] for a secret, or
     * ['added' => […], 'removed' => […]] for permissions). Never pass a password or a hash.
     */
    public static function audit(PDO $pdo, int $orgId, ?array $actor, string $targetType, ?int $targetId, string $action, string $targetLabel, array $fields = [], ?string $note = null): void
    {
        $changes = ['actor' => self::actorLabel($actor), 'target' => $targetLabel, 'fields' => (object)$fields];
        if ($note !== null) $changes['note'] = $note;
        $stmt = $pdo->prepare('INSERT INTO access_audit (org_id, actor_user_id, target_type, target_id, action, changes) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([$orgId, isset($actor['id']) ? (int)$actor['id'] : null, $targetType, $targetId, $action,
            json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    }

    /** Field-by-field difference of two snapshots (only the keys of $after; equal values left out). */
    public static function diff(array $before, array $after): array
    {
        $fields = [];
        foreach ($after as $key => $value) {
            $old = $before[$key] ?? null;
            if ($key === 'permissions') {
                $added = array_values(array_diff((array)$value, (array)$old));
                $removed = array_values(array_diff((array)$old, (array)$value));
                if ($added || $removed) $fields[$key] = ['added' => $added, 'removed' => $removed];
                continue;
            }
            if ((string)$old !== (string)$value) $fields[$key] = ['from' => $old, 'to' => $value];
        }
        return $fields;
    }

    /** Last entries of the organization's journal, newest first, ready for display. */
    public static function journal(PDO $pdo, int $orgId, int $limit = self::JOURNAL_LIMIT): array
    {
        $limit = max(1, min($limit, self::JOURNAL_LIMIT));
        $stmt = $pdo->prepare("SELECT id, actor_user_id, target_type, target_id, action, changes, created_at FROM access_audit
                               WHERE org_id = ? ORDER BY created_at DESC, id DESC LIMIT $limit");
        $stmt->execute([$orgId]);
        $entries = [];
        foreach ($stmt->fetchAll() as $row) {
            $changes = json_decode((string)$row['changes'], true);
            $changes = is_array($changes) ? $changes : [];
            $entries[] = [
                'id' => (int)$row['id'],
                'created_at' => $row['created_at'],
                'actor' => (string)($changes['actor'] ?? 'Utilisateur #' . (int)$row['actor_user_id']),
                'target_type' => $row['target_type'],
                'target_id' => $row['target_id'] !== null ? (int)$row['target_id'] : null,
                'target' => (string)($changes['target'] ?? ''),
                'action' => $row['action'],
                'fields' => is_array($changes['fields'] ?? null) ? $changes['fields'] : [],
                'note' => isset($changes['note']) ? (string)$changes['note'] : null,
            ];
        }
        return $entries;
    }
}
