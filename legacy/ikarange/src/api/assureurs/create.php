<?php

/**
 * POST /api/assureurs
 * Create a new assureur (organization) + its first administrator + the three default access profiles
 * (Administrateur, Gestionnaire, Consultation). Super-admin only.
 * The administrator's password is random and returned once (admin_password): it is never stored in clear nor shown again.
 */

$actor = requireSuperAdmin();

if (!verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}
require_once basePath('src/core/AccessControl.php');

$input = jsonInput();
$name         = trim($input['name'] ?? '');
$contactName  = trim($input['contact_name'] ?? '');
$contactEmail = trim($input['contact_email'] ?? '');
$contactPhone = trim($input['contact_phone'] ?? '');
$address      = trim($input['address'] ?? '');

if (!$name) {
    jsonResponse(['error' => 'Le nom est requis'], 422);
}

$pdo = db();

// Login of the first administrator: "<slug>-admin", suffixed when already used (logins are unique across all accounts).
$slug = trim(strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name)), '-') ?: 'assureur';
$slug = substr($slug, 0, 80);
$adminLogin = $slug . '-admin';
for ($n = 2; AccessControl::loginTaken($pdo, $adminLogin); $n++) {
    $adminLogin = $slug . '-admin-' . $n;
}
$adminPassword = AccessControl::randomPassword();

$pdo->beginTransaction();

try {
    $stmt = $pdo->prepare('INSERT INTO organizations (name, slug, contact_name, contact_email, contact_phone, address) VALUES (?, ?, ?, ?, ?, ?)');
    $stmt->execute([$name, $slug, $contactName, $contactEmail, $contactPhone, $address]);
    $orgId = (int)$pdo->lastInsertId();

    $profiles = AccessControl::seedDefaultProfiles($pdo, $orgId);
    foreach ($profiles as $profile) {
        AccessControl::audit($pdo, $orgId, $actor, 'profile', $profile['id'], 'create', $profile['name'],
            ['permissions' => ['added' => $profile['permissions'], 'removed' => []]], 'Profil par défaut du nouvel assureur');
    }

    $adminName = "Admin $name";
    $stmt = $pdo->prepare("INSERT INTO users (org_id, login, password_hash, full_name, role, is_active, is_super) VALUES (?, ?, ?, ?, 'administrateur', 1, 0)");
    $stmt->execute([$orgId, $adminLogin, password_hash($adminPassword, PASSWORD_DEFAULT), $adminName]);
    $adminId = (int)$pdo->lastInsertId();
    AccessControl::audit($pdo, $orgId, $actor, 'user', $adminId, 'create', "$adminName ($adminLogin)", [
        'full_name' => ['from' => null, 'to' => $adminName],
        'login' => ['from' => null, 'to' => $adminLogin],
        'role' => ['from' => null, 'to' => 'administrateur'],
        'is_active' => ['from' => null, 'to' => 1],
        'password' => ['changed' => true],
    ], 'Premier administrateur du nouvel assureur');

    $pdo->commit();

    jsonResponse([
        'ok' => true,
        'id' => $orgId,
        'admin_login' => $adminLogin,
        'admin_password' => $adminPassword,
        'profiles' => array_column($profiles, 'name'),
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('api/assureurs/create: ' . $e->getMessage());
    jsonResponse(['error' => "Erreur lors de la création de l'assureur"], 500);
}
