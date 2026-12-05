import Foundation

// Online subscription with underwriting approval (`docs/subscription/DESIGN.md` §5). Every premium, surcharge,
// exclusion, status and decision comes from the server; the app only collects answers and renders results.

struct Option: Codable, Hashable, Sendable, Identifiable {
    var id: String { code }
    let code: String
    let label: String
}

/// A formula of the barème de cotation (`GET /products`, ids `frm_<id>`).
struct Product: Codable, Hashable, Sendable, Identifiable {
    /// Annual price for one beneficiary type and age band (inclusive bounds), XOF.
    struct Price: Codable, Hashable, Sendable {
        let beneficiary: String
        let ageMin: Int
        let ageMax: Int
        let amount: Int
    }

    let id: String
    let name: String
    let tagline: String?
    let description: String?
    /// Indicative "à partir de" premium in XOF, display only.
    let premiumFrom: Int?
    let highlight: Bool?
    let guarantees: [Guarantee]
    let coverageRates: [Int]
    let territorialities: [Option]
    let exclusions: [String]
    let waitingPeriods: [String]
    let deductibleLabel: String?
    let maxDependents: Int?
    /// True while the insurer's real barème has not been entered: shown as "Tarif provisoire".
    let provisional: Bool?
    let annualLimit: Int?
    let prices: [Price]?
    let feesAmount: Int?

    var isProvisional: Bool { provisional == true }
}

// MARK: - Questionnaire (`GET /subscription/questionnaire`)

struct SubscriptionQuestionnaire: Codable, Equatable, Sendable {
    struct Declaration: Codable, Equatable, Sendable {
        let version: String
        let text: String
    }

    struct Section: Codable, Equatable, Sendable, Identifiable {
        let id: String
        let title: String
        var questions: [Question]
    }

    struct Item: Codable, Hashable, Sendable, Identifiable {
        let id: String
        let label: String
    }

    struct Question: Codable, Equatable, Sendable, Identifiable {
        enum Kind: String, Codable, Sendable {
            case boolean, text, number, choice, bloodPressure = "blood_pressure", pathologies
            /// An attachment for this beneficiary (e.g. the vaccination booklet), uploaded like the documents step.
            case document

            /// Forward compatibility: a kind this build does not know is rendered as free text.
            init(from decoder: Decoder) throws {
                let raw = try decoder.singleValueContainer().decode(String.self)
                self = Kind(rawValue: raw) ?? .text
            }
        }

        let id: String
        let label: String
        var kind: Kind
        var required: Bool
        /// "F" or "M": the question only applies to that sex.
        let sex: String?
        let minAge: Int?
        let unit: String?
        let min: Double?
        let max: Double?
        let help: String?
        /// Label of the free-text detail asked when the answer is "Oui".
        let detailLabel: String?
        let options: [Option]?
        let items: [Item]?
        /// Kind `document`: the document kind it attaches (e.g. "vaccination").
        var documentKind: String?
    }

    struct DocumentRule: Codable, Equatable, Sendable, Identifiable {
        enum AppliesTo: String, Codable, Sendable {
            case all, adult, minor

            init(from decoder: Decoder) throws {
                let raw = try decoder.singleValueContainer().decode(String.self)
                self = AppliesTo(rawValue: raw) ?? .all
            }
        }

        var id: String { kind }
        let kind: String
        let label: String
        let appliesTo: AppliesTo
        var required: Bool
    }

    struct WaitingPeriod: Codable, Equatable, Sendable {
        let code: String
        let label: String
        let months: Int
    }

    struct AgeSurcharge: Codable, Equatable, Sendable {
        let fromAge: Int
        let toAge: Int
        let rate: Int
    }

    struct Rules: Codable, Equatable, Sendable {
        let maxSubscriptionAge: Int?
        /// Staff-editable (Barèmes de cotation › Paramètres); absent on an older server.
        var maxSpouses: Int?
        let maxRenewalAge: Int?
        let ageSurcharge: AgeSurcharge?
        let waitingPeriods: [WaitingPeriod]?
    }

