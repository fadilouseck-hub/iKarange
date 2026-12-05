import Foundation
import Observation

/// Online subscription with underwriting approval (`docs/subscription/DESIGN.md` §1): account (only when signed
/// out) → formula → beneficiaries → medical questionnaire per beneficiary (+ general questions once) → documents →
/// estimate → declaration → submit. The draft is saved on the server (`PUT /subscription/application`) as the user
/// progresses and resumed on reopening. Once staff approved, the same flow pays the premium and confirms the contract.
/// Premiums, surcharges, exclusions, decisions and statuses all come from the server.
@MainActor
@Observable
final class SubscriptionViewModel {
    enum Step: Int, CaseIterable, Comparable, Sendable {
        static func < (lhs: Step, rhs: Step) -> Bool { lhs.rawValue < rhs.rawValue }

        case account, formula, beneficiaries, questionnaire, documents, estimate, declaration
        /// Status screens, without the progress bar.
        case submitted, payment, paid, closed

        static let editing: [Step] = [.account, .formula, .beneficiaries, .questionnaire, .documents, .estimate, .declaration]
        var isEditing: Bool { self <= .declaration }

        var title: String {
            switch self {
            case .account: String(localized: "Votre compte", bundle: .appLanguage)
            case .formula: String(localized: "Formule", bundle: .appLanguage)
            case .beneficiaries: String(localized: "Bénéficiaires", bundle: .appLanguage)
            case .questionnaire: String(localized: "Questionnaire médical", bundle: .appLanguage)
            case .documents: String(localized: "Documents", bundle: .appLanguage)
            case .estimate: String(localized: "Estimation", bundle: .appLanguage)
            case .declaration: String(localized: "Déclaration", bundle: .appLanguage)
            case .submitted: String(localized: "Demande envoyée", bundle: .appLanguage)
            case .payment: String(localized: "Paiement", bundle: .appLanguage)
            case .paid: String(localized: "Confirmation", bundle: .appLanguage)
            case .closed: String(localized: "Votre demande", bundle: .appLanguage)
            }
        }
    }

    /// Upload purpose of the applicant's documents (`POST /uploads`).
    static let uploadPurpose = "subscription_document"

    private let env: AppEnvironment
    private var api: AssurAPI { env.api }

    /// True when the flow started signed out: the account step counts in the progress.
    let includesAccount: Bool
    let account: RegisterViewModel

    private(set) var step: Step
    private(set) var products: [Product] = []
    private(set) var questionnaire: SubscriptionQuestionnaire?
    private(set) var application: Application?
    private(set) var isLoading = false
    private(set) var isSaving = false
    var error: APIError?

    // Formula
    private(set) var productId: String?
    var coverageRate: Int?
    var territoriality: String?

    // Beneficiaries and answers (memberRef → questionId → answer)
    private(set) var members: [ApplicationMember] = []
    /// Refs of beneficiaries removed in this session: never reused, since the server keeps their documents until the
    /// next successful save.
    private var retiredRefs: Set<String> = []
    private(set) var answers: [String: [String: QuestionnaireAnswer]] = [:]
    private(set) var generalAnswers: [String: QuestionnaireAnswer] = [:]
    /// Questionnaire page: one per beneficiary, then the general questions.
    private(set) var questionnairePage = 0

    // Documents
    private(set) var documents: [ApplicationDocument] = []
    private(set) var uploadProgress: [String: Double] = [:]

    // Declaration, submission, payment
    var acceptedDeclaration = false
    private(set) var justSubmitted = false
    /// A payment made before the insurer's decision just succeeded: it is held until the decision.
    private(set) var heldPaymentConfirmed = false
    private(set) var payment: PaymentViewModel?
    private(set) var isDownloadingInvoice = false
    var invoicePreviewURL: URL?

    init(env: AppEnvironment) {
        self.env = env
        account = RegisterViewModel(api: env.api, session: env.session)
        includesAccount = env.session.user == nil
        step = includesAccount ? .account : .formula
    }

    var user: Me? { env.session.user }
    var product: Product? { products.first { $0.id == productId } }
    var estimate: Estimate? { application?.estimate }
    var staffMessage: Message? { application?.state == .infoRequested ? application?.message : nil }

