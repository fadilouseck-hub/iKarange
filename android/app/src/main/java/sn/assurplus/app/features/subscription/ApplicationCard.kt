package sn.assurplus.app.features.subscription

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.size
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.launch
import sn.assurplus.app.app.AppEnvironment
import sn.assurplus.app.app.AppTab
import sn.assurplus.app.app.LocalEnv
import sn.assurplus.app.app.Sheet
import sn.assurplus.app.core.format.DateText
import sn.assurplus.app.core.format.Money
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.Application
import sn.assurplus.app.core.model.Message
import sn.assurplus.app.core.model.Permission
import sn.assurplus.app.core.network.APIError
import sn.assurplus.app.designsystem.DS
import sn.assurplus.app.designsystem.DSAlert
import sn.assurplus.app.designsystem.InfoRow
import sn.assurplus.app.designsystem.MessageBanner
import sn.assurplus.app.designsystem.PrimaryButton
import sn.assurplus.app.designsystem.SecondaryButton
import sn.assurplus.app.designsystem.StatusBadge
import sn.assurplus.app.designsystem.TextLink
import sn.assurplus.app.designsystem.card
import sn.assurplus.app.designsystem.sym

/** The applicant's online-subscription application shown on Home (`GET subscription/application`). */
class ApplicationStatusModel(private val env: AppEnvironment) {
    var application by mutableStateOf<Application?>(null)
        private set
    var loaded by mutableStateOf(false)
        private set
    var isCancelling by mutableStateOf(false)
        private set
    var error by mutableStateOf<APIError?>(null)
    val invoice = InvoiceDownloader(env)

    /** The server answered that this account has no online application (company-plan member): not asked again. */
    private var unavailable = false

    /**
     * Applicants (`subscription.create`) follow their application. Once the contract is active the server swaps
     * the permissions for the member set (no `subscription.create`, DESIGN §5.7), but the application is still
     * read for the activated card (member number, card, invoice) — including when the contract was paid from the
     * e-mail link or recorded by staff.
     */
    private val followsApplication: Boolean
        get() = env.session.can(Permission.subscriptionCreate) || env.session.user?.hasActivePolicy == true

    suspend fun load() {
        if (!followsApplication || unavailable) {
            application = null
            loaded = true
            return
        }
        try {
            application = env.api.currentApplication()
        } catch (e: CancellationException) {
            throw e
        } catch (e: APIError.Server) {
            // 501 `not_available` (company-plan member, no online subscription), 403 / 404: nothing to show.
            if (!env.session.can(Permission.subscriptionCreate) && e.status in setOf(403, 404, 501)) {
                application = null
                unavailable = true
            }
        } catch (_: Throwable) {
            // Not available (older server, offline): Home falls back to the subscribe card.
        } finally {
            loaded = true
        }
    }

    suspend fun cancel() {
        isCancelling = true
        try {
            env.api.cancelApplication()
            application = null
            error = null
        } catch (e: CancellationException) {
            throw e
        } catch (e: Throwable) {
            error = APIError.wrap(e)
        } finally {
            isCancelling = false
        }
    }
}

/**
 * Payment lines of an application (insurer setting `payBeforeReview`): pay now before the decision, payment held,
 * balance to pay after approval, refund owed or made. [onPay] opens the payment step.
 */
