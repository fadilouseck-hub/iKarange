<?php

/**
 * GET|POST /api/portail-adherent/teleconsultations/{id}/signal — signalling and chat of a teleconsultation, member side
 * (Teleconsultations::handleSignal()): only the member of the teleconsultation (member session: its organization and
 * adherent id). GET ?init=1 | ?after=N reads the provider's messages; POST {kind, payload} (CSRF token) sends one.
 */

require_once basePath('src/core/Teleconsultations.php');

$au = requireAdherent();
$method = requestMethod();
if ($method === 'POST' && !verifyCsrf()) jsonResponse(['error' => 'Token CSRF invalide'], 403);
$stmt = db()->prepare('SELECT * FROM teleconsultations WHERE id = ? AND org_id = ? AND adherent_id = ?');
$stmt->execute([(int)($_GET['id'] ?? 0), adherentOrgId(), (int)$au['id']]);
$t = $stmt->fetch();
if (!$t) jsonResponse(['error' => 'Téléconsultation introuvable'], 404);
session_write_close(); // polled every second: do not hold the session lock (other requests of the page)
Teleconsultations::handleSignal(db(), $t, 'adherent', $method);
