package sn.assurplus.app.features.subscription

import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.async
import kotlinx.coroutines.Job
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.launch
import sn.assurplus.app.app.AppEnvironment
import sn.assurplus.app.core.format.PhoneNumber
import sn.assurplus.app.core.l10n.t
import sn.assurplus.app.core.model.Application
import sn.assurplus.app.core.model.ApplicationDocumentCreate
import sn.assurplus.app.core.model.ApplicationMember
import sn.assurplus.app.core.model.ApplicationUpdate
import sn.assurplus.app.core.model.Gender
import sn.assurplus.app.core.model.LegalDocument
import sn.assurplus.app.core.model.LocalDay
import sn.assurplus.app.core.model.Me
import sn.assurplus.app.core.model.Message
import sn.assurplus.app.core.model.MemberRelation
import sn.assurplus.app.core.model.Product
import sn.assurplus.app.core.model.QuestionKind
import sn.assurplus.app.core.model.RegisterRequest
import sn.assurplus.app.core.model.RequiredDocument
import sn.assurplus.app.core.model.SubscriptionAnswer
import sn.assurplus.app.core.model.SubscriptionQuestionnaire
import sn.assurplus.app.core.model.SubscriptionRules
import sn.assurplus.app.core.network.APIError
import sn.assurplus.app.core.upload.UploadFile
import sn.assurplus.app.features.payment.PaymentViewModel
import java.time.LocalDate

/**
 * Online subscription with underwriting approval (DESIGN §1): account → formula → beneficiaries → medical
 * questionnaire per beneficiary → documents → estimate → declaration → submit; then, once the insurer approved,
 * payment of the contract and activation. Drafts are saved with `PUT subscription/application` and resumed from
 * `GET subscription/application`. Premiums, surcharges, exclusions and decisions come from the server only.
 */
class SubscriptionViewModel(private val env: AppEnvironment, private val scope: CoroutineScope) {
    enum class Step {
        account, formula, beneficiaries, questionnaire, documents, estimate, declaration,

        /** Status screens, without the progress bar. */
        submitted, payment, paid, closed;

        val title: String
            get() = when (this) {
                account -> t("Votre compte")
                formula -> t("Formule")
                beneficiaries -> t("Bénéficiaires")
                questionnaire -> t("Questionnaire médical")
                documents -> t("Documents")
                estimate -> t("Estimation")
                declaration -> t("Déclaration")
                submitted -> t("Demande envoyée")
                payment -> t("Paiement")
                paid -> t("Confirmation")
                closed -> t("Votre demande")
            }

        /** Steps of the application form (with a progress bar and "Retour"). */
        val isForm: Boolean get() = this <= declaration
    }

    /** A beneficiary being edited (the principal's birth date / sex may be missing from an older account). */
    data class MemberDraft(
        val ref: String,
        val relation: MemberRelation,
        val firstName: String,
        val lastName: String,
        val birthDate: LocalDay?,
        val gender: Gender?,
    ) {
        val fullName: String get() = "$firstName $lastName"
        val age: Int? get() = birthDate?.let { SubscriptionRules.age(it) }
    }

    /** Fields of the account step (`POST auth/register`). */
    inner class AccountForm {
        var firstName by mutableStateOf("")
        var lastName by mutableStateOf("")
        var birthDate by mutableStateOf(LocalDay.of(LocalDate.now().minusYears(30)))
        var gender by mutableStateOf(Gender.female)
        var email by mutableStateOf("")
        var phone by mutableStateOf("")
        var address by mutableStateOf("")
        var city by mutableStateOf("")
        var password by mutableStateOf("")
        var passwordConfirmation by mutableStateOf("")
        var acceptedCGU by mutableStateOf(false)

        val emailError: String?
            get() = if (email.isEmpty() || isValidEmail(email.trim().lowercase())) null else t("Adresse e-mail invalide.")
        val phoneError: String?
            get() = if (phone.isEmpty() || PhoneNumber.isValid(phone)) null else t("Numéro sénégalais à 9 chiffres attendu.")
        val passwordError: String?
            get() = when {
                password.isEmpty() -> null
                password.length < 8 -> t("8 caractères minimum.")
                passwordConfirmation.isNotEmpty() && password != passwordConfirmation -> t("Les mots de passe ne correspondent pas.")
                else -> null
            }
        val isComplete: Boolean
            get() = firstName.isNotBlank() && lastName.isNotBlank() && isValidEmail(email.trim().lowercase()) &&
                PhoneNumber.isValid(phone) && password.length >= 8 && password == passwordConfirmation && acceptedCGU
    }

