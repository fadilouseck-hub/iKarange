import Foundation

/// In-process port of the server's underwriting engine (`docs/subscription/DESIGN.md` §2–3) for MockAPI and tests.
/// It runs on `mock-subscription.json`: SAMPLE matrix rates and provisional formulas, never the insurer's values.
/// FAKE server behaviour, kept out of the app: the real rules live on the server.
struct MockUnderwriting: Sendable {
    typealias Question = SubscriptionQuestionnaire.Question
    typealias Formula = MockSubscriptionFixture.Formula

    struct Assessment {
        var member: Estimate.Member
        var needsReview: Bool
    }

    let questionnaire: SubscriptionQuestionnaire
    private let matrix: [String: MockSubscriptionFixture.MatrixItem]
    private let families: [String: String]
    private let maxSurchargedFamilies: Int
    private let ageRules: MockSubscriptionFixture.Settings.AgeRules
    let formulas: [Formula]
    let memberNumberPrefix: String
    /// Medical case (1–4) → action (server setting `medicalCases`).
    let medicalCases: [Int: MockSubscriptionFixture.Settings.MedicalCase]
    /// BMI and blood-pressure levels that send the file to the medical adviser (server setting `biometrics`).
    private let bmiReview: Double
    private let bloodPressureReview: (systolic: Int, diastolic: Int)
    /// Server setting `autoApprove`: an application that needs no medical review is approved at submission.
    let autoApprove: Bool
    /// Server setting `payBeforeReview`: a file under review can be paid at once (held until the decision).
    let payBeforeReview: Bool

    /// Short labels of the yes/no items (as the server's ITEM_LABELS).
    private static let shortLabels = ["tabac": "Tabac", "alcool": "Alcool", "hospitalisation": "Hospitalisation", "operation": "Opération chirurgicale", "grossesse": "Grossesse"]
    static let disclaimer = "Estimation sous réserve de validation par l'assureur."

    init(fixture: MockSubscriptionFixture) {
        let settings = fixture.settings
        // As on the server, the staff settings shape the questionnaire the apps receive.
        var questionnaire = fixture.questionnaire
        if let adultAge = settings.adultAge { questionnaire.adultAge = adultAge }
        if let maxSpouses = settings.maxSpouses ?? questionnaire.rules?.maxSpouses { questionnaire.rules?.maxSpouses = maxSpouses }
        if let rules = settings.documentRules {
            for d in questionnaire.documents.indices {
                if let rule = rules[questionnaire.documents[d].kind] { questionnaire.documents[d].required = rule.required }
            }
            func apply(_ question: inout Question) {
                guard question.kind == .document, let rule = rules[question.id] ?? rules[question.documentKind ?? ""] else { return }
                question.required = rule.required
            }
            for s in questionnaire.sections.indices {
                for q in questionnaire.sections[s].questions.indices { apply(&questionnaire.sections[s].questions[q]) }
            }
            for q in questionnaire.general.indices { apply(&questionnaire.general[q]) }
        }
        self.questionnaire = questionnaire
        let defaults: [Int: MockSubscriptionFixture.Settings.MedicalCase] = [
            1: .init(action: .none, rate: nil), 2: .init(action: .none, rate: nil),
            3: .init(action: .surcharge, rate: 25), 4: .init(action: .refuse, rate: nil),
        ]
        medicalCases = settings.medicalCases.map { cases in
            Dictionary(uniqueKeysWithValues: cases.compactMap { key, value in Int(key).map { ($0, value) } })
        } ?? defaults
        bmiReview = settings.biometrics?.bmi?.review ?? 40
        let pressure = settings.biometrics?.bloodPressure?.review ?? [180, 110]
        bloodPressureReview = (pressure.first ?? 180, pressure.count > 1 ? pressure[1] : 110)
        matrix = fixture.matrix.items
        families = fixture.matrix.families
        maxSurchargedFamilies = fixture.matrix.rules?.maxSurchargedFamilies ?? fixture.settings.maxSurchargedFamilies ?? 2
        ageRules = fixture.settings.ageRules
        formulas = fixture.formulas
        memberNumberPrefix = fixture.settings.memberNumberPrefix
        autoApprove = fixture.settings.autoApprove ?? true
        payBeforeReview = fixture.settings.payBeforeReview ?? false
    }

    // MARK: Catalog

    var waitingPeriods: [String] {
        (questionnaire.rules?.waitingPeriods ?? []).map { "\($0.label) : \($0.months) mois" }
    }

