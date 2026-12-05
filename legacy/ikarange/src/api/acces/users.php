<?php

/**
 * /api/acces/users — back-office staff accounts of the current organization (Gestion des accès › Utilisateurs).
 *   GET              list (super administrators hidden from organization staff) + what the caller may do
 *   POST             create
 *   POST /{id}       update (password changed only when a new one is given)
 *   DELETE /{id}     delete; an account that appears in the history is deactivated instead
 * Permission "acces", CSRF on writes, rules in src/core/AccessControl.php, every change journaled (access_audit).
 */

require __DIR__ . '/_guard.php';

/** Profile of the organization, or null. */
function accesFindProfile(PDO $pdo, int $oid, int $profileId): ?array
{
    if ($profileId <= 0) return null;
    $stmt = $pdo->prepare('SELECT id, name, permissions, is_active FROM access_profiles WHERE id = ? AND org_id = ?');
    $stmt->execute([$profileId, $oid]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $row['keys'] = AccessControl::profileKeys($row['permissions']);
    return $row;
}

/** Staff user of the organization (super administrators only visible to a super administrator), or null. */
function accesFindUser(PDO $pdo, int $oid, int $userId): ?array
{
    $sql = 'SELECT id, org_id, login, full_name, email, phone, role, profile_id, is_active, is_super, notes FROM users WHERE id = ? AND org_id = ?'
        . (isSuperAdmin() ? '' : ' AND is_super = 0');
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$userId, $oid]);
    return $stmt->fetch() ?: null;
}

/** Journal snapshot of an account (no password, no notes text). */
function accesUserSnapshot(array $u, ?array $profile): array
{
    return [
        'full_name' => (string)$u['full_name'],
        'login' => (string)$u['login'],
        'email' => (string)($u['email'] ?? ''),
        'phone' => (string)($u['phone'] ?? ''),
        'role' => (string)$u['role'],
        'profile' => $profile['name'] ?? '',
        'is_active' => (int)$u['is_active'],
    ];
}

function accesUserLabel(array $u): string
{
    $name = trim((string)$u['full_name']);
    return $name !== '' ? "$name ({$u['login']})" : (string)$u['login'];
}

/** Whether the caller may edit / delete this account (beyond his own basic details). */
function accesCanManageUser(array $target, ?array $targetProfile, bool $isAdmin, array $myPermissions): bool
{
    if ($isAdmin) return true;
    if ($target['role'] === 'administrateur') return false;
    return AccessControl::canManageKeys(false, $myPermissions, $targetProfile['keys'] ?? []);
}

/** Text fields of the form, validated. */
function accesUserFields(array $input, ?array $current): array
{
    $fullName = trim((string)($input['full_name'] ?? ''));
    if ($fullName === '') jsonResponse(['error' => 'Le nom complet est obligatoire'], 422);
    if (mb_strlen($fullName) > 255) jsonResponse(['error' => 'Le nom complet est trop long'], 422);
    $email = trim((string)($input['email'] ?? ''));
    if ($email !== '' && (mb_strlen($email) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL))) {
        jsonResponse(['error' => 'Adresse e-mail invalide'], 422);
    }
    $phone = trim((string)($input['phone'] ?? ''));
    if (mb_strlen($phone) > 50) jsonResponse(['error' => 'Le numéro de téléphone est trop long'], 422);
    $notes = trim((string)($input['notes'] ?? ''));
    $login = array_key_exists('login', $input) ? trim((string)$input['login']) : (string)($current['login'] ?? '');
    return ['full_name' => $fullName, 'login' => $login, 'email' => $email ?: null, 'phone' => $phone ?: null, 'notes' => $notes ?: null];
}

/** Locks the organization's active administrators and refuses a change that would leave none. */
function accesKeepOneAdmin(PDO $pdo, int $oid, int $targetId): void
{
    $lock = $pdo->prepare("SELECT id FROM users WHERE org_id = ? AND role = 'administrateur' AND is_active = 1 FOR UPDATE");
    $lock->execute([$oid]);
    $lock->fetchAll();
    if (AccessControl::otherActiveAdmins($pdo, $oid, $targetId) === 0) {
        $pdo->rollBack();
        jsonResponse(['error' => "L'organisation doit garder au moins un administrateur actif."], 422);
    }
}