    private val api get() = env.api

    /** Signed out at the start: the account is the first step. */
    val includesAccount: Boolean = env.session.user == null

    var step by mutableStateOf(if (includesAccount) Step.account else Step.formula)
        private set
    var products by mutableStateOf<List<Product>>(emptyList())
        private set
    var questionnaire by mutableStateOf<SubscriptionQuestionnaire?>(null)
        private set
    var application by mutableStateOf<Application?>(null)
        private set
    var cgu by mutableStateOf<LegalDocument?>(null)
        private set
    var isLoading by mutableStateOf(false)
        private set
    var isWorking by mutableStateOf(false)
        private set
    var error by mutableStateOf<APIError?>(null)

    val account = AccountForm()

    // Formula and beneficiaries
    var productId by mutableStateOf<String?>(null)
        private set
    var coverageRate by mutableStateOf<Int?>(null)
    var territoriality by mutableStateOf<String?>(null)
    val members = mutableStateListOf<MemberDraft>()

    /** Answers per beneficiary: key "<memberRef>/<questionId>". General questions use the "general" ref. */
    val answers = mutableStateMapOf<String, SubscriptionAnswer>()

    /** Questionnaire page: one per beneficiary, then the general questions. */
    var questionnairePage by mutableStateOf(0)
        private set

    /** Upload progress per "<memberRef>/<kind>". */
    val uploads = mutableStateMapOf<String, Double>()

    var acceptedDeclaration by mutableStateOf(false)
    /** True right after "Envoyer ma demande" (vs. reopening a submitted application). */
    var justSubmitted by mutableStateOf(false)
        private set
    /** A payment made before the decision was received and is held (confirmation on the status screen). */
    var paymentHeld by mutableStateOf(false)
        private set
    var payment by mutableStateOf<PaymentViewModel?>(null)
        private set

    val user: Me? get() = env.session.user
    val product: Product? get() = products.firstOrNull { it.id == productId }
    val estimate get() = application?.estimate

    /** Staff's request for information, shown while the applicant edits the form. */
    val staffMessage: Message?
        get() = application?.takeIf { it.status.code == Application.Status.infoRequested }?.message

    // MARK: Loading and resume

    suspend fun load() {
        if (questionnaire != null && products.isNotEmpty()) return
        isLoading = true
        try {
            coroutineScope {
                val products = async { api.products() }
                val questionnaire = async { api.subscriptionQuestionnaire() }
                val legal = async { if (includesAccount) runCatching { api.legalDocuments() }.getOrDefault(emptyList()) else emptyList() }
                val current = async { if (user != null) api.currentApplication() else null }
                this@SubscriptionViewModel.products = products.await()
                this@SubscriptionViewModel.questionnaire = questionnaire.await()
                cgu = legal.await().firstOrNull { it.id == "cgu" }
                if (user != null) restore(current.await()) else select(recommendedProduct)
                if (env.router.subscriptionPayNow) {
                    env.router.subscriptionPayNow = false
                    payNow()
                }
            }
            error = null
        } catch (e: CancellationException) {
            throw e
        } catch (e: Throwable) {
            error = APIError.wrap(e)
        } finally {
            isLoading = false
        }
    }

    private val recommendedProduct: Product? get() = products.firstOrNull { it.highlight == true } ?: products.firstOrNull()

    /** Routes to the screen matching the server state and refills the form from a saved draft (iOS `restore(from:)`). */
    private fun restore(saved: Application?) {
        application = saved
        if (saved == null || saved.status.code == Application.Status.cancelled) {
            startNewApplication()
            return
        }
        when (saved.status.code) {
            Application.Status.draft, Application.Status.infoRequested -> {
                fill(saved)
                step = resumeStep()
            }
            Application.Status.submitted -> step = Step.submitted
            Application.Status.approved -> {
                preparePayment()
                step = if (saved.policy == null) Step.submitted else Step.payment
            }
            Application.Status.active -> step = Step.paid
            else -> step = Step.closed // rejected, cancelled, codes added later
        }
    }

