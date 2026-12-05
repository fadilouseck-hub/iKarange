package sn.assurplus.app.features.subscription

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.toggleable
import androidx.compose.material3.Icon
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.QuestionKind
import sn.assurplus.app.core.model.SubscriptionAnswer
import sn.assurplus.app.core.model.SubscriptionQuestionnaire
import sn.assurplus.app.core.model.SubscriptionRules
import sn.assurplus.app.designsystem.DS
import sn.assurplus.app.designsystem.DocumentPicker
import sn.assurplus.app.designsystem.TextLink
import sn.assurplus.app.mock.MockDocuments
import sn.assurplus.app.designsystem.SegmentedPicker
import sn.assurplus.app.designsystem.SkeletonCard
import sn.assurplus.app.designsystem.card
import sn.assurplus.app.designsystem.sym
import kotlin.math.roundToLong

/**
 * Medical questionnaire, one page per beneficiary (questions filtered by sex and minimum age), then the general
 * questions asked once for the whole application.
 */
@Composable
internal fun QuestionnaireStep(model: SubscriptionViewModel) {
    val questionnaire = model.questionnaire ?: return SkeletonCard(lines = 4)
    val member = model.questionnaireMember
    val ref = member?.ref ?: SubscriptionViewModel.GENERAL
    Column(Modifier.testTag("questionnaire.page.$ref"), verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.xs)) {
            if (member != null) {
                Text(
                    t("Questionnaire de %@", member.fullName), style = DS.Typography.title2.copy(fontWeight = FontWeight.Bold),
                    color = DS.Palette.textPrimary, modifier = Modifier.testTag("subscription.questionnaire.title"),
                )
                Text(
                    listOfNotNull(member.relation.label, member.age?.let { t("%lld ans", it) }).joinToString(" · ") + " — " +
                        t("Bénéficiaire %lld sur %lld", model.questionnairePage + 1, model.members.size),
                    style = DS.Typography.footnote, color = DS.Palette.textSecondary,
                )
            } else {
                Text(
                    t("Questions générales"), style = DS.Typography.title2.copy(fontWeight = FontWeight.Bold),
                    color = DS.Palette.textPrimary, modifier = Modifier.testTag("subscription.questionnaire.title"),
                )
                Text(t("Une seule fois pour toute la demande."), style = DS.Typography.footnote, color = DS.Palette.textSecondary)
            }
            Text(
                t("Vos réponses sont confidentielles et transmises uniquement à l'assureur."),
                style = DS.Typography.callout, color = DS.Palette.textSecondary,
            )
        }
        if (member != null) {
            model.sections(member).forEach { section ->
                Text(section.title, style = DS.Typography.headline, color = DS.Palette.textPrimary)
                section.questions.forEach { question -> QuestionCard(model, ref, question) }
            }
        } else {
            questionnaire.general.forEach { question -> QuestionCard(model, ref, question) }
        }
        val missing = model.currentPageMissing.size
        if (missing > 0) {
            Text(
                t("Encore %lld réponse(s) à compléter sur cette page.", missing),
                style = DS.Typography.footnote.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.warning,
                modifier = Modifier.testTag("subscription.questionnaire.missing"),
            )
        }
    }
}

@Composable
private fun QuestionCard(model: SubscriptionViewModel, ref: String, question: SubscriptionQuestionnaire.Question) {
    // Answering a choice ends the typing in a field above (keyboard closed, the page no longer jumps back to that field).
    val focus = LocalFocusManager.current
    val choice = question.kind in listOf(QuestionKind.boolean, QuestionKind.pathologies, QuestionKind.choice)
    QuestionView(
        tag = "question.$ref.${question.id}",
        question = question,
        answer = model.answer(ref, question.id),
        onValue = { if (choice) focus.clearFocus(); model.setAnswer(ref, question, it) },
        onToggleItem = { focus.clearFocus(); model.toggleItem(ref, question, it) },
        onDetail = { model.setDetail(ref, question, it) },
        attachment = { QuestionAttachment(model, ref, question) },
    )
}

/** Kind `document`: same upload as the documents step (the file is attached to this beneficiary and shows there too). */
@Composable
private fun QuestionAttachment(model: SubscriptionViewModel, ref: String, question: SubscriptionQuestionnaire.Question) {
    val kind = question.documentKind ?: "other"
    val document = model.document(ref, kind)
    val progress = model.uploads["$ref/$kind"]
    var picking by remember { mutableStateOf(false) }
    Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.m)) {
        Icon(
            sym(if (document == null) "doc.badge.plus" else "checkmark.circle.fill"), null,
            tint = if (document == null) DS.Palette.textSecondary else DS.Palette.success, modifier = Modifier.size(24.dp),
        )
        // A required attachment (server setting) blocks "Continuer" until a file is joined.
        val requiredMissing = document == null && progress == null && question.required
        Text(
            when {
                progress != null -> t("Envoi en cours…")
                document != null -> document.fileName ?: t("Document reçu")
                requiredMissing -> t("Obligatoire")
                else -> t("Aucun fichier joint")
            },
            style = if (requiredMissing) DS.Typography.caption.copy(fontWeight = FontWeight.SemiBold) else DS.Typography.caption,
            color = when {
                document != null && progress == null -> DS.Palette.success
                requiredMissing -> DS.Palette.warning
                else -> DS.Palette.textSecondary
            },
            modifier = Modifier.weight(1f).testTag("question.$ref.${question.id}.status"),
        )
        val focus = LocalFocusManager.current
        TextLink(if (document == null) t("Joindre") else t("Remplacer"), { focus.clearFocus(); picking = true }, enabled = progress == null, tag = "question.$ref.${question.id}.attach")
    }
    // Always composed (only the sheet is shown or hidden) so the launchers still receive the chosen photo or file.
    DocumentPicker(
        visible = picking,
        onDismiss = { picking = false },
        title = question.label,
        baseName = "$kind-$ref",
        sampleTitle = t("Utiliser un document d'exemple"),
        sample = { MockDocuments.sampleDocument(question.label) },
    ) { picked -> model.startUpload(ref, kind, picked.file) }
}

