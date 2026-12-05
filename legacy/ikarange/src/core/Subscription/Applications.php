<?php

/**
 * Online-subscription applications (DESIGN §1, §4, §5, §6, §9): the service used by the mobile API, the
 * back-office and the CLI. Every query is scoped by the organization given to the constructor.
 *
 * Applicant (mobile API):
 *   currentFor($adherentId), saveDraft($adherentId, $input), attachDocument(…), deleteDocument(…),
 *   submit($adherentId, $declarationVersion, $accepted), cancel($adherentId), toPublic($app)
 * Staff (back-office):
 *   queue($status, $search), counts(), staffView($id), documentFile($documentId),
 *   preview($id, $decision), approve($id, $decision, $note, $userId), requestInfo($id, $message, $userId),
 *   reject($id, $reason, $userId), resendPaymentLink($id, $userId),
 *   recordManualPayment($id, $method, $reference, $date, $amount, $userId)
 * Payment:
 *   activateFromPayment($paymentId) — after a succeeded payment (checkout, e-mail link page, manual payment);
 *   paymentLink($token), createLinkPayment($token, $method, $phone) — public payment-link page
 * Documents:
 *   contractPdf($policyId), invoicePdf($policyId)
 *
 * Business errors are SubscriptionException (HTTP status, code, message, fields). An application row returned by
 * find()/currentFor() has its JSON columns decoded (data, estimate, assessment, decision, ai_review, message).
 * State changes run on the locked application / contract row (or a conditional update): two requests at the same
 * moment (two staff sessions, staff and applicant) never both succeed; the second gets 409 (invalid_status,
 * already_paid, not_editable, not_cancellable, or busy on a lock conflict).
 */
final class SubscriptionApplications
{
    /** Spouses per application: polygamous households (Senegal) declare several. */
    /** Fallback when the maxSpouses setting is missing (settings → Barèmes de cotation › Paramètres). */
    public const MAX_SPOUSES = 4;

    private const SINGLE_DOCUMENTS = ['photo', 'identity', 'birth_certificate'];
    private const MAX_DOCUMENTS = 40;
    public const MANUAL_METHODS = ['cash' => 'Espèces', 'transfer' => 'Virement', 'cheque' => 'Chèque'];
    public const ONLINE_METHODS = ['wave' => 'Wave', 'orange_money' => 'Orange Money', 'card' => 'Carte bancaire'];
    /** Default approval message stored by earlier versions (now computed by toPublic() in the reader's language). */
    private const LEGACY_APPROVAL_MESSAGE = 'Votre demande est acceptée. Réglez votre cotisation pour activer votre contrat.';

    private SubscriptionSettings $settings;
    private SubscriptionCatalog $catalog;
    private SubscriptionMatrix $matrix;
    private SubscriptionNotifier $notifier;
    /** The questionnaire in the service language (labels localized, DESIGN §5). */
    private array $questionnaire;
    /** @var array<string,array> questionnaire per language */
    private array $questionnaires = [];

    public function __construct(private PDO $pdo, private int $orgId, private string $lang = 'fr', ?Mailer $mailer = null)
    {
        SubscriptionSetup::ensure($pdo, $orgId);
        $this->settings = new SubscriptionSettings($pdo, $orgId);
        $this->catalog = new SubscriptionCatalog($pdo, $orgId);
        $this->matrix = new SubscriptionMatrix($pdo, $orgId);
        $this->notifier = new SubscriptionNotifier($pdo, $orgId, $mailer);
        $this->questionnaire = $this->questionnaireIn($this->lang);
    }

    public function orgId(): int { return $this->orgId; }
    public function settings(): SubscriptionSettings { return $this->settings; }
    public function catalog(): SubscriptionCatalog { return $this->catalog; }
    public function matrix(): SubscriptionMatrix { return $this->matrix; }
    public function notifier(): SubscriptionNotifier { return $this->notifier; }

    /** GET subscription/questionnaire (rules from the organization's settings), in the service language. */
    public function questionnaire(): array
    {
        return SubscriptionQuestionnaire::publicJson($this->questionnaire, $this->settings->all(), $this->lang);
    }

    /** Public products (GET products). */
    public function products(): array
    {
        $waiting = $this->settings->waitingPeriodLabels($this->lang);
        return array_map(fn($f) => SubscriptionCatalog::publicProduct($f, $waiting), $this->catalog->formulas());
    }

    public function engine(?string $lang = null, ?string $today = null): UnderwritingEngine
    {
        $lang ??= $this->lang;
        return new UnderwritingEngine($this->questionnaireIn($lang), $this->matrix->activeData(), $this->settings->all(), $lang, $today);
    }

    /** The committed questionnaire with its labels in $lang ('fr' = the bulletin's wording) and the documentRules setting applied. */
    private function questionnaireIn(string $lang): array
    {
        return $this->questionnaires[$lang] ??= SubscriptionQuestionnaire::withDocumentRules(
            SubscriptionQuestionnaire::localize(SubscriptionQuestionnaire::load(), $lang), $this->settings->all());
    }

    // ── Reading ─────────────────────────────────────────

    public function find(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_applications WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->decodeRow($row) : null;
    }

    /** The latest non-cancelled application of the applicant, or null. */
    public function currentFor(int $adherentId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM sub_applications WHERE adherent_id = ? AND org_id = ? AND status <> 'cancelled' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$adherentId, $this->orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->decodeRow($row) : null;
    }