    /** Starts a new draft (first time, or after a cancelled application): the applicant is the principal. */
    fun startNewApplication() {
        application = null
        answers.clear()
        members.clear()
        questionnairePage = 0
        acceptedDeclaration = false
        justSubmitted = false
        makePrincipal()?.let { members += it }
        select(product ?: recommendedProduct)
        step = Step.formula
    }

    private fun makePrincipal(): MemberDraft? {
        val me = user ?: return null
        return MemberDraft("m1", MemberRelation.principal, me.firstName, me.lastName, me.birthDate, me.gender)
    }

    private fun fill(saved: Application) {
        val savedProduct = products.firstOrNull { it.id == saved.productId }
        if (savedProduct != null) {
            select(savedProduct)
            saved.coverageRate?.takeIf { it in savedProduct.coverageRates }?.let { coverageRate = it }
            saved.territoriality?.takeIf { zone -> savedProduct.territorialities.any { it.code == zone } }?.let { territoriality = it }
        } else {
            productId = null
        }
        members.clear()
        saved.members.forEach { members += MemberDraft(it.ref, it.relation, it.firstName, it.lastName, it.birthDate, it.gender) }
        if (members.isEmpty()) makePrincipal()?.let { members += it }
        answers.clear()
        saved.members.forEach { member -> member.answers.forEach { answers["${member.ref}/${it.questionId}"] = it } }
        saved.general.forEach { answers["$GENERAL/${it.questionId}"] = it }
    }

    /** First step where something is missing ("continue where you left off"). */
    fun resumeStep(): Step {
        if (product == null) return Step.formula
        val page = (0 until questionnairePageCount).firstOrNull { !pageComplete(it) }
        if (page != null) {
            questionnairePage = page
            return Step.questionnaire
        }
        if (!documentsComplete) return Step.documents
        return Step.estimate
    }

    // MARK: Formula

    /** Selects a formula: keeps the coverage rate / territoriality when the formula offers them, trims extra dependants. */
    fun select(product: Product?) {
        product ?: return
        productId = product.id
        if (coverageRate !in product.coverageRates) coverageRate = product.coverageRates.lastOrNull()
        if (product.territorialities.none { it.code == territoriality }) territoriality = product.territorialities.firstOrNull()?.code
        val max = product.maxDependents ?: 10
        while (dependants.size > max) removeMember(dependants.last().ref)
    }

    // MARK: Account

    /** Version of the accepted CGU (the fallback when the server publishes no CGU document, as iOS). */
    val cguVersion: String get() = cgu?.version ?: FALLBACK_CGU_VERSION

    /**
     * `POST auth/register`, then resumes the (new) application. Idempotent: once signed in, the account is never
     * registered again (the same e-mail would get 409 `email_taken`), and a failed read of the application right
     * after registration does not keep the applicant on the account step — a new account has no application yet.
     */
    private suspend fun createAccount() {
        if (env.session.user == null) {
            val phone = PhoneNumber.e164(account.phone) ?: return
            val request = RegisterRequest(
                firstName = account.firstName.trim(), lastName = account.lastName.trim(), birthDate = account.birthDate,
                gender = account.gender, email = account.email.trim().lowercase(), phone = phone,
                address = account.address.trim().ifEmpty { null }, city = account.city.trim().ifEmpty { null },
                password = account.password, cguVersion = cguVersion,
            )
            perform { env.session.didAuthenticate(api.register(request)) }
            if (env.session.user == null) return // refused (422, 409, offline…): the error is shown on the account step
        }
        isWorking = true
        val saved = try {
            api.currentApplication()
        } catch (e: CancellationException) {
            throw e
        } catch (_: Throwable) {
            null // the draft is created by the next `PUT subscription/application`
        } finally {
            isWorking = false
        }
        restore(saved)
    }

    // MARK: Beneficiaries

    private fun nextRef(): String = "m${(members.mapNotNull { it.ref.removePrefix("m").toIntOrNull() }.maxOrNull() ?: 0) + 1}"