    let version: String
    let declaration: Declaration
    var adultAge: Int
    var sections: [Section]
    var general: [Question]
    var documents: [DocumentRule]
    var rules: Rules?

    /// Age in whole years on `date` (subscription date = today).
    static func age(of birthDate: LocalDay, on date: Date = .now, calendar: Calendar = .current) -> Int {
        calendar.dateComponents([.year], from: birthDate.date, to: date).year ?? 0
    }

    /// A question applies when its `sex` (if any) matches and the beneficiary is at least `minAge` (if any).
    /// Unknown sex or birth date (partial draft member): sex- or age-restricted questions do not apply, as on the server.
    func applies(_ question: Question, gender: Gender?, birthDate: LocalDay?, on date: Date = .now) -> Bool {
        if let sex = question.sex, !sex.isEmpty, sex != gender?.rawValue { return false }
        if let minAge = question.minAge {
            guard let birthDate, Self.age(of: birthDate, on: date) >= minAge else { return false }
        }
        return true
    }

    /// Documents expected for a beneficiary (`appliesTo`: all, adult ≥ `adultAge`, minor < `adultAge`).
    /// Unknown birth date: the adult documents, as on the server.
    func documents(birthDate: LocalDay?, on date: Date = .now) -> [DocumentRule] {
        let adult = birthDate.map { Self.age(of: $0, on: date) >= adultAge } ?? true
        return documents.filter { rule in
            switch rule.appliesTo {
            case .all: true
            case .adult: adult
            case .minor: !adult
            }
        }
    }
}

/// One answer, as sent to and echoed by the server. `value` is "true"/"false", the text, the number,
/// the option code or "sys/dia"; `items` only for `pathologies` answered "true".
struct QuestionnaireAnswer: Codable, Hashable, Sendable {
    var questionId: String
    var value: String
    var items: [String]?
    var detail: String?
}

// MARK: - Beneficiaries

/// Relation of a family member already covered (`/dependents`, `/dependents/requests`).
enum Relation: String, Codable, Sendable, CaseIterable, Identifiable {
    case spouse, child, other
    var id: String { rawValue }
    var label: String {
        switch self {
        case .spouse: String(localized: "Conjoint(e)", bundle: .appLanguage)
        case .child: String(localized: "Enfant", bundle: .appLanguage)
        case .other: String(localized: "Autre ayant droit", bundle: .appLanguage)
        }
    }

    init(from decoder: Decoder) throws {
        let raw = try decoder.singleValueContainer().decode(String.self)
        self = Relation(rawValue: raw) ?? .other
    }
}

/// A family member described in an app form (dependant addition request).
struct QuoteMember: Codable, Equatable, Sendable, Identifiable {
    var id = UUID()
    var firstName: String
    var lastName: String
    var relation: Relation
    var birthDate: LocalDay
    var gender: Gender

    enum CodingKeys: String, CodingKey { case firstName, lastName, relation, birthDate, gender }
}

/// Relation of a beneficiary inside an application: exactly one principal, at most one spouse.
enum MemberRelation: String, Codable, Sendable, CaseIterable, Identifiable {
    case principal, spouse, child
    /// A value this build does not know (sent back unchanged is not needed: the server owns it).
    case other

    var id: String { rawValue }
    var label: String {
        switch self {
        case .principal: String(localized: "Assuré(e) principal(e)", bundle: .appLanguage)
        case .spouse: String(localized: "Conjoint(e)", bundle: .appLanguage)
        case .child: String(localized: "Enfant", bundle: .appLanguage)
        case .other: String(localized: "Autre ayant droit", bundle: .appLanguage)
        }
    }

    init(from decoder: Decoder) throws {
        let raw = try decoder.singleValueContainer().decode(String.self)
        self = MemberRelation(rawValue: raw) ?? .other
    }
}