@Composable
internal fun QuestionView(
    /** Test tag of the question (`question.<memberRef|general>.<questionId>`, as the iOS identifiers). */
    tag: String,
    question: SubscriptionQuestionnaire.Question,
    answer: SubscriptionAnswer?,
    onValue: (String) -> Unit,
    onToggleItem: (String) -> Unit,
    onDetail: (String) -> Unit,
    /** Kind `document`: the attach row (needs the flow's upload). */
    attachment: (@Composable () -> Unit)? = null,
) {
    val value = answer?.value.orEmpty()
    val problem = SubscriptionRules.problem(question, answer)
    Column(Modifier.card(), verticalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
        Text(
            question.label + if (question.required) "" else " " + t("(facultatif)"),
            style = DS.Typography.subheadline.copy(fontWeight = FontWeight.SemiBold), color = DS.Palette.textPrimary,
        )
        question.help?.let { Text(it, style = DS.Typography.caption, color = DS.Palette.textSecondary) }
        when (question.kind) {
            QuestionKind.boolean, QuestionKind.pathologies -> {
                SegmentedPicker(
                    listOf("true", "false"), value, { if (it == "true") t("Oui") else t("Non") }, onValue,
                    tag = tag,
                )
                if (value == "true" && question.kind == QuestionKind.pathologies) {
                    Text(t("Cochez la ou les affections concernées :"), style = DS.Typography.footnote, color = DS.Palette.textSecondary)
                    question.items.forEach { item ->
                        ItemRow(item, answer?.items.orEmpty().contains(item.id), "$tag.item.${item.id}") { onToggleItem(item.id) }
                    }
                    if (problem == SubscriptionRules.Problem.itemsMissing) {
                        Text(t("Cochez au moins une affection."), style = DS.Typography.caption, color = DS.Palette.danger)
                    }
                }
                if (value == "true" && question.detailLabel != null) {
                    Text(question.detailLabel, style = DS.Typography.footnote, color = DS.Palette.textSecondary)
                    RoundedBorderField(answer?.detail.orEmpty(), onDetail, singleLine = false, tag = "$tag.detail")
                }
            }
            QuestionKind.number -> {
                Row(verticalAlignment = Alignment.CenterVertically, horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s)) {
                    RoundedBorderField(
                        value, onValue, Modifier.weight(1f), keyboardType = KeyboardType.Decimal,
                        isError = problem == SubscriptionRules.Problem.invalid, tag = "$tag.field",
                    )
                    question.unit?.let { Text(it, style = DS.Typography.body, color = DS.Palette.textSecondary) }
                }
                if (problem == SubscriptionRules.Problem.invalid) {
                    val range = listOfNotNull(question.min, question.max).size == 2
                    Text(
                        if (range) t("Valeur attendue entre %@ et %@ %@", plain(question.min!!), plain(question.max!!), question.unit.orEmpty()).trim()
                        else t("Saisissez un nombre."),
                        style = DS.Typography.caption, color = DS.Palette.danger,
                    )
                }
            }
            QuestionKind.bloodPressure -> {
                RoundedBorderField(
                    value, onValue, placeholder = "12/8", isError = problem == SubscriptionRules.Problem.invalid,
                    tag = "$tag.field",
                )
                if (problem == SubscriptionRules.Problem.invalid) {
                    Text(t("Format attendu : 12/8 ou 120/80."), style = DS.Typography.caption, color = DS.Palette.danger)
                }
            }
            QuestionKind.choice -> {
                val options = listOf("") + question.options.map { it.code }
                MenuPicker(
                    options, value,
                    { code -> if (code.isEmpty()) t("Choisir…") else question.options.firstOrNull { it.code == code }?.label ?: code },
                    onValue, tag = "$tag.choice",
                )
            }
            QuestionKind.text -> RoundedBorderField(value, onValue, singleLine = false, tag = "$tag.field")
            QuestionKind.document -> attachment?.invoke()
        }
    }
}

/** "30" rather than "30.0" for whole bounds. */
private fun plain(value: Double): String = if (value == value.roundToLong().toDouble()) value.roundToLong().toString() else value.toString()

@Composable
private fun ItemRow(item: SubscriptionQuestionnaire.Item, checked: Boolean, tag: String, onToggle: () -> Unit) {
    Row(
        Modifier
            .fillMaxWidth()
            .toggleable(value = checked, role = Role.Checkbox, onValueChange = { onToggle() })
            .padding(vertical = DS.Spacing.xs)
            .testTag(tag),
        verticalAlignment = Alignment.CenterVertically,
        horizontalArrangement = Arrangement.spacedBy(DS.Spacing.s),
    ) {
        Icon(
            sym(if (checked) "checkmark.square.fill" else "square"), null,
            tint = if (checked) DS.Palette.accent else DS.Palette.textSecondary, modifier = Modifier.size(24.dp),
        )
        Text(item.label, style = DS.Typography.callout, color = DS.Palette.textPrimary)
    }
}
