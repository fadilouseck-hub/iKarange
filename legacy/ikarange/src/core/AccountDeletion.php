<?php

/**
 * Account-deletion requests made in the mobile apps (Profil › Supprimer mon compte) or on the public page
 * /{tenant}/suppression-compte. Shared by the back-office (Applications mobiles) and database/process_deletion_request.php.
 *
 * Processing a request (matches the public page "Ce qui est supprimé / Ce qui est conservé"):
 *  - deletes app-only data: sessions and QR tokens, devices and preferences, claim drafts, unfinished uploads
 *    (files too), medical-records documents (encrypted files too), feedback messages, assistant usage, quotes;
 *  - online subscription: deletes the applications that never became a contract (draft, cancelled, rejected) with
 *    their questionnaire, identity documents (encrypted files too) and history, the member's in-app notifications
 *    and the log of the e-mails sent to them (.eml copies too);
 *  - removes app access: the member's password is cleared (app and web portal sign-in stop working);
 *  - online applicant who never had a contract (no contract, no application kept, no claim): nothing has to be
 *    retained, so the identity is anonymised as well (names, birth date, phone, photo; login cleared so the e-mail
 *    can be used again; account inactive) and the e-mail / address (adherent_contacts) and the online-subscriber
 *    row are deleted;
 *  - otherwise keeps the insurance records the insurer must retain (member identity, contract, claims, payments,
 *    approvals; for online contracts the approved / active application, invoices and contract PDFs) — they
 *    follow the legal retention period;
 *  - marks the request "processed".
 */
final class AccountDeletion
{
    /** App-only tables emptied for the member (insurance records are not listed here on purpose). */
    public const TABLES = ['mobile_tokens', 'mobile_qr_tokens', 'mobile_devices', 'mobile_preferences', 'mobile_claim_drafts',
        'mobile_feedback', 'mobile_assistant_usage', 'mobile_quotes', 'mobile_uploads', 'mobile_vault_documents'];
    /** Online-subscription data deleted (database/011_subscription_underwriting.sql, when installed). */
    public const SUBSCRIPTION_TABLES = ['sub_applications', 'sub_application_documents', 'sub_notifications', 'sub_mail_log'];
    /** Applications without a contract: deleted. Approved / active ones (and those still under review) are kept. */
    public const DELETABLE_APPLICATION_STATUSES = ['draft', 'cancelled', 'rejected'];
    /** French labels of every table counted by preview() (back-office and CLI). */
    public const LABELS = [
        'mobile_tokens' => 'Sessions de connexion', 'mobile_qr_tokens' => 'QR codes de la carte', 'mobile_devices' => 'Appareils',
        'mobile_preferences' => 'Préférences', 'mobile_claim_drafts' => 'Brouillons de sinistre', 'mobile_feedback' => 'Avis envoyés',
        'mobile_assistant_usage' => "Utilisation de l'assistant", 'mobile_quotes' => 'Devis', 'mobile_uploads' => 'Envois inachevés',
        'mobile_vault_documents' => 'Documents du dossier médical',
        'sub_applications' => 'Demandes de souscription sans contrat (brouillon, annulée, refusée)',
        'sub_application_documents' => 'Pièces jointes de ces demandes', 'sub_notifications' => 'Notifications',
        'sub_mail_log' => 'Journal des e-mails envoyés',
        'adherents' => 'Identité du demandeur sans contrat (nom, date de naissance, téléphone, identifiant) : anonymisée',
        'adherent_contacts' => 'E-mail et adresse du demandeur',
        'mobile_online_subscribers' => 'Inscription à la souscription en ligne',
    ];

    public function __construct(private PDO $pdo, private string $root) {}