/// A beneficiary of the application. The API accepts partial members while drafting and echoes them unchanged
/// (`null` names, birth date or sex): such a member decodes with empty names and a nil birth date / sex, is sent back
/// as is (never with invented values) and must be completed before the questionnaire.
struct ApplicationMember: Codable, Equatable, Sendable, Identifiable {
    var id: String { ref }
    /// Chosen by the app (`m1`, `m2`…), stable, echoed by the server.
    var ref: String
    var relation: MemberRelation
    var firstName: String
    var lastName: String
    var birthDate: LocalDay?
    var gender: Gender?
    var answers: [QuestionnaireAnswer]

    var fullName: String { "\(firstName) \(lastName)".trimmingCharacters(in: .whitespaces) }
    /// Age in whole years today, nil while the birth date is unknown.
    var age: Int? { birthDate.map { SubscriptionQuestionnaire.age(of: $0) } }
    /// First name, last name, birth date and sex are known (required before the questionnaire).
    var isComplete: Bool {
        !firstName.trimmingCharacters(in: .whitespaces).isEmpty && !lastName.trimmingCharacters(in: .whitespaces).isEmpty
            && birthDate != nil && gender != nil
    }

    init(ref: String, relation: MemberRelation, firstName: String, lastName: String, birthDate: LocalDay?, gender: Gender?, answers: [QuestionnaireAnswer] = []) {
        self.ref = ref
        self.relation = relation
        self.firstName = firstName
        self.lastName = lastName
        self.birthDate = birthDate
        self.gender = gender
        self.answers = answers
    }

    enum CodingKeys: String, CodingKey { case ref, relation, firstName, lastName, birthDate, gender, answers }

    init(from decoder: Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        ref = try container.decode(String.self, forKey: .ref)
        relation = try container.decode(MemberRelation.self, forKey: .relation)
        firstName = try container.decodeIfPresent(String.self, forKey: .firstName) ?? ""
        lastName = try container.decodeIfPresent(String.self, forKey: .lastName) ?? ""
        birthDate = try container.decodeIfPresent(LocalDay.self, forKey: .birthDate)
        gender = try container.decodeIfPresent(Gender.self, forKey: .gender)
        answers = try container.decodeIfPresent([QuestionnaireAnswer].self, forKey: .answers) ?? []
    }
}

// MARK: - Application (`/subscription/application`)

/// `PUT /subscription/application` body. Partial members/answers are accepted while drafting.
struct ApplicationUpdate: Codable, Equatable, Sendable {
    var productId: String
    var coverageRate: Int?
    var territoriality: String?
    var members: [ApplicationMember]
    var general: [QuestionnaireAnswer]
}

struct ApplicationDocument: Codable, Equatable, Sendable, Identifiable {
    let id: String
    let memberRef: String
    let kind: String
    let label: String?
    let fileName: String?
    let createdAt: Date?
}

struct RequiredDocument: Codable, Equatable, Sendable {
    let memberRef: String
    let kind: String
    let label: String
    let required: Bool
    let provided: Bool
}

/// The contract created at approval, to be paid (`pending_payment`).
struct ApplicationPolicy: Codable, Equatable, Sendable {
    let id: String
    let number: String
    let amountDue: Int
    let status: ServerStatus
    let paymentLinkSentTo: String?
}

/// Payment state of an application (`ApplicationPayment`; absent on an older server). With the insurer's setting
/// `payBeforeReview`, a file under review can be paid at once: the payment is held until the decision.
struct ApplicationPayment: Codable, Equatable, Sendable {
    struct Held: Codable, Equatable, Sendable {
        let amount: Int
        let paidAt: Date?
    }

    struct Refund: Codable, Equatable, Sendable {
        let amount: Int
        /// `due` (to be refunded by the insurer) or `refunded`.
        let status: ServerStatus
        let refundedAt: Date?

        var isDone: Bool { status.code == "refunded" }
    }

