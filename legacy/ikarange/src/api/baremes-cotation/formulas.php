<?php

/**
 * Barèmes de cotation — formulas, price tables and guarantees (DESIGN §3, §7).
 *
 * GET    /api/baremes-cotation/formulas        → {data: [formula], provisional: bool}
 * POST   /api/baremes-cotation/formulas        {formula fields, prices?, guarantees?} → {ok, id, data: formula}
 * POST   /api/baremes-cotation/formulas/{id}   same body (prices / guarantees replaced when given)
 * DELETE /api/baremes-cotation/formulas/{id}   → {ok, result: deleted | deactivated (kept when an application uses it)}
 *
 * Formula fields (SubscriptionCatalog): code, name, tagline, description, coverageRate, territorialities [{code, label}],
 * annualLimit, familyLimit, feesAmount, maxDependents, exclusions [string], deductibleLabel, highlight, provisional, isActive,
 * sortOrder, prices [{beneficiary: principal|spouse|child, ageMin, ageMax, amount}],
 * guarantees [{code?, label, rateLabel, limitLabel, description, typeActe?, rate?, ceiling?, ceilingPeriod?}]
 * (guarantee lines are passed to the catalog as sent; it validates the claim schedule keys).
 */

require __DIR__ . '/../souscriptions/_guard.php';

const SUB_FORMULA_FIELDS = ['code', 'name', 'tagline', 'description', 'coverageRate', 'territorialities', 'annualLimit', 'familyLimit', 'feesAmount',
    'maxDependents', 'exclusions', 'deductibleLabel', 'highlight', 'provisional', 'isActive', 'sortOrder', 'prices', 'guarantees'];

subTry(function () {
    $catalog = subService()->catalog();
    $id = subRouteId();
    $method = requestMethod();

    if ($method === 'GET') {
        jsonResponse(['data' => $catalog->formulas(false), 'provisional' => $catalog->hasProvisional()]);
    }
    if ($method === 'DELETE') {
        if (!$id) jsonResponse(['error' => 'Formule introuvable'], 404);
        jsonResponse(['ok' => true, 'result' => $catalog->deleteFormula($id)]);
    }
    if ($method !== 'POST') jsonResponse(['error' => 'Method not allowed'], 405);

    $input = jsonInput();
    $data = array_intersect_key($input, array_flip(SUB_FORMULA_FIELDS));
    foreach (['territorialities', 'exclusions', 'prices', 'guarantees'] as $list) {
        if (array_key_exists($list, $data) && !is_array($data[$list])) throw new InvalidArgumentException("Liste « $list » invalide.");
    }
    if (isset($data['exclusions']) && array_is_list($data['exclusions']) === false) $data['exclusions'] = array_values($data['exclusions']);
    $savedId = $catalog->saveFormula($data, $id ?: null);
    jsonResponse(['ok' => true, 'id' => $savedId, 'data' => $catalog->formula($savedId)], $id ? 200 : 201);
});
