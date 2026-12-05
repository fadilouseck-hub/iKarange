package sn.assurplus.app.features.subscription

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.CircularProgressIndicator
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
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.RequiredDocument
import sn.assurplus.app.designsystem.DS
import sn.assurplus.app.designsystem.DocumentPicker
import sn.assurplus.app.designsystem.Hairline
import sn.assurplus.app.designsystem.TextLink
import sn.assurplus.app.designsystem.card
import sn.assurplus.app.designsystem.sym
import sn.assurplus.app.mock.MockDocuments

/** Documents per beneficiary (photo, identity or birth certificate, optional vaccination booklet), uploaded with the resumable uploader. */
@Composable
internal fun DocumentsStep(model: SubscriptionViewModel) {
    // The picker stays composed after its sheet closes: the photo/file/scanner launchers must still be registered when the result comes back.
    var target by remember { mutableStateOf<RequiredDocument?>(null) }
    var showPicker by remember { mutableStateOf(false) }
    Column(Modifier.testTag("documents.list"), verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(t("Pièces à fournir"), style = DS.Typography.title, color = DS.Palette.textPrimary)
        // What is asked, and whether it is required, comes from the server (staff settings).
        model.questionnaire?.documents?.forEach { rule ->
            val audience = when (rule.appliesTo) {
                "adult" -> t("Adultes")
                "minor" -> t("Mineurs")
                else -> t("Tous les bénéficiaires")
            }
            Text(
                "• ${rule.label} · ${if (rule.required) t("Obligatoire") else t("Facultatif")} (${audience.lowercase()})",
                style = DS.Typography.callout, color = DS.Palette.textSecondary,
            )
        }
        model.members.forEach { member ->
            Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                Text(member.fullName, style = DS.Typography.headline, color = DS.Palette.textPrimary)
                Text(member.relation.label, style = DS.Typography.caption, color = DS.Palette.textSecondary)
                model.requiredDocuments(member).forEach { required ->
                    Hairline()
                    DocumentRow(model, required) { target = required; showPicker = true }
                }
            }
        }
        val missing = model.missingDocuments.size
        if (missing > 0) {
            Text(
                t("Encore %lld document(s) obligatoire(s).", missing),
                style = DS.Typography.footnote.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.warning,
                modifier = Modifier.testTag("subscription.documents.missing"),
            )
        }
    }
    target?.let { required ->
        DocumentPicker(
            visible = showPicker,
            onDismiss = { showPicker = false },
            title = required.label,
            baseName = "${required.kind}-${required.memberRef}",
            sampleTitle = t("Utiliser un document d'exemple"),
            sample = { MockDocuments.sampleDocument(required.label) },
        ) { picked -> model.startUpload(required.memberRef, required.kind, picked.file) }
    }
}

@Composable
private fun DocumentRow(model: SubscriptionViewModel, required: RequiredDocument, onAdd: () -> Unit) {
    val scope = rememberCoroutineScope()
    val key = "${required.memberRef}/${required.kind}"
    val tag = "subscription.document.${required.memberRef}.${required.kind}"
    val progress = model.uploads[key]
    val document = model.document(required.memberRef, required.kind)
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
        Icon(
            sym(if (required.provided) "checkmark.circle.fill" else "doc"), null,
            tint = if (required.provided) DS.Palette.success else DS.Palette.textSecondary, modifier = Modifier.size(24.dp),
        )
        Column(Modifier.weight(1f)) {
            Text(
                required.label.substringBefore(" — "),
                style = DS.Typography.subheadline.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary,
            )
            when {
                progress != null -> Text(t("Envoi… %lld %%", (progress * 100).toInt()), style = DS.Typography.caption, color = DS.Palette.textSecondary)
                required.provided -> Text(
                    document?.fileName ?: t("Document reçu"), style = DS.Typography.caption, color = DS.Palette.success,
                    modifier = Modifier.testTag("$tag.status"),
                )
                else -> Text(
                    if (required.required) t("Obligatoire") else t("Facultatif"), style = DS.Typography.caption, color = DS.Palette.textSecondary,
                )
            }
        }
        when {
            progress != null -> CircularProgressIndicator(color = DS.Palette.textSecondary, strokeWidth = 2.dp, modifier = Modifier.size(20.dp))
            required.provided -> {
                TextLink(t("Remplacer"), onAdd, tag = tag)
                if (document != null && !required.required) {
                    val description = t("Supprimer %@", required.label)
                    Box(
                        Modifier
                            .size(44.dp)
                            .clip(RoundedCornerShape(DS.Radius.s))
                            .clickable(role = Role.Button) { scope.launch { model.deleteDocument(document.id) } }
                            .semantics { contentDescription = description },
                        contentAlignment = Alignment.Center,
                    ) {
                        Icon(sym("trash"), null, tint = DS.Palette.danger, modifier = Modifier.size(20.dp))
                    }
                }
            }
            else -> TextLink(t("Ajouter"), onAdd, symbol = "plus", tag = tag)
        }
    }
}