function accesIsDuplicate(PDOException $e): bool
{
    return ($e->errorInfo[0] ?? (string)$e->getCode()) === '23000';
}

$me = (int)$user['id'];

// ── GET: list ──
if ($method === 'GET') {
    $stmt = $pdo->prepare('
        SELECT u.id, u.login, u.full_name, u.email, u.phone, u.role, u.profile_id, u.is_active, u.notes, u.created_at,
               p.name AS profile_name, p.permissions AS profile_permissions, p.is_active AS profile_active
        FROM users u
        LEFT JOIN access_profiles p ON p.id = u.profile_id AND p.org_id = u.org_id
        WHERE u.org_id = ?' . (isSuperAdmin() ? '' : ' AND u.is_super = 0') . '
        ORDER BY u.full_name ASC, u.login ASC
    ');
    $stmt->execute([$oid]);
    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $keys = AccessControl::profileKeys($row['profile_permissions']);
        $isSelf = (int)$row['id'] === $me;
        $canManage = accesCanManageUser($row, $row['profile_id'] !== null && $row['profile_name'] !== null ? ['keys' => $keys] : null, $isAdmin, $myPermissions);
        $rows[] = [
            'id' => (int)$row['id'],
            'login' => $row['login'],
            'full_name' => $row['full_name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'role' => $row['role'],
            'role_label' => AccessControl::roleLabels()[$row['role']] ?? $row['role'],
            'legacy_role' => !in_array($row['role'], AccessControl::ASSIGNABLE_ROLES, true),
            'profile_id' => $row['profile_name'] !== null ? (int)$row['profile_id'] : null,
            'profile_name' => $row['profile_name'],
            'profile_active' => $row['profile_active'] !== null ? (int)$row['profile_active'] : null,
            'profile_permissions' => $keys,
            'is_active' => (int)$row['is_active'],
            'notes' => $row['notes'],
            'created_at' => $row['created_at'],
            'is_self' => $isSelf,
            'can_manage' => $isSelf || $canManage,
            'can_delete' => !$isSelf && $canManage,
        ];
    }
    jsonResponse([
        'data' => $rows,
        'total' => count($rows),
        'me' => ['id' => $me, 'is_admin' => $isAdmin, 'permissions' => $myPermissions],
    ]);
}

$input = jsonInput();

// ── POST (no id): create ──
if ($method === 'POST' && !$id) {
    $fields = accesUserFields($input, null);
    if ($error = AccessControl::loginError($fields['login'])) jsonResponse(['error' => $error], 422);
    $password = (string)($input['password'] ?? '');
    if ($password === '') jsonResponse(['error' => 'Le mot de passe est obligatoire'], 422);
    if ($error = AccessControl::passwordError($password)) jsonResponse(['error' => $error], 422);
    $role = (string)($input['role'] ?? 'gestionnaire');
    if (!in_array($role, AccessControl::ASSIGNABLE_ROLES, true)) jsonResponse(['error' => 'Rôle invalide'], 422);
    if ($role === 'administrateur' && !$isAdmin) {
        jsonResponse(['error' => 'Seul un administrateur peut créer un administrateur.'], 403);
    }
    $profile = null;
    if (!empty($input['profile_id'])) {
        $profile = accesFindProfile($pdo, $oid, (int)$input['profile_id']);
        if (!$profile) jsonResponse(['error' => "Profil d'accès introuvable"], 422);
        if (!(int)$profile['is_active']) jsonResponse(['error' => "Ce profil d'accès est désactivé"], 422);
        if (!AccessControl::canManageKeys($isAdmin, $myPermissions, $profile['keys'])) {
            jsonResponse(['error' => "Vous ne pouvez attribuer qu'un profil limité à vos propres modules, sans « Gestion des accès »."], 403);
        }
    }
    if (AccessControl::loginTaken($pdo, $fields['login'])) jsonResponse(['error' => 'Cet identifiant est déjà utilisé'], 422);
    $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : 1;

    try {
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO users (org_id, full_name, login, password_hash, email, phone, role, profile_id, notes, is_active, is_super)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)')
            ->execute([$oid, $fields['full_name'], $fields['login'], password_hash($password, PASSWORD_DEFAULT), $fields['email'], $fields['phone'],
                $role, $profile ? (int)$profile['id'] : null, $fields['notes'], $isActive]);
        $newId = (int)$pdo->lastInsertId();
        $created = ['full_name' => $fields['full_name'], 'login' => $fields['login'], 'email' => $fields['email'], 'phone' => $fields['phone'],
            'role' => $role, 'is_active' => $isActive];
        $journal = AccessControl::diff([], accesUserSnapshot($created, $profile));
        $journal['password'] = ['changed' => true];
        AccessControl::audit($pdo, $oid, $user, 'user', $newId, 'create', accesUserLabel($created), $journal);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (accesIsDuplicate($e)) jsonResponse(['error' => 'Cet identifiant est déjà utilisé'], 422);
        throw $e;
    }
    jsonResponse(['ok' => true, 'id' => $newId]);
}