    func products() -> [Product] {
        formulas.map { formula in
            Product(
                id: formula.id, name: formula.name, tagline: formula.tagline, description: formula.description,
                premiumFrom: formula.prices.filter { $0.beneficiary == "principal" }.map(\.amount).min(),
                highlight: formula.highlight, guarantees: formula.guarantees, coverageRates: [formula.coverageRate],
                territorialities: formula.territorialities, exclusions: [], waitingPeriods: waitingPeriods,
                deductibleLabel: nil, maxDependents: formula.maxDependents, provisional: formula.provisional,
                annualLimit: formula.annualLimit, prices: formula.prices, feesAmount: formula.feesAmount)
        }
    }

    func formula(_ id: String?) -> Formula? { formulas.first { $0.id == id } }

    private var allQuestions: [Question] { questionnaire.sections.flatMap(\.questions) }

    func question(_ id: String) -> Question? { allQuestions.first { $0.id == id } }

    // MARK: Validation (what the server lists in `missing`)

    func isAnswered(_ question: Question, _ answer: QuestionnaireAnswer?) -> Bool {
        let value = answer?.value.trimmingCharacters(in: .whitespaces) ?? ""
        guard !value.isEmpty else { return false }
        switch question.kind {
        case .boolean: return value == "true" || value == "false"
        case .pathologies: return value == "false" || (value == "true" && !(answer?.items ?? []).isEmpty)
        case .number:
            guard let number = Double(value.replacingOccurrences(of: ",", with: ".")) else { return false }
            return (question.min ?? -.infinity) <= number && number <= (question.max ?? .infinity)
        case .bloodPressure: return Self.bloodPressure(value) != nil
        case .choice: return question.options?.contains { $0.code == value } ?? true
        case .text, .document: return true
        }
    }

    func missing(productId: String?, members: [ApplicationMember], general: [QuestionnaireAnswer], documents: [ApplicationDocument]) -> [String] {
        var missing: [String] = []
        if formula(productId) == nil { missing.append("Formule") }
        if !members.contains(where: { $0.relation == .principal }) { missing.append("Assuré principal") }
        for member in members {
            // Partial members are accepted while drafting; their identity must be completed before submission.
            var fields: [String] = []
            if member.firstName.trimmingCharacters(in: .whitespaces).isEmpty { fields.append("prénom") }
            if member.lastName.trimmingCharacters(in: .whitespaces).isEmpty { fields.append("nom") }
            if member.birthDate == nil { fields.append("date de naissance") }
            if member.gender == nil { fields.append("sexe") }
            if !fields.isEmpty {
                let name = member.firstName.isEmpty ? member.relation.label : member.firstName
                missing.append("Informations de \(name) : \(fields.joined(separator: ", "))")
            }
            let answers = Dictionary(member.answers.map { ($0.questionId, $0) }, uniquingKeysWith: { $1 })
            for question in allQuestions where questionnaire.applies(question, gender: member.gender, birthDate: member.birthDate) {
                if question.kind == .document {
                    // Answered by the file attached to this beneficiary (required per `documentRules`).
                    if question.required, !documents.contains(where: { $0.memberRef == member.ref && $0.kind == (question.documentKind ?? "other") }) {
                        missing.append("Questionnaire de \(member.firstName) : \(question.label)")
                    }
                    continue
                }
                let answer = answers[question.id]
                let empty = (answer?.value ?? "").trimmingCharacters(in: .whitespaces).isEmpty
                if (question.required && !isAnswered(question, answer)) || (!empty && !isAnswered(question, answer)) {
                    missing.append("Questionnaire de \(member.firstName) : \(question.label)")
                }
            }
        }
        let generalAnswers = Dictionary(general.map { ($0.questionId, $0) }, uniquingKeysWith: { $1 })
        for question in questionnaire.general where question.required && !isAnswered(question, generalAnswers[question.id]) {
            missing.append("Questions générales : \(question.label)")
        }
        for document in requiredDocuments(members: members, documents: documents) where document.required && !document.provided {
            missing.append(document.label)
        }
        return missing
    }

    func requiredDocuments(members: [ApplicationMember], documents: [ApplicationDocument]) -> [RequiredDocument] {
        members.flatMap { member in
            questionnaire.documents(birthDate: member.birthDate).map { rule in
                RequiredDocument(
                    memberRef: member.ref, kind: rule.kind, label: "\(rule.label) — \(member.fullName)", required: rule.required,
                    provided: documents.contains { $0.memberRef == member.ref && $0.kind == rule.kind })
            }
        }
    }

    // MARK: Engine (assessMember)

