package sn.assurplus.app

import android.content.SharedPreferences
import kotlinx.coroutines.test.runTest
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.decodeFromString
import kotlinx.coroutines.test.TestScope
import sn.assurplus.app.features.payment.PaymentViewModel
import sn.assurplus.app.core.model.PaymentCreateRequest
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Test
import sn.assurplus.app.app.AppEnvironment
import sn.assurplus.app.app.AppSettings
import sn.assurplus.app.app.MockPaymentLauncher
import sn.assurplus.app.app.MockWallet
import sn.assurplus.app.core.l10n.LanguageSettings
import sn.assurplus.app.core.model.Application
import sn.assurplus.app.core.model.ApplicationMember
import sn.assurplus.app.core.model.ApplicationUpdate
import sn.assurplus.app.core.model.Estimate
import sn.assurplus.app.core.model.Gender
import sn.assurplus.app.core.model.JsonCoding
import sn.assurplus.app.core.model.LocalDay
import sn.assurplus.app.core.model.MemberRelation
import sn.assurplus.app.core.model.Message
import sn.assurplus.app.core.model.QuestionKind
import sn.assurplus.app.core.model.withLegacyAttachments
import sn.assurplus.app.core.model.RegisterRequest
import sn.assurplus.app.core.model.SubscriptionAnswer
import sn.assurplus.app.core.model.SubscriptionQuestionnaire
import sn.assurplus.app.core.model.SubscriptionRules
import sn.assurplus.app.core.network.APIClient
import sn.assurplus.app.core.network.APIError
import sn.assurplus.app.core.network.AssurApi
import sn.assurplus.app.core.network.Endpoint
import sn.assurplus.app.core.network.HttpMethod
import sn.assurplus.app.core.network.HttpRequest
import sn.assurplus.app.core.network.HttpResponse
import sn.assurplus.app.core.network.HttpTransport
import sn.assurplus.app.core.persist.InMemoryResponseCache
import sn.assurplus.app.core.security.AlwaysBiometrics
import sn.assurplus.app.core.security.InMemoryTokenStore
import sn.assurplus.app.core.upload.ResumableUploader
import sn.assurplus.app.core.upload.UploadFile
import sn.assurplus.app.features.subscription.ApplicationStatusModel
import sn.assurplus.app.features.subscription.SubscriptionViewModel
import sn.assurplus.app.mock.MockServer
import sn.assurplus.app.mock.MockSubscriptionFixture
import sn.assurplus.app.mock.SubscriptionEngine
import sn.assurplus.app.tenant.Tenant
import java.io.File
import java.io.IOException
import java.time.LocalDate

/** Shared JSON fixtures (`assets/mock`), read from the module directory (Gradle's unit-test working dir). */
private fun fixture(name: String): String = File("src/main/assets/mock/$name.json").readText()

private val subscriptionFixture: MockSubscriptionFixture by lazy { JsonCoding.json.decodeFromString(fixture("mock-subscription")) }

/** The subscription fixture with staff settings changed, e.g. `"documentRules" to """{"photo":{"required":true}}"""` (merged per key). */
private fun subscriptionFixtureJson(vararg settings: Pair<String, String>): String {
    val root = JsonCoding.json.parseToJsonElement(fixture("mock-subscription")).jsonObject
    val current = root.getValue("settings").jsonObject
    val edited = current.toMutableMap()
    for ((key, json) in settings) {
        val value = JsonCoding.json.parseToJsonElement(json)
        val old = current[key]
        edited[key] = if (value is JsonObject && old is JsonObject) JsonObject(old + value) else value
    }
    return JsonObject(root + ("settings" to JsonObject(edited))).toString()
}

private fun engineWith(vararg settings: Pair<String, String>) =
    SubscriptionEngine(JsonCoding.json.decodeFromString<MockSubscriptionFixture>(subscriptionFixtureJson(*settings)))

private fun yearsAgo(years: Long) = LocalDay.of(LocalDate.now().minusYears(years).minusDays(10))

private fun yes(id: String, vararg items: String) = SubscriptionAnswer(id, "true", items.toList().takeIf { it.isNotEmpty() })

/** Every applicable question answered "Non" / a plausible value, so a test only states what it changes. */
private fun baseAnswers(questionnaire: SubscriptionQuestionnaire, gender: Gender, age: Int, overrides: List<SubscriptionAnswer> = emptyList()): List<SubscriptionAnswer> {
    val byId = overrides.associateBy { it.questionId }
    return SubscriptionRules.applicableSections(questionnaire, gender, age).flatMap { it.questions }.mapNotNull { question ->
        byId[question.id] ?: when {
            question.kind == QuestionKind.boolean || question.kind == QuestionKind.pathologies -> SubscriptionAnswer(question.id, "false")
            question.id == "heightCm" -> SubscriptionAnswer(question.id, if (age >= 18) "170" else "110")
            question.id == "weightKg" -> SubscriptionAnswer(question.id, if (age >= 18) "65" else "19")
            question.required -> SubscriptionAnswer(question.id, "Commerçante")
            else -> null
        }
    }
}

private fun member(ref: String, relation: MemberRelation, age: Long, gender: Gender, vararg overrides: SubscriptionAnswer): ApplicationMember {
    val birthDate = yearsAgo(age)
    val answers = baseAnswers(subscriptionFixture.questionnaire, gender, SubscriptionRules.age(birthDate), overrides.toList())
    return ApplicationMember(ref, relation, "Prénom$ref", "Nom", birthDate, gender, answers)
}

/** Questionnaire applicability and answer completeness (DESIGN §5.3 / §5.4). */
class QuestionnaireRulesTests {
    private val questionnaire = subscriptionFixture.questionnaire
    private fun question(id: String) = (questionnaire.sections.flatMap { it.questions } + questionnaire.general).first { it.id == id }

    @Test fun fixtureDecodesWithAllKinds() {
        assertEquals("Q-2026-11", questionnaire.version)
        assertEquals("DECL-2026-11", questionnaire.declaration.version)
        val kinds = questionnaire.sections.flatMap { it.questions }.map { it.kind }.toSet()
        assertTrue(kinds.containsAll(QuestionKind.entries))
        assertEquals(3, subscriptionFixture.formulas.size)
        assertEquals(3, questionnaire.general.size)
    }

    @Test fun legacyVaccinationTextBecomesAnAttachment() {
        val decoded = JsonCoding.json.decodeFromString<SubscriptionQuestionnaire>(
            """{"version":"Q1","declaration":{"version":"D1","text":"x"},"sections":[{"id":"vaccines","title":"Vaccinations","questions":[{"id":"vaccins","label":"Vaccins effectués","kind":"text"}]}]}"""
        ).withLegacyAttachments()
        val question = decoded.sections.single().questions.single()
        assertEquals(QuestionKind.document, question.kind)
        assertEquals("vaccination", question.documentKind)
    }