    var editingSteps: [Step] { includesAccount ? Step.editing : Array(Step.editing.dropFirst()) }
    var progressIndex: Int { (editingSteps.firstIndex(of: step) ?? 0) + 1 }

    // MARK: Loading and resume

    func load() async {
        guard user != nil else {
            step = .account
            return
        }
        guard questionnaire == nil || products.isEmpty else { return }
        isLoading = true
        defer { isLoading = false }
        do {
            async let products = api.products()
            async let questionnaire = api.subscriptionQuestionnaire()
            async let application = api.application()
            self.products = try await products
            self.questionnaire = try await questionnaire
            restore(from: try await application)
            error = nil
        } catch {
            self.error = .wrap(error)
        }
    }

    /// Routes to the screen matching the server state and refills the form from a saved draft.
    private func restore(from saved: Application?) {
        application = saved
        // A cancelled application stays visible while the refund of a payment made before the decision is owed.
        guard let saved, saved.state != .cancelled || saved.payment?.refund != nil else {
            startNewApplication()
            return
        }
        documents = saved.documents
        switch saved.state {
        case .draft, .infoRequested:
            fill(from: saved)
            step = resumeStep()
        case .submitted:
            // The insurer's setting `payBeforeReview`: the applicant can pay at once (held until the decision).
            if canPayBeforeDecision {
                preparePayment()
                step = .payment
            } else {
                step = .submitted
            }
        case .approved:
            preparePayment()
            step = saved.policy == nil ? .submitted : .payment
        case .active:
            step = .paid
        case .rejected, .cancelled, .unknown:
            step = .closed
        }
    }

    /// Starts a new draft (first time, or after a cancelled application).
    func startNewApplication() {
        application = nil
        documents = []
        answers = [:]
        generalAnswers = [:]
        questionnairePage = 0
        members = []
        retiredRefs = []
        if let principal = makePrincipal() { members = [principal] }
        select(product: products.first { $0.highlight == true } ?? products.first)
        step = .formula
    }

    private func makePrincipal() -> ApplicationMember? {
        guard let user else { return nil }
        return ApplicationMember(
            ref: "m1", relation: .principal, firstName: user.firstName, lastName: user.lastName,
            birthDate: user.birthDate ?? LocalDay(date: Calendar.current.date(byAdding: .year, value: -30, to: .now) ?? .now),
            gender: user.gender ?? .female)
    }

    private func fill(from saved: Application) {
        if let id = saved.productId, let product = products.first(where: { $0.id == id }) {
            select(product: product)
            if let rate = saved.coverageRate, product.coverageRates.contains(rate) { coverageRate = rate }
            if let zone = saved.territoriality, product.territorialities.contains(where: { $0.code == zone }) { territoriality = zone }
        } else {
            productId = nil
        }
        let principal = makePrincipal()
        members = saved.members.isEmpty ? [principal].compactMap { $0 } : saved.members.map { member in
            var copy = member
            copy.answers = []
            if copy.relation == .principal, let principal {
                // The principal is the applicant: missing identity fields come from the account, as on the server.
                if copy.firstName.isEmpty { copy.firstName = principal.firstName }
                if copy.lastName.isEmpty { copy.lastName = principal.lastName }
                copy.birthDate = copy.birthDate ?? principal.birthDate
                copy.gender = copy.gender ?? principal.gender
            }
            return copy
        }
        answers = Dictionary(saved.members.map { member in
            (member.ref, Dictionary(member.answers.map { ($0.questionId, $0) }, uniquingKeysWith: { $1 }))
        }, uniquingKeysWith: { $1 })
        generalAnswers = Dictionary(saved.general.map { ($0.questionId, $0) }, uniquingKeysWith: { $1 })
    }

    /// First step where something is missing ("continue where you left off").
    func resumeStep() -> Step {
        guard product != nil else { return .formula }
        if excessDependants > 0 || !incompleteMembers.isEmpty { return .beneficiaries }
        if let index = members.firstIndex(where: { !missingAnswers(for: $0).isEmpty }) {
            questionnairePage = index
            return .questionnaire
        }
        if !missingGeneralAnswers.isEmpty {
            questionnairePage = members.count
            return .questionnaire
        }
        if !missingDocuments.isEmpty { return .documents }
        return .estimate
    }

    // MARK: Formula

