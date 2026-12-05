<?php

require_once __DIR__ . '/TiersPayant.php';

/**
 * Teleconsultations of the Tiers payant portal (tables teleconsultations, teleconsultation_signaux of
 * database/012_platform_extensions.sql): a clinic or a hospital (PROVIDER_TYPES) schedules a video consultation with a
 * member, holds it with the built-in peer-to-peer video (WebRTC, public/js/teleconsultation.js) or an external meeting
 * link, then closes it (compte rendu, one prise en charge of type consultation, ordonnance).
 *
 *   numero TLC-XXXXXX (unambiguous alphabet), join_token = the member's link /visio/<64 hex>, room_id (32 hex, internal);
 *   window: from OUVERTURE_AVANT_MIN minutes before date_rdv until it ends, at the latest date_rdv + duree +
 *     FERMETURE_APRES_MIN minutes ("Lien expiré" afterwards; "expirée" is computed, not stored);
 *   statuses: planifiee → en_cours (the provider starts it) → terminee, or annulee / absent;
 *   signalling: short polling of teleconsultation_signaux (hello / offer / answer / candidate / bye / chat), strict roles
 *     (the provider offers, the member answers), each side reads the other side's messages only, payload ≤ PAYLOAD_MAX
 *     bytes, RATE_MAX posts per RATE_FENETRE seconds and side, nothing accepted outside the window; offers, answers and
 *     candidates are purged when it ends (the chat is kept).
 *
 * Times are PHP times of the site's time zone (config/app.php), never MySQL's NOW(): date_rdv, started_at and ended_at
 * are written by PHP. Every query is scoped by organization; callers check who is asking (provider of the row, member
 * of the row, or the join token).
 */
final class Teleconsultations
{
    /** Provider types that hold teleconsultations (prestataires.type). */
    public const PROVIDER_TYPES = ['clinique', 'hopital'];

    public const NUMERO_PREFIX = 'TLC-';
    /** No 0 / O, 1 / I / L (same alphabet as the ordonnances). */
    public const NUMERO_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const NUMERO_LENGTH = 6;

    /** Durations offered in the form (minutes); any whole value DUREE_MIN..DUREE_MAX is accepted. */
    public const DUREES = [15, 20, 30, 45, 60];
    public const DUREE_DEFAUT = 30;
    public const DUREE_MIN = 5;
    public const DUREE_MAX = 240;

    /** The link opens this many minutes before the appointment… */
    public const OUVERTURE_AVANT_MIN = 30;
    /** …and closes this many minutes after its planned end, unless it was ended before. */
    public const FERMETURE_APRES_MIN = 120;
    /** An appointment may be scheduled up to this many minutes in the past ("now") and this many days ahead. */
    public const PLANIFICATION_RETARD_MIN = 15;
    public const PLANIFICATION_MAX_JOURS = 365;

    public const MAX_MOTIF = 500;
    public const MAX_TEXTE = 255;
    public const MAX_LIEN = 500;
    public const MAX_COMPTE_RENDU = 20000;

    // ── Signalling ──────────────────────────────────────
    public const KINDS = ['hello', 'offer', 'answer', 'candidate', 'bye', 'chat'];
    /** Strict caller / callee roles: the provider offers, the member answers. */
    public const SENDER_KINDS = [
        'prestataire' => ['hello', 'offer', 'candidate', 'bye', 'chat'],
        'adherent' => ['hello', 'answer', 'candidate', 'bye', 'chat'],
    ];
    public const PAYLOAD_MAX = 65536;
    public const CHAT_MAX = 2000;
    public const SDP_MAX = 60000;
    public const CANDIDATES_MAX = 50;
    /** Posts allowed per side and teleconsultation within RATE_FENETRE seconds (then 429). */
    public const RATE_MAX = 20;
    public const RATE_FENETRE = 10;
    public const POLL_LIMIT = 200;
    public const CHAT_HISTORY = 100;
    /** Offers, answers, candidates, hello and bye older than this (seconds) are pruned: a page only needs the recent ones
     *  (it renegotiates with a hello), so storage stays small whatever a token holder sends. */
    public const SIGNAL_TTL = 120;
    /** Chat messages kept per teleconsultation (both sides); beyond, the chat is full (409). */
    public const CHAT_MAX_MESSAGES = 1000;

    public const STUN_DEFAUT = 'stun:stun.l.google.com:19302';

    public const STATUT_LABELS = [
        'planifiee' => 'Planifiée', 'en_cours' => 'En cours', 'terminee' => 'Terminée', 'annulee' => 'Annulée',
        'absent' => 'Patient absent', 'expiree' => 'Expirée',
    ];
    /** Existing badge classes of the layout (no new CSS). */
    public const STATUT_BADGES = [
        'planifiee' => 'badge-reglee', 'en_cours' => 'badge-partiel', 'terminee' => 'badge-approuvee', 'annulee' => 'badge-rejetee',
        'absent' => 'badge-facturee', 'expiree' => 'badge-inactif',
    ];
    public const ENDED = ['terminee', 'annulee', 'absent'];

    public const FLAG_TELECONSULTATION = '[TÉLÉCONSULTATION]';

    // ── Values ──────────────────────────────────────────

    public static function canHold(?string $type): bool
    {
        return in_array((string)$type, self::PROVIDER_TYPES, true);
    }

    public static function newNumero(): string
    {
        $out = '';
        $max = strlen(self::NUMERO_ALPHABET) - 1;
        for ($i = 0; $i < self::NUMERO_LENGTH; $i++) $out .= self::NUMERO_ALPHABET[random_int(0, $max)];
        return self::NUMERO_PREFIX . $out;
    }

