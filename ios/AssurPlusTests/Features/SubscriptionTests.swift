import Foundation
import Testing
@testable import AssurPlus

/// Online subscription with underwriting approval, against the in-process MockServer (SAMPLE matrix,
/// provisional formulas of `mock-subscription.json`).
@MainActor
@Suite("Subscription application & payment")
struct SubscriptionTests {
    private static let child = (first: "Awa", birth: LocalDay(year: 2020, month: 3, day: 1))

    /// A freshly registered applicant (no OTP), signed in, without contract.
    /// `settings`: other staff settings (Barèmes de cotation › Paramètres) for the mock server.
    private func newApplicant(email: String = "ndeye.fall@example.com", settings: ((inout [String: Any]) -> Void)? = nil) async throws -> AppEnvironment {
        let env = try settings.map { makeMockEnvironment(transport: MockServer(latency: .zero, subscription: try MockFixtures.subscription(settings: $0))) }
            ?? makeMockEnvironment()
        env.session.didAuthenticate(try await env.api.register(RegisterRequest(
            firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
            email: email, phone: "+221781112233", address: "Mermoz", city: "Dakar", password: "motdepasse",
            cguVersion: "CGU-2026-01")))
        return env
    }

    private func loadedModel(_ env: AppEnvironment) async -> SubscriptionViewModel {
        let model = SubscriptionViewModel(env: env)
        await model.load()
        return model
    }

    private func question(_ model: SubscriptionViewModel, _ id: String) throws -> SubscriptionQuestionnaire.Question {
        let questionnaire = try #require(model.questionnaire)
        return try #require((questionnaire.sections.flatMap(\.questions) + questionnaire.general).first { $0.id == id })
    }

    /// Answers every applicable question of the current page: "Non", valid numbers and texts, except `yes`
    /// (question id → items, empty for a boolean).
    private func answerPage(_ model: SubscriptionViewModel, yes: [String: [String]] = [:]) {
        let ref = model.questionnaireMember?.ref
        let questions = model.questionnaireMember.map { model.applicableQuestions(for: $0) } ?? model.generalQuestions
        for question in questions {
            switch question.kind {
            case .boolean:
                model.setValue(yes[question.id] == nil ? "false" : "true", for: question, member: ref)
            case .pathologies:
                if let items = yes[question.id] {
                    model.setValue("true", for: question, member: ref)
                    for item in items { model.toggleItem(item, for: question, member: ref) }
                } else {
                    model.setValue("false", for: question, member: ref)
                }
            case .number:
                model.setValue(question.id == "heightCm" ? "165" : "62", for: question, member: ref)
            case .text where question.required:
                model.setValue("Comptable", for: question, member: ref)
            default:
                break
            }
        }
    }

    /// Formula → beneficiaries (+ one child) → questionnaires → documents, with the principal's "yes" answers.
    private func fillApplication(_ env: AppEnvironment, productId: String = "frm_1", principalYes: [String: [String]] = [:]) async throws -> SubscriptionViewModel {
        let model = await loadedModel(env)
        #expect(model.step == .formula)
        model.select(product: model.products.first { $0.id == productId })
        await model.next()
        #expect(model.step == .beneficiaries)
        model.addMember(relation: .child, firstName: Self.child.first, lastName: "Fall", birthDate: Self.child.birth, gender: .female)
        await model.next()
        #expect(model.step == .questionnaire)
        answerPage(model, yes: principalYes) // principal
        await model.next()
        answerPage(model) // child
        await model.next()
        #expect(model.questionnaireMember == nil)
        answerPage(model) // general questions
        await model.next()
        #expect(model.step == .documents)
        let sample = try #require(DocumentSource.fromImages([MockDocuments.sampleDocument(title: "Exemple")], baseName: "doc"))
        for member in model.members {
            for rule in model.documentRules(for: member) where rule.required {
                await model.upload(sample, member: member.ref, kind: rule.kind)
            }
        }
        #expect(model.missingDocuments.isEmpty)
        return model
    }

    // MARK: Questionnaire

    @Test func legacyVaccinationTextBecomesAnAttachment() throws {
        let json = #"{"version":"Q1","declaration":{"version":"D1","text":"x"},"adultAge":18,"sections":[{"id":"vaccines","title":"Vaccinations","questions":[{"id":"vaccins","label":"Vaccins effectués","kind":"text","required":false}]}],"general":[],"documents":[]}"#
        let decoded = try JSONCoding.decoder().decode(SubscriptionQuestionnaire.self, from: Data(json.utf8)).withLegacyAttachments()
        let question = try #require(decoded.sections.first?.questions.first)
        #expect(question.kind == .document && question.documentKind == "vaccination")
    }

    @Test func severalSpousesUpToTheLimit() async throws {
        let env = try await newApplicant()
        let model = await loadedModel(env)
        #expect(model.maxSpouses == 4) // mock fixture `rules.maxSpouses`
        for index in 1...model.maxSpouses {
            #expect(model.canAddSpouse)
            model.addMember(relation: .spouse, firstName: "Épouse \(index)", lastName: "Diop", birthDate: LocalDay(year: 1990, month: 1, day: index), gender: .female)
        }
        #expect(model.spouseCount == model.maxSpouses)
        #expect(!model.canAddSpouse)
    }