    func select(product: Product?) {
        guard let product else { return }
        productId = product.id
        if let rate = coverageRate, product.coverageRates.contains(rate) {} else { coverageRate = product.coverageRates.last }
        if let zone = territoriality, product.territorialities.contains(where: { $0.code == zone }) {} else {
            territoriality = product.territorialities.first?.code
        }
        // Beneficiaries are never removed here: with a formula that covers fewer dependants, the user chooses whom to
        // remove at the next step (`excessDependants`), and nothing is deleted before a successful save.
    }

    // MARK: Beneficiaries

    var principal: ApplicationMember? { members.first { $0.relation == .principal } }
    var dependants: [ApplicationMember] { members.filter { $0.relation != .principal } }
    var maxDependents: Int { product?.maxDependents ?? 10 }
    var canAddDependant: Bool { dependants.count < maxDependents }
    /// Dependants above what the selected formula covers (after switching to a smaller formula): to remove before
    /// continuing (the server rejects the draft otherwise).
    var excessDependants: Int { max(0, dependants.count - maxDependents) }
    /// Beneficiaries whose identity is incomplete (partial members echoed by the server): to complete before continuing.
    var incompleteMembers: [ApplicationMember] { members.filter { !$0.isComplete } }
    /// Polygamous households (Senegal) declare several spouses; the server allows up to the same number.
    /// Fallback for an older server that does not send `rules.maxSpouses`.
    nonisolated static let defaultMaxSpouses = 4
    /// Set by the insurer in the back office (`questionnaire.rules.maxSpouses`), never hard-coded.
    var maxSpouses: Int { questionnaire?.rules?.maxSpouses ?? Self.defaultMaxSpouses }
    var spouseCount: Int { members.filter { $0.relation == .spouse }.count }
    var canAddSpouse: Bool { canAddDependant && spouseCount < maxSpouses }
    /// The principal comes from the account; birth date and sex are asked only when the account lacks them.
    var principalNeedsDetails: Bool { user?.birthDate == nil || user?.gender == nil }

    func addMember(relation: MemberRelation, firstName: String, lastName: String, birthDate: LocalDay, gender: Gender) {
        guard relation != .principal, relation == .spouse ? canAddSpouse : canAddDependant else { return }
        members.append(ApplicationMember(
            ref: nextRef(), relation: relation, firstName: firstName.trimmingCharacters(in: .whitespaces),
            lastName: lastName.trimmingCharacters(in: .whitespaces), birthDate: birthDate, gender: gender))
    }

    /// Removes a dependant from the form. Its answers and documents leave the draft with the next successful save
    /// (the server deletes the documents of removed beneficiaries then): closing the flow before that loses nothing.
    func removeMember(_ ref: String) {
        guard let member = members.first(where: { $0.ref == ref }), member.relation != .principal else { return }
        members.removeAll { $0.ref == ref }
        retiredRefs.insert(ref)
        answers[ref] = nil
        documents.removeAll { $0.memberRef == ref }
    }

    /// Completes the identity of a dependant (partial member echoed by the server), keeping its ref, answers and documents.
    func completeMember(_ ref: String, firstName: String, lastName: String, birthDate: LocalDay, gender: Gender) {
        guard let index = members.firstIndex(where: { $0.ref == ref }), members[index].relation != .principal else { return }
        members[index].firstName = firstName.trimmingCharacters(in: .whitespaces)
        members[index].lastName = lastName.trimmingCharacters(in: .whitespaces)
        members[index].birthDate = birthDate
        members[index].gender = gender
    }

    func updatePrincipal(birthDate: LocalDay? = nil, gender: Gender? = nil) {
        guard let index = members.firstIndex(where: { $0.relation == .principal }) else { return }
        if let birthDate { members[index].birthDate = birthDate }
        if let gender { members[index].gender = gender }
    }

    /// A ref never used by this application (current, saved or removed beneficiaries, documents).
    private func nextRef() -> String {
        let refs = members.map(\.ref) + (application?.members.map(\.ref) ?? []) + documents.map(\.memberRef) + retiredRefs
        let used = refs.compactMap { Int($0.dropFirst()) }
        return "m\((used.max() ?? 0) + 1)"
    }

    // MARK: Questionnaire

    struct SectionQuestions: Identifiable {
        let section: SubscriptionQuestionnaire.Section
        let questions: [SubscriptionQuestionnaire.Question]
        var id: String { section.id }
    }

