package sn.assurplus.app.core.model

import kotlinx.serialization.KSerializer
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import kotlinx.serialization.Transient
import kotlinx.serialization.descriptors.PrimitiveKind
import kotlinx.serialization.descriptors.PrimitiveSerialDescriptor
import kotlinx.serialization.encoding.Decoder
import kotlinx.serialization.encoding.Encoder
import sn.assurplus.app.core.l10n.t
import java.time.Period
import java.util.UUID
import kotlin.math.roundToInt

// Online subscription with underwriting approval — `docs/subscription/DESIGN.md` §5 (normative contract).

@Serializable
data class Option(val code: String, val label: String) {
    val id: String get() = code
}

/** A formula (barème de cotation). Ids are `frm_<id>`. */
@Serializable
data class Product(
    val id: String,
    val name: String,
    val tagline: String? = null,
    val description: String? = null,
    /** Indicative "à partir de" premium in XOF, display only. */
    val premiumFrom: Long? = null,
    val highlight: Boolean? = null,
    val guarantees: List<Guarantee> = emptyList(),
    val coverageRates: List<Int> = emptyList(),
    val territorialities: List<Option> = emptyList(),
    val exclusions: List<String> = emptyList(),
    val waitingPeriods: List<String> = emptyList(),
    val deductibleLabel: String? = null,
    val maxDependents: Int? = null,
    /** Placeholder barème until the insurer's arrives: the app shows "Tarif provisoire". */
    val provisional: Boolean = false,
    val annualLimit: Long? = null,
    val prices: List<PriceRow> = emptyList(),
    val feesAmount: Long = 0,
) {
    /** Annual premium per beneficiary kind (`principal|spouse|child`) and age band, inclusive. */
    @Serializable
    data class PriceRow(val beneficiary: String, val ageMin: Int, val ageMax: Int, val amount: Long)
}

/** Legacy questionnaire (`GET health-questionnaire`), kept for old builds and the shared mock catalog. */
@Serializable
data class HealthQuestionnaire(val version: String, val questions: List<Question>) {
    @Serializable
    data class Question(
        val id: String,
        val label: String,
        val help: String? = null,
        val kind: String,
        val options: List<Option>? = null,
        val required: Boolean,
        val dependsOn: String? = null,
    )
}

// MARK: - Questionnaire (GET subscription/questionnaire, public)

/** `kind` of a question. Unknown kinds sent by a newer server are treated as free text (forward compatibility). */
@Serializable(with = QuestionKindSerializer::class)
enum class QuestionKind(val raw: String) {
    boolean("boolean"), text("text"), number("number"), choice("choice"),
    bloodPressure("blood_pressure"), pathologies("pathologies"),
    /** An attachment for this beneficiary (e.g. the vaccination booklet), uploaded like the documents step. */
    document("document"),
}

object QuestionKindSerializer : KSerializer<QuestionKind> {
    override val descriptor = PrimitiveSerialDescriptor("QuestionKind", PrimitiveKind.STRING)
    override fun serialize(encoder: Encoder, value: QuestionKind) = encoder.encodeString(value.raw)
    override fun deserialize(decoder: Decoder): QuestionKind {
        val raw = decoder.decodeString()
        return QuestionKind.entries.firstOrNull { it.raw == raw } ?: QuestionKind.text
    }
}