    @Test fun unknownKindIsTreatedAsText() {
        val decoded = JsonCoding.json.decodeFromString<SubscriptionQuestionnaire.Question>("""{"id":"x","label":"X","kind":"slider","required":true}""")
        assertEquals(QuestionKind.text, decoded.kind)
        val relation = JsonCoding.json.decodeFromString<MemberRelation>("\"parent\"")
        assertEquals(MemberRelation.unknown, relation)
        val message = JsonCoding.json.decodeFromString<Message>("""{"level":"critical","text":"t"}""")
        assertEquals(Message.Level.info, message.level)
    }

    @Test fun applicabilityFollowsSexAndMinimumAge() {
        val gyneco = question("gynecologie")
        assertTrue(SubscriptionRules.applies(gyneco, Gender.female, 30))
        assertFalse(SubscriptionRules.applies(gyneco, Gender.male, 30))
        assertFalse(SubscriptionRules.applies(gyneco, Gender.female, 10))
        assertFalse(SubscriptionRules.applies(question("profession"), Gender.male, 5))
        assertTrue(SubscriptionRules.applies(question("profession"), Gender.male, 18))
        assertFalse(SubscriptionRules.applies(question("tabac"), Gender.female, 11))
        val childQuestions = SubscriptionRules.applicableSections(questionnaire, Gender.female, 5).flatMap { it.questions }.map { it.id }
        assertFalse("grossesse" in childQuestions)
        assertFalse("bloodPressure" in childQuestions)
        assertTrue("heightCm" in childQuestions && "coeur" in childQuestions)
    }

    @Test fun requiredAnswersAndPathologyItems() {
        val coeur = question("coeur")
        assertEquals(SubscriptionRules.Problem.missing, SubscriptionRules.problem(coeur, null))
        assertEquals(SubscriptionRules.Problem.itemsMissing, SubscriptionRules.problem(coeur, SubscriptionAnswer("coeur", "true")))
        assertNull(SubscriptionRules.problem(coeur, yes("coeur", "hypertension")))
        assertTrue(SubscriptionRules.isComplete(coeur, SubscriptionAnswer("coeur", "false")))

        val height = question("heightCm")
        assertEquals(SubscriptionRules.Problem.invalid, SubscriptionRules.problem(height, SubscriptionAnswer("heightCm", "300")))
        assertTrue(SubscriptionRules.isComplete(height, SubscriptionAnswer("heightCm", "172,5")))
        // Optional questions may stay empty but must be valid when filled.
        val pressure = question("bloodPressure")
        assertTrue(SubscriptionRules.isComplete(pressure, null))
        assertFalse(SubscriptionRules.isComplete(pressure, SubscriptionAnswer("bloodPressure", "douze")))
        assertEquals(120 to 80, SubscriptionRules.bloodPressure("12/8"))
        assertEquals(135 to 85, SubscriptionRules.bloodPressure("135/85"))

        val answers = baseAnswers(questionnaire, Gender.female, 30).associateBy { it.questionId }
        assertTrue(SubscriptionRules.incompleteQuestions(questionnaire, Gender.female, 30, answers).isEmpty())
        val withoutProfession = answers - "profession"
        assertEquals(listOf("profession"), SubscriptionRules.incompleteQuestions(questionnaire, Gender.female, 30, withoutProfession).map { it.id })
        assertEquals(3, SubscriptionRules.incompleteGeneral(questionnaire, emptyMap()).size)
    }

    /** Same results as the server's `SubscriptionQuestionnaire::parseBloodPressure` (values checked against it). */
    @Test fun bloodPressureFollowsTheServerRule() {
        val expected = mapOf(
            "12/8" to (120 to 80), "18/11" to (180 to 110), "12,5/8.5" to (125 to 85), " 135 - 85 " to (135 to 85),
            "135/85" to (135 to 85), "14.5/9.5" to (145 to 95), "9/5" to (90 to 50), "300/200" to (300 to 200), "50/20" to (50 to 20),
            // Mixed units (×10 only when both parts are below 30) and implausible readings are dropped by the server.
            "180/11" to null, "120/8" to null, "12/80" to null, "8/12" to null, "0/0" to null, "80/120" to null, "350/90" to null,
            "301/90" to null, "120/10" to null, "120/200" to null, "29/29" to null, "30/20" to null,
            "12/8/6" to null, "12.55/8" to null, "1234/80" to null,
        )
        for ((value, reading) in expected) assertEquals(value, reading, SubscriptionRules.bloodPressure(value))

        // The field shows "Format attendu…" and blocks "Continuer" instead of sending a value the server would discard.
        val pressure = question("bloodPressure")
        for (value in listOf("180/11", "120/8", "8/12", "0/0")) {
            assertEquals(value, SubscriptionRules.Problem.invalid, SubscriptionRules.problem(pressure, SubscriptionAnswer("bloodPressure", value)))
        }
        assertNull(SubscriptionRules.problem(pressure, SubscriptionAnswer("bloodPressure", "18/11")))
    }

    @Test fun documentsDependOnAge() {
        assertEquals(listOf("photo", "identity", "vaccination"), SubscriptionRules.documentRules(questionnaire, 30).map { it.kind })
        assertEquals(listOf("photo", "birth_certificate", "vaccination"), SubscriptionRules.documentRules(questionnaire, 5).map { it.kind })
    }
}

/** The in-process engine (port of DESIGN §2) with the SAMPLE matrix of the fixture. */
class SubscriptionEngineTests {
    private val engine = SubscriptionEngine(subscriptionFixture)
    private val serenite = engine.formula("frm_2")!!

    @Test fun productsExposeTheProvisionalBaremes() {
        val products = engine.products()
        assertEquals(listOf("frm_1", "frm_2", "frm_3"), products.map { it.id })
        val product = products[1]
        assertTrue(product.provisional)
        assertEquals(180_000L, product.premiumFrom)
        assertEquals(listOf(80), product.coverageRates)
        assertEquals(6, product.maxDependents)
        assertEquals("Lunetterie : 6 mois", product.waitingPeriods.first())
    }

    @Test fun caseThreeIsOneFlatSurcharge() {
        // Insurer rule: Tabac and Cœur (both case 3) give one flat 25 % line, not item rates added up.
        val awa = member("m1", MemberRelation.principal, 36, Gender.female, yes("tabac"), yes("coeur", "hypertension"))
        val estimate = engine.estimate(serenite, listOf(awa))
        val line = estimate.members.single()
        assertEquals(180_000L, line.basePremium)
        assertEquals(25, line.surchargeRate)
        assertEquals(45_000L, line.surchargeAmount)
        assertEquals(225_000L, line.premium)
        assertEquals(listOf("Questionnaire médical (cas 3)" to 25), line.surcharges.map { it.label to it.rate })
        assertEquals(SubscriptionEngine.Decision.surcharge, estimate.decision)
        assertEquals(225_000L, estimate.totalPremium)
        assertFalse(estimate.isFinal)
        assertTrue(estimate.provisionalPricing)
        assertTrue(estimate.messages.any { it.text.contains("sous réserve de validation") })
        assertEquals(4, estimate.waitingPeriods.size)
    }