    val dependants: List<MemberDraft> get() = members.filter { it.relation != MemberRelation.principal }
    val principal: MemberDraft? get() = members.firstOrNull { it.relation == MemberRelation.principal }
    val maxDependents: Int get() = product?.maxDependents ?: 10
    val canAddDependent: Boolean get() = dependants.size < maxDependents
    /** Polygamous households (Senegal) declare several spouses; the server allows up to the same number. */
    val spouseCount: Int get() = members.count { it.relation == MemberRelation.spouse }
    /** Staff setting sent with the questionnaire (`rules.maxSpouses`); 4 only for an older server that does not send it. */
    val maxSpouses: Int get() = questionnaire?.rules?.maxSpouses ?: DEFAULT_MAX_SPOUSES
    val canAddSpouse: Boolean get() = canAddDependent && spouseCount < maxSpouses

    fun addDependent(relation: MemberRelation, firstName: String, lastName: String, birthDate: LocalDay, gender: Gender) {
        if (relation == MemberRelation.spouse && !canAddSpouse) return
        if (!canAddDependent) return
        members += MemberDraft(nextRef(), relation, firstName.trim(), lastName.trim(), birthDate, gender)
    }

    fun removeMember(ref: String) {
        if (members.firstOrNull { it.ref == ref }?.relation == MemberRelation.principal) return
        members.removeAll { it.ref == ref }
        answers.keys.filter { it.startsWith("$ref/") }.forEach { answers.remove(it) }
        // The beneficiary's documents go with them.
        val orphans = application?.documents.orEmpty().filter { it.memberRef == ref }
        if (orphans.isNotEmpty()) {
            application = application?.copy(
                documents = application?.documents.orEmpty() - orphans.toSet(),
                requiredDocuments = application?.requiredDocuments.orEmpty().filter { it.memberRef != ref },
            )
            scope.launch { orphans.forEach { runCatching { api.deleteApplicationDocument(it.id) } } }
        }
    }

    fun updatePrincipal(birthDate: LocalDay? = null, gender: Gender? = null) {
        val index = members.indexOfFirst { it.relation == MemberRelation.principal }
        if (index < 0) return
        val current = members[index]
        members[index] = current.copy(birthDate = birthDate ?: current.birthDate, gender = gender ?: current.gender)
    }

    // MARK: Questionnaire

    /** Number of questionnaire pages: one per beneficiary, plus the general questions. */
    val questionnairePageCount: Int get() = members.size + if (questionnaire?.general.isNullOrEmpty()) 0 else 1

    /** The beneficiary of the current page, or null on the general questions page. */
    val questionnaireMember: MemberDraft? get() = members.getOrNull(questionnairePage)

    fun answer(memberRef: String, questionId: String): SubscriptionAnswer? = answers["$memberRef/$questionId"]

    fun setAnswer(memberRef: String, question: SubscriptionQuestionnaire.Question, value: String) {
        val key = "$memberRef/${question.id}"
        val current = answers[key]
        // Items only accompany a pathologies question answered "Oui".
        val items = if (question.kind == QuestionKind.pathologies && value == "true") current?.items else null
        answers[key] = SubscriptionAnswer(question.id, value, items, current?.detail?.takeIf { value == "true" })
    }

    fun toggleItem(memberRef: String, question: SubscriptionQuestionnaire.Question, itemId: String) {
        val key = "$memberRef/${question.id}"
        val current = answers[key] ?: SubscriptionAnswer(question.id, "true")
        val items = current.items.orEmpty().toMutableList().apply { if (!remove(itemId)) add(itemId) }
        answers[key] = current.copy(value = "true", items = items.takeIf { it.isNotEmpty() })
    }

    fun setDetail(memberRef: String, question: SubscriptionQuestionnaire.Question, detail: String) {
        val key = "$memberRef/${question.id}"
        val current = answers[key] ?: return
        answers[key] = current.copy(detail = detail.ifEmpty { null })
    }

    /** Sections of the current page's beneficiary (questions filtered by sex and minimum age). */
    fun sections(member: MemberDraft): List<SubscriptionQuestionnaire.Section> {
        val questionnaire = questionnaire ?: return emptyList()
        val age = member.age ?: return emptyList()
        return SubscriptionRules.applicableSections(questionnaire, member.gender, age)
    }

