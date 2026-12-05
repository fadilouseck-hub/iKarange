<?php

/**
 * GET /api/acces/journal — last changes of staff accounts and access profiles of the current organization
 * (Gestion des accès › Journal): who, when, which account or profile, which fields. Never a password or a hash.
 */

require __DIR__ . '/_guard.php';

if ($method !== 'GET') jsonResponse(['error' => 'Méthode non autorisée'], 405);

jsonResponse(['data' => AccessControl::journal($pdo, $oid), 'limit' => AccessControl::JOURNAL_LIMIT]);