    func assess(_ member: ApplicationMember, formula: Formula, today: Date = .now) -> Assessment {
        let age = member.birthDate.map { SubscriptionQuestionnaire.age(of: $0, on: today) }
        var messages: [Message] = []
        var needsReview = false
        var eligible = true
        if let age, age > ageRules.maxSubscriptionAge {
            eligible = false
            messages.append(Message(level: .error, text: "Limite d'âge de souscription : \(ageRules.maxSubscriptionAge) ans"))
        }
        if age == nil {
            messages.append(Message(level: .warning, text: "Date de naissance manquante."))
        }

        let beneficiary = switch member.relation {
        case .principal: "principal"
        case .spouse: "spouse"
        case .child, .other: "child"
        }
        // As on the server: no matching price row → 0, "Tarif manquant" and review by the insurer.
        let price = age.flatMap { age in formula.prices.first { $0.beneficiary == beneficiary && $0.ageMin <= age && age <= $0.ageMax }?.amount }
        if price == nil, eligible {
            needsReview = true
            messages.append(Message(level: .warning, text: "Tarif manquant : tarification par l'assureur."))
        }
        let base = price ?? 0

        // As on the server: every "yes" item gets a matrix level (1–4 or review); the medical case is the highest.
        // What each case does is the insurer's setting `medicalCases`: none, surcharge (rate), review or refuse.
        var levels = [1]
        var levelLabels: [Int: [String]] = [:]
        var exclusions: [String] = []
        var level3Families: [String: Int] = [:] // pathology family → highest matrix rate (only for the family limit)
        let answers = Dictionary(member.answers.map { ($0.questionId, $0) }, uniquingKeysWith: { $1 })

        func score(itemId: String, label: String) {
            func review() { needsReview = true }
            guard let item = matrix[itemId] else { return review() }
            let pathology = item.family != "lifestyle" && item.family != "history"
            if item.exclusion == true {
                levels.append(4)
                levelLabels[4, default: []].append(label)
                exclusions.append(label)
            } else if item.toDefine == true {
                review()
            } else if item.level2Allowed == true {
                levels.append(2)
                levelLabels[2, default: []].append(label)
            } else if let rate = item.level3Rate {
                levels.append(3)
                levelLabels[3, default: []].append(label)
                if pathology { level3Families[item.family] = max(level3Families[item.family] ?? 0, rate) }
            } else {
                review()
            }
        }

        for answer in member.answers where answer.value == "true" {
            guard let question = question(answer.questionId) else { continue }
            // Ignored answers and missing details are staff checks on the server, not shown to the applicant.
            guard questionnaire.applies(question, gender: member.gender, birthDate: member.birthDate, on: today) else { continue }
            switch question.kind {
            case .boolean:
                score(itemId: question.id, label: Self.shortLabels[question.id] ?? question.label)
            case .pathologies:
                for itemId in answer.items ?? [] {
                    score(itemId: itemId, label: question.items?.first { $0.id == itemId }?.label ?? itemId)
                }
            default:
                break
            }
        }

        // More than `maxSurchargedFamilies` pathology families at case 3: study by the medical adviser.
        if level3Families.count > maxSurchargedFamilies { needsReview = true }
        let medicalCase = levels.max() ?? 1
        var surcharges: [Estimate.Surcharge] = []
        switch medicalCases[medicalCase]?.action ?? .none {
        case .none:
            break
        case .surcharge:
            let rate = medicalCases[medicalCase]?.rate ?? 0
            if rate != 0 { surcharges.append(Estimate.Surcharge(label: "Questionnaire médical (cas \(medicalCase))", rate: rate)) }
        case .review:
            needsReview = true // staff reason "Questionnaire médical (cas N)"; the applicant sees "Étude complémentaire"
        case .refuse:
            if eligible {
                eligible = false
                let refused = (levelLabels[medicalCase] ?? []).reduce(into: [String]()) { if !$0.contains($1) { $0.append($1) } }
                messages.append(Message(level: .error, text: "Souscription refusée (questionnaire médical, cas \(medicalCase))" + (refused.isEmpty ? "" : " : " + refused.joined(separator: ", ")) + "."))
            }
        }
        if let age, (ageRules.surchargeFromAge...ageRules.surchargeToAge).contains(age) {
            surcharges.append(Estimate.Surcharge(label: "Âge (\(ageRules.surchargeFromAge)–\(ageRules.surchargeToAge) ans)", rate: ageRules.surchargeRate))
        }

        // Biometrics (adults): alert levels send the file to the medical adviser; consistency checks.
        if let age, age >= questionnaire.adultAge {
            if let height = Self.number(answers["heightCm"]), let weight = Self.number(answers["weightKg"]), height > 0 {
                let bmi = weight / pow(height / 100, 2)
                if bmi >= bmiReview { needsReview = true }
            }
            if let pressure = answers["bloodPressure"].flatMap({ Self.bloodPressure($0.value) }), pressure.systolic >= bloodPressureReview.systolic || pressure.diastolic >= bloodPressureReview.diastolic {
                needsReview = true
            }
        }
        // As on the server, an alert check is a review reason (shown to staff only).
        if answers["electrophoresis"]?.value == "SS", !(answers["sang"]?.items ?? []).contains("drepanocytose") {
            needsReview = true
        }

        // As on the server: an ineligible beneficiary is not priced (no surcharge, no exclusion, premium 0).
        if !eligible {
            surcharges = []
            exclusions = []
            messages.removeAll { $0.text.hasPrefix("Tarif manquant") }
        } else if needsReview {
            // The applicant only sees that the insurer will study the file (no item, no matrix value).
            messages.append(Message(level: .info, text: "Étude complémentaire par l'assureur."))
        }
        let rate = surcharges.reduce(0) { $0 + $1.rate }
        let premium = eligible ? Int((Double(base) * Double(100 + rate) / 100).rounded()) : 0
        return Assessment(
            member: Estimate.Member(
                ref: member.ref, fullName: member.fullName,
                relationLabel: member.relation == .principal ? "Assuré principal" : member.relation.label,
                age: age, eligible: eligible, basePremium: base, surchargeRate: rate, surchargeAmount: eligible ? premium - base : 0,
                premium: premium, surcharges: surcharges, exclusions: exclusions, messages: messages),
            needsReview: needsReview)
    }

