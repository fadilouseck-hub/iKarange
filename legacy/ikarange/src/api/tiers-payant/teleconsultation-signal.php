<?php

/**
 * GET|POST /api/tiers-payant/teleconsultations/{id}/signal — signalling and chat of a teleconsultation, provider side
 * (Teleconsultations::handleSignal()): only the provider of the teleconsultation (its organization and provider, an
 * agréé clinic or hospital with an active portal account). GET ?init=1 | ?after=N reads the member's messages; POST
 * {kind, payload} (CSRF token) sends one. A provider message on a planned teleconsultation starts it.
 */

require_once basePath('src/core/Teleconsultations.php');

$presta = requirePrestataireType(Teleconsultations::PROVIDER_TYPES);
$method = requestMethod();
if ($method === 'POST' && !verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
$t = Teleconsultations::find(db(), prestaOrgId(), (int)($_GET['id'] ?? 0), (int)$presta['prestataire_id']);
if (!$t) jsonResponse(['error' => 'Téléconsultation introuvable'], 404);
session_write_close(); // polled every second: do not hold the session lock (other requests of the page)
Teleconsultations::handleSignal(db(), $t, 'prestataire', $method);