    /// The limit comes from the server (staff set it in the back office), not from the app.
    @Test func spouseLimitFollowsTheServer() async throws {
        let env = makeMockEnvironment(transport: QuestionnaireRulesOverride(maxSpouses: 2))
        env.session.didAuthenticate(try await env.api.register(RegisterRequest(
            firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
            email: "ndeye.fall@example.com", phone: "+221781112233", address: "Mermoz", city: "Dakar", password: "motdepasse",
            cguVersion: "CGU-2026-01")))
        let model = await loadedModel(env)
        #expect(model.maxSpouses == 2)
        model.addMember(relation: .spouse, firstName: "Awa", lastName: "Diop", birthDate: LocalDay(year: 1990, month: 1, day: 1), gender: .female)
        model.addMember(relation: .spouse, firstName: "Fatou", lastName: "Diop", birthDate: LocalDay(year: 1991, month: 1, day: 1), gender: .female)
        #expect(!model.canAddSpouse)
        model.addMember(relation: .spouse, firstName: "Coumba", lastName: "Diop", birthDate: LocalDay(year: 1992, month: 1, day: 1), gender: .female)
        #expect(model.spouseCount == 2)

        // An older server without the field: the app falls back to 4.
        let old = makeMockEnvironment(transport: QuestionnaireRulesOverride(maxSpouses: nil))
        old.session.didAuthenticate(try await old.api.register(RegisterRequest(
            firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
            email: "ndeye.fall@example.com", phone: "+221781112233", address: "Mermoz", city: "Dakar", password: "motdepasse",
            cguVersion: "CGU-2026-01")))
        #expect(await loadedModel(old).maxSpouses == SubscriptionViewModel.defaultMaxSpouses)
    }

    @Test func questionnaireApplicabilityBySexAndAge() async throws {
        let env = try await newApplicant()
        let model = await loadedModel(env)
        let questionnaire = try #require(model.questionnaire)
        let gynecology = try question(model, "gynecologie")
        let tobacco = try question(model, "tabac")
        let profession = try question(model, "profession")
        let adult = LocalDay(year: 1990, month: 1, day: 1)
        let teenager = LocalDay(date: Calendar.current.date(byAdding: .year, value: -14, to: .now)!)
        #expect(questionnaire.applies(gynecology, gender: .female, birthDate: adult))
        #expect(!questionnaire.applies(gynecology, gender: .male, birthDate: adult))
        #expect(!questionnaire.applies(gynecology, gender: .female, birthDate: Self.child.birth)) // minAge 12
        #expect(questionnaire.applies(tobacco, gender: .male, birthDate: teenager))
        #expect(!questionnaire.applies(tobacco, gender: .male, birthDate: Self.child.birth))
        #expect(!questionnaire.applies(profession, gender: .male, birthDate: teenager)) // minAge 18

        model.addMember(relation: .child, firstName: Self.child.first, lastName: "Fall", birthDate: Self.child.birth, gender: .female)
        let child = try #require(model.members.last)
        let ids = Set(model.applicableQuestions(for: child).map(\.id))
        #expect(ids.isDisjoint(with: ["tabac", "alcool", "profession", "bloodPressure", "gynecologie", "grossesse"]))
        #expect(ids.isSuperset(of: ["heightCm", "weightKg", "hospitalisation", "coeur", "sang"]))
        let principal = try #require(model.principal)
        #expect(model.applicableQuestions(for: principal).contains { $0.id == "grossesse" })

        // Documents per beneficiary: ID for adults, birth certificate for minors.
        #expect(model.documentRules(for: principal).map(\.kind) == ["photo", "identity", "vaccination"])
        #expect(model.documentRules(for: child).map(\.kind) == ["photo", "birth_certificate", "vaccination"])
    }