    /// Application-level estimate and decision (`ineligible` > `review` > `surcharge` > `standard`).
    func estimate(members: [ApplicationMember], formula: Formula, final: Bool = false, today: Date = .now) -> Estimate {
        let assessments = members.map { assess($0, formula: formula, today: today) }
        let decision: String
        if assessments.contains(where: { !$0.member.eligible }) {
            decision = "ineligible"
        } else if assessments.contains(where: \.needsReview) {
            decision = "review"
        } else if assessments.contains(where: { $0.member.surchargeRate > 0 || !$0.member.exclusions.isEmpty }) {
            decision = "surcharge"
        } else {
            decision = "standard"
        }
        var messages = [final
            ? Message(level: .success, text: "Prime validée par l'assureur.")
            : Message(level: .info, text: Self.disclaimer)]
        if formula.provisional {
            messages.append(Message(level: .info, text: "Tarif provisoire : barème en attente de l'assureur."))
        }
        if !final, decision == "review" {
            messages.append(Message(level: .info, text: "Votre dossier sera étudié par l'assureur avant validation du tarif."))
        }
        if decision == "ineligible" {
            // As on the server: generic, the reason is on the beneficiary's card.
            let refused = assessments.filter { !$0.member.eligible }.count
            messages.append(Message(level: .error, text: refused > 1
                ? "Souscription suspendue pour \(refused) bénéficiaires."
                : "Souscription suspendue pour un des bénéficiaires."))
        }
        let fees = [Estimate.Fee(label: "Frais d'adhésion", amount: formula.feesAmount)]
        let premiums = assessments.filter(\.member.eligible).compactMap(\.member.premium).reduce(0, +)
        return Estimate(
            isFinal: final, provisionalPricing: formula.provisional, decisionCode: decision, eligible: decision != "ineligible",
            messages: messages, members: assessments.map(\.member), fees: fees,
            totalPremium: premiums + fees.reduce(0) { $0 + $1.amount }, periodLabel: "par an", waitingPeriods: waitingPeriods)
    }

    // MARK: Parsing

    static func number(_ answer: QuestionnaireAnswer?) -> Double? {
        answer.flatMap { Double($0.value.replacingOccurrences(of: ",", with: ".")) }
    }

    /// "120/80", or "12/8" normalized ×10.
    static func bloodPressure(_ value: String) -> (systolic: Int, diastolic: Int)? {
        let parts = value.split(separator: "/").map { Int($0.trimmingCharacters(in: .whitespaces)) }
        guard parts.count == 2, var systolic = parts[0], var diastolic = parts[1], systolic > 0, diastolic > 0 else { return nil }
        if systolic < 30 { systolic *= 10 }
        if diastolic < 30 { diastolic *= 10 }
        return (systolic, diastolic)
    }
}
