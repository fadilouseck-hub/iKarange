<?php

/**
 * /api/acces/profiles — access profiles of the current organization (Gestion des accès › Profils d'accès).
 *   GET              list with user count + what the caller may do
 *   POST             create          POST /{id}  update          DELETE /{id}  delete (refused while users hold it)
 * Permission "acces", CSRF on writes. Module keys limited to accessModules() (legacy spellings mapped); a
 * non-administrator only manages profiles within his own modules and without "Gestion des accès". Journaled.
 */

require __DIR__ . '/_guard.php';

function accesFindOwnProfile(PDO $pdo, int $oid, int $profileId): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, description, permissions, is_active FROM access_profiles WHERE id = ? AND org_id = ?');
    $stmt->execute([$profileId, $oid]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $row['keys'] = AccessControl::profileKeys($row['permissions']);
    return $row;
}

/** Validated form of a profile: name, description, permissions (normalised), is_active. */
function accesProfileFields(PDO $pdo, int $oid, array $input, int $exceptId, bool $isAdmin, array $myPermissions): array
{
    $name = trim((string)($input['name'] ?? ''));
    if ($name === '') jsonResponse(['error' => 'Le nom du profil est obligatoire'], 422);
    if (mb_strlen($name) > 255) jsonResponse(['error' => 'Le nom du profil est trop long'], 422);
    $stmt = $pdo->prepare('SELECT 1 FROM access_profiles WHERE org_id = ? AND name = ? AND id <> ? LIMIT 1');
    $stmt->execute([$oid, $name, $exceptId]);
    if ($stmt->fetchColumn()) jsonResponse(['error' => 'Un profil porte déjà ce nom'], 422);
    $keys = normalisePermissionKeys(isset($input['permissions']) && is_array($input['permissions']) ? $input['permissions'] : []);
    if (!$isAdmin && in_array(AccessControl::ACCESS_KEY, $keys, true)) {
        jsonResponse(['error' => 'Seul un administrateur peut accorder « Gestion des accès ».'], 403);
    }
    if (!AccessControl::canManageKeys($isAdmin, $myPermissions, $keys)) {
        jsonResponse(['error' => 'Vous ne pouvez accorder que les modules auxquels vous avez accès.'], 403);
    }
    $description = trim((string)($input['description'] ?? ''));
    return [
        'name' => $name,
        'description' => $description !== '' ? $description : null,
        'permissions' => $keys,
        'is_active' => isset($input['is_active']) ? ((int)$input['is_active'] ? 1 : 0) : 1,
    ];
}

function accesProfileSnapshot(array $p): array
{
    return ['name' => (string)$p['name'], 'description' => (string)($p['description'] ?? ''), 'permissions' => $p['permissions'], 'is_active' => (int)$p['is_active']];
}

// ── GET: list ──
if ($method === 'GET') {
    $stmt = $pdo->prepare('
        SELECT p.id, p.name, p.description, p.permissions, p.is_active, p.created_at, p.updated_at, COUNT(u.id) AS user_count
        FROM access_profiles p
        LEFT JOIN users u ON u.profile_id = p.id AND u.org_id = p.org_id' . (isSuperAdmin() ? '' : ' AND u.is_super = 0') . '
        WHERE p.org_id = ?
        GROUP BY p.id, p.name, p.description, p.permissions, p.is_active, p.created_at, p.updated_at
        ORDER BY p.name ASC
    ');
    $stmt->execute([$oid]);
    $rows = [];
    foreach ($stmt->fetchAll() as $row) {
        $keys = AccessControl::profileKeys($row['permissions']);
        $canManage = AccessControl::canManageKeys($isAdmin, $myPermissions, $keys);
        $rows[] = [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'description' => $row['description'],
            'permissions' => $keys,
            'is_active' => (int)$row['is_active'],
            'user_count' => (int)$row['user_count'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
            'can_manage' => $canManage,
            'can_assign' => $canManage && (int)$row['is_active'] === 1,
        ];
    }
    jsonResponse(['data' => $rows, 'total' => count($rows)]);
}

$input = jsonInput();

// ── POST (no id): create ──
if ($method === 'POST' && !$id) {
    $fields = accesProfileFields($pdo, $oid, $input, 0, $isAdmin, $myPermissions);
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO access_profiles (org_id, name, description, permissions, is_active) VALUES (?, ?, ?, ?, ?)')
        ->execute([$oid, $fields['name'], $fields['description'], json_encode($fields['permissions']), $fields['is_active']]);
    $newId = (int)$pdo->lastInsertId();
    AccessControl::audit($pdo, $oid, $user, 'profile', $newId, 'create', $fields['name'],
        AccessControl::diff(['permissions' => []], accesProfileSnapshot($fields)));
    $pdo->commit();
    jsonResponse(['ok' => true, 'id' => $newId]);
}

// ── POST /{id}: update ──
if ($method === 'POST' && $id) {
    $profile = accesFindOwnProfile($pdo, $oid, $id);
    if (!$profile) jsonResponse(['error' => 'Profil introuvable'], 404);
    if (!AccessControl::canManageKeys($isAdmin, $myPermissions, $profile['keys'])) {
        jsonResponse(['error' => in_array(AccessControl::ACCESS_KEY, $profile['keys'], true)
            ? 'Seul un administrateur peut modifier un profil qui donne « Gestion des accès ».'
            : 'Ce profil donne des modules auxquels vous n\'avez pas accès.'], 403);
    }
    $fields = accesProfileFields($pdo, $oid, $input, $id, $isAdmin, $myPermissions);
    $journal = AccessControl::diff(accesProfileSnapshot(['permissions' => $profile['keys']] + $profile), accesProfileSnapshot($fields));
    $pdo->beginTransaction();
    $pdo->prepare('UPDATE access_profiles SET name = ?, description = ?, permissions = ?, is_active = ? WHERE id = ? AND org_id = ?')
        ->execute([$fields['name'], $fields['description'], json_encode($fields['permissions']), $fields['is_active'], $id, $oid]);
    if ($journal) {
        $action = $fields['is_active'] !== (int)$profile['is_active'] ? ($fields['is_active'] ? 'reactivate' : 'deactivate') : 'update';
        AccessControl::audit($pdo, $oid, $user, 'profile', $id, $action, $fields['name'], $journal);
    }
    $pdo->commit();
    jsonResponse(['ok' => true]);
}

// ── DELETE /{id}: refused while users hold the profile ──
if ($method === 'DELETE' && $id) {
    $profile = accesFindOwnProfile($pdo, $oid, $id);
    if (!$profile) jsonResponse(['error' => 'Profil introuvable'], 404);
    if (!AccessControl::canManageKeys($isAdmin, $myPermissions, $profile['keys'])) {
        jsonResponse(['error' => 'Seul un administrateur peut supprimer ce profil.'], 403);
    }
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE profile_id = ? AND org_id = ?');
    $stmt->execute([$id, $oid]);
    $linkedUsers = (int)$stmt->fetchColumn();
    if ($linkedUsers > 0) {
        jsonResponse(['error' => 'Impossible de supprimer ce profil : ' . $linkedUsers . ' utilisateur(s) y sont rattaché(s)'], 422);
    }
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM access_profiles WHERE id = ? AND org_id = ?')->execute([$id, $oid]);
    AccessControl::audit($pdo, $oid, $user, 'profile', $id, 'delete', (string)$profile['name'],
        ['permissions' => ['added' => [], 'removed' => $profile['keys']]]);
    $pdo->commit();
    jsonResponse(['ok' => true]);
}

jsonResponse(['error' => 'Méthode non autorisée'], 405);