    private fun answersOf(ref: String): Map<String, SubscriptionAnswer> =
        answers.filterKeys { it.startsWith("$ref/") }.values.associateBy { it.questionId }

    /** Questions of a questionnaire page that still need an answer (or a valid one). */
    private fun pageMissing(page: Int): List<SubscriptionQuestionnaire.Question> {
        val questionnaire = questionnaire ?: return emptyList()
        val member = members.getOrNull(page) ?: return SubscriptionRules.incompleteGeneral(questionnaire, answersOf(GENERAL))
        val age = member.age ?: return emptyList()
        // An attachment question is answered by its uploaded file (required or not: the server's setting).
        return SubscriptionRules.incompleteQuestions(questionnaire, member.gender, age, answersOf(member.ref))
            .filterNot { it.kind == QuestionKind.document && document(member.ref, it.documentKind ?: "other") != null }
    }

    private fun pageComplete(page: Int): Boolean =
        questionnaire != null && members.getOrNull(page).let { it == null || it.age != null } && pageMissing(page).isEmpty()

    val currentPageMissing: List<SubscriptionQuestionnaire.Question> get() = pageMissing(questionnairePage)

    val questionnaireComplete: Boolean get() = (0 until questionnairePageCount).all(::pageComplete)

    // MARK: Documents

    /** Documents asked per beneficiary, as the server lists them (or derived from the questionnaire before the first save). */
    fun requiredDocuments(member: MemberDraft): List<RequiredDocument> {
        val fromServer = application?.requiredDocuments.orEmpty().filter { it.memberRef == member.ref }
        if (fromServer.isNotEmpty()) return fromServer
        val questionnaire = questionnaire ?: return emptyList()
        val age = member.age ?: return emptyList()
        val provided = application?.documents.orEmpty().filter { it.memberRef == member.ref }.map { it.kind }.toSet()
        return SubscriptionRules.documentRules(questionnaire, age).map {
            RequiredDocument(member.ref, it.kind, it.label, it.required, it.kind in provided)
        }
    }

    fun document(memberRef: String, kind: String) = application?.documents?.lastOrNull { it.memberRef == memberRef && it.kind == kind }

    val documentsComplete: Boolean
        get() = uploads.isEmpty() && members.all { member -> requiredDocuments(member).all { !it.required || it.provided } }

    /** Starts an upload owned by the flow (it continues while the user scrolls or the picker closes). */
    fun startUpload(memberRef: String, kind: String, file: UploadFile): Job = scope.launch { uploadDocument(memberRef, kind, file) }

    /** Uploads the file (`purpose: subscription_document`) and attaches it to the beneficiary. */
    suspend fun uploadDocument(memberRef: String, kind: String, file: UploadFile) {
        val key = "$memberRef/$kind"
        uploads[key] = 0.0
        try {
            if (application == null && !saveDraft()) return
            val uploadId = env.uploader.upload(file, UPLOAD_PURPOSE) { uploads[key] = it }
            api.addApplicationDocument(ApplicationDocumentCreate(memberRef, kind, uploadId))
            application = api.currentApplication()
            error = null
        } catch (e: CancellationException) {
            throw e
        } catch (e: Throwable) {
            error = APIError.wrap(e)
        } finally {
            uploads.remove(key)
        }
    }

    suspend fun deleteDocument(id: String) {
        perform {
            api.deleteApplicationDocument(id)
            application = api.currentApplication()
        }
    }

    /** Required documents not provided yet, as "label — beneficiary". */
    val missingDocuments: List<String>
        get() = members.flatMap { member ->
            requiredDocuments(member).filter { it.required && !it.provided }.map { "${it.label.substringBefore(" — ")} — ${member.fullName}" }
        }

    // MARK: Draft

    /** Answers sent to the server: applicable, non-empty, items / detail only where they make sense (iOS `clean`). */
    private fun clean(answer: SubscriptionAnswer?, question: SubscriptionQuestionnaire.Question): SubscriptionAnswer? {
        answer ?: return null
        var value = answer.value.trim()
        if (value.isEmpty()) return null
        if (question.kind == QuestionKind.number) value = value.replace(',', '.')
        val yes = value == "true"
        val items = answer.items?.takeIf { question.kind == QuestionKind.pathologies && yes && it.isNotEmpty() }
        val yesNo = question.kind == QuestionKind.boolean || question.kind == QuestionKind.pathologies
        val detail = answer.detail?.trim()?.takeIf { it.isNotEmpty() && (!yesNo || yes) }
        return SubscriptionAnswer(question.id, value, items, detail)
    }