    /** The application that created a contract, or null (legacy test contracts have none). */
    /**
     * The member's latest cancelled application while a refund of a payment made before the decision is still owed, so the
     * app can show it (payment.refund) until staff mark it refunded. Null once a newer application exists.
     */
    public function cancelledAwaitingRefund(int $adherentId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM sub_applications WHERE adherent_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$adherentId, $this->orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'cancelled' || (int)($row['refund_amount'] ?? 0) <= 0 || $row['refunded_at'] !== null) return null;
        return $this->decodeRow($row);
    }

    public function forPolicy(int $policyId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_applications WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$policyId, $this->orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->decodeRow($row) : null;
    }

    /**
     * Back-office queue. $status: one status, 'open' (submitted + info_requested + approved) or null (all but drafts).
     * @return list<array> rows {id, number, status, statusLabel, applicant, email, formula, members, totalPremium, decision, needsReview, submittedAt, decidedAt, createdAt, updatedAt}
     */
    public function queue(?string $status = null, ?string $search = null, int $limit = 200): array
    {
        $where = ['s.org_id = ?'];
        $params = [$this->orgId];
        if ($status === 'open') {
            $where[] = "s.status IN ('submitted', 'info_requested', 'approved')";
        } elseif ($status === 'refund') {
            $where[] = 's.refund_amount > 0 AND s.refunded_at IS NULL';
        } elseif ($status !== null && $status !== '' && in_array($status, SubSupport::STATUSES, true)) {
            $where[] = 's.status = ?';
            $params[] = $status;
        } else {
            $where[] = "s.status <> 'draft'";
        }
        if ($search !== null && trim($search) !== '') {
            $where[] = '(s.number LIKE ? OR a.nom LIKE ? OR a.prenom LIKE ? OR c.email LIKE ? OR CONCAT(a.prenom, \' \', a.nom) LIKE ?)';
            $like = '%' . trim($search) . '%';
            array_push($params, $like, $like, $like, $like, $like);
        }
        $stmt = $this->pdo->prepare('SELECT s.id, s.number, s.status, s.total_premium, s.submitted_at, s.decided_at, s.created_at, s.updated_at,
                JSON_LENGTH(s.data, \'$.members\') AS members, JSON_UNQUOTE(JSON_EXTRACT(s.assessment, \'$.decision\')) AS decision,
                JSON_EXTRACT(s.assessment, \'$.needsReview\') AS needs_review, f.name AS formula, a.prenom, a.nom, c.email,
                IF(s.refund_amount > 0 AND s.refunded_at IS NULL, s.refund_amount, 0) AS refund_due,
                (SELECT COALESCE(SUM(mp.amount), 0) FROM mobile_payments mp JOIN mobile_policies pol ON pol.id = mp.policy_id
                    WHERE mp.policy_id = s.policy_id AND mp.status = \'succeeded\' AND pol.status = \'pending_review\') AS held
            FROM sub_applications s
            JOIN adherents a ON a.id = s.adherent_id
            LEFT JOIN adherent_contacts c ON c.adherent_id = s.adherent_id
            LEFT JOIN sub_formulas f ON f.id = s.formula_id AND f.org_id = s.org_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY COALESCE(s.submitted_at, s.created_at) DESC, s.id DESC LIMIT ' . max(1, min(1000, $limit)));
        $stmt->execute($params);
        return array_map(fn($r) => [
            'id' => (int)$r['id'], 'number' => $r['number'], 'status' => $r['status'], 'statusLabel' => SubSupport::status($r['status'], 'fr')['label'],
            'applicant' => trim($r['prenom'] . ' ' . $r['nom']), 'email' => $r['email'], 'formula' => $r['formula'],
            'members' => (int)$r['members'], 'totalPremium' => $r['total_premium'] !== null ? (int)$r['total_premium'] : null,
            'decision' => $r['decision'], 'needsReview' => $r['needs_review'] === 'true',
            'refundDue' => (int)$r['refund_due'], 'heldAmount' => (int)$r['held'],
            'submittedAt' => $r['submitted_at'], 'decidedAt' => $r['decided_at'], 'createdAt' => $r['created_at'], 'updatedAt' => $r['updated_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Count per status (every status present, 0 when none). */
    public function counts(): array
    {
        $counts = array_fill_keys(SubSupport::STATUSES, 0);
        $stmt = $this->pdo->prepare('SELECT status, COUNT(*) AS n FROM sub_applications WHERE org_id = ? GROUP BY status');
        $stmt->execute([$this->orgId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[$r['status']] = (int)$r['n'];
        // Not a status: refunds owed to applicants (payment before the decision), shown as a separate filter.
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sub_applications WHERE org_id = ? AND refund_amount > 0 AND refunded_at IS NULL');
        $stmt->execute([$this->orgId]);
        $counts['refund'] = (int)$stmt->fetchColumn();
        return $counts;
    }

    /** Audit trail with staff names. */
    public function events(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT e.id, e.actor, e.event, e.note, e.user_id, e.created_at, u.full_name AS user_name
            FROM sub_application_events e LEFT JOIN users u ON u.id = e.user_id
            WHERE e.application_id = ? AND e.org_id = ? ORDER BY e.id');
        $stmt->execute([$applicationId, $this->orgId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function logEvent(int $applicationId, string $actor, string $event, ?string $note = null, ?int $userId = null): void
    {
        $this->pdo->prepare('INSERT INTO sub_application_events (org_id, application_id, actor, event, note, user_id) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $applicationId, $actor, $event, $note, $userId]);
    }

    // ── Applicant: draft ────────────────────────────────

    /**
     * PUT subscription/application: creates the draft when the applicant has none, otherwise updates it.
     * Partial members / answers are kept; what is still needed is reported by requirements().
     * @throws SubscriptionException 409 not_editable, 422 invalid_request
     */
    public function saveDraft(int $adherentId, array $input): array
    {
        $app = $this->currentFor($adherentId);
        if ($app && !in_array($app['status'], SubSupport::EDITABLE, true)) {
            throw new SubscriptionException(409, 'not_editable', $this->t('Votre demande ne peut plus être modifiée.', 'Your application can no longer be changed.'));
        }
        $adherent = $this->adherent($adherentId);
        if (!$adherent) throw new SubscriptionException(404, 'not_found', $this->t('Compte introuvable.', 'Account not found.'));
        $fields = [];

        $formula = null;
        if (array_key_exists('productId', $input) && $input['productId'] !== null && $input['productId'] !== '') {
            $formula = $this->catalog->formulaByPublicId((string)$input['productId']);
            if (!$formula) $fields['productId'] = $this->t('Formule inconnue.', 'Unknown plan.');
        } elseif ($app && $app['formula_id']) {
            $formula = $this->catalog->formula((int)$app['formula_id']);
        } else {
            $fields['productId'] = $this->t('Choisissez une formule.', 'Choose a plan.');
        }

        $coverage = $formula['coverageRate'] ?? null;
        if ($formula && isset($input['coverageRate']) && $input['coverageRate'] !== null && (int)$input['coverageRate'] !== $formula['coverageRate']) {
            $fields['coverageRate'] = $this->t('Taux de couverture non proposé pour cette formule.', 'Coverage rate not offered for this plan.');
        }
        $territory = null;
        if ($formula) {
            $codes = array_column($formula['territorialities'], 'code');
            $territory = (string)($input['territoriality'] ?? '') !== '' ? (string)$input['territoriality'] : ($app['territoriality'] ?? null);
            if ($territory === null || !in_array($territory, $codes, true)) {
                if ((string)($input['territoriality'] ?? '') !== '') $fields['territoriality'] = $this->t('Territorialité non proposée pour cette formule.', 'Territory not offered for this plan.');
                $territory = $codes[0] ?? null;
            }
        }

        $members = array_key_exists('members', $input)
            ? $this->normalizeMembers($input['members'], $adherent, $fields)
            : ($app['data']['members'] ?? [$this->defaultPrincipal($adherent)]);
        // Spouse and dependants limits of the resulting formula, also when only the formula changes (DESIGN §1.4).
        if (!isset($fields['members']) && ($error = $this->membersError($members, $formula)) !== null) $fields['members'] = $error;
        $general = array_key_exists('general', $input)
            ? SubscriptionQuestionnaire::normalizeAnswers(SubscriptionQuestionnaire::generalIndex($this->questionnaire), $input['general'])
            : ($app['data']['general'] ?? []);
        if ($fields) throw new SubscriptionException(422, 'invalid_request', reset($fields), $fields);

        $data = ['members' => $members, 'general' => $general];
        $id = $this->transaction(function () use ($app, $adherentId, $formula, $coverage, $territory, $data): int {
            if (!$app) {
                $this->pdo->prepare("INSERT INTO sub_applications (org_id, adherent_id, status, formula_id, coverage_rate, territoriality, data) VALUES (?, ?, 'draft', ?, ?, ?, ?)")
                    ->execute([$this->orgId, $adherentId, $formula['id'] ?? null, $coverage, $territory, SubSupport::json($data)]);
                $id = (int)$this->pdo->lastInsertId();
                $this->pdo->prepare('UPDATE sub_applications SET number = ? WHERE id = ?')->execute([sprintf('DEM-%s-%05d', date('Y'), $id), $id]);
                $this->logEvent($id, 'applicant', 'created');
                return $id;
            }
            // Re-checked under the row lock: the application may have been submitted or decided meanwhile.
            $locked = $this->lockApplication((int)$app['id']);
            if (!$locked || !in_array($locked['status'], SubSupport::EDITABLE, true)) {
                throw new SubscriptionException(409, 'not_editable', $this->t('Votre demande ne peut plus être modifiée.', 'Your application can no longer be changed.'));
            }
            $this->pdo->prepare('UPDATE sub_applications SET formula_id = ?, coverage_rate = ?, territoriality = ?, data = ? WHERE id = ? AND org_id = ?')
                ->execute([$formula['id'] ?? null, $coverage, $territory, SubSupport::json($data), $locked['id'], $this->orgId]);
            return (int)$locked['id'];
        });
        if ($app) {
            // Documents of beneficiaries removed from the draft.
            $refs = array_column($members, 'ref');
            foreach ($this->documentRows($id) as $doc) {
                if (!in_array($doc['member_ref'], $refs, true)) $this->removeDocument($doc);
            }
        }
        $this->storeEvaluation($id);
        return $this->find($id);
    }

    /**
     * Attaches a file (already validated as JPEG/PNG/WebP/PDF by the caller) to a beneficiary. Stored encrypted.
     * @throws SubscriptionException
     */
    public function attachDocument(int $adherentId, string $memberRef, string $kind, string $fileName, string $mime, string $content): array
    {
        $app = $this->editableFor($adherentId);
        $fields = [];
        if (!in_array($memberRef, array_column($app['data']['members'] ?? [], 'ref'), true)) $fields['memberRef'] = $this->t('Bénéficiaire inconnu.', 'Unknown beneficiary.');
        $label = SubscriptionQuestionnaire::documentLabel($this->questionnaire, $kind);
        if ($label === null) $fields['kind'] = $this->t('Type de document inconnu.', 'Unknown document type.');
        if ($fields) throw new SubscriptionException(422, 'invalid_request', reset($fields), $fields);
        if (!SecureFiles::available()) {
            throw new SubscriptionException(503, 'storage_unavailable', $this->t("L'envoi de documents est momentanément indisponible.", 'Document upload is temporarily unavailable.'));
        }
        if (in_array($kind, self::SINGLE_DOCUMENTS, true)) {
            foreach ($this->documentRows((int)$app['id']) as $doc) {
                if ($doc['member_ref'] === $memberRef && $doc['kind'] === $kind) $this->removeDocument($doc);
            }
        }
        if (count($this->documentRows((int)$app['id'])) >= self::MAX_DOCUMENTS) {
            throw new SubscriptionException(422, 'too_many_files', $this->t('Nombre maximal de documents atteint.', 'Maximum number of documents reached.'));
        }
        $path = SecureFiles::newPath('subscriptions/' . $this->orgId . '/applications/' . (int)$app['id']);
        SecureFiles::put($path, $content);
        $this->pdo->prepare('INSERT INTO sub_application_documents (org_id, application_id, adherent_id, member_ref, kind, file_name, mime_type, size, path) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $app['id'], $adherentId, $memberRef, $kind, mb_substr(basename($fileName) ?: 'document', 0, 255), $mime, strlen($content), $path]);
        $id = (int)$this->pdo->lastInsertId();
        return $this->documentJson(['id' => $id, 'member_ref' => $memberRef, 'kind' => $kind, 'file_name' => basename($fileName) ?: 'document', 'created_at' => gmdate('Y-m-d H:i:s')]);
    }

    /** @throws SubscriptionException 404 / 409 */
    public function deleteDocument(int $adherentId, int $documentId): void
    {
        $app = $this->currentFor($adherentId);
        $doc = null;
        if ($app) {
            foreach ($this->documentRows((int)$app['id']) as $row) {
                if ((int)$row['id'] === $documentId) $doc = $row;
            }
        }
        if (!$doc) throw new SubscriptionException(404, 'not_found', $this->t('Document introuvable.', 'Document not found.'));
        if (!in_array($app['status'], SubSupport::EDITABLE, true)) {
            throw new SubscriptionException(409, 'not_editable', $this->t('Votre demande ne peut plus être modifiée.', 'Your application can no longer be changed.'));
        }
        $this->removeDocument($doc);
    }

    /**
     * POST subscription/application/submit.
     * @throws SubscriptionException 404, 409 not_editable, 422 invalid_request / incomplete (fields.missing)
     */
    public function submit(int $adherentId, string $declarationVersion, bool $accepted): array
    {
        $app = $this->editableFor($adherentId);
        $declaration = $this->questionnaire['declaration'] ?? [];
        if (!$accepted) {
            throw new SubscriptionException(422, 'invalid_request', $this->t('Vous devez accepter la déclaration.', 'You must accept the declaration.'),
                ['acceptedDeclaration' => $this->t('Vous devez accepter la déclaration.', 'You must accept the declaration.')]);
        }
        if ($declarationVersion !== (string)($declaration['version'] ?? '')) {
            throw new SubscriptionException(422, 'invalid_request', $this->t('La déclaration a changé : relisez-la et acceptez-la à nouveau.', 'The declaration has changed: read and accept it again.'),
                ['declarationVersion' => $this->t('Version de la déclaration périmée.', 'Outdated declaration version.')]);
        }
        $this->transaction(function () use ($app, $declarationVersion): void {
            // Checked on the locked row: what is submitted is exactly what was checked.
            $app = $this->lockApplication((int)$app['id']);
            if (!$app || !in_array($app['status'], SubSupport::EDITABLE, true)) {
                throw new SubscriptionException(409, 'not_editable', $this->t('Votre demande ne peut plus être modifiée.', 'Your application can no longer be changed.'));
            }
            $missing = $this->requirements($app)['missing'];
            if ($missing) {
                throw new SubscriptionException(422, 'incomplete', $this->t('Votre demande est incomplète.', 'Your application is incomplete.'), ['missing' => implode("\n", $missing)]);
            }
            $result = $this->evaluate($app, [], false, 'fr');
            $this->pdo->prepare("UPDATE sub_applications SET status = 'submitted', submitted_at = UTC_TIMESTAMP(), questionnaire_version = ?, declaration_version = ?,
                    declaration_accepted_at = UTC_TIMESTAMP(), matrix_version = ?, estimate = ?, assessment = ?, total_premium = ?, message = NULL
                    WHERE id = ? AND org_id = ?")
                ->execute([(string)($this->questionnaire['version'] ?? ''), $declarationVersion, $result['assessment']['matrixVersion'],
                    SubSupport::json($result['estimate']), SubSupport::json($result['assessment']), $result['assessment']['totalPremium'], $app['id'], $this->orgId]);
            $this->logEvent((int)$app['id'], 'applicant', $app['status'] === 'info_requested' ? 'resubmitted' : 'submitted');
        });
        $app = $this->find((int)$app['id']);
        $result = ['assessment' => $app['assessment']];
        // No medical review needed: accepted at once, straight to payment (the approval sends the payment link).
        $assessment = $result['assessment'];
        if ($this->settings->get('autoApprove') && in_array($assessment['decision'] ?? '', ['standard', 'surcharge'], true)
            && empty($assessment['needsReview']) && !empty($assessment['matrixLoaded'])) {
            try {
                $approved = $this->approve((int)$app['id'], [], null, null, true);
                $this->notifier->send('application_submitted_staff', $this->notifier->insurerRecipients($this->settings->all()), $this->mailVars($approved) + [
                    'total' => $approved['total_premium'] ?? $assessment['totalPremium'], 'applicantName' => $this->applicantName($approved),
                    'members' => count($approved['data']['members'] ?? []), 'decision' => $this->decisionLabel($assessment['decision']) . ' — acceptée automatiquement',
                    'adminUrl' => SubSupport::appUrl() . '/souscriptions/' . (int)$app['id'],
                ], (int)$app['id'], null, 'fr');
                return $approved;
            } catch (SubscriptionException) {
                // Not approvable as is (missing price, zero premium…): stays submitted for the insurer.
            }
        }

        // Payment before the insurer's decision (setting payBeforeReview): a provisional contract `pending_review` at the
        // estimated total; a payment on it is held until the decision (see approve(), reject(), cancel()).
        $this->openProvisionalContract($app);
        $app = $this->find((int)$app['id']);

        $vars = $this->mailVars($app) + ['total' => $result['assessment']['totalPremium']];
        $this->notifier->send('application_submitted', array_filter([$this->notifier->memberEmail($adherentId)]), $vars, (int)$app['id'], $adherentId, $this->memberLang($adherentId));
        $this->notifier->send('application_submitted_staff', $this->notifier->insurerRecipients($this->settings->all()), $vars + [
            'applicantName' => $this->applicantName($app), 'members' => count($app['data']['members'] ?? []),
            'decision' => $this->decisionLabel($result['assessment']['decision']), 'adminUrl' => SubSupport::appUrl() . '/souscriptions/' . (int)$app['id'],
        ], (int)$app['id'], null, 'fr');
        $this->notifier->notify($adherentId, 'subscription', $this->t('Demande envoyée', 'Application sent'),
            sprintf($this->t("Votre demande %s a été transmise à l'assureur. Vous serez informé(e) de sa décision.", 'Your application %s was sent to the insurer. You will be told about the decision.'), $app['number']),
            'subscription', 'app_' . $app['id']);
        SubscriptionAiReview::schedule($this->pdo, $this->orgId, (int)$app['id']);
        return $app;
    }

    /** POST subscription/application/cancel (before approval only). @throws SubscriptionException */
    public function cancel(int $adherentId): array
    {
        $app = $this->currentFor($adherentId);
        if (!$app) throw new SubscriptionException(404, 'not_found', $this->t('Aucune demande en cours.', 'No application in progress.'));
        if (!in_array($app['status'], ['draft', 'submitted', 'info_requested'], true)) {
            throw new SubscriptionException(409, 'not_cancellable', $this->t('Cette demande ne peut plus être annulée.', 'This application can no longer be cancelled.'));
        }
        $this->transaction(function () use ($app): void {
            // Conditional update: an approval committed meanwhile (staff) wins and the applicant gets 409.
            $this->lockProvisional($app);
            $stmt = $this->pdo->prepare("UPDATE sub_applications SET status = 'cancelled', cancelled_at = UTC_TIMESTAMP()
                WHERE id = ? AND org_id = ? AND status IN ('draft', 'submitted', 'info_requested')");
            $stmt->execute([$app['id'], $this->orgId]);
            if ($stmt->rowCount() !== 1) {
                throw new SubscriptionException(409, 'not_cancellable', $this->t('Cette demande ne peut plus être annulée.', 'This application can no longer be cancelled.'));
            }
            $this->logEvent((int)$app['id'], 'applicant', 'cancelled');
            $this->closeProvisional($app, null);
        });
        return $this->find((int)$app['id']);
    }

    // ── Evaluation ──────────────────────────────────────

    /** Engine result {assessment, estimate} for an application (decision overrides optional). */
    public function evaluate(array $app, ?array $decision = null, bool $final = false, ?string $lang = null): array
    {
        $formula = $app['formula_id'] ? $this->catalog->formula((int)$app['formula_id']) : null;
        return $this->engine($lang)->assess($app['data'], $formula, $decision ?? [], $final);
    }

    /**
     * What still prevents submission and the documents expected per beneficiary.
     * @return array{missing: list<string>, requiredDocuments: list<array>}
     */
    public function requirements(array $app): array
    {
        $missing = [];
        $required = [];
        $formula = $app['formula_id'] ? $this->catalog->formula((int)$app['formula_id']) : null;
        if (!$formula || !$formula['isActive']) $missing[] = $this->t('Formule à choisir', 'Plan to choose');
        $members = $app['data']['members'] ?? [];
        if (!array_filter($members, fn($m) => ($m['relation'] ?? '') === 'principal')) $missing[] = $this->t('Assuré principal', 'Main policyholder');
        // Limits of the formula (they may have changed since the beneficiaries were entered).
        if (($error = $this->membersError($members, $formula)) !== null) $missing[] = $this->t('Bénéficiaires : ', 'Beneficiaries: ') . $error;
        $memberIndex = SubscriptionQuestionnaire::memberIndex($this->questionnaire);
        $documents = $this->documentRows((int)$app['id']);
        foreach ($members as $m) {
            $short = SubSupport::memberShortName($m, $this->lang);
            $fieldsMissing = [];
            if (trim((string)($m['firstName'] ?? '')) === '') $fieldsMissing[] = $this->t('prénom', 'first name');
            if (trim((string)($m['lastName'] ?? '')) === '') $fieldsMissing[] = $this->t('nom', 'last name');
            $age = SubSupport::age($m['birthDate'] ?? null);
            if ($age === null) $fieldsMissing[] = $this->t('date de naissance', 'birth date');
            $gender = in_array($m['gender'] ?? null, ['F', 'M'], true) ? $m['gender'] : null;
            if ($gender === null) $fieldsMissing[] = $this->t('sexe', 'sex');
            if ($fieldsMissing) $missing[] = sprintf($this->t('Informations de %s : %s', 'Details for %s: %s'), $short, implode(', ', $fieldsMissing));

            $answers = array_column($m['answers'] ?? [], null, 'questionId');
            $expected = SubscriptionQuestionnaire::documentsFor($this->questionnaire, $age, SubscriptionQuestionnaire::adultAge($this->questionnaire, $this->settings->all()));
            foreach ($memberIndex as $q) {
                if (empty($q['required']) || !SubscriptionQuestionnaire::applies($q, $gender, $age)) continue;
                if (($q['kind'] ?? '') === 'document') {
                    // Answered by attaching a document of its documentKind (reported once when that document is itself required).
                    $kind = (string)($q['documentKind'] ?? $q['id']);
                    $alsoRequired = (bool)array_filter($expected, fn($d) => $d['kind'] === $kind && $d['required']);
                    $attached = (bool)array_filter($documents, fn($d) => $d['member_ref'] === ($m['ref'] ?? '') && $d['kind'] === $kind);
                    if (!$attached && !$alsoRequired && !isset($answers[$q['id']])) {
                        $missing[] = sprintf($this->t('Documents de %s : %s', 'Documents for %s: %s'), $short, $q['label']);
                    }
                    continue;
                }
                $answer = $answers[$q['id']] ?? null;
                if ($answer === null) {
                    $missing[] = sprintf($this->t('Questionnaire de %s : %s', 'Questionnaire for %s: %s'), $short, $q['label']);
                } elseif (($q['kind'] ?? '') === 'pathologies' && $answer['value'] === 'true' && empty($answer['items'])) {
                    $missing[] = sprintf($this->t('Questionnaire de %s : %s (précisez les affections)', 'Questionnaire for %s: %s (select the conditions)'), $short, $q['label']);
                }
            }
            foreach ($expected as $doc) {
                $provided = (bool)array_filter($documents, fn($d) => $d['member_ref'] === ($m['ref'] ?? '') && $d['kind'] === $doc['kind']);
                $required[] = ['memberRef' => $m['ref'] ?? '', 'kind' => $doc['kind'], 'label' => $doc['label'] . ' — ' . SubSupport::memberName($m, $this->lang),
                    'required' => (bool)$doc['required'], 'provided' => $provided];
                if ($doc['required'] && !$provided) $missing[] = sprintf($this->t('Documents de %s : %s', 'Documents for %s: %s'), $short, $doc['label']);
            }
        }
        $general = array_column($app['data']['general'] ?? [], null, 'questionId');
        foreach ($this->questionnaire['general'] ?? [] as $q) {
            if (!empty($q['required']) && !isset($general[$q['id']])) $missing[] = sprintf($this->t('Questions générales : %s', 'General questions: %s'), $q['label']);
        }
        return ['missing' => $missing, 'requiredDocuments' => $required];
    }

    // ── Staff ───────────────────────────────────────────

    /** Live recomputation with a decision (back-office decision editor). Nothing is saved. */
    public function preview(int $id, array $decision): array
    {
        $app = $this->mustFind($id);
        return $this->evaluate($app, $this->normalizeDecision($decision, $app), true, 'fr');
    }

    /**
     * Approves a submitted application: contract `pending_payment` + payment link (e-mail + app). Returns the
     * application. Only from `submitted`: while information is requested the applicant may be editing, and what is
     * approved must be what they resubmitted under the declaration (DESIGN §1 step 9, §4).
     * Runs on the locked application row, so a concurrent approval, request for information, rejection or
     * cancellation by the applicant gets 409 instead of a second contract.
     * $automatic: accepted at submission by the autoApprove setting (event `auto_approved`, actor `system`).
     * @throws SubscriptionException 404, 409 invalid_status / busy, 422 incomplete / price_missing / principal_refused / no_premium
     */
    public function approve(int $id, array $decision, ?string $note, ?int $userId, bool $automatic = false): array
    {
        $note = trim((string)$note) !== '' ? mb_substr(trim((string)$note), 0, 2000) : null;
        $before = $this->mustFind($id);
        [$number, $link, $activation] = $this->transaction(function () use ($id, $decision, $note, $userId, $automatic, $before): array {
            // Lock order shared with the payment paths: contract, then application.
            $provisional = $this->lockProvisional($before);
            $app = $this->lockApplication($id);
            if (!$app) throw new SubscriptionException(404, 'not_found', 'Demande introuvable.');
            $this->assertStatus($app, ['submitted']);
            // Safety net: what the applicant could not submit cannot become a contract (formula limits, answers, documents).
            $missing = $this->requirements($app)['missing'];
            if ($missing) {
                throw new SubscriptionException(422, 'incomplete', 'Demande incomplète : ' . $missing[0] . (count($missing) > 1 ? ' (+' . (count($missing) - 1) . ')' : '')
                    . '. Demandez les compléments au demandeur.', ['missing' => implode("\n", $missing)]);
            }
            $decision = $this->normalizeDecision($decision, $app);
            if ($note !== null) $decision['note'] = $note;
            $result = $this->evaluate($app, $decision, true, 'fr');
            $assessment = $result['assessment'];
            $principal = null;
            foreach ($assessment['members'] as $m) {
                if ($m['relation'] === 'principal') $principal = $m;
                if ($m['accepted'] && $m['priceMissing']) {
                    throw new SubscriptionException(422, 'price_missing', sprintf("Tarif manquant pour %s : complétez le barème ou refusez ce bénéficiaire.", $m['fullName']));
                }
            }
            if (!$principal || !$principal['accepted']) {
                throw new SubscriptionException(422, 'principal_refused', "L'assuré principal doit être accepté (sinon refusez la demande).");
            }
            if ($assessment['totalPremium'] <= 0) throw new SubscriptionException(422, 'no_premium', 'La prime totale est nulle.');
            $formula = $this->catalog->formula((int)$app['formula_id']);
            if (!$formula) throw new SubscriptionException(422, 'invalid_product', 'Formule introuvable.');
            $settings = $this->settings->all();
            $estimateEn = $this->evaluate($app, $decision, true, 'en')['estimate'];
            $snapshot = $this->buildSnapshot($app, $formula, $result, $estimateEn, $note, $userId);

            $keep = $provisional ? (int)$provisional['id'] : 0;
            $this->pdo->prepare("UPDATE mobile_payments SET status = 'cancelled' WHERE adherent_id = ? AND status = 'pending' AND policy_id <> ?
                AND policy_id IN (SELECT id FROM (SELECT id FROM mobile_policies WHERE adherent_id = ? AND status = 'pending_payment') AS p)")
                ->execute([$app['adherent_id'], $keep, $app['adherent_id']]);
            $this->pdo->prepare("UPDATE mobile_policies SET status = 'cancelled' WHERE adherent_id = ? AND status = 'pending_payment' AND id <> ?")->execute([$app['adherent_id'], $keep]);
            if ($provisional) {
                // The provisional contract of the payment before the decision becomes the contract (same number).
                $policyId = $keep;
                $number = $provisional['number'];
                $this->pdo->prepare("UPDATE mobile_payments SET status = 'cancelled' WHERE policy_id = ? AND status = 'pending'")->execute([$policyId]);
                $this->pdo->prepare("UPDATE mobile_policies SET product_id = ?, coverage_rate = ?, total_premium = ?, snapshot = ?, status = 'pending_payment' WHERE id = ?")
                    ->execute([$formula['publicId'], $formula['coverageRate'], $assessment['totalPremium'], SubSupport::json($snapshot), $policyId]);
            } else {
                $this->pdo->prepare("INSERT INTO mobile_policies (adherent_id, quote_id, number, product_id, coverage_rate, total_premium, snapshot, status)
                        VALUES (?, 0, '', ?, ?, ?, ?, 'pending_payment')")
                    ->execute([$app['adherent_id'], $formula['publicId'], $formula['coverageRate'], $assessment['totalPremium'], SubSupport::json($snapshot)]);
                $policyId = (int)$this->pdo->lastInsertId();
                $number = sprintf('%s-%s-%06d', $settings['memberNumberPrefix'], date('Y'), $policyId);
                $this->pdo->prepare('UPDATE mobile_policies SET number = ? WHERE id = ?')->execute([$number, $policyId]);
            }
            $held = $this->paidAmount($policyId);
            $total = (int)$assessment['totalPremium'];
            $email = $this->notifier->memberEmail((int)$app['adherent_id']);
            // Held payment: covers the premium → activated now; short → link for the difference; nothing held → link.
            $link = $held < $total ? $this->newPaymentLink((int)$app['id'], $policyId, $email) : null;
            // Staff's note when there is one; otherwise toPublic() shows the default text of the current status.
            $message = $note !== null ? ['level' => 'success', 'text' => $note] : null;
            $update = $this->pdo->prepare("UPDATE sub_applications SET status = 'approved', decision = ?, estimate = ?, assessment = ?, total_premium = ?, policy_id = ?,
                    decided_at = UTC_TIMESTAMP(), decided_by = ?, message = ? WHERE id = ? AND org_id = ? AND status = 'submitted'");
            $update->execute([SubSupport::json($decision), SubSupport::json($result['estimate']), SubSupport::json($assessment), $assessment['totalPremium'],
                $policyId, $userId, $message !== null ? SubSupport::json($message) : null, $id, $this->orgId]);
            if ($update->rowCount() !== 1) throw $this->statusChanged();
            // Accepted at submission (autoApprove setting): its own event, by the system, so staff can tell it apart.
            if ($automatic) $this->logEvent($id, 'system', 'auto_approved');
            else $this->logEvent($id, 'staff', 'approved', $note, $userId);
            $activation = null;
            if ($held > 0 && $held < $total) {
                $this->logEvent($id, 'system', 'top_up_due', sprintf('Paiement en attente %s, prime acceptée %s : complément de %s', SubSupport::money($held),
                    SubSupport::money($total), SubSupport::money($total - $held)));
            } elseif ($held > 0) {
                if ($held > $total) $this->owesRefund($id, $held - $total, sprintf('Paiement en attente %s, prime acceptée %s', SubSupport::money($held), SubSupport::money($total)));
                // Contract start = the approval date (the money was already received).
                $stmt = $this->pdo->prepare("SELECT * FROM mobile_payments WHERE policy_id = ? AND status = 'succeeded' ORDER BY id DESC LIMIT 1");
                $stmt->execute([$policyId]);
                $payment = ['completed_at' => date('Y-m-d H:i:s')] + $stmt->fetch(PDO::FETCH_ASSOC);
                $activation = $this->activateLocked($payment, $this->find($id), $this->lockPolicy($policyId, (int)$app['adherent_id']), $userId);
            }
            return [$number, $link, $activation];
        });
        // E-mail and notification only once the contract is committed.
        if ($activation !== null) {
            $this->afterActivation($activation);
            return $this->find($id);
        }
        $app = $this->find($id);
        $this->sendApproval($app, $number, $link);
        return $app;
    }

    /** Staff request for information: the applicant edits / uploads and resubmits. */
    public function requestInfo(int $id, string $message, ?int $userId): array
    {
        $app = $this->mustFind($id);
        $this->assertStatus($app, ['submitted']);
        $message = trim($message);
        if ($message === '') throw new SubscriptionException(422, 'invalid_request', 'Message requis.', ['message' => 'Message requis.']);
        $message = mb_substr($message, 0, 2000);
        $this->transaction(function () use ($id, $message, $userId): void {
            $update = $this->pdo->prepare("UPDATE sub_applications SET status = 'info_requested', message = ? WHERE id = ? AND org_id = ? AND status = 'submitted'");
            $update->execute([SubSupport::json(['level' => 'warning', 'text' => $message]), $id, $this->orgId]);
            if ($update->rowCount() !== 1) throw $this->statusChanged();
            $this->logEvent($id, 'staff', 'info_requested', $message, $userId);
        });
        $app = $this->find($id);
        $adherentId = (int)$app['adherent_id'];
        $lang = $this->memberLang($adherentId);
        $this->notifier->send('information_requested', array_filter([$this->notifier->memberEmail($adherentId)]), $this->mailVars($app) + ['message' => $message], $id, $adherentId, $lang);
        $this->notifier->notify($adherentId, 'subscription', SubSupport::t($lang, 'Informations demandées', 'Information requested'),
            SubSupport::t($lang, "L'assureur a besoin d'informations complémentaires : ", 'The insurer needs more information: ') . $message, 'subscription', 'app_' . $id);
        return $app;
    }

    /** Rejection with a reason (e-mail + app). */
    public function reject(int $id, string $reason, ?int $userId): array
    {
        $app = $this->mustFind($id);
        $this->assertStatus($app, ['submitted', 'info_requested']);
        $reason = trim($reason);
        if ($reason === '') throw new SubscriptionException(422, 'invalid_request', 'Motif requis.', ['reason' => 'Motif requis.']);
        $reason = mb_substr($reason, 0, 2000);
        $this->transaction(function () use ($id, $reason, $userId, $app): void {
            $this->lockProvisional($app);
            $update = $this->pdo->prepare("UPDATE sub_applications SET status = 'rejected', message = ?, decided_at = UTC_TIMESTAMP(), decided_by = ?
                WHERE id = ? AND org_id = ? AND status IN ('submitted', 'info_requested')");
            $update->execute([SubSupport::json(['level' => 'error', 'text' => $reason]), $userId, $id, $this->orgId]);
            if ($update->rowCount() !== 1) throw $this->statusChanged();
            $this->logEvent($id, 'staff', 'rejected', $reason, $userId);
            $this->closeProvisional($app, $userId);
        });
        $app = $this->find($id);
        $adherentId = (int)$app['adherent_id'];
        $lang = $this->memberLang($adherentId);
        $this->notifier->send('application_rejected', array_filter([$this->notifier->memberEmail($adherentId)]), $this->mailVars($app) + ['reason' => $reason], $id, $adherentId, $lang);
        $this->notifier->notify($adherentId, 'subscription', SubSupport::t($lang, 'Demande refusée', 'Application rejected'), $reason, 'subscription', 'app_' . $id);
        return $app;
    }

    /** New payment link (the previous ones stop working), sent again by e-mail. */
    public function resendPaymentLink(int $id, ?int $userId): array
    {
        $app = $this->mustFind($id);
        $this->assertStatus($app, ['approved']);
        $policy = $this->policy((int)$app['policy_id']);
        if (!$policy || $policy['status'] !== 'pending_payment') throw new SubscriptionException(409, 'already_paid', 'Ce contrat est déjà payé.');
        $link = $this->newPaymentLink($id, (int)$policy['id'], $this->notifier->memberEmail((int)$app['adherent_id']));
        $this->logEvent($id, 'staff', 'payment_link_sent', null, $userId);
        $this->sendApproval($app, $policy['number'], $link, false);
        return $this->find($id);
    }

    /**
     * Payment received outside the apps (cash, transfer, cheque) → activation. The amount must be the premium due and
     * the date between the approval and today (it becomes the contract start date). Stored as a succeeded
     * mobile_payments row (method cash | transfer | cheque).
     * Check, payment and activation run in one transaction on the locked contract: a second recording at the same
     * moment (double click, two staff sessions) or a payment already received online gets 409 already_paid.
     * @throws SubscriptionException 404, 409 invalid_status / already_paid / busy, 422 invalid_request
     */
    public function recordManualPayment(int $id, string $method, string $reference, string $date, int $amount, ?int $userId): array
    {
        $app = $this->mustFind($id);
        $this->assertStatus($app, ['approved']);
        $activation = $this->transaction(function () use ($app, $method, $reference, $date, $amount, $userId): array {
            // Lock order shared with activateFromPayment(): contract, then application.
            $policy = $this->lockPolicy((int)$app['policy_id'], (int)$app['adherent_id']);
            if (!$policy || $policy['status'] !== 'pending_payment') throw new SubscriptionException(409, 'already_paid', 'Ce contrat est déjà payé.');
            $app = $this->lockApplication((int)$app['id']);
            if (!$app) throw new SubscriptionException(404, 'not_found', 'Demande introuvable.');
            $this->assertStatus($app, ['approved']);
            $fields = [];
            if (!isset(self::MANUAL_METHODS[$method])) $fields['method'] = 'Moyen de paiement : espèces, virement ou chèque.';
            $reference = trim($reference);
            if ($reference === '' || mb_strlen($reference) > 40) $fields['reference'] = 'Référence requise (40 caractères maximum).';
            $day = SubSupport::date($date);
            $min = $this->approvalDate($app);
            if (!$day || $day->format('Y-m-d') > date('Y-m-d') || ($min !== null && $day->format('Y-m-d') < $min)) {
                $fields['date'] = 'Date de paiement invalide : entre la date d\'acceptation' . ($min !== null ? ' (' . SubSupport::frDate($min) . ')' : '') . " et aujourd'hui.";
            }
            // Due = the premium less what was already received (payment held before the decision).
            $due = (int)$policy['total_premium'] - $this->paidAmount((int)$policy['id']);
            if ($due <= 0) throw new SubscriptionException(409, 'already_paid', 'Ce contrat est déjà payé.');
            if ($amount !== $due) $fields['amount'] = 'Le montant doit être égal au montant dû (' . SubSupport::money($due) . ').';
            if ($fields) throw new SubscriptionException(422, 'invalid_request', reset($fields), $fields);

            // Pending checkouts stop here; a payment that succeeded meanwhile (online, or another recording) was counted above.
            $this->pdo->prepare("UPDATE mobile_payments SET status = 'cancelled' WHERE policy_id = ? AND status = 'pending'")->execute([$policy['id']]);
            $this->pdo->prepare("INSERT INTO mobile_payments (adherent_id, policy_id, reference, amount, method, phone, return_url, token_hash, status, completed_at)
                    VALUES (?, ?, ?, ?, ?, NULL, '', ?, 'succeeded', ?)")
                ->execute([$app['adherent_id'], $policy['id'], $reference, $amount, $method, hash('sha256', random_bytes(32)), $day->format('Y-m-d') . ' 12:00:00']);
            $stmt = $this->pdo->prepare('SELECT * FROM mobile_payments WHERE id = ?');
            $stmt->execute([(int)$this->pdo->lastInsertId()]);
            $payment = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->logEvent((int)$app['id'], 'staff', 'manual_payment', self::MANUAL_METHODS[$method] . ' — ' . $reference . ' — ' . SubSupport::money($amount), $userId);
            return $this->activateLocked($payment, $app, $policy, $userId);
        });
        $this->afterActivation($activation);
        return $this->find($id);
    }

    // ── Activation ──────────────────────────────────────

    /**
     * Activates the contract paid by a succeeded payment: members and member numbers (principal updated, dependants
     * created with adherent_links), plafond, contract active with waiting-period end dates, invoice + PDFs,
     * e-mails to the member and the insurer, in-app notification. Idempotent: returns null when there is nothing
     * to activate (unknown / unpaid payment, contract already active, legacy test contract without application).
     * @return array{policyId:int, invoiceNumber:string, memberNumbers:list<string>}|null
     */
    public function activateFromPayment(int $paymentId, ?int $userId = null): ?array
    {
        $stmt = $this->pdo->prepare('SELECT p.* FROM mobile_payments p JOIN adherents a ON a.id = p.adherent_id WHERE p.id = ? AND a.org_id = ?');
        $stmt->execute([$paymentId, $this->orgId]);
        $payment = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment || $payment['status'] !== 'succeeded') return null;
        $app = $this->forPolicy((int)$payment['policy_id']);
        if (!$app) return null;
        $activation = $this->transaction(function () use ($payment, $app, $userId): ?array {
            $policy = $this->lockPolicy((int)$payment['policy_id'], (int)$app['adherent_id']);
            if ($policy && $policy['status'] === 'pending_review') {
                // Paid before the insurer's decision: held, the decision activates (or refunds) it.
                $this->logEvent((int)$app['id'], 'applicant', 'payment_held', ($payment['method'] ?? '') . ' ' . $payment['reference'] . ' — ' . SubSupport::money((int)$payment['amount']));
                return ['held' => (int)$payment['amount']];
            }
            if (!$policy || $policy['status'] !== 'pending_payment') return null;
            // Top-up after a held payment: active once everything is received.
            if ($this->paidAmount((int)$policy['id']) < (int)$policy['total_premium']) return null;
            return $this->activateLocked($payment, $app, $policy, $userId);
        });
        if (isset($activation['held'])) {
            $adherentId = (int)$app['adherent_id'];
            $lang = $this->memberLang($adherentId);
            $this->notifier->notify($adherentId, 'subscription', SubSupport::t($lang, 'Paiement reçu', 'Payment received'),
                sprintf(SubSupport::t($lang, "Paiement de %s reçu et mis en attente : votre contrat sera activé dès la décision de l'assureur.",
                    "Payment of %s received and held: your contract will be activated as soon as the insurer decides."), SubSupport::money($activation['held'])),
                'subscription', 'app_' . $app['id']);
            return null;
        }
        return $activation !== null ? $this->afterActivation($activation) : null;
    }

    /**
     * Database part of the activation, inside the caller's transaction with the contract row locked and still
     * `pending_payment`. Returns what afterActivation() needs once committed.
     */
    private function activateLocked(array $payment, array $app, array $policy, ?int $userId): array
    {
        $prefix = $this->settings->get('memberNumberPrefix');
        $snapshot = SubSupport::decode($policy['snapshot']);
        $start = substr((string)($payment['completed_at'] ?: date('Y-m-d')), 0, 10);
        $end = (new DateTimeImmutable($start))->modify('+1 year -1 day')->format('Y-m-d');
        $limit = (int)($snapshot['formula']['annualLimit'] ?? 0);
        $principal = $this->adherent((int)$app['adherent_id']);
        $memberNumbers = [];
        foreach ($snapshot['beneficiaries'] as &$b) {
            $sexe = ($b['gender'] ?? null) === 'F' ? 'feminin' : 'masculin';
            if ($b['relation'] === 'principal') {
                $adherentId = (int)$principal['id'];
                $this->pdo->prepare("UPDATE adherents SET nom = ?, prenom = ?, date_naissance = ?, sexe = ?, matricule = ?, categorie = 'titulaire',
                        plafond_annuel = ?, date_adhesion = ?, statut = 'actif' WHERE id = ? AND org_id = ?")
                    ->execute([$b['lastName'], $b['firstName'], $b['birthDate'], $sexe, sprintf('%s-%06d', $prefix, $adherentId), $limit, $start, $adherentId, $this->orgId]);
            } else {
                $this->pdo->prepare("INSERT INTO adherents (org_id, entreprise_id, nom, prenom, matricule, sexe, date_naissance, telephone, categorie, plafond_annuel, date_adhesion, statut)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, 'actif')")
                    ->execute([$this->orgId, $principal['entreprise_id'], $b['lastName'], $b['firstName'], 'TMP-' . strtoupper(bin2hex(random_bytes(8))), $sexe,
                        $b['birthDate'], $b['relation'] === 'spouse' ? 'conjoint' : 'enfant', $limit, $start]);
                $adherentId = (int)$this->pdo->lastInsertId();
                $this->pdo->prepare('UPDATE adherents SET matricule = ? WHERE id = ?')->execute([sprintf('%s-%06d', $prefix, $adherentId), $adherentId]);
                $this->pdo->prepare('INSERT INTO adherent_links (dependent_id, principal_id, relation, policy_id) VALUES (?, ?, ?, ?)')
                    ->execute([$adherentId, $principal['id'], $b['relation'], $policy['id']]);
            }
            $b['adherentId'] = $adherentId;
            $b['memberNumber'] = sprintf('%s-%06d', $prefix, $adherentId);
            $memberNumbers[] = $b['fullName'] . ' : ' . $b['memberNumber'];
        }
        unset($b);
        foreach ($snapshot['waitingPeriods'] as &$w) $w['endDate'] = SubSupport::addMonths($start, (int)$w['months']);
        unset($w);
        $snapshot['startDate'] = $start;
        $snapshot['endDate'] = $end;
        $snapshot['activatedAt'] = gmdate('Y-m-d\TH:i:s\Z');
        $snapshot['members'] = array_values(array_map(fn($b) => ['fullName' => $b['fullName'], 'relationLabel' => $b['relationLabel'], 'birthDate' => $b['birthDate']],
            array_filter($snapshot['beneficiaries'], fn($b) => $b['relation'] !== 'principal')));

        $this->pdo->prepare("UPDATE mobile_policies SET status = 'active', start_date = ?, end_date = ?, snapshot = ? WHERE id = ?")
            ->execute([$start, $end, SubSupport::json($snapshot), $policy['id']]);
        // The default "pay to activate" text of the approval no longer applies; staff's approval note is kept.
        $message = ($app['message']['text'] ?? null) === self::LEGACY_APPROVAL_MESSAGE ? null : ($app['message'] ?: null);
        $this->pdo->prepare("UPDATE sub_applications SET status = 'active', activated_at = UTC_TIMESTAMP(), message = ? WHERE id = ? AND org_id = ?")
            ->execute([$message !== null ? SubSupport::json($message) : null, $app['id'], $this->orgId]);
        $this->pdo->prepare('INSERT INTO sub_invoices (org_id, policy_id, application_id, adherent_id, payment_id, amount, paid_at, payment_method, payment_reference) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $policy['id'], $app['id'], $app['adherent_id'], $payment['id'], $policy['total_premium'], $start, $payment['method'], $payment['reference']]);
        $invoiceId = (int)$this->pdo->lastInsertId();
        $invoiceNumber = sprintf('FAC-%s-%05d', substr($start, 0, 4), $invoiceId);
        $this->pdo->prepare('UPDATE sub_invoices SET number = ? WHERE id = ?')->execute([$invoiceNumber, $invoiceId]);
        $this->logEvent((int)$app['id'], $userId ? 'staff' : 'system', 'activated',
            ($payment['method'] ?? '') . ' ' . $payment['reference'] . ' — ' . $invoiceNumber, $userId);
        return ['policyId' => (int)$policy['id'], 'applicationId' => (int)$app['id'], 'invoiceId' => $invoiceId, 'invoiceNumber' => $invoiceNumber,
            'memberNumbers' => $memberNumbers];
    }

    /**
     * After the activation is committed: invoice and contract PDFs (stored encrypted), e-mails to the member and the
     * insurer, in-app notification. A failure here never undoes the activation.
     * @return array{policyId:int, invoiceNumber:string, memberNumbers:list<string>}
     */
    private function afterActivation(array $activation): array
    {
        $settings = $this->settings->all();
        $invoiceId = $activation['invoiceId'];
        $invoiceNumber = $activation['invoiceNumber'];
        $memberNumbers = $activation['memberNumbers'];
        $policy = $this->policy($activation['policyId']);
        $attachments = [];
        try {
            $contract = $this->contractPdf((int)$policy['id'], false);
            $invoice = $this->invoicePdf((int)$policy['id'], false);
            if (SecureFiles::available()) {
                $dir = 'subscriptions/' . $this->orgId . '/contracts/' . (int)$policy['id'];
                $contractPath = SecureFiles::newPath($dir, 'contract-');
                $invoicePath = SecureFiles::newPath($dir, 'invoice-');
                SecureFiles::put($contractPath, $contract);
                SecureFiles::put($invoicePath, $invoice);
                $this->pdo->prepare('UPDATE sub_invoices SET pdf_path = ?, contract_pdf_path = ? WHERE id = ?')->execute([$invoicePath, $contractPath, $invoiceId]);
            }
            $attachments = [
                ['name' => $invoiceNumber . '.pdf', 'mime' => 'application/pdf', 'content' => $invoice],
                ['name' => 'Conditions-particulieres-' . $policy['number'] . '.pdf', 'mime' => 'application/pdf', 'content' => $contract],
            ];
        } catch (Throwable $e) {
            error_log('subscription documents: ' . $e->getMessage());
        }
        $app = $this->find($activation['applicationId']);
        $adherentId = (int)$app['adherent_id'];
        $lang = $this->memberLang($adherentId);
        $period = SubSupport::frDate($policy['start_date']) . ' → ' . SubSupport::frDate($policy['end_date']);
        $this->notifier->send('payment_received', array_filter([$this->notifier->memberEmail($adherentId)]), $this->mailVars($app) + [
            'total' => (int)$policy['total_premium'], 'policyNumber' => $policy['number'], 'period' => $period, 'memberNumbers' => $memberNumbers,
        ], (int)$app['id'], $adherentId, $lang, $attachments);
        $this->notifier->send('contract_activated_insurer', $this->notifier->insurerRecipients($settings), [
            'policyNumber' => $policy['number'], 'applicantName' => $this->applicantName($app),
            'summary' => $this->insurerSummary($app, $policy, $invoiceNumber),
        ], (int)$app['id'], null, 'fr', array_slice($attachments, 1));
        $this->notifier->notify($adherentId, 'contract', SubSupport::t($lang, 'Contrat actif', 'Contract active'),
            sprintf(SubSupport::t($lang, 'Paiement reçu : votre contrat %s est actif. Votre carte est disponible pour chaque bénéficiaire.', 'Payment received: your contract %s is active. Your card is available for each beneficiary.'), $policy['number']),
            'card', null);
        return ['policyId' => (int)$policy['id'], 'invoiceNumber' => $invoiceNumber, 'memberNumbers' => $memberNumbers];
    }

    // ── Payment link (public page) ──────────────────────

    /**
     * The payment link behind a token: {link, policy, application, state} where state is
     * valid | expired | revoked | paid | cancelled. Null when the token is unknown.
     */
    public function paymentLink(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $stmt = $this->pdo->prepare('SELECT * FROM sub_payment_links WHERE token_hash = ? AND org_id = ?');
        $stmt->execute([hash('sha256', $token), $this->orgId]);
        $link = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$link) return null;
        $policy = $this->policy((int)$link['policy_id']);
        $app = $this->find((int)$link['application_id']);
        if (!$policy || !$app) return null;
        $state = match (true) {
            $policy['status'] === 'active' => 'paid',
            $policy['status'] !== 'pending_payment' => 'cancelled',
            $link['revoked_at'] !== null => 'revoked',
            strtotime($link['expires_at'] . ' UTC') < time() => 'expired',
            default => 'valid',
        };
        return ['link' => $link, 'policy' => $policy, 'application' => $app, 'state' => $state];
    }

    /**
     * Creates the payment for a valid link and returns {payment (row), checkoutUrl}. The checkout is the test page
     * while no provider is connected; it redirects to {APP_URL}/assurplus/paiement/{token}/retour.
     * @throws SubscriptionException
     */
    public function createLinkPayment(string $token, string $method, ?string $phone): array
    {
        $found = $this->paymentLink($token);
        if (!$found || $found['state'] !== 'valid') throw new SubscriptionException(410, 'link_invalid', 'Ce lien de paiement n\'est plus valable.');
        if (!isset(self::ONLINE_METHODS[$method])) throw new SubscriptionException(422, 'invalid_method', 'Moyen de paiement inconnu.', ['method' => 'Moyen de paiement inconnu.']);
        $phone = SubSupport::phone($phone);
        $needsPhone = $method !== 'card';
        if ($needsPhone && !preg_match('/^\+221\d{9}$/', $phone)) throw new SubscriptionException(422, 'invalid_phone', 'Numéro de téléphone invalide.', ['phone' => 'Numéro de téléphone invalide.']);
        $policy = $found['policy'];
        $checkoutToken = bin2hex(random_bytes(24));
        $returnUrl = SubSupport::appUrl() . '/assurplus/paiement/' . $token . '/retour';
        $this->pdo->prepare("UPDATE mobile_payments SET status = 'cancelled' WHERE policy_id = ? AND status = 'pending'")->execute([$policy['id']]);
        $this->pdo->prepare("INSERT INTO mobile_payments (adherent_id, policy_id, reference, amount, method, phone, return_url, token_hash, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pending')")
            ->execute([$policy['adherent_id'], $policy['id'], 'TEST-' . strtoupper(bin2hex(random_bytes(4))), $this->amountDue($policy), $method,
                $needsPhone ? $phone : null, $returnUrl, hash('sha256', $checkoutToken)]);
        $paymentId = (int)$this->pdo->lastInsertId();
        $stmt = $this->pdo->prepare('SELECT * FROM mobile_payments WHERE id = ?');
        $stmt->execute([$paymentId]);
        return ['payment' => $stmt->fetch(PDO::FETCH_ASSOC),
            'checkoutUrl' => SubSupport::appUrl() . '/api/mobile/v1/payments/pay_' . $paymentId . '/checkout?lang=fr&token=' . $checkoutToken];
    }

    /** Latest payment of a contract (any status), or null. */
    public function latestPayment(int $policyId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT p.* FROM mobile_payments p JOIN adherents a ON a.id = p.adherent_id WHERE p.policy_id = ? AND a.org_id = ? ORDER BY p.id DESC LIMIT 1');
        $stmt->execute([$policyId, $this->orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // ── Payment before the decision, refunds ─────────────

    /** Sum of the succeeded payments of a contract (payment held before the decision + top-up). */
    public function paidAmount(int $policyId): int
    {
        $stmt = $this->pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM mobile_payments WHERE policy_id = ? AND status = 'succeeded'");
        $stmt->execute([$policyId]);
        return (int)$stmt->fetchColumn();
    }

    /** What a new payment of this contract charges: the premium less what was received (0 when nothing is due). */
    public function amountDue(array $policy): int
    {
        if ($policy['status'] === 'pending_review') return $this->paidAmount((int)$policy['id']) > 0 ? 0 : (int)$policy['total_premium'];
        if ($policy['status'] !== 'pending_payment') return 0;
        return max(0, (int)$policy['total_premium'] - $this->paidAmount((int)$policy['id']));
    }

    /**
     * Can the applicant pay this provisional contract now (before the decision)? Only one payment is held, while the
     * application is under review (submitted or information requested).
     */
    public function canPayBeforeDecision(array $app, ?array $policy): bool
    {
        return $policy !== null && $policy['status'] === 'pending_review' && in_array($app['status'], ['submitted', 'info_requested'], true)
            && (bool)$this->settings->get('payBeforeReview') && $this->paidAmount((int)$policy['id']) === 0;
    }

    /**
     * At submission (not accepted automatically), with payBeforeReview: the provisional contract `pending_review` at the
     * estimated total, created once and re-priced on a resubmission while nothing is paid. Nothing for an ineligible
     * application or a zero estimate.
     */
    private function openProvisionalContract(array $app): void
    {
        if ($app['status'] !== 'submitted' || !$this->settings->get('payBeforeReview')) return;
        $total = (int)($app['assessment']['totalPremium'] ?? 0);
        $formula = $app['formula_id'] ? $this->catalog->formula((int)$app['formula_id']) : null;
        if ($total <= 0 || !$formula || ($app['assessment']['decision'] ?? '') === 'ineligible') return;
        $this->transaction(function () use ($app, $total, $formula): void {
            $policy = $app['policy_id'] ? $this->lockPolicy((int)$app['policy_id'], (int)$app['adherent_id']) : null;
            if ($policy && $policy['status'] === 'pending_review') {
                if ($this->paidAmount((int)$policy['id']) === 0) {
                    $this->pdo->prepare('UPDATE mobile_policies SET product_id = ?, coverage_rate = ?, total_premium = ? WHERE id = ?')
                        ->execute([$formula['publicId'], $formula['coverageRate'], $total, $policy['id']]);
                }
                return;
            }
            $this->pdo->prepare("INSERT INTO mobile_policies (adherent_id, quote_id, number, product_id, coverage_rate, total_premium, snapshot, status)
                    VALUES (?, 0, '', ?, ?, ?, ?, 'pending_review')")
                ->execute([$app['adherent_id'], $formula['publicId'], $formula['coverageRate'], $total, SubSupport::json(['version' => 2, 'provisional' => true])]);
            $policyId = (int)$this->pdo->lastInsertId();
            $number = sprintf('%s-%s-%06d', $this->settings->get('memberNumberPrefix'), date('Y'), $policyId);
            $this->pdo->prepare('UPDATE mobile_policies SET number = ? WHERE id = ?')->execute([$number, $policyId]);
            $this->pdo->prepare("UPDATE sub_applications SET policy_id = ? WHERE id = ? AND org_id = ? AND status = 'submitted'")->execute([$policyId, $app['id'], $this->orgId]);
        });
    }

    /** Locks the provisional contract of an application (before the application row), or null when it has none. */
    private function lockProvisional(array $app): ?array
    {
        if (empty($app['policy_id'])) return null;
        $policy = $this->lockPolicy((int)$app['policy_id'], (int)$app['adherent_id']);
        return $policy && $policy['status'] === 'pending_review' ? $policy : null;
    }

    /** Refused or cancelled: the provisional contract is cancelled and a held payment is owed back in full. */
    private function closeProvisional(array $app, ?int $userId): void
    {
        if (empty($app['policy_id'])) return;
        $policyId = (int)$app['policy_id'];
        $this->pdo->prepare("UPDATE mobile_payments SET status = 'cancelled' WHERE policy_id = ? AND status = 'pending'")->execute([$policyId]);
        $stmt = $this->pdo->prepare("UPDATE mobile_policies SET status = 'cancelled' WHERE id = ? AND status = 'pending_review'");
        $stmt->execute([$policyId]);
        if ($stmt->rowCount() !== 1) return;
        $held = $this->paidAmount($policyId);
        if ($held > 0) $this->owesRefund((int)$app['id'], $held, 'Paiement reçu avant la décision');
    }

    /** Records a refund owed to the applicant (manual refund, see markRefunded()). */
    private function owesRefund(int $applicationId, int $amount, string $why): void
    {
        $this->pdo->prepare('UPDATE sub_applications SET refund_amount = ?, refund_due_at = UTC_TIMESTAMP(), refunded_at = NULL, refunded_by = NULL, refund_reference = NULL
                             WHERE id = ? AND org_id = ?')->execute([$amount, $applicationId, $this->orgId]);
        $this->logEvent($applicationId, 'system', 'refund_due', $why . ' — remboursement à effectuer : ' . SubSupport::money($amount));
    }

    /**
     * Staff: the refund owed was paid back outside the platform (Wave, transfer, cash…). No money moves here.
     * @throws SubscriptionException 404, 409 no_refund_due, 422 invalid_request
     */
    public function markRefunded(int $id, string $reference, ?int $userId): array
    {
        $reference = trim($reference);
        if ($reference === '' || mb_strlen($reference) > 60) {
            throw new SubscriptionException(422, 'invalid_request', 'Référence du remboursement requise (60 caractères maximum).', ['reference' => 'Référence requise.']);
        }
        $this->transaction(function () use ($id, $reference, $userId): void {
            $app = $this->lockApplication($id);
            if (!$app) throw new SubscriptionException(404, 'not_found', 'Demande introuvable.');
            if ((int)($app['refund_amount'] ?? 0) <= 0 || $app['refunded_at'] !== null) throw new SubscriptionException(409, 'no_refund_due', 'Aucun remboursement à effectuer.');
            $this->pdo->prepare('UPDATE sub_applications SET refunded_at = UTC_TIMESTAMP(), refunded_by = ?, refund_reference = ? WHERE id = ? AND org_id = ?')
                ->execute([$userId, $reference, $id, $this->orgId]);
            $this->logEvent($id, 'staff', 'refunded', SubSupport::money((int)$app['refund_amount']) . ' — ' . $reference, $userId);
        });
        $app = $this->find($id);
        $adherentId = (int)$app['adherent_id'];
        $lang = $this->memberLang($adherentId);
        $this->notifier->notify($adherentId, 'subscription', SubSupport::t($lang, 'Remboursement effectué', 'Refund made'),
            sprintf(SubSupport::t($lang, 'Votre remboursement de %s a été effectué.', 'Your refund of %s was made.'), SubSupport::money((int)$app['refund_amount'])),
            'subscription', 'app_' . $id);
        return $app;
    }

    /**
     * Application.payment of the mobile API (additive): pay before the decision, held payment, top-up, refund.
     * @return array{canPayNow:bool, policyId:?string, amountDue:int, held:?array, topUpDue:int, refund:?array}
     */
    private function paymentState(array $app, ?array $policy): array
    {
        $paid = $policy ? $this->paidAmount((int)$policy['id']) : 0;
        $due = $policy ? $this->amountDue($policy) : 0;
        $canPay = $policy !== null && (($policy['status'] === 'pending_payment' && $app['status'] === 'approved' && $due > 0) || $this->canPayBeforeDecision($app, $policy));
        $held = null;
        if ($policy && $paid > 0 && in_array($policy['status'], ['pending_review', 'pending_payment'], true)) {
            $stmt = $this->pdo->prepare("SELECT MIN(completed_at) FROM mobile_payments WHERE policy_id = ? AND status = 'succeeded'");
            $stmt->execute([$policy['id']]);
            $at = $stmt->fetchColumn();
            $held = ['amount' => $paid, 'paidAt' => $at ? date('c', strtotime($at)) : null];
        }
        $refund = null;
        if ((int)($app['refund_amount'] ?? 0) > 0) {
            $done = $app['refunded_at'] !== null;
            $refund = ['amount' => (int)$app['refund_amount'],
                'status' => $done ? ['code' => 'refunded', 'label' => $this->t('Remboursé', 'Refunded')] : ['code' => 'due', 'label' => $this->t('Remboursement à venir', 'Refund pending')],
                'refundedAt' => $done ? gmdate('Y-m-d\TH:i:s\Z', strtotime($app['refunded_at'] . ' UTC')) : null];
        }
        return [
            'canPayNow' => $canPay,
            'policyId' => $policy && in_array($policy['status'], ['pending_review', 'pending_payment'], true) ? 'pol_' . $policy['id'] : null,
            'amountDue' => $canPay ? $due : 0,
            'held' => $held,
            'topUpDue' => $policy && $policy['status'] === 'pending_payment' && $paid > 0 ? $due : 0,
            'refund' => $refund,
        ];
    }

    // ── Views ───────────────────────────────────────────

    /** The Application JSON of the mobile API (DESIGN §5.5), in the service language. */
    public function toPublic(array $app): array
    {
        $req = $this->requirements($app);
        $editable = in_array($app['status'], SubSupport::EDITABLE, true);
        $formula = $app['formula_id'] ? $this->catalog->formula((int)$app['formula_id']) : null;
        $policy = $app['policy_id'] ? $this->policy((int)$app['policy_id']) : null;
        $estimate = null;
        if ($policy && in_array($app['status'], ['approved', 'active'], true)) {
            $snapshot = SubSupport::decode($policy['snapshot']);
            $estimate = ($this->lang === 'en' ? ($snapshot['estimateEn'] ?? null) : null) ?? ($snapshot['estimate'] ?? $app['estimate']);
        } elseif ($formula) {
            $estimate = $this->evaluate($app)['estimate'];
        }
        $policyJson = null;
        // The provisional contract of a payment before the decision is not a contract yet: only in `payment`.
        if ($policy && $policy['status'] !== 'pending_review' && in_array($app['status'], ['approved', 'active'], true)) {
            $stmt = $this->pdo->prepare('SELECT sent_to FROM sub_payment_links WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$policy['id'], $this->orgId]);
            $policyJson = [
                'id' => 'pol_' . $policy['id'],
                'number' => $policy['number'],
                'amountDue' => $this->amountDue($policy),
                'status' => $policy['status'] === 'active'
                    ? ['code' => 'active', 'label' => $this->t('Actif', 'Active')]
                    : ['code' => 'pending_payment', 'label' => $this->t('En attente de paiement', 'Awaiting payment')],
                'paymentLinkSentTo' => SubSupport::maskEmail($stmt->fetchColumn() ?: null),
            ];
        }
        return [
            'id' => 'app_' . $app['id'],
            'number' => (string)$app['number'],
            'status' => SubSupport::status($app['status'], $this->lang),
            'productId' => $formula['publicId'] ?? '',
            'productName' => $formula['name'] ?? '',
            'coverageRate' => $app['coverage_rate'] !== null ? (int)$app['coverage_rate'] : null,
            'territoriality' => $app['territoriality'],
            'members' => $app['data']['members'] ?? [],
            'general' => $app['data']['general'] ?? [],
            'documents' => array_map(fn($d) => $this->documentJson($d), $this->documentRows((int)$app['id'])),
            'requiredDocuments' => $req['requiredDocuments'],
            'missing' => $req['missing'],
            'estimate' => $estimate,
            'canEdit' => $editable,
            'canSubmit' => $editable && !$req['missing'],
            'message' => $this->publicMessage($app, $policy),
            'submittedAt' => $app['submitted_at'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime($app['submitted_at'] . ' UTC')) : null,
            'decidedAt' => $app['decided_at'] ? gmdate('Y-m-d\TH:i:s\Z', strtotime($app['decided_at'] . ' UTC')) : null,
            'policy' => $policyJson,
            'payment' => $this->paymentState($app, $policy),
        ];
    }

    /**
     * Everything the back-office detail page shows. `assessment` is recomputed live with the saved decision until
     * approval (frozen afterwards).
     */
    public function staffView(int $id): array
    {
        $app = $this->mustFind($id);
        $applicant = $this->adherent((int)$app['adherent_id']);
        $contacts = $this->contacts((int)$app['adherent_id']);
        $formula = $app['formula_id'] ? $this->catalog->formula((int)$app['formula_id']) : null;
        $frozen = in_array($app['status'], ['approved', 'active'], true);
        $result = $frozen && $app['assessment'] ? ['assessment' => $app['assessment'], 'estimate' => $app['estimate']] : $this->evaluate($app, $app['decision'] ?? [], false, 'fr');
        $memberIndex = SubscriptionQuestionnaire::memberIndex($this->questionnaire);
        $generalIndex = SubscriptionQuestionnaire::generalIndex($this->questionnaire);
        $members = array_map(fn($m) => [
            'ref' => $m['ref'], 'relation' => $m['relation'], 'relationLabel' => SubSupport::relationLabel($m['relation']),
            'firstName' => $m['firstName'] ?? null, 'lastName' => $m['lastName'] ?? null, 'birthDate' => $m['birthDate'] ?? null,
            'gender' => $m['gender'] ?? null, 'age' => SubSupport::age($m['birthDate'] ?? null),
            'answers' => SubscriptionQuestionnaire::describeAnswers($memberIndex, $m['answers'] ?? []),
        ], $app['data']['members'] ?? []);
        $policy = $app['policy_id'] ? $this->policy((int)$app['policy_id']) : null;
        $invoice = null;
        $payments = [];
        $link = null;
        if ($policy) {
            $stmt = $this->pdo->prepare('SELECT id, number, amount, paid_at, payment_method, payment_reference, created_at FROM sub_invoices WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$policy['id'], $this->orgId]);
            $invoice = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $stmt = $this->pdo->prepare('SELECT id, reference, amount, method, status, completed_at, created_at FROM mobile_payments WHERE policy_id = ? ORDER BY id DESC');
            $stmt->execute([$policy['id']]);
            $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt = $this->pdo->prepare('SELECT sent_to, expires_at, revoked_at, created_at FROM sub_payment_links WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$policy['id'], $this->orgId]);
            $link = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $policy = ['id' => (int)$policy['id'], 'number' => $policy['number'], 'status' => $policy['status'], 'totalPremium' => (int)$policy['total_premium'],
                'startDate' => $policy['start_date'], 'endDate' => $policy['end_date'], 'snapshot' => SubSupport::decode($policy['snapshot']),
                'paid' => $this->paidAmount((int)$policy['id']), 'amountDue' => $this->amountDue($policy)];
        }
        $matrix = $this->matrix->active();
        return [
            'id' => (int)$app['id'],
            'number' => $app['number'],
            'status' => SubSupport::status($app['status'], 'fr'),
            'createdAt' => $app['created_at'], 'submittedAt' => $app['submitted_at'], 'decidedAt' => $app['decided_at'],
            'activatedAt' => $app['activated_at'], 'cancelledAt' => $app['cancelled_at'],
            // Approval (and the decision editor) only on a submitted application: while information is requested the
            // applicant may be editing it. Rejection stays possible in both states.
            'canDecide' => $app['status'] === 'submitted',
            'canApprove' => $app['status'] === 'submitted',
            'canReject' => in_array($app['status'], ['submitted', 'info_requested'], true),
            'canRequestInfo' => $app['status'] === 'submitted',
            'canRecordPayment' => $app['status'] === 'approved' && $policy && $policy['status'] === 'pending_payment' && $policy['amountDue'] > 0,
            // Payment before the decision (held) and refund owed to the applicant (manual refund).
            'heldAmount' => $policy && $policy['status'] === 'pending_review' ? $policy['paid'] : 0,
            'refund' => (int)($app['refund_amount'] ?? 0) > 0 ? ['amount' => (int)$app['refund_amount'], 'dueAt' => $app['refund_due_at'], 'refundedAt' => $app['refunded_at'],
                'reference' => $app['refund_reference'], 'refundedBy' => $this->userName($app['refunded_by'] !== null ? (int)$app['refunded_by'] : null)] : null,
            'canMarkRefunded' => (int)($app['refund_amount'] ?? 0) > 0 && $app['refunded_at'] === null,
            // Manual payment date: from the approval (contract start) to today.
            'paymentDateMin' => $this->approvalDate($app),
            'applicant' => [
                'adherentId' => (int)$applicant['id'], 'firstName' => $applicant['prenom'], 'lastName' => $applicant['nom'],
                'birthDate' => $applicant['date_naissance'], 'gender' => $applicant['sexe'] === 'feminin' ? 'F' : 'M',
                'phone' => $applicant['telephone'], 'matricule' => $applicant['matricule'], 'email' => $contacts['email'] ?? null,
                'address' => $contacts['address'] ?? null, 'city' => $contacts['city'] ?? null,
            ],
            'formula' => $formula,
            'coverageRate' => $app['coverage_rate'] !== null ? (int)$app['coverage_rate'] : null,
            'territoriality' => $app['territoriality'],
            'members' => $members,
            'general' => SubscriptionQuestionnaire::describeAnswers($generalIndex, $app['data']['general'] ?? []),
            'assessment' => $result['assessment'],
            'estimate' => $result['estimate'],
            'decision' => $app['decision'],
            'message' => $app['message'],
            'aiReview' => $app['ai_review'],
            'documents' => array_map(fn($d) => [
                'id' => (int)$d['id'], 'memberRef' => $d['member_ref'], 'kind' => $d['kind'],
                'label' => SubscriptionQuestionnaire::documentLabel($this->questionnaire, $d['kind']) ?? $d['kind'],
                'fileName' => $d['file_name'], 'mimeType' => $d['mime_type'], 'size' => (int)$d['size'], 'createdAt' => $d['created_at'],
            ], $this->documentRows((int)$app['id'])),
            'requirements' => (new self($this->pdo, $this->orgId, 'fr'))->requirements($app),
            'versions' => ['questionnaire' => $app['questionnaire_version'], 'declaration' => $app['declaration_version'],
                'declarationAcceptedAt' => $app['declaration_accepted_at'], 'matrix' => $app['matrix_version']],
            'matrix' => ['loaded' => $matrix !== null, 'version' => $matrix['version'] ?? null],
            'policy' => $policy,
            'invoice' => $invoice,
            'payments' => $payments,
            'paymentLink' => $link,
            'events' => $events = $this->events((int)$app['id']),
            // Accepted at submission by the autoApprove setting, not by a staff member.
            'autoApproved' => in_array('auto_approved', array_column($events, 'event'), true),
            'mails' => $this->notifier->mailLog((int)$app['id']),
        ];
    }

    /** A document for staff download: {fileName, mimeType, content}, or null. */
    public function documentFile(int $documentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_application_documents WHERE id = ? AND org_id = ?');
        $stmt->execute([$documentId, $this->orgId]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$doc) return null;
        $content = SecureFiles::get($doc['path']);
        return $content === null ? null : ['fileName' => $doc['file_name'], 'mimeType' => $doc['mime_type'], 'content' => $content];
    }

    /** Contract PDF of a contract of this organization (stored copy issued at activation when present). */
    public function contractPdf(int $policyId, bool $preferStored = true): ?string
    {
        $policy = $this->policy($policyId);
        if (!$policy) return null;
        if ($preferStored) {
            $stmt = $this->pdo->prepare('SELECT contract_pdf_path FROM sub_invoices WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
            $stmt->execute([$policyId, $this->orgId]);
            $path = $stmt->fetchColumn();
            if ($path && ($stored = SecureFiles::get((string)$path)) !== null) return $stored;
        }
        return SubscriptionDocuments::contractPdf($this->documentContext($policy));
    }

    /** Invoice PDF (after payment), or null. */
    public function invoicePdf(int $policyId, bool $preferStored = true): ?string
    {
        $policy = $this->policy($policyId);
        if (!$policy) return null;
        $stmt = $this->pdo->prepare('SELECT * FROM sub_invoices WHERE policy_id = ? AND org_id = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$policyId, $this->orgId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) return null;
        if ($preferStored && $invoice['pdf_path'] && ($stored = SecureFiles::get($invoice['pdf_path'])) !== null) return $stored;
        return SubscriptionDocuments::invoicePdf($this->documentContext($policy) + ['invoice' => $invoice]);
    }

    /** mobile_policies row of this organization, or null. */
    public function policy(int $policyId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT p.* FROM mobile_policies p JOIN adherents a ON a.id = p.adherent_id WHERE p.id = ? AND a.org_id = ?');
        $stmt->execute([$policyId, $this->orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // ── Internals ───────────────────────────────────────

    private function t(string $fr, string $en): string
    {
        return $this->lang === 'en' ? $en : $fr;
    }

    private function decodeRow(array $row): array
    {
        foreach (['data', 'estimate', 'assessment', 'decision', 'ai_review', 'message'] as $column) {
            $row[$column] = $row[$column] !== null ? SubSupport::decode($row[$column]) : null;
        }
        $row['data'] ??= ['members' => [], 'general' => []];
        return $row;
    }

    private function mustFind(int $id): array
    {
        $app = $this->find($id);
        if (!$app) throw new SubscriptionException(404, 'not_found', 'Demande introuvable.');
        return $app;
    }

    private function assertStatus(array $app, array $allowed): void
    {
        if (!in_array($app['status'], $allowed, true)) {
            throw new SubscriptionException(409, 'invalid_status', 'Action impossible : la demande est « ' . SubSupport::status($app['status'], 'fr')['label'] . ' ».');
        }
    }

    private function editableFor(int $adherentId): array
    {
        $app = $this->currentFor($adherentId);
        if (!$app) throw new SubscriptionException(404, 'not_found', $this->t('Aucune demande en cours.', 'No application in progress.'));
        if (!in_array($app['status'], SubSupport::EDITABLE, true)) {
            throw new SubscriptionException(409, 'not_editable', $this->t('Votre demande ne peut plus être modifiée.', 'Your application can no longer be changed.'));
        }
        return $app;
    }

    /**
     * Runs $fn in a transaction and returns its result. A deadlock or a lock wait timeout (another request working on
     * the same application or contract at the same moment) becomes 409 busy ("réessayez") instead of a server error.
     */
    private function transaction(callable $fn): mixed
    {
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($e instanceof PDOException && (($e->errorInfo[0] ?? $e->getCode()) === '40001' || in_array((int)($e->errorInfo[1] ?? 0), [1205, 1213], true))) {
                throw new SubscriptionException(409, 'busy', $this->t('Une autre opération est en cours sur cette demande. Réessayez.', 'Another operation is in progress on this application. Try again.'));
            }
            throw $e;
        }
    }

    /** The application row locked until the end of the transaction (latest committed version), or null. */
    private function lockApplication(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_applications WHERE id = ? AND org_id = ? FOR UPDATE');
        $stmt->execute([$id, $this->orgId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->decodeRow($row) : null;
    }

    /** The contract row of the applicant locked until the end of the transaction, or null. */
    private function lockPolicy(int $policyId, int $adherentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM mobile_policies WHERE id = ? AND adherent_id = ? FOR UPDATE');
        $stmt->execute([$policyId, $adherentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** A conditional status update matched nothing: someone else changed the application first. */
    private function statusChanged(): SubscriptionException
    {
        return new SubscriptionException(409, 'invalid_status', "Action impossible : la demande vient d'être modifiée. Rechargez la page.");
    }

    /** Local date (Y-m-d) of the approval, or null when the application was never approved. */
    private function approvalDate(array $app): ?string
    {
        if (empty($app['decided_at']) || !in_array($app['status'], ['approved', 'active'], true)) return null;
        return (new DateTimeImmutable($app['decided_at'], new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
    }

    /**
     * Spouse and dependants limits (DESIGN §1.4): at most the maxSpouses setting spouses (polygamous households), at most formula.maxDependents spouse + children.
     * Null when the members fit.
     */
    private function membersError(array $members, ?array $formula): ?string
    {
        $relations = array_count_values(array_map(fn($m) => (string)($m['relation'] ?? ''), $members));
        $spouses = $relations['spouse'] ?? 0;
        $maxSpouses = (int)($this->settings->get('maxSpouses') ?? self::MAX_SPOUSES);
        if ($spouses > $maxSpouses) return sprintf($this->t('Au plus %d conjoint(e)s.', 'At most %d spouses.'), $maxSpouses);
        if ($formula && $spouses + ($relations['child'] ?? 0) > (int)$formula['maxDependents']) {
            return sprintf($this->t('Cette formule accepte au plus %d ayants droit.', 'This plan accepts at most %d dependants.'), (int)$formula['maxDependents']);
        }
        return null;
    }

    /**
     * Application.message: staff's message (request for information, rejection reason, approval note), otherwise
     * the default text of the status in the reader's language (pay to activate; contract active).
     */
    private function publicMessage(array $app, ?array $policy): ?array
    {
        $message = $app['message'] ?: null;
        if (($message['text'] ?? null) === self::LEGACY_APPROVAL_MESSAGE) $message = null;
        if ($message !== null) return $message;
        $paid = $policy ? $this->paidAmount((int)$policy['id']) : 0;
        return match (true) {
            in_array($app['status'], ['submitted', 'info_requested'], true) && $paid > 0 && $policy['status'] === 'pending_review' => ['level' => 'info',
                'text' => sprintf($this->t("Paiement de %s reçu et mis en attente : votre contrat sera activé dès la décision de l'assureur.",
                    'Payment of %s received and held: your contract will be activated as soon as the insurer decides.'), SubSupport::money($paid))],
            $app['status'] === 'approved' && $paid > 0 && $policy !== null => ['level' => 'success', 'text' => sprintf($this->t(
                'Votre demande est acceptée. Réglez le complément de %s pour activer votre contrat.', 'Your application is approved. Pay the balance of %s to activate your contract.'),
                SubSupport::money($this->amountDue($policy)))],
            $app['status'] === 'approved' => ['level' => 'success', 'text' => $this->t('Votre demande est acceptée. Réglez votre cotisation pour activer votre contrat.',
                'Your application is approved. Pay your premium to activate your contract.')],
            $app['status'] === 'active' && $policy !== null => ['level' => 'success', 'text' => sprintf($this->t('Paiement reçu : votre contrat %s est actif.',
                'Payment received: your contract %s is active.'), $policy['number'])],
            default => null,
        };
    }

    private function userName(?int $userId): ?string
    {
        if ($userId === null) return null;
        $stmt = $this->pdo->prepare('SELECT full_name FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetchColumn() ?: null;
    }

    private function adherent(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM adherents WHERE id = ? AND org_id = ?');
        $stmt->execute([$id, $this->orgId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function contacts(int $adherentId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM adherent_contacts WHERE adherent_id = ?');
        $stmt->execute([$adherentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function memberLang(int $adherentId): string
    {
        try {
            $stmt = $this->pdo->prepare('SELECT language FROM mobile_preferences WHERE adherent_id = ?');
            $stmt->execute([$adherentId]);
            return $stmt->fetchColumn() === 'en' ? 'en' : 'fr';
        } catch (PDOException) {
            return 'fr';
        }
    }

    private function defaultPrincipal(array $adherent): array
    {
        return ['ref' => 'm1', 'relation' => 'principal', 'firstName' => $adherent['prenom'], 'lastName' => $adherent['nom'],
            'birthDate' => $adherent['date_naissance'], 'gender' => $adherent['sexe'] === 'feminin' ? 'F' : 'M', 'answers' => []];
    }

    /**
     * Members of PUT subscription/application, validated (exactly one principal; the spouse and dependants limits
     * are checked by membersError() on the resulting members and formula). Errors go to $fields.
     */
    private function normalizeMembers(mixed $input, array $adherent, array &$fields): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            $fields['members'] = $this->t('Liste des bénéficiaires invalide.', 'Invalid beneficiaries list.');
            return [];
        }
        $memberIndex = SubscriptionQuestionnaire::memberIndex($this->questionnaire);
        $members = [];
        $refs = [];
        $counts = ['principal' => 0, 'spouse' => 0, 'child' => 0];
        $error = null;
        foreach ($input as $raw) {
            if (!is_array($raw)) { $error = $this->t('Bénéficiaire invalide.', 'Invalid beneficiary.'); continue; }
            $ref = (string)($raw['ref'] ?? '');
            $relation = (string)($raw['relation'] ?? '');
            if (!preg_match('/^[A-Za-z0-9_-]{1,20}$/', $ref) || isset($refs[$ref])) { $error = $this->t('Référence de bénéficiaire invalide ou en double.', 'Invalid or duplicate beneficiary reference.'); continue; }
            if (!isset($counts[$relation])) { $error = $this->t('Lien de parenté invalide (principal, conjoint ou enfant).', 'Invalid relation (principal, spouse or child).'); continue; }
            $refs[$ref] = true;
            $counts[$relation]++;
            $text = fn(string $key) => ($v = trim((string)($raw[$key] ?? ''))) !== '' ? mb_substr($v, 0, 80) : null;
            $birthDate = $raw['birthDate'] ?? null;
            if ($birthDate !== null && $birthDate !== '') {
                $date = SubSupport::date((string)$birthDate);
                if (!$date || $date->format('Y-m-d') > date('Y-m-d')) { $error = $this->t('Date de naissance invalide (AAAA-MM-JJ).', 'Invalid birth date (YYYY-MM-DD).'); continue; }
            } else {
                $birthDate = null;
            }
            $gender = $raw['gender'] ?? null;
            if ($gender !== null && $gender !== '' && !in_array($gender, ['F', 'M'], true)) { $error = $this->t('Sexe invalide (F ou M).', 'Invalid sex (F or M).'); continue; }
            $member = ['ref' => $ref, 'relation' => $relation, 'firstName' => $text('firstName'), 'lastName' => $text('lastName'),
                'birthDate' => $birthDate, 'gender' => $gender ?: null,
                'answers' => SubscriptionQuestionnaire::normalizeAnswers($memberIndex, $raw['answers'] ?? [])];
            if ($relation === 'principal') {
                // The principal is the applicant: missing identity fields come from the account.
                $default = $this->defaultPrincipal($adherent);
                foreach (['firstName', 'lastName', 'birthDate', 'gender'] as $key) $member[$key] ??= $default[$key];
            }
            $members[] = $member;
        }
        if ($error === null && $counts['principal'] !== 1) {
            $error = $this->t('La demande doit avoir exactement un assuré principal.', 'The application must have exactly one main policyholder.');
        }
        if ($error !== null) $fields['members'] = $error;
        // Principal first, then spouse, then children (stable).
        usort($members, fn($a, $b) => array_search($a['relation'], ['principal', 'spouse', 'child'], true) <=> array_search($b['relation'], ['principal', 'spouse', 'child'], true));
        return $members;
    }

    /** Keeps only well-formed overrides for members of the application. */
    private function normalizeDecision(array $decision, array $app): array
    {
        $refs = array_column($app['data']['members'] ?? [], 'ref');
        $out = ['members' => []];
        foreach ((array)($decision['members'] ?? []) as $ref => $o) {
            if (!in_array((string)$ref, $refs, true) || !is_array($o)) continue;
            $clean = [];
            if (array_key_exists('accepted', $o) && $o['accepted'] !== null) $clean['accepted'] = filter_var($o['accepted'], FILTER_VALIDATE_BOOLEAN);
            foreach ((array)($o['families'] ?? []) as $family => $f) {
                if (!is_string($family) || !preg_match('/^[a-z0-9_]{1,40}$/', $family) || !is_array($f) || !isset($f['level'])) continue;
                $level = max(1, min(4, (int)$f['level']));
                $clean['families'][$family] = ['level' => $level] + (isset($f['rate']) && is_numeric($f['rate']) ? ['rate' => max(0, min(500, (int)$f['rate']))] : []);
            }
            if (isset($o['extraRate']) && is_numeric($o['extraRate'])) $clean['extraRate'] = max(-100, min(500, (int)$o['extraRate']));
            if (array_key_exists('exclusions', $o) && is_array($o['exclusions'])) {
                $clean['exclusions'] = array_values(array_filter(array_map(fn($e) => mb_substr(trim((string)$e), 0, 255), $o['exclusions']), fn($e) => $e !== ''));
            }
            if ($clean) $out['members'][(string)$ref] = $clean;
        }
        if (!empty($decision['note']) && is_string($decision['note'])) $out['note'] = mb_substr(trim($decision['note']), 0, 2000);
        return $out;
    }

    private function storeEvaluation(int $id): void
    {
        $app = $this->find($id);
        if (!$app || !$app['formula_id']) return;
        $result = $this->evaluate($app, [], false, 'fr');
        // Only while editable: never over the assessment stored at submission or frozen at approval.
        $this->pdo->prepare("UPDATE sub_applications SET estimate = ?, assessment = ?, total_premium = ? WHERE id = ? AND org_id = ? AND status IN ('draft', 'info_requested')")
            ->execute([SubSupport::json($result['estimate']), SubSupport::json($result['assessment']), $result['assessment']['totalPremium'], $id, $this->orgId]);
    }

    private function buildSnapshot(array $app, array $formula, array $result, array $estimateEn, ?string $note, ?int $userId): array
    {
        $assessment = $result['assessment'];
        $members = array_column($app['data']['members'], null, 'ref');
        $beneficiaries = [];
        foreach ($assessment['members'] as $m) {
            if (!$m['accepted']) continue;
            $raw = $members[$m['ref']] ?? [];
            $beneficiaries[] = [
                'ref' => $m['ref'], 'relation' => $m['relation'], 'relationLabel' => $m['relationLabel'],
                'firstName' => (string)($raw['firstName'] ?? ''), 'lastName' => (string)($raw['lastName'] ?? ''), 'fullName' => $m['fullName'],
                'birthDate' => $raw['birthDate'] ?? null, 'gender' => $raw['gender'] ?? null, 'age' => $m['age'],
                'basePremium' => $m['basePremium'], 'surchargeRate' => $m['surchargeRate'], 'surchargeAmount' => $m['surchargeAmount'], 'premium' => $m['premium'],
                'surcharges' => array_map(fn($s) => ['label' => $s['label'], 'rate' => $s['rate']], $m['surcharges']),
                'exclusions' => $m['exclusions'],
                'adherentId' => $m['relation'] === 'principal' ? (int)$app['adherent_id'] : null, 'memberNumber' => null,
            ];
        }
        $territoryLabel = '';
        foreach ($formula['territorialities'] as $t) {
            if ($t['code'] === $app['territoriality']) $territoryLabel = $t['label'];
        }
        return [
            'version' => 2,
            'applicationId' => (int)$app['id'],
            'applicationNumber' => $app['number'],
            'productId' => $formula['publicId'],
            'coverageRate' => $formula['coverageRate'],
            'territoriality' => $territoryLabel,
            'territorialityCode' => $app['territoriality'],
            'territorialityLabel' => $territoryLabel,
            'formula' => [
                'id' => $formula['id'], 'code' => $formula['code'], 'name' => $formula['name'], 'coverageRate' => $formula['coverageRate'],
                'annualLimit' => $formula['annualLimit'], 'familyLimit' => $formula['familyLimit'], 'feesAmount' => $formula['feesAmount'], 'provisional' => $formula['provisional'],
                'guarantees' => $formula['guarantees'], 'exclusions' => $formula['exclusions'], 'deductibleLabel' => $formula['deductibleLabel'],
            ],
            'beneficiaries' => $beneficiaries,
            'members' => array_values(array_map(fn($b) => ['fullName' => $b['fullName'], 'relationLabel' => $b['relationLabel'], 'birthDate' => $b['birthDate']],
                array_filter($beneficiaries, fn($b) => $b['relation'] !== 'principal'))),
            'fees' => $assessment['fees'],
            'totalPremium' => $assessment['totalPremium'],
            'estimate' => $result['estimate'],
            'estimateEn' => $estimateEn,
            'waitingPeriods' => array_map(fn($w) => $w + ['endDate' => null], (array)$this->settings->get('waitingPeriods')),
            'declarationVersion' => $app['declaration_version'],
            'declarationText' => $this->questionnaireIn('fr')['declaration']['text'] ?? null,
            'declarationAcceptedAt' => $app['declaration_accepted_at'],
            'questionnaireVersion' => $app['questionnaire_version'],
            'matrixVersion' => $assessment['matrixVersion'],
            'note' => $note,
            'approvedAt' => gmdate('Y-m-d\TH:i:s\Z'),
            'approvedBy' => $userId,
            'startDate' => null,
            'endDate' => null,
        ];
    }

    /** New payment link (previous ones revoked). @return array{token:string, url:string, expiresAt:string} */
    private function newPaymentLink(int $applicationId, int $policyId, ?string $email): array
    {
        $days = (int)$this->settings->get('paymentLinkDays');
        $token = bin2hex(random_bytes(32));
        $expires = gmdate('Y-m-d H:i:s', time() + $days * 86400);
        $this->pdo->prepare('UPDATE sub_payment_links SET revoked_at = UTC_TIMESTAMP() WHERE policy_id = ? AND org_id = ? AND revoked_at IS NULL')->execute([$policyId, $this->orgId]);
        $this->pdo->prepare('INSERT INTO sub_payment_links (org_id, application_id, policy_id, token_hash, sent_to, expires_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $applicationId, $policyId, hash('sha256', $token), $email, $expires]);
        return ['token' => $token, 'url' => SubSupport::appUrl() . '/assurplus/paiement/' . $token, 'expiresAt' => $expires];
    }

    private function sendApproval(array $app, string $policyNumber, array $link, bool $notify = true): void
    {
        $adherentId = (int)$app['adherent_id'];
        $lang = $this->memberLang($adherentId);
        $policy = $app['policy_id'] ? $this->policy((int)$app['policy_id']) : null;
        $due = $policy ? $this->amountDue($policy) : (int)$app['total_premium'];
        $this->notifier->send('application_approved', array_filter([$this->notifier->memberEmail($adherentId)]), $this->mailVars($app) + [
            'total' => $due, 'policyNumber' => $policyNumber, 'link' => $link['url'],
            'expiresAt' => SubSupport::frDate(substr($link['expiresAt'], 0, 10)), 'note' => $app['decision']['note'] ?? null,
        ], (int)$app['id'], $adherentId, $lang);
        if ($notify) {
            $this->notifier->notify($adherentId, 'subscription', SubSupport::t($lang, 'Demande acceptée', 'Application approved'),
                sprintf(SubSupport::t($lang, 'Votre demande est acceptée. Réglez %s pour activer votre contrat %s.', 'Your application is approved. Pay %s to activate your contract %s.'),
                    SubSupport::money($due), $policyNumber), 'subscription', 'app_' . $app['id']);
        }
    }

    private function mailVars(array $app): array
    {
        $formula = $app['formula_id'] ? $this->catalog->formula((int)$app['formula_id']) : null;
        $principal = null;
        foreach ($app['data']['members'] ?? [] as $m) {
            if (($m['relation'] ?? '') === 'principal') $principal = $m;
        }
        return ['firstName' => $principal['firstName'] ?? '', 'number' => (string)$app['number'], 'formula' => $formula['name'] ?? ''];
    }

    private function applicantName(array $app): string
    {
        foreach ($app['data']['members'] ?? [] as $m) {
            if (($m['relation'] ?? '') === 'principal') return SubSupport::memberName($m);
        }
        $adherent = $this->adherent((int)$app['adherent_id']);
        return $adherent ? trim($adherent['prenom'] . ' ' . $adherent['nom']) : '';
    }

    private function decisionLabel(string $decision): string
    {
        return match ($decision) {
            'standard' => 'Standard', 'surcharge' => 'Majoration / exclusion', 'review' => 'Étude nécessaire', 'ineligible' => 'Inéligible', default => $decision,
        };
    }

    private function insurerSummary(array $app, array $policy, string $invoiceNumber): array
    {
        $s = SubSupport::decode($policy['snapshot']);
        $lines = [
            'Contrat : ' . $policy['number'] . ' (demande ' . $app['number'] . ')',
            'Formule : ' . ($s['formula']['name'] ?? '') . ' — ' . (int)$policy['coverage_rate'] . ' %',
            'Période : ' . SubSupport::frDate($policy['start_date']) . ' → ' . SubSupport::frDate($policy['end_date']),
            'Prime annuelle : ' . SubSupport::money((int)$policy['total_premium']) . ' — facture ' . $invoiceNumber,
        ];
        foreach ($s['beneficiaries'] ?? [] as $b) {
            $lines[] = $b['fullName'] . ' (' . $b['relationLabel'] . ') — ' . ($b['memberNumber'] ?? '') . ' — ' . SubSupport::money((int)$b['premium'])
                . ($b['surchargeRate'] ? ' (majoration ' . $b['surchargeRate'] . ' %)' : '') . ($b['exclusions'] ? ' — exclusions : ' . implode(', ', $b['exclusions']) : '');
        }
        return $lines;
    }

    private function documentRows(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM sub_application_documents WHERE application_id = ? AND org_id = ? ORDER BY id');
        $stmt->execute([$applicationId, $this->orgId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function removeDocument(array $doc): void
    {
        $this->pdo->prepare('DELETE FROM sub_application_documents WHERE id = ? AND org_id = ?')->execute([$doc['id'], $this->orgId]);
        try {
            SecureFiles::delete($doc['path']);
        } catch (Throwable) {
        }
    }

    private function documentJson(array $d): array
    {
        return [
            'id' => 'doc_' . $d['id'],
            'memberRef' => $d['member_ref'],
            'kind' => $d['kind'],
            'label' => SubscriptionQuestionnaire::documentLabel($this->questionnaire, $d['kind']) ?? $d['kind'],
            'fileName' => $d['file_name'],
            'createdAt' => gmdate('Y-m-d\TH:i:s\Z', strtotime($d['created_at'] . ' UTC')),
        ];
    }

    private function documentContext(array $policy): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM organizations WHERE id = ?');
        $stmt->execute([$this->orgId]);
        $org = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $adherent = $this->adherent((int)$policy['adherent_id']) ?? [];
        $contacts = $this->contacts((int)$policy['adherent_id']) ?? [];
        return [
            'policy' => $policy,
            'snapshot' => SubSupport::decode($policy['snapshot']),
            'org' => $org,
            'applicant' => [
                'fullName' => trim(($adherent['prenom'] ?? '') . ' ' . ($adherent['nom'] ?? '')), 'birthDate' => $adherent['date_naissance'] ?? null,
                'email' => $contacts['email'] ?? null, 'phone' => $adherent['telephone'] ?? null, 'address' => $contacts['address'] ?? null, 'city' => $contacts['city'] ?? null,
            ],
        ];
    }
}
