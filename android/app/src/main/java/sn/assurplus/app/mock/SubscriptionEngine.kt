package sn.assurplus.app.mock

import kotlinx.serialization.Serializable
import sn.assurplus.app.core.model.ApplicationMember
import sn.assurplus.app.core.model.Estimate
import sn.assurplus.app.core.model.Guarantee
import sn.assurplus.app.core.model.LocalDay
import sn.assurplus.app.core.model.MemberRelation
import sn.assurplus.app.core.model.Message
import sn.assurplus.app.core.model.Option
import sn.assurplus.app.core.model.Product
import sn.assurplus.app.core.model.QuestionKind
import sn.assurplus.app.core.model.SubscriptionAnswer
import sn.assurplus.app.core.model.SubscriptionQuestionnaire
import sn.assurplus.app.core.model.SubscriptionRules
import kotlin.math.roundToLong

/**
 * Shape of `assets/mock/mock-subscription.json` (shared with iOS): the public questionnaire, a SAMPLE matrix
 * (not the insurer's rates), the provisional formulas and the settings.
 */
@Serializable
data class MockSubscriptionFixture(
    val questionnaire: SubscriptionQuestionnaire,
    val matrix: Matrix,
    val formulas: List<Formula>,
    val settings: Settings,
) {
    @Serializable
    data class Matrix(
        val version: String,
        val rules: Rules = Rules(),
        val families: Map<String, String> = emptyMap(),
        val items: Map<String, Item> = emptyMap(),
    ) {
        @Serializable
        data class Rules(val maxSurchargedFamilies: Int = 2)

        /** One scored item: level 2 allowed, level-3 rate, exclusion (level 4) or rate to define. */
        @Serializable
        data class Item(
            val family: String,
            val level3Rate: Int? = null,
            val level2Allowed: Boolean = false,
            val exclusion: Boolean = false,
            val toDefine: Boolean = false,
            val label: String? = null,
        )
    }

    @Serializable
    data class Formula(
        val id: String,
        val code: String,
        val name: String,
        val tagline: String? = null,
        val description: String? = null,
        val coverageRate: Int,
        val territorialities: List<Option> = emptyList(),
        val annualLimit: Long? = null,
        val feesAmount: Long = 0,
        val maxDependents: Int = 0,
        val highlight: Boolean = false,
        val provisional: Boolean = false,
        val guarantees: List<Guarantee> = emptyList(),
        val prices: List<Product.PriceRow> = emptyList(),
    )

    @Serializable
    data class Settings(
        val ageRules: AgeRules,
        val memberNumberPrefix: String = "ASP",
        val maxSurchargedFamilies: Int = 2,
        /** Spouses allowed per application (staff setting). */
        val maxSpouses: Int = 4,
        /** Age of majority: adult documents and questions (staff setting). */
        val adultAge: Int = 18,
        /** Action per medical case "1"…"4" (staff setting): none | surcharge (rate) | review | refuse. */
        val medicalCases: Map<String, MedicalCase> = mapOf(
            "1" to MedicalCase("none"), "2" to MedicalCase("none"), "3" to MedicalCase("surcharge", 25), "4" to MedicalCase("refuse"),
        ),
        /** Biometric thresholds (staff setting); only `review` levels change the decision. */
        val biometrics: Biometrics = Biometrics(),
        /** `required` per document kind, and per attachment question id (staff setting). */
        val documentRules: Map<String, DocumentRule> = emptyMap(),
        /** An application that needs no medical review is approved at submission (server setting `autoApprove`). */
        val autoApprove: Boolean = true,
        /** An application under review can be paid at once; the payment is held until the decision (staff setting). */
        val payBeforeReview: Boolean = false,
    )

    @Serializable
    data class MedicalCase(val action: String, val rate: Int? = null)

    @Serializable
    data class Biometrics(val bmi: Bmi = Bmi(), val bloodPressure: BloodPressure = BloodPressure())

    @Serializable
    data class Bmi(val underweight: Double = 18.5, val overweight: Double = 25.0, val obese: Double = 30.0, val review: Double = 40.0)

    /** [systolic, diastolic] thresholds. */
    @Serializable
    data class BloodPressure(val high: List<Int> = listOf(140, 90), val veryHigh: List<Int> = listOf(160, 100), val review: List<Int> = listOf(180, 110))

    @Serializable
    data class DocumentRule(val required: Boolean = false)

    @Serializable
    data class AgeRules(
        val maxSubscriptionAge: Int,
        val maxRenewalAge: Int,
        val surchargeFromAge: Int,
        val surchargeToAge: Int,
        val surchargeRate: Int,
    )
}

