<?php

/**
 * Online subscription for the insured apps (docs/subscription/DESIGN.md §1, §5, §9).
 *
 * The business rules live in src/core/Subscription/ (catalogue, questionnaire, underwriting engine, applications,
 * activation, PDFs, e-mails), shared with the back-office. This file is the mobile-API glue:
 *  - applicant account (POST auth/register), public products and questionnaire;
 *  - the application (GET/PUT subscription/application, documents, submit, cancel) — approved by staff in the
 *    back-office, which creates the contract `pending_payment` and the payment link;
 *  - contract detail / PDFs, payments (the checkout is still the server's TEST page while no payment provider is
 *    connected: no money moves), activation when a payment succeeds;
 *  - waiting periods of online contracts (claims flagged for staff).
 * Contracts created by the former test journey (snapshot without "version") keep their old display.
 *
 * Only members listed in mobile_online_subscribers get this journey; members of company plans are unaffected.
 * Tables: database/010_online_subscription.sql, database/011_subscription_underwriting.sql.
 */

require_once dirname(__DIR__, 2) . '/core/Subscription/autoload.php';

const SUB_PAYMENT_TTL = 1800;
const SUB_LEGACY_CONDITIONS_VERSION = 'CP-TEST-1';
const SUB_LEGACY_QUESTIONNAIRE_VERSION = 'HQ-TEST-1';
const SUB_APP_RETURN_URL = 'assurplus://payments/return';
const SUB_REGISTER_MAX = 10;        // account creations per IP …
const SUB_REGISTER_WINDOW = 3600;   // … per hour

// ── Who ─────────────────────────────────────────────────

/** True for members who subscribe online (individual contract) instead of belonging to a company plan. */
function subIsOnline(array $a): bool
{
    static $cache = [];
    $id = (int)$a['id'];
    if (!isset($cache[$id])) {
        try {
            $stmt = db()->prepare('SELECT 1 FROM mobile_online_subscribers WHERE adherent_id = ?');
            $stmt->execute([$id]);
            $cache[$id] = (bool)$stmt->fetchColumn();
        } catch (PDOException) {
            $cache[$id] = false; // tables not installed yet: everyone stays on the company-plan behaviour
        }
    }
    return $cache[$id];
}

function subActivePolicy(array $a): ?array
{
    $stmt = db()->prepare("SELECT * FROM mobile_policies WHERE adherent_id = ? AND status = 'active' ORDER BY id DESC LIMIT 1");
    $stmt->execute([$a['id']]);
    return $stmt->fetch() ?: null;
}

/**
 * Applicant without an active contract: subscription.create, payments.create, payments.view, profile.edit (DESIGN §5.1).
 * Once the contract is active: the member list below (DESIGN §5.7). GET subscription/application stays open to online
 * members whatever their permissions, so the apps can still show the activated application.
 */
const SUB_APPLICANT_PERMISSIONS = ['subscription.create', 'payments.create', 'payments.view', 'profile.edit'];
const SUB_MEMBER_PERMISSIONS = ['policy.view', 'card.view', 'claims.view', 'claims.create', 'family.view',
    'vault.view', 'vault.manage', 'payments.view', 'profile.edit'];

function subPermissions(array $a): array
{
    return subActivePolicy($a) ? SUB_MEMBER_PERMISSIONS : SUB_APPLICANT_PERMISSIONS;
}

function subRequireOnline(array $a): void
{
    if (!subIsOnline($a)) mNotAvailable();
}

/** True when the online-subscription tables (011) are installed. */
function subInstalled(): bool
{
    return SubscriptionSetup::installed(db());
}

/** The subscription service of an organization (default: the organization of the online subscription). */
function subService(?int $orgId = null): SubscriptionApplications
{
    static $services = [];
    $orgId ??= SubscriptionSetup::resolveOrgId(db());
    if ($orgId <= 0 || !subInstalled()) mNotAvailable();
    return $services[$orgId] ??= new SubscriptionApplications(db(), $orgId, mLang());
}

function subServiceFor(array $a): SubscriptionApplications
{
    return subService((int)$a['org_id']);
}

/** Runs a service call and turns business errors (and lock conflicts with a staff action) into the API error shape. */
function subCall(callable $fn): mixed
{
    try {
        return $fn();
    } catch (SubscriptionException $e) {
        mError($e->status, $e->errorCode, $e->getMessage(), $e->fields);
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? $e->getCode()) === '40001' || in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
            mError(409, 'busy', t('Votre demande est en cours de traitement. Réessayez dans un instant.', 'Your application is being processed. Try again in a moment.'));
        }
        throw $e;
    }
}

function subAppUpdateRequired(): never
{
    mError(410, 'app_update_required', t("Mettez à jour l'application pour souscrire", 'Update the app to subscribe'));
}

// ── Applicant account ───────────────────────────────────

/** Minimum age of the policyholder: the adultAge setting of the online-subscription organization (18 without one). */
function subPolicyholderMinAge(): int
{
    $orgId = SubscriptionSetup::resolveOrgId(db());
    if ($orgId <= 0) return 18;
    return SubscriptionQuestionnaire::adultAge(SubscriptionQuestionnaire::load(), (new SubscriptionSettings(db(), $orgId))->all());
}

/**
 * POST auth/register: creates the applicant (adherents row in the organization's online company, login = e-mail in
 * lower case, adherent_contacts, mobile_online_subscribers) and returns the new adherent id.
 * The applicant stays "suspendu" (no cover, invisible to providers) until the contract is paid and activated.
 */
