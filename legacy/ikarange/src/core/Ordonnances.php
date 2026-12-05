<?php

require_once __DIR__ . '/TiersPayant.php';
require_once __DIR__ . '/Spreadsheet.php';
require_once __DIR__ . '/Medicaments.php';

/**
 * Ordonnances written in the Tiers payant portal and dispensed by a pharmacy (tables ordonnances, ordonnance_lignes,
 * ordonnance_delivrances of database/012_platform_extensions.sql).
 *
 *   prescriber (Ordonnances::PRESCRIBER_TYPES: clinique, hôpital, dentiste) writes the lines for a member (catalogue
 *     medication or free text, posologie, quantity) → a short numero ORD-XXXXXX (unambiguous alphabet, unique, retried on
 *     a collision), valid ORDONNANCE_VALIDITE_JOURS days (env, default 90), catalogue prices snapshot;
 *   pharmacy (DISPENSER_TYPES) types the numero → member + lines with what is left; dispenses quantities ≤ left at a unit
 *     price (prefilled from the catalogue, editable, flagged for staff when above it or outside the catalogue) → one
 *     prise en charge (type pharmacie, en_attente, motif "Ordonnance ORD-…", shares computePecShares()) in the same
 *     transaction as the dispensing rows, under SELECT … FOR UPDATE (two pharmacies can never dispense the same box);
 *   the prescriber cancels it while nothing was dispensed.
 * Status: emise → partiellement_delivree → delivree, or annulee; "expirée" is computed (date_expiration passed, not
 * fully dispensed): it cannot be dispensed any more.
 *
 * Every query is scoped by organization; callers check the provider type (requirePrestataireType()).
 */
final class Ordonnances
{
    /** Provider types that write ordonnances (prestataires.type). */
    public const PRESCRIBER_TYPES = ['clinique', 'hopital', 'dentiste'];
    /** Provider types that dispense them. */
    public const DISPENSER_TYPES = ['pharmacie'];

    /** Validity in days when ORDONNANCE_VALIDITE_JOURS is not set (open question for the insurer). */
    public const VALIDITE_JOURS_DEFAUT = 90;
    public const VALIDITE_JOURS_MAX = 730;

    public const NUMERO_PREFIX = 'ORD-';
    /** No 0 / O, 1 / I / L: the pharmacist types what is printed. */
    public const NUMERO_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const NUMERO_LENGTH = 6;

    public const MAX_LIGNES = 30;
    public const MAX_QUANTITE = 999;
    public const MAX_TEXTE = 255;
    public const MAX_OBSERVATIONS = 2000;

    /** Failed numero lookups allowed per portal session within LOOKUP_FENETRE seconds (then 429). */
    public const LOOKUP_MAX_ECHECS = 20;
    public const LOOKUP_FENETRE = 600;

    public const STATUT_LABELS = [
        'emise' => 'Émise', 'partiellement_delivree' => 'Partiellement délivrée', 'delivree' => 'Délivrée',
        'annulee' => 'Annulée', 'expiree' => 'Expirée',
    ];
    /** Existing badge classes of the layout (no new CSS). */
    public const STATUT_BADGES = [
        'emise' => 'badge-reglee', 'partiellement_delivree' => 'badge-partiel', 'delivree' => 'badge-approuvee',
        'annulee' => 'badge-rejetee', 'expiree' => 'badge-inactif',
    ];

    public const FLAG_PRIX = '[PRIX MÉDICAMENT]';
    public const FLAG_HORS_CATALOGUE = '[HORS CATALOGUE]';

    // ── Settings and values ─────────────────────────────

    /**
     * Days an ordonnance stays valid: the organization's staff setting (page Ordonnances, PlatformSettings
     * 'ordonnance_validite_jours'), else env ORDONNANCE_VALIDITE_JOURS, else VALIDITE_JOURS_DEFAUT.
     */
    public static function validiteJours(?PDO $pdo = null, ?int $orgId = null): int
    {
        $days = (int)PlatformSettings::get($pdo, $orgId, 'ordonnance_validite_jours');
        return $days >= 1 && $days <= self::VALIDITE_JOURS_MAX ? $days : self::VALIDITE_JOURS_DEFAUT;
    }