    @Test fun ageSurchargeAndAgeLimit() {
        val senior = engine.estimate(serenite, listOf(member("m1", MemberRelation.principal, 58, Gender.male)))
        assertEquals(25, senior.members.single().surchargeRate)
        assertEquals(225_000L, senior.members.single().premium)
        assertEquals(listOf("Âge (56–70 ans)"), senior.members.single().surcharges.map { it.label })
        // Case 3 and age: two lines.
        val seniorCase3 = engine.estimate(serenite, listOf(member("m1", MemberRelation.principal, 58, Gender.male, yes("tabac"))))
        assertEquals(listOf("Questionnaire médical (cas 3)", "Âge (56–70 ans)"), seniorCase3.members.single().surcharges.map { it.label })
        assertEquals(50, seniorCase3.members.single().surchargeRate)

        val tooOld = engine.estimate(serenite, listOf(member("m1", MemberRelation.principal, 61, Gender.male)))
        assertEquals(SubscriptionEngine.Decision.ineligible, tooOld.decision)
        assertFalse(tooOld.eligible)
        assertFalse(tooOld.members.single().eligible)
    }

    @Test fun atMostTwoPathologyFamiliesAreCharged() {
        val awa = member(
            "m1", MemberRelation.principal, 40, Gender.female,
            yes("coeur", "hypertension"), yes("poumons", "asthme"), yes("orl", "sinusite"),
        )
        val estimate = engine.estimate(serenite, listOf(awa))
        val line = estimate.members.single()
        assertEquals(1, line.surcharges.size)
        assertEquals(25, line.surchargeRate)
        assertEquals(SubscriptionEngine.Decision.review, estimate.decision)
    }

    @Test fun exclusionsLevelTwoAndItemsToDefine() {
        // Case 4 refuses the beneficiary.
        val excluded = engine.estimate(serenite, listOf(member("m1", MemberRelation.principal, 30, Gender.male, yes("sang", "drepanocytose"))))
        val refused = excluded.members.single()
        assertFalse(refused.eligible)
        assertEquals(0, refused.surchargeRate)
        assertEquals(0L, refused.premium)
        assertTrue(refused.messages.any { it.text.startsWith("Souscription refusée (questionnaire médical, cas 4)") && it.text.contains("Drépanocytose") })
        assertEquals(SubscriptionEngine.Decision.ineligible, excluded.decision)

        val levelTwo = engine.estimate(serenite, listOf(member("m1", MemberRelation.principal, 30, Gender.male, yes("yeux", "myopie"))))
        assertEquals(0, levelTwo.members.single().surchargeRate)
        assertEquals(SubscriptionEngine.Decision.standard, levelTwo.decision)

        val toDefine = engine.estimate(serenite, listOf(member("m1", MemberRelation.principal, 30, Gender.male, yes("autres", "maladie_non_listee"))))
        assertEquals(SubscriptionEngine.Decision.review, toDefine.decision)
    }

    @Test fun medicalCaseActionsAreStaffSettings() {
        // Case 2 set to a 10 % surcharge: myopia (level 2) now costs 10 %.
        val case2 = engineWith("medicalCases" to """{"2":{"action":"surcharge","rate":10}}""")
        val myopia = case2.estimate(serenite, listOf(member("m1", MemberRelation.principal, 30, Gender.male, yes("yeux", "myopie")))).members.single()
        assertEquals(listOf("Questionnaire médical (cas 2)" to 10), myopia.surcharges.map { it.label to it.rate })
        assertEquals(18_000L, myopia.surchargeAmount)
        // Case 3 set to review: no surcharge, the file goes to the insurer.
        val case3 = engineWith("medicalCases" to """{"3":{"action":"review"}}""")
        val heart = case3.estimate(serenite, listOf(member("m1", MemberRelation.principal, 30, Gender.male, yes("coeur", "hypertension"))))
        assertEquals(SubscriptionEngine.Decision.review, heart.decision)
        assertTrue(heart.members.single().surcharges.isEmpty())
        assertTrue(heart.members.single().messages.any { it.text == "Étude complémentaire par l'assureur." })
        // Case 4 set to none: drépanocytose no longer refuses (kept as an exclusion).
        val case4 = engineWith("medicalCases" to """{"4":{"action":"none"}}""")
        val sickle = case4.estimate(serenite, listOf(member("m1", MemberRelation.principal, 30, Gender.male, yes("sang", "drepanocytose")))).members.single()
        assertTrue(sickle.eligible)
        assertEquals(listOf("Drépanocytose"), sickle.exclusions)
    }

    @Test fun biometricReviewThresholdsAreStaffSettings() {
        val overweight = member("m1", MemberRelation.principal, 30, Gender.male, SubscriptionAnswer("weightKg", "80"), SubscriptionAnswer("heightCm", "170"))
        assertEquals(SubscriptionEngine.Decision.standard, engine.estimate(serenite, listOf(overweight)).decision) // BMI 27.7 < 40
        val stricter = engineWith("biometrics" to """{"bmi":{"underweight":18.5,"overweight":25,"obese":30,"review":27}}""")
        assertEquals(SubscriptionEngine.Decision.review, stricter.estimate(serenite, listOf(overweight)).decision)
        val pressure = member("m1", MemberRelation.principal, 30, Gender.male, SubscriptionAnswer("bloodPressure", "15/9"))
        assertEquals(SubscriptionEngine.Decision.standard, engine.estimate(serenite, listOf(pressure)).decision)
        val bp = engineWith("biometrics" to """{"bloodPressure":{"high":[140,90],"veryHigh":[160,100],"review":[150,95]}}""")
        assertEquals(SubscriptionEngine.Decision.review, bp.estimate(serenite, listOf(pressure)).decision)
    }

    @Test fun documentRulesAndAdultAgeShapeTheQuestionnaire() {
        assertTrue(engine.questionnaire.documents.none { it.required })
        val strict = engineWith("documentRules" to """{"photo":{"required":true},"vaccins":{"required":true}}""", "adultAge" to "21")
        assertEquals(listOf("photo"), strict.questionnaire.documents.filter { it.required }.map { it.kind })
        assertTrue(strict.questionnaire.sections.flatMap { it.questions }.first { it.id == "vaccins" }.required)
        assertEquals(21, strict.questionnaire.adultAge)
    }

    @Test fun biometricAlertsAndMissingPricesGoToReview() {
        val obese = member("m1", MemberRelation.principal, 30, Gender.male, SubscriptionAnswer("weightKg", "130"), SubscriptionAnswer("heightCm", "170"))
        assertEquals(SubscriptionEngine.Decision.review, engine.estimate(serenite, listOf(obese)).decision)

        val pressure = member("m1", MemberRelation.principal, 30, Gender.male, SubscriptionAnswer("bloodPressure", "18/11"))
        assertEquals(SubscriptionEngine.Decision.review, engine.estimate(serenite, listOf(pressure)).decision)

        // Children's price rows stop at 25 in the provisional barème.
        val principal = member("m1", MemberRelation.principal, 50, Gender.female)
        val olderChild = member("m2", MemberRelation.child, 26, Gender.male)
        val estimate = engine.estimate(serenite, listOf(principal, olderChild))
        assertEquals(SubscriptionEngine.Decision.review, estimate.decision)
        assertEquals(0L, estimate.members[1].basePremium)
        assertTrue(estimate.members[1].messages.any { it.text.contains("Tarif manquant") })
        // Shown as "—" (not "0 FCFA"), whether the price is sent as 0 (server, this mock) or null.
        assertTrue(estimate.members[0].hasPrice)
        assertFalse(estimate.members[1].hasPrice)
        val unpriced = JsonCoding.json.decodeFromString<Estimate.Member>("""{"ref":"m2","fullName":"A B","basePremium":null,"premium":null}""")
        assertFalse(unpriced.hasPrice)
    }

