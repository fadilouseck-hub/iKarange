<?php

/**
 * Mobile API v1 — insured apps (Assur Plus iOS / Android).
 *
 * Contract: docs/api/openapi.yaml (paths relative to /api/mobile/v1). Bearer tokens (access 15 min,
 * refresh 30 days, rotated on every refresh), JSON in camelCase, errors as
 * { "error": { "code", "message", "fields" } } with messages in the request language (fr default, en).
 *
 * Built on the existing I'KARANGE tables (adherents, entreprises, baremes, prestataires, remboursements…)
 * plus the mobile_* tables from database/008_mobile_api.sql and the online-subscription tables (010, 011; see
 * subscription.php and docs/subscription/DESIGN.md). Features the platform does not support yet (SMS OTP, OCR,
 * real payment providers) answer 501/"failed" or use the server's test checkout explicitly.
 */

const MOBILE_ACCESS_TTL = 900;
const MOBILE_REFRESH_TTL = 30 * 86400;
const MOBILE_QR_TTL = 60;
const MOBILE_UPLOAD_MAX = 10 * 1024 * 1024;
const MOBILE_CHUNK_SIZE = 256 * 1024;
require_once __DIR__ . '/subscription.php';

const MOBILE_FEEDBACK_CATEGORIES = ['information', 'suggestion', 'bug', 'other'];
/** Reserved key of mobile_claim_drafts.fields: the dependant a claim is for (online contracts). */
const MOBILE_CLAIM_BENEFICIARY_KEY = '_beneficiary';
const MOBILE_ALLOWED_MIME = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

// ── Responses ───────────────────────────────────────────

function mLang(): string
{
    $header = strtolower($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? 'fr');
    return str_starts_with($header, 'en') ? 'en' : 'fr';
}

/** Picks the French or English message for the request. */
function t(string $fr, string $en): string
{
    return mLang() === 'en' ? $en : $fr;
}

function mJson(mixed $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function mEmpty(): never
{
    http_response_code(204);
    header('Cache-Control: no-store');
    exit;
}

function mError(int $status, string $code, string $message, array $fields = []): never
{
    mJson(['error' => ['code' => $code, 'message' => $message, 'fields' => (object)$fields]], $status);
}

function mNotAvailable(): never
{
    mError(501, 'not_available', t(
        "Cette fonctionnalité n'est pas encore disponible. Contactez votre gestionnaire.",
        'This feature is not available yet. Please contact your account manager.'));
}

function mBody(): array
{
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($data) ? $data : [];
}

function mIso(?string $value): ?string
{
    if (!$value) return null;
    $ts = strtotime($value);
    return $ts ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
}

function mDay(?string $value): ?string
{
    if (!$value) return null;
    $ts = strtotime($value);
    return $ts ? date('Y-m-d', $ts) : null;
}

function mSecret(): ?string
{
    $secret = getenv('MOBILE_SECRET') ?: '';
    return strlen($secret) >= 32 ? $secret : null;
}

function mStatus(string $code, string $fr, string $en): array
{
    return ['code' => $code, 'label' => t($fr, $en)];
}

// ── Auth ────────────────────────────────────────────────

function mClientIp(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? 'unknown', 0, 45);
}

function mRateLimited(): bool
{
    $cfg = $GLOBALS['appConfig']['rate_limit'];
    $stmt = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at > (NOW() - INTERVAL ? SECOND)');
    $stmt->execute([mClientIp(), $cfg['login_window']]);
    return (int)$stmt->fetchColumn() >= $cfg['login_max'];
}

function mIssueTokens(int $adherentId): array
{
    $access = bin2hex(random_bytes(32));
    $refresh = bin2hex(random_bytes(32));
    db()->prepare('INSERT INTO mobile_tokens (adherent_id, access_hash, refresh_hash, access_expires_at, refresh_expires_at)
                   VALUES (?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))')
        ->execute([$adherentId, hash('sha256', $access), hash('sha256', $refresh), time() + MOBILE_ACCESS_TTL, time() + MOBILE_REFRESH_TTL]);
    return ['accessToken' => $access, 'refreshToken' => $refresh, 'expiresIn' => MOBILE_ACCESS_TTL];
}

/**
 * The bearer credential. Shared hosting (Apache + CGI/FPM) often drops `Authorization`, or exposes it only as
 * REDIRECT_…HTTP_AUTHORIZATION after rewrites; the apps also send `X-Auth-Token`, which is always passed through.
 */
function mBearerHeader(): string
{
    foreach ($_SERVER as $key => $value) {
        if (is_string($value) && $value !== '' && preg_match('/^(REDIRECT_)*HTTP_AUTHORIZATION$/', $key)) return $value;
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0 && $value !== '') return $value;
        }
    }
    $token = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    return $token !== '' ? 'Bearer ' . $token : '';
}

