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
    )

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

    /** Lifestyle and history are not pathology families: their rates add up outside the "2 families" limit. */
    private val nonPathologyFamilies = setOf("lifestyle", "history")

    /** Short labels of the lifestyle / history items for the estimate lines. */
    private val itemLabels = mapOf(
        "tabac" to "Tabac", "alcool" to "Alcool", "hospitalisation" to "Hospitalisation", "operation" to "Opération chirurgicale",
    )

    val questionnaire: SubscriptionQuestionnaire get() = fixture.questionnaire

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
        val surcharges = mutableListOf<Estimate.Surcharge>()
        val exclusions = mutableListOf<String>()
        var medicalReview = false
        // family → (level, highest level-3 rate)
        val families = linkedMapOf<String, Pair<Int, Int>>()

        fun score(item: MockSubscriptionFixture.Matrix.Item, label: String) {
            val current = families[item.family] ?: (1 to 0)
            when {
                item.exclusion -> {
                    exclusions += label
                    families[item.family] = current
                }
                item.toDefine -> medicalReview = true
                item.level2Allowed -> families[item.family] = maxOf(current.first, 2) to current.second
                item.level3Rate != null -> families[item.family] = 3 to maxOf(current.second, item.level3Rate)
                else -> medicalReview = true
            }
        }

        for (question in applicable) {
            val answer = answers[question.id] ?: continue
            if (answer.value != "true") continue
            when (question.kind) {
                QuestionKind.boolean -> {
                    val item = matrix.items[question.id] ?: continue
                    if (item.family in nonPathologyFamilies) {
                        when {
                            item.toDefine || item.level3Rate == null -> medicalReview = true
                            else -> surcharges += Estimate.Surcharge(item.label ?: itemLabels[question.id] ?: question.label, item.level3Rate)
                        }
                    } else {
                        score(item, item.label ?: question.label)
                    }
                }
                QuestionKind.pathologies -> for (itemId in answer.items.orEmpty()) {
                    val item = matrix.items[itemId]
                    val label = question.items.firstOrNull { it.id == itemId }?.label ?: itemId
                    if (item == null) medicalReview = true else score(item, item.label ?: label)
                }
                else -> Unit
            }
        }

        // At most N pathology families carry a surcharge; more than N at level 3 → medical adviser.
        val maxFamilies = matrix.rules.maxSurchargedFamilies
        val surcharged = families.filter { it.value.first == 3 }.entries.sortedByDescending { it.value.second }
        if (surcharged.size > maxFamilies) {
            review = true
            messages += Message(Message.Level.info, "Plus de $maxFamilies familles de pathologies : étude par le médecin-conseil.")
        }
        for ((family, value) in surcharged.take(maxFamilies)) {
            surcharges += Estimate.Surcharge(matrix.families[family] ?: family, value.second)
        }

        // Biometrics (adults, informative flags; alert levels go to review).
        if (age >= questionnaire.adultAge) {
            val height = answers["heightCm"]?.value?.let(SubscriptionRules::number)
            val weight = answers["weightKg"]?.value?.let(SubscriptionRules::number)
            if (height != null && weight != null && height > 0) {
                val bmi = weight / ((height / 100) * (height / 100))
                if (bmi >= 40) medicalReview = true
            }
            answers["bloodPressure"]?.value?.let(SubscriptionRules::bloodPressure)?.let { (systolic, diastolic) ->
                if (systolic >= 180 || diastolic >= 110) medicalReview = true
            }
        }
        // Consistency: electrophoresis SS without a declared sickle-cell disease.
        val declaredSickleCell = answers.values.any { it.items.orEmpty().contains("drepanocytose") }
        if (answers["electrophoresis"]?.value == "SS" && !declaredSickleCell) medicalReview = true

        if (medicalReview) {
            review = true
            messages += Message(Message.Level.info, "Certaines réponses seront étudiées par le médecin-conseil de l'assureur.")
        }

        if (age in rules.surchargeFromAge..rules.surchargeToAge) {
            surcharges += Estimate.Surcharge("Majoration d'âge (${rules.surchargeFromAge}–${rules.surchargeToAge} ans)", rules.surchargeRate)
        }
        val rate = surcharges.sumOf { it.rate }
        val surchargeAmount = (basePremium * rate / 100.0).roundToLong()
        return MemberAssessment(
            Estimate.Member(
                ref = member.ref, fullName = member.fullName, relationLabel = relationLabel(member.relation), age = age,
                eligible = eligible, basePremium = basePremium, surchargeRate = rate, surchargeAmount = surchargeAmount,
                premium = basePremium + surchargeAmount, surcharges = surcharges, exclusions = exclusions, messages = messages,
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
            if (formula.provisional) messages += Message(Message.Level.info, "Tarif provisoire : le barème définitif de l'assureur est en attente.")
            when (decision) {
                Decision.review -> messages += Message(Message.Level.info, "Votre dossier sera étudié par le médecin-conseil de l'assureur.")
                Decision.ineligible -> messages += Message(Message.Level.error, "Un bénéficiaire ne remplit pas les conditions de souscription.")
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
            SubscriptionRules.incompleteQuestions(questionnaire, member.gender, age, answers).forEach {
                missing += "Questionnaire de ${member.firstName} : ${it.label}"
            }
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
        MemberRelation.principal -> "Assuré(e) principal(e)"
        MemberRelation.spouse -> "Conjoint(e)"
        MemberRelation.child -> "Enfant"
        MemberRelation.unknown -> "Bénéficiaire"
    }
}
