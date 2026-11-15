package sn.assurplus.app.features.subscription

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.KeyboardType
import sn.assurplus.app.app.Documents
import sn.assurplus.app.core.format.DateText
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.Gender
import sn.assurplus.app.designsystem.DS
import sn.assurplus.app.designsystem.InputText
import sn.assurplus.app.designsystem.LabeledField
import sn.assurplus.app.designsystem.SegmentedPicker
import sn.assurplus.app.designsystem.TextLink
import sn.assurplus.app.designsystem.ToggleRow
import sn.assurplus.app.features.auth.PhoneField

/** First step for a visitor: the applicant's account (`POST auth/register`, no SMS code). */
@Composable
internal fun AccountStep(model: SubscriptionViewModel) {
    val form = model.account
    val context = LocalContext.current
    val serverFields = model.error?.fieldErrors.orEmpty()
    var showDatePicker by remember { mutableStateOf(false) }

    Column(verticalArrangement = Arrangement.spacedBy(DS.Spacing.l)) {
        Text(t("Créez votre compte"), style = DS.Typography.title, color = DS.Palette.textPrimary)
        Text(
            t("Il vous permettra de suivre votre demande, de payer votre prime et d'accéder à votre carte."),
            style = DS.Typography.callout, color = DS.Palette.textSecondary,
        )
        LabeledField(t("Prénom"), error = serverFields["firstName"]) {
            InputText(form.firstName, { form.firstName = it }, t("Prénom"), tag = "register.firstName")
        }
        LabeledField(t("Nom"), error = serverFields["lastName"]) {
            InputText(form.lastName, { form.lastName = it }, t("Nom"), tag = "register.lastName")
        }
        LabeledField(t("Date de naissance"), error = serverFields["birthDate"]) {
            Text(
                DateText.day(form.birthDate), style = DS.Typography.body, color = DS.Palette.textPrimary,
                modifier = Modifier
                    .weight(1f)
                    .clickable(role = Role.Button) { showDatePicker = true }
                    .padding(vertical = DS.Spacing.m)
                    .testTag("register.birthDate"),
            )
        }
        SegmentedPicker(Gender.entries, form.gender, { it.label }, { form.gender = it }, tag = "register.gender")
        LabeledField(t("E-mail"), error = form.emailError ?: serverFields["email"]) {
            InputText(form.email, { form.email = it.trim() }, "nom@exemple.com", keyboardType = KeyboardType.Email, tag = "register.email")
        }
        PhoneField(form.phone, { form.phone = it }, form.phoneError ?: serverFields["phone"])
        LabeledField(t("Adresse (commune, quartier)"), error = serverFields["address"]) {
            InputText(form.address, { form.address = it }, t("Ex. : Mermoz, Sacré-Cœur 3"), tag = "register.address")
        }
        LabeledField(t("Ville"), error = serverFields["city"]) {
            InputText(form.city, { form.city = it }, "Dakar", tag = "register.city")
        }
        LabeledField(t("Mot de passe (8 caractères min.)"), error = form.passwordError ?: serverFields["password"]) {
            InputText(form.password, { form.password = it }, t("Mot de passe"), secure = true, tag = "register.password")
        }
        LabeledField(t("Confirmation")) {
            InputText(form.passwordConfirmation, { form.passwordConfirmation = it }, t("Confirmez"), secure = true, tag = "register.passwordConfirmation")
        }
        val cgu = model.cgu
        ToggleRow(
            t("J'accepte les conditions générales d'utilisation"), form.acceptedCGU, { form.acceptedCGU = it }, tag = "register.cgu",
            subtitle = cgu?.let {
                {
                    TextLink(
                        t("Lire les CGU (version %@)", it.version), { Documents.openUrl(context, it.url) },
                        style = DS.Typography.footnote.copy(fontWeight = FontWeight.SemiBold),
                    )
                }
            },
        )
        Text(
            t("Vous vous connecterez ensuite avec votre e-mail et ce mot de passe."),
            style = DS.Typography.footnote, color = DS.Palette.textSecondary,
        )
    }
    if (showDatePicker) {
        BirthDatePickerDialog(form.birthDate, onDismiss = { showDatePicker = false }) { form.birthDate = it }
    }
}