@Serializable
data class SubscriptionQuestionnaire(
    val version: String,
    val declaration: Declaration,
    /** Age from which a beneficiary is an adult for the documents rule (`appliesTo`). */
    val adultAge: Int = 18,
    val sections: List<Section> = emptyList(),
    /** Asked once per application (other insurance, former insured, family doctor). */
    val general: List<Question> = emptyList(),
    val documents: List<DocumentRule> = emptyList(),
    val rules: Rules? = null,
) {
    @Serializable
    data class Declaration(val version: String, val text: String)

    @Serializable
    data class Section(val id: String, val title: String, val questions: List<Question> = emptyList())

    @Serializable
    data class Question(
        val id: String,
        val label: String,
        val kind: QuestionKind = QuestionKind.text,
        val required: Boolean = false,
        val help: String? = null,
        val unit: String? = null,
        val min: Double? = null,
        val max: Double? = null,
        /** Applies only from this age (inclusive). */
        val minAge: Int? = null,
        /** Applies only to this sex ("F" / "M"). */
        val sex: String? = null,
        val options: List<Option> = emptyList(),
        /** Affections of a `pathologies` question. */
        val items: List<Item> = emptyList(),
        /** Label of the free-text detail asked when the answer is "Oui". */
        val detailLabel: String? = null,
        /** Kind `document`: the document kind it attaches (e.g. "vaccination"). */
        val documentKind: String? = null,
    )

    @Serializable
    data class Item(val id: String, val label: String)

    @Serializable
    data class DocumentRule(
        val kind: String,
        val label: String,
        /** `all`, `adult` (age ≥ adultAge) or `minor`. */
        val appliesTo: String = "all",
        val required: Boolean = false,
    )

    @Serializable
    data class Rules(
        val maxSubscriptionAge: Int? = null,
        val maxRenewalAge: Int? = null,
        /** Spouses allowed per application (staff setting; polygamous households). */
        val maxSpouses: Int? = null,
        val ageSurcharge: AgeSurcharge? = null,
        val waitingPeriods: List<WaitingPeriod> = emptyList(),
    )

    @Serializable
    data class AgeSurcharge(val fromAge: Int, val toAge: Int, val rate: Int)

    @Serializable
    data class WaitingPeriod(val code: String, val label: String, val months: Int)
}

/**
 * One answer (§5.4). `value` is always a string: "true"/"false", the text, the number, the option code or
 * "sys/dia". `items` only for a `pathologies` question answered "true".
 */
@Serializable
data class SubscriptionAnswer(
    val questionId: String,
    val value: String,
    val items: List<String>? = null,
    val detail: String? = null,
)

/** Applicability and completeness rules of §5.3 / §5.4, shared by the app and the mock server. */
object SubscriptionRules {
    /** As the server's `SubscriptionQuestionnaire::parseBloodPressure`: one decimal per part, "/" or "-" between. */
    private val bloodPressurePattern = Regex("""^\s*(\d{1,3}(?:[.,]\d)?)\s*[/-]\s*(\d{1,3}(?:[.,]\d)?)\s*$""")

    enum class Problem { missing, invalid, itemsMissing }

    /** Age in whole years at the subscription date. */
    fun age(birthDate: LocalDay, today: LocalDay = LocalDay.today()): Int =
        Period.between(birthDate.date, today.date).years.coerceAtLeast(0)

    /** A question applies when `sex` (if set) matches and age ≥ `minAge` (if set). */
    fun applies(question: SubscriptionQuestionnaire.Question, gender: Gender?, age: Int): Boolean {
        question.sex?.let { sex -> if (gender == null || gender.code != sex) return false }
        question.minAge?.let { if (age < it) return false }
        return true
    }

    /** Sections with only the questions that apply to this beneficiary (empty sections dropped). */
    fun applicableSections(questionnaire: SubscriptionQuestionnaire, gender: Gender?, age: Int): List<SubscriptionQuestionnaire.Section> =
        questionnaire.sections.map { section -> section.copy(questions = section.questions.filter { applies(it, gender, age) }) }
            .filter { it.questions.isNotEmpty() }

    fun number(value: String): Double? = value.trim().replace(',', '.').toDoubleOrNull()

