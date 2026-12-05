package sn.assurplus.app

import android.app.Activity
import android.app.Instrumentation
import android.content.Intent
import android.net.Uri
import android.provider.MediaStore
import androidx.test.espresso.intent.Intents
import androidx.test.espresso.intent.Intents.intending
import androidx.test.espresso.intent.matcher.IntentMatchers.hasAction
import org.hamcrest.Matchers.anyOf
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasTestTag
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onAllNodesWithTag
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeDown
import androidx.test.core.app.ActivityScenario
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import sn.assurplus.app.app.AppEnvironment
import sn.assurplus.app.app.MainActivity

/**
 * The three acceptance scenarios of the specification, run on the mock flavor — ports of the iOS
 * `SubscriptionAcceptanceTests`, `CardAcceptanceTests`, `ClaimAcceptanceTests` and the dependant check of
 * `ScreensTourTests`, using the same identifiers (test tags).
 */
@RunWith(AndroidJUnit4::class)
class AcceptanceTests {
    @get:Rule val compose = createEmptyComposeRule()
    private var scenario: ActivityScenario<MainActivity>? = null

    private fun launch(signedInAs: String? = null, vararg extra: Pair<String, String>) {
        AppEnvironment.resetForTests()
        stubSystemPickers()
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        val intent = Intent(context, MainActivity::class.java)
            .putExtra("ResetState", true)
            .putExtra("MockLatency", "0.05")
            .putExtra("AppLanguage", "fr")
        signedInAs?.let { intent.putExtra("MockSignIn", it) }
        extra.forEach { (key, value) -> intent.putExtra(key, value) }
        scenario = ActivityScenario.launch(intent)
    }

    /**
     * The system photo picker and Files answer with a real JPEG (not the mock sample): the result must come back to
     * the picker's launcher after its sheet has closed (the defect testers hit on Android).
     */
    private fun stubSystemPickers() {
        Intents.init()
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        val file = java.io.File(context.cacheDir, "picked.jpg")
        val bitmap = android.graphics.Bitmap.createBitmap(1200, 900, android.graphics.Bitmap.Config.ARGB_8888)
        android.graphics.Canvas(bitmap).drawColor(android.graphics.Color.rgb(30, 120, 200))
        file.outputStream().use { bitmap.compress(android.graphics.Bitmap.CompressFormat.JPEG, 80, it) }
        val result = Instrumentation.ActivityResult(Activity.RESULT_OK, Intent().setData(Uri.fromFile(file)))
        intending(anyOf(hasAction(MediaStore.ACTION_PICK_IMAGES), hasAction(Intent.ACTION_OPEN_DOCUMENT), hasAction(Intent.ACTION_GET_CONTENT)))
            .respondWith(result)
    }

    @After fun tearDown() {
        runCatching { Intents.release() }
        scenario?.close()
        AppEnvironment.resetForTests()
    }

