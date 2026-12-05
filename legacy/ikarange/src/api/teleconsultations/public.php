<?php

/**
 * Public API of the member's teleconsultation link (no login: the join token in the address is the credential),
 * called from src/router.php for /api/visio/{token}/{signal|etat}:
 *   GET  /api/visio/{token}/etat    → {etat: {statut, statut_affiche, statut_label, phase, date_rdv, ouverture, fermeture,
 *                                      message}, prestataire_nom}   (no medical data)
 *   GET  /api/visio/{token}/signal  ?init=1 | ?after=N → the provider's messages (Teleconsultations::handleSignal())
 *   POST /api/visio/{token}/signal  {kind, payload} → a member message (same rules as the member portal: window, kinds,
 *                                   size, rate)
 * There is no session to protect, so no CSRF token: a request from another site is refused by its Origin header.
 */

require_once basePath('src/core/Teleconsultations.php');

function teleconsultationPublicApi(string $token, string $action, string $method): never
{
    session_write_close(); // the token, not the session, identifies the caller
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('X-Robots-Tag: noindex');
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && strtolower((string)parse_url($origin, PHP_URL_HOST) . (parse_url($origin, PHP_URL_PORT) ? ':' . parse_url($origin, PHP_URL_PORT) : ''))
            !== strtolower((string)($_SERVER['HTTP_HOST'] ?? ''))) {
        jsonResponse(['error' => 'Origine non autorisée'], 403);
    }
    $t = Teleconsultations::findByToken(db(), $token);
    if (!$t) jsonResponse(['error' => 'Lien invalide'], 404);
    if ($action === 'etat') {
        if ($method !== 'GET') jsonResponse(['error' => 'Méthode non autorisée'], 405);
        jsonResponse(['etat' => Teleconsultations::etat($t), 'prestataire_nom' => $t['prestataire_nom']]);
    }
    Teleconsultations::handleSignal(db(), $t, 'adherent', $method);
}
