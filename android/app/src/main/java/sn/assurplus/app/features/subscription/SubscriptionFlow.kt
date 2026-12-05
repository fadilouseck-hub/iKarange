package sn.assurplus.app.features.subscription

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.ScrollState
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.hideFromAccessibility
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import sn.assurplus.app.app.AppTab
import sn.assurplus.app.app.LocalEnv
import sn.assurplus.app.core.format.DateText
import sn.assurplus.app.core.format.Money
import sn.assurplus.app.core.format.Percent
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.Application
import sn.assurplus.app.core.model.Estimate
import sn.assurplus.app.core.model.Gender
import sn.assurplus.app.core.model.LocalDay
import sn.assurplus.app.core.model.MemberRelation
import sn.assurplus.app.core.model.Message
import sn.assurplus.app.core.model.Product
import sn.assurplus.app.core.model.StatusTone
import sn.assurplus.app.designsystem.Card
import sn.assurplus.app.designsystem.DS
import sn.assurplus.app.designsystem.DSAlert
import sn.assurplus.app.designsystem.ErrorStateView
import sn.assurplus.app.designsystem.GlassTextButton
import sn.assurplus.app.designsystem.Hairline
import sn.assurplus.app.designsystem.InfoRow
import sn.assurplus.app.designsystem.InitialsAvatar
import sn.assurplus.app.designsystem.MessageBanner
import sn.assurplus.app.designsystem.PrimaryButton
import sn.assurplus.app.designsystem.Screen
import sn.assurplus.app.designsystem.SecondaryButton
import sn.assurplus.app.designsystem.SectionHeader
import sn.assurplus.app.designsystem.SegmentedPicker
import sn.assurplus.app.designsystem.SkeletonCard
import sn.assurplus.app.designsystem.StatusBadge
import sn.assurplus.app.designsystem.StepProgress
import sn.assurplus.app.designsystem.TextLink
import sn.assurplus.app.designsystem.ToggleRow
import sn.assurplus.app.designsystem.card
import sn.assurplus.app.designsystem.sym
import sn.assurplus.app.features.network.NetworkScreen
import sn.assurplus.app.features.payment.PaymentStepView
import sn.assurplus.app.tenant.Tenant
import java.time.LocalDate

private typealias Step = SubscriptionViewModel.Step

/**
 * Online subscription presented as a sheet over the welcome screen or the tabs (iOS `SubscriptionFlowView`). It
 * survives the sign-in of the account step and resumes a saved application at the step matching its status.
 */