    public static function canPrescribe(?string $type): bool
    {
        return in_array((string)$type, self::PRESCRIBER_TYPES, true);
    }

    public static function canDispense(?string $type): bool
    {
        return in_array((string)$type, self::DISPENSER_TYPES, true);
    }

    /** A new random numero "ORD-XXXXXX". */
    public static function newNumero(): string
    {
        $out = '';
        $max = strlen(self::NUMERO_ALPHABET) - 1;
        for ($i = 0; $i < self::NUMERO_LENGTH; $i++) $out .= self::NUMERO_ALPHABET[random_int(0, $max)];
        return self::NUMERO_PREFIX . $out;
    }

    /**
     * What a pharmacist typed → "ORD-XXXXXX", or null when it cannot be a numero. Case, spaces, dashes and dots are
     * ignored and the "ORD" prefix is optional ("ord 7k4 m2p", "7K4M2P").
     */
    public static function normaliseNumero(string $input): ?string
    {
        $s = strtoupper((string)preg_replace('/[\s\-_.\/]+/u', '', $input));
        if (str_starts_with($s, 'ORD')) $s = substr($s, 3);
        if (strlen($s) !== self::NUMERO_LENGTH || strspn($s, self::NUMERO_ALPHABET) !== self::NUMERO_LENGTH) return null;
        return self::NUMERO_PREFIX . $s;
    }

    /** Status shown: 'expiree' for an ordonnance still dispensable whose validity has passed, else the stored status. */
    public static function statutAffiche(array $o, ?string $today = null): string
    {
        $statut = (string)($o['statut'] ?? 'emise');
        $exp = (string)($o['date_expiration'] ?? '');
        if (in_array($statut, ['emise', 'partiellement_delivree'], true) && $exp !== '' && $exp < ($today ?? date('Y-m-d'))) return 'expiree';
        return $statut;
    }

    public static function statutLabel(string $statut): string
    {
        return self::STATUT_LABELS[$statut] ?? $statut;
    }

    /** Why an ordonnance cannot be dispensed now (French, with the HTTP status), or null. */
    public static function nonDispensable(array $o, ?string $today = null): ?array
    {
        return match (self::statutAffiche($o, $today)) {
            'annulee' => ["Ordonnance {$o['numero']} annulée par le prescripteur : délivrance impossible.", 409],
            'delivree' => ["Ordonnance {$o['numero']} déjà entièrement délivrée.", 409],
            'expiree' => ["Ordonnance {$o['numero']} expirée le " . self::frDate((string)$o['date_expiration']) . ' : délivrance impossible.', 409],
            default => null,
        };
    }