function subRegister(array $in): int
{
    if (!subInstalled()) mNotAvailable();
    $ip = 'reg:' . mClientIp();
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at > (NOW() - INTERVAL ? SECOND)');
    $stmt->execute([$ip, SUB_REGISTER_WINDOW]);
    if ((int)$stmt->fetchColumn() >= SUB_REGISTER_MAX) {
        mError(429, 'too_many_attempts', t('Trop de tentatives. Réessayez plus tard.', 'Too many attempts. Try again later.'));
    }
    db()->prepare('INSERT INTO login_attempts (ip_address) VALUES (?)')->execute([substr($ip, 0, 45)]);

    $text = fn(string $key, int $max) => mb_substr(trim((string)($in[$key] ?? '')), 0, $max);
    $fields = [];
    $firstName = $text('firstName', 80);
    $lastName = $text('lastName', 80);
    if ($firstName === '') $fields['firstName'] = t('Prénom requis.', 'First name required.');
    if ($lastName === '') $fields['lastName'] = t('Nom requis.', 'Last name required.');
    $birthDate = (string)($in['birthDate'] ?? '');
    $age = SubSupport::age($birthDate);
    if ($age === null) $fields['birthDate'] = t('Date de naissance invalide (AAAA-MM-JJ).', 'Invalid birth date (YYYY-MM-DD).');
    elseif ($age < ($minAge = subPolicyholderMinAge())) {
        $fields['birthDate'] = sprintf(t('Le souscripteur doit avoir au moins %d ans.', 'The policyholder must be at least %d years old.'), $minAge);
    }
    $gender = (string)($in['gender'] ?? '');
    if (!in_array($gender, ['F', 'M'], true)) $fields['gender'] = t('Sexe invalide (F ou M).', 'Invalid sex (F or M).');
    $email = strtolower(trim((string)($in['email'] ?? '')));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) $fields['email'] = t('Adresse e-mail invalide.', 'Invalid e-mail address.');
    $phone = SubSupport::phone((string)($in['phone'] ?? ''));
    $phone = preg_replace('/[\s.-]+/', '', $phone);
    if (str_starts_with($phone, '00')) $phone = '+' . substr($phone, 2);
    if (!preg_match('/^\+\d{8,15}$/', $phone)) $fields['phone'] = t('Numéro de téléphone invalide.', 'Invalid phone number.');
    $password = (string)($in['password'] ?? '');
    if (mb_strlen($password) < 8) $fields['password'] = t('8 caractères minimum.', 'At least 8 characters.');
    elseif (strlen($password) > 200) $fields['password'] = t('Mot de passe trop long.', 'Password too long.');
    $cgu = $text('cguVersion', 30);
    if ($cgu === '') $fields['cguVersion'] = t("Vous devez accepter les conditions générales d'utilisation.", 'You must accept the terms of use.');
    if ($fields) mError(422, 'invalid_request', reset($fields), $fields);

    $pdo = db();
    $stmt = $pdo->prepare('SELECT 1 FROM adherents WHERE login = ? UNION SELECT 1 FROM adherent_contacts c JOIN mobile_online_subscribers s ON s.adherent_id = c.adherent_id WHERE c.email = ?');
    $stmt->execute([$email, $email]);
    if ($stmt->fetchColumn()) {
        mError(409, 'email_taken', t('Un compte existe déjà avec cette adresse e-mail. Connectez-vous.', 'An account already exists with this e-mail address. Please sign in.'),
            ['email' => t('Adresse déjà utilisée.', 'Address already in use.')]);
    }
    $orgId = SubscriptionSetup::resolveOrgId($pdo);
    if ($orgId <= 0) mNotAvailable();
    SubscriptionSetup::ensure($pdo, $orgId);

    $pdo->beginTransaction();
    try {
        $companyId = SubscriptionSetup::onlineCompanyId($pdo, $orgId);
        $pdo->prepare("INSERT INTO adherents (org_id, entreprise_id, nom, prenom, matricule, sexe, date_naissance, telephone, categorie, plafond_annuel, statut, login, password_hash)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'titulaire', 0, 'suspendu', ?, ?)")
            ->execute([$orgId, $companyId, $lastName, $firstName, 'DEM-' . strtoupper(bin2hex(random_bytes(6))), $gender === 'F' ? 'feminin' : 'masculin',
                $birthDate, $phone, $email, password_hash($password, PASSWORD_BCRYPT)]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO adherent_contacts (adherent_id, email, address, city, cgu_version, cgu_accepted_at) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())')
            ->execute([$id, $email, $text('address', 255) ?: null, $text('city', 120) ?: null, $cgu]);
        $pdo->prepare('INSERT INTO mobile_online_subscribers (adherent_id) VALUES (?)')->execute([$id]);
        $language = (string)($in['preferredLanguage'] ?? mLang());
        $pdo->prepare('INSERT INTO mobile_preferences (adherent_id, language) VALUES (?, ?) ON DUPLICATE KEY UPDATE language = VALUES(language)')
            ->execute([$id, $language === 'en' ? 'en' : 'fr']);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') {
            mError(409, 'email_taken', t('Un compte existe déjà avec cette adresse e-mail. Connectez-vous.', 'An account already exists with this e-mail address. Please sign in.'),
                ['email' => t('Adresse déjà utilisée.', 'Address already in use.')]);
        }
        throw $e;
    }
    return $id;
}

/**
 * PATCH me for an online member (permission profile.edit): e-mail, address and city in adherent_contacts. Only the
 * keys present (and not null) change; an empty address / city clears it. A new e-mail is also the sign-in login
 * (lower case), unique like at registration (409 email_taken).
 */