/**
 * In-process port of the server's underwriting engine (DESIGN §2) for the mock flavor and unit tests. It computes
 * the applicant-facing [Estimate]; per-item levels stay inside (they are never sent to the app).
 */
class SubscriptionEngine(val fixture: MockSubscriptionFixture) {
    object Decision {
        const val standard = "standard"
        const val surcharge = "surcharge"
        const val review = "review"
        const val ineligible = "ineligible"
    }

    data class MemberAssessment(val estimate: Estimate.Member, val needsReview: Boolean)

    /** Lifestyle and history are not pathology families: they do not count in the "2 families" limit. */
    private val nonPathologyFamilies = setOf("lifestyle", "history")

    /** Short labels of the lifestyle / history items for the estimate lines. */
    private val itemLabels = mapOf(
        "tabac" to "Tabac", "alcool" to "Alcool", "hospitalisation" to "Hospitalisation", "operation" to "Opération chirurgicale",
    )

    /**
     * `GET subscription/questionnaire` as the server builds it: the staff settings fill in the age of majority, the
     * spouse limit and whether each document / attachment question is required.
     */
    val questionnaire: SubscriptionQuestionnaire by lazy {
        val settings = fixture.settings
        val base = fixture.questionnaire
        fun required(key: String?, current: Boolean) = key?.let { settings.documentRules[it]?.required } ?: current
        base.copy(
            adultAge = settings.adultAge,
            rules = base.rules?.copy(maxSpouses = settings.maxSpouses),
            sections = base.sections.map { section ->
                section.copy(questions = section.questions.map { q ->
                    if (q.kind == QuestionKind.document) q.copy(required = required(q.id, q.required)) else q
                })
            },
            documents = base.documents.map { it.copy(required = required(it.kind, it.required)) },
        )
    }

    /** Spouses allowed per application: the staff setting, as the server. */
    val maxSpouses: Int get() = fixture.settings.maxSpouses

    fun formula(id: String?): MockSubscriptionFixture.Formula? = fixture.formulas.firstOrNull { it.id == id }

    /** `GET products`: the formulas as `Product` (§5.2). */
    fun products(): List<Product> = fixture.formulas.map { formula ->
        Product(
            id = formula.id, name = formula.name, tagline = formula.tagline, description = formula.description,
            premiumFrom = formula.prices.filter { it.beneficiary == "principal" }.minOfOrNull { it.amount },
            highlight = formula.highlight, guarantees = formula.guarantees, coverageRates = listOf(formula.coverageRate),
            territorialities = formula.territorialities, exclusions = emptyList(), waitingPeriods = waitingPeriodLabels(),
            deductibleLabel = null, maxDependents = formula.maxDependents, provisional = formula.provisional,
            annualLimit = formula.annualLimit, prices = formula.prices, feesAmount = formula.feesAmount,
        )
    }

    fun waitingPeriodLabels(): List<String> =
        questionnaire.rules?.waitingPeriods.orEmpty().map { "${it.label} : ${it.months} mois" }