    /**
     * Systolic / diastolic in mmHg, or null when the server would drop the answer (same rule as
     * `SubscriptionQuestionnaire::parseBloodPressure`): "12/8" (cmHg) is ×10 only when both parts are below 30,
     * then rounded; a reading is kept only when 50 ≤ systolic ≤ 300, 20 ≤ diastolic ≤ 200 and diastolic < systolic.
     * Mixed units ("180/11", "12/80") are therefore rejected instead of being silently discarded by the server.
     */
    fun bloodPressure(value: String): Pair<Int, Int>? {
        val match = bloodPressurePattern.matchEntire(value) ?: return null
        var systolic = match.groupValues[1].replace(',', '.').toDouble()
        var diastolic = match.groupValues[2].replace(',', '.').toDouble()
        if (systolic < 30 && diastolic < 30) {
            systolic *= 10
            diastolic *= 10
        }
        val sys = systolic.roundToInt()
        val dia = diastolic.roundToInt()
        if (sys !in 50..300 || dia !in 20..200 || dia >= sys) return null
        return sys to dia
    }

    /** Why this answer cannot be sent as is, or null when it is complete and valid. */
    fun problem(question: SubscriptionQuestionnaire.Question, answer: SubscriptionAnswer?): Problem? {
        val value = answer?.value?.trim().orEmpty()
        if (value.isEmpty()) return Problem.missing
        return when (question.kind) {
            QuestionKind.boolean -> if (value == "true" || value == "false") null else Problem.invalid
            QuestionKind.pathologies -> when {
                value != "true" && value != "false" -> Problem.invalid
                value == "true" && answer?.items.isNullOrEmpty() -> Problem.itemsMissing
                else -> null
            }
            QuestionKind.number -> {
                val number = number(value) ?: return Problem.invalid
                if ((question.min != null && number < question.min) || (question.max != null && number > question.max)) Problem.invalid else null
            }
            QuestionKind.bloodPressure -> if (bloodPressure(value) == null) Problem.invalid else null
            QuestionKind.choice -> if (question.options.isEmpty() || question.options.any { it.code == value }) null else Problem.invalid
            QuestionKind.text, QuestionKind.document -> null
        }
    }

    /** Required questions must be answered; an optional question may be left empty but not invalid. */
    fun isComplete(question: SubscriptionQuestionnaire.Question, answer: SubscriptionAnswer?): Boolean =
        when (problem(question, answer)) {
            null -> true
            Problem.missing -> !question.required
            else -> false
        }

    /** Applicable questions of a beneficiary that are not complete yet. */
    fun incompleteQuestions(
        questionnaire: SubscriptionQuestionnaire,
        gender: Gender?,
        age: Int,
        answers: Map<String, SubscriptionAnswer>,
    ): List<SubscriptionQuestionnaire.Question> =
        applicableSections(questionnaire, gender, age).flatMap { it.questions }.filterNot { isComplete(it, answers[it.id]) }

    fun incompleteGeneral(questionnaire: SubscriptionQuestionnaire, answers: Map<String, SubscriptionAnswer>): List<SubscriptionQuestionnaire.Question> =
        questionnaire.general.filterNot { isComplete(it, answers[it.id]) }

    /** Documents asked for a beneficiary of this age (`appliesTo`: all / adult / minor). */
    fun documentRules(questionnaire: SubscriptionQuestionnaire, age: Int): List<SubscriptionQuestionnaire.DocumentRule> =
        questionnaire.documents.filter { rule ->
            when (rule.appliesTo) {
                "adult" -> age >= questionnaire.adultAge
                "minor" -> age < questionnaire.adultAge
                else -> true
            }
        }
}

// MARK: - Application (GET / PUT subscription/application)

/** `principal | spouse | child`; unknown values from a newer server decode to [unknown]. */
@Serializable(with = MemberRelationSerializer::class)
enum class MemberRelation(val raw: String) {
    principal("principal"), spouse("spouse"), child("child"), unknown("unknown");

    val label: String
        get() = when (this) {
            principal -> t("Assuré(e) principal(e)")
            spouse -> t("Conjoint(e)")
            child -> t("Enfant")
            unknown -> t("Bénéficiaire")
        }
}