    /// Sections and the questions that apply to this beneficiary (sex, minimum age).
    func sections(for member: ApplicationMember) -> [SectionQuestions] {
        guard let questionnaire else { return [] }
        return questionnaire.sections.compactMap { section in
            let questions = section.questions.filter { questionnaire.applies($0, gender: member.gender, birthDate: member.birthDate) }
            return questions.isEmpty ? nil : SectionQuestions(section: section, questions: questions)
        }
    }

    func applicableQuestions(for member: ApplicationMember) -> [SubscriptionQuestionnaire.Question] {
        sections(for: member).flatMap(\.questions)
    }

    var generalQuestions: [SubscriptionQuestionnaire.Question] { questionnaire?.general ?? [] }

    /// The beneficiary of the current questionnaire page, nil on the general questions page.
    var questionnaireMember: ApplicationMember? { members.indices.contains(questionnairePage) ? members[questionnairePage] : nil }

    func answer(_ question: SubscriptionQuestionnaire.Question, member ref: String?) -> QuestionnaireAnswer? {
        guard let ref else { return generalAnswers[question.id] }
        return answers[ref]?[question.id]
    }

    func setValue(_ value: String, for question: SubscriptionQuestionnaire.Question, member ref: String?) {
        update(question, member: ref) { $0.value = value }
    }

    func toggleItem(_ itemId: String, for question: SubscriptionQuestionnaire.Question, member ref: String?) {
        update(question, member: ref) { answer in
            var items = answer.items ?? []
            if let index = items.firstIndex(of: itemId) { items.remove(at: index) } else { items.append(itemId) }
            answer.items = items
        }
    }

    func setDetail(_ detail: String, for question: SubscriptionQuestionnaire.Question, member ref: String?) {
        update(question, member: ref) { $0.detail = detail }
    }

    private func update(_ question: SubscriptionQuestionnaire.Question, member ref: String?, _ change: (inout QuestionnaireAnswer) -> Void) {
        var answer = self.answer(question, member: ref) ?? QuestionnaireAnswer(questionId: question.id, value: "")
        change(&answer)
        if let ref {
            answers[ref, default: [:]][question.id] = answer
        } else {
            generalAnswers[question.id] = answer
        }
    }

    /// Why an answer is not acceptable yet (nil when valid or still empty).
    func validationMessage(_ question: SubscriptionQuestionnaire.Question, answer: QuestionnaireAnswer?) -> String? {
        let value = answer?.value.trimmingCharacters(in: .whitespaces) ?? ""
        guard !value.isEmpty else { return nil }
        switch question.kind {
        case .number:
            guard let number = Self.number(value) else { return String(localized: "Saisissez un nombre.", bundle: .appLanguage) }
            let unit = question.unit.map { " \($0)" } ?? ""
            if let min = question.min, let max = question.max, !(min...max).contains(number) {
                return String(localized: "Valeur attendue entre \(Self.format(min)) et \(Self.format(max))\(unit).", bundle: .appLanguage)
            }
            return nil
        case .bloodPressure:
            return Self.isBloodPressure(value) ? nil : String(localized: "Format attendu : 12/8 ou 120/80.", bundle: .appLanguage)
        case .pathologies:
            return value == "true" && (answer?.items ?? []).isEmpty ? String(localized: "Cochez au moins une affection.", bundle: .appLanguage) : nil
        default:
            return nil
        }
    }

    /// Answered and valid (required questions must be; optional ones may stay empty).
    func isAnswered(_ question: SubscriptionQuestionnaire.Question, answer: QuestionnaireAnswer?) -> Bool {
        let value = answer?.value.trimmingCharacters(in: .whitespaces) ?? ""
        guard !value.isEmpty, validationMessage(question, answer: answer) == nil else { return false }
        switch question.kind {
        case .boolean, .pathologies: return value == "true" || value == "false"
        case .choice: return question.options?.contains { $0.code == value } ?? true
        default: return true
        }
    }

    private func isMissing(_ question: SubscriptionQuestionnaire.Question, answer: QuestionnaireAnswer?, memberRef: String?) -> Bool {
        if question.kind == .document { return isAttachmentMissing(question, memberRef: memberRef) }
        let empty = (answer?.value.trimmingCharacters(in: .whitespaces) ?? "").isEmpty
        if empty { return question.required }
        return !isAnswered(question, answer: answer)
    }