    @Test fun familyPremiumAndMissingList() {
        val members = listOf(
            member("m1", MemberRelation.principal, 36, Gender.female),
            member("m2", MemberRelation.spouse, 38, Gender.male),
            member("m3", MemberRelation.child, 5, Gender.female),
        )
        val estimate = engine.estimate(serenite, members)
        assertEquals(180_000L + 144_000L + 63_000L, estimate.totalPremium)
        assertEquals(SubscriptionEngine.Decision.standard, estimate.decision)

        val general = subscriptionFixture.questionnaire.general.map { SubscriptionAnswer(it.id, "false") }
        val noDocuments = engine.missing(members, general, emptySet())
        assertTrue(noDocuments.isEmpty()) // documents are optional
        val documents = setOf("m1" to "photo", "m1" to "identity", "m2" to "photo", "m2" to "identity", "m3" to "photo", "m3" to "birth_certificate")
        assertTrue(engine.missing(members, general, documents).isEmpty())
        assertTrue(engine.missing(members, emptyList(), documents).all { it.startsWith("Questions générales") })
    }
}

// MARK: - Mock backend and view model, end to end

private class MapPreferences : SharedPreferences {
    private val values = mutableMapOf<String, Any?>()
    override fun getAll(): MutableMap<String, *> = values
    override fun getString(key: String, defValue: String?) = values[key] as? String ?: defValue
    @Suppress("UNCHECKED_CAST")
    override fun getStringSet(key: String, defValues: MutableSet<String>?) = values[key] as? MutableSet<String> ?: defValues
    override fun getInt(key: String, defValue: Int) = values[key] as? Int ?: defValue
    override fun getLong(key: String, defValue: Long) = values[key] as? Long ?: defValue
    override fun getFloat(key: String, defValue: Float) = values[key] as? Float ?: defValue
    override fun getBoolean(key: String, defValue: Boolean) = values[key] as? Boolean ?: defValue
    override fun contains(key: String) = key in values
    override fun registerOnSharedPreferenceChangeListener(listener: SharedPreferences.OnSharedPreferenceChangeListener?) = Unit
    override fun unregisterOnSharedPreferenceChangeListener(listener: SharedPreferences.OnSharedPreferenceChangeListener?) = Unit
    override fun edit(): SharedPreferences.Editor = object : SharedPreferences.Editor {
        override fun putString(key: String, value: String?) = apply { values[key] = value }
        override fun putStringSet(key: String, values: MutableSet<String>?) = apply { this@MapPreferences.values[key] = values }
        override fun putInt(key: String, value: Int) = apply { values[key] = value }
        override fun putLong(key: String, value: Long) = apply { values[key] = value }
        override fun putFloat(key: String, value: Float) = apply { values[key] = value }
        override fun putBoolean(key: String, value: Boolean) = apply { values[key] = value }
        override fun remove(key: String) = apply { values.remove(key) }
        override fun clear() = apply { values.clear() }
        override fun commit() = true
        override fun apply() = Unit
    }
}

private val testTenant = Tenant(
    id = "assurplus", displayName = "Assur Plus", wordmark = "assur+", copyrightHolder = "MCE Group", apiBaseURL = MockServer.BASE_URL,
    loginIdentifier = Tenant.LoginIdentifier.phone, features = Tenant.Features.all, supportPhone = "", supportEmail = "",
    privacyPolicyURL = "", termsURL = "", defaultLanguage = "fr", supportedLanguages = listOf("fr", "en"),
    colors = Tenant.Colors("003D2E", "0B5A45", "00C896", "007A5E"),
)

/** The mock backend of the last [mockEnvironment] (stands in for the insurer's back office in tests). */
private lateinit var lastMockServer: MockServer

private fun mockEnvironment(
    vararg settings: Pair<String, String>,
    transport: (HttpTransport) -> HttpTransport = { it },
): AppEnvironment {
    val server = MockServer({ if (it == "mock-subscription" && settings.isNotEmpty()) subscriptionFixtureJson(*settings) else fixture(it) }, latencyMs = 0)
    lastMockServer = server
    val api = AssurApi(APIClient(MockServer.BASE_URL, transport(server), InMemoryTokenStore()))
    val prefs = MapPreferences()
    return AppEnvironment(
        api, ResumableUploader(api, baseDelayMs = 1), InMemoryResponseCache(), AppSettings(prefs), AlwaysBiometrics(),
        MockPaymentLauncher(), MockWallet(), isMock = true, language = LanguageSettings(prefs, testTenant, emptyList()),
    )
}

private val photo = UploadFile(ByteArray(2_000) { it.toByte() }, "photo.jpg", "image/jpeg")

private typealias Step = SubscriptionViewModel.Step

class SubscriptionFlowTests {
    private fun SubscriptionViewModel.fillAccount(email: String = "ndeye.fall@example.com") = account.apply {
        firstName = "Ndeye"; lastName = "Fall"; birthDate = yearsAgo(36); gender = Gender.female
        this.email = email; phone = "78 111 22 33"; address = "Mermoz"; city = "Dakar"
        password = "assur1234"; passwordConfirmation = "assur1234"; acceptedCGU = true
    }

    /** Answers the current questionnaire page: "Non" everywhere, plausible numbers, plus [overrides]. */
    private fun SubscriptionViewModel.answerPage(overrides: Map<String, String> = emptyMap(), items: Map<String, String> = emptyMap()) {
        val questionnaire = questionnaire!!
        val member = questionnaireMember
        val ref = member?.ref ?: SubscriptionViewModel.GENERAL
        val questions = if (member != null) sections(member).flatMap { it.questions } else questionnaire.general
        for (question in questions) {
            if (question.kind == QuestionKind.document) continue // answered by its uploaded file
            val value = overrides[question.id] ?: when {
                question.kind == QuestionKind.boolean || question.kind == QuestionKind.pathologies -> "false"
                question.id == "heightCm" -> if ((member?.age ?: 30) >= 18) "168" else "110"
                question.id == "weightKg" -> if ((member?.age ?: 30) >= 18) "64" else "19"
                question.required -> "Commerçante"
                else -> continue
            }
            setAnswer(ref, question, value)
            items[question.id]?.let { toggleItem(ref, question, it) }
        }
    }