object MemberRelationSerializer : KSerializer<MemberRelation> {
    override val descriptor = PrimitiveSerialDescriptor("MemberRelation", PrimitiveKind.STRING)
    override fun serialize(encoder: Encoder, value: MemberRelation) = encoder.encodeString(value.raw)
    override fun deserialize(decoder: Decoder): MemberRelation {
        val raw = decoder.decodeString()
        return MemberRelation.entries.firstOrNull { it.raw == raw } ?: MemberRelation.unknown
    }
}

@Serializable
data class ApplicationMember(
    /** Chosen by the client (`m1`, `m2`…), stable, echoed by the server. */
    val ref: String,
    val relation: MemberRelation,
    val firstName: String,
    val lastName: String,
    val birthDate: LocalDay,
    val gender: Gender,
    val answers: List<SubscriptionAnswer> = emptyList(),
) {
    val fullName: String get() = "$firstName $lastName"
}

@Serializable
data class ApplicationDocument(
    val id: String,
    val memberRef: String,
    val kind: String,
    val label: String = "",
    val fileName: String? = null,
    val createdAt: Timestamp? = null,
)

@Serializable
data class RequiredDocument(
    val memberRef: String,
    val kind: String,
    val label: String,
    val required: Boolean = true,
    val provided: Boolean = false,
)

/** The contract created at approval (`pending_payment`), paid with `POST payments`. */
@Serializable
data class ApplicationPolicy(
    val id: String,
    val number: String,
    val amountDue: Long,
    val status: ServerStatus,
    /** Masked e-mail the payment link was sent to. */
    val paymentLinkSentTo: String? = null,
)

/**
 * `Application.payment`: with `payBeforeReview` an application under review can be paid at once; the payment is
 * held until the decision, then completed by a top-up or partly / fully refunded.
 */
@Serializable
data class ApplicationPayment(
    val canPayNow: Boolean = false,
    /** `policyId` for `POST payments` (a provisional contract before the decision). */
    val policyId: String? = null,
    /** Charged now by `POST payments` (0 when nothing can be paid). */
    val amountDue: Long = 0,
    val held: Held? = null,
    /** Still to pay after approval when the accepted premium exceeds the held payment. */
    val topUpDue: Long = 0,
    val refund: Refund? = null,
) {
    @Serializable
    data class Held(val amount: Long, val paidAt: Timestamp? = null)

    /** `status.code`: `due` or `refunded`. */
    @Serializable
    data class Refund(val amount: Long, val status: ServerStatus, val refundedAt: Timestamp? = null) {
        val isRefunded: Boolean get() = status.code == "refunded"
    }
}

@Serializable
data class Application(
    val id: String,
    val number: String? = null,
    /** `draft`, `submitted`, `info_requested`, `approved`, `active`, `rejected`, `cancelled` (codes may grow). */
    val status: ServerStatus,
    val productId: String? = null,
    val productName: String? = null,
    val coverageRate: Int? = null,
    val territoriality: String? = null,
    val members: List<ApplicationMember> = emptyList(),
    val general: List<SubscriptionAnswer> = emptyList(),
    val documents: List<ApplicationDocument> = emptyList(),
    val requiredDocuments: List<RequiredDocument> = emptyList(),
    val missing: List<String> = emptyList(),
    val estimate: Estimate? = null,
    val canEdit: Boolean = false,
    val canSubmit: Boolean = false,
    /** Staff's request for information, the rejection reason or the approval note. */
    val message: Message? = null,
    val submittedAt: Timestamp? = null,
    val decidedAt: Timestamp? = null,
    val policy: ApplicationPolicy? = null,
    /** Payment state (insurer setting `payBeforeReview`); absent on older servers. */
    val payment: ApplicationPayment? = null,
) {
    /** Not paid yet and payable before the insurer's decision (provisional contract). */
    val canPayBeforeDecision: Boolean
        get() = status.code in setOf(Status.submitted, Status.infoRequested) && payment?.canPayNow == true && payment.policyId != null

    object Status {
        const val draft = "draft"
        const val submitted = "submitted"
        const val infoRequested = "info_requested"
        const val approved = "approved"
        const val active = "active"
        const val rejected = "rejected"
        const val cancelled = "cancelled"
    }
}