    func missingAnswers(for member: ApplicationMember) -> [SubscriptionQuestionnaire.Question] {
        applicableQuestions(for: member).filter { isMissing($0, answer: answers[member.ref]?[$0.id], memberRef: member.ref) }
    }

    var missingGeneralAnswers: [SubscriptionQuestionnaire.Question] {
        generalQuestions.filter { isMissing($0, answer: generalAnswers[$0.id], memberRef: principal?.ref) }
    }

    /// An attachment question is answered by its file (uploaded to this beneficiary), not by a value.
    func isAttachmentMissing(_ question: SubscriptionQuestionnaire.Question, memberRef: String?) -> Bool {
        guard question.kind == .document, question.required else { return false }
        guard let ref = memberRef ?? principal?.ref else { return true }
        return document(member: ref, kind: question.documentKind ?? "other") == nil
    }

    var currentPageMissing: [SubscriptionQuestionnaire.Question] {
        if let member = questionnaireMember { return missingAnswers(for: member) }
        return missingGeneralAnswers
    }

    /// Answers sent to the server: applicable, non-empty, items/detail only where they make sense. While a partial
    /// member's sex or birth date is unknown, its answers are all kept (applicability cannot be decided yet).
    private func cleanedAnswers(for member: ApplicationMember) -> [QuestionnaireAnswer] {
        let questions = member.birthDate == nil || member.gender == nil
            ? questionnaire?.sections.flatMap(\.questions) ?? []
            : applicableQuestions(for: member)
        return questions.compactMap { clean(answers[member.ref]?[$0.id], question: $0) }
    }

    private var cleanedGeneral: [QuestionnaireAnswer] {
        generalQuestions.compactMap { clean(generalAnswers[$0.id], question: $0) }
    }

    private func clean(_ answer: QuestionnaireAnswer?, question: SubscriptionQuestionnaire.Question) -> QuestionnaireAnswer? {
        guard var answer else { return nil }
        answer.value = answer.value.trimmingCharacters(in: .whitespaces)
        guard !answer.value.isEmpty else { return nil }
        if question.kind == .number { answer.value = answer.value.replacingOccurrences(of: ",", with: ".") }
        let yes = answer.value == "true"
        if question.kind != .pathologies || !yes || (answer.items ?? []).isEmpty { answer.items = nil }
        let detail = answer.detail?.trimmingCharacters(in: .whitespacesAndNewlines) ?? ""
        answer.detail = detail.isEmpty || ((question.kind == .boolean || question.kind == .pathologies) && !yes) ? nil : detail
        return answer
    }

    static func number(_ text: String) -> Double? { Double(text.replacingOccurrences(of: ",", with: ".").trimmingCharacters(in: .whitespaces)) }

    static func isBloodPressure(_ text: String) -> Bool {
        let parts = text.split(separator: "/", omittingEmptySubsequences: false)
        return parts.count == 2 && parts.allSatisfy { (1...3).contains($0.count) && $0.allSatisfy(\.isNumber) }
    }

    private static func format(_ value: Double) -> String {
        value == value.rounded() ? String(Int(value)) : String(value)
    }

    // MARK: Documents

    func documentRules(for member: ApplicationMember) -> [SubscriptionQuestionnaire.DocumentRule] {
        questionnaire?.documents(birthDate: member.birthDate) ?? []
    }

    func document(member ref: String, kind: String) -> ApplicationDocument? {
        documents.last { $0.memberRef == ref && $0.kind == kind }
    }

    /// Labels of the documents asked for, required ones and optional ones (server rules, all beneficiaries).
    var documentLabels: (required: [String], optional: [String]) {
        var required: [String] = [], optional: [String] = []
        for member in members {
            for rule in documentRules(for: member) {
                if rule.required { if !required.contains(rule.label) { required.append(rule.label) } }
                else if !optional.contains(rule.label) { optional.append(rule.label) }
            }
        }
        optional.removeAll { required.contains($0) }
        return (required, optional)
    }

    /// Required documents not provided yet, as "label — beneficiary".
    var missingDocuments: [String] {
        members.flatMap { member in
            documentRules(for: member)
                .filter { $0.required && document(member: member.ref, kind: $0.kind) == nil }
                .map { "\($0.label) — \(member.fullName)" }
        }
    }