    @Test fun createAccountApplyGetApprovedPayAndActivate() = runTest {
        val env = mockEnvironment()
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        assertNull(model.error)
        assertEquals(Step.account, model.step)
        assertEquals("CGU-2026-01", model.cgu?.version)
        assertFalse(model.canContinue)

        // Account (no OTP): signed in as an applicant with the restricted permissions of §5.1.
        model.fillAccount()
        assertTrue(model.canContinue)
        model.next()
        assertNull(model.error)
        assertEquals(Step.formula, model.step)
        val applicant = env.session.user!!
        assertEquals(setOf("subscription.create", "payments.create", "payments.view", "profile.edit"), applicant.permissions.toSet())
        assertNull(applicant.memberNumber)
        assertEquals("ndeye.fall@example.com", applicant.email)

        // Formula: the draft is created.
        assertEquals("frm_2", model.productId) // highlighted formula preselected
        model.select(model.products.first { it.id == "frm_1" })
        model.next()
        assertEquals(Step.beneficiaries, model.step)
        assertEquals(Application.Status.draft, model.application?.status?.code)
        assertTrue(model.application?.number.orEmpty().startsWith("DEM-"))

        // Beneficiaries: one spouse (several are allowed, see severalSpousesUpToTheLimit), children.
        model.addDependent(MemberRelation.spouse, "Ibrahima", "Fall", yearsAgo(40), Gender.male)
        assertTrue(model.canAddSpouse)
        model.addDependent(MemberRelation.child, "Moussa", "Fall", yearsAgo(5), Gender.male)
        assertEquals(listOf("m1", "m2", "m3"), model.members.map { it.ref })
        model.next()
        assertEquals(Step.questionnaire, model.step)
        assertEquals(4, model.questionnairePageCount) // 3 beneficiaries + general questions

        // Principal: "Oui" to Cœur needs at least one affection.
        model.answerPage(overrides = mapOf("coeur" to "true"))
        assertFalse(model.canContinue)
        model.toggleItem("m1", model.questionnaire!!.sections.flatMap { it.questions }.first { it.id == "coeur" }, "hypertension")
        assertTrue(model.canContinue)
        model.next()
        assertEquals(1, model.questionnairePage)
        // Spouse (male): no gynaecology / pregnancy questions.
        assertTrue(model.sections(model.questionnaireMember!!).flatMap { it.questions }.none { it.id == "grossesse" })
        model.answerPage()
        model.next()
        // Child (5): no profession, no tobacco.
        assertTrue(model.sections(model.questionnaireMember!!).flatMap { it.questions }.none { it.id == "profession" || it.id == "tabac" })
        model.answerPage()
        model.next()
        assertNull(model.questionnaireMember)
        model.answerPage()
        model.next()
        assertEquals(Step.documents, model.step)

        // Documents per beneficiary.
        // Attachments are optional: the step is already complete; the photo and ID are still uploaded.
        assertTrue(model.documentsComplete)
        assertTrue(model.members.all { member -> model.requiredDocuments(member).none { it.required } })
        for (member in model.members) {
            for (required in model.requiredDocuments(member).filter { it.kind != "vaccination" }) model.uploadDocument(member.ref, required.kind, photo)
        }
        assertNull(model.error)
        assertTrue(model.documentsComplete)
        model.next()
        assertEquals(Step.estimate, model.step)

        val estimate = model.application!!.estimate!!
        assertEquals(listOf(25, 0, 0), estimate.members.map { it.surchargeRate })
        assertEquals(listOf("Questionnaire médical (cas 3)"), estimate.members[0].surcharges.map { it.label })
        assertEquals(95_000L + 23_750L + 76_000L + 33_500L, estimate.totalPremium)
        assertEquals(SubscriptionEngine.Decision.surcharge, estimate.decision)
        assertTrue(model.application!!.canSubmit)
        model.next()
        assertEquals(Step.declaration, model.step)
        assertFalse(model.canContinue)
        model.acceptedDeclaration = true
        model.next()
        // No medical review needed: approved at submission (server `autoApprove`) → straight to payment.
        assertEquals(Step.payment, model.step)
        assertEquals(Application.Status.approved, model.application?.status?.code)
        assertNotNull(model.payment)

        // Reopening the flow resumes at the payment step.
        val resumed = SubscriptionViewModel(env, backgroundScope)
        resumed.load()
        assertEquals(Step.payment, resumed.step)
        val approved = resumed.application!!
        assertEquals(Application.Status.approved, approved.status.code)
        assertTrue(approved.estimate!!.isFinal)
        val policy = approved.policy!!
        assertEquals("pending_payment", policy.status.code)
        assertEquals(estimate.totalPremium, policy.amountDue)
        assertEquals("n***@example.com", policy.paymentLinkSentTo)

        // Payment with Wave → activation: member numbers, card for every beneficiary, dependants, invoice, notification.
        val payment = resumed.payment!!
        payment.pollIntervalMillis = 1
        payment.loadMethods()
        payment.selectedMethod = "wave"
        payment.pay()
        assertTrue(payment.succeeded)
        resumed.paymentSucceeded()
        assertEquals(Step.paid, resumed.step)
        assertEquals(Application.Status.active, resumed.application?.status?.code)

        val me = env.session.user!!
        assertTrue(me.hasActivePolicy)
        assertTrue(me.memberNumber.orEmpty().matches(Regex("ASP-\\d{6}")))
        assertTrue("card.view" in me.permissions)
        val card = env.api.card()
        assertEquals(3, card.beneficiaries.size)
        assertEquals(3, card.beneficiaries.map { it.memberNumber }.toSet().size)
        assertTrue(card.beneficiaries.all { it.policyNumber == policy.number })
        assertEquals(2, env.api.dependents().dependents.size)
        val dashboard = env.api.dashboard()
        assertEquals(policy.number, dashboard.policy?.number)
        assertEquals(me.memberNumber, dashboard.memberNumber)
        val titles = env.api.notifications().notifications.map { it.title }
        assertTrue(titles.containsAll(listOf("Contrat activé", "Demande acceptée", "Demande reçue")))

        // The member set of the server (`subPermissions`), without subscription.create…
        assertEquals(
            setOf("policy.view", "card.view", "claims.view", "claims.create", "family.view", "vault.view", "vault.manage", "payments.view", "profile.edit"),
            me.permissions.toSet(),
        )
        // …and Home still reads the active application for the "Votre adhésion" card (member number, card, invoice).
        val home = ApplicationStatusModel(env)
        home.load()
        assertTrue(home.loaded)
        assertEquals(Application.Status.active, home.application?.status?.code)
        assertEquals(policy.id, home.application?.policy?.id)
    }