    let canPayNow: Bool
    /// `policyId` for `POST /payments` (a provisional contract before the decision).
    let policyId: String?
    /// Charged by `POST /payments` now (0 when nothing can be paid).
    let amountDue: Int
    let held: Held?
    /// Still to pay after an approval above the held payment.
    let topUpDue: Int
    let refund: Refund?
}

struct Application: Codable, Equatable, Sendable, Identifiable {
    enum Status: Equatable, Sendable {
        case draft, submitted, infoRequested, approved, active, rejected, cancelled
        case unknown(String)

        init(code: String) {
            switch code {
            case "draft": self = .draft
            case "submitted": self = .submitted
            case "info_requested": self = .infoRequested
            case "approved": self = .approved
            case "active": self = .active
            case "rejected": self = .rejected
            case "cancelled": self = .cancelled
            default: self = .unknown(code)
            }
        }
    }

    let id: String
    let number: String
    let status: ServerStatus
    let productId: String?
    let productName: String?
    let coverageRate: Int?
    let territoriality: String?
    let members: [ApplicationMember]
    let general: [QuestionnaireAnswer]
    let documents: [ApplicationDocument]
    let requiredDocuments: [RequiredDocument]
    let missing: [String]
    let estimate: Estimate?
    let canEdit: Bool
    let canSubmit: Bool
    /// Staff's request for information, the rejection reason or the approval note.
    let message: Message?
    let submittedAt: Date?
    let decidedAt: Date?
    let policy: ApplicationPolicy?
    let payment: ApplicationPayment?

    var state: Status { Status(code: status.code) }

    /// Under review (submitted / information requested): the insurer has not decided yet.
    var isUnderReview: Bool { state == .submitted || state == .infoRequested }

    enum CodingKeys: String, CodingKey {
        case id, number, status, productId, productName, coverageRate, territoriality, members, general, documents
        case requiredDocuments, missing, estimate, canEdit, canSubmit, message, submittedAt, decidedAt, policy, payment
    }

    init(
        id: String, number: String, status: ServerStatus, productId: String?, productName: String?, coverageRate: Int?,
        territoriality: String?, members: [ApplicationMember], general: [QuestionnaireAnswer], documents: [ApplicationDocument],
        requiredDocuments: [RequiredDocument], missing: [String], estimate: Estimate?, canEdit: Bool, canSubmit: Bool,
        message: Message?, submittedAt: Date?, decidedAt: Date?, policy: ApplicationPolicy?, payment: ApplicationPayment? = nil
    ) {
        self.id = id
        self.number = number
        self.status = status
        self.productId = productId
        self.productName = productName
        self.coverageRate = coverageRate
        self.territoriality = territoriality
        self.members = members
        self.general = general
        self.documents = documents
        self.requiredDocuments = requiredDocuments
        self.missing = missing
        self.estimate = estimate
        self.canEdit = canEdit
        self.canSubmit = canSubmit
        self.message = message
        self.submittedAt = submittedAt
        self.decidedAt = decidedAt
        self.policy = policy
        self.payment = payment
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        id = try c.decode(String.self, forKey: .id)
        number = try c.decode(String.self, forKey: .number)
        status = try c.decode(ServerStatus.self, forKey: .status)
        productId = try c.decodeIfPresent(String.self, forKey: .productId)
        productName = try c.decodeIfPresent(String.self, forKey: .productName)
        coverageRate = try c.decodeIfPresent(Int.self, forKey: .coverageRate)
        territoriality = try c.decodeIfPresent(String.self, forKey: .territoriality)
        members = try c.decodeIfPresent([ApplicationMember].self, forKey: .members) ?? []
        general = try c.decodeIfPresent([QuestionnaireAnswer].self, forKey: .general) ?? []
        documents = try c.decodeIfPresent([ApplicationDocument].self, forKey: .documents) ?? []
        requiredDocuments = try c.decodeIfPresent([RequiredDocument].self, forKey: .requiredDocuments) ?? []
        missing = try c.decodeIfPresent([String].self, forKey: .missing) ?? []
        estimate = try c.decodeIfPresent(Estimate.self, forKey: .estimate)
        canEdit = try c.decodeIfPresent(Bool.self, forKey: .canEdit) ?? false
        canSubmit = try c.decodeIfPresent(Bool.self, forKey: .canSubmit) ?? false
        message = try c.decodeIfPresent(Message.self, forKey: .message)
        submittedAt = try c.decodeIfPresent(Date.self, forKey: .submittedAt)
        decidedAt = try c.decodeIfPresent(Date.self, forKey: .decidedAt)
        policy = try c.decodeIfPresent(ApplicationPolicy.self, forKey: .policy)
        // Additive: an older server does not send it, and a malformed one must not hide the application.
        payment = (try? c.decodeIfPresent(ApplicationPayment.self, forKey: .payment)) ?? nil
    }
}