@Composable
fun SubscriptionFlow(onDismiss: () -> Unit) {
    val env = LocalEnv.current
    val scope = rememberCoroutineScope()
    val model = remember { SubscriptionViewModel(env, scope) }
    var dependentForm by remember { mutableStateOf<MemberRelation?>(null) }
    var showNetwork by remember { mutableStateOf(false) }

    LaunchedEffect(model) { model.load() }
    // System back goes to the previous step (data is kept), otherwise closes the flow like "Fermer".
    BackHandler {
        when {
            showNetwork -> showNetwork = false
            model.canGoBack -> model.back()
            else -> onDismiss()
        }
    }

    Box(Modifier.fillMaxSize()) {
        Screen(
            t("Souscription"),
            largeTitle = false,
            scrollable = false,
            contentPadding = PaddingValues(0.dp),
            spacing = 0.dp,
            leading = {
                if (model.canGoBack) {
                    GlassTextButton(t("Retour"), { model.back() }, tint = DS.Palette.accent, tag = "subscription.back")
                }
            },
            actions = { GlassTextButton(t("Fermer"), onDismiss, tint = DS.Palette.accent, tag = "subscription.close") },
        ) {
            if (model.step.isForm) {
                val (current, total) = model.progress
                StepProgress(
                    current, total, model.step.title,
                    Modifier.padding(start = DS.Spacing.l, end = DS.Spacing.l, top = DS.Spacing.l, bottom = DS.Spacing.s),
                )
            }
            val scrollState = remember(model.step, model.questionnairePage) { ScrollState(0) }
            Column(
                Modifier
                    .weight(1f)
                    .fillMaxWidth()
                    .verticalScroll(scrollState)
                    .padding(DS.Spacing.l),
                verticalArrangement = Arrangement.spacedBy(DS.Spacing.l),
            ) {
                model.error?.let { error ->
                    val missing = error.fieldErrors["missing"]
                    MessageBanner(Message(Message.Level.error, listOfNotNull(error.userMessage, missing).joinToString("\n")), Modifier.testTag("subscription.error"))
                }
                // Staff's request for information, shown while the applicant edits the form.
                if (model.step.isForm) {
                    model.staffMessage?.let { MessageBanner(it.copy(level = Message.Level.warning), Modifier.testTag("subscription.staffMessage")) }
                }
                when {
                    model.questionnaire == null && model.isLoading -> SkeletonCard(lines = 5)
                    model.questionnaire == null -> model.error?.let { ErrorStateView(it, { scope.launch { model.load() } }) }
                    else -> when (model.step) {
                        Step.account -> AccountStep(model)
                        Step.formula -> FormulaStep(model) { showNetwork = true }
                        Step.beneficiaries -> BeneficiariesStep(model) { dependentForm = it }
                        Step.questionnaire -> QuestionnaireStep(model)
                        Step.documents -> DocumentsStep(model)
                        Step.estimate -> EstimateStep(model)
                        Step.declaration -> DeclarationStep(model)
                        Step.submitted -> SubmittedStep(model, onDismiss)
                        Step.payment -> PaymentStep(model)
                        Step.paid -> PaidStep(model)
                        Step.closed -> ClosedStep(model, onDismiss)
                    }
                }
            }
            if (model.step.isForm && model.questionnaire != null) {
                Box(Modifier.fillMaxWidth().background(DS.Palette.background).padding(DS.Spacing.l)) {
                    PrimaryButton(
                        when (model.step) {
                            Step.account -> t("Créer mon compte")
                            Step.declaration -> t("Envoyer ma demande")
                            else -> t("Continuer")
                        },
                        { scope.launch { model.next() } },
                        enabled = model.canContinue,
                        loading = model.isWorking,
                        tag = "subscription.next",
                    )
                }
            }
        }

        if (showNetwork) {
            Column(Modifier.fillMaxSize().background(DS.Palette.background)) {
                Row(Modifier.fillMaxWidth().padding(horizontal = DS.Spacing.l, vertical = DS.Spacing.s), horizontalArrangement = Arrangement.End) {
                    GlassTextButton(t("Fermer"), { showNetwork = false }, tint = DS.Palette.accent, tag = "subscription.network.close")
                }
                Box(Modifier.weight(1f)) { NetworkScreen() }
            }
        }
    }

    dependentForm?.let { relation ->
        DependentFormSheet(relation, onDismiss = { dependentForm = null }) { firstName, lastName, birthDate, gender ->
            model.addDependent(relation, firstName, lastName, birthDate, gender)
        }
    }
}

// MARK: - Formula

@Composable
private fun FormulaStep(model: SubscriptionViewModel, onShowNetwork: () -> Unit) {
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(t("Choisissez votre formule"), style = DS.Typography.title, color = DS.Palette.textPrimary)
        Text(
            t("La prime définitive est fixée par l'assureur après étude de votre questionnaire médical."),
            style = DS.Typography.callout, color = DS.Palette.textSecondary,
        )
        model.products.forEach { product ->
            ProductCard(product, model.productId == product.id, Modifier.testTag("subscription.product.${product.id}")) { model.select(product) }
        }
        model.product?.let { product ->
            if (product.coverageRates.size > 1) {
                Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                    Text(t("Taux de couverture"), style = DS.Typography.headline, color = DS.Palette.textPrimary)
                    SegmentedPicker(
                        product.coverageRates, model.coverageRate ?: product.coverageRates.last(), { Percent.format(it) },
                        { model.coverageRate = it }, tag = "subscription.rate",
                    )
                }
            }
            if (product.territorialities.size > 1) {
                Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                    Text(t("Territorialité"), style = DS.Typography.headline, color = DS.Palette.textPrimary)
                    MenuPicker(
                        product.territorialities.map { it.code }, model.territoriality ?: product.territorialities.first().code,
                        { code -> product.territorialities.firstOrNull { it.code == code }?.label ?: code },
                        { model.territoriality = it }, tag = "subscription.territoriality",
                    )
                }
            }
            if (product.prices.isNotEmpty()) {
                Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                    Text(t("Prime annuelle par bénéficiaire"), style = DS.Typography.headline, color = DS.Palette.textPrimary)
                    product.prices.forEach { row ->
                        InfoRow(t("%@ (%lld–%lld ans)", beneficiaryLabel(row.beneficiary), row.ageMin, row.ageMax), Money.format(row.amount))
                    }
                    if (product.feesAmount > 0) InfoRow(t("Frais d'adhésion"), Money.format(product.feesAmount))
                }
            }
            if (product.waitingPeriods.isNotEmpty()) {
                Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                    Text(t("Délais d'attente"), style = DS.Typography.headline, color = DS.Palette.textPrimary)
                    product.waitingPeriods.forEach { Text(t("• %@", it), style = DS.Typography.callout, color = DS.Palette.textPrimary) }
                }
            }
        }
        TextLink(t("Voir le réseau de soins"), onShowNetwork, symbol = "map", tag = "subscription.network")
    }
}