    fun assessMember(member: ApplicationMember, formula: MockSubscriptionFixture.Formula, today: LocalDay): MemberAssessment {
        val rules = fixture.settings.ageRules
        val matrix = fixture.matrix
        val age = SubscriptionRules.age(member.birthDate, today)
        val messages = mutableListOf<Message>()
        var review = false
        var eligible = true

        if (age > rules.maxSubscriptionAge) {
            eligible = false
            messages += Message(Message.Level.error, "Limite d'âge de souscription : ${rules.maxSubscriptionAge} ans.")
        }
        val beneficiary = when (member.relation) {
            MemberRelation.principal -> "principal"
            MemberRelation.spouse -> "spouse"
            else -> "child"
        }
        val price = formula.prices.firstOrNull { it.beneficiary == beneficiary && age in it.ageMin..it.ageMax }
        if (price == null) {
            review = true
            messages += Message(Message.Level.warning, "Tarif manquant : tarification par l'assureur.")
        }
        val basePremium = price?.amount ?: 0

        val answers = member.answers.associateBy { it.questionId }
        val applicable = SubscriptionRules.applicableSections(questionnaire, member.gender, age).flatMap { it.questions }
        val exclusions = mutableListOf<String>()
        var medicalReview = false
        // Levels of the items declared "oui" (null = to assess) with their labels; pathology family → (level ≤ 3, highest level-3 rate).
        val levels = mutableListOf(1)
        val labelsByLevel = mutableMapOf<Int, MutableList<String>>()
        val families = linkedMapOf<String, Pair<Int, Int>>()

        fun score(item: MockSubscriptionFixture.Matrix.Item?, label: String) {
            val level = when {
                item == null || item.toDefine -> null
                item.exclusion -> 4
                item.level2Allowed -> 2
                item.level3Rate != null -> 3
                else -> null
            }
            if (level == null) medicalReview = true else { levels += level; labelsByLevel.getOrPut(level) { mutableListOf() } += label }
            if (level == 4) exclusions += label
            if (item == null || item.family in nonPathologyFamilies) return
            val current = families[item.family] ?: (1 to 0)
            families[item.family] = when (level) {
                2 -> maxOf(current.first, 2) to current.second
                3 -> 3 to maxOf(current.second, item.level3Rate ?: 0)
                else -> current
            }
        }

        for (question in applicable) {
            val answer = answers[question.id] ?: continue
            if (answer.value != "true") continue
            when (question.kind) {
                QuestionKind.boolean -> {
                    val item = matrix.items[question.id] ?: continue
                    score(item, item.label ?: itemLabels[question.id] ?: question.label)
                }
                QuestionKind.pathologies -> for (itemId in answer.items.orEmpty()) {
                    val item = matrix.items[itemId]
                    score(item, item?.label ?: question.items.firstOrNull { it.id == itemId }?.label ?: itemId)
                }
                else -> Unit
            }
        }

        // More than N pathology families at level 3 → medical adviser (the surcharge itself is one flat rate).
        val maxFamilies = matrix.rules.maxSurchargedFamilies
        if (families.count { it.value.first == 3 } > maxFamilies) review = true

        // Insurer rule (staff setting `medicalCases`): the medical case is the highest level declared, and its action
        // applies: none, one flat surcharge, review by the insurer, or refusal. (A refused beneficiary whom staff accept
        // keeps the surcharge of the highest lower case set to surcharge: the mock has no staff decision.)
        val case = levels.max()
        val medical = fixture.settings.medicalCases[case.toString()] ?: MockSubscriptionFixture.MedicalCase("none")
        when (medical.action) {
            "refuse" -> if (eligible) {
                eligible = false
                val listed = labelsByLevel[case].orEmpty().distinct().takeIf { it.isNotEmpty() }?.joinToString(", ")?.let { " : $it" }.orEmpty()
                messages += Message(Message.Level.error, "Souscription refusée (questionnaire médical, cas $case)$listed.")
            }
            "review" -> medicalReview = true // reason for staff: "Questionnaire médical (cas N)"
        }

        // Biometrics (adults, informative flags; the staff `review` thresholds go to review).
        val thresholds = fixture.settings.biometrics
        if (age >= questionnaire.adultAge) {
            val height = answers["heightCm"]?.value?.let(SubscriptionRules::number)
            val weight = answers["weightKg"]?.value?.let(SubscriptionRules::number)
            if (height != null && weight != null && height > 0) {
                val bmi = weight / ((height / 100) * (height / 100))
                if (bmi >= thresholds.bmi.review) medicalReview = true
            }
            answers["bloodPressure"]?.value?.let(SubscriptionRules::bloodPressure)?.let { (systolic, diastolic) ->
                val (reviewSystolic, reviewDiastolic) = thresholds.bloodPressure.review
                if (systolic >= reviewSystolic || diastolic >= reviewDiastolic) medicalReview = true
            }
        }
        // Consistency: electrophoresis SS without a declared sickle-cell disease.
        val declaredSickleCell = answers.values.any { it.items.orEmpty().contains("drepanocytose") }
        if (answers["electrophoresis"]?.value == "SS" && !declaredSickleCell) medicalReview = true

        if (medicalReview) review = true

        val surcharges = mutableListOf<Estimate.Surcharge>()
        if (medical.action == "surcharge" && (medical.rate ?: 0) > 0) surcharges += Estimate.Surcharge("Questionnaire médical (cas $case)", medical.rate!!)
        if (age in rules.surchargeFromAge..rules.surchargeToAge) {
            surcharges += Estimate.Surcharge("Âge (${rules.surchargeFromAge}–${rules.surchargeToAge} ans)", rules.surchargeRate)
        }
        // A refused beneficiary is not priced (server: premium 0, no surcharge, no exclusion). The applicant only sees
        // that the insurer will study the file (no item, no matrix value: those are staff checks on the server).
        if (!eligible) {
            surcharges.clear()
            messages.removeAll { it.text.startsWith("Tarif manquant") }
        } else if (review) {
            messages += Message(Message.Level.info, "Étude complémentaire par l'assureur.")
        }
        val rate = surcharges.sumOf { it.rate }
        val surchargeAmount = (basePremium * rate / 100.0).roundToLong()
        return MemberAssessment(
            Estimate.Member(
                ref = member.ref, fullName = member.fullName, relationLabel = relationLabel(member.relation), age = age,
                eligible = eligible, basePremium = basePremium, surchargeRate = rate, surchargeAmount = surchargeAmount,
                premium = if (eligible) basePremium + surchargeAmount else 0, surcharges = surcharges,
                exclusions = if (eligible) exclusions.distinct() else emptyList(), messages = messages,
            ),
            needsReview = review,
        )
    }