/// `GET /subscription/application` → the latest non-cancelled application of the user, or null.
struct ApplicationEnvelope: Codable, Equatable, Sendable {
    let application: Application?
}

struct ApplicationDocumentCreate: Codable, Sendable {
    let memberRef: String
    let kind: String
    let uploadId: String
}

struct ApplicationSubmit: Codable, Sendable {
    let declarationVersion: String
    let acceptedDeclaration: Bool
}

// MARK: - Estimate

/// Premium computed by the server with the barème and the medical matrix. `isFinal` once staff approved.
struct Estimate: Codable, Equatable, Sendable {
    enum Decision: Equatable, Sendable {
        case standard, surcharge, review, ineligible
        case unknown(String)

        init(code: String) {
            switch code {
            case "standard": self = .standard
            case "surcharge": self = .surcharge
            case "review": self = .review
            case "ineligible": self = .ineligible
            default: self = .unknown(code)
            }
        }
    }

    struct Surcharge: Codable, Hashable, Sendable {
        let label: String
        /// Integer percentage.
        let rate: Int
    }

    struct Fee: Codable, Hashable, Sendable {
        let label: String
        let amount: Int
    }

    struct Member: Codable, Equatable, Sendable, Identifiable {
        var id: String { ref }
        let ref: String
        let fullName: String
        let relationLabel: String
        let age: Int?
        let eligible: Bool
        /// Barème price. 0 when no price row matches ("Tarif manquant", with a warning message): see `isPriceMissing`.
        /// Optional only for tolerance (an older payload may send null).
        let basePremium: Int?
        let surchargeRate: Int
        let surchargeAmount: Int?
        let premium: Int?
        let surcharges: [Surcharge]
        let exclusions: [String]
        let messages: [Message]

        /// No price row matches this beneficiary (the server sends 0, or null): the premium will be set by the insurer,
        /// so the amounts are shown as "—" rather than "0 FCFA". Ineligible beneficiaries are not priced at all.
        var isPriceMissing: Bool { eligible && (basePremium ?? 0) == 0 }

        enum CodingKeys: String, CodingKey {
            case ref, fullName, relationLabel, age, eligible, basePremium, surchargeRate, surchargeAmount, premium, surcharges, exclusions, messages
        }

        init(ref: String, fullName: String, relationLabel: String, age: Int?, eligible: Bool, basePremium: Int?, surchargeRate: Int,
             surchargeAmount: Int?, premium: Int?, surcharges: [Surcharge], exclusions: [String], messages: [Message]) {
            self.ref = ref
            self.fullName = fullName
            self.relationLabel = relationLabel
            self.age = age
            self.eligible = eligible
            self.basePremium = basePremium
            self.surchargeRate = surchargeRate
            self.surchargeAmount = surchargeAmount
            self.premium = premium
            self.surcharges = surcharges
            self.exclusions = exclusions
            self.messages = messages
        }

