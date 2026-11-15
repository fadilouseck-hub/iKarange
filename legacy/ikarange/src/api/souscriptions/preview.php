<?php

/**
 * POST /api/souscriptions/{id}/preview  {decision: {members: {m1: {accepted, families: {coeur: {level, rate?}}, extraRate, exclusions}}}}
 * Live recomputation for the decision editor: nothing is saved. → {data: {assessment, estimate}}
 */

require __DIR__ . '/_guard.php';

subTry(function () {
    $input = jsonInput();
    $decision = is_array($input['decision'] ?? null) ? $input['decision'] : [];
    jsonResponse(['data' => subService()->preview(subRouteId(), $decision)]);
});