private fun beneficiaryLabel(code: String): String = when (code) {
    "principal" -> t("Assuré(e) principal(e)")
    "spouse" -> t("Conjoint(e)")
    "child" -> t("Enfant")
    else -> code
}

@Composable
private fun ProductCard(product: Product, isSelected: Boolean, modifier: Modifier = Modifier, onClick: () -> Unit) {
    val shape = RoundedCornerShape(DS.Radius.l)
    Column(
        modifier
            .fillMaxWidth()
            .clip(shape)
            .background(DS.Palette.surface, shape)
            .border(if (isSelected) 2.dp else 1.dp, if (isSelected) DS.Palette.accent else DS.Palette.border, shape)
            .clickable(role = Role.Button, onClick = onClick)
            .semantics { selected = isSelected }
            .padding(DS.Spacing.l),
        verticalArrangement = Arrangement.spacedBy(DS.Spacing.s),
    ) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
            Text(product.name, style = DS.Typography.title3.copy(fontWeight = FontWeight.Bold), color = DS.Palette.textPrimary)
            if (product.highlight == true) StatusBadge(t("Recommandée"), StatusTone.success)
            Box(Modifier.weight(1f))
            Icon(
                sym(if (isSelected) "checkmark.circle.fill" else "circle"), null,
                tint = if (isSelected) DS.Palette.accent else DS.Palette.border, modifier = Modifier.size(28.dp),
            )
        }
        if (product.provisional) StatusBadge(t("Tarif provisoire"), StatusTone.warning, Modifier.testTag("subscription.provisional.${product.id}"))
        product.tagline?.let { Text(it, style = DS.Typography.callout, color = DS.Palette.textSecondary) }
        product.premiumFrom?.let {
            Text(t("À partir de %@ / an", Money.format(it)), style = DS.Typography.footnote.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary)
        }
        product.coverageRates.firstOrNull()?.let { InfoRow(t("Couverture"), Percent.format(it)) }
        product.annualLimit?.let { InfoRow(t("Plafond annuel"), Money.format(it)) }
        product.guarantees.forEach { guarantee ->
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                Icon(sym("checkmark"), null, tint = DS.Palette.success, modifier = Modifier.size(20.dp))
                Text(
                    listOfNotNull(guarantee.label, guarantee.rateLabel, guarantee.limitLabel).joinToString(" — "),
                    style = DS.Typography.caption, color = DS.Palette.textPrimary,
                )
            }
        }
    }
}

// MARK: - Beneficiaries