/** The authenticated adherent (active member), or a 401. */
function mAuth(): array
{
    $header = mBearerHeader();
    if (!preg_match('/^Bearer\s+([a-f0-9]{64})$/i', $header, $m)) {
        mError(401, 'unauthorized', t('Authentification requise.', 'Authentication required.'));
    }
    $stmt = db()->prepare('
        SELECT a.*, e.raison_sociale AS entreprise_nom, e.taux_prise_en_charge, e.date_adhesion AS entreprise_adhesion,
               o.name AS org_name
        FROM mobile_tokens t
        JOIN adherents a ON a.id = t.adherent_id
        LEFT JOIN entreprises e ON e.id = a.entreprise_id
        LEFT JOIN organizations o ON o.id = a.org_id
        WHERE t.access_hash = ? AND t.revoked_at IS NULL AND t.access_expires_at > NOW()
    ');
    $stmt->execute([hash('sha256', strtolower($m[1]))]);
    $adherent = $stmt->fetch();
    if (!$adherent || $adherent['statut'] === 'inactif') {
        mError(401, 'unauthorized', t('Session expirée.', 'Session expired.'));
    }
    return $adherent;
}

// ── Mapping ─────────────────────────────────────────────

function mPermissions(array $a): array
{
    if (subIsOnline($a)) return subPermissions($a);
    // Family, payments and online subscription are managed by the employer on this platform.
    return ['policy.view', 'card.view', 'claims.view', 'claims.create', 'vault.view', 'vault.manage'];
}

function mPhone(?string $raw): string
{
    $digits = preg_replace('/\D+/', '', (string)$raw);
    if (str_starts_with($digits, '00221')) $digits = substr($digits, 5);
    if (strlen($digits) === 12 && str_starts_with($digits, '221')) $digits = substr($digits, 3);
    return strlen($digits) === 9 ? '+221' . $digits : (string)$raw;
}

function mLanguage(int $adherentId): ?string
{
    $stmt = db()->prepare('SELECT language FROM mobile_preferences WHERE adherent_id = ?');
    $stmt->execute([$adherentId]);
    return $stmt->fetchColumn() ?: null;
}

function mMe(array $a): array
{
    $online = subIsOnline($a);
    $active = $online ? subActivePolicy($a) !== null : $a['statut'] === 'actif';
    // Online-subscription members: e-mail and address from adherent_contacts; no member number before activation
    // (the applicant's matricule is a temporary DEM-… value until the contract is paid).
    $contacts = $online ? subContacts((int)$a['id']) : ['email' => null, 'address' => null, 'city' => null];
    return [
        'id' => 'adh_' . $a['id'],
        'firstName' => $a['prenom'],
        'lastName' => $a['nom'],
        'phone' => mPhone($a['telephone']),
        'email' => $contacts['email'],
        'birthDate' => mDay($a['date_naissance']),
        'gender' => $a['sexe'] === 'feminin' ? 'F' : ($a['sexe'] === 'masculin' ? 'M' : null),
        'address' => $contacts['address'],
        'city' => $contacts['city'],
        'photoURL' => null,
        'role' => 'principal',
        'permissions' => mPermissions($a),
        'memberNumber' => $online && !$active ? null : $a['matricule'],
        'hasActivePolicy' => $active,
        'preferredLanguage' => mLanguage((int)$a['id']),
    ];
}

/** The authenticated member and the full row used by mMe() (company, organization). */
function mMemberRow(int $adherentId): array
{
    $stmt = db()->prepare('SELECT a.*, e.raison_sociale AS entreprise_nom, e.taux_prise_en_charge, e.date_adhesion AS entreprise_adhesion, o.name AS org_name
        FROM adherents a LEFT JOIN entreprises e ON e.id = a.entreprise_id LEFT JOIN organizations o ON o.id = a.org_id WHERE a.id = ?');
    $stmt->execute([$adherentId]);
    return $stmt->fetch();
}

/**
 * Members whose claims the authenticated member sees and submits: themself, plus, for an online contract, the
 * dependants created at activation. id => adherents row. Company-plan members: themself only.
 */
function mClaimOwners(array $a): array
{
    $owners = [(int)$a['id'] => $a];
    if (subIsOnline($a)) {
        foreach (subDependants($a) as $d) $owners[(int)$d['id']] = $d;
    }
    return $owners;
}

function mMemberStatus(string $statut): array
{
    return match ($statut) {
        'actif' => mStatus('active', 'Actif', 'Active'),
        'suspendu' => mStatus('suspended', 'Suspendu', 'Suspended'),
        default => mStatus('terminated', 'Inactif', 'Inactive'),
    };
}

function mPolicySummary(array $a): array
{
    return [
        'id' => 'ent_' . (int)$a['entreprise_id'],
        'number' => $a['matricule'],
        'productName' => orgDisplayName((string)($a['org_name'] ?? '')) ?: brand('name'),
        'formulaName' => $a['entreprise_nom'] ?: t('Contrat souscripteur', 'Group plan'),
        'startDate' => mDay($a['date_adhesion'] ?: $a['entreprise_adhesion']) ?? date('Y-01-01'),
        'endDate' => date('Y-12-31'),
        'status' => mMemberStatus($a['statut']),
        'coverageRate' => (int)round((float)($a['taux_prise_en_charge'] ?? 0)),
        'territoriality' => null,
    ];
}

/** Members who subscribe online have cover only once their contract is paid. */
function mCover(array $a): ?array
{
    return subIsOnline($a) ? subActivePolicy($a) : null;
}

function mRequireCover(array $a): void
{
    if (subIsOnline($a) && !subActivePolicy($a)) {
        mError(403, 'no_contract', t("Souscrivez un contrat pour accéder à cette fonctionnalité.", 'Subscribe to a contract to use this feature.'));
    }
}

/** Annual limit and consumption (direct-billing approvals + validated reimbursements) for the current year. */
function mLimits(array $a): ?array
{
    $annual = (int)($a['plafond_annuel'] ?? 0);
    if ($annual <= 0) return null;
    $id = (int)$a['id'];
    $stmt = db()->prepare("SELECT COALESCE(SUM(part_ipm), 0) FROM prises_en_charge
        WHERE adherent_id = ? AND YEAR(date_soins) = YEAR(CURDATE()) AND statut IN ('approuvee','facturee','reglee')");
    $stmt->execute([$id]);
    $pec = (int)$stmt->fetchColumn();
    $stmt = db()->prepare("SELECT COALESCE(SUM(montant_rembourse), 0) AS valide,
            COALESCE(SUM(CASE WHEN statut = 'paye' THEN montant_rembourse ELSE 0 END), 0) AS paye
        FROM remboursements WHERE adherent_id = ? AND YEAR(date_soins) = YEAR(CURDATE()) AND statut IN ('valide','paye')");
    $stmt->execute([$id]);
    $remb = $stmt->fetch();
    $consumed = $pec + (int)$remb['valide'];
    return ['annualLimit' => $annual, 'consumed' => $consumed, 'reimbursed' => (int)$remb['paye'], 'remaining' => max($annual - $consumed, 0)];
}

function mClaimTypes(): array
{
    return [
        ['code' => 'consultation', 'label' => t('Consultation', 'Consultation'), 'symbol' => 'stethoscope'],
        ['code' => 'pharmacie', 'label' => t('Pharmacie', 'Pharmacy'), 'symbol' => 'pills'],
        ['code' => 'analyse', 'label' => t('Analyses', 'Lab tests'), 'symbol' => 'testtube.2'],
        ['code' => 'imagerie', 'label' => t('Imagerie', 'Imaging'), 'symbol' => 'rays'],
        ['code' => 'hospitalisation', 'label' => t('Hospitalisation', 'Hospital stay'), 'symbol' => 'bed.double'],
        ['code' => 'chirurgie', 'label' => t('Chirurgie', 'Surgery'), 'symbol' => 'cross.case'],
        ['code' => 'dentaire', 'label' => t('Dentaire', 'Dental'), 'symbol' => 'mouth'],
        ['code' => 'optique', 'label' => t('Optique', 'Optical'), 'symbol' => 'eyeglasses'],
        ['code' => 'maternite', 'label' => t('Maternité', 'Maternity'), 'symbol' => 'figure.and.child.holdinghands'],
        ['code' => 'autre', 'label' => t('Autre', 'Other'), 'symbol' => 'doc.text'],
    ];
}

function mClaimTypeLabel(string $code): string
{
    foreach (mClaimTypes() as $type) {
        if ($type['code'] === $code) return $type['label'];
    }
    return $code;
}

function mClaimStatus(string $statut): string
{
    return match ($statut) {
        'soumis' => 'submitted',
        'en_cours' => 'in_review',
        'valide' => 'validated',
        'rejete' => 'rejected',
        'paye' => 'paid',
        default => 'submitted',
    };
}

function mClaimSummary(array $r, array $a): array
{
    return [
        'id' => 'r' . $r['id'],
        'number' => $r['numero'],
        'status' => mClaimStatus($r['statut']),
        'typeLabel' => mClaimTypeLabel((string)$r['type_acte']),
        'beneficiaryName' => trim($a['prenom'] . ' ' . $a['nom']),
        'providerName' => null,
        'amount' => (int)$r['montant'],
        'createdAt' => mIso($r['created_at']),
        'updatedAt' => mIso($r['updated_at'] ?: $r['created_at']),
    ];
}

function mClaim(array $r, array $a): array
{
    $statut = $r['statut'];
    $timeline = [['status' => 'submitted', 'date' => mIso($r['created_at']), 'message' => null]];
    if ($statut === 'en_cours') {
        $timeline[] = ['status' => 'in_review', 'date' => mIso($r['updated_at']), 'message' => null];
    }
    if (in_array($statut, ['valide', 'paye'], true)) {
        $timeline[] = ['status' => 'validated', 'date' => mIso($r['date_validation'] ?: $r['updated_at']), 'message' => $r['commentaire_admin'] ?: null];
    }
    if ($statut === 'paye') {
        $timeline[] = ['status' => 'paid', 'date' => mIso($r['date_paiement'] ?: $r['updated_at']), 'message' => null];
    }
    if ($statut === 'rejete') {
        $timeline[] = ['status' => 'rejected', 'date' => mIso($r['updated_at']), 'message' => $r['commentaire_admin'] ?: null];
    }

    $settlement = null;
    if (in_array($statut, ['valide', 'paye'], true) && (int)$r['montant'] > 0) {
        $billed = (int)$r['montant'];
        $insurer = (int)$r['montant_rembourse'];
        $settlement = [
            'billedAmount' => $billed, 'coveredAmount' => null, 'deductible' => null,
            'reimbursementRate' => (int)round($insurer * 100 / $billed),
            'insurerAmount' => $insurer, 'remainingAmount' => max($billed - $insurer, 0),
        ];
    }

    $stmt = db()->prepare('SELECT id, nom_fichier, created_at FROM remboursement_documents WHERE remboursement_id = ? ORDER BY id');
    $stmt->execute([$r['id']]);
    $documents = array_map(fn($d) => [
        'id' => 'doc_' . $d['id'], 'kind' => 'receipt', 'fileName' => $d['nom_fichier'], 'createdAt' => mIso($d['created_at']),
    ], $stmt->fetchAll());

    $fields = [
        ['key' => 'date', 'label' => t('Date des soins', 'Date of care'), 'value' => mDay($r['date_soins']) ?? '', 'confidence' => null],
        ['key' => 'act', 'label' => t('Acte', 'Service'), 'value' => mClaimTypeLabel((string)$r['type_acte']), 'confidence' => null],
        ['key' => 'total', 'label' => t('Montant total', 'Total amount'), 'value' => (string)(int)$r['montant'], 'confidence' => null],
    ];
    if (!empty($r['motif'])) {
        $fields[] = ['key' => 'motif', 'label' => t('Détails', 'Details'), 'value' => $r['motif'], 'confidence' => null];
    }

    return [
        'id' => 'r' . $r['id'], 'number' => $r['numero'], 'status' => mClaimStatus($statut),
        'typeCode' => $r['type_acte'], 'typeLabel' => mClaimTypeLabel((string)$r['type_acte']),
        'beneficiaryId' => 'adh_' . $a['id'], 'beneficiaryName' => trim($a['prenom'] . ' ' . $a['nom']),
        'createdAt' => mIso($r['created_at']), 'submittedAt' => mIso($r['created_at']),
        'fields' => $fields, 'lines' => [], 'documents' => $documents, 'timeline' => $timeline,
        'documentRequests' => [], 'settlement' => $settlement,
        'rejectionReason' => $statut === 'rejete' ? ($r['commentaire_admin'] ?: null) : null,
    ];
}

function mDraftClaim(array $d, array $a): array
{
    $fields = json_decode($d['fields'] ?? 'null', true) ?: [];
    $beneficiary = mDraftBeneficiary($d, $a);
    unset($fields[MOBILE_CLAIM_BENEFICIARY_KEY]);
    $labels = [
        'invoiceNumber' => t('N° de facture', 'Invoice no.'), 'date' => t('Date', 'Date'), 'provider' => t('Prestataire', 'Provider'),
        'patient' => t('Patient', 'Patient'), 'act' => t('Acte', 'Service'), 'total' => t('Montant total', 'Total amount'),
    ];
    $uploads = json_decode($d['upload_ids'] ?? 'null', true) ?: [];
    return [
        'id' => 'd' . $d['id'], 'number' => null, 'status' => 'draft',
        'typeCode' => $d['type_acte'], 'typeLabel' => mClaimTypeLabel($d['type_acte']),
        'beneficiaryId' => 'adh_' . $beneficiary['id'], 'beneficiaryName' => trim($beneficiary['prenom'] . ' ' . $beneficiary['nom']),
        'createdAt' => mIso($d['created_at']), 'submittedAt' => null,
        'fields' => array_map(fn($k, $v) => ['key' => $k, 'label' => $labels[$k] ?? $k, 'value' => (string)$v, 'confidence' => null], array_keys($fields), $fields),
        'lines' => json_decode($d['lines'] ?? 'null', true) ?: [],
        'documents' => array_map(fn($u) => ['id' => 'upl_' . $u, 'kind' => 'receipt', 'fileName' => 'justificatif', 'createdAt' => mIso($d['created_at'])], $uploads),
        'timeline' => [['status' => 'draft', 'date' => mIso($d['created_at']), 'message' => null]],
        'documentRequests' => [], 'settlement' => null, 'rejectionReason' => null,
    ];
}

/** The member a claim draft is for: a dependant of an online contract (reserved key of the fields), else the author. */
function mDraftBeneficiary(array $d, array $a): array
{
    $fields = json_decode($d['fields'] ?? 'null', true) ?: [];
    $id = (int)($fields[MOBILE_CLAIM_BENEFICIARY_KEY] ?? 0);
    if ($id && $id !== (int)$a['id']) {
        $owners = mClaimOwners($a);
        if (isset($owners[$id])) return $owners[$id];
    }
    return $a;
}

/**
 * Providers have no stored coordinates yet: place them near their city centre, with a small stable offset
 * per provider so pins don't overlap. Flagged as approximate; the app routes by address, not by this point.
 */
function mApproximateLocation(array $p): ?array
{
    $cities = [
        'dakar' => [14.6928, -17.4467], 'pikine' => [14.7550, -17.3900], 'guediawaye' => [14.7833, -17.4000],
        'rufisque' => [14.7167, -17.2667], 'thies' => [14.7910, -16.9359], 'mbour' => [14.4200, -16.9640],
        'saint-louis' => [16.0326, -16.4818], 'kaolack' => [14.1652, -16.0726], 'ziguinchor' => [12.5641, -16.2640],
        'touba' => [14.8500, -15.8833], 'diourbel' => [14.6550, -16.2314], 'tambacounda' => [13.7707, -13.6673],
        'nouakchott' => [18.0735, -15.9582], 'nouadhibou' => [20.9310, -17.0347],
    ];
    $key = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', trim((string)$p['ville'])) ?: '');
    $key = str_replace(' ', '-', $key);
    if (!isset($cities[$key])) return null;
    $seed = crc32('prestataire-' . $p['id']);
    $dLat = (($seed & 0xFFFF) / 0xFFFF - 0.5) * 0.04;          // about ±2 km
    $dLng = ((($seed >> 16) & 0xFFFF) / 0xFFFF - 0.5) * 0.04;
    return [round($cities[$key][0] + $dLat, 5), round($cities[$key][1] + $dLng, 5)];
}

function mProviderType(string $type): string
{
    return match ($type) {
        'clinique' => 'clinic', 'hopital' => 'hospital', 'pharmacie' => 'pharmacy', 'laboratoire' => 'laboratory',
        'dentiste' => 'specialist', default => 'other',
    };
}

// ── Uploads ─────────────────────────────────────────────

function mUploadDir(string $sub): string
{
    $dir = basePath('storage/uploads/' . $sub);
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    return $dir;
}

function mUploadPath(string $id): string
{
    return mUploadDir('mobile-tmp') . '/' . $id . '.part';
}

/** A completed, unconsumed upload of the adherent, or an error. */
function mCompletedUpload(string $id, int $adherentId): array
{
    $stmt = db()->prepare('SELECT * FROM mobile_uploads WHERE id = ? AND adherent_id = ? AND consumed_at IS NULL');
    $stmt->execute([$id, $adherentId]);
    $upload = $stmt->fetch();
    if (!$upload || (int)$upload['received'] !== (int)$upload['size'] || !is_file(mUploadPath($id))) {
        mError(422, 'upload_missing', t('Fichier introuvable, veuillez réessayer.', 'File not found, please try again.'));
    }
    $mime = mime_content_type(mUploadPath($id)) ?: '';
    if (!in_array($mime, MOBILE_ALLOWED_MIME, true)) {
        mError(422, 'invalid_type', t('Type de fichier non autorisé (JPEG, PNG, PDF).', 'File type not allowed (JPEG, PNG, PDF).'));
    }
    $upload['detected_mime'] = $mime;
    return $upload;
}

function mConsumeUpload(string $id): void
{
    db()->prepare('UPDATE mobile_uploads SET consumed_at = NOW() WHERE id = ?')->execute([$id]);
}

/** Moves a completed upload into the reimbursement documents of a claim. */
function mAttachToRemboursement(array $upload, int $rembId): void
{
    $ext = $upload['detected_mime'] === 'application/pdf' ? 'pdf' : ($upload['detected_mime'] === 'image/png' ? 'png' : 'jpg');
    $stored = $rembId . '_' . time() . '_' . substr($upload['id'], 0, 8) . '.' . $ext;
    $dest = mUploadDir('remboursements') . '/' . $stored;
    if (!rename(mUploadPath($upload['id']), $dest)) {
        mError(500, 'storage_error', t("Le fichier n'a pas pu être enregistré.", 'The file could not be saved.'));
    }
    db()->prepare('INSERT INTO remboursement_documents (remboursement_id, nom_fichier, chemin, taille, type_mime) VALUES (?, ?, ?, ?, ?)')
        ->execute([$rembId, $upload['file_name'], 'remboursements/' . $stored, (int)$upload['size'], $upload['detected_mime']]);
    mConsumeUpload($upload['id']);
}

// ── Vault encryption (AES-256-GCM, key derived from MOBILE_SECRET) ───────────

// Same format and key as src/core/SecureFiles.php (also used for subscription documents and contract PDFs).

function mVaultKey(): string
{
    $key = SecureFiles::key();
    if ($key === null) {
        mError(503, 'vault_unavailable', t('Le dossier médical est momentanément indisponible.', 'The medical record is temporarily unavailable.'));
    }
    return $key;
}

function mEncrypt(string $plain): string
{
    mVaultKey();
    return SecureFiles::encrypt($plain);
}

function mDecrypt(string $blob): ?string
{
    mVaultKey();
    return SecureFiles::decrypt($blob);
}

// ── Text PDF (care network list, former test contracts) ──

/** A simple PDF: a title and plain lines, wrapped, on as many pages as needed (src/core/Pdf.php). */
function mPdf(string $title, array $lines): string
{
    return Pdf::simple($title, $lines);
}

// ── Router ──────────────────────────────────────────────

function mobileRoute(string $path, string $method): never
{
    $rel = trim(substr($path, strlen('/api/mobile/v1')), '/');
    $parts = $rel === '' ? [] : explode('/', $rel);
    $ids = [];
    $static = ['auth', 'otp', 'send', 'verify', 'login', 'register', 'refresh', 'logout', 'password', 'reset', 'legal', 'documents',
        'me', 'dashboard', 'card', 'qr-token', 'wallet-pass', 'photo', 'notification-preferences', 'deletion-request', 'products',
        'health-questionnaire', 'quotes', 'policies', 'conditions.pdf', 'termination-requests', 'dependents', 'requests',
        'payment-methods', 'payments', 'claim-types', 'claims', 'ocr', 'submit', 'vault', 'file', 'providers', 'network.pdf',
        'notifications', 'read-all', 'read', 'devices', 'uploads', 'feedback', 'assistant', 'messages', 'checkout',
        'subscription', 'questionnaire', 'application', 'cancel', 'invoice.pdf', 'prescriptions', 'teleconsultations'];
    $template = implode('/', array_map(function ($part) use ($static, &$ids) {
        if (in_array($part, $static, true)) return $part;
        $ids[] = $part;
        return ':id';
    }, $parts));

    try {
        // All mobile timestamps are UTC (the app converts to the device time zone).
        db()->exec("SET time_zone = '+00:00'");
        mobileDispatch("$method $template", $ids);
    } catch (PDOException $e) {
        error_log('mobile api: ' . $e->getMessage());
        mError(500, 'server_error', t('Le service est momentanément indisponible. Veuillez réessayer.', 'The service is temporarily unavailable. Please try again.'));
    }
    mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
}

function mobileDispatch(string $route, array $ids): void
{
    switch ($route) {
        // ── Auth ──
        case 'POST auth/login':
            if (mRateLimited()) {
                mError(429, 'too_many_attempts', t('Trop de tentatives. Réessayez dans 15 minutes.', 'Too many attempts. Try again in 15 minutes.'));
            }
            $in = mBody();
            $identifier = trim((string)($in['identifier'] ?? $in['phone'] ?? ''));
            if (str_contains($identifier, '@')) $identifier = strtolower($identifier);
            $password = (string)($in['password'] ?? '');
            if ($identifier === '' || $password === '') {
                if (!empty($in['verificationToken'])) mNotAvailable();
                mError(422, 'missing_credentials', t('Identifiant et mot de passe requis.', 'Username and password are required.'));
            }
            $stmt = db()->prepare("SELECT * FROM adherents WHERE login = ? AND login IS NOT NULL AND statut <> 'inactif' LIMIT 1");
            $stmt->execute([$identifier]);
            $adherent = $stmt->fetch();
            if (!$adherent || !$adherent['password_hash'] || !password_verify($password, $adherent['password_hash'])) {
                db()->prepare('INSERT INTO login_attempts (ip_address) VALUES (?)')->execute([mClientIp()]);
                mError(401, 'invalid_credentials', t('Identifiant ou mot de passe incorrect.', 'Incorrect username or password.'));
            }
            mJson(['tokens' => mIssueTokens((int)$adherent['id']), 'user' => mMe(mMemberRow((int)$adherent['id']))]);

        case 'POST auth/refresh':
            $token = (string)(mBody()['refreshToken'] ?? '');
            $stmt = db()->prepare('SELECT * FROM mobile_tokens WHERE refresh_hash = ?');
            $stmt->execute([hash('sha256', $token)]);
            $row = $stmt->fetch();
            if (!$row || $row['revoked_at'] || strtotime($row['refresh_expires_at']) < time()) {
                if ($row && $row['revoked_at']) {
                    // Reuse of a rotated refresh token: revoke every session of this member.
                    db()->prepare('UPDATE mobile_tokens SET revoked_at = NOW() WHERE adherent_id = ? AND revoked_at IS NULL')->execute([$row['adherent_id']]);
                }
                mError(401, 'invalid_refresh', t('Session expirée.', 'Session expired.'));
            }
            db()->prepare('UPDATE mobile_tokens SET revoked_at = NOW() WHERE id = ?')->execute([$row['id']]);
            mJson(mIssueTokens((int)$row['adherent_id']));

        case 'POST auth/logout':
            $token = (string)(mBody()['refreshToken'] ?? '');
            db()->prepare('UPDATE mobile_tokens SET revoked_at = NOW() WHERE refresh_hash = ? AND revoked_at IS NULL')->execute([hash('sha256', $token)]);
            mEmpty();

        // Online-subscription applicant account (e-mail + password, no SMS code): DESIGN §5.1.
        case 'POST auth/register':
            $id = subRegister(mBody());
            mJson(['tokens' => mIssueTokens($id), 'user' => mMe(mMemberRow($id))], 201);

        case 'POST auth/otp/send':
        case 'POST auth/otp/verify':
        case 'POST auth/password/reset':
            mNotAvailable();

        case 'GET legal/documents':
            mJson([]);

        // ── Profile ──
        case 'GET me':
            mJson(mMe(mAuth()));

        case 'PATCH me':
            $a = mAuth();
            $in = mBody();
            // Online members (profile.edit) edit their e-mail, address and city; company-plan contacts stay with the employer.
            if (subIsOnline($a) && subInstalled()) subUpdateContacts($a, $in);
            if (isset($in['preferredLanguage']) && in_array($in['preferredLanguage'], ['fr', 'en'], true)) {
                db()->prepare('INSERT INTO mobile_preferences (adherent_id, language) VALUES (?, ?) ON DUPLICATE KEY UPDATE language = VALUES(language)')
                    ->execute([$a['id'], $in['preferredLanguage']]);
            }
            mJson(mMe(mMemberRow((int)$a['id'])));

        case 'POST me/password':
            $a = mAuth();
            $in = mBody();
            $new = (string)($in['newPassword'] ?? '');
            if (!password_verify((string)($in['currentPassword'] ?? ''), (string)$a['password_hash'])) {
                mError(422, 'invalid_password', t('Le mot de passe actuel est incorrect.', 'The current password is incorrect.'),
                    ['currentPassword' => t('Mot de passe incorrect.', 'Incorrect password.')]);
            }
            if (mb_strlen($new) < 8) {
                mError(422, 'weak_password', t('8 caractères minimum.', 'At least 8 characters.'), ['newPassword' => t('8 caractères minimum.', 'At least 8 characters.')]);
            }
            db()->prepare('UPDATE adherents SET password_hash = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_BCRYPT), $a['id']]);
            mEmpty();

        case 'GET me/notification-preferences':
            $a = mAuth();
            $stmt = db()->prepare('SELECT notifications FROM mobile_preferences WHERE adherent_id = ?');
            $stmt->execute([$a['id']]);
            $saved = json_decode((string)$stmt->fetchColumn(), true);
            mJson($saved ?: ['categories' => [
                ['id' => 'claims', 'label' => t('Remboursements', 'Reimbursements'), 'push' => true, 'sms' => false, 'email' => false],
                ['id' => 'contract', 'label' => t('Contrat', 'Policy'), 'push' => true, 'sms' => false, 'email' => false],
            ]]);

        case 'PUT me/notification-preferences':
            $a = mAuth();
            $in = mBody();
            if (!isset($in['categories']) || !is_array($in['categories'])) mError(400, 'bad_request', t('Requête invalide.', 'Invalid request.'));
            db()->prepare('INSERT INTO mobile_preferences (adherent_id, notifications) VALUES (?, ?) ON DUPLICATE KEY UPDATE notifications = VALUES(notifications)')
                ->execute([$a['id'], json_encode($in, JSON_UNESCAPED_UNICODE)]);
            mJson($in);

        case 'POST me/deletion-request':
            $a = mAuth();
            db()->prepare('INSERT INTO mobile_deletion_requests (adherent_id, reason) VALUES (?, ?)')->execute([$a['id'], (string)(mBody()['reason'] ?? '')]);
            mJson(mStatus('requested', 'Demande enregistrée — votre gestionnaire vous contactera', 'Request recorded — your account manager will contact you'));

        case 'PUT me/photo':
            mNotAvailable();

        // ── Dashboard & card ──
        case 'GET me/dashboard':
            $a = mAuth();
            $online = subIsOnline($a);
            $cover = mCover($a);
            $owners = mClaimOwners($a);
            $in = implode(',', array_fill(0, count($owners), '?'));
            $stmt = db()->prepare("SELECT * FROM remboursements WHERE adherent_id IN ($in) ORDER BY created_at DESC LIMIT 3");
            $stmt->execute(array_keys($owners));
            $alerts = [];
            // Online applicants stay "suspendu" until their contract is activated: not a suspension of cover.
            if ($a['statut'] === 'suspendu' && (!$online || $cover)) {
                $alerts[] = ['level' => 'warning', 'text' => t('Votre couverture est suspendue. Contactez votre gestionnaire.', 'Your coverage is suspended. Please contact your account manager.')];
            }
            mJson([
                'fullName' => trim($a['prenom'] . ' ' . $a['nom']),
                'memberNumber' => $online && $cover ? $a['matricule'] : null,
                'policy' => $online ? ($cover ? subPolicySummary($cover) : null) : mPolicySummary($a),
                'limits' => $online ? ($cover ? subLimits($a, $cover) : null) : mLimits($a),
                'dependents' => $online && $cover ? array_map(fn($d) => [
                    'id' => 'adh_' . $d['id'], 'fullName' => trim($d['prenom'] . ' ' . $d['nom']),
                    'relationLabel' => SubSupport::relationLabel((string)$d['relation'], mLang()), 'status' => mMemberStatus($d['statut']),
                ], subDependants($a, $cover)) : [],
                'recentClaims' => array_map(fn($r) => mClaimSummary($r, $owners[(int)$r['adherent_id']] ?? $a), $stmt->fetchAll()),
                'unreadNotifications' => $online ? subUnreadNotifications($a) : 0,
                'alerts' => $alerts,
            ]);

        case 'GET me/card':
            $a = mAuth();
            mRequireCover($a);
            $cover = mCover($a);
            if ($cover) mJson(['beneficiaries' => subCardBeneficiaries($a, $cover)]);
            mJson(['beneficiaries' => [[
                'id' => 'adh_' . $a['id'],
                'fullName' => trim($a['prenom'] . ' ' . $a['nom']),
                'relationLabel' => t('Assuré(e) principal(e)', 'Main policyholder'),
                'memberNumber' => $a['matricule'],
                'policyNumber' => $cover ? $cover['number'] : ($a['entreprise_nom'] ?: ''),
                'insurerName' => orgDisplayName((string)($a['org_name'] ?? '')) ?: brand('name'),
                'formulaName' => $cover ? subPolicySummary($cover)['formulaName'] : ($a['entreprise_nom'] ?: ''),
                'coverageRate' => $cover ? (int)$cover['coverage_rate'] : (int)round((float)($a['taux_prise_en_charge'] ?? 0)),
                'validUntil' => $cover ? $cover['end_date'] : date('Y-12-31'),
                'photoURL' => null,
                'status' => mMemberStatus($a['statut']),
                'birthDate' => mDay($a['date_naissance']),
            ]]]);

        case 'GET me/card/qr-token':
            $a = mAuth();
            mRequireCover($a);
            $token = 'IK1.' . rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
            $expires = time() + MOBILE_QR_TTL;
            db()->prepare('DELETE FROM mobile_qr_tokens WHERE expires_at < NOW() - INTERVAL 1 DAY')->execute();
            db()->prepare('INSERT INTO mobile_qr_tokens (adherent_id, token_hash, expires_at) VALUES (?, ?, FROM_UNIXTIME(?))')
                ->execute([$a['id'], hash('sha256', $token), $expires]);
            mJson(['token' => $token, 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires)]);

        case 'GET me/card/wallet-pass':
            $a = mAuth();
            mRequireCover($a);
            require_once basePath('src/core/AppleWallet.php');
            try {
                $pkpass = (new AppleWallet())->generate($a);
            } catch (Throwable $e) {
                error_log('mobile wallet: ' . $e->getMessage());
                mError(503, 'wallet_unavailable', t("La carte Wallet n'est pas disponible pour le moment.", 'The Wallet card is not available right now.'));
            }
            header('Content-Type: application/vnd.apple.pkpass');
            header('Cache-Control: no-store');
            echo $pkpass;
            exit;

        // ── Contract ──
        case 'GET policies/:id':
            $a = mAuth();
            if (subIsOnline($a)) mJson(subPolicyDetail($a, subPolicyFor($a, $ids[0])));
            if ($ids[0] !== 'ent_' . (int)$a['entreprise_id']) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
            $stmt = db()->prepare('SELECT * FROM baremes WHERE entreprise_id = ? AND org_id = ? AND is_active = 1 ORDER BY libelle');
            $stmt->execute([$a['entreprise_id'], $a['org_id']]);
            $period = fn($p) => match ($p) {
                'par_evenement' => t('par acte', 'per service'),
                'par_2_ans' => t('tous les 2 ans', 'every 2 years'),
                default => t('par an', 'per year'),
            };
            $guarantees = array_map(fn($b) => [
                'code' => (string)$b['type_acte'],
                'label' => $b['libelle'],
                'limitLabel' => $b['plafond_acte'] ? t('Plafond : ', 'Limit: ') . number_format((int)$b['plafond_acte'], 0, ',', ' ') . ' FCFA ' . $period($b['periode_plafond']) : null,
                'rateLabel' => (int)round((float)$b['taux_couverture']) . ' %',
                'description' => null,
            ], $stmt->fetchAll());
            mJson([
                'summary' => mPolicySummary($a),
                'insurerName' => orgDisplayName((string)($a['org_name'] ?? '')) ?: brand('name'),
                'premiumLabel' => null,
                'members' => [['id' => 'adh_' . $a['id'], 'fullName' => trim($a['prenom'] . ' ' . $a['nom']),
                    'relationLabel' => t('Assuré(e) principal(e)', 'Main policyholder'), 'birthDate' => mDay($a['date_naissance'])]],
                'guarantees' => $guarantees,
                'exclusions' => [], 'waitingPeriods' => [], 'deductibleLabel' => null,
                'renewal' => null, 'conditionsVersion' => null, 'pendingTermination' => null,
            ]);

        case 'GET policies/:id/conditions.pdf':
            $a = mAuth();
            if (subIsOnline($a)) {
                $pdf = subConditionsPdf($a, subPolicyFor($a, $ids[0]));
                header('Content-Type: application/pdf');
                header('Content-Disposition: inline; filename="conditions-particulieres.pdf"');
                header('Cache-Control: no-store');
                echo $pdf;
                exit;
            }
            mError(404, 'not_available', t('Les conditions particulières ne sont pas encore disponibles en ligne.', 'The policy conditions are not available online yet.'));

        case 'GET policies/:id/invoice.pdf':
            $a = mAuth();
            $pdf = subIsOnline($a) ? subInvoicePdf($a, subPolicyFor($a, $ids[0])) : null;
            if ($pdf === null) mError(404, 'not_found', t("La facture sera disponible après le paiement.", 'The invoice will be available after payment.'));
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="facture.pdf"');
            header('Cache-Control: no-store');
            echo $pdf;
            exit;

        case 'POST policies/:id/termination-requests':
            mAuth();
            mNotAvailable();

        // ── Online subscription (see subscription.php and docs/subscription/DESIGN.md §5) ──
        case 'GET products':
            mJson(subPublicProducts());

        case 'GET subscription/questionnaire':
            mJson(subPublicQuestionnaire());

        case 'GET subscription/application':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subApplicationGet($a));

        case 'PUT subscription/application':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subApplicationSave($a, mBody()));

        case 'POST subscription/application/documents':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subApplicationAttach($a, mBody()), 201);

        case 'DELETE subscription/application/documents/:id':
            $a = mAuth();
            subRequireOnline($a);
            subApplicationDetach($a, $ids[0]);
            mEmpty();

        case 'POST subscription/application/submit':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subApplicationSubmit($a, mBody()));

        case 'POST subscription/application/cancel':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subApplicationCancel($a));

        case 'GET health-questionnaire':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subQuestionnaire());

        // Former test journey: a contract now exists only after staff approval of an application.
        case 'POST quotes':
        case 'POST policies':
            subAppUpdateRequired();

        case 'GET payment-methods':
            $a = mAuth();
            mJson(subIsOnline($a) ? subPaymentMethods() : []);

        case 'POST payments':
            $a = mAuth();
            subRequireOnline($a);
            mJson(subCreatePayment($a, mBody()), 201);

        case 'GET payments':
            $a = mAuth();
            mJson(subIsOnline($a) ? subPayments($a) : []);

        case 'GET payments/:id':
            $a = mAuth();
            $payment = str_starts_with($ids[0], 'pay_') ? subPayment((int)substr($ids[0], 4), (int)$a['id']) : null;
            if (!$payment) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
            mJson(subPaymentJson($payment));

        // Hosted test payment page: opened in a browser sheet, authenticated by the one-time token of the link.
        case 'GET payments/:id/checkout':
            subCheckoutPage($ids[0]);

        case 'POST payments/:id/checkout':
            subCheckoutSubmit($ids[0]);

        case 'POST dependents/requests':
        case 'DELETE dependents/:id':
            mAuth();
            mNotAvailable();

        case 'GET dependents':
            $a = mAuth();
            if (subIsOnline($a)) mJson(subDependentsResponse($a));
            mJson(['dependents' => [], 'requests' => [], 'canRequestChanges' => false,
                'info' => t('Les ayants droit sont gérés par votre souscripteur.', 'Dependants are managed by your policyholder organisation.')]);

        // ── Claims ──
        case 'GET claim-types':
            mAuth();
            mJson(array_map(fn($t) => $t + ['requiredDocuments' => [t('Facture ou reçu', 'Invoice or receipt')]], mClaimTypes()));

        case 'GET claims':
            $a = mAuth();
            $owners = mClaimOwners($a);
            $in = implode(',', array_fill(0, count($owners), '?'));
            $stmt = db()->prepare("SELECT * FROM remboursements WHERE adherent_id IN ($in) ORDER BY created_at DESC");
            $stmt->execute(array_keys($owners));
            mJson(array_map(fn($r) => mClaimSummary($r, $owners[(int)$r['adherent_id']] ?? $a), $stmt->fetchAll()));

        case 'POST claims':
            $a = mAuth();
            mRequireCover($a);
            $in = mBody();
            $type = (string)($in['typeCode'] ?? '');
            if (!in_array($type, array_column(mClaimTypes(), 'code'), true)) mError(422, 'invalid_type', t("Type d'acte invalide.", 'Invalid type of care.'));
            // Online contracts: the dependants created at activation can claim too (beneficiaryId adh_<id>).
            $beneficiary = null;
            foreach (mClaimOwners($a) as $ownerId => $owner) {
                if (($in['beneficiaryId'] ?? '') === 'adh_' . $ownerId) $beneficiary = $ownerId;
            }
            if ($beneficiary === null) {
                mError(403, 'forbidden', t('Vous ne pouvez pas déclarer pour ce bénéficiaire.', 'You cannot submit a claim for this beneficiary.'));
            }
            // The draft belongs to the principal; the beneficiary is kept in a reserved key of the draft fields.
            $draftFields = $beneficiary !== (int)$a['id'] ? json_encode([MOBILE_CLAIM_BENEFICIARY_KEY => (string)$beneficiary]) : null;
            db()->prepare('INSERT INTO mobile_claim_drafts (adherent_id, type_acte, `fields`) VALUES (?, ?, ?)')->execute([$a['id'], $type, $draftFields]);
            $stmt = db()->prepare('SELECT * FROM mobile_claim_drafts WHERE id = ?');
            $stmt->execute([db()->lastInsertId()]);
            mJson(mDraftClaim($stmt->fetch(), $a), 201);

        case 'GET claims/:id':
        case 'PATCH claims/:id':
        case 'POST claims/:id/documents':
        case 'GET claims/:id/ocr':
        case 'POST claims/:id/submit':
            mobileClaim(substr($route, 0, strpos($route, ' ')), $route, $ids[0], mAuth());

        // ── Vault ──
        case 'GET vault/documents':
            $a = mAuth();
            $category = $_GET['category'] ?? null;
            $sql = 'SELECT * FROM mobile_vault_documents WHERE adherent_id = ?' . ($category ? ' AND category = ?' : '') . ' ORDER BY created_at DESC';
            $stmt = db()->prepare($sql);
            $stmt->execute($category ? [$a['id'], $category] : [$a['id']]);
            mJson(array_map(fn($d) => [
                'id' => 'v' . $d['id'], 'category' => $d['category'], 'title' => $d['title'], 'fileName' => $d['file_name'],
                'mimeType' => $d['mime_type'], 'size' => (int)$d['size'], 'createdAt' => mIso($d['created_at']),
                'beneficiaryName' => trim($a['prenom'] . ' ' . $a['nom']),
            ], $stmt->fetchAll()));

        case 'POST vault/documents':
            $a = mAuth();
            $in = mBody();
            $category = (string)($in['category'] ?? '');
            $title = trim((string)($in['title'] ?? ''));
            if (!in_array($category, ['prescription', 'lab_result', 'imaging', 'vaccine'], true) || $title === '') {
                mError(422, 'invalid_document', t('Titre et catégorie requis.', 'Title and category are required.'));
            }
            $upload = mCompletedUpload((string)($in['uploadId'] ?? ''), (int)$a['id']);
            $relative = 'coffre/' . $a['id'] . '_' . bin2hex(random_bytes(8)) . '.bin';
            mUploadDir('coffre');
            file_put_contents(basePath('storage/uploads/' . $relative), mEncrypt((string)file_get_contents(mUploadPath($upload['id']))));
            @unlink(mUploadPath($upload['id']));
            mConsumeUpload($upload['id']);
            db()->prepare('INSERT INTO mobile_vault_documents (adherent_id, category, title, file_name, mime_type, size, path) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$a['id'], $category, mb_substr($title, 0, 255), $upload['file_name'], $upload['detected_mime'], (int)$upload['size'], $relative]);
            $id = (int)db()->lastInsertId();
            mJson(['id' => 'v' . $id, 'category' => $category, 'title' => $title, 'fileName' => $upload['file_name'], 'mimeType' => $upload['detected_mime'],
                'size' => (int)$upload['size'], 'createdAt' => gmdate('Y-m-d\TH:i:s\Z'), 'beneficiaryName' => trim($a['prenom'] . ' ' . $a['nom'])], 201);

        case 'GET vault/documents/:id/file':
        case 'DELETE vault/documents/:id':
            $a = mAuth();
            $stmt = db()->prepare('SELECT * FROM mobile_vault_documents WHERE id = ? AND adherent_id = ?');
            $stmt->execute([(int)ltrim($ids[0], 'v'), $a['id']]);
            $doc = $stmt->fetch();
            if (!$doc) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
            $file = basePath('storage/uploads/' . $doc['path']);
            if (str_starts_with($route, 'DELETE')) {
                @unlink($file);
                db()->prepare('DELETE FROM mobile_vault_documents WHERE id = ?')->execute([$doc['id']]);
                mEmpty();
            }
            $plain = is_file($file) ? mDecrypt((string)file_get_contents($file)) : null;
            if ($plain === null) mError(500, 'storage_error', t('Le document est illisible.', 'The document cannot be read.'));
            header('Content-Type: ' . $doc['mime_type']);
            header('Cache-Control: no-store');
            echo $plain;
            exit;

        // ── Care network ──
        case 'GET providers':
        case 'GET providers/network.pdf':
            $a = mAuth();
            $where = ["org_id = ?", "statut = 'agree'"];
            $params = [$a['org_id']];
            $typeMap = ['clinic' => ['clinique'], 'hospital' => ['hopital'], 'pharmacy' => ['pharmacie'], 'laboratory' => ['laboratoire'],
                'specialist' => ['dentiste'], 'other' => ['centre_imagerie']];
            if (!empty($_GET['type'])) {
                $types = $typeMap[$_GET['type']] ?? ['__none__'];
                $where[] = 'type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
                array_push($params, ...$types);
            }
            if (!empty($_GET['q'])) {
                $where[] = '(nom LIKE ? OR ville LIKE ? OR specialites LIKE ?)';
                $like = '%' . $_GET['q'] . '%';
                array_push($params, $like, $like, $like);
            }
            $stmt = db()->prepare('SELECT * FROM prestataires WHERE ' . implode(' AND ', $where) . ' ORDER BY nom');
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            if (str_ends_with($route, 'network.pdf')) {
                $lines = [];
                foreach ($rows as $p) {
                    $lines[] = $p['nom'] . ' — ' . $p['ville'] . ($p['telephone'] ? ' — ' . $p['telephone'] : '');
                    if ($p['adresse']) $lines[] = '    ' . preg_replace('/\s+/', ' ', $p['adresse']);
                }
                header('Content-Type: application/pdf');
                header('Cache-Control: no-store');
                echo mPdf(t('Réseau de soins conventionné', 'Contracted care network'), $lines);
                exit;
            }
            $lat = isset($_GET['lat']) ? (float)$_GET['lat'] : null;
            $lng = isset($_GET['lng']) ? (float)$_GET['lng'] : null;
            $radius = isset($_GET['radius']) ? (float)$_GET['radius'] * 1000 : null;
            $providers = [];
            foreach ($rows as $p) {
                $location = mApproximateLocation($p);
                $distance = null;
                if ($location && $lat !== null && $lng !== null) {
                    $dLat = deg2rad($location[0] - $lat);
                    $dLng = deg2rad($location[1] - $lng);
                    $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad($location[0])) * sin($dLng / 2) ** 2;
                    $distance = (int)(6371000 * 2 * atan2(sqrt($h), sqrt(1 - $h)));
                    if ($radius !== null && $distance > $radius) continue;
                }
                $providers[] = [
                    'id' => 'p' . $p['id'], 'name' => $p['nom'], 'type' => mProviderType((string)$p['type']),
                    'specialty' => $p['specialites'] ?: null, 'address' => preg_replace('/\s+/', ' ', (string)$p['adresse']),
                    'city' => (string)$p['ville'], 'phone' => $p['telephone'] ?: null,
                    'latitude' => $location[0] ?? null, 'longitude' => $location[1] ?? null, 'locationApproximate' => $location !== null,
                    'distanceMeters' => $distance, 'tiersPayant' => true, 'openingHours' => null,
                ];
            }
            if ($lat !== null) usort($providers, fn($x, $y) => ($x['distanceMeters'] ?? PHP_INT_MAX) <=> ($y['distanceMeters'] ?? PHP_INT_MAX));
            mJson(['providers' => $providers]);

        // ── Notifications & devices ──
        case 'GET notifications':
            $a = mAuth();
            mJson(subIsOnline($a) ? subNotifications($a) : ['notifications' => [], 'unreadCount' => 0]);

        case 'POST notifications/read-all':
        case 'POST notifications/:id/read':
            $a = mAuth();
            if (subIsOnline($a)) subMarkNotificationsRead($a, $route === 'POST notifications/read-all' ? null : $ids[0]);
            mEmpty();

        case 'POST devices':
            $a = mAuth();
            $in = mBody();
            $token = substr((string)($in['token'] ?? ''), 0, 255);
            if ($token === '') mError(400, 'bad_request', t('Requête invalide.', 'Invalid request.'));
            db()->prepare('INSERT INTO mobile_devices (adherent_id, token, platform, locale, app_version) VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE adherent_id = VALUES(adherent_id), locale = VALUES(locale), app_version = VALUES(app_version)')
                ->execute([$a['id'], $token, substr((string)($in['platform'] ?? 'ios'), 0, 20), substr((string)($in['locale'] ?? ''), 0, 20), substr((string)($in['appVersion'] ?? ''), 0, 20)]);
            mEmpty();

        // ── Prescriptions and teleconsultations (member portal tabs, see care.php) ──
        case 'GET prescriptions':
            $a = mAuth();
            mRequireCover($a);
            require_once __DIR__ . '/care.php';
            mJson(['prescriptions' => carePrescriptions($a)]);

        case 'GET teleconsultations':
            $a = mAuth();
            mRequireCover($a);
            require_once __DIR__ . '/care.php';
            mJson(['teleconsultations' => careTeleconsultations($a)]);

        // ── Feedback and assistant ──
        case 'POST feedback':
            $a = mAuth();
            $in = mBody();
            $category = (string)($in['category'] ?? '');
            $message = trim((string)($in['message'] ?? ''));
            $errors = [];
            if (!in_array($category, MOBILE_FEEDBACK_CATEGORIES, true)) $errors['category'] = t('Choisissez un type de message.', 'Choose a message type.');
            if (mb_strlen($message) < 5) $errors['message'] = t('Décrivez votre message en quelques mots.', 'Describe your message in a few words.');
            if (mb_strlen($message) > 4000) $errors['message'] = t('Message trop long (4 000 caractères maximum).', 'Message too long (4,000 characters maximum).');
            if ($errors) mError(422, 'invalid_feedback', reset($errors), $errors);
            $stmt = db()->prepare('SELECT COUNT(*) FROM mobile_feedback WHERE adherent_id = ? AND created_at > (NOW() - INTERVAL 1 DAY)');
            $stmt->execute([$a['id']]);
            if ((int)$stmt->fetchColumn() >= 20) {
                mError(429, 'too_many_requests', t('Vous avez envoyé beaucoup de messages. Réessayez demain.', 'You have sent a lot of messages. Try again tomorrow.'));
            }
            $text = fn(string $key, int $max) => mb_substr(trim((string)($in[$key] ?? '')), 0, $max) ?: null;
            db()->prepare('INSERT INTO mobile_feedback (org_id, adherent_id, category, message, platform, app_version, os_version, device_model, locale)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$a['org_id'], $a['id'], $category, $message, $text('platform', 20), $text('appVersion', 40), $text('osVersion', 40), $text('deviceModel', 60), $text('locale', 20)]);
            mJson(['id' => 'fbk_' . (int)db()->lastInsertId(), 'status' => mStatus('received', 'Reçu', 'Received'), 'createdAt' => gmdate('Y-m-d\TH:i:s\Z')], 201);

        case 'GET assistant':
            mAuth();
            require_once __DIR__ . '/assistant.php';
            mJson(assistantInfo());

        case 'POST assistant/messages':
            $a = mAuth();
            require_once __DIR__ . '/assistant.php';
            assistantReply($a, mBody());

        // ── Resumable uploads ──
        case 'POST uploads':
            $a = mAuth();
            $in = mBody();
            $size = (int)($in['size'] ?? 0);
            if ($size <= 0 || $size > MOBILE_UPLOAD_MAX) mError(413, 'too_large', t('Le fichier dépasse 10 Mo.', 'The file exceeds 10 MB.'));
            if (!in_array($in['mimeType'] ?? '', MOBILE_ALLOWED_MIME, true)) {
                mError(422, 'invalid_type', t('Type de fichier non autorisé (JPEG, PNG, PDF).', 'File type not allowed (JPEG, PNG, PDF).'));
            }
            $id = bin2hex(random_bytes(16));
            db()->prepare('INSERT INTO mobile_uploads (id, adherent_id, file_name, mime_type, size, purpose) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$id, $a['id'], mb_substr(basename((string)($in['fileName'] ?? 'document')), 0, 255), $in['mimeType'], $size, substr((string)($in['purpose'] ?? ''), 0, 50)]);
            touch(mUploadPath($id));
            mJson(['uploadId' => $id, 'chunkSize' => MOBILE_CHUNK_SIZE, 'offset' => 0], 201);

        case 'GET uploads/:id':
        case 'PATCH uploads/:id':
            $a = mAuth();
            $stmt = db()->prepare('SELECT * FROM mobile_uploads WHERE id = ? AND adherent_id = ? AND consumed_at IS NULL');
            $stmt->execute([preg_replace('/[^a-f0-9]/', '', $ids[0]), $a['id']]);
            $upload = $stmt->fetch();
            if (!$upload) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
            $path = mUploadPath($upload['id']);
            clearstatcache();
            $received = is_file($path) ? filesize($path) : 0;
            if (str_starts_with($route, 'PATCH')) {
                $offset = (int)($_SERVER['HTTP_UPLOAD_OFFSET'] ?? -1);
                if ($offset !== $received) {
                    mError(409, 'offset_mismatch', t('Reprise du téléversement…', 'Resuming upload…'));
                }
                $chunk = file_get_contents('php://input') ?: '';
                if ($received + strlen($chunk) > (int)$upload['size']) mError(413, 'too_large', t('Fichier trop volumineux.', 'File too large.'));
                file_put_contents($path, $chunk, FILE_APPEND | LOCK_EX);
                $received += strlen($chunk);
                db()->prepare('UPDATE mobile_uploads SET received = ? WHERE id = ?')->execute([$received, $upload['id']]);
            }
            mJson(['uploadId' => $upload['id'], 'chunkSize' => MOBILE_CHUNK_SIZE, 'offset' => $received]);
    }
}

