<?php

/**
 * E-mails (DESIGN §6) and in-app notifications of the online subscription.
 *
 * Events: application_submitted, application_submitted_staff, information_requested, application_approved,
 * application_rejected, payment_received, contract_activated_insurer. Every attempt (one per recipient) is logged in
 * sub_mail_log, including "skipped" when there is no recipient. Sending never throws: a failed e-mail never blocks
 * the business action.
 */
final class SubscriptionNotifier
{
    private Mailer $mailer;

    public function __construct(private PDO $pdo, private int $orgId, ?Mailer $mailer = null)
    {
        $this->mailer = $mailer ?? new Mailer();
    }

    /** In-app notification (GET /api/mobile/v1/notifications). */
    public function notify(int $adherentId, string $category, string $title, string $body, ?string $targetKind = 'subscription', ?string $targetId = null): void
    {
        $this->pdo->prepare('INSERT INTO sub_notifications (org_id, adherent_id, category, title, body, target_kind, target_id) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$this->orgId, $adherentId, mb_substr($category, 0, 30), mb_substr($title, 0, 255), $body, $targetKind, $targetId]);
    }

    /** The member's e-mail (adherent_contacts), or null. */
    public function memberEmail(int $adherentId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT email FROM adherent_contacts WHERE adherent_id = ?');
        $stmt->execute([$adherentId]);
        $email = $stmt->fetchColumn();
        return $email ? (string)$email : null;
    }

    /** Insurer recipients: settings.notifyEmails, else organizations.contact_email. */
    public function insurerRecipients(array $settings): array
    {
        $emails = array_values(array_filter((array)($settings['notifyEmails'] ?? []), fn($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
        if ($emails) return $emails;
        $stmt = $this->pdo->prepare('SELECT contact_email FROM organizations WHERE id = ?');
        $stmt->execute([$this->orgId]);
        $email = trim((string)$stmt->fetchColumn());
        return filter_var($email, FILTER_VALIDATE_EMAIL) ? [$email] : [];
    }

    /**
     * Sends one event to each recipient and logs every attempt.
     * @param list<string> $recipients
     * @param array $vars template variables (see template())
     * @param list<array{name:string,mime:string,content:string}> $attachments
     * @return list<array{recipient:string,status:string,error:?string}>
     */
    public function send(string $event, array $recipients, array $vars, ?int $applicationId, ?int $adherentId, string $lang = 'fr', array $attachments = []): array
    {
        [$subject, $html, $text] = $this->template($event, $vars, $lang);
        $results = [];
        if (!$recipients) {
            $this->log($event, '-', $subject, 'skipped', null, $lang === 'en' ? 'No recipient' : 'Aucun destinataire', null, $applicationId, $adherentId);
            return [['recipient' => '-', 'status' => 'skipped', 'error' => 'Aucun destinataire']];
        }
        foreach (array_unique($recipients) as $recipient) {
            try {
                $result = $this->mailer->send($recipient, $subject, $html, $text, $attachments, $event);
            } catch (Throwable $e) {
                $result = ['status' => 'failed', 'error' => $e->getMessage(), 'file' => null];
            }
            $this->log($event, $recipient, $subject, $result['status'], $this->mailer->transport(), $result['error'], $result['file'], $applicationId, $adherentId);
            $results[] = ['recipient' => $recipient, 'status' => $result['status'], 'error' => $result['error']];
        }
        return $results;
    }

    /** Mail log of an application (back-office history). */
    public function mailLog(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, event, recipient, subject, status, transport, error, created_at FROM sub_mail_log WHERE org_id = ? AND application_id = ? ORDER BY id');
        $stmt->execute([$this->orgId, $applicationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function log(string $event, string $recipient, string $subject, string $status, ?string $transport, ?string $error, ?string $file, ?int $applicationId, ?int $adherentId): void
    {
        try {
            $this->pdo->prepare('INSERT INTO sub_mail_log (org_id, application_id, adherent_id, event, recipient, subject, status, transport, error, file) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$this->orgId, $applicationId, $adherentId, $event, mb_substr($recipient, 0, 255), mb_substr($subject, 0, 255), $status, $transport, $error, $file]);
        } catch (Throwable $e) {
            error_log('subscription mail log: ' . $e->getMessage());
        }
    }

    // ── Templates ───────────────────────────────────────

    /**
     * [subject, html, text]. Variables: firstName, number, formula, total, adminUrl, applicantName, members (count),
     * decision, message, reason, note, link, expiresAt, policyNumber, period, memberNumbers (list "Nom : N°"),
     * insurerName, summary (list of lines).
     */
    public function template(string $event, array $v, string $lang = 'fr'): array
    {
        $t = fn(string $fr, string $en) => $lang === 'en' ? $en : $fr;
        $number = (string)($v['number'] ?? '');
        $hello = $t('Bonjour', 'Hello') . (!empty($v['firstName']) ? ' ' . $v['firstName'] : '') . ',';
        $app = Mailer::fromName();
        $blocks = [];
        switch ($event) {
            case 'application_submitted':
                $subject = $t('Demande de souscription reçue', 'Subscription application received') . " — $number";
                $blocks = [
                    ['p', $hello],
                    ['p', sprintf($t('Nous avons bien reçu votre demande de souscription n° %s (formule %s).', 'We have received your subscription application no. %s (%s plan).'), $number, $v['formula'] ?? '')],
                    ['p', $t("Prochaines étapes : l'assureur étudie votre questionnaire médical et vos pièces justificatives. Vous recevrez sa décision par e-mail et dans l'application. S'il manque une information, vous serez prévenu(e) pour compléter votre demande.",
                        "Next steps: the insurer reviews your medical questionnaire and documents. You will receive the decision by e-mail and in the app. If anything is missing, you will be told how to complete your application.")],
                ];
                if (isset($v['total'])) $blocks[] = ['kv', [[$t('Estimation', 'Estimate'), SubSupport::money((int)$v['total']) . ' ' . $t('par an, sous réserve de validation', 'per year, subject to approval')]]];
                break;
            case 'application_submitted_staff':
                $subject = $t('Nouvelle demande de souscription à étudier', 'New subscription application to review') . " — $number";
                $blocks = [
                    ['p', $t('Une demande de souscription en ligne attend votre étude.', 'An online subscription application is waiting for review.')],
                    ['kv', [
                        [$t('Demande', 'Application'), $number],
                        [$t('Souscripteur', 'Applicant'), (string)($v['applicantName'] ?? '')],
                        [$t('Formule', 'Plan'), (string)($v['formula'] ?? '')],
                        [$t('Bénéficiaires', 'Beneficiaries'), (string)($v['members'] ?? '')],
                        [$t('Proposition', 'Proposal'), (string)($v['decision'] ?? '')],
                        [$t('Estimation', 'Estimate'), isset($v['total']) ? SubSupport::money((int)$v['total']) : ''],
                    ]],
                    ['link', $v['adminUrl'] ?? '', $t('Ouvrir la demande', 'Open the application')],
                ];
                break;
            case 'information_requested':
                $subject = $t('Informations complémentaires demandées', 'More information needed') . " — $number";
                $blocks = [
                    ['p', $hello],
                    ['p', sprintf($t("L'assureur a besoin d'informations complémentaires pour étudier votre demande n° %s :", 'The insurer needs more information to review your application no. %s:'), $number)],
                    ['quote', (string)($v['message'] ?? '')],
                    ['p', sprintf($t("Ouvrez l'application %s pour compléter votre demande, puis renvoyez-la.", 'Open the %s app to complete your application, then send it again.'), $app)],
                ];
                break;
            case 'application_approved':
                $subject = $t('Votre demande de souscription est acceptée', 'Your subscription application is approved') . " — $number";
                $blocks = [
                    ['p', $hello],
                    ['p', sprintf($t("Bonne nouvelle : l'assureur a accepté votre demande n° %s.", 'Good news: the insurer approved your application no. %s.'), $number)],
                    ['kv', [
                        [$t('Contrat', 'Contract'), (string)($v['policyNumber'] ?? '')],
                        [$t('Formule', 'Plan'), (string)($v['formula'] ?? '')],
                        [$t('Prime annuelle', 'Annual premium'), SubSupport::money((int)($v['total'] ?? 0))],
                    ]],
                ];
                if (!empty($v['note'])) $blocks[] = ['quote', (string)$v['note']];
                $blocks[] = ['p', $t("Votre contrat sera actif dès réception du paiement. Vous pouvez payer depuis l'application ou avec ce lien :", 'Your contract becomes active as soon as the payment is received. You can pay in the app or with this link:')];
                $blocks[] = ['link', $v['link'] ?? '', $t('Payer ma cotisation', 'Pay my premium')];
                if (!empty($v['expiresAt'])) $blocks[] = ['small', sprintf($t("Lien valable jusqu'au %s.", 'Link valid until %s.'), $v['expiresAt'])];
                break;
            case 'application_rejected':
                $subject = $t('Votre demande de souscription', 'Your subscription application') . " — $number";
                $blocks = [
                    ['p', $hello],
                    ['p', sprintf($t("Après étude, l'assureur n'a pas pu accepter votre demande de souscription n° %s.", 'After review, the insurer could not accept your subscription application no. %s.'), $number)],
                    ['quote', (string)($v['reason'] ?? '')],
                    ['p', $t("Pour toute question, répondez à cet e-mail ou contactez votre assureur.", 'For any question, reply to this e-mail or contact your insurer.')],
                ];
                break;
            case 'payment_received':
                $subject = sprintf($t('Paiement reçu — votre contrat %s est actif', 'Payment received — your contract %s is active'), (string)($v['policyNumber'] ?? ''));
                $blocks = [
                    ['p', $hello],
                    ['p', sprintf($t('Nous avons bien reçu votre paiement de %s. Votre contrat est actif.', 'We have received your payment of %s. Your contract is active.'), SubSupport::money((int)($v['total'] ?? 0)))],
                    ['kv', [
                        [$t('Contrat', 'Contract'), (string)($v['policyNumber'] ?? '')],
                        [$t('Période', 'Period'), (string)($v['period'] ?? '')],
                    ]],
                    ['p', $t("Numéros d'adhérent (carte disponible dans l'application pour chaque bénéficiaire) :", 'Member numbers (a card is available in the app for each beneficiary):')],
                    ['list', (array)($v['memberNumbers'] ?? [])],
                    ['p', $t('Vous trouverez en pièces jointes votre facture et vos conditions particulières.', 'Your invoice and policy conditions are attached.')],
                ];
                break;
            case 'contract_activated_insurer':
                $subject = sprintf($t('Contrat activé — %s (%s)', 'Contract activated — %s (%s)'), (string)($v['policyNumber'] ?? ''), (string)($v['applicantName'] ?? ''));
                $blocks = [
                    ['p', $t('Un contrat souscrit en ligne vient d\'être payé et activé. Récapitulatif :', 'A contract subscribed online has just been paid and activated. Summary:')],
                    ['list', (array)($v['summary'] ?? [])],
                    ['p', $t('Les conditions particulières sont jointes.', 'The policy conditions are attached.')],
                ];
                break;
            default:
                throw new InvalidArgumentException("Unknown mail event $event");
        }
        $blocks[] = ['small', $t("Cet e-mail est envoyé automatiquement par $app.", "This e-mail was sent automatically by $app.")];
        return [$subject, $this->html($subject, $blocks), $this->text($blocks)];
    }

    private function html(string $subject, array $blocks): string
    {
        $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $body = '';
        foreach ($blocks as $block) {
            switch ($block[0]) {
                case 'p': $body .= '<p style="margin:0 0 14px">' . nl2br($e($block[1])) . '</p>'; break;
                case 'small': $body .= '<p style="margin:16px 0 0;color:#6b7b77;font-size:12px">' . $e($block[1]) . '</p>'; break;
                case 'quote': $body .= '<blockquote style="margin:0 0 14px;padding:10px 14px;background:#f2f5f4;border-left:4px solid #2dd4a8">' . nl2br($e($block[1])) . '</blockquote>'; break;
                case 'kv':
                    $body .= '<table style="border-collapse:collapse;margin:0 0 14px">';
                    foreach ($block[1] as [$k, $val]) $body .= '<tr><td style="padding:4px 12px 4px 0;color:#4a5a54">' . $e($k) . '</td><td style="padding:4px 0;font-weight:600">' . $e((string)$val) . '</td></tr>';
                    $body .= '</table>';
                    break;
                case 'list':
                    $body .= '<ul style="margin:0 0 14px;padding-left:20px">';
                    foreach ($block[1] as $item) $body .= '<li>' . $e((string)$item) . '</li>';
                    $body .= '</ul>';
                    break;
                case 'link':
                    if ($block[1] !== '') $body .= '<p style="margin:0 0 14px"><a href="' . $e($block[1]) . '" style="display:inline-block;background:#1a3a3a;color:#fff;padding:12px 18px;border-radius:10px;text-decoration:none;font-weight:600">' . $e($block[2]) . '</a></p><p style="margin:0 0 14px;font-size:12px;color:#6b7b77">' . $e($block[1]) . '</p>';
                    break;
            }
        }
        return '<!doctype html><html><head><meta charset="utf-8"><title>' . $e($subject) . '</title></head>'
            . '<body style="margin:0;background:#f5f5f9;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#0b1f1a">'
            . '<div style="max-width:560px;margin:0 auto;padding:24px 16px"><div style="background:#fff;border-radius:14px;padding:24px">'
            . $body . '</div></div></body></html>';
    }

    private function text(array $blocks): string
    {
        $out = [];
        foreach ($blocks as $block) {
            switch ($block[0]) {
                case 'p': case 'small': $out[] = $block[1]; break;
                case 'quote': $out[] = '> ' . str_replace("\n", "\n> ", $block[1]); break;
                case 'kv': $out[] = implode("\n", array_map(fn($row) => $row[0] . ' : ' . $row[1], $block[1])); break;
                case 'list': $out[] = implode("\n", array_map(fn($i) => '- ' . $i, $block[1])); break;
                case 'link': if ($block[1] !== '') $out[] = $block[2] . ' : ' . $block[1]; break;
            }
        }
        return implode("\n\n", $out) . "\n";
    }
}