    static func uploadKey(member ref: String, kind: String) -> String { "\(ref)|\(kind)" }

    func isUploading(member ref: String, kind: String) -> Bool { uploadProgress[Self.uploadKey(member: ref, kind: kind)] != nil }

    /// Resumable upload (`subscription_document`), then attached to the application.
    func upload(_ picked: PickedDocument, member ref: String, kind: String) async {
        let key = Self.uploadKey(member: ref, kind: kind)
        uploadProgress[key] = 0
        defer { uploadProgress[key] = nil }
        error = nil
        do {
            if application == nil { guard await save() else { return } }
            let uploadId = try await env.uploader.upload(picked.file, purpose: Self.uploadPurpose) { [weak self] progress in
                Task { @MainActor in if self?.uploadProgress[key] != nil { self?.uploadProgress[key] = progress } }
            }
            let added = try await api.addApplicationDocument(ApplicationDocumentCreate(memberRef: ref, kind: kind, uploadId: uploadId))
            if ["photo", "identity", "birth_certificate"].contains(kind) {
                documents.removeAll { $0.memberRef == ref && $0.kind == kind }
            }
            documents.append(added)
        } catch {
            self.error = .wrap(error)
        }
    }

    func removeDocument(_ document: ApplicationDocument) async {
        do {
            try await api.deleteApplicationDocument(id: document.id)
            documents.removeAll { $0.id == document.id }
        } catch {
            self.error = .wrap(error)
        }
    }

    // MARK: Saving the draft

    var update: ApplicationUpdate? {
        guard let productId else { return nil }
        return ApplicationUpdate(
            productId: productId, coverageRate: coverageRate, territoriality: territoriality,
            members: members.map { member in
                var copy = member
                copy.answers = cleanedAnswers(for: member)
                return copy
            },
            general: cleanedGeneral)
    }

    /// Saves the draft and refreshes the estimate. Returns false (with `error` set) on failure.
    @discardableResult
    func save() async -> Bool {
        guard let update else { return false }
        isSaving = true
        defer { isSaving = false }
        do {
            let saved = try await api.saveApplication(update)
            application = saved
            documents = saved.documents
            error = nil
            return true
        } catch {
            let apiError = APIError.wrap(error)
            self.error = apiError
            if case .server(409, _, _, _) = apiError { await reloadApplication() }
            return false
        }
    }

    /// The application changed elsewhere (submitted, approved…): show its current state.
    func reloadApplication() async {
        guard let latest = try? await api.application() else { return }
        restore(from: latest)
    }

    // MARK: Navigation

    var isBusy: Bool { isSaving || isLoading || account.isLoading }

    var canContinue: Bool {
        guard !isBusy else { return false }
        switch step {
        case .account: return account.canSubmit
        case .formula: return product != nil && coverageRate != nil && territoriality != nil
        case .beneficiaries: return principal != nil && excessDependants == 0 && incompleteMembers.isEmpty
        case .questionnaire: return questionnaire != nil && currentPageMissing.isEmpty
        case .documents: return missingDocuments.isEmpty && uploadProgress.isEmpty
        case .estimate: return estimate != nil
        case .declaration: return acceptedDeclaration && application?.canSubmit == true
        case .submitted, .payment, .paid, .closed: return false
        }
    }

    var canGoBack: Bool {
        switch step {
        case .formula, .account: false
        case .beneficiaries, .questionnaire, .documents, .estimate, .declaration: !isBusy
        default: false
        }
    }

    func next() async {
        guard canContinue else { return }
        switch step {
        case .account:
            if await account.submit() {
                step = .formula
                await load()
            }
        case .formula:
            if excessDependants > 0 {
                // The server would reject this draft: remove dependants first (saved at the next step).
                error = nil
                step = .beneficiaries
            } else if await save() {
                step = .beneficiaries
            }
        case .beneficiaries:
            if await save() {
                questionnairePage = 0
                step = .questionnaire
            }
        case .questionnaire:
            guard await save() else { return }
            if questionnairePage < members.count {
                questionnairePage += 1
            } else {
                step = .documents
            }
        case .documents:
            if await save() { step = .estimate }
        case .estimate:
            step = .declaration
        case .declaration:
            await submit()
        default:
            break
        }
    }