// ── POST /{id}: update ──
if ($method === 'POST' && $id) {
    $target = accesFindUser($pdo, $oid, $id);
    if (!$target) jsonResponse(['error' => 'Utilisateur introuvable'], 404);
    $isSelf = (int)$target['id'] === $me;
    $currentProfile = accesFindProfile($pdo, $oid, (int)$target['profile_id']);
    if (!$isSelf && !accesCanManageUser($target, $currentProfile, $isAdmin, $myPermissions)) {
        jsonResponse(['error' => $target['role'] === 'administrateur'
            ? 'Seul un administrateur peut modifier un administrateur.'
            : 'Cet utilisateur a des droits que vous ne pouvez pas gérer.'], 403);
    }

    $fields = accesUserFields($input, $target);
    if ($fields['login'] !== $target['login']) {
        if ($error = AccessControl::loginError($fields['login'])) jsonResponse(['error' => $error], 422);
        if (AccessControl::loginTaken($pdo, $fields['login'], $id)) jsonResponse(['error' => 'Cet identifiant est déjà utilisé'], 422);
    }
    $password = (string)($input['password'] ?? '');
    if ($password !== '' && ($error = AccessControl::passwordError($password))) jsonResponse(['error' => $error], 422);

    // Role
    $role = array_key_exists('role', $input) && $input['role'] !== null && $input['role'] !== '' ? (string)$input['role'] : $target['role'];
    if ($role !== $target['role']) {
        if (!in_array($role, AccessControl::ASSIGNABLE_ROLES, true)) jsonResponse(['error' => 'Rôle invalide'], 422);
        if ($isSelf) jsonResponse(['error' => 'Vous ne pouvez pas modifier votre propre rôle.'], 422);
        if (!$isAdmin && ($role === 'administrateur' || $target['role'] === 'administrateur')) {
            jsonResponse(['error' => 'Seul un administrateur peut attribuer ou retirer le rôle Administrateur.'], 403);
        }
    }

    // Profile (checked only when it changes: an unchanged, since deactivated profile does not block other edits)
    $profileId = array_key_exists('profile_id', $input) ? (int)($input['profile_id'] ?: 0) : (int)$target['profile_id'];
    $profile = $currentProfile;
    if ($profileId !== (int)$target['profile_id']) {
        if ($isSelf && !$isAdmin) jsonResponse(['error' => "Vous ne pouvez pas modifier votre propre profil d'accès."], 422);
        $profile = null;
        if ($profileId > 0) {
            $profile = accesFindProfile($pdo, $oid, $profileId);
            if (!$profile) jsonResponse(['error' => "Profil d'accès introuvable"], 422);
            if (!(int)$profile['is_active']) jsonResponse(['error' => "Ce profil d'accès est désactivé"], 422);
            if (!AccessControl::canManageKeys($isAdmin, $myPermissions, $profile['keys'])) {
                jsonResponse(['error' => "Vous ne pouvez attribuer qu'un profil limité à vos propres modules, sans « Gestion des accès »."], 403);
            }
        }
    }

    // Active flag
    $isActive = isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : (int)$target['is_active'];
    if ($isSelf && $isActive === 0 && (int)$target['is_active'] === 1) {
        jsonResponse(['error' => 'Vous ne pouvez pas désactiver votre propre compte.'], 422);
    }

    $removesAdmin = $target['role'] === 'administrateur' && (int)$target['is_active'] === 1 && ($role !== 'administrateur' || $isActive === 0);

    $after = ['full_name' => $fields['full_name'], 'login' => $fields['login'], 'email' => $fields['email'], 'phone' => $fields['phone'],
        'role' => $role, 'is_active' => $isActive];
    $journal = AccessControl::diff(accesUserSnapshot($target, $currentProfile), accesUserSnapshot($after, $profileId > 0 ? $profile : null));
    if ((string)$fields['notes'] !== (string)($target['notes'] ?? '')) $journal['notes'] = ['changed' => true];
    if ($password !== '') $journal['password'] = ['changed' => true];

    try {
        $pdo->beginTransaction();
        if ($removesAdmin) accesKeepOneAdmin($pdo, $oid, $id);
        $sql = 'UPDATE users SET full_name = ?, login = ?, email = ?, phone = ?, role = ?, profile_id = ?, notes = ?, is_active = ?';
        $params = [$fields['full_name'], $fields['login'], $fields['email'], $fields['phone'], $role, $profileId > 0 ? $profileId : null, $fields['notes'], $isActive];
        if ($password !== '') {
            $sql .= ', password_hash = ?';
            $params[] = password_hash($password, PASSWORD_DEFAULT);
        }
        $sql .= ' WHERE id = ? AND org_id = ?' . (isSuperAdmin() ? '' : ' AND is_super = 0');
        array_push($params, $id, $oid);
        $pdo->prepare($sql)->execute($params);
        if ($journal) {
            $action = $isActive !== (int)$target['is_active'] ? ($isActive ? 'reactivate' : 'deactivate') : 'update';
            AccessControl::audit($pdo, $oid, $user, 'user', $id, $action, accesUserLabel($after), $journal);
        }
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (accesIsDuplicate($e)) jsonResponse(['error' => 'Cet identifiant est déjà utilisé'], 422);
        throw $e;
    }
    jsonResponse(['ok' => true]);
}