        init(from decoder: Decoder) throws {
            let c = try decoder.container(keyedBy: CodingKeys.self)
            ref = try c.decode(String.self, forKey: .ref)
            fullName = try c.decode(String.self, forKey: .fullName)
            relationLabel = try c.decodeIfPresent(String.self, forKey: .relationLabel) ?? ""
            age = try c.decodeIfPresent(Int.self, forKey: .age)
            eligible = try c.decodeIfPresent(Bool.self, forKey: .eligible) ?? true
            basePremium = try c.decodeIfPresent(Int.self, forKey: .basePremium)
            surchargeRate = try c.decodeIfPresent(Int.self, forKey: .surchargeRate) ?? 0
            surchargeAmount = try c.decodeIfPresent(Int.self, forKey: .surchargeAmount)
            premium = try c.decodeIfPresent(Int.self, forKey: .premium)
            surcharges = try c.decodeIfPresent([Surcharge].self, forKey: .surcharges) ?? []
            exclusions = try c.decodeIfPresent([String].self, forKey: .exclusions) ?? []
            messages = try c.decodeIfPresent([Message].self, forKey: .messages) ?? []
        }
    }

    let isFinal: Bool
    let provisionalPricing: Bool
    let decisionCode: String?
    let eligible: Bool
    let messages: [Message]
    let members: [Member]
    let fees: [Fee]
    let totalPremium: Int
    let periodLabel: String
    let waitingPeriods: [String]

    var decision: Decision? { decisionCode.map(Decision.init(code:)) }

    enum CodingKeys: String, CodingKey {
        case isFinal = "final"
        case decisionCode = "decision"
        case provisionalPricing, eligible, messages, members, fees, totalPremium, periodLabel, waitingPeriods
    }

    init(isFinal: Bool, provisionalPricing: Bool, decisionCode: String?, eligible: Bool, messages: [Message], members: [Member],
         fees: [Fee], totalPremium: Int, periodLabel: String, waitingPeriods: [String]) {
        self.isFinal = isFinal
        self.provisionalPricing = provisionalPricing
        self.decisionCode = decisionCode
        self.eligible = eligible
        self.messages = messages
        self.members = members
        self.fees = fees
        self.totalPremium = totalPremium
        self.periodLabel = periodLabel
        self.waitingPeriods = waitingPeriods
    }

    init(from decoder: Decoder) throws {
        let c = try decoder.container(keyedBy: CodingKeys.self)
        isFinal = try c.decodeIfPresent(Bool.self, forKey: .isFinal) ?? false
        provisionalPricing = try c.decodeIfPresent(Bool.self, forKey: .provisionalPricing) ?? false
        decisionCode = try c.decodeIfPresent(String.self, forKey: .decisionCode)
        eligible = try c.decodeIfPresent(Bool.self, forKey: .eligible) ?? true
        messages = try c.decodeIfPresent([Message].self, forKey: .messages) ?? []
        members = try c.decodeIfPresent([Member].self, forKey: .members) ?? []
        fees = try c.decodeIfPresent([Fee].self, forKey: .fees) ?? []
        totalPremium = try c.decodeIfPresent(Int.self, forKey: .totalPremium) ?? 0
        periodLabel = try c.decodeIfPresent(String.self, forKey: .periodLabel) ?? ""
        waitingPeriods = try c.decodeIfPresent([String].self, forKey: .waitingPeriods) ?? []
    }
}

extension SubscriptionQuestionnaire {
    /// Servers deployed before the `document` kind send the vaccination question as free text ("attach the booklet…"):
    /// show it as the optional attachment it is meant to be. Otherwise `required` is the server's (staff set it in the
    /// back office, Barèmes de cotation › Paramètres): the app never overrides it.
    func withLegacyAttachments() -> SubscriptionQuestionnaire {
        var copy = self
        for s in copy.sections.indices {
            for q in copy.sections[s].questions.indices
            where copy.sections[s].questions[q].id == "vaccins" && copy.sections[s].questions[q].kind == .text {
                copy.sections[s].questions[q].kind = .document
                copy.sections[s].questions[q].documentKind = "vaccination"
                copy.sections[s].questions[q].required = false
            }
        }
        return copy
    }
}