@Composable
fun ApplicationPaymentInfo(application: Application, onPay: () -> Unit, tagPrefix: String) {
    val payment = application.payment ?: return
    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
        payment.held?.let { held ->
            MessageBanner(
                Message(Message.Level.info, t("Paiement reçu (%@), en attente de validation", Money.format(held.amount))),
                Modifier.testTag("$tagPrefix.held"),
            )
        }
        if (payment.topUpDue > 0) {
            Text(
                t("Complément à payer : %@", Money.format(payment.topUpDue)),
                style = DS.Typography.callout.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary,
                modifier = Modifier.testTag("$tagPrefix.topUp"),
            )
            if (payment.canPayNow) PrimaryButton(t("Payer le complément"), onPay, symbol = "creditcard", tag = "$tagPrefix.payTopUp")
        }
        if (application.canPayBeforeDecision) {
            PrimaryButton(
                t("Payer maintenant (%@)", Money.format(payment.amountDue)), onPay, symbol = "creditcard", tag = "$tagPrefix.payNow",
            )
        }
        payment.refund?.let { refund ->
            val amount = Money.format(refund.amount)
            val text = if (refund.isRefunded) {
                refund.refundedAt?.let { t("Remboursé le %@ : %@", DateText.day(it), amount) } ?: t("Remboursé : %@", amount)
            } else {
                // The server's status label (e.g. how the refund is made) when it says more than "Remboursement à venir".
                val upcoming = t("Remboursement à venir : %@", amount)
                refund.status.label.takeIf { it.isNotBlank() && !upcoming.startsWith(it) }?.let { "$upcoming\n$it" } ?: upcoming
            }
            MessageBanner(
                Message(if (refund.isRefunded) Message.Level.success else Message.Level.info, text),
                Modifier.testTag("$tagPrefix.refund"),
            )
        }
    }
}

/** Status card: draft, submitted, information requested (staff message), approved ("Payer ma prime"), rejected. */
@Composable
fun ApplicationStatusCard(model: ApplicationStatusModel, application: Application) {
    val env = LocalEnv.current
    val scope = rememberCoroutineScope()
    var confirmCancel by remember { mutableStateOf(false) }
    val code = application.status.code
    val (symbol, title) = when (code) {
        Application.Status.draft -> "square.and.pencil" to t("Demande en cours")
        Application.Status.submitted -> "doc.badge.clock" to t("En cours d'étude")
        Application.Status.infoRequested -> "exclamationmark.triangle" to t("Informations demandées")
        Application.Status.approved -> "checkmark.seal" to t("Demande acceptée")
        Application.Status.rejected -> "xmark.octagon" to t("Demande refusée")
        Application.Status.cancelled -> "doc.text" to t("Demande annulée")
        else -> "doc.text" to application.status.label
    }
    val openFlow = { env.router.presentedSheet = Sheet.subscription }
    val payNow = {
        env.router.subscriptionPayNow = true
        env.router.presentedSheet = Sheet.subscription
    }

    Column(Modifier.card().testTag("home.application"), verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) {
        Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
            Icon(sym(symbol), null, tint = DS.Palette.accent, modifier = Modifier.size(28.dp))
            Column(Modifier.weight(1f)) {
                Text(title, style = DS.Typography.title3.copy(fontWeight = FontWeight.Bold), color = DS.Palette.textPrimary)
                application.number?.let { Text(t("Demande %@", it), style = DS.Typography.caption, color = DS.Palette.textSecondary) }
            }
        }
        // Below the title: server labels can be long ("Acceptée — en attente de paiement").
        StatusBadge(application.status, Modifier.testTag("home.application.status"))
        application.productName?.let { InfoRow(t("Formule"), it) }
        when (code) {
            Application.Status.draft -> {
                Text(t("Votre demande est enregistrée. Reprenez-la là où vous l'avez laissée."), style = DS.Typography.callout, color = DS.Palette.textSecondary)
                PrimaryButton(t("Continuer ma demande"), openFlow, tag = "home.application.continue")
            }
            Application.Status.submitted -> {
                application.submittedAt?.let { InfoRow(t("Envoyée le"), DateText.day(it)) }
                Text(
                    t("L'assureur étudie votre dossier. Vous serez informé de sa décision par e-mail et dans l'application."),
                    style = DS.Typography.callout, color = DS.Palette.textSecondary,
                )
                ApplicationPaymentInfo(application, payNow, "home.application")
            }
            Application.Status.infoRequested -> {
                application.message?.let { MessageBanner(it.copy(level = Message.Level.warning)) }
                PrimaryButton(t("Compléter mon dossier"), openFlow, tag = "home.application.complete")
                ApplicationPaymentInfo(application, payNow, "home.application")
            }
            Application.Status.approved -> {
                application.message?.let { MessageBanner(it) }
                application.policy?.let { InfoRow(t("N° de contrat"), it.number) }
                (application.policy?.amountDue ?: application.estimate?.totalPremium)?.let { amount ->
                    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.xxs)) {
                        Text(t("Prime définitive"), style = DS.Typography.caption, color = DS.Palette.textSecondary)
                        Text(
                            Money.format(amount), style = DS.Typography.title2.copy(fontWeight = FontWeight.Bold), color = DS.Palette.textPrimary,
                            modifier = Modifier.testTag("home.application.amount"),
                        )
                        application.estimate?.periodLabel?.takeIf { it.isNotEmpty() }?.let {
                            Text(it, style = DS.Typography.caption, color = DS.Palette.textSecondary)
                        }
                    }
                }
                application.policy?.paymentLinkSentTo?.let {
                    Text(t("Un lien de paiement a aussi été envoyé à %@.", it), style = DS.Typography.footnote, color = DS.Palette.textSecondary)
                }
                if ((application.payment?.topUpDue ?: 0) > 0) {
                    ApplicationPaymentInfo(application, payNow, "home.application")
                } else {
                    PrimaryButton(t("Payer ma prime"), openFlow, symbol = "creditcard", tag = "home.application.pay")
                }
            }
            Application.Status.rejected -> {
                application.message?.let { MessageBanner(it.copy(level = Message.Level.error), Modifier.testTag("home.application.reason")) }
                ApplicationPaymentInfo(application, payNow, "home.application")
            }
            Application.Status.cancelled -> {
                ApplicationPaymentInfo(application, payNow, "home.application")
                PrimaryButton(t("Nouvelle demande"), openFlow, tag = "home.application.new")
            }
            else -> application.message?.let { MessageBanner(it) }
        }
        model.error?.let { MessageBanner(Message(Message.Level.error, it.userMessage)) }
        if (code in setOf(Application.Status.draft, Application.Status.submitted, Application.Status.infoRequested)) {
            TextLink(
                t("Annuler ma demande"), { confirmCancel = true }, enabled = !model.isCancelling,
                style = DS.Typography.footnote.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.destructive,
                tag = "home.application.cancel",
            )
        }
    }
    if (confirmCancel) {
        DSAlert(
            title = t("Annuler votre demande ?"),
            message = t("Votre demande ne sera pas étudiée. Vous pourrez en faire une nouvelle."),
            confirmTitle = t("Annuler la demande"),
            onConfirm = { confirmCancel = false; scope.launch { model.cancel() } },
            onDismiss = { confirmCancel = false },
            destructive = true,
            dismissTitle = t("Garder ma demande"),
        )
    }
}