    // Acceptance 1 — online subscription (DESIGN §1): account → formula → beneficiaries → medical questionnaire →
    // documents → estimate → declaration → submit → approval (mock auto-approval) → payment → member number → card.
    /**
     * Creates the account and fills the whole application up to "Envoyer" (formula, applicant + one child,
     * questionnaire with one "Oui" on [affection], documents from the stubbed pickers), [onEstimate] on the estimate.
     */
    private fun applyAndSubmit(affection: Pair<String, String>, onEstimate: () -> Unit = {}) {
        launch()
        compose.tag("welcome.subscribe").performClick()

        // Account, without SMS code.
        compose.tag("register.firstName", 10_000).performTextInput("Ndeye")
        compose.tag("register.lastName").performTextInput("Fall")
        compose.tag("register.email").performScrollTo().performTextInput("ndeye.fall@example.com")
        compose.tag("auth.phone").performScrollTo().performTextInput("781112233")
        assertEquals("78 111 22 33", compose.tag("auth.phone").text())
        compose.tag("register.address").performScrollTo().performTextInput("Mermoz")
        compose.tag("register.city").performScrollTo().performTextInput("Dakar")
        compose.tag("register.password").performScrollTo().performTextInput("assur1234")
        compose.tag("register.passwordConfirmation").performScrollTo().performTextInput("assur1234")
        compose.tag("register.cgu").performScrollTo().performClick()
        compose.tag("subscription.next").performClick()

        // Formula (provisional barème).
        compose.tag("subscription.product.frm_1", 10_000).performScrollTo().performClick()
        compose.tag("subscription.provisional.frm_1")
        compose.tag("subscription.next").performClick()

        // Beneficiaries: the applicant and one child.
        compose.tag("subscription.addChild", 10_000).performScrollTo().performClick()
        compose.tag("member.firstName").performTextInput("Moussa")
        compose.tag("member.lastName").performTextInput("Fall")
        compose.tag("member.save").performClick()
        compose.tag("subscription.member.m2")
        compose.tag("subscription.next").performClick()

        // Medical questionnaire per beneficiary ("Non" everywhere, one "Oui" with an affection), then general questions.
        answerQuestionnairePage("m1", mapOf("profession" to "Commerçante", "heightCm" to "168", "weightKg" to "64"), yes = affection)
        // Vaccination booklet attached from the photo library (a real pick, answered by a stubbed system picker).
        compose.tag("question.m1.vaccins.attach").performScrollTo().performClick()
        compose.tag("picker.photo").performClick()
        compose.waitFor(hasText("vaccination-m1.jpg"), 10_000)
        compose.tag("subscription.next").performClick()
        answerQuestionnairePage("m2", mapOf("heightCm" to "110", "weightKg" to "19"))
        compose.tag("subscription.next").performClick()
        answerQuestionnairePage("general", emptyMap())
        compose.tag("subscription.next").performClick()

        // Documents per beneficiary: the principal's photo from the photo library and ID from Files (real picks, as on
        // a phone: the picker stays composed after its sheet closes), the child's with the mock sample.
        assertEquals("vaccination-m1.jpg", compose.tag("subscription.document.m1.vaccination.status", 10_000).performScrollTo().text())
        for ((ref, kind, source) in listOf(
            Triple("m1", "photo", "picker.photo"), Triple("m1", "identity", "picker.file"),
            Triple("m2", "photo", "picker.sample"), Triple("m2", "birth_certificate", "picker.sample"),
        )) {
            compose.tag("subscription.document.$ref.$kind", 10_000).performScrollTo().performClick()
            compose.tag(source).performClick()
            val status = compose.tag("subscription.document.$ref.$kind.status", 10_000).text()
            assertEquals("$kind-$ref.jpg", status)
        }
        compose.tag("subscription.next").performClick()

        compose.tag("subscription.estimate.total", 10_000)
        onEstimate()
        compose.tag("subscription.next").performClick()

        // Declaration and submission.
        compose.tag("subscription.acceptDeclaration", 10_000).performScrollTo().performClick()
        compose.tag("subscription.next").performClick()

    }