@Composable
private fun BeneficiariesStep(model: SubscriptionViewModel, onAdd: (MemberRelation) -> Unit) {
    var showPrincipalDate by remember { mutableStateOf(false) }
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(t("Qui souhaitez-vous couvrir ?"), style = DS.Typography.title, color = DS.Palette.textPrimary)
        model.principal?.let { principal ->
            Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                MemberRow(principal, onRemove = null)
                if (principal.birthDate == null || principal.gender == null) {
                    Text(t("Complétez votre date de naissance et votre sexe."), style = DS.Typography.footnote, color = DS.Palette.warning)
                    TextLink(
                        principal.birthDate?.let { DateText.day(it) } ?: t("Date de naissance"), { showPrincipalDate = true },
                        tag = "subscription.principal.birthDate",
                    )
                    SegmentedPicker(Gender.entries, principal.gender ?: Gender.female, { it.label }, { model.updatePrincipal(gender = it) })
                }
            }
        }
        Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) {
            SectionHeader(t("Ayants droit"))
            if (model.dependants.isEmpty()) {
                Text(t("Ajoutez votre conjoint(e) et vos enfants pour les couvrir."), style = DS.Typography.callout, color = DS.Palette.textSecondary)
            }
            model.dependants.forEachIndexed { index, member ->
                if (index > 0) Hairline()
                MemberRow(member) { model.removeMember(member.ref) }
            }
            Text(
                t("Jusqu'à %lld conjoint(e)s, %lld ayants droit au maximum pour cette formule.", model.maxSpouses, model.maxDependents),
                style = DS.Typography.caption, color = DS.Palette.textSecondary,
            )
        }
        SecondaryButton(if (model.spouseCount == 0) t("Ajouter mon conjoint") else t("Ajouter un(e) autre conjoint(e)"), { onAdd(MemberRelation.spouse) }, enabled = model.canAddSpouse, symbol = "person.badge.plus", tag = "subscription.addSpouse")
        SecondaryButton(t("Ajouter un enfant"), { onAdd(MemberRelation.child) }, enabled = model.canAddDependent, symbol = "person.badge.plus", tag = "subscription.addChild")
    }
    if (showPrincipalDate) {
        BirthDatePickerDialog(model.principal?.birthDate ?: LocalDay.of(LocalDate.now().minusYears(30)), onDismiss = { showPrincipalDate = false }) {
            model.updatePrincipal(birthDate = it)
        }
    }
}

@Composable
private fun MemberRow(member: SubscriptionViewModel.MemberDraft, onRemove: (() -> Unit)?) {
    Row(
        Modifier.testTag("subscription.member.${member.ref}"),
        verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s),
    ) {
        InitialsAvatar(member.fullName, size = 36.dp)
        Column(Modifier.weight(1f)) {
            Text(member.fullName, style = DS.Typography.subheadline.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary)
            Text(
                listOfNotNull(member.relation.label, member.birthDate?.let { DateText.day(it) }).joinToString(" · "),
                style = DS.Typography.caption, color = DS.Palette.textSecondary,
            )
        }
        if (onRemove != null) {
            val description = t("Retirer %@", member.firstName)
            Box(
                Modifier
                    .size(44.dp)
                    .clip(RoundedCornerShape(DS.Radius.s))
                    .clickable(role = Role.Button, onClick = onRemove)
                    .semantics { contentDescription = description }
                    .testTag("subscription.member.${member.ref}.remove"),
                contentAlignment = Alignment.Center,
            ) {
                Icon(sym("minus.circle"), null, tint = DS.Palette.danger, modifier = Modifier.size(22.dp))
            }
        }
    }
}

// MARK: - Estimate

@Composable
private fun EstimateStep(model: SubscriptionViewModel) {
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(t("Votre estimation"), style = DS.Typography.title, color = DS.Palette.textPrimary)
        val estimate = model.estimate
        when {
            estimate != null -> EstimateDetails(estimate)
            model.isWorking -> SkeletonCard(lines = 4)
            else -> Text(t("Estimation indisponible pour le moment."), style = DS.Typography.callout, color = DS.Palette.textSecondary)
        }
        MissingList(model.application?.missing.orEmpty())
    }
}

private const val DISCLAIMER = "Estimation sous réserve de validation par l'assureur."

/**
 * Per-beneficiary premium, surcharges (%), exclusions and messages, fees, total and waiting periods — as computed
 * by the server. Never final before staff approval (iOS `EstimateDetails`).
 */