@Serializable
data class ApplicationEnvelope(val application: Application? = null)

/** Body of `PUT subscription/application` (partial members / answers allowed while drafting). */
@Serializable
data class ApplicationUpdate(
    val productId: String,
    val coverageRate: Int? = null,
    val territoriality: String? = null,
    val members: List<ApplicationMember>,
    val general: List<SubscriptionAnswer>,
)

@Serializable
data class ApplicationDocumentCreate(val memberRef: String, val kind: String, val uploadId: String)

@Serializable
data class ApplicationSubmit(val declarationVersion: String, val acceptedDeclaration: Boolean = true)

// MARK: - Estimate (§5.6) — computed by the server; levels and the matrix are never sent to the app

@Serializable
data class Estimate(
    /** True once staff approved: the estimate becomes the contract premium. */
    @SerialName("final") val isFinal: Boolean = false,
    val provisionalPricing: Boolean = false,
    /** `standard`, `surcharge`, `review`, `ineligible`. */
    val decision: String? = null,
    val eligible: Boolean = true,
    val messages: List<Message> = emptyList(),
    val members: List<Member> = emptyList(),
    val fees: List<Fee> = emptyList(),
    val totalPremium: Long = 0,
    val periodLabel: String = "",
    val waitingPeriods: List<String> = emptyList(),
) {
    @Serializable
    data class Member(
        val ref: String,
        val fullName: String,
        val relationLabel: String = "",
        val age: Int? = null,
        val eligible: Boolean = true,
        val basePremium: Long? = null,
        /** Integer percentage. */
        val surchargeRate: Int = 0,
        val surchargeAmount: Long = 0,
        val premium: Long? = null,
        val surcharges: List<Surcharge> = emptyList(),
        val exclusions: List<String> = emptyList(),
        val messages: List<Message> = emptyList(),
    ) {
        /**
         * False when no price row of the barème matches this beneficiary ("Tarif manquant : tarification par
         * l'assureur"): the server sends `basePremium` 0 (and `premium` 0); null is accepted too. The amounts are
         * then shown as "—" instead of "0 FCFA".
         */
        val hasPrice: Boolean get() = (basePremium ?: 0) > 0
    }

    @Serializable
    data class Surcharge(val label: String, val rate: Int)

    @Serializable
    data class Fee(val label: String, val amount: Long)
}

// MARK: - Beneficiaries outside the subscription flow (family requests)

@Serializable
enum class Relation {
    spouse, child, other;

    val label: String
        get() = when (this) {
            spouse -> t("Conjoint(e)")
            child -> t("Enfant")
            other -> t("Autre ayant droit")
        }
}

/** A person added to a family request (identity, relation, birth date). */
@Serializable
data class QuoteMember(
    val firstName: String,
    val lastName: String,
    val relation: Relation,
    val birthDate: LocalDay,
    val gender: Gender,
    @Transient val id: String = UUID.randomUUID().toString(),
)

/**
 * Servers deployed before the `document` kind send the vaccination question as free text ("attach the booklet…"):
 * show it as the attachment it is meant to be, optional in that legacy case. Otherwise whether a document or an
 * attachment question is required is the server's (staff) setting, used as sent.
 */
fun SubscriptionQuestionnaire.withLegacyAttachments(): SubscriptionQuestionnaire = copy(
    sections = sections.map { section ->
        section.copy(questions = section.questions.map { q ->
            if (q.id == "vaccins" && q.kind == QuestionKind.text) q.copy(kind = QuestionKind.document, documentKind = "vaccination", required = false) else q
        })
    },
)