/** After payment: member number, contract number, card and invoice. */
@Composable
fun ActivatedApplicationCard(model: ApplicationStatusModel, application: Application, memberNumber: String?) {
    val env = LocalEnv.current
    val context = LocalContext.current
    val scope = rememberCoroutineScope()
    val policy = application.policy ?: return
    Column(Modifier.card().testTag("home.application.active"), verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) {
        Text(t("Votre adhésion"), style = DS.Typography.headline, color = DS.Palette.textPrimary)
        memberNumber?.let { InfoRow(t("N° d'adhérent"), it, emphasized = true) }
        InfoRow(t("N° de contrat"), policy.number)
        // Accepted premium lower than the payment held before the decision: the difference is refunded.
        ApplicationPaymentInfo(application, {}, "home.application")
        model.invoice.error?.let { MessageBanner(Message(Message.Level.error, it.userMessage)) }
        if (env.session.can(Permission.cardView)) {
            PrimaryButton(t("Voir ma carte"), { env.router.selectedTab = AppTab.card }, symbol = "qrcode", tag = "home.application.card")
        }
        SecondaryButton(
            if (model.invoice.isDownloading) t("Téléchargement…") else t("Télécharger la facture"),
            { scope.launch { model.invoice.open(context, policy.id, policy.number) } },
            enabled = !model.invoice.isDownloading, symbol = "arrow.down.doc", tag = "home.application.invoice",
        )
    }
}