    /** The member's join token: 64 hex characters (256 random bits). */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function newRoomId(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isToken(string $token): bool
    {
        return (bool)preg_match('/^[a-f0-9]{64}$/', $token);
    }

    public static function statutLabel(string $statut): string
    {
        return self::STATUT_LABELS[$statut] ?? $statut;
    }

    /** Opening and closing time of the link (unix time). @return array{ouverture:int, fermeture:int, rdv:int} */
    public static function window(array $t): array
    {
        $rdv = strtotime((string)$t['date_rdv']) ?: 0;
        $duree = max(self::DUREE_MIN, (int)($t['duree_minutes'] ?? self::DUREE_DEFAUT));
        return [
            'rdv' => $rdv,
            'ouverture' => $rdv - self::OUVERTURE_AVANT_MIN * 60,
            'fermeture' => $rdv + ($duree + self::FERMETURE_APRES_MIN) * 60,
        ];
    }

    /** 'avant' (not open yet), 'ouvert' (the call may take place), 'ferme' (ended, cancelled, absent or expired). */
    public static function phase(array $t, ?int $now = null): string
    {
        $now ??= time();
        if (in_array((string)$t['statut'], self::ENDED, true)) return 'ferme';
        $w = self::window($t);
        if ($now < $w['ouverture']) return 'avant';
        return $now > $w['fermeture'] ? 'ferme' : 'ouvert';
    }

    /** Status shown: 'expiree' for a teleconsultation still planned or in progress whose window has closed. */
    public static function statutAffiche(array $t, ?int $now = null): string
    {
        $statut = (string)$t['statut'];
        if (!in_array($statut, self::ENDED, true) && self::phase($t, $now) === 'ferme') return 'expiree';
        return $statut;
    }

    /** "16/11/2026 à 14:30". */
    public static function frDateTime(int|string $time): string
    {
        $ts = is_int($time) ? $time : (strtotime($time) ?: 0);
        return date('d/m/Y', $ts) . ' à ' . date('H:i', $ts);
    }

    /**
     * What each side sees of the state (signalling responses, public API): no medical data.
     * @return array{statut:string, statut_affiche:string, statut_label:string, phase:string, date_rdv:string, ouverture:string,
     *   fermeture:string, message:?string}
     */
    public static function etat(array $t, ?int $now = null): array
    {
        $now ??= time();
        $w = self::window($t);
        $phase = self::phase($t, $now);
        $shown = self::statutAffiche($t, $now);
        $message = null;
        if ($phase === 'avant') {
            $message = "La téléconsultation n'est pas encore ouverte : vous pourrez la rejoindre à partir du " . self::frDateTime($w['ouverture']) . '.';
        } elseif ($phase === 'ferme') {
            $message = match ($shown) {
                'terminee' => 'Téléconsultation terminée.',
                'annulee' => 'Téléconsultation annulée.',
                'absent' => 'Téléconsultation close (patient absent).',
                default => 'Lien expiré : la téléconsultation est close.',
            };
        }
        return [
            'statut' => (string)$t['statut'], 'statut_affiche' => $shown, 'statut_label' => self::statutLabel($shown), 'phase' => $phase,
            'date_rdv' => (string)$t['date_rdv'], 'ouverture' => date('Y-m-d H:i:s', $w['ouverture']), 'fermeture' => date('Y-m-d H:i:s', $w['fermeture']),
            'message' => $message,
        ];
    }

    /** Common fields of a teleconsultation row for the portal and back-office APIs (never the join token or the room). */
    public static function apiFields(array $t, ?int $now = null): array
    {
        $now ??= time();
        $w = self::window($t);
        $shown = self::statutAffiche($t, $now);
        return [
            'id' => (int)$t['id'], 'numero' => $t['numero'], 'date_rdv' => $t['date_rdv'], 'duree_minutes' => (int)$t['duree_minutes'],
            'statut' => $t['statut'], 'statut_affiche' => $shown, 'statut_label' => self::statutLabel($shown),
            'badge' => self::STATUT_BADGES[$shown] ?? 'badge-en_attente', 'phase' => self::phase($t, $now),
            'ouverture' => date('Y-m-d H:i:s', $w['ouverture']), 'fermeture' => date('Y-m-d H:i:s', $w['fermeture']),
            'medecin_nom' => $t['medecin_nom'], 'started_at' => $t['started_at'], 'ended_at' => $t['ended_at'],
        ];
    }

    /**
     * What the provider may do now (the portal shows these buttons; the API checks the same rules).
     * @return array{demarrer:bool, terminer:bool, annuler:bool, absent:bool, compte_rendu:bool, prise_en_charge:bool}
     */
    public static function peut(array $t, bool $agree = true, ?int $now = null): array
    {
        $now ??= time();
        $statut = (string)$t['statut'];
        $w = self::window($t);
        $live = in_array($statut, ['planifiee', 'en_cours'], true);
        return [
            'demarrer' => $agree && $live && self::phase($t, $now) === 'ouvert',
            'terminer' => $live && $now >= $w['ouverture'],
            'annuler' => $statut === 'planifiee',
            'absent' => $live && $now >= $w['rdv'],
            'compte_rendu' => in_array($statut, ['en_cours', 'terminee'], true),
            'prise_en_charge' => $agree && $statut === 'terminee' && empty($t['pec_id']),
        ];
    }

    /** Date of care of the consultation's prise en charge: the day it started (else ended, else was planned), never after today. */
    public static function dateSoins(array $t, ?string $today = null): string
    {
        $today ??= date('Y-m-d');
        $date = substr((string)($t['started_at'] ?: ($t['ended_at'] ?: $t['date_rdv'])), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $date <= $today ? $date : $today;
    }

    /** Whole positive integer from JSON (int or digit string), else null. */
    private static function intValue(mixed $v): ?int
    {
        if (is_int($v)) return $v;
        if (is_float($v) && floor($v) === $v && abs($v) < 1e12) return (int)$v;
        if (is_string($v) && preg_match('/^\s*\d{1,12}\s*$/', $v)) return (int)trim($v);
        return null;
    }

    /** Trimmed single-line text, '' for anything that is not a scalar. */
    public static function clean(mixed $v): string
    {
        if (!is_scalar($v)) return '';
        return trim((string)preg_replace('/\s+/u', ' ', (string)$v));
    }

    /** Multi-line text (compte rendu), '' for anything that is not a scalar. */
    private static function cleanText(mixed $v): string
    {
        if (!is_scalar($v)) return '';
        return trim(str_replace(["\r\n", "\r"], "\n", (string)$v));
    }

    /** An https:// address (external meeting link), or null when invalid. */
    public static function cleanLien(string $url): ?string
    {
        $url = trim($url);
        if ($url === '' || mb_strlen($url) > self::MAX_LIEN || preg_match('/[\s<>"\'`]/', $url)) return null;
        if (filter_var($url, FILTER_VALIDATE_URL) === false) return null;
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) return null;
        return $url;
    }

    /**
     * ICE servers for the browsers (RTCPeerConnection iceServers): STUN from TELECONSULT_STUN_URLS (comma or space
     * separated; unset = STUN_DEFAUT, 'none' = no STUN), TURN from TELECONSULT_TURN_URL (comma separated) with
     * TELECONSULT_TURN_USER / TELECONSULT_TURN_PASS. Addresses that are not stun: / stuns: / turn: / turns: are ignored.
     * Given only to the parties of an open teleconsultation (the TURN credentials are needed by the browser).
     */
    public static function iceServers(): array
    {
        $servers = [];
        $raw = getenv('TELECONSULT_STUN_URLS');
        $raw = $raw === false || trim($raw) === '' ? self::STUN_DEFAUT : trim($raw);
        if (strtolower($raw) !== 'none') {
            $stun = array_values(array_filter(preg_split('/[\s,]+/', $raw) ?: [], fn($u) => (bool)preg_match('#^stuns?:[A-Za-z0-9.\-\[\]:]+$#', $u)));
            if ($stun) $servers[] = ['urls' => $stun];
        }
        $turnRaw = trim((string)getenv('TELECONSULT_TURN_URL'));
        if ($turnRaw !== '') {
            $turn = array_values(array_filter(preg_split('/[\s,]+/', $turnRaw) ?: [], fn($u) => (bool)preg_match('#^turns?:[A-Za-z0-9.\-\[\]:]+(\?transport=(udp|tcp))?$#', $u)));
            if ($turn) {
                $entry = ['urls' => $turn];
                $user = (string)getenv('TELECONSULT_TURN_USER');
                if ($user !== '') {
                    $entry['username'] = $user;
                    $entry['credential'] = (string)getenv('TELECONSULT_TURN_PASS');
                }
                $servers[] = $entry;
            }
        }
        return $servers;
    }

    // ── Scheduling ──────────────────────────────────────

    /**
     * Schedules a teleconsultation of the provider of $presta (session of requirePrestataireType()) with a member of its
     * organization. $input: adherent_id, date_rdv ('Y-m-d H:i' or 'Y-m-dTH:i'), duree_minutes, motif, medecin_nom,
     * lien_externe (optional https address).
     * @return array the new row
     * @throws TeleconsultationError 404 / 422
     */
    public static function create(PDO $pdo, array $presta, array $input, ?int $now = null): array
    {
        $now ??= time();
        $orgId = (int)$presta['org_id'];
        $adherentId = self::intValue($input['adherent_id'] ?? 0) ?? 0;
        if ($adherentId <= 0) throw new TeleconsultationError("L'adhérent est requis", 422);
        $stmt = $pdo->prepare("SELECT id FROM adherents WHERE id = ? AND org_id = ? AND statut = 'actif'");
        $stmt->execute([$adherentId, $orgId]);
        if (!$stmt->fetch()) throw new TeleconsultationError('Adhérent introuvable ou inactif', 404);

        $errors = [];
        $raw = self::clean($input['date_rdv'] ?? '');
        $rdv = null;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::\d{2})?$/', $raw, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])
            && (int)$m[4] < 24 && (int)$m[5] < 60) {
            $rdv = mktime((int)$m[4], (int)$m[5], 0, (int)$m[2], (int)$m[3], (int)$m[1]);
        }
        if ($rdv === null || $rdv === false) {
            $errors[] = 'date et heure du rendez-vous invalides (AAAA-MM-JJ HH:MM)';
        } elseif ($rdv < $now - self::PLANIFICATION_RETARD_MIN * 60) {
            $errors[] = 'le rendez-vous ne peut pas être dans le passé';
        } elseif ($rdv > $now + self::PLANIFICATION_MAX_JOURS * 86400) {
            $errors[] = 'le rendez-vous ne peut pas être à plus de ' . self::PLANIFICATION_MAX_JOURS . ' jours';
        }
        $dureeIn = $input['duree_minutes'] ?? self::DUREE_DEFAUT;
        $duree = ($dureeIn === '' || $dureeIn === null) ? self::DUREE_DEFAUT : self::intValue($dureeIn);
        if ($duree === null || $duree < self::DUREE_MIN || $duree > self::DUREE_MAX) $errors[] = 'durée invalide (' . self::DUREE_MIN . ' à ' . self::DUREE_MAX . ' minutes)';
        $motif = self::clean($input['motif'] ?? '');
        if (mb_strlen($motif) > self::MAX_MOTIF) $errors[] = 'motif trop long (' . self::MAX_MOTIF . ' caractères au plus)';
        $medecin = self::clean($input['medecin_nom'] ?? '');
        if (mb_strlen($medecin) > self::MAX_TEXTE) $errors[] = 'nom du médecin trop long (' . self::MAX_TEXTE . ' caractères au plus)';
        $lienIn = self::clean($input['lien_externe'] ?? '');
        $lien = $lienIn === '' ? null : self::cleanLien($lienIn);
        if ($lienIn !== '' && $lien === null) $errors[] = 'lien externe invalide (adresse https://… attendue)';
        if ($errors) throw new TeleconsultationError(ucfirst(implode(' ; ', $errors)) . '.', 422);