@Composable
internal fun EstimateDetails(estimate: Estimate) {
    val disclaimer = t(DISCLAIMER)
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        if (!estimate.isFinal) MessageBanner(Message(Message.Level.info, disclaimer), Modifier.testTag("subscription.estimate.disclaimer"))
        if (estimate.provisionalPricing) StatusBadge(t("Tarif provisoire"), StatusTone.warning)
        estimate.messages.filter { it.text != disclaimer && it.text != DISCLAIMER }.forEach { MessageBanner(it) }
        estimate.members.forEach { EstimateMemberCard(it) }
        Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
            estimate.fees.forEach { InfoRow(it.label, Money.format(it.amount)) }
            if (estimate.fees.isNotEmpty()) Hairline()
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(
                    if (estimate.isFinal) t("Prime définitive") else t("Prime estimée"),
                    style = DS.Typography.headline, color = DS.Palette.textPrimary, modifier = Modifier.weight(1f),
                )
                Column(horizontalAlignment = Alignment.End) {
                    Text(
                        Money.format(estimate.totalPremium), style = DS.Typography.title3.copy(fontWeight = FontWeight.Bold),
                        color = DS.Palette.textPrimary, modifier = Modifier.testTag("subscription.estimate.total"),
                    )
                    if (estimate.periodLabel.isNotEmpty()) {
                        Text(estimate.periodLabel, style = DS.Typography.caption, color = DS.Palette.textSecondary)
                    }
                }
            }
        }
        if (estimate.waitingPeriods.isNotEmpty()) {
            Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.xs)) {
                Text(t("Délais d'attente"), style = DS.Typography.headline, color = DS.Palette.textPrimary)
                estimate.waitingPeriods.forEach { Text(t("• %@", it), style = DS.Typography.callout, color = DS.Palette.textPrimary) }
            }
        }
    }
}

@Composable
private fun EstimateMemberCard(member: Estimate.Member) {
    Column(Modifier.card().testTag("subscription.estimate.member.${member.ref}"), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
            Column(Modifier.weight(1f)) {
                Text(member.fullName, style = DS.Typography.subheadline.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary)
                Text(
                    listOfNotNull(member.relationLabel.ifEmpty { null }, member.age?.let { t("%lld ans", it) }).joinToString(" · "),
                    style = DS.Typography.caption, color = DS.Palette.textSecondary,
                )
            }
            if (!member.eligible) StatusBadge(t("Non éligible"), StatusTone.danger)
        }
        // No matching price row ("Tarif manquant", explained by the member's message): "—" rather than "0 FCFA".
        InfoRow(t("Prime de base"), member.basePremium?.takeIf { member.hasPrice }?.let { Money.format(it) } ?: "—")
        member.surcharges.forEach { InfoRow(it.label, t("+ %@", Percent.format(it.rate))) }
        if (member.surchargeRate > 0) {
            InfoRow(
                t("Surprime (%@)", Percent.format(member.surchargeRate)),
                if (member.hasPrice) t("+ %@", Money.format(member.surchargeAmount)) else "—",
            )
        }
        if (member.exclusions.isNotEmpty()) InfoRow(t("Exclusions"), member.exclusions.joinToString(", "))
        member.messages.forEach { MessageBanner(it) }
        Hairline()
        InfoRow(t("Prime"), member.premium?.takeIf { member.hasPrice }?.let { Money.format(it) } ?: "—", emphasized = true)
    }
}

/** What the server still needs before the application can be sent. */
@Composable
private fun MissingList(items: List<String>) {
    if (items.isEmpty()) return
    MessageBanner(
        Message(Message.Level.warning, (listOf(t("Éléments manquants")) + items.map { t("• %@", it) }).joinToString("\n")),
        Modifier.testTag("subscription.missing"),
    )
}

// MARK: - Declaration

@Composable
private fun DeclarationStep(model: SubscriptionViewModel) {
    val questionnaire = model.questionnaire ?: return
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(t("Déclaration"), style = DS.Typography.title, color = DS.Palette.textPrimary)
        Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
            InfoRow(t("Formule"), model.product?.name ?: "—")
            InfoRow(t("Bénéficiaires"), "${model.members.size}")
            model.estimate?.let { InfoRow(t("Prime estimée"), Money.format(it.totalPremium), emphasized = true) }
        }
        Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
            Text(
                questionnaire.declaration.text, style = DS.Typography.callout, color = DS.Palette.textPrimary,
                modifier = Modifier.testTag("subscription.declaration.text"),
            )
            Text(t("Version %@", questionnaire.declaration.version), style = DS.Typography.caption, color = DS.Palette.textSecondary)
        }
        ToggleRow(
            t("Je certifie l'exactitude de mes déclarations et j'accepte cette déclaration"), model.acceptedDeclaration,
            { model.acceptedDeclaration = it }, tag = "subscription.acceptDeclaration",
        )
        MissingList(model.application?.missing.orEmpty())
        Text(
            t("Après l'envoi, l'assureur étudie votre demande. Vous serez informé(e) de sa décision par e-mail et dans l'application."),
            style = DS.Typography.footnote, color = DS.Palette.textSecondary,
        )
    }
}