    /** 'Y-m-d' → 'd/m/Y'. */
    public static function frDate(?string $date): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string)$date, $m) ? "$m[3]/$m[2]/$m[1]" : '';
    }

    /** Whole positive integer from JSON (int or digit string), else null. */
    private static function intValue(mixed $v): ?int
    {
        if (is_int($v)) return $v;
        if (is_float($v) && floor($v) === $v && abs($v) < 1e12) return (int)$v;
        if (is_string($v) && preg_match('/^\s*\d{1,12}\s*$/', $v)) return (int)trim($v);
        return null;
    }

    // ── Prescription ────────────────────────────────────

    /**
     * Checks the lines of a new ordonnance. Each line: {medicament_id} (active catalogue medication of the organization:
     * its name and price are snapshot) or {libelle} (free text), plus posologie (optional) and quantite (1..999).
     * @return list<array{medicament_id:?int, libelle:string, posologie:?string, quantite:int, prix_unitaire:?int}>
     * @throws OrdonnanceError 422
     */
    public static function checkLignes(PDO $pdo, int $orgId, mixed $lignes): array
    {
        if (!is_array($lignes) || !array_is_list($lignes) || !$lignes) throw new OrdonnanceError('Ajoutez au moins un médicament à l\'ordonnance.', 422);
        if (count($lignes) > self::MAX_LIGNES) throw new OrdonnanceError('Une ordonnance compte ' . self::MAX_LIGNES . ' lignes au plus.', 422);
        $find = $pdo->prepare('SELECT id, code, nom, dci, forme, dosage, conditionnement, prix, is_active FROM medicaments WHERE id = ? AND org_id = ?');
        $out = [];
        $errors = [];
        $seen = [];
        foreach ($lignes as $i => $l) {
            $n = $i + 1;
            if (!is_array($l)) { $errors[] = "ligne $n invalide"; continue; }
            $medId = self::intValue($l['medicament_id'] ?? 0) ?? 0;
            $posologie = Medicaments::clean($l['posologie'] ?? '');
            $quantite = self::intValue($l['quantite'] ?? null);
            $lineErrors = [];
            if ($quantite === null || $quantite < 1 || $quantite > self::MAX_QUANTITE) $lineErrors[] = 'quantité invalide (nombre entier de 1 à ' . self::MAX_QUANTITE . ')';
            if (mb_strlen($posologie) > self::MAX_TEXTE) $lineErrors[] = 'posologie trop longue (' . self::MAX_TEXTE . ' caractères au plus)';
            $libelle = '';
            $prix = null;
            if ($medId > 0) {
                $find->execute([$medId, $orgId]);
                $m = $find->fetch(PDO::FETCH_ASSOC);
                if (!$m || (int)$m['is_active'] !== 1) {
                    $lineErrors[] = 'médicament introuvable ou retiré du catalogue';
                } elseif (isset($seen[$medId])) {
                    $lineErrors[] = 'médicament déjà prescrit à la ligne ' . $seen[$medId] . ' (une ligne par médicament)';
                } else {
                    $seen[$medId] = $n;
                    $libelle = Medicaments::libelle($m);
                    $prix = (int)$m['prix'] > 0 ? (int)$m['prix'] : null;
                }
            } else {
                $medId = 0;
                $libelle = Medicaments::clean($l['libelle'] ?? '');
                if ($libelle === '') $lineErrors[] = 'médicament manquant (choisissez-le dans le catalogue ou saisissez son nom)';
                elseif (mb_strlen($libelle) > self::MAX_TEXTE) $lineErrors[] = 'nom du médicament trop long (' . self::MAX_TEXTE . ' caractères au plus)';
            }
            if ($lineErrors) { $errors[] = "ligne $n : " . implode(', ', $lineErrors); continue; }
            $out[] = ['medicament_id' => $medId ?: null, 'libelle' => $libelle, 'posologie' => $posologie !== '' ? $posologie : null,
                'quantite' => $quantite, 'prix_unitaire' => $prix];
        }
        if ($errors) throw new OrdonnanceError(ucfirst(implode(' ; ', $errors)) . '.', 422);
        return $out;
    }

    /**
     * Creates an ordonnance written by the provider of $presta (session of requirePrestataireType()) for a member of its
     * organization. $input: adherent_id, lignes, prescripteur_nom, observations, teleconsultation_id (optional).
     * @return array{id:int, numero:string, date_prescription:string, date_expiration:string, nb_lignes:int}
     * @throws OrdonnanceError 404 / 422
     */
    public static function create(PDO $pdo, array $presta, array $input, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $orgId = (int)$presta['org_id'];
        $prestataireId = (int)$presta['prestataire_id'];
        $adherentId = self::intValue($input['adherent_id'] ?? 0) ?? 0;
        if ($adherentId <= 0) throw new OrdonnanceError("L'adhérent est requis", 422);
        $stmt = $pdo->prepare("SELECT id FROM adherents WHERE id = ? AND org_id = ? AND statut = 'actif'");
        $stmt->execute([$adherentId, $orgId]);
        if (!$stmt->fetch()) throw new OrdonnanceError('Adhérent introuvable ou inactif', 404);

        $medecin = Medicaments::clean($input['prescripteur_nom'] ?? '');
        if (mb_strlen($medecin) > self::MAX_TEXTE) throw new OrdonnanceError('Nom du médecin trop long (' . self::MAX_TEXTE . ' caractères au plus)', 422);
        $observations = is_scalar($input['observations'] ?? '') ? trim(str_replace("\r\n", "\n", (string)($input['observations'] ?? ''))) : '';
        if (mb_strlen($observations) > self::MAX_OBSERVATIONS) throw new OrdonnanceError('Observations trop longues (' . self::MAX_OBSERVATIONS . ' caractères au plus)', 422);

        $tcId = self::intValue($input['teleconsultation_id'] ?? 0) ?? 0;
        if ($tcId > 0) {
            $stmt = $pdo->prepare('SELECT id FROM teleconsultations WHERE id = ? AND org_id = ? AND prestataire_id = ? AND adherent_id = ?');
            $stmt->execute([$tcId, $orgId, $prestataireId, $adherentId]);
            if (!$stmt->fetch()) throw new OrdonnanceError('Téléconsultation introuvable pour cet adhérent', 422);
        }

        $lignes = self::checkLignes($pdo, $orgId, $input['lignes'] ?? null);
        $expiration = date('Y-m-d', strtotime($today . ' +' . self::validiteJours($pdo, $orgId) . ' days'));

        $pdo->beginTransaction();
        try {
            $insert = $pdo->prepare('INSERT INTO ordonnances (org_id, numero, adherent_id, prestataire_id, utilisateur_prestataire_id, prescripteur_nom,
                    teleconsultation_id, date_prescription, date_expiration, statut, observations)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, \'emise\', ?)');
            $numero = '';
            for ($attempt = 1; ; $attempt++) {
                $numero = self::newNumero();
                try {
                    $insert->execute([$orgId, $numero, $adherentId, $prestataireId, (int)($presta['id'] ?? 0) ?: null, $medecin !== '' ? $medecin : null,
                        $tcId ?: null, $today, $expiration, $observations !== '' ? $observations : null]);
                    break;
                } catch (PDOException $e) {
                    // A numero already taken (one chance in hundreds of millions): draw another one.
                    if (!self::isDuplicate($e, 'numero') || $attempt >= 8) throw $e;
                }
            }
            $id = (int)$pdo->lastInsertId();
            $line = $pdo->prepare('INSERT INTO ordonnance_lignes (ordonnance_id, medicament_id, libelle, posologie, quantite_prescrite, prix_unitaire) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($lignes as $l) $line->execute([$id, $l['medicament_id'], $l['libelle'], $l['posologie'], $l['quantite'], $l['prix_unitaire']]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['id' => $id, 'numero' => $numero, 'date_prescription' => $today, 'date_expiration' => $expiration, 'nb_lignes' => count($lignes)];
    }

    /**
     * Cancels an ordonnance of the prescriber $prestataireId while nothing of it was dispensed.
     * @throws OrdonnanceError 404 / 409
     */
    public static function cancel(PDO $pdo, int $orgId, int $prestataireId, int $id, string $by, string $motif = ''): array
    {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM ordonnances WHERE id = ? AND org_id = ? AND prestataire_id = ? FOR UPDATE');
            $stmt->execute([$id, $orgId, $prestataireId]);
            $o = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$o) throw new OrdonnanceError('Ordonnance introuvable', 404);
            if ($o['statut'] === 'annulee') throw new OrdonnanceError('Ordonnance déjà annulée', 409);
            $stmt = $pdo->prepare('SELECT COALESCE(SUM(quantite_delivree), 0) FROM ordonnance_lignes WHERE ordonnance_id = ? FOR UPDATE');
            $stmt->execute([$id]);
            $delivered = (int)$stmt->fetchColumn();
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM ordonnance_delivrances WHERE ordonnance_id = ?');
            $stmt->execute([$id]);
            if ($delivered > 0 || (int)$stmt->fetchColumn() > 0 || $o['statut'] !== 'emise') {
                throw new OrdonnanceError('Une partie de cette ordonnance a déjà été délivrée : elle ne peut plus être annulée.', 409);
            }
            $note = 'Annulée le ' . date('d/m/Y') . ' par ' . $by . ($motif !== '' ? ' : ' . $motif : '');
            $observations = trim((string)$o['observations']);
            $pdo->prepare("UPDATE ordonnances SET statut = 'annulee', observations = ? WHERE id = ? AND org_id = ?")
                ->execute([mb_substr($observations === '' ? $note : $observations . "\n" . $note, 0, 65000), $id, $orgId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        return ['id' => $id, 'numero' => $o['numero'], 'statut' => 'annulee'];
    }

    // ── Reading ─────────────────────────────────────────

    /** The ordonnance of the organization with this (normalised) numero, or null. */
    public static function findByNumero(PDO $pdo, int $orgId, string $numero): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM ordonnances WHERE numero = ? AND org_id = ?');
        $stmt->execute([$numero, $orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Lines of ordonnances by ordonnance id (one query), with what is left to dispense. @return array<int, list<array>> */
    public static function lignesFor(PDO $pdo, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $stmt = $pdo->prepare('SELECT id, ordonnance_id, medicament_id, libelle, posologie, quantite_prescrite, prix_unitaire, quantite_delivree
            FROM ordonnance_lignes WHERE ordonnance_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id');
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $out[(int)$l['ordonnance_id']][] = [
                'id' => (int)$l['id'], 'medicament_id' => $l['medicament_id'] !== null ? (int)$l['medicament_id'] : null,
                'libelle' => $l['libelle'], 'posologie' => $l['posologie'], 'quantite_prescrite' => (int)$l['quantite_prescrite'],
                'quantite_delivree' => (int)$l['quantite_delivree'], 'reste' => max(0, (int)$l['quantite_prescrite'] - (int)$l['quantite_delivree']),
                'prix_unitaire' => $l['prix_unitaire'] !== null ? (int)$l['prix_unitaire'] : null,
            ];
        }
        return $out;
    }

    /** Common fields of an ordonnance row for the APIs (status shown, label, badge). */
    public static function apiFields(array $o, ?string $today = null): array
    {
        $shown = self::statutAffiche($o, $today);
        return [
            'id' => (int)$o['id'], 'numero' => $o['numero'], 'date_prescription' => $o['date_prescription'], 'date_expiration' => $o['date_expiration'],
            'statut' => $o['statut'], 'statut_affiche' => $shown, 'statut_label' => self::statutLabel($shown),
            'badge' => self::STATUT_BADGES[$shown] ?? 'badge-en_attente', 'prescripteur_nom' => $o['prescripteur_nom'],
        ];
    }

    /**
     * Reference unit price of a line for the pharmacy: the current catalogue price (medication still active and priced),
     * else the price snapshot at prescription, else null (free text or unpriced: the pharmacy enters it, flagged).
     * @return array{prix:?int, source:?string} source: catalogue | ordonnance | null
     */
    public static function referencePrice(array $line, ?array $medicament): array
    {
        if ($medicament && (int)$medicament['is_active'] === 1 && (int)$medicament['prix'] > 0) return ['prix' => (int)$medicament['prix'], 'source' => 'catalogue'];
        if ((int)($line['prix_unitaire'] ?? 0) > 0) return ['prix' => (int)$line['prix_unitaire'], 'source' => 'ordonnance'];
        return ['prix' => null, 'source' => null];
    }

    /** Catalogue rows of the lines' medications (organization), by id. */
    public static function medicamentsFor(PDO $pdo, int $orgId, array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn($l) => (int)($l['medicament_id'] ?? 0), $lines))));
        if (!$ids) return [];
        $stmt = $pdo->prepare('SELECT id, code, prix, is_active FROM medicaments WHERE org_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$orgId, ...$ids]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) $out[(int)$m['id']] = $m;
        return $out;
    }

    /**
     * What a pharmacy sees after typing the numero: prescriber, member, lines with what is left and the reference price.
     * No staff data. $o: the ordonnances row (organization checked by the caller).
     */
    public static function pharmacyView(PDO $pdo, array $o, ?string $today = null): array
    {
        $stmt = $pdo->prepare('SELECT a.id, a.nom, a.prenom, a.matricule, a.statut, e.raison_sociale AS entreprise_nom
            FROM adherents a LEFT JOIN entreprises e ON e.id = a.entreprise_id WHERE a.id = ? AND a.org_id = ?');
        $stmt->execute([(int)$o['adherent_id'], (int)$o['org_id']]);
        $a = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $stmt = $pdo->prepare('SELECT nom, type FROM prestataires WHERE id = ? AND org_id = ?');
        $stmt->execute([(int)$o['prestataire_id'], (int)$o['org_id']]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $lines = self::lignesFor($pdo, [(int)$o['id']])[(int)$o['id']] ?? [];
        $meds = self::medicamentsFor($pdo, (int)$o['org_id'], $lines);
        foreach ($lines as &$l) {
            $med = $l['medicament_id'] ? ($meds[$l['medicament_id']] ?? null) : null;
            $ref = self::referencePrice($l, $med);
            $l['medicament_code'] = $med['code'] ?? null;
            $l['prix_reference'] = $ref['prix'];
            $l['prix_source'] = $ref['source'];
            unset($l['prix_unitaire']);
        }
        unset($l);
        return self::apiFields($o, $today) + [
            'observations' => $o['observations'],
            'prescripteur' => ['etablissement' => $p['nom'] ?? '', 'type' => $p['type'] ?? '', 'type_label' => TiersPayant::PRESTATAIRE_TYPES[$p['type'] ?? ''] ?? '',
                'medecin' => $o['prescripteur_nom']],
            'adherent' => ['id' => (int)($a['id'] ?? 0), 'nom' => $a['nom'] ?? '', 'prenom' => $a['prenom'] ?? '', 'matricule' => $a['matricule'] ?? '',
                'entreprise_nom' => $a['entreprise_nom'] ?? null, 'statut' => $a['statut'] ?? ''],
            'lignes' => $lines,
        ];
    }

    // ── Dispensing ──────────────────────────────────────

    /**
     * Dispenses quantities of ordonnance $id for the pharmacy of $presta, in ONE transaction: the ordonnance and its
     * lines are locked (SELECT … FOR UPDATE), the quantities checked against what is left, one prise en charge created
     * (type pharmacie, en_attente, motif "Ordonnance ORD-…", shares computePecShares() of the date of today, ordonnance_id),
     * one ordonnance_delivrances row per line, quantite_delivree and the status updated.
     * $request: {lignes: [{ligne_id, quantite, prix_unitaire}]} — lines with quantity 0 are skipped; prix_unitaire empty =
     * reference price (required when the line has none).
     * @return array{pec:array, ordonnance:array, signale:bool, alertes:list<string>}
     * @throws OrdonnanceError 404 / 409 / 422
     */
    public static function dispense(PDO $pdo, array $presta, int $id, array $request, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $orgId = (int)$presta['org_id'];
        $pharmacieId = (int)$presta['prestataire_id'];

        // The request, before any lock.
        $wanted = [];
        $in = $request['lignes'] ?? null;
        if (!is_array($in) || !array_is_list($in)) throw new OrdonnanceError('Indiquez les quantités à délivrer.', 422);
        foreach ($in as $r) {
            if (!is_array($r)) throw new OrdonnanceError('Ligne de délivrance invalide.', 422);
            $ligneId = self::intValue($r['ligne_id'] ?? null);
            $qty = self::intValue($r['quantite'] ?? 0);
            if ($ligneId === null || $ligneId <= 0) throw new OrdonnanceError('Ligne de délivrance invalide.', 422);
            if ($qty === null || $qty < 0 || $qty > self::MAX_QUANTITE) throw new OrdonnanceError('Quantité invalide (nombre entier de 0 à ' . self::MAX_QUANTITE . ').', 422);
            if (isset($wanted[$ligneId])) throw new OrdonnanceError('La même ligne figure deux fois dans la délivrance.', 422);
            $prixIn = $r['prix_unitaire'] ?? null;
            $prix = null;
            if ($prixIn !== null && $prixIn !== '') {
                $prix = self::intValue($prixIn);
                if ($prix === null || $prix < 1 || $prix > Medicaments::MAX_PRIX) throw new OrdonnanceError('Prix unitaire invalide (montant entier en FCFA, supérieur à 0).', 422);
            }
            $wanted[$ligneId] = ['quantite' => $qty, 'prix' => $prix];
        }
        if (!array_filter($wanted, fn($w) => $w['quantite'] > 0)) throw new OrdonnanceError('Indiquez au moins une quantité à délivrer.', 422);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('SELECT * FROM ordonnances WHERE id = ? AND org_id = ? FOR UPDATE');
            $stmt->execute([$id, $orgId]);
            $o = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$o) throw new OrdonnanceError('Ordonnance introuvable', 404);
            if ($why = self::nonDispensable($o, $today)) throw new OrdonnanceError($why[0], $why[1]);

            $stmt = $pdo->prepare('SELECT id, statut FROM adherents WHERE id = ? AND org_id = ?');
            $stmt->execute([(int)$o['adherent_id'], $orgId]);
            $adherent = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$adherent || $adherent['statut'] !== 'actif') throw new OrdonnanceError("L'adhérent n'est plus actif : délivrance impossible.", 409);

            $stmt = $pdo->prepare('SELECT * FROM ordonnance_lignes WHERE ordonnance_id = ? ORDER BY id FOR UPDATE');
            $stmt->execute([$id]);
            $lines = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) $lines[(int)$l['id']] = $l;
            $meds = self::medicamentsFor($pdo, $orgId, $lines);

            $items = [];
            $montant = 0;
            $aboveRef = [];
            $outside = [];
            foreach ($wanted as $ligneId => $w) {
                if (!isset($lines[$ligneId])) throw new OrdonnanceError("Ligne inconnue sur l'ordonnance {$o['numero']}.", 422);
                if ($w['quantite'] <= 0) continue;
                $l = $lines[$ligneId];
                $left = (int)$l['quantite_prescrite'] - (int)$l['quantite_delivree'];
                if ($w['quantite'] > $left) {
                    throw new OrdonnanceError('« ' . $l['libelle'] . ' » : ' . ($left > 0 ? "il reste $left à délivrer" : 'déjà entièrement délivré')
                        . ' (demandé : ' . $w['quantite'] . '). Rechargez l\'ordonnance.', 409);
                }
                $ref = self::referencePrice($l, $l['medicament_id'] !== null ? ($meds[(int)$l['medicament_id']] ?? null) : null);
                $prix = $w['prix'] ?? $ref['prix'];
                if ($prix === null) throw new OrdonnanceError('Prix unitaire requis pour « ' . $l['libelle'] . ' » (hors catalogue).', 422);
                if ($ref['prix'] === null) $outside[] = $l['libelle'] . ' (' . $w['quantite'] . ' × ' . TiersPayant::money($prix) . ')';
                elseif ($prix > $ref['prix']) $aboveRef[] = $l['libelle'] . ' : ' . TiersPayant::money($prix) . ' pour ' . TiersPayant::money($ref['prix']);
                $items[] = ['ligne' => $l, 'quantite' => $w['quantite'], 'prix' => $prix];
                $montant += $w['quantite'] * $prix;
            }
            if ($montant > Medicaments::MAX_PRIX) throw new OrdonnanceError('Montant total trop élevé.', 422);

            // Shares exactly as a portal prise en charge of type pharmacie (barème, annual limit, ceilings).
            $motif = 'Ordonnance ' . $o['numero'];
            $shares = computePecShares($pdo, (int)$o['adherent_id'], $orgId, 'pharmacie', '', $today, $montant,
                ['description' => $motif . ' ' . implode(' ', array_map(fn($it) => $it['ligne']['libelle'], $items))]);
            $alertes = $shares['alertes'];
            $observations = "Délivrance de l'ordonnance {$o['numero']} via portail prestataire par " . ($presta['nom_complet'] ?? $presta['login'] ?? 'la pharmacie');
            if ($shares['delai_attente'] !== null) $observations = TiersPayant::FLAG_DELAI . ' ' . $shares['delai_attente'] . "\n" . $observations;
            if ($outside) {
                $flag = self::FLAG_HORS_CATALOGUE . ' Prix saisi par la pharmacie, hors catalogue : ' . implode(' ; ', $outside);
                $observations = TiersPayant::withFlag($observations, $flag);
                array_unshift($alertes, 'Prix saisi hors catalogue : ' . implode(' ; ', $outside));
            }
            if ($aboveRef) {
                $flag = self::FLAG_PRIX . ' Prix supérieur au catalogue : ' . implode(' ; ', $aboveRef);
                $observations = TiersPayant::withFlag($observations, $flag);
                array_unshift($alertes, 'Prix supérieur au catalogue : ' . implode(' ; ', $aboveRef));
            }

            $insertPec = $pdo->prepare("INSERT INTO prises_en_charge
                    (org_id, numero, adherent_id, prestataire_id, type_acte, sous_type_acte, date_soins, montant_total, taux_couverture, part_ipm,
                     part_adherent, motif, statut, observations, ordonnance_id)
                VALUES (?, ?, ?, ?, 'pharmacie', NULL, ?, ?, ?, ?, ?, ?, 'en_attente', ?, ?)");
            $pecNumero = '';
            for ($attempt = 1; ; $attempt++) {
                $pecNumero = generateNumero('PEC');
                try {
                    $insertPec->execute([$orgId, $pecNumero, (int)$o['adherent_id'], $pharmacieId, $today, $montant, $shares['taux'], $shares['part_ipm'],
                        $shares['part_adherent'], $motif, $observations, $id]);
                    break;
                } catch (PDOException $e) {
                    if (!self::isDuplicate($e, 'numero') || $attempt >= 5) throw $e;
                }
            }
            $pecId = (int)$pdo->lastInsertId();

            $insertDeliv = $pdo->prepare('INSERT INTO ordonnance_delivrances (ordonnance_id, ligne_id, pharmacie_id, utilisateur_prestataire_id, pec_id, quantite, prix_unitaire)
                VALUES (?, ?, ?, ?, ?, ?, ?)');
            $updateLine = $pdo->prepare('UPDATE ordonnance_lignes SET quantite_delivree = quantite_delivree + ? WHERE id = ? AND ordonnance_id = ?');
            foreach ($items as $it) {
                $insertDeliv->execute([$id, (int)$it['ligne']['id'], $pharmacieId, (int)($presta['id'] ?? 0) ?: null, $pecId, $it['quantite'], $it['prix']]);
                $updateLine->execute([$it['quantite'], (int)$it['ligne']['id'], $id]);
                $lines[(int)$it['ligne']['id']]['quantite_delivree'] = (int)$it['ligne']['quantite_delivree'] + $it['quantite'];
            }
            $complete = !array_filter($lines, fn($l) => (int)$l['quantite_delivree'] < (int)$l['quantite_prescrite']);
            $statut = $complete ? 'delivree' : 'partiellement_delivree';
            $pdo->prepare('UPDATE ordonnances SET statut = ? WHERE id = ? AND org_id = ?')->execute([$statut, $id, $orgId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        return [
            'pec' => ['id' => $pecId, 'numero' => $pecNumero, 'montant_total' => $montant, 'taux' => $shares['taux'],
                'part_ipm' => $shares['part_ipm'], 'part_adherent' => $shares['part_adherent']],
            'ordonnance' => ['id' => $id, 'numero' => $o['numero'], 'statut' => $statut, 'statut_label' => self::statutLabel($statut)],
            'signale' => (bool)($outside || $aboveRef || $shares['delai_attente'] !== null),
            'alertes' => $alertes,
        ];
    }

    /** Duplicate-key error on a unique key whose name contains $key. */
    private static function isDuplicate(PDOException $e, string $key): bool
    {
        return ($e->errorInfo[1] ?? null) === 1062 && str_contains((string)($e->errorInfo[2] ?? $e->getMessage()), $key);
    }

    // ── Lookup throttle (portal session) ────────────────

    /** True when this session made too many failed numero lookups lately. */
    public static function lookupThrottled(): bool
    {
        $now = time();
        $fails = array_values(array_filter((array)($_SESSION['_ord_lookup_fails'] ?? []), fn($t) => is_int($t) && $t > $now - self::LOOKUP_FENETRE));
        $_SESSION['_ord_lookup_fails'] = $fails;
        return count($fails) >= self::LOOKUP_MAX_ECHECS;
    }

    public static function lookupFailed(): void
    {
        $fails = (array)($_SESSION['_ord_lookup_fails'] ?? []);
        $fails[] = time();
        $_SESSION['_ord_lookup_fails'] = array_slice($fails, -self::LOOKUP_MAX_ECHECS * 2);
    }
}

/** An ordonnance rule refused the request: French message, HTTP status as the code. */
final class OrdonnanceError extends RuntimeException
{
}

if (!defined('ORDONNANCE_PRESCRIBER_TYPES')) define('ORDONNANCE_PRESCRIBER_TYPES', Ordonnances::PRESCRIBER_TYPES);
if (!defined('ORDONNANCE_DISPENSER_TYPES')) define('ORDONNANCE_DISPENSER_TYPES', Ordonnances::DISPENSER_TYPES);