    /** The request, or null when it does not exist (or belongs to another organization when $orgId is given). */
    public function find(int $id, ?int $orgId = null): ?array
    {
        $sql = 'SELECT r.*, a.org_id FROM mobile_deletion_requests r JOIN adherents a ON a.id = r.adherent_id WHERE r.id = ?';
        $params = [$id];
        if ($orgId !== null) {
            $sql .= ' AND a.org_id = ?';
            $params[] = $orgId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** What processing would delete: row count per table, the number of files present on disk, and table labels. */
    public function preview(int $memberId): array
    {
        $counts = [];
        foreach (self::TABLES as $table) {
            $count = $this->pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE adherent_id = ?");
            $count->execute([$memberId]);
            $counts[$table] = (int)$count->fetchColumn();
        }
        if ($this->subscriptionInstalled()) {
            $apps = $this->deletableApplications($memberId);
            $counts['sub_applications'] = count($apps);
            $counts['sub_application_documents'] = $apps ? $this->countIn('sub_application_documents', 'application_id', $apps) : 0;
            $counts['sub_notifications'] = $this->countIn('sub_notifications', 'adherent_id', [$memberId]);
            $counts['sub_mail_log'] = count($this->mailLogIds($memberId, $apps));
            $anonymise = $this->anonymisable($memberId);
            $counts['adherents'] = $anonymise ? 1 : 0;
            $counts['adherent_contacts'] = $anonymise ? $this->countIn('adherent_contacts', 'adherent_id', [$memberId]) : 0;
            $counts['mobile_online_subscribers'] = $anonymise ? $this->countIn('mobile_online_subscribers', 'adherent_id', [$memberId]) : 0;
        }
        return ['tables' => $counts, 'files' => count(array_filter($this->files($memberId), 'is_file')),
            'labels' => array_intersect_key(self::LABELS, $counts), 'anonymise' => !empty($counts['adherents'])];
    }

    /** Deletes the app data and clears the password in one transaction, then removes the files. Returns files removed. */
    public function process(int $requestId, int $memberId): int
    {
        $files = $this->files($memberId);
        $this->pdo->beginTransaction();
        try {
            foreach (self::TABLES as $table) {
                $this->pdo->prepare("DELETE FROM `$table` WHERE adherent_id = ?")->execute([$memberId]);
            }
            if ($this->subscriptionInstalled()) {
                $apps = $this->deletableApplications($memberId);
                $mails = $this->mailLogIds($memberId, $apps);
                if ($mails) {
                    $this->pdo->prepare('DELETE FROM sub_mail_log WHERE id IN (' . implode(',', array_fill(0, count($mails), '?')) . ')')->execute($mails);
                }
                if ($apps) {
                    $in = implode(',', array_fill(0, count($apps), '?'));
                    foreach (['sub_application_documents', 'sub_application_events', 'sub_payment_links'] as $table) {
                        $this->pdo->prepare("DELETE FROM `$table` WHERE application_id IN ($in)")->execute($apps);
                    }
                    // Their unpaid provisional contracts (payment before the decision) go with them.
                    $this->pdo->prepare("DELETE FROM mobile_payments WHERE policy_id IN (SELECT policy_id FROM sub_applications WHERE id IN ($in) AND policy_id IS NOT NULL)
                        AND status <> 'succeeded'")->execute($apps);
                    $this->pdo->prepare("DELETE FROM mobile_policies WHERE status = 'cancelled' AND id IN (SELECT policy_id FROM sub_applications WHERE id IN ($in) AND policy_id IS NOT NULL)")
                        ->execute($apps);
                    $this->pdo->prepare("DELETE FROM sub_applications WHERE id IN ($in)")->execute($apps);
                }
                $this->pdo->prepare('DELETE FROM sub_notifications WHERE adherent_id = ?')->execute([$memberId]);
                // Checked after the applications above are deleted: nothing left that the insurer must retain.
                if ($this->anonymisable($memberId)) {
                    $this->pdo->prepare("UPDATE adherents SET nom = 'Compte supprimé', prenom = '', date_naissance = NULL, telephone = NULL, photo = NULL,
                            login = NULL, matricule = ?, statut = 'inactif' WHERE id = ?")
                        ->execute([sprintf('SUPPR-%06d', $memberId), $memberId]);
                    $this->pdo->prepare('DELETE FROM adherent_contacts WHERE adherent_id = ?')->execute([$memberId]);
                    $this->pdo->prepare('DELETE FROM mobile_online_subscribers WHERE adherent_id = ?')->execute([$memberId]);
                }
            }
            $this->pdo->prepare('UPDATE adherents SET password_hash = NULL WHERE id = ?')->execute([$memberId]);
            $this->markStatus($requestId, 'processed');
            $this->pdo->commit();
        } catch (Throwable $error) {
            $this->pdo->rollBack();
            throw $error;
        }
        // Files after the commit: a failed unlink leaves an orphan encrypted file, never a dangling database row.
        $removed = 0;
        foreach ($files as $file) {
            if (is_file($file) && @unlink($file)) $removed++;
        }
        return $removed;
    }

    /** Rejects the request (e.g. identity doubt); nothing is deleted. */
    public function reject(int $requestId): void
    {
        $this->markStatus($requestId, 'rejected');
    }

    private function markStatus(int $requestId, string $status): void
    {
        $stmt = $this->pdo->prepare("UPDATE mobile_deletion_requests SET status = ? WHERE id = ? AND status = 'requested'");
        $stmt->execute([$status, $requestId]);
        if ($stmt->rowCount() !== 1) {
            throw new RuntimeException("Request #$requestId is no longer pending.");
        }
    }

    private function subscriptionInstalled(): bool
    {
        try {
            $this->pdo->query('SELECT 1 FROM sub_applications LIMIT 1');
            return true;
        } catch (PDOException) {
            return false;
        }
    }

    /**
     * A contract the insurer must retain: anything but a provisional contract (payment before the decision) cancelled
     * without any payment received. SQL condition on mobile_policies aliased `p`.
     */
    private const KEPT_POLICY = "(p.status <> 'cancelled' OR EXISTS (SELECT 1 FROM mobile_payments mp WHERE mp.policy_id = p.id AND mp.status = 'succeeded'))";

    /**
     * True for an online applicant with nothing the insurer must retain once the deletable applications are gone:
     * no contract, no other application (under review, approved, active), no claim, no direct-billing approval.
     */
    private function anonymisable(int $memberId): bool
    {
        $checks = [
            'SELECT COUNT(*) FROM mobile_online_subscribers WHERE adherent_id = ?' => true,
            'SELECT COUNT(*) FROM mobile_policies p WHERE p.adherent_id = ? AND ' . self::KEPT_POLICY => false,
            'SELECT COUNT(*) FROM adherent_links WHERE dependent_id = ? OR principal_id = ?' => false,
            'SELECT COUNT(*) FROM remboursements WHERE adherent_id = ?' => false,
            'SELECT COUNT(*) FROM prises_en_charge WHERE adherent_id = ?' => false,
        ];
        foreach ($checks as $sql => $expected) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(array_fill(0, substr_count($sql, '?'), $memberId));
            if (((int)$stmt->fetchColumn() > 0) !== $expected) return false;
        }
        $statuses = self::DELETABLE_APPLICATION_STATUSES;
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sub_applications WHERE adherent_id = ? AND (policy_id IN (SELECT p.id FROM mobile_policies p WHERE '
            . self::KEPT_POLICY . ') OR status NOT IN ('
            . implode(',', array_fill(0, count($statuses), '?')) . '))');
        $stmt->execute([$memberId, ...$statuses]);
        return (int)$stmt->fetchColumn() === 0;
    }

    /** Ids of the member's applications that never became a contract. */
    private function deletableApplications(int $memberId): array
    {
        $statuses = self::DELETABLE_APPLICATION_STATUSES;
        $stmt = $this->pdo->prepare('SELECT id FROM sub_applications WHERE adherent_id = ? AND (policy_id IS NULL OR policy_id NOT IN (SELECT p.id FROM mobile_policies p WHERE '
            . self::KEPT_POLICY . ')) AND status IN ('
            . implode(',', array_fill(0, count($statuses), '?')) . ')');
        $stmt->execute([$memberId, ...$statuses]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Mail-log rows of the member, and those (staff e-mails included) of the applications being deleted. */
    private function mailLogIds(int $memberId, array $applicationIds): array
    {
        $sql = 'SELECT id FROM sub_mail_log WHERE adherent_id = ?';
        if ($applicationIds) $sql .= ' OR application_id IN (' . implode(',', array_fill(0, count($applicationIds), '?')) . ')';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$memberId, ...$applicationIds]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function countIn(string $table, string $column, array $ids): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE `$column` IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        return (int)$stmt->fetchColumn();
    }

    /** Medical-records files, unfinished uploads, documents of deleted applications and .eml copies stored for the member. */
    private function files(int $memberId): array
    {
        $vault = $this->pdo->prepare('SELECT path FROM mobile_vault_documents WHERE adherent_id = ?');
        $vault->execute([$memberId]);
        $files = array_map(fn($p) => $this->root . '/storage/uploads/' . $p, $vault->fetchAll(PDO::FETCH_COLUMN));
        $uploads = $this->pdo->prepare('SELECT id FROM mobile_uploads WHERE adherent_id = ?');
        $uploads->execute([$memberId]);
        foreach ($uploads->fetchAll(PDO::FETCH_COLUMN) as $uploadId) {
            $files[] = $this->root . '/storage/uploads/mobile-tmp/' . preg_replace('/[^a-f0-9]/', '', $uploadId) . '.part';
        }
        if ($this->subscriptionInstalled()) {
            $apps = $this->deletableApplications($memberId);
            if ($apps) {
                $stmt = $this->pdo->prepare('SELECT path FROM sub_application_documents WHERE application_id IN (' . implode(',', array_fill(0, count($apps), '?')) . ')');
                $stmt->execute($apps);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $path) {
                    if (!str_contains((string)$path, '..')) $files[] = $this->root . '/storage/' . ltrim((string)$path, '/');
                }
            }
            $mails = $this->mailLogIds($memberId, $apps);
            if ($mails) {
                $stmt = $this->pdo->prepare('SELECT file FROM sub_mail_log WHERE file IS NOT NULL AND id IN (' . implode(',', array_fill(0, count($mails), '?')) . ')');
                $stmt->execute($mails);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $file) $files[] = $this->root . '/storage/mail/' . basename((string)$file);
            }
        }
        return $files;
    }
}
