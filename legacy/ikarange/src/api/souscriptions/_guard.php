<?php

/**
 * Shared guard of the back-office underwriting API (DESIGN §7): /api/souscriptions/* and /api/baremes-cotation/*.
 * Signed-in staff with the "souscriptions" permission, CSRF on every write, data of the current organization only.
 *
 * Provides:
 *   $user, $oid, $userId
 *   subService(): SubscriptionApplications (French)
 *   subTry(callable): runs a handler and turns business errors into JSON
 *     SubscriptionException    → {error, code, fields} with its HTTP status
 *     InvalidArgumentException → 422 {error, code: invalid_request}
 *     deadlock / lock wait timeout (two sessions on the same application) → 409 {error, code: busy}
 */

$user = requireAuth();
if (!hasPermission('souscriptions')) {
    jsonResponse(['error' => 'Accès refusé'], 403);
}
if (requestMethod() !== 'GET' && !verifyCsrf()) {
    jsonResponse(['error' => 'Token CSRF invalide'], 403);
}
$oid = orgId();
$userId = isset($user['id']) ? (int)$user['id'] : null;

require_once basePath('src/core/Subscription/autoload.php');

if (!SubscriptionSetup::installed(db())) {
    jsonResponse(['error' => 'Souscription en ligne non installée : exécutez database/install_mobile_api.php.', 'code' => 'not_installed'], 503);
}

function subService(): SubscriptionApplications
{
    static $service = null;
    return $service ??= new SubscriptionApplications(db(), orgId(), 'fr');
}

function subTry(callable $handler): never
{
    try {
        $handler();
    } catch (SubscriptionException $e) {
        jsonResponse(['error' => $e->getMessage(), 'code' => $e->errorCode, 'fields' => (object)$e->fields], $e->status);
    } catch (InvalidArgumentException $e) {
        jsonResponse(['error' => $e->getMessage(), 'code' => 'invalid_request'], 422);
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? $e->getCode()) === '40001' || in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
            jsonResponse(['error' => 'Une autre opération est en cours sur cette demande. Réessayez.', 'code' => 'busy', 'fields' => (object)[]], 409);
        }
        throw $e;
    }
    jsonResponse(['error' => 'Aucune réponse'], 500);
}

/** Id of a route parameter ({id}, {doc}…), 0 when missing. */
function subRouteId(string $key = 'id'): int
{
    return (int)($_GET[$key] ?? 0);
}