    @Test fun spouseLimitComesFromTheServer() = runTest {
        assertEquals(4, SubscriptionViewModel(mockEnvironment(), backgroundScope).also { it.load() }.maxSpouses) // fixture

        // Staff lowered it to 2 in the back office (`rules.maxSpouses` of GET subscription/questionnaire).
        fun withMaxSpouses(value: Int?) = mockEnvironment { server ->
            object : HttpTransport {
                override suspend fun send(request: HttpRequest): HttpResponse {
                    val response = server.send(request)
                    if (!request.url.endsWith("subscription/questionnaire")) return response
                    val body = response.body.decodeToString().replace("\"maxSpouses\":4", if (value == null) "\"x\":0" else "\"maxSpouses\":$value")
                    return response.copy(body = body.toByteArray())
                }
            }
        }
        val model = SubscriptionViewModel(withMaxSpouses(2), backgroundScope)
        model.load()
        assertEquals(2, model.maxSpouses)
        model.addDependent(MemberRelation.spouse, "Awa", "Fall", yearsAgo(40), Gender.female)
        assertTrue(model.canAddSpouse)
        model.addDependent(MemberRelation.spouse, "Fatou", "Fall", yearsAgo(38), Gender.female)
        assertFalse(model.canAddSpouse)
        model.addDependent(MemberRelation.spouse, "Aminata", "Fall", yearsAgo(35), Gender.female)
        assertEquals(2, model.spouseCount)

        // An older server without the setting: fallback 4.
        val old = SubscriptionViewModel(withMaxSpouses(null), backgroundScope)
        old.load()
        assertEquals(SubscriptionViewModel.DEFAULT_MAX_SPOUSES, old.maxSpouses)
    }

    @Test fun requiredDocumentsBlockContinuerUntilProvided() = runTest {
        val env = mockEnvironment("documentRules" to """{"photo":{"required":true},"vaccins":{"required":true}}""")
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount("strict@example.com")
        model.next()
        model.next() // formula
        model.next() // the applicant alone
        // The vaccination attachment is required: the page is complete only once the file is joined.
        model.answerPage()
        assertFalse(model.canContinue)
        assertEquals(listOf("vaccins"), model.currentPageMissing.map { it.id })
        model.uploadDocument("m1", "vaccination", photo)
        assertNull(model.error)
        assertTrue(model.canContinue)
        model.next()
        model.answerPage()
        model.next()
        assertEquals(Step.documents, model.step)
        // The photo is required: Continuer is blocked and the hint lists it.
        assertFalse(model.documentsComplete)
        assertFalse(model.canContinue)
        assertEquals(1, model.missingDocuments.size)
        assertTrue(model.missingDocuments.single().startsWith("Photo"))
        model.uploadDocument("m1", "photo", photo)
        assertTrue(model.documentsComplete)
        assertTrue(model.canContinue)
    }

    @Test fun caseSetToReviewWaitsForTheInsurer() = runTest {
        val env = mockEnvironment("medicalCases" to """{"3":{"action":"review"}}""", "payBeforeReview" to "false")
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount("case3@example.com")
        model.next()
        model.next()
        model.next()
        model.answerPage(overrides = mapOf("coeur" to "true"), items = mapOf("coeur" to "hypertension"))
        model.next()
        model.answerPage()
        model.next()
        model.next() // documents (optional)
        assertEquals(SubscriptionEngine.Decision.review, model.application!!.estimate!!.decision)
        model.next()
        model.acceptedDeclaration = true
        model.next()
        assertEquals(Step.submitted, model.step) // not straight to payment
        assertEquals(Application.Status.submitted, model.application?.status?.code)
    }

    /** A review submission (an affection outside the matrix) up to "Envoyer", with the insurer's `payBeforeReview`. */
    private suspend fun TestScope.submitForReview(email: String, vararg settings: Pair<String, String>): Pair<AppEnvironment, SubscriptionViewModel> {
        val env = mockEnvironment(*settings)
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount(email)
        model.next()
        model.next()
        model.next()
        model.answerPage(overrides = mapOf("autres" to "true"), items = mapOf("autres" to "maladie_non_listee"))
        model.next()
        model.answerPage()
        model.next()
        model.next() // documents
        assertEquals(SubscriptionEngine.Decision.review, model.application!!.estimate!!.decision)
        model.next()
        model.acceptedDeclaration = true
        model.next()
        return env to model
    }

    private suspend fun PaymentViewModel.payWithWave() {
        pollIntervalMillis = 1
        loadMethods()
        selectedMethod = "wave"
        pay()
        assertTrue(succeeded)
    }

    @Test fun reviewSubmissionIsPaidAtOnceAndHeld() = runTest {
        val (env, model) = submitForReview("held@example.com")
        // Straight to payment on the provisional contract (the policy stays null until the decision).
        assertEquals(Step.payment, model.step)
        val application = model.application!!
        assertEquals(Application.Status.submitted, application.status.code)
        assertNull(application.policy)
        val total = application.estimate!!.totalPremium
        val payment = model.payment!!
        assertEquals(application.payment!!.policyId, payment.policyId)
        assertEquals(total, payment.amount)
        payment.payWithWave()
        model.paymentSucceeded()
        // Held: still under review, the confirmation and the held amount are shown.
        assertEquals(Step.submitted, model.step)
        assertTrue(model.paymentHeld)
        val held = model.application!!
        assertEquals(Application.Status.submitted, held.status.code)
        assertEquals(total, held.payment!!.held!!.amount)
        assertFalse(held.payment!!.canPayNow)
        assertFalse(held.canPayBeforeDecision)
        assertTrue(held.message!!.text.startsWith("Paiement de "))
        assertEquals("Souscription — paiement mis en attente", env.api.payments().first().purposeLabel)
        // A second payment while one is held: 409 `already_paid`, checked before the phone (server order).
        try {
            env.api.createPayment(PaymentCreateRequest(policyId = application.payment!!.policyId!!, method = "wave", phone = null, purpose = "subscription", returnURL = "x"))
            fail("expected 409")
        } catch (e: APIError) {
            assertEquals(409, (e as APIError.Server).status)
            assertEquals("Ce contrat est déjà payé.", e.userMessage)
        }

        // The insurer approves the same total: the contract is active at once.
        lastMockServer.staffDecision(held.number!!, approve = true)
        val active = env.api.currentApplication()!!
        assertEquals(Application.Status.active, active.status.code)
        assertNull(active.payment!!.held)
        assertNull(active.payment!!.refund)
        assertTrue(env.api.me().hasActivePolicy)
    }

    @Test fun payLaterReturnsToTheStatusScreenWithPayNow() = runTest {
        val (env, model) = submitForReview("later@example.com")
        assertEquals(Step.payment, model.step)
        // An invalid phone is refused (422) only once the contract is payable.
        try {
            env.api.createPayment(PaymentCreateRequest(policyId = model.payment!!.policyId, method = "wave", phone = null, purpose = "subscription", returnURL = "x"))
            fail("expected 422")
        } catch (e: APIError) {
            assertEquals(422, (e as APIError.Server).status)
        }
        model.payLater()
        assertEquals(Step.submitted, model.step)
        assertFalse(model.paymentHeld)
        assertTrue(model.application!!.canPayBeforeDecision)
        // Back later (Home "Payer maintenant"): the payment step again, for the same amount.
        model.payNow()
        assertEquals(Step.payment, model.step)
        assertEquals(model.application!!.payment!!.amountDue, model.payment!!.amount)
    }

    @Test fun lowerAcceptedPremiumActivatesAndRefundsTheDifference() = runTest {
        val (env, model) = submitForReview("lower@example.com")
        val total = model.application!!.estimate!!.totalPremium
        model.payment!!.payWithWave()
        model.paymentSucceeded()
        lastMockServer.staffDecision(model.application!!.number!!, approve = true, acceptedTotal = total - 20_000)
        val active = env.api.currentApplication()!!
        assertEquals(Application.Status.active, active.status.code)
        assertEquals(20_000L, active.payment!!.refund!!.amount)
        assertFalse(active.payment!!.refund!!.isRefunded)
    }