        $insert = $pdo->prepare('INSERT INTO teleconsultations (org_id, numero, adherent_id, prestataire_id, utilisateur_prestataire_id, medecin_nom,
                date_rdv, duree_minutes, motif, statut, join_token, room_id, lien_externe)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'planifiee\', ?, ?, ?)');
        for ($attempt = 1; ; $attempt++) {
            try {
                $insert->execute([$orgId, self::newNumero(), $adherentId, (int)$presta['prestataire_id'], (int)($presta['id'] ?? 0) ?: null,
                    $medecin !== '' ? $medecin : null, date('Y-m-d H:i:s', $rdv), $duree, $motif !== '' ? $motif : null,
                    self::newToken(), self::newRoomId(), $lien]);
                break;
            } catch (PDOException $e) {
                // A numero or a token already taken (practically never): draw again.
                if (($e->errorInfo[1] ?? null) !== 1062 || $attempt >= 8) throw $e;
            }
        }
        return self::find($pdo, $orgId, (int)$pdo->lastInsertId()) ?? throw new TeleconsultationError('Téléconsultation introuvable', 404);
    }

    /** A teleconsultation of the organization (optionally of one provider), or null. */
    public static function find(PDO $pdo, int $orgId, int $id, ?int $prestataireId = null, bool $forUpdate = false): ?array
    {
        $sql = 'SELECT * FROM teleconsultations WHERE id = ? AND org_id = ?' . ($prestataireId !== null ? ' AND prestataire_id = ?' : '') . ($forUpdate ? ' FOR UPDATE' : '');
        $stmt = $pdo->prepare($sql);
        $stmt->execute($prestataireId !== null ? [$id, $orgId, $prestataireId] : [$id, $orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** The teleconsultation of a join token (any organization: the token is the credential), with the provider's name. */
    public static function findByToken(PDO $pdo, string $token): ?array
    {
        if (!self::isToken($token)) return null;
        $stmt = $pdo->prepare('SELECT t.*, p.nom AS prestataire_nom FROM teleconsultations t
            LEFT JOIN prestataires p ON p.id = t.prestataire_id AND p.org_id = t.org_id WHERE t.join_token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row && hash_equals((string)$row['join_token'], $token) ? $row : null;
    }

    // ── Provider actions ────────────────────────────────

    /**
     * demarrer | terminer | annuler | absent | compte_rendu on a teleconsultation of the provider of $presta, under a row
     * lock. $input: compte_rendu (terminer, compte_rendu).
     * @return array the updated row
     * @throws TeleconsultationError 404 / 409 / 422
     */
    public static function action(PDO $pdo, array $presta, int $id, string $action, array $input = [], ?int $now = null): array
    {
        $now ??= time();
        $orgId = (int)$presta['org_id'];
        $agree = ($presta['prestataire_statut'] ?? 'agree') === 'agree';
        if (!in_array($action, ['demarrer', 'terminer', 'annuler', 'absent', 'compte_rendu'], true)) throw new TeleconsultationError('Action inconnue', 422);
        $compteRendu = null;
        if (array_key_exists('compte_rendu', $input)) {
            $compteRendu = self::cleanText($input['compte_rendu']);
            if (mb_strlen($compteRendu) > self::MAX_COMPTE_RENDU) throw new TeleconsultationError('Compte rendu trop long (' . self::MAX_COMPTE_RENDU . ' caractères au plus).', 422);
        }
        $stamp = date('Y-m-d H:i:s', $now);

        $pdo->beginTransaction();
        try {
            $t = self::find($pdo, $orgId, $id, (int)$presta['prestataire_id'], true);
            if (!$t) throw new TeleconsultationError('Téléconsultation introuvable', 404);
            $can = self::peut($t, $agree, $now);
            $statut = (string)$t['statut'];
            switch ($action) {
                case 'demarrer':
                    if (!$can['demarrer']) throw new TeleconsultationError(self::refusal($t, $now, 'démarrée'), 409);
                    $pdo->prepare("UPDATE teleconsultations SET statut = 'en_cours', started_at = COALESCE(started_at, ?) WHERE id = ? AND org_id = ?")
                        ->execute([$stamp, $id, $orgId]);
                    break;
                case 'terminer':
                    if (!$can['terminer']) throw new TeleconsultationError(self::refusal($t, $now, 'terminée'), 409);
                    $pdo->prepare("UPDATE teleconsultations SET statut = 'terminee', ended_at = ?, compte_rendu = COALESCE(?, compte_rendu) WHERE id = ? AND org_id = ?")
                        ->execute([$stamp, $compteRendu !== null && $compteRendu !== '' ? $compteRendu : null, $id, $orgId]);
                    self::purgeSignaling($pdo, $id);
                    break;
                case 'annuler':
                    if (!$can['annuler']) {
                        throw new TeleconsultationError($statut === 'en_cours'
                            ? 'La téléconsultation a commencé : terminez-la ou déclarez le patient absent.'
                            : 'Cette téléconsultation est déjà close (' . mb_strtolower(self::statutLabel($statut)) . ').', 409);
                    }
                    $pdo->prepare("UPDATE teleconsultations SET statut = 'annulee', ended_at = ? WHERE id = ? AND org_id = ?")->execute([$stamp, $id, $orgId]);
                    self::purgeSignaling($pdo, $id);
                    break;
                case 'absent':
                    if (!$can['absent']) {
                        throw new TeleconsultationError(in_array($statut, ['planifiee', 'en_cours'], true)
                            ? "L'heure du rendez-vous (" . date('H:i', self::window($t)['rdv']) . ") n'est pas encore passée."
                            : 'Cette téléconsultation est déjà close (' . mb_strtolower(self::statutLabel($statut)) . ').', 409);
                    }
                    $pdo->prepare("UPDATE teleconsultations SET statut = 'absent', ended_at = ? WHERE id = ? AND org_id = ?")->execute([$stamp, $id, $orgId]);
                    self::purgeSignaling($pdo, $id);
                    break;
                case 'compte_rendu':
                    if (!$can['compte_rendu']) throw new TeleconsultationError('Le compte rendu se saisit pendant ou après la téléconsultation.', 409);
                    if ($compteRendu === null) throw new TeleconsultationError('Compte rendu manquant.', 422);
                    $pdo->prepare('UPDATE teleconsultations SET compte_rendu = ? WHERE id = ? AND org_id = ?')->execute([$compteRendu !== '' ? $compteRendu : null, $id, $orgId]);
                    break;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return self::find($pdo, $orgId, $id) ?? throw new TeleconsultationError('Téléconsultation introuvable', 404);
    }

    /** Why an action is refused now (French). */
    private static function refusal(array $t, int $now, string $what): string
    {
        $statut = (string)$t['statut'];
        if (in_array($statut, self::ENDED, true)) return 'Cette téléconsultation est déjà close (' . mb_strtolower(self::statutLabel($statut)) . ').';
        $w = self::window($t);
        if ($now < $w['ouverture']) return 'La téléconsultation ne peut pas encore être ' . $what . ' : elle ouvre le ' . self::frDateTime($w['ouverture']) . '.';
        if ($now > $w['fermeture']) return 'Le créneau de cette téléconsultation est dépassé : terminez-la ou déclarez le patient absent.';
        return "Votre établissement n'est plus agréé : la téléconsultation ne peut pas être $what.";
    }

    /** Offers, answers, candidates, hello and bye of a teleconsultation (the chat is kept). */
    public static function purgeSignaling(PDO $pdo, int $id): int
    {
        $stmt = $pdo->prepare("DELETE FROM teleconsultation_signaux WHERE teleconsultation_id = ? AND kind <> 'chat'");
        $stmt->execute([$id]);
        return $stmt->rowCount();
    }

    /**
     * Signalling rows of the provider's teleconsultations whose window has closed while they were still planned or in
     * progress (nobody ended them): purged, like at the end. Cheap; called when the provider lists them.
     */
    public static function purgeExpired(PDO $pdo, int $orgId, int $prestataireId, ?int $now = null): void
    {
        $now ??= time();
        $stmt = $pdo->prepare("DELETE s FROM teleconsultation_signaux s JOIN teleconsultations t ON t.id = s.teleconsultation_id
            WHERE t.org_id = ? AND t.prestataire_id = ? AND s.kind <> 'chat' AND t.statut IN ('planifiee', 'en_cours')
              AND DATE_ADD(t.date_rdv, INTERVAL (t.duree_minutes + ?) MINUTE) < ?");
        $stmt->execute([$orgId, $prestataireId, self::FERMETURE_APRES_MIN, date('Y-m-d H:i:s', $now)]);
    }

    /**
     * The prise en charge of an ended teleconsultation, once: type consultation, act of the nomenclature (optional,
     * consultation), amount, motif (default "Téléconsultation TLC-…"); shares computePecShares() of the date of care
     * (dateSoins()); teleconsultation_id on the prise en charge and pec_id on the teleconsultation, in one transaction under
     * a row lock (two clicks cannot create two).
     * $input: acte_id, montant_total, motif.
     * @return array{pec:array, signale:bool, alertes:list<string>}
     * @throws TeleconsultationError 404 / 409 / 422
     */
    public static function createPec(PDO $pdo, array $presta, int $id, array $input, ?int $now = null): array
    {
        $now ??= time();
        $orgId = (int)$presta['org_id'];
        $today = date('Y-m-d', $now);
        $montant = self::intValue($input['montant_total'] ?? null);
        if ($montant === null || $montant < 1 || $montant > 999999999) throw new TeleconsultationError('Le montant doit être un nombre entier supérieur à 0 (FCFA).', 422);
        $acteId = self::intValue($input['acte_id'] ?? 0) ?? 0;
        $motifIn = self::clean($input['motif'] ?? '');
        if (mb_strlen($motifIn) > self::MAX_MOTIF) throw new TeleconsultationError('Motif trop long (' . self::MAX_MOTIF . ' caractères au plus).', 422);

        $pdo->beginTransaction();
        try {
            $t = self::find($pdo, $orgId, $id, (int)$presta['prestataire_id'], true);
            if (!$t) throw new TeleconsultationError('Téléconsultation introuvable', 404);
            if ($t['statut'] !== 'terminee') throw new TeleconsultationError('Terminez la téléconsultation avant de créer sa prise en charge.', 409);
            $stmt = $pdo->prepare('SELECT id, numero FROM prises_en_charge WHERE org_id = ? AND (id = ? OR teleconsultation_id = ?) LIMIT 1');
            $stmt->execute([$orgId, (int)($t['pec_id'] ?? 0), $id]);
            if ($existing = $stmt->fetch(PDO::FETCH_ASSOC)) {
                throw new TeleconsultationError('La prise en charge de cette téléconsultation existe déjà (' . $existing['numero'] . ').', 409);
            }
            $stmt = $pdo->prepare("SELECT id FROM adherents WHERE id = ? AND org_id = ? AND statut = 'actif'");
            $stmt->execute([(int)$t['adherent_id'], $orgId]);
            if (!$stmt->fetch()) throw new TeleconsultationError("L'adhérent n'est plus actif : prise en charge impossible.", 409);

            try {
                $acte = TiersPayant::acteForPec($pdo, $orgId, $acteId, 'consultation');
            } catch (InvalidArgumentException $e) {
                throw new TeleconsultationError($e->getMessage(), 422);
            }
            $tariff = TiersPayant::tariffCheck($acte, $montant, TiersPayant::tariffPolicy($pdo, $orgId));
            if ($tariff['error'] !== null) throw new TeleconsultationError($tariff['error'], 422);
            $montant = $tariff['montant'];

            $dateSoins = self::dateSoins($t, $today);
            $motif = $motifIn !== '' ? $motifIn : 'Téléconsultation ' . $t['numero'];
            $shares = computePecShares($pdo, (int)$t['adherent_id'], $orgId, 'consultation', '', $dateSoins, $montant,
                ['description' => trim($motif . ' ' . ($acte['libelle'] ?? ''))]);
            $observations = 'Créée depuis la téléconsultation ' . $t['numero'] . ' du ' . self::frDateTime((string)($t['started_at'] ?: $t['date_rdv']))
                . ' via portail prestataire par ' . ($presta['nom_complet'] ?? $presta['login'] ?? 'le prestataire');
            $observations = self::FLAG_TELECONSULTATION . ' ' . $observations;
            if ($shares['delai_attente'] !== null) $observations = TiersPayant::FLAG_DELAI . ' ' . $shares['delai_attente'] . "\n" . $observations;
            $observations = TiersPayant::withFlag($observations, $tariff['flag']);

            $insert = $pdo->prepare("INSERT INTO prises_en_charge
                    (org_id, numero, adherent_id, prestataire_id, type_acte, sous_type_acte, acte_id, acte_code, acte_libelle, date_soins, montant_total,
                     taux_couverture, part_ipm, part_adherent, motif, statut, observations, teleconsultation_id)
                VALUES (?, ?, ?, ?, 'consultation', NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'en_attente', ?, ?)");
            $numero = '';
            for ($attempt = 1; ; $attempt++) {
                $numero = generateNumero('PEC');
                try {
                    $insert->execute([$orgId, $numero, (int)$t['adherent_id'], (int)$t['prestataire_id'], $acte['id'] ?? null, $acte['code'] ?? null, $acte['libelle'] ?? null,
                        $dateSoins, $montant, $shares['taux'], $shares['part_ipm'], $shares['part_adherent'], $motif, $observations, $id]);
                    break;
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? null) !== 1062 || $attempt >= 5) throw $e;
                }
            }
            $pecId = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE teleconsultations SET pec_id = ? WHERE id = ? AND org_id = ?')->execute([$pecId, $id, $orgId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $alertes = $shares['alertes'];
        if ($tariff['flag'] !== null) array_unshift($alertes, trim(substr($tariff['flag'], strlen(TiersPayant::FLAG_TARIF))));
        return [
            'pec' => ['id' => $pecId, 'numero' => $numero, 'date_soins' => $dateSoins, 'montant_total' => $montant, 'taux' => $shares['taux'],
                'part_ipm' => $shares['part_ipm'], 'part_adherent' => $shares['part_adherent'], 'statut' => 'en_attente'],
            'signale' => $tariff['flag'] !== null || $shares['delai_attente'] !== null,
            'alertes' => $alertes,
        ];
    }

    // ── Signalling ──────────────────────────────────────

    /**
     * A signalling message checked and rebuilt from its known fields only (nothing else is stored).
     *   every kind: sid (8–64 of [A-Za-z0-9_-], the sending page);
     *   offer / answer: to (sid), sdp {type: offer|answer, sdp ≤ SDP_MAX};  candidate: to, candidates [≤ CANDIDATES_MAX of
     *   {candidate, sdpMid, sdpMLineIndex, usernameFragment}];  chat: text (1..CHAT_MAX characters);  hello / bye: nothing else.
     * @throws TeleconsultationError 403 (kind not allowed for this side) / 422
     */
    public static function cleanPayload(string $side, mixed $kind, mixed $payload): array
    {
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) throw new TeleconsultationError('Type de message inconnu.', 422);
        if (!in_array($kind, self::SENDER_KINDS[$side] ?? [], true)) throw new TeleconsultationError('Message non autorisé pour cet interlocuteur.', 403);
        if (!is_array($payload) || array_is_list($payload) && $payload !== []) throw new TeleconsultationError('Message invalide.', 422);
        $sidOk = fn($v) => is_string($v) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $v);
        if (!$sidOk($payload['sid'] ?? null)) throw new TeleconsultationError('Message invalide (sid).', 422);
        $out = ['sid' => $payload['sid']];
        if (in_array($kind, ['offer', 'answer', 'candidate'], true)) {
            if (!$sidOk($payload['to'] ?? null)) throw new TeleconsultationError('Message invalide (destinataire).', 422);
            $out['to'] = $payload['to'];
        }
        if (in_array($kind, ['offer', 'answer'], true) && array_key_exists('oid', $payload)) {
            // Number of the provider's offer, echoed by the answer (an answer to an older offer is ignored).
            if (!is_int($payload['oid']) || $payload['oid'] < 0 || $payload['oid'] > 1000000000) throw new TeleconsultationError('Message invalide (oid).', 422);
            $out['oid'] = $payload['oid'];
        }
        switch ($kind) {
            case 'offer':
            case 'answer':
                $sdp = $payload['sdp'] ?? null;
                if (!is_array($sdp) || ($sdp['type'] ?? null) !== $kind || !is_string($sdp['sdp'] ?? null) || $sdp['sdp'] === '' || strlen($sdp['sdp']) > self::SDP_MAX) {
                    throw new TeleconsultationError('Message invalide (description de session).', 422);
                }
                $out['sdp'] = ['type' => $kind, 'sdp' => $sdp['sdp']];
                break;
            case 'candidate':
                $list = $payload['candidates'] ?? null;
                if (!is_array($list) || !array_is_list($list) || !$list || count($list) > self::CANDIDATES_MAX) throw new TeleconsultationError('Message invalide (candidats).', 422);
                $out['candidates'] = [];
                foreach ($list as $c) {
                    if (!is_array($c) || !is_string($c['candidate'] ?? null) || strlen($c['candidate']) > 2000) throw new TeleconsultationError('Message invalide (candidat).', 422);
                    $mid = $c['sdpMid'] ?? null;
                    $index = $c['sdpMLineIndex'] ?? null;
                    $ufrag = $c['usernameFragment'] ?? null;
                    $out['candidates'][] = [
                        'candidate' => $c['candidate'],
                        'sdpMid' => is_string($mid) && strlen($mid) <= 64 ? $mid : null,
                        'sdpMLineIndex' => is_int($index) && $index >= 0 && $index < 64 ? $index : null,
                        'usernameFragment' => is_string($ufrag) && strlen($ufrag) <= 256 ? $ufrag : null,
                    ];
                }
                break;
            case 'chat':
                $text = is_string($payload['text'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $payload['text'])) : '';
                if ($text === '') throw new TeleconsultationError('Message vide.', 422);
                if (mb_strlen($text) > self::CHAT_MAX) throw new TeleconsultationError('Message trop long (' . self::CHAT_MAX . ' caractères au plus).', 422);
                $out['text'] = $text;
                break;
        }
        return $out;
    }

    /**
     * Stores a message of $side ('prestataire' | 'adherent') on teleconsultation $id, under a row lock (the end of the
     * teleconsultation and the rate limit cannot race it). A provider message on a planned teleconsultation starts it.
     * @return array{id:int}
     * @throws TeleconsultationError 403 / 404 / 409 / 413 / 422 / 429 (code = HTTP status)
     */
    public static function post(PDO $pdo, int $orgId, int $id, string $side, mixed $kind, mixed $payload, ?int $now = null): array
    {
        $now ??= time();
        $clean = self::cleanPayload($side, $kind, $payload);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) throw new TeleconsultationError('Message invalide.', 422);
        if (strlen($json) > self::PAYLOAD_MAX) throw new TeleconsultationError('Message trop volumineux (' . (int)(self::PAYLOAD_MAX / 1024) . ' Ko au plus).', 413);

        $pdo->beginTransaction();
        try {
            $t = self::find($pdo, $orgId, $id, null, true);
            if (!$t) throw new TeleconsultationError('Téléconsultation introuvable', 404);
            $phase = self::phase($t, $now);
            if ($phase !== 'ouvert') throw new TeleconsultationError((string)self::etat($t, $now)['message'], 409);
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM teleconsultation_signaux WHERE teleconsultation_id = ? AND sender = ?
                AND created_at > (CURRENT_TIMESTAMP(3) - INTERVAL ' . self::RATE_FENETRE . ' SECOND)');
            $stmt->execute([$id, $side]);
            if ((int)$stmt->fetchColumn() >= self::RATE_MAX) throw new TeleconsultationError('Trop de messages en peu de temps : patientez quelques secondes.', 429);
            if ($kind === 'chat') {
                $stmt = $pdo->prepare("SELECT COUNT(*) FROM teleconsultation_signaux WHERE teleconsultation_id = ? AND kind = 'chat'");
                $stmt->execute([$id]);
                if ((int)$stmt->fetchColumn() >= self::CHAT_MAX_MESSAGES) {
                    throw new TeleconsultationError('La messagerie de cette téléconsultation est pleine (' . self::CHAT_MAX_MESSAGES . ' messages).', 409);
                }
            }
            // Old signalling is useless (and would only take room): pruned on every post.
            $pdo->prepare("DELETE FROM teleconsultation_signaux WHERE teleconsultation_id = ? AND kind <> 'chat'
                AND created_at < (CURRENT_TIMESTAMP(3) - INTERVAL " . self::SIGNAL_TTL . ' SECOND)')->execute([$id]);
            if ($side === 'prestataire' && $t['statut'] === 'planifiee') {
                $pdo->prepare("UPDATE teleconsultations SET statut = 'en_cours', started_at = COALESCE(started_at, ?) WHERE id = ? AND org_id = ?")
                    ->execute([date('Y-m-d H:i:s', $now), $id, $orgId]);
            }
            $pdo->prepare('INSERT INTO teleconsultation_signaux (teleconsultation_id, sender, kind, payload) VALUES (?, ?, ?, ?)')
                ->execute([$id, $side, $kind, $json]);
            $msgId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['id' => $msgId];
    }

    /**
     * What $side reads. init: the chat history (both sides, `mine` flag, CHAT_HISTORY most recent), last_id (the point from
     * which the page reads; older signalling is history) and the ICE servers. Otherwise the OTHER side's messages after
     * `after` (POLL_LIMIT at most). Nothing but the state when the teleconsultation is not open.
     */
    public static function receive(PDO $pdo, array $t, string $side, bool $init, int $after, ?int $now = null): array
    {
        $now ??= time();
        $id = (int)$t['id'];
        $etat = self::etat($t, $now);
        $out = ['etat' => $etat];
        if ($etat['phase'] !== 'ouvert') return $out + ['messages' => [], 'last_id' => $after];
        // age: seconds since the message was stored (MySQL clock on both ends, so no time-zone mismatch with PHP); the
        // page shows the time of its own clock.
        $decode = fn(array $r) => ['id' => (int)$r['id'], 'kind' => $r['kind'], 'sender' => $r['sender'], 'mine' => $r['sender'] === $side,
            'payload' => json_decode((string)$r['payload'], true) ?: new stdClass(), 'age' => max(0, round((float)$r['age'], 1))];
        $columns = 'id, sender, kind, payload, TIMESTAMPDIFF(MICROSECOND, created_at, CURRENT_TIMESTAMP(3)) / 1000000 AS age';
        if ($init) {
            $stmt = $pdo->prepare("SELECT $columns FROM teleconsultation_signaux WHERE teleconsultation_id = ? AND kind = 'chat'
                ORDER BY id DESC LIMIT " . self::CHAT_HISTORY);
            $stmt->execute([$id]);
            $chat = array_reverse(array_map($decode, $stmt->fetchAll(PDO::FETCH_ASSOC)));
            $stmt = $pdo->prepare('SELECT COALESCE(MAX(id), 0) FROM teleconsultation_signaux WHERE teleconsultation_id = ?');
            $stmt->execute([$id]);
            return $out + ['chat' => $chat, 'messages' => [], 'last_id' => (int)$stmt->fetchColumn(), 'ice_servers' => self::iceServers(),
                'rate' => ['max' => self::RATE_MAX, 'fenetre' => self::RATE_FENETRE], 'chat_max' => self::CHAT_MAX];
        }
        $stmt = $pdo->prepare("SELECT $columns FROM teleconsultation_signaux
            WHERE teleconsultation_id = ? AND id > ? AND sender <> ? ORDER BY id LIMIT " . self::POLL_LIMIT);
        $stmt->execute([$id, $after, $side]);
        $messages = array_map($decode, $stmt->fetchAll(PDO::FETCH_ASSOC));
        return $out + ['messages' => $messages, 'last_id' => $messages ? end($messages)['id'] : $after];
    }

    /**
     * The HTTP side of the three signalling endpoints (provider, member portal, public link): GET ?init=1 / ?after=N,
     * POST {kind, payload} (JSON, or form fields kind + payload JSON for navigator.sendBeacon). The caller has checked who
     * asks and found $t (its organization's row); writes of the session endpoints have checked the CSRF token.
     */
    public static function handleSignal(PDO $pdo, array $t, string $side, string $method): never
    {
        header('Cache-Control: no-store');
        if ($method === 'GET') {
            $init = ($_GET['init'] ?? '') === '1';
            $afterRaw = $_GET['after'] ?? '0';
            $after = is_string($afterRaw) && preg_match('/^\d{1,18}$/', $afterRaw) ? (int)$afterRaw : -1;
            if ($after < 0) jsonResponse(['error' => 'Paramètre after invalide'], 422);
            jsonResponse(self::receive($pdo, $t, $side, $init, $after));
        }
        if ($method !== 'POST') jsonResponse(['error' => 'Méthode non autorisée'], 405);
        $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > self::PAYLOAD_MAX + 4096) jsonResponse(['error' => 'Message trop volumineux (' . (int)(self::PAYLOAD_MAX / 1024) . ' Ko au plus).'], 413);
        $raw = (string)file_get_contents('php://input', false, null, 0, self::PAYLOAD_MAX + 4097);
        if (strlen($raw) > self::PAYLOAD_MAX + 4096) jsonResponse(['error' => 'Message trop volumineux (' . (int)(self::PAYLOAD_MAX / 1024) . ' Ko au plus).'], 413);
        if (isset($_POST['kind'])) {
            $kind = $_POST['kind'];
            $payload = is_string($_POST['payload'] ?? null) ? json_decode($_POST['payload'], true) : null;
        } else {
            $body = json_decode($raw, true);
            if (!is_array($body)) jsonResponse(['error' => 'Message invalide.'], 422);
            $kind = $body['kind'] ?? null;
            $payload = $body['payload'] ?? null;
        }
        try {
            $done = self::post($pdo, (int)$t['org_id'], (int)$t['id'], $side, $kind, $payload);
        } catch (TeleconsultationError $e) {
            if ($e->getCode() === 429) header('Retry-After: 2');
            $extra = $e->getCode() === 409 ? ['etat' => self::etat(self::find($pdo, (int)$t['org_id'], (int)$t['id']) ?? $t)] : [];
            jsonResponse(['error' => $e->getMessage()] + $extra, $e->getCode() ?: 422);
        } catch (Throwable $e) {
            error_log('teleconsultation signal: ' . $e->getMessage());
            jsonResponse(['error' => "Erreur lors de l'envoi du message"], 500);
        }
        jsonResponse(['ok' => true, 'id' => $done['id']], 201);
    }
}

/** A teleconsultation rule refused the request: French message, HTTP status as the code. */
final class TeleconsultationError extends RuntimeException
{
}

if (!defined('TELECONSULTATION_PROVIDER_TYPES')) define('TELECONSULTATION_PROVIDER_TYPES', Teleconsultations::PROVIDER_TYPES);