    private fun update(): ApplicationUpdate? {
        val product = product ?: return null
        val applicationMembers = members.mapNotNull { member ->
            val birthDate = member.birthDate ?: return@mapNotNull null
            val gender = member.gender ?: return@mapNotNull null
            val age = SubscriptionRules.age(birthDate)
            val applicable = questionnaire?.let { SubscriptionRules.applicableSections(it, gender, age).flatMap { s -> s.questions } }.orEmpty()
            val memberAnswers = applicable.mapNotNull { question -> clean(answers["${member.ref}/${question.id}"], question) }
            ApplicationMember(member.ref, member.relation, member.firstName, member.lastName, birthDate, gender, memberAnswers)
        }
        val general = questionnaire?.general.orEmpty().mapNotNull { clean(answers["$GENERAL/${it.id}"], it) }
        return ApplicationUpdate(
            productId = product.id, coverageRate = coverageRate ?: product.coverageRates.lastOrNull(),
            territoriality = territoriality ?: product.territorialities.firstOrNull()?.code, members = applicationMembers, general = general,
        )
    }

    /** `PUT subscription/application`: creates or updates the draft and returns the recomputed estimate. */
    suspend fun saveDraft(): Boolean {
        val update = update() ?: return false
        var saved = false
        perform {
            application = api.saveApplication(update)
            saved = true
        }
        // 409 `not_editable`: the application changed elsewhere (submitted, approved…) — show its current state.
        if (!saved && (error as? APIError.Server)?.status == 409) reloadApplication()
        return saved
    }

    suspend fun reloadApplication() {
        val latest = runCatching { api.currentApplication() }.getOrNull() ?: return
        val keep = error
        restore(latest)
        error = keep
    }

    // MARK: Navigation

    val isBusy: Boolean get() = isWorking || isLoading

    val canContinue: Boolean
        get() = !isBusy && when (step) {
            Step.account -> account.isComplete
            Step.formula -> product != null
            Step.beneficiaries -> principal?.birthDate != null && principal?.gender != null && dependants.size <= maxDependents &&
                spouseCount <= maxSpouses
            Step.questionnaire -> pageComplete(questionnairePage)
            Step.documents -> documentsComplete
            Step.estimate -> estimate != null
            Step.declaration -> acceptedDeclaration && questionnaire != null && application?.canSubmit == true
            Step.submitted, Step.payment, Step.paid, Step.closed -> false
        }

    val canGoBack: Boolean
        get() = step.isForm && !isBusy && (step > Step.formula || (step == Step.questionnaire && questionnairePage > 0))

    /** Progress through the form: 1-based index and total. */
    val progress: Pair<Int, Int>
        get() {
            val first = if (includesAccount) Step.account else Step.formula
            return (step.ordinal - first.ordinal + 1) to (Step.declaration.ordinal - first.ordinal + 1)
        }

    suspend fun next() {
        if (!canContinue) return
        when (step) {
            Step.account -> createAccount()
            Step.formula -> {
                if (members.isEmpty()) makePrincipal()?.let { members += it }
                // The draft is created as soon as the formula is chosen (once the principal's identity is known).
                val principalKnown = principal?.birthDate != null && principal?.gender != null
                if (!principalKnown || saveDraft()) step = Step.beneficiaries
            }
            Step.beneficiaries -> if (saveDraft()) {
                questionnairePage = 0
                step = Step.questionnaire
            }
            Step.questionnaire -> if (saveDraft()) {
                if (questionnairePage + 1 < questionnairePageCount) questionnairePage += 1 else step = Step.documents
            }
            Step.documents -> if (saveDraft()) step = Step.estimate
            Step.estimate -> step = Step.declaration
            Step.declaration -> submit()
            else -> Unit
        }
    }

    fun back() {
        if (!canGoBack) return
        error = null
        when {
            step == Step.questionnaire && questionnairePage > 0 -> questionnairePage -= 1
            step == Step.documents -> {
                questionnairePage = (questionnairePageCount - 1).coerceAtLeast(0)
                step = Step.questionnaire
            }
            else -> step = Step.entries[step.ordinal - 1]
        }
    }