    @Test fun higherAcceptedPremiumLeavesATopUp() = runTest {
        val (env, model) = submitForReview("topup@example.com")
        val total = model.application!!.estimate!!.totalPremium
        model.payment!!.payWithWave()
        model.paymentSucceeded()
        lastMockServer.staffDecision(model.application!!.number!!, approve = true, acceptedTotal = total + 30_000)

        val resumed = SubscriptionViewModel(env, backgroundScope)
        resumed.load()
        val approved = resumed.application!!
        assertEquals(Application.Status.approved, approved.status.code)
        assertEquals(30_000L, approved.payment!!.topUpDue)
        assertEquals(total, approved.payment!!.held!!.amount)
        assertTrue(approved.payment!!.canPayNow)
        assertEquals(30_000L, approved.policy!!.amountDue)
        assertEquals(Step.payment, resumed.step)
        assertEquals(30_000L, resumed.payment!!.amount)
        resumed.payment!!.payWithWave()
        resumed.paymentSucceeded()
        assertEquals(Step.paid, resumed.step)
        assertEquals(Application.Status.active, resumed.application?.status?.code)
    }

    @Test fun refusalOrCancellationAfterPayingOwesARefund() = runTest {
        val (env, model) = submitForReview("refund@example.com")
        val total = model.application!!.estimate!!.totalPremium
        model.payment!!.payWithWave()
        model.paymentSucceeded()
        lastMockServer.staffDecision(model.application!!.number!!, approve = false)
        val rejected = env.api.currentApplication()!!
        assertEquals(Application.Status.rejected, rejected.status.code)
        assertEquals(total, rejected.payment!!.refund!!.amount)
        assertEquals("due", rejected.payment!!.refund!!.status.code)
        lastMockServer.staffRefunded(rejected.number!!)
        val refunded = env.api.currentApplication()!!.payment!!.refund!!
        assertTrue(refunded.isRefunded)
        assertNotNull(refunded.refundedAt)

        // Cancelled by the applicant after paying: the cancelled application is still returned with the refund owed.
        val (env2, model2) = submitForReview("cancel@example.com")
        model2.payment!!.payWithWave()
        model2.paymentSucceeded()
        model2.cancelApplication()
        val cancelled = env2.api.currentApplication()!!
        assertEquals(Application.Status.cancelled, cancelled.status.code)
        assertEquals("due", cancelled.payment!!.refund!!.status.code)
        // Home shows it (the refund line) rather than hiding the application.
        val home = ApplicationStatusModel(env2)
        home.load()
        assertEquals(Application.Status.cancelled, home.application?.status?.code)
    }

    @Test fun reviewDecisionIsNotAutoApproved() = runTest {
        // Without the insurer's `payBeforeReview`: "Demande envoyée", nothing to pay before the decision.
        val env = mockEnvironment("payBeforeReview" to "false")
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount("review@example.com")
        model.next()
        model.next() // formula (Sérénité)
        model.next() // beneficiaries: the applicant alone
        model.answerPage(overrides = mapOf("autres" to "true"), items = mapOf("autres" to "maladie_non_listee"))
        model.next()
        model.answerPage()
        model.next()
        for (required in model.requiredDocuments(model.principal!!).filter { it.required }) model.uploadDocument("m1", required.kind, photo)
        model.next()
        assertEquals(SubscriptionEngine.Decision.review, model.application!!.estimate!!.decision)
        model.next()
        model.acceptedDeclaration = true
        model.next()
        assertEquals(Application.Status.submitted, model.application?.status?.code)
        assertEquals(Step.submitted, model.step) // "Demande envoyée"
        assertNull(model.application?.policy)

        val resumed = SubscriptionViewModel(env, backgroundScope)
        resumed.load()
        assertEquals(Step.submitted, resumed.step)
        assertEquals(Application.Status.submitted, resumed.application?.status?.code)
        assertNull(resumed.application?.policy)
        assertFalse(resumed.application!!.payment!!.canPayNow)
        assertFalse(resumed.canPayNow)
    }

    @Test fun draftResumesWhereLeftAndCanBeCancelledThenRestarted() = runTest {
        val env = mockEnvironment()
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount("resume@example.com")
        model.next()
        model.next() // formula (Sérénité, 6 dependants max)
        model.addDependent(MemberRelation.child, "Awa", "Fall", yearsAgo(4), Gender.female)
        model.addDependent(MemberRelation.child, "Modou", "Fall", yearsAgo(7), Gender.male)
        model.next()
        model.answerPage()
        model.next() // principal's page saved

        // Reopening the flow resumes at the first incomplete questionnaire page (the first child).
        val reopened = SubscriptionViewModel(env, backgroundScope)
        reopened.load()
        assertEquals(Step.questionnaire, reopened.step)
        assertEquals(1, reopened.questionnairePage)
        assertEquals(listOf("m1", "m2", "m3"), reopened.members.map { it.ref })
        assertEquals("false", reopened.answer("m1", "tabac")?.value)

        // A formula with fewer dependants trims the extra beneficiaries; removing one drops its documents.
        reopened.select(reopened.products.first { it.id == "frm_1" }.copy(maxDependents = 1))
        assertEquals(listOf("m1", "m2"), reopened.members.map { it.ref })
        reopened.select(reopened.products.first { it.id == "frm_2" })
        reopened.back() // principal's page
        reopened.back() // beneficiaries
        assertEquals(Step.beneficiaries, reopened.step)
        reopened.next()
        reopened.uploadDocument("m2", "photo", photo)
        assertNotNull(reopened.document("m2", "photo"))
        reopened.removeMember("m2")
        assertNull(reopened.document("m2", "photo"))
        assertTrue(reopened.saveDraft())
        assertTrue(reopened.application!!.documents.none { it.memberRef == "m2" })

        // Cancelling from the flow closes it; "Nouvelle demande" starts a fresh draft at the formula step.
        val flow = SubscriptionViewModel(env, backgroundScope)
        flow.load()
        flow.cancelApplication()
        assertNull(flow.error)
        assertEquals(Step.closed, flow.step)
        assertEquals(Application.Status.cancelled, flow.application?.status?.code)
        flow.startNewApplication()
        assertEquals(Step.formula, flow.step)
        assertNull(flow.application)
        assertEquals(listOf("m1"), flow.members.map { it.ref })
        flow.next()
        assertEquals(Step.beneficiaries, flow.step)
        assertEquals(Application.Status.draft, flow.application?.status?.code)
    }

    @Test fun savingASubmittedApplicationReloadsItsState() = runTest {
        val env = mockEnvironment()
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount("stale@example.com")
        model.next()
        model.next()
        model.next()
        model.answerPage()
        model.next()
        model.answerPage()
        model.next()
        for (required in model.requiredDocuments(model.principal!!).filter { it.required }) model.uploadDocument("m1", required.kind, photo)
        model.next()
        // Submitted from another device meanwhile.
        env.api.submitApplication("DECL-2026-11")
        model.back() // documents
        assertFalse(model.saveDraft())
        assertEquals(409, (model.error as APIError.Server).status)
        assertEquals(Step.payment, model.step) // approved at submission (autoApprove) → pay
        assertEquals(Application.Status.approved, model.application?.status?.code)
    }

