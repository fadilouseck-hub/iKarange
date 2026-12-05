package sn.assurplus.app.features.care

import androidx.compose.foundation.layout.*
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material3.Icon
import androidx.compose.material3.IconButton
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalClipboardManager
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import sn.assurplus.app.app.Documents
import sn.assurplus.app.app.LocalEnv
import sn.assurplus.app.core.format.DateText
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.Prescription
import sn.assurplus.app.core.model.PrescriptionsResponse
import sn.assurplus.app.core.model.Teleconsultation
import sn.assurplus.app.core.model.TeleconsultationsResponse
import sn.assurplus.app.core.persist.CacheKey
import sn.assurplus.app.core.persist.RemoteResource
import sn.assurplus.app.designsystem.*

// MARK: - Prescriptions (iOS `PrescriptionsView`)

@Composable
fun PrescriptionsScreen(onBack: () -> Unit) {
    val env = LocalEnv.current
    val scope = rememberCoroutineScope()
    val resource = remember { RemoteResource(env.cache, CacheKey.prescriptions, PrescriptionsResponse.serializer()) { env.api.prescriptions() } }
    LaunchedEffect(Unit) { resource.load() }

    Screen(t("Mes ordonnances"), onBack = onBack, onRefresh = { resource.refresh() }) {
        LoadableContent(
            resource,
            retry = { scope.launch { resource.load() } },
            placeholder = { Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) { SkeletonCard(lines = 3); SkeletonCard(lines = 3) } },
        ) { response ->
            if (response.prescriptions.isEmpty()) {
                EmptyStateView(
                    title = t("Aucune ordonnance"),
                    message = t("Les ordonnances faites par les prestataires du réseau apparaîtront ici, avec le numéro à présenter à la pharmacie."),
                    symbol = "pills",
                )
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) {
                    response.prescriptions.forEach { PrescriptionCard(it) }
                }
            }
        }
    }
}

/** Number to show at the pharmacy, prescriber, medicines with dosage and what is left to collect. No prices. */
@Composable
private fun PrescriptionCard(prescription: Prescription) {
    @Suppress("DEPRECATION") val clipboard = LocalClipboardManager.current
    Card {
        Row(verticalAlignment = Alignment.Top) {
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(DS.Spacing.xxs)) {
                Text(t("N° à présenter à la pharmacie"), style = DS.Typography.caption, color = DS.Palette.textSecondary)
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                    SelectionContainer {
                        Text(
                            prescription.number, style = DS.Typography.title3.copy(fontFamily = FontFamily.Monospace, fontWeight = FontWeight.Bold),
                            color = DS.Palette.textPrimary, modifier = Modifier.testTag("prescription.number.${prescription.id}"),
                        )
                    }
                    // Copy for the pharmacy (message, e-prescription field). Android 13+ shows its own "copied" confirmation.
                    IconButton(
                        onClick = { clipboard.setText(AnnotatedString(prescription.number)) },
                        modifier = Modifier.size(36.dp).testTag("prescription.copy.${prescription.id}"),
                    ) {
                        Icon(sym("doc.on.doc"), t("Copier le numéro"), tint = DS.Palette.accent, modifier = Modifier.size(20.dp))
                    }
                }
            }
            StatusBadge(prescription.status)
        }
        Spacer(Modifier.height(DS.Spacing.m))
        prescription.provider?.let { Text(it, style = DS.Typography.subheadline.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary) }
        prescription.prescriber?.let { Text(it, style = DS.Typography.callout, color = DS.Palette.textSecondary) }
        prescription.prescribedOn?.let { Text(t("Prescrite le %@", DateText.day(it)), style = DS.Typography.caption, color = DS.Palette.textSecondary) }
        prescription.expiresOn?.let { Text(t("Valable jusqu'au %@", DateText.day(it)), style = DS.Typography.caption, color = DS.Palette.textSecondary) }
        Spacer(Modifier.height(DS.Spacing.m))
        Hairline()
        prescription.lines.forEach { line ->
            Spacer(Modifier.height(DS.Spacing.m))
            Row(verticalAlignment = Alignment.Top) {
                Text(line.label, style = DS.Typography.callout.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary, modifier = Modifier.weight(1f))
                Text("× ${line.prescribed}", style = DS.Typography.callout, color = DS.Palette.textPrimary)
            }
            line.dosage?.let { Text(it, style = DS.Typography.callout, color = DS.Palette.textSecondary) }
            if (line.dispensed > 0) {
                Text(
                    if (line.remaining > 0) t("Délivré : %lld · reste %lld", line.dispensed, line.remaining) else t("Entièrement délivré"),
                    style = DS.Typography.caption, color = if (line.remaining > 0) DS.Palette.warning else DS.Palette.success,
                )
            }
        }
        prescription.notes?.let {
            Spacer(Modifier.height(DS.Spacing.m))
            Text(it, style = DS.Typography.caption, color = DS.Palette.textSecondary)
        }
        prescription.dispensings.forEach { d ->
            Spacer(Modifier.height(DS.Spacing.s))
            Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                Icon(sym("cross.case"), null, tint = DS.Palette.accent, modifier = Modifier.size(18.dp))
                val pharmacy = d.pharmacy ?: t("Pharmacie")
                Text(d.date?.let { t("Délivrée par %@ le %@", pharmacy, DateText.day(it)) } ?: pharmacy, style = DS.Typography.caption, color = DS.Palette.textPrimary)
            }
        }
    }
}

