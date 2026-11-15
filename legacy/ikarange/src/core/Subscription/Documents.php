<?php

/**
 * Invoice and contract (conditions particulières) PDFs of an online contract, built from the policy snapshot frozen
 * at approval (completed at activation). Pure: callers pass the rows.
 *
 * $ctx: policy (mobile_policies row), snapshot (decoded), org (organizations row), applicant
 * {fullName, birthDate, email, phone, address, city}, invoice (sub_invoices row, optional).
 */
final class SubscriptionDocuments
{
    public static function contractPdf(array $ctx): string
    {
        $policy = $ctx['policy'];
        $s = $ctx['snapshot'];
        $org = $ctx['org'] ?? [];
        $applicant = $ctx['applicant'] ?? [];
        $formula = $s['formula'] ?? [];
        $active = $policy['status'] === 'active';
        $pdf = new Pdf('Conditions particulières', ($org['name'] ?? '') . ' — ' . $policy['number']);

        if (!empty($formula['provisional'])) {
            $pdf->text("Tarif provisoire : barème en attente de l'assureur.", 9, true);
        }
        $pdf->heading('Contrat');
        $pdf->keyValue('Contrat n°', (string)$policy['number']);
        $pdf->keyValue('Demande n°', (string)($s['applicationNumber'] ?? ''));
        $pdf->keyValue('Assureur', (string)($org['name'] ?? ''));
        $pdf->keyValue('Formule', ($formula['name'] ?? '') . ' — taux de couverture ' . (int)($formula['coverageRate'] ?? $policy['coverage_rate']) . ' %');
        if (!empty($s['territorialityLabel'] ?? $s['territoriality'] ?? null)) $pdf->keyValue('Territorialité', (string)($s['territorialityLabel'] ?? $s['territoriality']));
        if (!empty($formula['annualLimit'])) $pdf->keyValue('Plafond annuel', SubSupport::money((int)$formula['annualLimit']) . ' par bénéficiaire');
        $pdf->keyValue('Période', $active
            ? 'du ' . SubSupport::frDate($policy['start_date']) . ' au ' . SubSupport::frDate($policy['end_date'])
            : "à compter de la date du paiement, pour un an");
        $pdf->keyValue('Statut', $active ? 'Actif' : 'En attente de paiement');

        $pdf->heading('Souscripteur');
        $pdf->keyValue('Nom', (string)($applicant['fullName'] ?? ''));
        if (!empty($applicant['birthDate'])) $pdf->keyValue('Né(e) le', SubSupport::frDate($applicant['birthDate']));
        if (!empty($applicant['email'])) $pdf->keyValue('E-mail', (string)$applicant['email']);
        if (!empty($applicant['phone'])) $pdf->keyValue('Téléphone', (string)$applicant['phone']);
        $address = trim(implode(', ', array_filter([(string)($applicant['address'] ?? ''), (string)($applicant['city'] ?? '')])));
        if ($address !== '') $pdf->keyValue('Adresse', $address);

        $pdf->heading('Bénéficiaires et primes annuelles');
        $rows = [];
        foreach ($s['beneficiaries'] ?? [] as $b) {
            $rows[] = [$b['fullName'], $b['relationLabel'], SubSupport::frDate($b['birthDate'] ?? null), (string)($b['memberNumber'] ?? '—'),
                SubSupport::money((int)$b['basePremium']), (int)$b['surchargeRate'] . ' %', SubSupport::money((int)$b['premium'])];
        }
        $pdf->table(['Bénéficiaire', 'Lien', 'Né(e) le', 'N° adhérent', 'Prime de base', 'Majoration', 'Prime'], $rows,
            [104, 70, 58, 72, 70, 55, 70], ['left', 'left', 'left', 'left', 'right', 'right', 'right']);
        foreach ($s['fees'] ?? [] as $fee) {
            if ((int)$fee['amount'] > 0) $pdf->keyValue($fee['label'], SubSupport::money((int)$fee['amount']));
        }
        $pdf->space(4);
        $pdf->keyValue('Prime totale annuelle', SubSupport::money((int)$policy['total_premium']));

        $pdf->heading('Majorations');
        $any = false;
        foreach ($s['beneficiaries'] ?? [] as $b) {
            if (!$b['surcharges']) continue;
            $any = true;
            $pdf->bullet($b['fullName'] . ' : ' . implode(', ', array_map(fn($x) => $x['label'] . ' +' . $x['rate'] . ' %', $b['surcharges'])));
        }
        if (!$any) $pdf->text('Aucune majoration.');

        $pdf->heading('Exclusions particulières');
        $any = false;
        foreach ($s['beneficiaries'] ?? [] as $b) {
            if (!$b['exclusions']) continue;
            $any = true;
            $pdf->bullet($b['fullName'] . ' : ' . implode(', ', $b['exclusions']));
        }
        foreach ($formula['exclusions'] ?? [] as $exclusion) {
            $any = true;
            $pdf->bullet($exclusion);
        }
        if (!$any) $pdf->text('Aucune exclusion particulière.');

        $pdf->heading("Délais d'attente");
        foreach ($s['waitingPeriods'] ?? [] as $w) {
            $pdf->bullet($w['label'] . ' : ' . $w['months'] . ' mois' . (!empty($w['endDate']) ? " (jusqu'au " . SubSupport::frDate($w['endDate']) . ')' : ' à compter du début du contrat'));
        }

        if (!empty($formula['guarantees'])) {
            $pdf->heading('Garanties');
            $pdf->table(['Garantie', 'Taux', 'Plafond'], array_map(fn($g) => [$g['label'], (string)($g['rateLabel'] ?? ''), (string)($g['limitLabel'] ?? '')], $formula['guarantees']),
                [200, 80, 219]);
        }

        $pdf->heading('Déclaration du souscripteur');
        $pdf->keyValue('Version', (string)($s['declarationVersion'] ?? ''));
        if (!empty($s['declarationAcceptedAt'])) $pdf->keyValue('Acceptée le', SubSupport::frDate(substr((string)$s['declarationAcceptedAt'], 0, 10)));
        if (!empty($s['declarationText'])) $pdf->text((string)$s['declarationText'], 9);
        if (!empty($s['note'])) {
            $pdf->heading("Note de l'assureur");
            $pdf->text((string)$s['note']);
        }
        return $pdf->output();
    }