    @Test fun backendRulesForRegistrationSubmissionAndLegacyEndpoints() = runTest {
        val env = mockEnvironment()
        val api = env.api
        val valid = RegisterRequest("Awa", "Sow", yearsAgo(30), Gender.female, "awa.sow@example.com", "+221771112233", null, null, "assur1234", "CGU-2026-01")
        try {
            api.register(valid.copy(email = "awa", password = "court", phone = "123"))
            fail("expected 422")
        } catch (e: APIError) {
            assertEquals(setOf("email", "password", "phone"), e.fieldErrors.keys)
        }
        env.session.didAuthenticate(api.register(valid))
        try {
            api.register(valid.copy(email = "AWA.SOW@example.com"))
            fail("expected 409")
        } catch (e: APIError) {
            assertEquals("email_taken", (e as APIError.Server).code)
        }
        // Login with the e-mail address.
        assertEquals("awa.sow@example.com", api.login(sn.assurplus.app.core.model.LoginRequest(identifier = "Awa.Sow@example.com", password = "assur1234")).user.email)

        // Legacy instant subscription answers 410 app_update_required.
        try {
            api.client.sendRaw(Endpoint.json(HttpMethod.POST, "quotes", mapOf("productId" to "frm_1")))
            fail("expected 410")
        } catch (e: APIError) {
            assertEquals(410, (e as APIError.Server).status)
            assertEquals("app_update_required", e.code)
        }

        assertNull(api.currentApplication())
        val principal = ApplicationMember("m1", MemberRelation.principal, "Awa", "Sow", yearsAgo(30), Gender.female)
        val draft = api.saveApplication(ApplicationUpdate("frm_1", null, null, listOf(principal), emptyList()))
        assertTrue(draft.canEdit)
        assertFalse(draft.canSubmit)
        assertTrue(draft.missing.isNotEmpty())
        assertEquals(listOf("photo", "identity", "vaccination"), draft.requiredDocuments.map { it.kind })
        try {
            api.submitApplication("DECL-2026-11")
            fail("expected 422")
        } catch (e: APIError) {
            assertEquals("incomplete", (e as APIError.Server).code)
            assertTrue(e.fieldErrors["missing"].orEmpty().contains("Questionnaire de Awa"))
        }
        // More spouses than the limit are refused (polygamous households may declare up to `rules.maxSpouses`).
        try {
            val spouse = ApplicationMember("m2", MemberRelation.spouse, "A", "B", yearsAgo(30), Gender.female)
            val spouses = (0..subscriptionFixture.questionnaire.rules!!.maxSpouses!!).map { spouse.copy(ref = "m${it + 2}") }
            api.saveApplication(ApplicationUpdate("frm_1", null, null, listOf(principal) + spouses, emptyList()))
            fail("expected 422")
        } catch (e: APIError) {
            assertNotNull(e.fieldErrors["members"])
        }
        val cancelled = api.cancelApplication()
        assertEquals(Application.Status.cancelled, cancelled.status.code)
        assertNull(api.currentApplication())
    }

    /** Registration succeeded but the next read failed (signal lost): no second `POST auth/register` (409 email_taken). */
    @Test fun accountStepIsIdempotentWhenTheResumeReadFails() = runTest {
        var failNextRead = true
        val registrations = mutableListOf<String>()
        val env = mockEnvironment { server ->
            object : HttpTransport {
                override suspend fun send(request: HttpRequest): HttpResponse {
                    if (request.method == "POST" && request.url.endsWith("/auth/register")) registrations += request.url
                    if (failNextRead && request.method == "GET" && request.url.endsWith("/subscription/application") && registrations.isNotEmpty()) {
                        failNextRead = false
                        throw IOException("network lost")
                    }
                    return server.send(request)
                }
            }
        }
        val model = SubscriptionViewModel(env, backgroundScope)
        model.load()
        model.fillAccount("awa.flaky@example.com")
        model.next()
        assertNull(model.error)
        assertNotNull(env.session.user)
        assertEquals(Step.formula, model.step)
        assertEquals(1, registrations.size)
        assertEquals(listOf("m1"), model.members.map { it.ref })

        // The draft is created by the next save.
        model.next()
        assertNull(model.error)
        assertEquals(Step.beneficiaries, model.step)
        assertEquals(Application.Status.draft, model.application?.status?.code)
        assertEquals(1, registrations.size)
    }

    /** Company-plan members (no online subscription: 501 `not_available`) are not asked again on every Home refresh. */
    @Test fun homeReadsTheApplicationOnlyForOnlineSubscribers() = runTest {
        var reads = 0
        val env = mockEnvironment { server ->
            object : HttpTransport {
                override suspend fun send(request: HttpRequest): HttpResponse {
                    if (request.method == "GET" && request.url.endsWith("/subscription/application")) {
                        reads += 1
                        return HttpResponse(501, """{"error":{"code":"not_available","message":"Indisponible.","fields":{}}}""".toByteArray())
                    }
                    return server.send(request)
                }
            }
        }
        // Without an account: nothing is read.
        val signedOut = ApplicationStatusModel(env)
        signedOut.load()
        assertTrue(signedOut.loaded)
        assertEquals(0, reads)

        // Company-plan dependant (active cover, no subscription.create): read once, then remembered as unavailable.
        env.session.didAuthenticate(env.api.login(sn.assurplus.app.core.model.LoginRequest(identifier = "+221770000002", password = "assur1234")))
        val home = ApplicationStatusModel(env)
        home.load()
        home.load()
        assertNull(home.application)
        assertTrue(home.loaded)
        assertEquals(1, reads)
    }

    @Test fun errorFieldsMayBeListsOrEmptyArrays() = runTest {
        val transport = object : HttpTransport {
            var body = ""
            override suspend fun send(request: sn.assurplus.app.core.network.HttpRequest) = HttpResponse(422, body.toByteArray())
        }
        val client = APIClient("https://api.test/v1", transport, InMemoryTokenStore())
        transport.body = """{"error":{"code":"incomplete","message":"Incomplète.","fields":{"missing":["A","B"]}}}"""
        try {
            client.sendRaw(Endpoint(HttpMethod.POST, "subscription/application/submit", requiresAuth = false))
            fail("expected error")
        } catch (e: APIError) {
            assertEquals("Incomplète.", e.userMessage)
            assertEquals("A\nB", e.fieldErrors["missing"])
        }
        transport.body = """{"error":{"code":"invalid_request","message":"Invalide.","fields":[]}}"""
        try {
            client.sendRaw(Endpoint(HttpMethod.POST, "auth/register", requiresAuth = false))
            fail("expected error")
        } catch (e: APIError) {
            assertEquals("Invalide.", e.userMessage)
            assertTrue(e.fieldErrors.isEmpty())
        }
    }
}