function subUpdateContacts(array $a, array $in): void
{
    $fields = [];
    $changes = [];
    if (isset($in['email'])) {
        $email = strtolower(trim((string)$in['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) $fields['email'] = t('Adresse e-mail invalide.', 'Invalid e-mail address.');
        else $changes['email'] = $email;
    }
    foreach (['address' => 255, 'city' => 120] as $key => $max) {
        if (!isset($in[$key])) continue;
        if (!is_scalar($in[$key])) { $fields[$key] = t('Valeur invalide.', 'Invalid value.'); continue; }
        $value = trim((string)$in[$key]);
        if (mb_strlen($value) > $max) $fields[$key] = sprintf(t('%d caractères maximum.', 'At most %d characters.'), $max);
        else $changes[$key] = $value !== '' ? $value : null;
    }
    if ($fields) mError(422, 'invalid_request', reset($fields), $fields);
    if (!$changes) return;

    $taken = fn() => mError(409, 'email_taken', t('Un compte existe déjà avec cette adresse e-mail.', 'An account already exists with this e-mail address.'),
        ['email' => t('Adresse déjà utilisée.', 'Address already in use.')]);
    $pdo = db();
    $current = subContacts((int)$a['id']);
    $emailChanged = isset($changes['email']) && $changes['email'] !== strtolower((string)$current['email']);
    if ($emailChanged) {
        $stmt = $pdo->prepare('SELECT 1 FROM adherents WHERE login = ? AND id <> ? UNION SELECT 1 FROM adherent_contacts c JOIN mobile_online_subscribers s ON s.adherent_id = c.adherent_id
            WHERE c.email = ? AND c.adherent_id <> ?');
        $stmt->execute([$changes['email'], $a['id'], $changes['email'], $a['id']]);
        if ($stmt->fetchColumn()) $taken();
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO adherent_contacts (adherent_id) VALUES (?) ON DUPLICATE KEY UPDATE adherent_id = adherent_id')->execute([$a['id']]);
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($changes)));
        $pdo->prepare("UPDATE adherent_contacts SET $sets WHERE adherent_id = ?")->execute([...array_values($changes), $a['id']]);
        if ($emailChanged) $pdo->prepare('UPDATE adherents SET login = ? WHERE id = ?')->execute([$changes['email'], $a['id']]);
        $pdo->commit();
    } catch (PDOException $e) {
        $pdo->rollBack();
        if ($e->getCode() === '23000') $taken();
        throw $e;
    }
}

/** E-mail, address and city of a member (adherent_contacts), or nulls. */
function subContacts(int $adherentId): array
{
    try {
        $stmt = db()->prepare('SELECT email, address, city FROM adherent_contacts WHERE adherent_id = ?');
        $stmt->execute([$adherentId]);
        return $stmt->fetch() ?: ['email' => null, 'address' => null, 'city' => null];
    } catch (PDOException) {
        return ['email' => null, 'address' => null, 'city' => null];
    }
}

// ── Catalogue and questionnaire (public) ────────────────

/** GET products: the formulas of the organization of the online subscription (DESIGN §5.2). */
function subPublicProducts(): array
{
    if (!subInstalled() || SubscriptionSetup::resolveOrgId(db()) <= 0) return [];
    return subService()->products();
}

/** GET subscription/questionnaire (DESIGN §5.3). */
function subPublicQuestionnaire(): array
{
    return subService()->questionnaire();
}

/** Former test catalogue, kept only to display contracts created by the test journey (product ids prd_*). */
function subLegacyProduct(string $id): ?array
{
    $fictif = fn(int $amount) => t('Plafond fictif : ', 'Placeholder limit: ') . number_format($amount, 0, ',', ' ') . ' FCFA';
    $common = [
        'exclusions' => [t('Exclusions à définir par l\'assureur (formule de test).', 'Exclusions to be defined by the insurer (test plan).')],
        'waitingPeriods' => [t('Délais de carence à définir par l\'assureur (formule de test).', 'Waiting periods to be defined by the insurer (test plan).')],
        'deductibleLabel' => t('Franchise à définir (formule de test)', 'Deductible to be defined (test plan)'),
    ];
    $products = [
        'prd_essentiel' => ['name' => 'Essentiel', 'annualLimit' => 1000000, 'guarantees' => [
            ['code' => 'consult', 'label' => t('Consultations', 'Consultations'), 'limitLabel' => $fictif(150000), 'rateLabel' => null, 'description' => null],
            ['code' => 'pharma', 'label' => t('Pharmacie', 'Pharmacy'), 'limitLabel' => $fictif(300000), 'rateLabel' => null, 'description' => null],
            ['code' => 'lab', 'label' => t('Analyses', 'Lab tests'), 'limitLabel' => $fictif(150000), 'rateLabel' => null, 'description' => null],
        ]] + $common,
        'prd_serenite' => ['name' => 'Sérénité', 'annualLimit' => 3000000, 'guarantees' => [
            ['code' => 'consult', 'label' => t('Consultations', 'Consultations'), 'limitLabel' => $fictif(300000), 'rateLabel' => null, 'description' => null],
            ['code' => 'pharma', 'label' => t('Pharmacie', 'Pharmacy'), 'limitLabel' => $fictif(600000), 'rateLabel' => null, 'description' => null],
            ['code' => 'lab', 'label' => t('Analyses et imagerie', 'Lab tests and imaging'), 'limitLabel' => $fictif(400000), 'rateLabel' => null, 'description' => null],
            ['code' => 'hospital', 'label' => t('Hospitalisation', 'Hospital stay'), 'limitLabel' => $fictif(1500000), 'rateLabel' => null, 'description' => null],
        ]] + $common,
    ];
    return $products[$id] ?? null;
}

/** GET health-questionnaire: the former payload, kept for app builds released before November 2026. */
function subQuestionnaire(): array
{
    $q = fn(string $id, string $label, ?string $help, bool $required, ?string $dependsOn = null, string $kind = 'boolean', ?array $options = null) =>
        ['id' => $id, 'label' => $label, 'help' => $help, 'kind' => $kind, 'options' => $options, 'required' => $required, 'dependsOn' => $dependsOn];
    return [
        'version' => SUB_LEGACY_QUESTIONNAIRE_VERSION,
        'questions' => [
            $q('q_chronic', t('Suivez-vous un traitement pour une maladie chronique ?', 'Are you being treated for a chronic condition?'), t('Diabète, hypertension, asthme…', 'Diabetes, hypertension, asthma…'), true),
            $q('q_chronic_detail', t('Laquelle ?', 'Which one?'), null, true, 'q_chronic', 'single_choice', [
                ['code' => 'diabetes', 'label' => t('Diabète', 'Diabetes')], ['code' => 'hypertension', 'label' => t('Hypertension', 'Hypertension')],
                ['code' => 'asthma', 'label' => t('Asthme', 'Asthma')], ['code' => 'other', 'label' => t('Autre', 'Other')],
            ]),
            $q('q_hospital', t('Avez-vous été hospitalisé(e) au cours des 12 derniers mois ?', 'Have you been hospitalised in the last 12 months?'), null, true),
            $q('q_incurable', t("Êtes-vous atteint(e) d'une affection de longue durée non stabilisée ?", 'Do you have an unstabilised long-term condition?'), t("Réponse utilisée par l'assureur pour l'éligibilité.", 'Used by the insurer to assess eligibility.'), true),
            $q('q_pregnant', t('Êtes-vous enceinte ?', 'Are you pregnant?'), null, false),
        ],
    ];
}

// ── Application (DESIGN §5.5, §5.7) ─────────────────────

function subApplicationGet(array $a): array
{
    $service = subServiceFor($a);
    // A cancelled application stays visible while the refund of a payment made before the decision is owed.
    $app = $service->currentFor((int)$a['id']) ?? $service->cancelledAwaitingRefund((int)$a['id']);
    return ['application' => $app ? $service->toPublic($app) : null];
}

function subApplicationSave(array $a, array $in): array
{
    $service = subServiceFor($a);
    return subCall(fn() => $service->toPublic($service->saveDraft((int)$a['id'], $in)));
}

/** POST subscription/application/documents: moves a completed upload (purpose subscription_document) into the application, encrypted. */
function subApplicationAttach(array $a, array $in): array
{
    $service = subServiceFor($a);
    $memberRef = (string)($in['memberRef'] ?? '');
    $kind = (string)($in['kind'] ?? '');
    $current = $service->currentFor((int)$a['id']);
    if (!$current) mError(404, 'not_found', t('Aucune demande en cours.', 'No application in progress.'));
    if (!in_array($current['status'], SubSupport::EDITABLE, true)) {
        mError(409, 'not_editable', t('Votre demande ne peut plus être modifiée.', 'Your application can no longer be changed.'));
    }
    $upload = mCompletedUpload((string)($in['uploadId'] ?? ''), (int)$a['id']);
    $content = (string)file_get_contents(mUploadPath($upload['id']));
    $document = subCall(fn() => $service->attachDocument((int)$a['id'], $memberRef, $kind, (string)$upload['file_name'], $upload['detected_mime'], $content));
    @unlink(mUploadPath($upload['id']));
    mConsumeUpload($upload['id']);
    return $document;
}

function subApplicationDetach(array $a, string $publicId): void
{
    if (!preg_match('/^doc_(\d+)$/', $publicId, $m)) mError(404, 'not_found', t('Document introuvable.', 'Document not found.'));
    $service = subServiceFor($a);
    subCall(fn() => $service->deleteDocument((int)$a['id'], (int)$m[1]));
}

function subApplicationSubmit(array $a, array $in): array
{
    $service = subServiceFor($a);
    $accepted = ($in['acceptedDeclaration'] ?? false) === true || ($in['acceptedDeclaration'] ?? null) === 'true';
    return subCall(fn() => $service->toPublic($service->submit((int)$a['id'], (string)($in['declarationVersion'] ?? ''), $accepted)));
}

function subApplicationCancel(array $a): array
{
    $service = subServiceFor($a);
    return subCall(fn() => $service->toPublic($service->cancel((int)$a['id'])));
}

// ── Contract ────────────────────────────────────────────

function subSnapshot(array $policy): array
{
    return SubSupport::decode($policy['snapshot'] ?? null);
}

/** True for contracts created by an approved application (snapshot version 2); false for the former test contracts. */
function subIsUnderwritten(array $policy): bool
{
    return (int)(subSnapshot($policy)['version'] ?? 0) >= 2;
}

function subPolicySummary(array $policy): array
{
    $snapshot = subSnapshot($policy);
    $underwritten = subIsUnderwritten($policy);
    return [
        'id' => 'pol_' . $policy['id'],
        'number' => $policy['number'],
        'productName' => $underwritten ? t('Santé individuelle', 'Individual health') : t('Santé individuelle (test)', 'Individual health (test)'),
        'formulaName' => $underwritten ? (string)($snapshot['formula']['name'] ?? '') : (subLegacyProduct($policy['product_id'])['name'] ?? $policy['product_id']),
        'startDate' => mDay($policy['start_date']) ?? date('Y-m-d'),
        'endDate' => mDay($policy['end_date']) ?? date('Y-m-d', strtotime('+1 year -1 day')),
        'status' => $policy['status'] === 'active' ? mStatus('active', 'Actif', 'Active') : mStatus('pending_payment', 'En attente de paiement', 'Awaiting payment'),
        'coverageRate' => (int)$policy['coverage_rate'],
        'territoriality' => ($snapshot['territorialityLabel'] ?? $snapshot['territoriality'] ?? null) ?: null,
    ];
}

/** "Lunetterie : 6 mois (jusqu'au 15/05/2027)" lines of an online contract. */
function subWaitingPeriodLines(array $policy): array
{
    $lines = [];
    foreach (subSnapshot($policy)['waitingPeriods'] ?? [] as $w) {
        $months = (int)$w['months'] . ' ' . t('mois', (int)$w['months'] === 1 ? 'month' : 'months');
        $lines[] = SubscriptionSettings::waitingPeriodLabel($w, mLang()) . t(' : ', ': ') . $months . (!empty($w['endDate'])
            ? t(" (jusqu'au ", ' (until ') . (mLang() === 'en' ? $w['endDate'] : SubSupport::frDate($w['endDate'])) . ')'
            : t(' à compter du début du contrat', ' from the start of the contract'));
    }
    return $lines;
}

function subPolicyDetail(array $a, array $policy): array
{
    $snapshot = subSnapshot($policy);
    if (!subIsUnderwritten($policy)) {
        $product = subLegacyProduct($policy['product_id']) ?? ['guarantees' => [], 'exclusions' => [], 'waitingPeriods' => [], 'deductibleLabel' => null];
        $members = [['id' => 'adh_' . $a['id'], 'fullName' => trim($a['prenom'] . ' ' . $a['nom']),
            'relationLabel' => t('Assuré(e) principal(e)', 'Main policyholder'), 'birthDate' => mDay($a['date_naissance'])]];
        foreach ($snapshot['members'] ?? [] as $index => $member) {
            $members[] = ['id' => 'dep_' . $policy['id'] . '_' . $index] + $member;
        }
        return [
            'summary' => subPolicySummary($policy),
            'insurerName' => orgDisplayName((string)($a['org_name'] ?? '')) ?: brand('name'),
            'premiumLabel' => number_format((int)$policy['total_premium'], 0, ',', ' ') . ' FCFA ' . t('/ an (tarif de test)', '/ year (test price)'),
            'members' => $members,
            'guarantees' => $product['guarantees'],
            'exclusions' => $product['exclusions'], 'waitingPeriods' => $product['waitingPeriods'], 'deductibleLabel' => $product['deductibleLabel'],
            'renewal' => $policy['end_date'] ? [
                'renewalDate' => date('Y-m-d', strtotime($policy['end_date'] . ' +1 day')), 'tacitRenewal' => true, 'terminationDeadline' => null,
                'canRequestTermination' => false, 'info' => t('Contrat de test à tacite reconduction.', 'Test contract with tacit renewal.'),
            ] : null,
            'conditionsVersion' => SUB_LEGACY_CONDITIONS_VERSION, 'pendingTermination' => null,
        ];
    }

    $members = [];
    $exclusions = [];
    foreach ($snapshot['beneficiaries'] ?? [] as $b) {
        $relationLabel = SubSupport::relationLabel((string)$b['relation'], mLang());
        $members[] = ['id' => !empty($b['adherentId']) ? 'adh_' . $b['adherentId'] : 'ben_' . $policy['id'] . '_' . $b['ref'],
            'fullName' => $b['fullName'], 'relationLabel' => $relationLabel, 'birthDate' => $b['birthDate'] ?? null];
        if (!empty($b['exclusions'])) $exclusions[] = $b['fullName'] . ' : ' . implode(', ', $b['exclusions']);
    }
    foreach ($snapshot['formula']['exclusions'] ?? [] as $exclusion) $exclusions[] = $exclusion;
    $guarantees = array_map(fn($g) => ['code' => (string)($g['code'] ?? ''), 'label' => (string)$g['label'], 'limitLabel' => $g['limitLabel'] ?? null,
        'rateLabel' => $g['rateLabel'] ?? null, 'description' => $g['description'] ?? null], $snapshot['formula']['guarantees'] ?? []);
    return [
        'summary' => subPolicySummary($policy),
        'insurerName' => orgDisplayName((string)($a['org_name'] ?? '')) ?: brand('name'),
        'premiumLabel' => number_format((int)$policy['total_premium'], 0, ',', ' ') . ' FCFA ' . t('/ an', '/ year')
            . (!empty($snapshot['formula']['provisional']) ? t(' (tarif provisoire)', ' (provisional price)') : ''),
        'members' => $members,
        'guarantees' => $guarantees,
        'exclusions' => $exclusions,
        'waitingPeriods' => subWaitingPeriodLines($policy),
        'deductibleLabel' => $snapshot['formula']['deductibleLabel'] ?? null,
        'renewal' => $policy['end_date'] ? [
            'renewalDate' => date('Y-m-d', strtotime($policy['end_date'] . ' +1 day')), 'tacitRenewal' => true, 'terminationDeadline' => null,
            'canRequestTermination' => false, 'info' => t('Contrat annuel à tacite reconduction.', 'Annual contract with tacit renewal.'),
        ] : null,
        'conditionsVersion' => $snapshot['declarationVersion'] ?? null,
        'pendingTermination' => null,
    ];
}

function subPolicyFor(array $a, string $publicId): array
{
    $stmt = db()->prepare("SELECT * FROM mobile_policies WHERE id = ? AND adherent_id = ? AND status IN ('active', 'pending_payment')");
    $stmt->execute([(int)preg_replace('/\D+/', '', $publicId), $a['id']]);
    $policy = str_starts_with($publicId, 'pol_') ? $stmt->fetch() : false;
    if (!$policy) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
    return $policy;
}

/** Conditions particulières PDF: the contract issued for an approved application, or the former test document. */
function subConditionsPdf(array $a, array $policy): string
{
    if (subIsUnderwritten($policy)) {
        $pdf = subServiceFor($a)->contractPdf((int)$policy['id']);
        if ($pdf !== null) return $pdf;
    }
    return Pdf::simple(t('Conditions particulières', 'Policy conditions'), subLegacyConditionsLines($a, $policy));
}

/** Invoice PDF of a paid online contract, or null (not paid yet / former test contract). */
function subInvoicePdf(array $a, array $policy): ?string
{
    if (!subIsUnderwritten($policy) || $policy['status'] !== 'active') return null;
    return subServiceFor($a)->invoicePdf((int)$policy['id']);
}

function subLegacyConditionsLines(array $a, array $policy): array
{
    $detail = subPolicyDetail($a, $policy);
    $snapshot = subSnapshot($policy);
    $lines = [
        t('DOCUMENT DE TEST — SANS VALEUR CONTRACTUELLE', 'TEST DOCUMENT — NO CONTRACTUAL VALUE'), '',
        t('Contrat n° ', 'Contract no. ') . $policy['number'],
        t('Formule : ', 'Plan: ') . $detail['summary']['formulaName'] . ' — ' . $detail['summary']['coverageRate'] . ' %',
        t('Période : ', 'Period: ') . $detail['summary']['startDate'] . ' → ' . $detail['summary']['endDate'],
        t('Prime : ', 'Premium: ') . $detail['premiumLabel'], '',
        t('Assurés :', 'Insured members:'),
    ];
    foreach ($detail['members'] as $member) $lines[] = '  - ' . $member['fullName'] . ' (' . $member['relationLabel'] . ')';
    $lines[] = '';
    $lines[] = t('Garanties :', 'Guarantees:');
    foreach ($detail['guarantees'] as $guarantee) $lines[] = '  - ' . $guarantee['label'] . ' — ' . $guarantee['limitLabel'];
    $lines[] = '';
    foreach ($snapshot['quote']['specialConditions'] ?? [] as $condition) $lines[] = $condition;
    return $lines;
}

/** Annual limit and consumption of an online member (plafond set at activation; former test contracts: product limit). */
function subLimits(array $a, array $policy): ?array
{
    $limit = (int)($a['plafond_annuel'] ?? 0);
    if ($limit <= 0) $limit = (int)(subSnapshot($policy)['formula']['annualLimit'] ?? subLegacyProduct($policy['product_id'])['annualLimit'] ?? 0);
    return mLimits(['plafond_annuel' => $limit] + $a);
}

// ── Beneficiaries of an online contract ─────────────────

/** Dependants (adherents rows + relation) created at activation of the member's active online contract. */
function subDependants(array $a, ?array $policy = null): array
{
    $policy ??= subActivePolicy($a);
    if (!$policy || !subInstalled()) return [];
    $stmt = db()->prepare('SELECT d.*, l.relation FROM adherent_links l JOIN adherents d ON d.id = l.dependent_id
        WHERE l.principal_id = ? AND l.policy_id = ? AND d.org_id = ? ORDER BY FIELD(l.relation, \'spouse\', \'child\'), d.date_naissance, d.id');
    $stmt->execute([$a['id'], $policy['id'], $a['org_id']]);
    return $stmt->fetchAll();
}

/** GET me/card for an online member: one beneficiary per member of the contract, each with its own member number. */
function subCardBeneficiaries(array $a, array $policy): array
{
    $snapshot = subSnapshot($policy);
    $formulaName = subPolicySummary($policy)['formulaName'];
    $card = fn(array $m, string $relationLabel) => [
        'id' => 'adh_' . $m['id'],
        'fullName' => trim($m['prenom'] . ' ' . $m['nom']),
        'relationLabel' => $relationLabel,
        'memberNumber' => $m['matricule'],
        'policyNumber' => $policy['number'],
        'insurerName' => orgDisplayName((string)($a['org_name'] ?? '')) ?: brand('name'),
        'formulaName' => $formulaName,
        'coverageRate' => (int)$policy['coverage_rate'],
        'validUntil' => $policy['end_date'],
        'photoURL' => null,
        'status' => mMemberStatus($m['statut']),
        'birthDate' => mDay($m['date_naissance']),
    ];
    $out = [$card($a, t('Assuré(e) principal(e)', 'Main policyholder'))];
    if (($snapshot['version'] ?? 0) >= 2) {
        foreach (subDependants($a, $policy) as $d) $out[] = $card($d, SubSupport::relationLabel((string)$d['relation'], mLang()));
    }
    return $out;
}

/** GET dependents for an online member. */
function subDependentsResponse(array $a): array
{
    $policy = subActivePolicy($a);
    if (!$policy) {
        return ['dependents' => [], 'requests' => [], 'canRequestChanges' => false,
            'info' => t("Vos ayants droit seront ajoutés à l'activation de votre contrat.", 'Your dependants will be added when your contract is activated.')];
    }
    $guarantees = array_map(fn($g) => (string)$g['label'], subSnapshot($policy)['formula']['guarantees'] ?? []);
    $dependents = array_map(fn($d) => [
        'id' => 'adh_' . $d['id'],
        'firstName' => $d['prenom'],
        'lastName' => $d['nom'],
        'relation' => $d['relation'] === 'spouse' ? 'spouse' : 'child',
        'relationLabel' => SubSupport::relationLabel((string)$d['relation'], mLang()),
        'birthDate' => mDay($d['date_naissance']),
        'status' => mMemberStatus($d['statut']),
        'guarantees' => $guarantees,
        'limits' => mLimits($d),
        'pendingRequest' => null,
    ], subDependants($a, $policy));
    return ['dependents' => $dependents, 'requests' => [], 'canRequestChanges' => false,
        'info' => t('Ayants droit de votre contrat. Pour ajouter ou retirer un bénéficiaire, contactez votre assureur.', 'Dependants of your contract. To add or remove a beneficiary, contact your insurer.')];
}

/**
 * Waiting periods (DESIGN §9): French flag for staff when a claim of an online contract falls inside a waiting
 * period (SubscriptionCoverage::waitingPeriodFlag), or null. Company-plan members are never flagged.
 */
function subWaitingPeriodFlag(int $beneficiaryId, string $type, string $dateOfCare, string $description): ?string
{
    $cover = SubscriptionCoverage::forMember(db(), $beneficiaryId);
    return $cover ? SubscriptionCoverage::waitingPeriodFlag($cover, $type, $dateOfCare, $description) : null;
}

// ── Notifications ───────────────────────────────────────

function subNotifications(array $a): array
{
    if (!subInstalled()) return ['notifications' => [], 'unreadCount' => 0];
    $stmt = db()->prepare('SELECT * FROM sub_notifications WHERE adherent_id = ? AND org_id = ? ORDER BY id DESC LIMIT 100');
    $stmt->execute([$a['id'], $a['org_id']]);
    $notifications = array_map(fn($n) => [
        'id' => 'ntf_' . $n['id'],
        'category' => $n['category'],
        'title' => $n['title'],
        'body' => $n['body'],
        'createdAt' => mIso($n['created_at']),
        'read' => $n['read_at'] !== null,
        'target' => $n['target_kind'] ? ['kind' => $n['target_kind'], 'id' => $n['target_id']] : null,
    ], $stmt->fetchAll());
    return ['notifications' => $notifications, 'unreadCount' => subUnreadNotifications($a)];
}

function subUnreadNotifications(array $a): int
{
    if (!subInstalled()) return 0;
    $stmt = db()->prepare('SELECT COUNT(*) FROM sub_notifications WHERE adherent_id = ? AND org_id = ? AND read_at IS NULL');
    $stmt->execute([$a['id'], $a['org_id']]);
    return (int)$stmt->fetchColumn();
}

/** Marks one notification ("ntf_5") or all (null) as read. */
function subMarkNotificationsRead(array $a, ?string $publicId): void
{
    if (!subInstalled()) return;
    if ($publicId === null) {
        db()->prepare('UPDATE sub_notifications SET read_at = UTC_TIMESTAMP() WHERE adherent_id = ? AND org_id = ? AND read_at IS NULL')->execute([$a['id'], $a['org_id']]);
        return;
    }
    if (!preg_match('/^ntf_(\d+)$/', $publicId, $m)) return;
    db()->prepare('UPDATE sub_notifications SET read_at = UTC_TIMESTAMP() WHERE id = ? AND adherent_id = ? AND org_id = ? AND read_at IS NULL')->execute([$m[1], $a['id'], $a['org_id']]);
}

// ── Payments (test checkout until a provider is connected) ──

function subPaymentMethods(): array
{
    $help = t('Mode test : page de paiement simulée, aucun débit.', 'Test mode: simulated payment page, nothing is charged.');
    return [
        ['code' => 'wave', 'label' => 'Wave', 'kind' => 'wave', 'enabled' => true, 'requiresPhone' => true, 'help' => $help],
        ['code' => 'orange_money', 'label' => 'Orange Money', 'kind' => 'orange_money', 'enabled' => true, 'requiresPhone' => true, 'help' => $help],
        ['code' => 'card', 'label' => t('Carte bancaire', 'Bank card'), 'kind' => 'card', 'enabled' => true, 'requiresPhone' => false, 'help' => $help],
    ];
}

function subBaseUrl(): string
{
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $local = preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host);
    return ($local ? 'http://' : 'https://') . $host . '/api/mobile/v1';
}

function subPaymentJson(array $p, ?string $token = null): array
{
    $labels = array_column(subPaymentMethods(), 'label', 'code')
        + ['cash' => t('Espèces', 'Cash'), 'transfer' => t('Virement', 'Bank transfer'), 'cheque' => t('Chèque', 'Cheque')];
    $manual = isset(SubscriptionApplications::MANUAL_METHODS[$p['method']]);
    $status = match ($p['status']) {
        'succeeded' => $manual ? mStatus('succeeded', 'Payé', 'Paid') : mStatus('succeeded', 'Payé (test)', 'Paid (test)'),
        'failed' => mStatus('failed', 'Échoué', 'Failed'),
        'cancelled' => mStatus('cancelled', 'Annulé', 'Cancelled'),
        'expired' => mStatus('expired', 'Expiré', 'Expired'),
        default => mStatus('pending', 'En attente', 'Pending'),
    };
    return [
        'id' => 'pay_' . $p['id'],
        'reference' => $p['reference'],
        'amount' => (int)$p['amount'],
        'methodLabel' => ($labels[$p['method']] ?? $p['method']) . ($manual ? '' : ' (test)'),
        'status' => $status,
        'createdAt' => mIso($p['created_at']),
        'policyNumber' => $p['policy_number'] ?? null,
        // Paid before the insurer's decision: held until the decision.
        'purposeLabel' => ($p['policy_status'] ?? '') === 'pending_review' && $p['status'] === 'succeeded'
            ? t('Souscription — paiement mis en attente', 'Subscription — payment held') : t('Souscription', 'Subscription'),
        // The page opens in the system browser, whose language may differ from the app's: carry the app language.
        'checkoutURL' => $token !== null ? subBaseUrl() . '/payments/pay_' . $p['id'] . '/checkout?lang=' . mLang() . '&token=' . $token : null,
        'appURL' => null,
    ];
}

/** Return URLs allowed after the checkout: the apps' scheme, or the e-mail payment-link result page of this site. */
function subReturnUrlAllowed(string $url): bool
{
    if ($url === SUB_APP_RETURN_URL) return true;
    $base = preg_quote(SubSupport::appUrl() . '/assurplus/paiement/', '#');
    return (bool)preg_match('#^' . $base . '[a-f0-9]{64}/retour$#', $url);
}

function subCreatePayment(array $a, array $in): array
{
    $policy = subPayablePolicy($a, (string)($in['policyId'] ?? ''));
    // Amount due: the premium, less a payment already received (held before the decision); 0 = nothing to pay now.
    $amount = 0;
    if (subInstalled() && ($service = subServiceFor($a)) && ($app = $service->forPolicy((int)$policy['id']))) {
        $amount = $policy['status'] === 'pending_review' ? ($service->canPayBeforeDecision($app, $policy) ? $service->amountDue($policy) : 0) : $service->amountDue($policy);
    } elseif ($policy['status'] === 'pending_payment') {
        $amount = (int)$policy['total_premium'];
    }
    if ($amount <= 0) mError(409, 'already_paid', t('Ce contrat est déjà payé.', 'This contract is already paid.'));
    $method = (string)($in['method'] ?? '');
    $methods = array_column(subPaymentMethods(), null, 'code');
    if (!isset($methods[$method])) mError(422, 'invalid_method', t('Moyen de paiement inconnu.', 'Unknown payment method.'), ['method' => t('Moyen de paiement inconnu.', 'Unknown payment method.')]);
    $phone = mPhone((string)($in['phone'] ?? ''));
    if ($methods[$method]['requiresPhone'] && !preg_match('/^\+221\d{9}$/', $phone)) {
        mError(422, 'invalid_phone', t('Numéro de téléphone invalide.', 'Invalid phone number.'), ['phone' => t('Numéro de téléphone invalide.', 'Invalid phone number.')]);
    }
    // Only the apps' own scheme or this site's payment-link result page may receive the return redirect.
    $returnUrl = (string)($in['returnURL'] ?? '');
    if (!subReturnUrlAllowed($returnUrl)) mError(422, 'invalid_return_url', t('Requête invalide.', 'Invalid request.'));

    $token = bin2hex(random_bytes(24));
    db()->prepare("UPDATE mobile_payments SET status = 'cancelled' WHERE policy_id = ? AND status = 'pending'")->execute([$policy['id']]);
    db()->prepare("INSERT INTO mobile_payments (adherent_id, policy_id, reference, amount, method, phone, return_url, token_hash, status)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')")
        ->execute([$a['id'], $policy['id'], generateNumero('TEST'), $amount, $method, $methods[$method]['requiresPhone'] ? $phone : null, $returnUrl, hash('sha256', $token)]);
    return subPaymentJson(subPayment((int)db()->lastInsertId(), (int)$a['id']), $token);
}

/** The applicant's contract for POST payments: awaiting payment, or provisional (payment before the decision). */
function subPayablePolicy(array $a, string $publicId): array
{
    $stmt = db()->prepare("SELECT * FROM mobile_policies WHERE id = ? AND adherent_id = ? AND status IN ('pending_payment', 'pending_review', 'active')");
    $stmt->execute([str_starts_with($publicId, 'pol_') ? (int)substr($publicId, 4) : 0, $a['id']]);
    $policy = $stmt->fetch();
    if (!$policy) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
    return $policy;
}

/** One payment with its contract number; pending payments expire after SUB_PAYMENT_TTL. */
function subPayment(int $id, ?int $adherentId = null): ?array
{
    db()->prepare("UPDATE mobile_payments SET status = 'expired' WHERE id = ? AND status = 'pending' AND created_at < (NOW() - INTERVAL " . SUB_PAYMENT_TTL . ' SECOND)')->execute([$id]);
    $stmt = db()->prepare('SELECT p.*, pol.number AS policy_number, pol.status AS policy_status FROM mobile_payments p JOIN mobile_policies pol ON pol.id = p.policy_id
                           WHERE p.id = ?' . ($adherentId !== null ? ' AND p.adherent_id = ?' : ''));
    $stmt->execute($adherentId !== null ? [$id, $adherentId] : [$id]);
    return $stmt->fetch() ?: null;
}

function subPayments(array $a): array
{
    $stmt = db()->prepare("SELECT p.*, pol.number AS policy_number, pol.status AS policy_status FROM mobile_payments p JOIN mobile_policies pol ON pol.id = p.policy_id
                           WHERE p.adherent_id = ? AND p.status IN ('succeeded', 'failed') ORDER BY p.id DESC LIMIT 50");
    $stmt->execute([$a['id']]);
    return array_map(fn($p) => subPaymentJson($p), $stmt->fetchAll());
}

/**
 * After a succeeded payment: activates the contract of an approved application (members, member numbers, invoice,
 * PDFs, e-mails, notification — SubscriptionApplications::activateFromPayment), or, for a contract of the former
 * test journey, only switches it to active as before. A failure is logged and never undoes the payment.
 */
function subActivateAfterPayment(int $paymentId): void
{
    try {
        $stmt = db()->prepare('SELECT p.policy_id, a.org_id FROM mobile_payments p JOIN adherents a ON a.id = p.adherent_id WHERE p.id = ?');
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch();
        if (!$row) return;
        if (subInstalled()) {
            $service = subService((int)$row['org_id']);
            if ($service->forPolicy((int)$row['policy_id'])) {
                $service->activateFromPayment($paymentId);
                return;
            }
        }
        db()->prepare("UPDATE mobile_policies SET status = 'active', start_date = CURDATE(), end_date = DATE_SUB(DATE_ADD(CURDATE(), INTERVAL 1 YEAR), INTERVAL 1 DAY)
                       WHERE id = ? AND status = 'pending_payment'")->execute([$row['policy_id']]);
    } catch (Throwable $e) {
        error_log('subscription activation (payment ' . $paymentId . '): ' . $e->getMessage());
    }
}

/** The payment behind a checkout link (no bearer token: the link itself carries a one-time secret). */
function subCheckoutPayment(string $publicId, string $token): array
{
    if (in_array($_GET['lang'] ?? '', ['fr', 'en'], true)) $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $_GET['lang'];
    $payment = str_starts_with($publicId, 'pay_') && $token !== '' ? subPayment((int)substr($publicId, 4)) : null;
    if (!$payment || !hash_equals($payment['token_hash'], hash('sha256', $token))) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo t('Lien de paiement invalide.', 'Invalid payment link.');
        exit;
    }
    return $payment;
}

function subCheckoutPage(string $publicId): never
{
    $token = (string)($_GET['token'] ?? '');
    $payment = subCheckoutPayment($publicId, $token);
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $method = subPaymentJson($payment)['methodLabel'];
    $amount = number_format((int)$payment['amount'], 0, ',', ' ') . ' FCFA';
    $pending = $payment['status'] === 'pending';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="' . mLang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $e(t('Paiement de test', 'Test payment')) . '</title><style>'
        . 'body{font-family:-apple-system,system-ui,Roboto,sans-serif;margin:0;background:#f5f5f9;color:#0f1f1f}'
        . '.banner{background:#9a5b00;color:#fff;padding:12px 16px;font-weight:600;text-align:center}'
        . 'main{max-width:420px;margin:0 auto;padding:24px 16px}.card{background:#fff;border-radius:16px;padding:20px;margin-bottom:16px}'
        . '.amount{font-size:32px;font-weight:700;margin:8px 0}.row{display:flex;justify-content:space-between;padding:6px 0;color:#4b5c5c}'
        . 'button{width:100%;padding:16px;border:0;border-radius:12px;font-size:17px;font-weight:600;margin-bottom:12px}'
        . '.ok{background:#1a3a3a;color:#fff}.ko{background:#fce4e2;color:#b3261e}p{color:#4b5c5c}'
        . '@media(prefers-color-scheme:dark){body{background:#0b1414;color:#f1f6f5}.card{background:#152222}.row,p{color:#a9bdbb}.ok{background:#2dd4a8;color:#0e2222}}'
        . '</style></head><body><div class="banner">' . $e(t('MODE TEST — aucun débit réel', 'TEST MODE — nothing is charged')) . '</div><main>'
        . '<div class="card"><div>' . $e(t('Montant à payer', 'Amount to pay')) . '</div><div class="amount">' . $e($amount) . '</div>'
        . '<div class="row"><span>' . $e(t('Moyen de paiement', 'Payment method')) . '</span><span>' . $e($method) . '</span></div>'
        . '<div class="row"><span>' . $e(t('Contrat', 'Contract')) . '</span><span>' . $e((string)$payment['policy_number']) . '</span></div>'
        . '<div class="row"><span>' . $e(t('Référence', 'Reference')) . '</span><span>' . $e($payment['reference']) . '</span></div></div>';
    if ($pending) {
        echo '<form method="post"><input type="hidden" name="token" value="' . $e($token) . '">'
            . '<button class="ok" name="outcome" value="succeeded">' . $e(t('Simuler un paiement réussi', 'Simulate a successful payment')) . '</button>'
            . '<button class="ko" name="outcome" value="failed">' . $e(t('Simuler un échec', 'Simulate a failure')) . '</button></form>'
            . '<p>' . $e(t("Cette page remplace l'écran du prestataire de paiement (Wave, Orange Money, banque) tant que les comptes marchands ne sont pas ouverts.",
                'This page stands in for the payment provider (Wave, Orange Money, bank) until the merchant accounts are open.')) . '</p>';
    } else {
        echo '<p>' . $e(t('Ce paiement est terminé. Vous pouvez revenir à l\'application.', 'This payment is finished. You can go back to the app.')) . '</p>'
            . '<p><a href="' . $e($payment['return_url']) . '">' . $e(t("Revenir à l'application", 'Back to the app')) . '</a></p>';
    }
    echo '</main></body></html>';
    exit;
}

/**
 * Outcome chosen on the test page. With a real provider this is the provider's signed webhook.
 * Recorded on the locked contract: when the contract is no longer awaiting payment, or another payment of it already
 * succeeded (manual payment recorded by staff, another checkout), this payment is cancelled instead of being counted
 * a second time.
 */
function subCheckoutSubmit(string $publicId): never
{
    $payment = subCheckoutPayment($publicId, (string)($_POST['token'] ?? ''));
    $outcome = ($_POST['outcome'] ?? '') === 'succeeded' ? 'succeeded' : 'failed';
    if ($payment['status'] === 'pending') {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $lock = $pdo->prepare('SELECT status FROM mobile_policies WHERE id = ? FOR UPDATE');
            $lock->execute([$payment['policy_id']]);
            $policyStatus = $lock->fetchColumn();
            if ($outcome === 'succeeded') {
                // Counted only while something is still due: one held payment before the decision, otherwise up to the
                // premium (a top-up after a held payment); a payment that is no longer needed is cancelled.
                $paid = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM mobile_payments WHERE policy_id = ? AND status = 'succeeded' AND id <> ?");
                $paid->execute([$payment['policy_id'], $payment['id']]);
                $already = (int)$paid->fetchColumn();
                $total = $pdo->prepare('SELECT total_premium FROM mobile_policies WHERE id = ?');
                $total->execute([$payment['policy_id']]);
                $premium = (int)$total->fetchColumn();
                $needed = match ($policyStatus) {
                    'pending_review' => $already === 0,
                    'pending_payment' => $already < $premium,
                    default => false,
                };
                if (!$needed) $outcome = 'cancelled';
            }
            $update = $pdo->prepare("UPDATE mobile_payments SET status = ?, completed_at = NOW() WHERE id = ? AND status = 'pending'");
            $update->execute([$outcome, $payment['id']]);
            $changed = $update->rowCount() === 1;
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        if ($changed && $outcome === 'succeeded') subActivateAfterPayment((int)$payment['id']);
    }
    header('Cache-Control: no-store');
    header('Location: ' . $payment['return_url'], true, 303);
    exit;
}