// MARK: - Status screens

@Composable
private fun SubmittedStep(model: SubscriptionViewModel, onDismiss: () -> Unit) {
    val scope = rememberCoroutineScope()
    var confirmCancel by remember { mutableStateOf(false) }
    val application = model.application ?: return
    Column(
        Modifier.fillMaxWidth().padding(top = DS.Spacing.l),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(DS.Spacing.l),
    ) {
        Icon(
            sym(if (model.justSubmitted) "paperplane" else "hourglass"), null, tint = DS.Palette.accent,
            modifier = Modifier.size(72.dp).semantics { hideFromAccessibility() },
        )
        if (model.paymentHeld) {
            // Paid before the decision: the server's message ("Paiement de X reçu et mis en attente…") when it sends one.
            MessageBanner(
                application.message ?: Message(
                    Message.Level.success,
                    t("Paiement reçu et mis en attente. Votre dossier est en cours d'étude : votre contrat sera activé dès la validation par l'assureur."),
                ),
                Modifier.testTag("subscription.paymentHeld"),
            )
        }
        Text(
            when {
                model.paymentHeld -> t("Paiement reçu")
                model.justSubmitted -> t("Demande envoyée")
                else -> t("En cours d'étude")
            },
            style = DS.Typography.title, modifier = Modifier.testTag("subscription.submitted.title"),
            color = DS.Palette.textPrimary, textAlign = TextAlign.Center,
        )
        Card {
            Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                application.number?.let { InfoRow(t("N° de demande"), it, Modifier.testTag("subscription.applicationNumber"), emphasized = true) }
                Row(verticalAlignment = Alignment.CenterVertically) {
                    Text(t("Statut"), style = DS.Typography.callout, color = DS.Palette.textSecondary, modifier = Modifier.weight(1f))
                    StatusBadge(application.status)
                }
                application.submittedAt?.let { InfoRow(t("Envoyée le"), DateText.day(it)) }
            }
        }
        Text(
            t("L'assureur étudie votre dossier. Vous recevrez sa décision par e-mail et dans l'application, avec le montant définitif de votre prime."),
            style = DS.Typography.callout, color = DS.Palette.textSecondary, textAlign = TextAlign.Center,
        )
        ApplicationPaymentInfo(application, { model.payNow() }, "subscription")
        if (application.canPayBeforeDecision) {
            SecondaryButton(t("Retour à l'accueil"), onDismiss, tag = "subscription.done")
        } else {
            PrimaryButton(t("Retour à l'accueil"), onDismiss, tag = "subscription.done")
        }
        if (application.status.code == Application.Status.submitted) {
            TextLink(
                t("Annuler ma demande"), { confirmCancel = true }, enabled = !model.isWorking, color = DS.Palette.destructive,
                tag = "subscription.cancelApplication",
            )
        }
    }
    if (confirmCancel) {
        DSAlert(
            title = t("Annuler votre demande ?"),
            message = t("Votre demande ne sera pas étudiée. Vous pourrez en faire une nouvelle."),
            confirmTitle = t("Annuler la demande"),
            onConfirm = { confirmCancel = false; scope.launch { model.cancelApplication() } },
            onDismiss = { confirmCancel = false },
            destructive = true,
            dismissTitle = t("Garder ma demande"),
        )
    }
}

// MARK: - Payment (approved application)

@Composable
private fun PaymentStep(model: SubscriptionViewModel) {
    val application = model.application
    // Before the decision (`payBeforeReview`) the payment is held: the application is still under review.
    val beforeDecision = application?.canPayBeforeDecision == true
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(
            if (beforeDecision) t("Payer ma cotisation") else t("Demande acceptée"), style = DS.Typography.title, color = DS.Palette.textPrimary,
            modifier = Modifier.testTag("subscription.payment.title"),
        )
        if (beforeDecision) {
            Text(
                t("Votre dossier est en cours d'étude. Vous pouvez payer dès maintenant : le paiement est mis en attente jusqu'à la décision de l'assureur, et remboursé si votre demande n'est pas acceptée."),
                style = DS.Typography.callout, color = DS.Palette.textSecondary, modifier = Modifier.testTag("subscription.payment.beforeDecision"),
            )
        }
        application?.message?.let { MessageBanner(it) }
        application?.policy?.let { policy ->
            Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                InfoRow(t("N° de contrat"), policy.number, emphasized = true)
                application.number?.let { InfoRow(t("N° de demande"), it) }
                policy.paymentLinkSentTo?.let {
                    Text(t("Un lien de paiement a aussi été envoyé à %@.", it), style = DS.Typography.caption, color = DS.Palette.textSecondary)
                }
            }
        }
        model.estimate?.let { EstimateDetails(it) }
        val payment = model.payment
        if (payment != null) {
            PaymentStepView(payment) { model.onPaymentSucceeded() }
            if (beforeDecision && !payment.succeeded) {
                SecondaryButton(t("Payer plus tard"), { model.payLater() }, tag = "subscription.payLater")
            }
        } else {
            MessageBanner(Message(Message.Level.info, t("Le paiement sera disponible dès l'acceptation de votre demande.")))
        }
    }
}