// ── DELETE /{id} ──
if ($method === 'DELETE' && $id) {
    $target = accesFindUser($pdo, $oid, $id);
    if (!$target) jsonResponse(['error' => 'Utilisateur introuvable'], 404);
    if ((int)$target['id'] === $me) jsonResponse(['error' => 'Vous ne pouvez pas supprimer votre propre compte.'], 422);
    $profile = accesFindProfile($pdo, $oid, (int)$target['profile_id']);
    if (!accesCanManageUser($target, $profile, $isAdmin, $myPermissions)) {
        jsonResponse(['error' => $target['role'] === 'administrateur'
            ? 'Seul un administrateur peut supprimer un administrateur.'
            : 'Cet utilisateur a des droits que vous ne pouvez pas gérer.'], 403);
    }
    $references = AccessControl::userReferences($pdo, $id);

    $pdo->beginTransaction();
    if ($target['role'] === 'administrateur' && (int)$target['is_active'] === 1) accesKeepOneAdmin($pdo, $oid, $id);
    if ($references) {
        // Kept for the history (decisions, events, settings name this account): deactivated instead.
        $pdo->prepare('UPDATE users SET is_active = 0 WHERE id = ? AND org_id = ?')->execute([$id, $oid]);
        if ((int)$target['is_active'] === 1) {
            AccessControl::audit($pdo, $oid, $user, 'user', $id, 'deactivate', accesUserLabel($target),
                ['is_active' => ['from' => 1, 'to' => 0]], 'Suppression demandée : compte conservé (historique des souscriptions)');
        }
        $pdo->commit();
        jsonResponse(['ok' => true, 'deactivated' => true,
            'message' => "Utilisateur désactivé : il apparaît dans l'historique des souscriptions, son compte est conservé."]);
    }
    $pdo->prepare('DELETE FROM users WHERE id = ? AND org_id = ?' . (isSuperAdmin() ? '' : ' AND is_super = 0'))->execute([$id, $oid]);
    AccessControl::audit($pdo, $oid, $user, 'user', $id, 'delete', accesUserLabel($target),
        AccessControl::diff(accesUserSnapshot($target, $profile), array_fill_keys(array_keys(accesUserSnapshot($target, $profile)), null)));
    $pdo->commit();
    jsonResponse(['ok' => true]);
}

jsonResponse(['error' => 'Méthode non autorisée'], 405);