    /** Estimate of the whole application and its decision (`ineligible` > `review` > `surcharge` > `standard`). */
    fun estimate(
        formula: MockSubscriptionFixture.Formula,
        members: List<ApplicationMember>,
        today: LocalDay = LocalDay.today(),
        final: Boolean = false,
    ): Estimate {
        val assessments = members.map { assessMember(it, formula, today) }
        val decision = when {
            assessments.any { !it.estimate.eligible } -> Decision.ineligible
            assessments.any { it.needsReview } -> Decision.review
            assessments.any { it.estimate.surchargeRate > 0 || it.estimate.exclusions.isNotEmpty() } -> Decision.surcharge
            else -> Decision.standard
        }
        val fees = listOf(Estimate.Fee("Frais d'adhésion", formula.feesAmount))
        val total = assessments.filter { it.estimate.eligible }.sumOf { it.estimate.premium ?: 0 } + fees.sumOf { it.amount }
        val messages = mutableListOf<Message>()
        if (final) {
            messages += Message(Message.Level.success, "Prime validée par l'assureur.")
        } else {
            messages += Message(Message.Level.info, "Estimation sous réserve de validation par l'assureur.")
            if (formula.provisional) messages += Message(Message.Level.info, "Tarif provisoire : barème en attente de l'assureur.")
            when (decision) {
                Decision.review -> messages += Message(Message.Level.info, "Votre dossier sera étudié par l'assureur avant validation du tarif.")
                // As on the server: generic, the reason is on the beneficiary's card.
                Decision.ineligible -> {
                    val refused = assessments.count { !it.estimate.eligible }
                    messages += Message(
                        Message.Level.error,
                        if (refused > 1) "Souscription suspendue pour $refused bénéficiaires."
                        else "Souscription suspendue pour un des bénéficiaires.",
                    )
                }
            }
        }
        return Estimate(
            isFinal = final, provisionalPricing = formula.provisional, decision = decision,
            eligible = decision != Decision.ineligible, messages = messages, members = assessments.map { it.estimate },
            fees = fees, totalPremium = total, periodLabel = "par an", waitingPeriods = waitingPeriodLabels(),
        )
    }

    /** Required documents per beneficiary, and what is still missing before submission (French, server text). */
    fun missing(
        members: List<ApplicationMember>,
        general: List<SubscriptionAnswer>,
        providedDocuments: Set<Pair<String, String>>,
        today: LocalDay = LocalDay.today(),
    ): List<String> {
        val missing = mutableListOf<String>()
        if (members.none { it.relation == MemberRelation.principal }) missing += "Assuré principal"
        for (member in members) {
            val age = SubscriptionRules.age(member.birthDate, today)
            val answers = member.answers.associateBy { it.questionId }
            SubscriptionRules.incompleteQuestions(questionnaire, member.gender, age, answers)
                .filterNot { it.kind == QuestionKind.document && (member.ref to (it.documentKind ?: "other")) in providedDocuments }
                .forEach { missing += "Questionnaire de ${member.firstName} : ${it.label}" }
        }
        SubscriptionRules.incompleteGeneral(questionnaire, general.associateBy { it.questionId }).forEach {
            missing += "Questions générales : ${it.label}"
        }
        for (member in members) {
            val age = SubscriptionRules.age(member.birthDate, today)
            SubscriptionRules.documentRules(questionnaire, age).filter { it.required }.forEach { rule ->
                if ((member.ref to rule.kind) !in providedDocuments) missing += "${rule.label} — ${member.fullName}"
            }
        }
        return missing
    }

    fun relationLabel(relation: MemberRelation): String = when (relation) {
        MemberRelation.principal -> "Assuré principal"
        MemberRelation.spouse -> "Conjoint(e)"
        MemberRelation.child -> "Enfant"
        MemberRelation.unknown -> "Bénéficiaire"
    }
}