// MARK: - Paid (contract active)

@Composable
private fun PaidStep(model: SubscriptionViewModel) {
    val env = LocalEnv.current
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val invoice = remember { InvoiceDownloader(env) }
    val policy = model.application?.policy
    Column(
        Modifier.fillMaxWidth().padding(top = DS.Spacing.l),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(DS.Spacing.l),
    ) {
        Icon(sym("checkmark.seal.fill"), null, tint = DS.Palette.success, modifier = Modifier.size(80.dp).semantics { hideFromAccessibility() })
        Text(
            t("Bienvenue chez %@ !", Tenant.current.displayName), style = DS.Typography.title, color = DS.Palette.textPrimary,
            textAlign = TextAlign.Center,
        )
        Card {
            Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                model.user?.memberNumber?.let { InfoRow(t("N° d'adhérent"), it, Modifier.testTag("subscription.memberNumber"), emphasized = true) }
                policy?.let { InfoRow(t("N° de contrat"), it.number, Modifier.testTag("subscription.policyNumber")) }
            }
        }
        Text(
            t("Votre contrat est actif. La carte tiers-payant de chaque bénéficiaire est disponible ; la facture et les conditions particulières vous ont été envoyées par e-mail."),
            style = DS.Typography.callout, color = DS.Palette.textSecondary, textAlign = TextAlign.Center,
        )
        invoice.error?.let { MessageBanner(Message(Message.Level.error, it.userMessage)) }
        PrimaryButton(t("Voir ma carte"), {
            env.router.presentedSheet = null
            env.router.selectedTab = AppTab.card
        }, tag = "subscription.showCard")
        SecondaryButton(
            if (invoice.isDownloading) t("Téléchargement…") else t("Télécharger la facture"),
            { policy?.let { scope.launch { invoice.open(context, it.id, it.number) } } },
            enabled = !invoice.isDownloading && policy != null, symbol = "arrow.down.doc", tag = "subscription.invoice",
        )
        TextLink(t("Aller à l'accueil"), { env.router.presentedSheet = null }, tag = "subscription.home")
    }
}

// MARK: - Closed (rejected, cancelled)

@Composable
private fun ClosedStep(model: SubscriptionViewModel, onDismiss: () -> Unit) {
    val application = model.application
    Column(
        Modifier.fillMaxWidth().padding(top = DS.Spacing.l),
        horizontalAlignment = Alignment.CenterHorizontally,
        verticalArrangement = Arrangement.spacedBy(DS.Spacing.l),
    ) {
        Icon(
            sym("doc.text.magnifyingglass"), null, tint = DS.Palette.textSecondary,
            modifier = Modifier.size(64.dp).semantics { hideFromAccessibility() },
        )
        if (application != null) {
            application.number?.let { Text(t("Demande %@", it), style = DS.Typography.headline, color = DS.Palette.textPrimary) }
            StatusBadge(application.status, Modifier.testTag("subscription.closed.status"))
            application.message?.let {
                MessageBanner(if (application.status.code == Application.Status.rejected) it.copy(level = Message.Level.error) else it)
            }
            ApplicationPaymentInfo(application, {}, "subscription")
            if (application.status.code == Application.Status.cancelled) {
                PrimaryButton(t("Nouvelle demande"), { model.startNewApplication() }, tag = "subscription.restart")
            }
        }
        SecondaryButton(t("Retour à l'accueil"), onDismiss, tag = "subscription.done")
    }
}