    @Test fun createAccountSubscribeAndPay() {
        applyAndSubmit("coeur" to "hypertension") {
            // Server estimate: one flat case-3 surcharge on the principal, subject to the insurer's validation.
            val total = compose.tag("subscription.estimate.total", 10_000).text()
            assertTrue(total, total.contains("FCFA"))
            compose.tag("subscription.estimate.disclaimer")
            compose.tag("subscription.estimate.member.m2")
            compose.onNode(hasText("Questionnaire médical (cas 3)", substring = true).and(hasAnyAncestor(hasTestTag("subscription.estimate.member.m1"))), useUnmergedTree = true).assertExists()
            assertTrue(compose.onAllNodes(hasText("Cœur", substring = true), useUnmergedTree = true).fetchSemanticsNodes().isEmpty())
        }

        // No medical review needed: accepted at submission (server `autoApprove`) → straight to payment.
        compose.tag("payment.method.wave", 15_000).performScrollTo().performClick()
        assertTrue(compose.onAllNodesWithTag("subscription.applicationNumber").fetchSemanticsNodes().isEmpty())
        compose.tag("payment.pay").performScrollTo().performClick()
        try {
            compose.tag("payment.continue", 20_000).performScrollTo().performClick()
        } catch (e: Throwable) {
            val shot = InstrumentationRegistry.getInstrumentation().uiAutomation.takeScreenshot()
            InstrumentationRegistry.getInstrumentation().targetContext.openFileOutput("failure.png", 0).use { shot.compress(android.graphics.Bitmap.CompressFormat.PNG, 100, it) }
            throw e
        }

        // Activation: member number and contract number, then the card of each beneficiary.
        val member = compose.tag("subscription.memberNumber", 10_000).text()
        assertTrue(member, member.contains("ASP-"))
        val policy = compose.tag("subscription.policyNumber").text()
        assertTrue(policy, policy.contains("ASP-"))
        compose.tag("subscription.invoice")
        // The invoice of the paid contract (`GET policies/:id/invoice.pdf`, opened by "Télécharger la facture").
        val invoice = runBlocking {
            val api = AppEnvironment.current.api
            api.invoicePDF(api.currentApplication()!!.policy!!.id)
        }
        assertEquals("%PDF", invoice.copyOfRange(0, 4).decodeToString())
        compose.tag("subscription.showCard").performScrollTo().performClick()
        compose.tag("card.qr", 10_000)
        val beneficiaries = compose.onAllNodes(hasTestTagPrefix("card.beneficiary."), useUnmergedTree = true).fetchSemanticsNodes()
        assertEquals(2, beneficiaries.size)

        // Home after activation, with the server's member permissions (no subscription.create): "Votre adhésion"
        // (member number, card, invoice) — the invoice is reachable without going back through the payment screen.
        compose.tag("tab.home").performClick()
        compose.tag("home.policyCard", 10_000)
        compose.tag("home.application.active", 10_000).performScrollTo()
        compose.tag("home.application.invoice").performScrollTo()
        compose.tag("home.application.card")
    }

    // Payment before the insurer's decision (`payBeforeReview`): paid at once, held, shown on the status screen and Home.
    @Test fun reviewApplicationIsPaidAndHeld() {
        applyAndSubmit("autres" to "maladie_non_listee")

        assertEquals("Payer ma cotisation", compose.tag("subscription.payment.title", 15_000).text())
        compose.tag("subscription.payment.beforeDecision")
        compose.tag("subscription.payLater").performScrollTo()
        compose.tag("payment.method.wave").performScrollTo().performClick()
        compose.tag("payment.pay").performScrollTo().performClick()
        compose.tag("payment.continue", 20_000).performScrollTo().performClick()

        // Held: "Paiement reçu", the server's confirmation, still under review.
        assertEquals("Paiement reçu", compose.tag("subscription.submitted.title", 10_000).text())
        assertTrue(compose.tag("subscription.paymentHeld").text().startsWith("Paiement de "))
        assertTrue(compose.tag("subscription.held").performScrollTo().text().startsWith("Paiement reçu ("))
        assertTrue(compose.onAllNodesWithTag("subscription.payNow").fetchSemanticsNodes().isEmpty())

        // Home: the application under review with the held amount, nothing more to pay.
        compose.tag("subscription.done").performScrollTo().performClick()
        val held = compose.tag("home.application.held", 10_000).performScrollTo().text()
        assertTrue(held, held.contains("FCFA") && held.contains("en attente de validation"))
        assertTrue(compose.onAllNodesWithTag("home.application.payNow").fetchSemanticsNodes().isEmpty())
    }

    /** Answers the questionnaire page of [ref]: "Non" to every yes/no question except [yes] (with one affection), [values] in fields. */
    private fun answerQuestionnairePage(ref: String, values: Map<String, String>, yes: Pair<String, String>? = null) {
        compose.tag("questionnaire.page.$ref", 10_000)
        // Tags as on iOS: `question.<ref>.<id>` (Oui/Non), `question.<ref>.<id>.field` (text, number, blood pressure).
        val tags = compose.onAllNodes(hasTestTagPrefix("question.$ref."), useUnmergedTree = true).fetchSemanticsNodes()
            .mapNotNull { it.config.getOrNull(SemanticsProperties.TestTag) }
        for (tag in tags) {
            val parts = tag.split(".")
            when {
                parts.size == 3 -> {
                    val answer = if (parts[2] == yes?.first) "Oui" else "Non"
                    compose.onNode(hasText(answer).and(hasAnyAncestor(hasTestTag(tag))), useUnmergedTree = true).performScrollTo().performClick()
                    if (parts[2] == yes?.first) compose.tag("$tag.item.${yes!!.second}").performScrollTo().performClick()
                }
                parts.size == 4 && parts[3] == "field" -> values[parts[2]]?.let {
                    compose.onAllNodesWithTag(tag, useUnmergedTree = true).onFirst().performScrollTo().performTextInput(it)
                }
            }
        }
        assertTrue("questionnaire page $ref incomplete", compose.onAllNodesWithTag("subscription.questionnaire.missing").fetchSemanticsNodes().isEmpty())
    }