    public static function invoicePdf(array $ctx): string
    {
        $policy = $ctx['policy'];
        $s = $ctx['snapshot'];
        $org = $ctx['org'] ?? [];
        $applicant = $ctx['applicant'] ?? [];
        $invoice = $ctx['invoice'];
        $pdf = new Pdf('Facture ' . $invoice['number'], ($org['name'] ?? '') . ' — ' . $invoice['number']);

        $pdf->heading('Émetteur');
        $pdf->keyValue('Assureur', (string)($org['name'] ?? ''));
        if (!empty($org['address'])) $pdf->keyValue('Adresse', (string)$org['address']);
        if (!empty($org['contact_email'])) $pdf->keyValue('E-mail', (string)$org['contact_email']);
        if (!empty($org['contact_phone'])) $pdf->keyValue('Téléphone', (string)$org['contact_phone']);

        $pdf->heading('Client');
        $pdf->keyValue('Nom', (string)($applicant['fullName'] ?? ''));
        if (!empty($applicant['email'])) $pdf->keyValue('E-mail', (string)$applicant['email']);
        $address = trim(implode(', ', array_filter([(string)($applicant['address'] ?? ''), (string)($applicant['city'] ?? '')])));
        if ($address !== '') $pdf->keyValue('Adresse', $address);

        $pdf->heading('Facture');
        $pdf->keyValue('Numéro', (string)$invoice['number']);
        $pdf->keyValue('Date', SubSupport::frDate($invoice['paid_at']));
        $pdf->keyValue('Contrat', (string)$policy['number'] . ' — ' . ($s['formula']['name'] ?? ''));
        $pdf->keyValue('Période couverte', 'du ' . SubSupport::frDate($policy['start_date']) . ' au ' . SubSupport::frDate($policy['end_date']));

        $rows = [];
        foreach ($s['beneficiaries'] ?? [] as $b) {
            $rows[] = ['Cotisation annuelle — ' . $b['fullName'] . ' (' . $b['relationLabel'] . ')' . ((int)$b['surchargeRate'] > 0 ? ', majoration ' . (int)$b['surchargeRate'] . ' %' : ''),
                SubSupport::money((int)$b['premium'])];
        }
        foreach ($s['fees'] ?? [] as $fee) {
            if ((int)$fee['amount'] > 0) $rows[] = [$fee['label'], SubSupport::money((int)$fee['amount'])];
        }
        $rows[] = ['Total', SubSupport::money((int)$invoice['amount'])];
        $pdf->table(['Désignation', 'Montant'], $rows, [379, 120], ['left', 'right']);
        $pdf->space(6);
        $method = match ((string)$invoice['payment_method']) {
            'wave' => 'Wave', 'orange_money' => 'Orange Money', 'card' => 'Carte bancaire', 'cash' => 'Espèces',
            'transfer' => 'Virement', 'cheque' => 'Chèque', default => (string)$invoice['payment_method'],
        };
        $pdf->keyValue('Payée le', SubSupport::frDate($invoice['paid_at']) . ' — ' . $method . ($invoice['payment_reference'] ? ' (réf. ' . $invoice['payment_reference'] . ')' : ''));
        $pdf->text('Facture acquittée. Montants en francs CFA (XOF).', 9, true);
        return $pdf->output();
    }
}
