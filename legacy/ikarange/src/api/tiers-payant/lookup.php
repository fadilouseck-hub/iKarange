<?php

/**
 * GET /api/tiers-payant/lookup?adherent_id=&type_acte=&sous_type_acte=&date_soins=&montant=&acte_id=&motif=
 * Exact preview of the prise en charge the form would create (same computation as POST /api/tiers-payant/pec:
 * computePecShares(), tariff policy of the chosen act), for the provider's organization only:
 *   {taux, montant, montant_retenu, part_ipm, part_adherent, part_ipm_brute, source, bareme_libelle, plafond_annuel,
 *    consomme_annuel, disponible_annuel (null = no limit), plafond_acte, periode_plafond, disponible_acte, plafonnement,
 *    alertes: [French texts: ceilings applied, waiting period, family limit, tariff], acte: {id, code, libelle, montant}|null,
 *    tarif: {politique, depasse, message, refuse}}
 * Invalid input gives the same 4xx as the creation would (member unknown or inactive 404, type, date, act 422).
 */

require_once basePath('src/core/TiersPayant.php');

requirePrestataireActif();
$oid = prestaOrgId();

$adherentId = (int)($_GET['adherent_id'] ?? 0);
$type = trim((string)($_GET['type_acte'] ?? 'consultation'));
$sousType = trim((string)($_GET['sous_type_acte'] ?? ''));
$dateSoins = trim((string)($_GET['date_soins'] ?? '')) ?: date('Y-m-d');
$montant = max(0, (int)($_GET['montant'] ?? 0));
$acteId = (int)($_GET['acte_id'] ?? 0);
$motif = trim((string)($_GET['motif'] ?? ''));

if (!$adherentId) jsonResponse(['error' => "L'adhérent est requis"], 422);
if (!isset(TiersPayant::TYPES_ACTE[$type])) jsonResponse(['error' => "Type d'acte invalide"], 422);
$sousType = TiersPayant::normaliseSousType($type, $sousType);
if ($error = TiersPayant::dateSoinsError($dateSoins)) jsonResponse(['error' => $error], 422);

$stmt = db()->prepare("SELECT id FROM adherents WHERE id = ? AND org_id = ? AND statut = 'actif'");
$stmt->execute([$adherentId, $oid]);
if (!$stmt->fetch()) jsonResponse(['error' => 'Adhérent introuvable ou inactif'], 404);

try {
    $acte = TiersPayant::acteForPec(db(), $oid, $acteId, $type, $sousType);
} catch (InvalidArgumentException $e) {
    jsonResponse(['error' => $e->getMessage()], 422);
}
$policy = TiersPayant::tariffPolicy(db(), $oid);
$tariff = TiersPayant::tariffCheck($acte, $montant, $policy);
$retenu = $tariff['montant'];

$shares = computePecShares(db(), $adherentId, $oid, $type, $sousType, $dateSoins, $retenu,
    ['description' => trim($motif . ' ' . ($acte['libelle'] ?? ''))]);
$alertes = $shares['alertes'];
$tariffMessage = $tariff['error'] ?? ($tariff['flag'] !== null ? trim(substr($tariff['flag'], strlen(TiersPayant::FLAG_TARIF))) : null);
if ($tariffMessage !== null) array_unshift($alertes, $tariffMessage);

jsonResponse([
    'taux' => $shares['taux'],
    'montant' => $montant,
    'montant_retenu' => $retenu,
    'part_ipm' => $shares['part_ipm'],
    'part_adherent' => $shares['part_adherent'],
    'part_ipm_brute' => $shares['part_ipm_brute'],
    'source' => $shares['source'],
    'bareme_libelle' => $shares['bareme_libelle'],
    'plafond_annuel' => $shares['plafond_annuel'],
    'consomme_annuel' => $shares['consomme_annuel'],
    'disponible_annuel' => $shares['disponible_annuel'],
    'plafond_acte' => $shares['plafond_acte'],
    'periode_plafond' => $shares['periode_plafond'],
    'disponible_acte' => $shares['disponible_acte'],
    'plafonnement' => $shares['plafonnement'],
    'alertes' => $alertes,
    'acte' => $acte ? ['id' => $acte['id'], 'code' => $acte['code'], 'libelle' => $acte['libelle'], 'montant' => $acte['montant']] : null,
    'tarif' => [
        'politique' => $policy,
        'depasse' => $tariffMessage !== null,
        'message' => $tariffMessage,
        'refuse' => $tariff['error'] !== null,
    ],
]);