    // Acceptance 2 — card: open the card → QR code displayed and refreshed → add to Google Wallet.
    @Test fun cardShowsRefreshingQRAndAddsToWallet() {
        launch("principal", "MockQRLifetime" to "12")
        compose.tag("tab.card", 10_000).performClick()
        compose.tag("card.member")
        val first = compose.tag("card.qr").state()
        assertFalse("QR payload must not contain personal data", first.contains("Awa"))
        // Token is renewed ~10 s before expiry.
        compose.waitUntil(15_000) { runCatching { compose.tag("card.qr").state() != first }.getOrDefault(false) }
        assertNotEquals(first, compose.tag("card.qr").state())

        compose.tag("card.beneficiary.ben_fatou").performClick()
        compose.waitFor(hasText("Fatou Diop"))
        compose.tag("card.addToWallet").performScrollTo().performClick()
        val message = compose.tag("card.walletMessage", 10_000).text()
        assertTrue(message, message.contains("ajoutée"))
    }

    // Acceptance 3 — claim: photograph an invoice → submit → get a claim number → follow its status.
    @Test fun declareClaimAndFollowStatus() {
        launch("principal")
        compose.tag("tab.claims", 10_000).performClick()
        compose.tag("claims.new").performClick()
        compose.tag("claim.beneficiary.ben_fatou").performScrollTo().performClick()
        compose.tag("claim.type.pharmacy").performScrollTo().performClick()
        compose.tag("claim.addReceipt").performScrollTo().performClick()
        // No camera on the emulator: the mock flavor offers a sample invoice (same pipeline: compress → upload → OCR).
        compose.waitFor(hasText("Utiliser une facture d'exemple"))
        compose.onNodeWithText("Utiliser une facture d'exemple").performClick()

        compose.tag("claim.submit", 20_000)
        compose.waitFor(hasText("2 information(s) à vérifier en priorité (surlignées)."))
        assertEquals("20000", compose.tag("claim.field.total").text())
        compose.tag("claim.field.patient").performScrollTo().performTextInput("Fatou Diop")
        compose.tag("claim.submit").performScrollTo().performClick()

        val number = compose.tag("claim.number", 10_000).text()
        assertTrue(number, number.startsWith("SIN-2026-"))
        compose.tag("claim.track").performScrollTo().performClick()
        compose.tag("claimDetail.status", 10_000)
        assertTrue(compose.tag("claimDetail.number").text().contains(number))

        // Pull to refresh: the claim progresses to "En analyse".
        compose.waitUntil(15_000) {
            compose.onAllNodesWithTag("claimDetail.status").fetchSemanticsNodes().isNotEmpty() &&
                compose.tag("claimDetail.status").text().contains("En analyse").also { done ->
                    if (!done) compose.onAllNodesWithTag("claimDetail.number").onFirst().performTouchInput { swipeDown() }
                }
        }
        compose.tag("claimDetail.timeline")
    }

    @Test fun dependentSeesRestrictedFeatures() {
        launch("dependent")
        compose.tag("home.policyCard", 10_000)
        compose.tag("home.action.card")
        compose.tag("home.action.claim")
        assertTrue(compose.onAllNodesWithTag("home.action.family").fetchSemanticsNodes().isEmpty())
        assertTrue(compose.onAllNodesWithTag("home.action.payments").fetchSemanticsNodes().isEmpty())
        compose.tag("tab.card").performClick()
        compose.tag("card.qr", 10_000)
        assertTrue("only their own card", compose.onAllNodesWithTag("card.beneficiary.ben_awa").fetchSemanticsNodes().isEmpty())
    }