    /** "Envoi": `POST subscription/application/submit` with the accepted declaration. */
    private suspend fun submit() {
        val declaration = questionnaire?.declaration ?: return
        perform {
            val submitted = api.submitApplication(declaration.version)
            application = submitted
            justSubmitted = true
            // Accepted at once (no medical review needed): straight to payment. Under review, with the insurer's
            // `payBeforeReview`: straight to payment too, the payment being held until the decision.
            if ((submitted.status.code == Application.Status.approved && submitted.policy != null) || submitted.canPayBeforeDecision) {
                preparePayment()
                step = Step.payment
            } else {
                step = Step.submitted
            }
        }
    }

    /** Withdraws the application (allowed before approval). */
    suspend fun cancelApplication() {
        perform {
            application = api.cancelApplication()
            step = Step.closed
        }
    }

    // MARK: Payment (after approval, or before the decision with `payBeforeReview`)

    /** What can be paid now: the premium / balance of the approved contract, or the provisional contract under review. */
    private val payable: Pair<String, Long>?
        get() {
            val application = application ?: return null
            application.policy?.let { return it.id to it.amountDue }
            val payment = application.payment ?: return null
            return if (application.canPayBeforeDecision) payment.policyId!! to payment.amountDue else null
        }

    val canPayNow: Boolean get() = payable != null

    private fun preparePayment() {
        val (policyId, amount) = payable ?: return
        if (payment?.policyId == policyId && payment?.amount == amount) return
        payment = PaymentViewModel(env, policyId, amount, "subscription")
    }

    /** "Payer maintenant" (status screen, Home): the payment step. */
    /** Before the decision: leave the payment for later, back to the status screen (Home keeps "Payer maintenant"). */
    fun payLater() {
        step = Step.submitted
    }

    fun payNow() {
        preparePayment()
        if (payment != null) step = Step.payment
    }

    /**
     * Payment confirmed by the server: the contract is active, the member numbers and the card are available.
     * The account (member number, permissions) and the application are refreshed before showing the confirmation.
     */
    suspend fun paymentSucceeded() {
        isWorking = true
        try {
            env.session.refreshUser()
            runCatching { api.currentApplication() }.getOrNull()?.let { application = it }
        } finally {
            isWorking = false
        }
        val status = application?.status?.code
        if (status == Application.Status.submitted || status == Application.Status.infoRequested) {
            // Paid before the decision: held; the contract is activated when the insurer approves.
            paymentHeld = true
            justSubmitted = false
            payment = null
            step = Step.submitted
        } else if (status == Application.Status.approved && application?.policy?.amountDue?.let { it > 0 } == true) {
            payment = null
            preparePayment()
            step = Step.payment
        } else {
            step = Step.paid
        }
    }

    /** Runs [paymentSucceeded] in the flow's scope (the payment screen leaves the composition when the step changes). */
    fun onPaymentSucceeded(): Job = scope.launch { paymentSucceeded() }

    // MARK: Helpers

    private suspend fun perform(block: suspend () -> Unit) {
        isWorking = true
        try {
            block()
            error = null
        } catch (e: CancellationException) {
            throw e
        } catch (e: Throwable) {
            error = APIError.wrap(e)
        } finally {
            isWorking = false
        }
    }

    companion object {
        /** Fallback when the server does not send `rules.maxSpouses`. */
        const val DEFAULT_MAX_SPOUSES = 4
        const val GENERAL = "general"

        /** Upload purpose of the applicant's documents (`POST uploads`). */
        const val UPLOAD_PURPOSE = "subscription_document"

        /** Sent when the server publishes no CGU document (`GET legal/documents` empty), as iOS `RegisterViewModel`. */
        const val FALLBACK_CGU_VERSION = "CGU-2026-01"

        fun isValidEmail(value: String): Boolean {
            val parts = value.split("@")
            if (parts.size != 2 || parts[0].isEmpty() || value.contains(" ")) return false
            val domain = parts[1]
            return domain.contains(".") && !domain.startsWith(".") && !domain.endsWith(".")
        }
    }
}