    @Test func unknownValuesFallBack() throws {
        let decoder = JSONCoding.decoder()
        let question = try decoder.decode(SubscriptionQuestionnaire.Question.self, from: Data(#"{"id":"x","label":"X","kind":"date_range","required":true}"#.utf8))
        #expect(question.kind == .text) // unknown kind → text
        let member = try decoder.decode(ApplicationMember.self, from: Data(#"{"ref":"m9","relation":"parent","firstName":"A","lastName":"B","birthDate":"1950-01-01","gender":"M"}"#.utf8))
        #expect(member.relation == .other)
        #expect(member.answers.isEmpty)
        // A partial member as the server echoes it (null names, birth date and sex are accepted while drafting).
        let partial = try decoder.decode(ApplicationMember.self, from: Data(#"{"ref":"m2","gender":null,"answers":[],"lastName":"Revue","relation":"child","birthDate":null,"firstName":null}"#.utf8))
        #expect(partial.firstName.isEmpty && partial.lastName == "Revue" && partial.birthDate == nil && partial.gender == nil)
        #expect(!partial.isComplete)
        let message = try decoder.decode(Message.self, from: Data(#"{"level":"critical","text":"…"}"#.utf8))
        #expect(message.level == .info)
        #expect(Application.Status(code: "on_hold") == .unknown("on_hold"))
        #expect(Estimate.Decision(code: "review") == .review)
    }

    @Test func requiredAnswersAndValidation() async throws {
        let env = try await newApplicant()
        let model = await loadedModel(env)
        await model.next() // formula → beneficiaries
        await model.next() // → questionnaire (principal only)
        #expect(model.step == .questionnaire)
        #expect(!model.canContinue)
        #expect(!model.currentPageMissing.isEmpty)
        answerPage(model)
        #expect(model.canContinue)

        let height = try question(model, "heightCm")
        model.setValue("400", for: height, member: "m1")
        #expect(!model.canContinue)
        #expect(model.validationMessage(height, answer: model.answer(height, member: "m1")) != nil)
        model.setValue("165", for: height, member: "m1")

        let pressure = try question(model, "bloodPressure") // optional, but must be valid when given
        model.setValue("12-8", for: pressure, member: "m1")
        #expect(!model.canContinue)
        model.setValue("12/8", for: pressure, member: "m1")
        #expect(model.canContinue)

        let tobacco = try question(model, "tabac")
        model.setValue("", for: tobacco, member: "m1")
        #expect(model.currentPageMissing.map(\.id) == ["tabac"])
    }

    @Test func pathologiesYesRequiresAnItem() async throws {
        let env = try await newApplicant()
        let model = await loadedModel(env)
        await model.next()
        await model.next()
        answerPage(model)
        let heart = try question(model, "coeur")
        model.setValue("true", for: heart, member: "m1")
        #expect(!model.canContinue)
        #expect(model.validationMessage(heart, answer: model.answer(heart, member: "m1")) == "Cochez au moins une affection.")
        model.toggleItem("hypertension", for: heart, member: "m1")
        #expect(model.canContinue)
        model.toggleItem("hypertension", for: heart, member: "m1")
        #expect(!model.canContinue)
        model.setValue("false", for: heart, member: "m1")
        #expect(model.canContinue)
    }

    // MARK: Estimate

    @Test func estimateRenderingInputs() async throws {
        let env = try await newApplicant()
        let model = try await fillApplication(env, principalYes: ["tabac": [], "coeur": ["hypertension"], "yeux": ["myopie"]])
        await model.next() // documents → estimate (saved, recomputed by the server)
        #expect(model.step == .estimate)
        let estimate = try #require(model.estimate)
        #expect(!estimate.isFinal)
        #expect(estimate.provisionalPricing)
        #expect(estimate.decision == .surcharge)
        #expect(estimate.messages.contains { $0.text == "Estimation sous réserve de validation par l'assureur." })
        #expect(estimate.periodLabel == "par an")
        #expect(estimate.waitingPeriods == ["Lunetterie : 6 mois", "Maternité : 10 mois", "Prothèses : 10 mois", "Maladies chroniques : 12 mois"])

        // Insurer rule: several case-3 items (tobacco, heart) → one flat surcharge line, no matrix rate shown.
        let principal = try #require(estimate.members.first { $0.ref == "m1" })
        #expect(principal.surcharges == [Estimate.Surcharge(label: "Questionnaire médical (cas 3)", rate: 25)])
        #expect(principal.surchargeRate == 25)
        #expect(principal.exclusions.isEmpty)
        #expect(principal.basePremium == 95_000) // sample barème, Essentiel
        #expect(principal.surchargeAmount == 23_750)
        #expect(principal.premium == 118_750)
        let child = try #require(estimate.members.first { $0.ref == "m2" })
        #expect(child.surchargeRate == 0 && child.premium == 33_500)
        #expect(estimate.fees.map(\.label) == ["Frais d'adhésion"])
        #expect(estimate.totalPremium == 118_750 + 33_500 + estimate.fees.reduce(0) { $0 + $1.amount })
    }

    @Test func caseTwoKeepsThePremiumAndAgeAddsALine() async throws {
        let env = try await newApplicant()
        let principal = ApplicationMember(ref: "m1", relation: .principal, firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
                                          answers: [QuestionnaireAnswer(questionId: "yeux", value: "true", items: ["myopie"])])
        let spouse = ApplicationMember(ref: "m2", relation: .spouse, firstName: "Moussa", lastName: "Fall", birthDate: LocalDay(year: 1968, month: 1, day: 1), gender: .male,
                                       answers: [QuestionnaireAnswer(questionId: "tabac", value: "true")])
        let saved = try await env.api.saveApplication(ApplicationUpdate(productId: "frm_1", members: [principal, spouse], general: []))
        let estimate = try #require(saved.estimate)
        let first = try #require(estimate.members.first { $0.ref == "m1" })
        #expect(first.surcharges.isEmpty && first.premium == 95_000) // case 2: premium kept
        let second = try #require(estimate.members.first { $0.ref == "m2" })
        #expect(second.surcharges == [Estimate.Surcharge(label: "Questionnaire médical (cas 3)", rate: 25), Estimate.Surcharge(label: "Âge (56–70 ans)", rate: 25)])
        #expect(second.surchargeRate == 50 && second.premium == 114_000)
    }

    @Test func caseFourRefusesTheBeneficiary() async throws {
        let env = try await newApplicant()
        let principal = ApplicationMember(ref: "m1", relation: .principal, firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
                                          answers: [QuestionnaireAnswer(questionId: "coeur", value: "true", items: ["hypertension"]),
                                                    QuestionnaireAnswer(questionId: "sang", value: "true", items: ["drepanocytose"])])
        let saved = try await env.api.saveApplication(ApplicationUpdate(productId: "frm_1", members: [principal], general: []))
        let estimate = try #require(saved.estimate)
        #expect(estimate.decision == .ineligible)
        let member = try #require(estimate.members.first)
        #expect(!member.eligible && member.premium == 0 && member.surcharges.isEmpty)
        #expect(member.messages.contains(Message(level: .error, text: "Souscription refusée (questionnaire médical, cas 4) : Drépanocytose.")))
    }

    @Test func missingPriceIsZeroAndShownAsPending() async throws {
        let env = try await newApplicant()
        let principal = ApplicationMember(ref: "m1", relation: .principal, firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female)
        // Child prices of the sample barème stop at 25 years: no price row for a 27-year-old child.
        let grownUp = ApplicationMember(ref: "m2", relation: .child, firstName: "Grand", lastName: "Enfant", birthDate: LocalDay(year: 1999, month: 1, day: 1), gender: .male)
        let saved = try await env.api.saveApplication(ApplicationUpdate(productId: "frm_1", members: [principal, grownUp], general: []))
        let estimate = try #require(saved.estimate)
        #expect(estimate.decision == .review)
        let child = try #require(estimate.members.first { $0.ref == "m2" })
        // Same shape as the server (`EstimateMember` integers): 0, never null…
        #expect(child.eligible && child.basePremium == 0 && child.surchargeAmount == 0 && child.premium == 0)
        #expect(child.messages.contains(Message(level: .warning, text: "Tarif manquant : tarification par l'assureur.")))
        // …rendered as "—" (priced by the insurer), not "0 FCFA".
        #expect(child.isPriceMissing)
        #expect(estimate.members.first { $0.ref == "m1" }?.isPriceMissing == false)
        #expect(estimate.totalPremium == 95_000 + estimate.fees.reduce(0) { $0 + $1.amount })

        // An ineligible beneficiary (over 60) is not priced, as on the server, and is not "price missing".
        let elder = ApplicationMember(ref: "m3", relation: .spouse, firstName: "Moussa", lastName: "Fall", birthDate: LocalDay(year: 1950, month: 1, day: 1), gender: .male)
        let ineligible = try await env.api.saveApplication(ApplicationUpdate(productId: "frm_1", members: [principal, elder], general: []))
        let spouse = try #require(ineligible.estimate?.members.first { $0.ref == "m3" })
        #expect(!spouse.eligible && spouse.premium == 0 && spouse.surcharges.isEmpty && !spouse.isPriceMissing)
        #expect(ineligible.estimate?.decision == .ineligible)

        // A payload that sends null (tolerated) reads the same way.
        let null = try JSONCoding.decoder().decode(Estimate.Member.self, from: Data(#"{"ref":"m2","fullName":"Grand Enfant","eligible":true,"basePremium":null,"surchargeRate":0,"surchargeAmount":null,"premium":null}"#.utf8))
        #expect(null.isPriceMissing)
    }

    // MARK: Beneficiaries

    @Test func smallerFormulaKeepsDependantsUntilTheUserRemovesThem() async throws {
        let env = try await newApplicant()
        let model = await loadedModel(env)
        model.select(product: model.products.first { $0.id == "frm_2" }) // up to 6 dependants
        await model.next()
        #expect(model.step == .beneficiaries)
        model.addMember(relation: .spouse, firstName: "Moussa", lastName: "Fall", birthDate: LocalDay(year: 1988, month: 2, day: 2), gender: .male)
        for index in 1...5 {
            model.addMember(relation: .child, firstName: "Enfant \(index)", lastName: "Fall", birthDate: Self.child.birth, gender: .female)
        }
        #expect(model.dependants.count == 6)
        await model.next() // saved
        #expect(model.step == .questionnaire)
        let sample = try #require(DocumentSource.fromImages([MockDocuments.sampleDocument(title: "Exemple")], baseName: "doc"))
        await model.upload(sample, member: "m7", kind: "photo")
        #expect(model.document(member: "m7", kind: "photo") != nil)

        // Back to the formula, choose one covering 5 dependants: nobody is removed, nothing is deleted on the server.
        model.back()
        model.back()
        #expect(model.step == .formula)
        model.select(product: model.products.first { $0.id == "frm_1" })
        #expect(model.dependants.count == 6)
        #expect(model.excessDependants == 1)
        #expect(model.document(member: "m7", kind: "photo") != nil)
        // Choosing the larger formula again changes nothing either.
        model.select(product: model.products.first { $0.id == "frm_2" })
        #expect(model.excessDependants == 0 && model.dependants.count == 6)
        model.select(product: model.products.first { $0.id == "frm_1" })

        // Continue: no save (the server would reject the draft), the user picks whom to remove.
        #expect(model.canContinue)
        await model.next()
        #expect(model.step == .beneficiaries)
        #expect(model.error == nil)
        #expect(!model.canContinue)
        #expect(try await env.api.application()?.productId == "frm_2")

        // Removing a dependant only changes the form until the next successful save.
        model.removeMember("m7")
        #expect(model.canContinue)
        #expect(try await env.api.application()?.documents.contains { $0.memberRef == "m7" } == true)
        await model.next()
        #expect(model.step == .questionnaire)
        let saved = try #require(try await env.api.application())
        #expect(saved.productId == "frm_1")
        #expect(saved.members.count == 6)
        #expect(!saved.documents.contains { $0.memberRef == "m7" }) // deleted by the server with the save

        // The ref of the removed child is not reused by the next one.
        model.back()
        model.removeMember("m6")
        model.addMember(relation: .child, firstName: "Fatou", lastName: "Fall", birthDate: Self.child.birth, gender: .female)
        #expect(model.members.last?.ref == "m8")
    }

    @Test func partialMembersEchoedByTheServerMustBeCompleted() async throws {
        let env = try await newApplicant()
        // Another client saved a partial child (accepted while drafting): the server echoes null fields unchanged.
        let principal = ApplicationMember(ref: "m1", relation: .principal, firstName: "", lastName: "", birthDate: nil, gender: nil)
        let partial = ApplicationMember(ref: "m2", relation: .child, firstName: "", lastName: "Revue", birthDate: nil, gender: nil)
        let echoed = try await env.api.saveApplication(ApplicationUpdate(productId: "frm_1", members: [principal, partial], general: []))
        #expect(echoed.members.first?.birthDate == LocalDay(year: 1990, month: 4, day: 12)) // principal from the account
        #expect(echoed.members.last?.birthDate == nil)
        #expect(echoed.missing.contains("Informations de Enfant : prénom, date de naissance, sexe"))

        // The flow opens (no decoding error) on the beneficiaries, where the child must be completed.
        let model = await loadedModel(env)
        #expect(model.error == nil)
        #expect(model.step == .beneficiaries)
        #expect(model.incompleteMembers.map(\.ref) == ["m2"])
        #expect(!model.canContinue)

        // Saving before that never invents values: the unknown fields are sent as unknown.
        #expect(await model.save())
        let body = try JSONSerialization.jsonObject(with: try JSONCoding.encoder().encode(try #require(model.update))) as? [String: Any]
        let sent = try #require((body?["members"] as? [[String: Any]])?.last)
        #expect(sent["birthDate"] == nil && sent["gender"] == nil)
        #expect(try await env.api.application()?.members.last?.birthDate == nil)

        model.completeMember("m2", firstName: "Awa", lastName: "Revue", birthDate: Self.child.birth, gender: .female)
        #expect(model.incompleteMembers.isEmpty)
        #expect(model.canContinue)
        await model.next()
        #expect(model.step == .questionnaire)
        let saved = try #require(try await env.api.application()?.members.last)
        #expect(saved.ref == "m2" && saved.firstName == "Awa" && saved.birthDate == Self.child.birth && saved.gender == .female)
    }

    // MARK: Staff settings (server-driven rules)

    @Test func documentsAreOptionalWithTheDefaultSettings() async throws {
        let env = try await newApplicant()
        let model = await loadedModel(env)
        model.select(product: model.products.first { $0.id == "frm_1" })
        await model.next()
        model.addMember(relation: .child, firstName: Self.child.first, lastName: "Fall", birthDate: Self.child.birth, gender: .female)
        await model.next()
        answerPage(model); await model.next()
        answerPage(model); await model.next()
        answerPage(model); await model.next()
        #expect(model.step == .documents)
        #expect(model.documentLabels.required.isEmpty)
        #expect(model.missingDocuments.isEmpty && model.canContinue) // nothing attached
        await model.next()
        #expect(model.step == .estimate)
    }

    @Test func requiredDocumentBlocksContinuer() async throws {
        let env = try await newApplicant(settings: { settings in
            var rules = settings["documentRules"] as? [String: Any] ?? [:]
            rules["photo"] = ["required": true]
            rules["vaccins"] = ["required": true]
            settings["documentRules"] = rules
        })
        let model = await loadedModel(env)
        model.select(product: model.products.first { $0.id == "frm_1" })
        await model.next()
        await model.next() // principal only
        #expect(model.step == .questionnaire)
        answerPage(model)
        // The vaccination booklet (an attachment question) is now required: the page waits for the file.
        let booklet = try question(model, "vaccins")
        #expect(booklet.required && booklet.kind == .document)
        #expect(model.currentPageMissing.map(\.id) == ["vaccins"])
        #expect(!model.canContinue)
        let sample = try #require(DocumentSource.fromImages([MockDocuments.sampleDocument(title: "Exemple")], baseName: "doc"))
        await model.upload(sample, member: "m1", kind: booklet.documentKind ?? "vaccination")
        #expect(model.canContinue)
        await model.next()
        answerPage(model); await model.next() // general questions
        #expect(model.step == .documents)
        #expect(model.documentLabels.required == ["Photo"])
        #expect(model.missingDocuments.count == 1 && !model.canContinue)
        await model.upload(sample, member: "m1", kind: "photo")
        #expect(model.missingDocuments.isEmpty && model.canContinue)
    }

    @Test func caseSetToReviewWaitsForTheInsurer() async throws {
        let env = try await newApplicant(settings: { settings in
            var cases = settings["medicalCases"] as? [String: Any] ?? [:]
            cases["3"] = ["action": "review"]
            settings["medicalCases"] = cases
        })
        let model = try await fillApplication(env, principalYes: ["coeur": ["hypertension"]]) // case 3
        await model.next()
        let principal = try #require(model.estimate?.members.first { $0.ref == "m1" })
        #expect(principal.surcharges.isEmpty && principal.messages.contains { $0.text == "Étude complémentaire par l'assureur." })
        #expect(model.estimate?.decision == .review)
        await model.next()
        model.acceptedDeclaration = true
        await model.next()
        // Not approved at once: still under review (the fixture's payBeforeReview offers the payment, held).
        #expect(model.step == .payment && model.application?.policy == nil)
        #expect(try await env.api.application()?.status.code == "submitted")
    }

    @Test func caseTwoSurchargeRateFromTheSettings() async throws {
        let env = try await newApplicant(settings: { settings in
            var cases = settings["medicalCases"] as? [String: Any] ?? [:]
            cases["2"] = ["action": "surcharge", "rate": 10]
            settings["medicalCases"] = cases
        })
        let principal = ApplicationMember(ref: "m1", relation: .principal, firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
                                          answers: [QuestionnaireAnswer(questionId: "yeux", value: "true", items: ["myopie"])])
        let saved = try await env.api.saveApplication(ApplicationUpdate(productId: "frm_1", members: [principal], general: []))
        let member = try #require(saved.estimate?.members.first)
        #expect(member.surcharges == [Estimate.Surcharge(label: "Questionnaire médical (cas 2)", rate: 10)])
        #expect(member.premium == 104_500)
    }

    @Test func bmiReviewThresholdFromTheSettings() async throws {
        let env = try await newApplicant(settings: { settings in
            var biometrics = settings["biometrics"] as? [String: Any] ?? [:]
            var bmi = biometrics["bmi"] as? [String: Any] ?? [:]
            bmi["review"] = 22
            biometrics["bmi"] = bmi
            settings["biometrics"] = biometrics
        })
        let model = try await fillApplication(env) // 165 cm, 62 kg: BMI 22.8
        await model.next()
        #expect(model.estimate?.decision == .review)
        let defaults = try await fillApplication(try await newApplicant(email: "awa@example.com"))
        await defaults.next()
        #expect(defaults.estimate?.decision == .standard)
    }

    // MARK: Draft

    @Test func draftIsSavedAndResumed() async throws {
        let env = try await newApplicant()
        let first = await loadedModel(env)
        first.select(product: first.products.first { $0.id == "frm_2" })
        await first.next()
        first.addMember(relation: .child, firstName: Self.child.first, lastName: "Fall", birthDate: Self.child.birth, gender: .female)
        await first.next()
        answerPage(first)
        await first.next() // saved, on the child's page
        #expect(first.questionnairePage == 1)
        await #expect(throws: APIError.self) { _ = try await env.api.submitApplication(declarationVersion: "DECL-2026-11") } // incomplete

        let reopened = await loadedModel(env)
        #expect(reopened.productId == "frm_2")
        #expect(reopened.members.map(\.relation) == [.principal, .child])
        #expect(reopened.step == .questionnaire)
        #expect(reopened.questionnairePage == 1) // continues where answers are missing
        #expect(reopened.missingAnswers(for: reopened.members[0]).isEmpty)
        #expect(reopened.application?.status.code == "draft")
        #expect(reopened.application?.number.hasPrefix("DEM-2026-") == true)
    }

    // MARK: Submit → approval → payment → activation

    @Test func submitApprovePayActivatesWithDependants() async throws {
        let env = try await newApplicant()
        let model = try await fillApplication(env, principalYes: ["coeur": ["hypertension"]])
        await model.next() // → estimate
        #expect(model.estimate?.members.count == 2)
        await model.next() // → declaration
        #expect(model.step == .declaration)
        #expect(!model.canContinue)
        model.acceptedDeclaration = true
        #expect(model.canContinue)
        await model.next() // submit: no medical review needed → approved at once, straight to payment
        #expect(model.step == .payment)
        #expect(model.payment != nil)
        let submitted = try #require(model.application)
        #expect(submitted.number.hasPrefix("DEM-2026-"))

        let approved = try #require(try await env.api.application())
        #expect(approved.status.code == "approved")
        #expect(approved.estimate?.isFinal == true)
        let policy = try #require(approved.policy)
        #expect(policy.status.code == "pending_payment")
        #expect(policy.amountDue == approved.estimate?.totalPremium)

        // Home "Payer ma prime" reopens the flow on the payment.
        let flow = await loadedModel(env)
        #expect(flow.step == .payment)
        let payment = try #require(flow.payment)
        #expect(payment.amount == policy.amountDue)
        payment.pollInterval = .milliseconds(5)
        await payment.loadMethods()
        payment.selectedMethod = "wave"
        await payment.pay()
        #expect(payment.succeeded)
        await flow.paymentSucceeded()
        #expect(flow.step == .paid)

        #expect(env.session.user?.hasActivePolicy == true)
        #expect(env.session.can(.cardView))
        let memberNumber = try #require(flow.memberNumber)
        #expect(memberNumber.hasPrefix("ASP-"))
        let card = try await env.api.card()
        #expect(card.beneficiaries.count == 2)
        #expect(Set(card.beneficiaries.map(\.memberNumber)).count == 2)
        #expect(card.beneficiaries.contains { $0.memberNumber == memberNumber })
        #expect(card.beneficiaries.allSatisfy { $0.memberNumber.hasPrefix("ASP-") && $0.policyNumber == policy.number })
        #expect(try await env.api.dependents().dependents.map(\.firstName) == [Self.child.first])
        #expect(try await env.api.dashboard().policy?.number == policy.number)
        #expect(try await env.api.invoicePDF(policyId: policy.id).starts(with: Data("%PDF".utf8)))
        let titles = try await env.api.notifications().notifications.map(\.title)
        #expect(titles.contains("Contrat activé") && titles.contains("Demande acceptée"))
        #expect(try await env.api.application()?.status.code == "active")
    }

    @Test func reviewDecisionStaysSubmittedWithoutPayBeforeReview() async throws {
        let env = try await newApplicant(settings: { $0["payBeforeReview"] = false })
        let model = try await fillApplication(env, principalYes: ["autres": ["maladie_non_listee"]]) // "à évaluer"
        await model.next()
        #expect(model.estimate?.decision == .review)
        await model.next()
        model.acceptedDeclaration = true
        await model.next()
        #expect(model.step == .submitted) // "Demande envoyée", as before
        let application = try #require(try await env.api.application())
        #expect(application.status.code == "submitted" && application.policy == nil)
        #expect(application.payment?.canPayNow == false)
        let reopened = await loadedModel(env)
        #expect(reopened.step == .submitted)
    }

    // MARK: Payment before the insurer's decision (payBeforeReview)

    /// A review file submitted with the fixture's `payBeforeReview`, paid at once (held).
    private func heldPayment(_ server: MockServer) async throws -> (env: AppEnvironment, model: SubscriptionViewModel, held: Int) {
        let env = makeMockEnvironment(transport: server)
        env.session.didAuthenticate(try await env.api.register(RegisterRequest(
            firstName: "Ndeye", lastName: "Fall", birthDate: LocalDay(year: 1990, month: 4, day: 12), gender: .female,
            email: "ndeye.fall@example.com", phone: "+221781112233", address: "Mermoz", city: "Dakar", password: "motdepasse",
            cguVersion: "CGU-2026-01")))
        let model = try await fillApplication(env, principalYes: ["autres": ["maladie_non_listee"]]) // review
        await model.next()
        let total = try #require(model.estimate?.totalPremium)
        await model.next()
        model.acceptedDeclaration = true
        await model.next()
        // Straight to the payment, before the decision: provisional contract, no policy yet.
        #expect(model.step == .payment)
        #expect(model.application?.state == .submitted && model.application?.policy == nil)
        let offer = try #require(model.application?.payment)
        #expect(offer.canPayNow && offer.amountDue == total && offer.held == nil)
        let payment = try #require(model.payment)
        #expect(payment.policyId == offer.policyId && payment.amount == total)
        payment.pollInterval = .milliseconds(5)
        await payment.loadMethods()
        payment.selectedMethod = "wave"
        await payment.pay()
        #expect(payment.succeeded)
        await model.paymentSucceeded()
        return (env, model, total)
    }

    @Test func reviewSubmissionPaysAtOnceAndTheHeldPaymentActivatesOnApproval() async throws {
        let server = MockServer(latency: .zero)
        let (env, model, total) = try await heldPayment(server)
        // Held: confirmation, still under review, nothing more to pay.
        #expect(model.step == .submitted && model.heldPaymentConfirmed)
        #expect(model.heldPaymentMessage.text.contains("reçu et mis en attente"))
        let application = try #require(model.application)
        #expect(application.state == .submitted)
        #expect(application.payment?.held?.amount == total && application.payment?.canPayNow == false)
        #expect(try await env.api.payments().first?.purposeLabel == "Souscription — paiement mis en attente")
        // A second payment while one is held: the server refuses (409) with its message, before checking the phone.
        let policyId = try #require(application.payment?.policyId)
        await #expect(throws: APIError.server(status: 409, code: "already_paid", message: "Ce contrat est déjà payé.", fields: [:])) {
            _ = try await env.api.createPayment(PaymentCreateRequest(policyId: policyId, method: "wave", phone: nil, purpose: "subscription", returnURL: "assurplus://payment"))
        }
        // Reopened: the status screen, not the payment.
        #expect(await loadedModel(env).step == .submitted)

        // The insurer approves at the same total: active at once, no balance, no refund.
        try await server.staffApprove(applicationNumber: application.number)
        let active = try #require(try await env.api.application())
        #expect(active.status.code == "active")
        #expect(active.payment?.topUpDue == 0 && active.payment?.refund == nil)
        #expect(try await env.api.card().beneficiaries.count == 2)
    }

    @Test func higherApprovalAsksForTheBalance() async throws {
        let server = MockServer(latency: .zero)
        let (env, model, total) = try await heldPayment(server)
        let number = try #require(model.application?.number)
        try await server.staffApprove(applicationNumber: number, total: total + 30_000)
        let approved = try #require(try await env.api.application())
        #expect(approved.status.code == "approved")
        #expect(approved.payment?.topUpDue == 30_000 && approved.payment?.canPayNow == true && approved.payment?.held?.amount == total)
        #expect(approved.policy?.amountDue == 30_000)
        #expect(approved.message?.text.contains("complément") == true)

        let flow = await loadedModel(env)
        #expect(flow.step == .payment)
        let payment = try #require(flow.payment)
        #expect(payment.amount == 30_000)
        payment.pollInterval = .milliseconds(5)
        await payment.loadMethods()
        payment.selectedMethod = "wave"
        await payment.pay()
        #expect(payment.succeeded)
        await flow.paymentSucceeded()
        #expect(flow.step == .paid)
        #expect(try await env.api.application()?.status.code == "active")
    }

    @Test func lowerApprovalActivatesAndHomeShowsTheRefund() async throws {
        let server = MockServer(latency: .zero)
        let (env, model, total) = try await heldPayment(server)
        let number = try #require(model.application?.number)
        try await server.staffApprove(applicationNumber: number, total: total - 10_000)
        let active = try #require(try await env.api.application())
        #expect(active.status.code == "active" && active.payment?.refund?.amount == 10_000)
        // Home: the contract card, plus the refund still owed (the application card is gone once active).
        await env.session.refreshUser()
        let home = HomeModel(env: env)
        await home.load()
        #expect(!home.showsApplication && home.checksRefund)
        #expect(home.activeApplicationWithRefund?.payment?.refund?.amount == 10_000)
        try await server.staffMarkRefunded(applicationNumber: number)
        await home.load()
        #expect(home.activeApplicationWithRefund?.payment?.refund?.isDone == true)
    }

    @Test func refusalAfterAHeldPaymentOwesARefund() async throws {
        let server = MockServer(latency: .zero)
        let (env, model, total) = try await heldPayment(server)
        let number = try #require(model.application?.number)
        try await server.staffReject(applicationNumber: number, reason: "Dossier non accepté.")
        let rejected = try #require(try await env.api.application())
        #expect(rejected.status.code == "rejected")
        #expect(rejected.payment?.refund?.amount == total && rejected.payment?.refund?.isDone == false)
        #expect(await loadedModel(env).step == .closed)
        try await server.staffMarkRefunded(applicationNumber: number)
        let refunded = try #require(try await env.api.application()?.payment?.refund)
        #expect(refunded.isDone && refunded.refundedAt != nil)
    }

    @Test func cancellingAfterAHeldPaymentOwesARefund() async throws {
        let (env, model, total) = try await heldPayment(MockServer(latency: .zero))
        await model.cancelApplication()
        // Still visible (cancelled) while the refund is owed.
        let cancelled = try #require(try await env.api.application())
        #expect(cancelled.status.code == "cancelled" && cancelled.payment?.refund?.amount == total)
        #expect(await loadedModel(env).step == .closed)
    }

    @Test func applicationWithoutPaymentFromAnOlderServer() throws {
        let json = #"{"id":"app_1","number":"DEM-1","status":{"code":"submitted","label":"En cours d'étude"}}"#
        let decoded = try JSONCoding.decoder().decode(Application.self, from: Data(json.utf8))
        #expect(decoded.payment == nil && decoded.isUnderReview)
        let withPayment = #"{"id":"app_1","number":"DEM-1","status":{"code":"rejected","label":"Refusée"},"payment":{"canPayNow":false,"policyId":null,"amountDue":0,"held":null,"topUpDue":0,"refund":{"amount":64515,"status":{"code":"due","label":"Remboursement à venir"},"refundedAt":null}}}"#
        let refund = try JSONCoding.decoder().decode(Application.self, from: Data(withPayment.utf8)).payment?.refund
        #expect(refund?.amount == 64_515 && refund?.isDone == false)
    }

    @Test func legacyQuoteAndPolicyEndpointsAskForAnUpdate() async throws {
        let env = try await newApplicant()
        for path in ["quotes", "policies"] {
            await #expect(throws: APIError.server(status: 410, code: "app_update_required", message: "Mettez à jour l'application pour souscrire.", fields: [:])) {
                _ = try await env.api.client.send(Endpoint<EmptyResponse>(.post, path, body: EmptyResponse()))
            }
        }
    }

    @Test func mobileMoneyRequiresAValidPhone() async throws {
        let env = try await newApplicant()
        let payment = PaymentViewModel(env: env, policyId: "x", amount: 1000, purpose: "subscription")
        await payment.loadMethods()
        payment.selectedMethod = "orange_money"
        payment.phone = "12"
        #expect(!payment.canPay)
        payment.selectedMethod = "card"
        #expect(payment.canPay)
    }
}