// MARK: - Teleconsultations (iOS `TeleconsultationsView`)

@Composable
fun TeleconsultationsScreen(onBack: () -> Unit) {
    val env = LocalEnv.current
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val resource = remember { RemoteResource(env.cache, CacheKey.teleconsultations, TeleconsultationsResponse.serializer()) { env.api.teleconsultations() } }
    LaunchedEffect(Unit) { resource.load() }

    Screen(t("Mes téléconsultations"), onBack = onBack, onRefresh = { resource.refresh() }) {
        LoadableContent(
            resource,
            retry = { scope.launch { resource.load() } },
            placeholder = { Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) { SkeletonCard(lines = 2); SkeletonCard(lines = 2) } },
        ) { response ->
            if (response.teleconsultations.isEmpty()) {
                EmptyStateView(
                    title = t("Aucune téléconsultation"),
                    message = t("Quand un prestataire du réseau vous propose une téléconsultation, elle apparaît ici. Vous pourrez la rejoindre à l'heure prévue."),
                    symbol = "video",
                )
            } else {
                Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.m)) {
                    response.teleconsultations.forEach { item -> TeleconsultationCard(item) { url -> Documents.openUrl(context, url) } }
                }
            }
        }
    }
}

@Composable
private fun TeleconsultationCard(item: Teleconsultation, onJoin: (String) -> Unit) {
    Card {
        Row(verticalAlignment = Alignment.Top) {
            Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(DS.Spacing.xxs)) {
                Text(DateText.dateTime(item.scheduledAt), style = DS.Typography.headline, color = DS.Palette.textPrimary)
                Text("${item.number} · ${item.durationMinutes} min", style = DS.Typography.caption, color = DS.Palette.textSecondary)
            }
            StatusBadge(item.status)
        }
        Spacer(Modifier.height(DS.Spacing.m))
        item.provider?.let { Text(it, style = DS.Typography.subheadline.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary) }
        item.doctor?.let { Text(it, style = DS.Typography.callout, color = DS.Palette.textSecondary) }
        item.reason?.let { Text(it, style = DS.Typography.callout, color = DS.Palette.textPrimary) }
        item.message?.let { Text(it, style = DS.Typography.caption, color = DS.Palette.textSecondary) }
        // The video call runs in the browser (the same page as the link the provider sends), camera and microphone included.
        item.joinURL?.let { url ->
            Spacer(Modifier.height(DS.Spacing.m))
            PrimaryButton(t("Rejoindre"), { onJoin(url) }, symbol = "video.fill", tag = "teleconsultation.join.${item.id}")
        }
    }
}
