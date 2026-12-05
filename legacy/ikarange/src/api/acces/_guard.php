<?php

/**
 * Shared guard of /api/acces/* (Gestion des accès): signed-in staff holding the "acces" permission (an Administrateur
 * has it), CSRF on every write, data of the current organization only. Rules: src/core/AccessControl.php.
 *
 * Provides: $user (session user), $oid, $method, $id (route id, 0 when none), $isAdmin (isOrgAdmin()),
 *           $myPermissions (['*'] for administrators), $pdo.
 */

$user = requirePermission('acces');
$method = requestMethod();
if ($method !== 'GET' && !verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}
require_once basePath('src/core/AccessControl.php');

$oid = orgId();
$id = (int)($_GET['id'] ?? 0);
$isAdmin = isOrgAdmin();
$myPermissions = userPermissions();
$pdo = db();