    func back() {
        guard canGoBack else { return }
        if step == .questionnaire, questionnairePage > 0 {
            questionnairePage -= 1
            return
        }
        if let index = editingSteps.firstIndex(of: step), index > 0, editingSteps[index - 1] != .account {
            step = editingSteps[index - 1]
            if step == .questionnaire { questionnairePage = members.count }
        }
    }

    private func submit() async {
        guard let version = questionnaire?.declaration.version else { return }
        isSaving = true
        defer { isSaving = false }
        do {
            let submitted = try await api.submitApplication(declarationVersion: version)
            application = submitted
            justSubmitted = true
            // Accepted at once (no medical review needed): straight to payment. Under review with the insurer's
            // `payBeforeReview`: straight to payment too, the payment is held until the decision.
            if submitted.state == .approved, submitted.policy != nil {
                preparePayment()
                step = .payment
            } else if canPayBeforeDecision {
                preparePayment()
                step = payment == nil ? .submitted : .payment
            } else {
                step = .submitted
            }
            error = nil
        } catch {
            self.error = .wrap(error)
        }
    }

    /// Withdraws the application (allowed before approval).
    func cancelApplication() async {
        isSaving = true
        defer { isSaving = false }
        do {
            application = try await api.cancelApplication()
            step = .closed
            error = nil
        } catch {
            self.error = .wrap(error)
        }
    }

    // MARK: Payment and activation

    /// Under review and the server lets the applicant pay now (held until the decision).
    var canPayBeforeDecision: Bool {
        guard let application, application.isUnderReview, let payment = application.payment else { return false }
        return payment.canPayNow && payment.policyId != nil && payment.amountDue > 0
    }

    /// What `POST /payments` charges now: the premium (or balance) once approved, else the payment before the decision.
    private var payable: (policyId: String, amount: Int)? {
        guard let application else { return nil }
        if application.state == .approved, let policy = application.policy {
            if let payment = application.payment, payment.canPayNow, payment.amountDue > 0 { return (payment.policyId ?? policy.id, payment.amountDue) }
            return (policy.id, policy.amountDue)
        }
        if canPayBeforeDecision, let payment = application.payment, let id = payment.policyId { return (id, payment.amountDue) }
        return nil
    }

    private func preparePayment() {
        guard let payable else { return }
        guard payment?.policyId != payable.policyId || payment?.amount != payable.amount else { return }
        payment = PaymentViewModel(env: env, policyId: payable.policyId, amount: payable.amount, purpose: "subscription")
    }

    /// "Payer maintenant" on the status screen (before the decision, or a balance after approval).
    func payNow() {
        preparePayment()
        if payment != nil { step = .payment }
    }

    /// Before the decision the payment is optional: back to the status screen.
    func payLater() {
        step = .submitted
    }

    /// Message shown once a payment made before the decision succeeded (the server's when it sends one).
    var heldPaymentMessage: Message {
        if let message = application?.message, application?.payment?.held != nil { return message }
        return Message(level: .success, text: String(localized: "Paiement reçu et mis en attente. Votre dossier est en cours d'étude : votre contrat sera activé dès la validation par l'assureur.", bundle: .appLanguage))
    }

    /// The payment succeeded: held until the decision (file under review), a balance still due, or the contract is
    /// active (refresh the account: member number, permissions, card).
    func paymentSucceeded() async {
        if let refreshed = try? await api.application() {
            application = refreshed
            if refreshed.isUnderReview {
                heldPaymentConfirmed = true
                payment = nil
                step = .submitted
                return
            }
            if refreshed.state == .approved, (refreshed.payment?.topUpDue ?? 0) > 0 {
                payment = nil
                preparePayment()
                step = .payment
                return
            }
        }
        step = .paid
        await env.session.refreshUser()
    }

    var memberNumber: String? { user?.memberNumber }

    /// Downloads the invoice into protected storage, then opens QuickLook.
    func openInvoice() async {
        guard let policy = application?.policy else { return }
        isDownloadingInvoice = true
        defer { isDownloadingInvoice = false }
        do {
            let data = try await api.invoicePDF(policyId: policy.id)
            invoicePreviewURL = try ProtectedStorage.write(data, named: "Facture-\(policy.number).pdf")
        } catch {
            self.error = .wrap(error)
        }
    }
}