/** Claim operations: drafts ("d<id>", app-side wizard) and submitted reimbursements ("r<id>"). */
function mobileClaim(string $method, string $route, string $claimId, array $a): never
{
    if (str_starts_with($claimId, 'r')) {
        $owners = mClaimOwners($a);
        $in = implode(',', array_fill(0, count($owners), '?'));
        $stmt = db()->prepare("SELECT * FROM remboursements WHERE id = ? AND adherent_id IN ($in)");
        $stmt->execute([(int)substr($claimId, 1), ...array_keys($owners)]);
        $remb = $stmt->fetch();
        if (!$remb) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
        if ($route === 'GET claims/:id' || $route === 'POST claims/:id/submit') mJson(mClaim($remb, $owners[(int)$remb['adherent_id']] ?? $a));
        if ($route === 'POST claims/:id/documents') {
            $upload = mCompletedUpload((string)(mBody()['uploadId'] ?? ''), (int)$a['id']);
            mAttachToRemboursement($upload, (int)$remb['id']);
            mJson(['id' => 'doc_new', 'kind' => 'additional', 'fileName' => $upload['file_name'], 'createdAt' => gmdate('Y-m-d\TH:i:s\Z')], 201);
        }
        mError(409, 'not_editable', t('Ce sinistre ne peut plus être modifié.', 'This claim can no longer be changed.'));
    }

    $stmt = db()->prepare('SELECT * FROM mobile_claim_drafts WHERE id = ? AND adherent_id = ?');
    $stmt->execute([(int)substr($claimId, 1), $a['id']]);
    $draft = $stmt->fetch();
    if (!$draft) mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));

    switch ($route) {
        case 'GET claims/:id':
            mJson(mDraftClaim($draft, $a));

        case 'GET claims/:id/ocr':
            // No server OCR on this platform yet: the app switches to manual entry.
            mJson(['state' => 'failed', 'progress' => null, 'fields' => [], 'lines' => [], 'reviewThreshold' => 0.85,
                'message' => t('Lecture automatique indisponible : saisissez les informations.', 'Automatic reading unavailable: please enter the details.')]);

        case 'POST claims/:id/documents':
            $upload = mCompletedUpload((string)(mBody()['uploadId'] ?? ''), (int)$a['id']);
            $uploads = json_decode($draft['upload_ids'] ?? 'null', true) ?: [];
            if (count($uploads) >= 10) mError(422, 'too_many_files', t('Maximum 10 fichiers par demande.', 'Maximum 10 files per claim.'));
            $uploads[] = $upload['id'];
            db()->prepare('UPDATE mobile_claim_drafts SET upload_ids = ? WHERE id = ?')->execute([json_encode($uploads), $draft['id']]);
            mJson(['id' => 'upl_' . $upload['id'], 'kind' => 'receipt', 'fileName' => $upload['file_name'], 'createdAt' => gmdate('Y-m-d\TH:i:s\Z')], 201);

        case 'PATCH claims/:id':
            $in = mBody();
            $fields = array_map('strval', array_filter((array)($in['fields'] ?? []), 'is_scalar'));
            unset($fields[MOBILE_CLAIM_BENEFICIARY_KEY]);
            $beneficiary = mDraftBeneficiary($draft, $a);
            if ((int)$beneficiary['id'] !== (int)$a['id']) $fields[MOBILE_CLAIM_BENEFICIARY_KEY] = (string)$beneficiary['id'];
            db()->prepare('UPDATE mobile_claim_drafts SET `fields` = ?, `lines` = ? WHERE id = ?')
                ->execute([json_encode($fields, JSON_UNESCAPED_UNICODE), json_encode(array_values((array)($in['lines'] ?? [])), JSON_UNESCAPED_UNICODE), $draft['id']]);
            $stmt = db()->prepare('SELECT * FROM mobile_claim_drafts WHERE id = ?');
            $stmt->execute([$draft['id']]);
            mJson(mDraftClaim($stmt->fetch(), $a));

        case 'POST claims/:id/submit':
            $beneficiary = mDraftBeneficiary($draft, $a);
            $fields = json_decode($draft['fields'] ?? 'null', true) ?: [];
            unset($fields[MOBILE_CLAIM_BENEFICIARY_KEY]);
            $lines = json_decode($draft['lines'] ?? 'null', true) ?: [];
            $uploads = json_decode($draft['upload_ids'] ?? 'null', true) ?: [];
            $amount = (int)preg_replace('/\D+/', '', (string)($fields['total'] ?? ''));
            $dateRaw = trim((string)($fields['date'] ?? ''));
            $date = null;
            foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'd.m.Y'] as $format) {
                $parsed = DateTime::createFromFormat('!' . $format, $dateRaw);
                if ($parsed && $parsed->format($format) === $dateRaw) { $date = $parsed->format('Y-m-d'); break; }
            }
            $errors = [];
            if ($amount <= 0) $errors['total'] = t('Montant requis.', 'Amount required.');
            if (!$date || $date > date('Y-m-d')) $errors['date'] = t('Date des soins invalide (JJ/MM/AAAA).', 'Invalid date of care (DD/MM/YYYY).');
            if (!$uploads) $errors['documents'] = t('Ajoutez au moins un justificatif.', 'Add at least one supporting document.');
            if ($errors) mError(422, 'invalid_claim', reset($errors), $errors);

            $details = array_filter([
                !empty($fields['invoiceNumber']) ? t('Facture ', 'Invoice ') . $fields['invoiceNumber'] : null,
                !empty($fields['provider']) ? t('Prestataire : ', 'Provider: ') . $fields['provider'] : null,
                !empty($fields['patient']) ? t('Patient : ', 'Patient: ') . $fields['patient'] : null,
                !empty($fields['act']) ? $fields['act'] : null,
            ]);
            foreach ($lines as $line) {
                if (!empty($line['label'])) $details[] = '- ' . $line['label'] . ' x' . ($line['quantity'] ?? '1') . (isset($line['amount']) && $line['amount'] !== '' ? ' = ' . $line['amount'] . ' FCFA' : '');
            }
            // Online contracts: a claim inside a waiting period is accepted but flagged for staff, on the first line
            // of the motif shown in the back-office (DESIGN §9).
            if (subIsOnline($a)) {
                $flag = subWaitingPeriodFlag((int)$beneficiary['id'], (string)$draft['type_acte'], $date, implode("\n", $details));
                if ($flag !== null) array_unshift($details, '[DÉLAI D\'ATTENTE] ' . $flag);
            }

            $pdo = db();
            $pdo->beginTransaction();
            $numero = generateNumero('RMB');
            $pdo->prepare("INSERT INTO remboursements (org_id, adherent_id, numero, type_acte, date_soins, montant, motif, statut) VALUES (?, ?, ?, ?, ?, ?, ?, 'soumis')")
                ->execute([$a['org_id'], $beneficiary['id'], $numero, $draft['type_acte'], $date, $amount, mb_substr(implode("\n", $details), 0, 5000)]);
            $rembId = (int)$pdo->lastInsertId();
            foreach ($uploads as $uploadId) {
                mAttachToRemboursement(mCompletedUpload((string)$uploadId, (int)$a['id']), $rembId);
            }
            $pdo->prepare('DELETE FROM mobile_claim_drafts WHERE id = ?')->execute([$draft['id']]);
            $pdo->commit();

            $stmt = db()->prepare('SELECT * FROM remboursements WHERE id = ?');
            $stmt->execute([$rembId]);
            mJson(mClaim($stmt->fetch(), $beneficiary));
    }
    mError(404, 'not_found', t('Élément introuvable.', 'Not found.'));
}