    // Mes ordonnances and Mes téléconsultations — port of the iOS `CareTests`.
    @Test fun prescriptionsAndTeleconsultations() {
        launch("principal")
        compose.tag("home.action.prescriptions", 10_000).performSemanticsAction(SemanticsActions.OnClick) // may sit under the floating menu
        compose.tag("prescription.number.ord_1", 10_000)
        assertTrue("no prices", compose.onAllNodes(hasText("FCFA", substring = true)).fetchSemanticsNodes().isEmpty())
        compose.onNodeWithText("Partiellement délivrée").assertExists()
        compose.tag("nav.back").performClick()
        compose.tag("home.action.teleconsultations", 10_000).performSemanticsAction(SemanticsActions.OnClick) // may sit under the floating menu
        compose.tag("teleconsultation.join.tlc_1", 10_000)
        assertTrue(compose.onAllNodesWithTag("teleconsultation.join.tlc_2").fetchSemanticsNodes().isEmpty())
    }

    // Assistant (floating ring button above the menu) and feedback form — port of the iOS `SupportTests`.
    @Test fun askAssistantThenSendFeedback() {
        launch("principal")
        compose.tag("assistant.orb", 10_000).performClick()
        compose.tag("assistant.suggestion.0").performClick()
        compose.tag("assistant.message.assistant", 10_000)
        compose.tag("assistant.input").performTextInput("Et ma carte ?")
        compose.tag("assistant.send").performClick()
        compose.waitUntil(10_000) { compose.onAllNodesWithTag("assistant.message.assistant", useUnmergedTree = true).fetchSemanticsNodes().size == 2 }
        assertTrue(compose.onAllNodesWithTag("assistant.message.assistant", useUnmergedTree = true)[1].text().contains("QR"))
        compose.onNodeWithText("Fermer").performClick()

        compose.tag("tab.profile", 10_000).performClick()
        compose.tag("profile.feedback").performScrollTo().performClick()
        compose.tag("feedback.category.bug").performClick()
        compose.tag("feedback.message").performTextInput("La carte ne s'affiche pas hors connexion.")
        compose.tag("feedback.send").performClick()
        compose.tag("feedback.sent", 10_000)
    }
}

// MARK: - Helpers (XCUITest-style waits)

private fun ComposeTestRule.waitFor(matcher: androidx.compose.ui.test.SemanticsMatcher, timeout: Long = 5_000) {
    waitUntil(timeout) { onAllNodes(matcher, useUnmergedTree = true).fetchSemanticsNodes().isNotEmpty() }
}

/** Waits for a node with this test tag, then returns it. */
private fun ComposeTestRule.tag(tag: String, timeout: Long = 5_000): SemanticsNodeInteraction {
    waitFor(hasTestTag(tag), timeout)
    return onAllNodesWithTag(tag, useUnmergedTree = true).onFirst()
}

private fun androidx.compose.ui.test.SemanticsNodeInteractionCollection.onFirst() = this[0]

/** Text of a node: editable text for fields, otherwise its (merged) text. */
private fun SemanticsNodeInteraction.text(): String {
    val node = fetchSemanticsNode()
    node.config.getOrNull(SemanticsProperties.EditableText)?.let { return it.text }
    val own = node.config.getOrNull(SemanticsProperties.Text)?.joinToString(" ") { it.text }
    if (!own.isNullOrEmpty()) return own
    fun collect(n: androidx.compose.ui.semantics.SemanticsNode): List<String> =
        (n.config.getOrNull(SemanticsProperties.Text)?.map { it.text } ?: emptyList()) + n.children.flatMap(::collect)
    return collect(node).joinToString(" ")
}

private fun hasTestTagPrefix(prefix: String) = SemanticsMatcher("TestTag starts with $prefix") { node ->
    node.config.getOrNull(SemanticsProperties.TestTag)?.startsWith(prefix) == true
}

private fun SemanticsNodeInteraction.state(): String =
    fetchSemanticsNode().config.getOrNull(SemanticsProperties.StateDescription) ?: ""

@Suppress("unused")
private fun ComposeTestRule.textExists(text: String) = onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
