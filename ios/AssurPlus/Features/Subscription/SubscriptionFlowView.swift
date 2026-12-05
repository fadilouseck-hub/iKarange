import QuickLook
import SwiftUI

/// Presented from the root (so it survives the sign-in at its account step): Welcome "Nouvelle souscription",
/// Home application card, `assurplus://subscribe`, notifications.
struct SubscriptionFlowView: View {
    @Environment(\.dismiss) private var dismiss
    @Environment(AppEnvironment.self) private var env
    @Environment(\.scenePhase) private var scenePhase

    var body: some View {
        NavigationStack {
            WithModel(SubscriptionViewModel.init) { model in
                SubscriptionSteps(model: model)
            }
            .navigationTitle("Souscription")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarTrailing) {
                    Button("Fermer") { dismiss() }.accessibilityIdentifier("subscription.close")
                }
            }
        }
        .interactiveDismissDisabled()
        // The sheet sits above RootView's shield: hide the medical answers in the app switcher too.
        .overlay {
            if scenePhase != .active && env.session.state != .signedOut {
                PrivacyShield()
            }
        }
    }
}

private struct SubscriptionSteps: View {
    @Bindable var model: SubscriptionViewModel
    @Environment(AppEnvironment.self) private var env
    @Environment(\.dismiss) private var dismiss

    var body: some View {
        VStack(spacing: 0) {
            if model.step.isEditing {
                StepProgress(current: model.progressIndex, total: model.editingSteps.count, title: model.step.title)
                    .padding([.horizontal, .top], DS.Spacing.l)
                    .padding(.bottom, DS.Spacing.s)
            }
            ScrollViewReader { proxy in
                ScrollView {
                    VStack(alignment: .leading, spacing: DS.Spacing.l) {
                        Color.clear.frame(height: 0).id("top")
                        if let error = model.error {
                            MessageBanner(message: Message(level: .error, text: error.userMessage))
                                .accessibilityIdentifier("subscription.error")
                        }
                        if let message = model.staffMessage, model.step.isEditing {
                            MessageBanner(message: message).accessibilityIdentifier("subscription.staffMessage")
                        }
                        content
                    }
                    .padding(DS.Spacing.l)
                }
                .scrollDismissesKeyboard(.interactively)
                .onChange(of: model.step) { _, _ in proxy.scrollTo("top") }
                .onChange(of: model.questionnairePage) { _, _ in proxy.scrollTo("top") }
            }
            if model.step.isEditing { footer }
        }
        .screenBackground()
        .toolbar {
            if model.canGoBack {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Retour") { model.back() }.accessibilityIdentifier("subscription.back")
                }
            }
        }
        .task { await model.load() }
    }

    @ViewBuilder private var content: some View {
        if model.isLoading && model.questionnaire == nil && model.step != .account {
            VStack(spacing: DS.Spacing.m) { SkeletonCard(lines: 3); SkeletonCard(lines: 3) }
        } else {
            switch model.step {
            case .account: AccountForm(model: model.account)
            case .formula: FormulaStep(model: model)
            case .beneficiaries: BeneficiariesStep(model: model)
            case .questionnaire: QuestionnaireStep(model: model)
            case .documents: DocumentsStep(model: model)
            case .estimate: EstimateStep(model: model)
            case .declaration: DeclarationStep(model: model)
            case .submitted: SubmittedStep(model: model) { dismiss() }
            case .payment: ApplicationPaymentStep(model: model)
            case .paid: PaidStep(model: model)
            case .closed: ClosedStep(model: model) { dismiss() }
            }
        }
    }

    private var footerTitle: LocalizedStringKey {
        switch model.step {
        case .account: "Créer mon compte"
        case .declaration: "Envoyer ma demande"
        default: "Continuer"
        }
    }

    private var footer: some View {
        Button(footerTitle) { Task { await model.next() } }
            .buttonStyle(.primary(loading: model.isSaving || model.account.isLoading))
            .disabled(!model.canContinue)
            .padding(DS.Spacing.l)
            .background(DS.Palette.background)
            .accessibilityIdentifier("subscription.next")
    }
}

// MARK: - Formula

private struct FormulaStep: View {
    @Bindable var model: SubscriptionViewModel

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            Text("Choisissez votre formule").font(DS.Typography.title)
            if model.excessDependants > 0 {
                MessageBanner(message: Message(level: .warning, text: String(
                    localized: "Cette formule couvre au plus \(model.maxDependents) ayants droit et vous en avez ajouté \(model.dependants.count) : choisissez une autre formule ou retirez-en \(model.excessDependants) à l'étape suivante.",
                    bundle: .appLanguage)))
                    .accessibilityIdentifier("subscription.formula.tooManyDependants")
            }
            ForEach(model.products) { product in
                ProductCard(product: product, isSelected: model.productId == product.id) { model.select(product: product) }
                    .accessibilityIdentifier("subscription.product.\(product.id)")
            }
            if let product = model.product {
                if product.coverageRates.count > 1 {
                    VStack(alignment: .leading, spacing: DS.Spacing.s) {
                        Text("Taux de couverture").font(.headline)
                        Picker("Taux de couverture", selection: Binding(get: { model.coverageRate ?? 0 }, set: { model.coverageRate = $0 })) {
                            ForEach(product.coverageRates, id: \.self) { Text(Percent.format($0)).tag($0) }
                        }
                        .pickerStyle(.segmented)
                        .accessibilityIdentifier("subscription.rate")
                    }
                }
                if product.territorialities.count > 1 {
                    VStack(alignment: .leading, spacing: DS.Spacing.s) {
                        Text("Territorialité").font(.headline)
                        Picker("Territorialité", selection: Binding(get: { model.territoriality ?? "" }, set: { model.territoriality = $0 })) {
                            ForEach(product.territorialities) { Text($0.label).tag($0.code) }
                        }
                        .pickerStyle(.segmented)
                    }
                }
            }
            NavigationLink {
                NetworkView()
            } label: {
                Label("Voir le réseau de soins conventionné", systemImage: "map")
                    .font(.callout.weight(.semibold))
            }
            .accessibilityIdentifier("subscription.network")
        }
    }
}

private struct ProductCard: View {
    let product: Product
    let isSelected: Bool
    let action: () -> Void

    var body: some View {
        Button(action: action) {
            VStack(alignment: .leading, spacing: DS.Spacing.s) {
                HStack(alignment: .top) {
                    VStack(alignment: .leading, spacing: DS.Spacing.xs) {
                        Text(product.name).font(.title3.weight(.bold))
                        HStack(spacing: DS.Spacing.xs) {
                            if product.highlight == true { StatusBadge(text: String(localized: "Recommandée", bundle: .appLanguage), tone: .success) }
                            if product.isProvisional { StatusBadge(text: String(localized: "Tarif provisoire", bundle: .appLanguage), tone: .warning) }
                        }
                    }
                    Spacer()
                    Image(systemName: isSelected ? "checkmark.circle.fill" : "circle")
                        .font(.title2)
                        .foregroundStyle(isSelected ? DS.Palette.accent : DS.Palette.border)
                }
                if let tagline = product.tagline { Text(tagline).font(.callout).foregroundStyle(DS.Palette.textSecondary) }
                if let from = product.premiumFrom {
                    Text("À partir de \(Money.format(from)) / an").font(.footnote.weight(.semibold))
                }
                HStack(spacing: DS.Spacing.l) {
                    if let rate = product.coverageRates.last {
                        Text("Couverture \(Percent.format(rate))").font(.caption.weight(.semibold))
                    }
                    if let limit = product.annualLimit {
                        Text("Plafond annuel \(Money.format(limit))").font(.caption.weight(.semibold))
                    }
                }
                .foregroundStyle(DS.Palette.textSecondary)
                ForEach(product.guarantees) { guarantee in
                    Label {
                        Text("\(guarantee.label)\(guarantee.rateLabel.map { " (\($0))" } ?? "")\(guarantee.limitLabel.map { " — \($0)" } ?? "")").font(.caption)
                    } icon: {
                        Image(systemName: "checkmark").foregroundStyle(DS.Palette.success)
                    }
                }
                if !product.waitingPeriods.isEmpty {
                    Text("Délais d'attente : \(product.waitingPeriods.joined(separator: ", "))")
                        .font(.caption2).foregroundStyle(DS.Palette.textSecondary)
                }
            }
            .multilineTextAlignment(.leading)
            .foregroundStyle(DS.Palette.textPrimary)
            .padding(DS.Spacing.l)
            .background(DS.Palette.surface, in: RoundedRectangle(cornerRadius: DS.Radius.l))
            .overlay(RoundedRectangle(cornerRadius: DS.Radius.l).strokeBorder(isSelected ? DS.Palette.accent : DS.Palette.border, lineWidth: isSelected ? 2 : 1))
        }
        .buttonStyle(.plain)
        .accessibilityAddTraits(isSelected ? .isSelected : [])
    }
}

// MARK: - Beneficiaries

/// A beneficiary form: a new spouse or child, or a dependant whose identity is incomplete.
private struct MemberForm: Identifiable {
    let relation: MemberRelation
    /// The dependant to complete, nil to add one.
    var member: ApplicationMember?
    var id: String { member?.ref ?? relation.rawValue }
}

private struct BeneficiariesStep: View {
    @Bindable var model: SubscriptionViewModel
    @State private var form: MemberForm?

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            Text("Qui souhaitez-vous couvrir ?").font(DS.Typography.title)
            Text("Vous, vos conjoint(e)s (jusqu'à \(model.maxSpouses)) et vos enfants. Jusqu'à \(model.maxDependents) ayants droit avec cette formule.")
                .font(.callout).foregroundStyle(DS.Palette.textSecondary)
            if model.excessDependants > 0 {
                MessageBanner(message: Message(level: .warning, text: String(
                    localized: "Cette formule couvre au plus \(model.maxDependents) ayants droit : retirez-en \(model.excessDependants) pour continuer, ou revenez choisir une autre formule.",
                    bundle: .appLanguage)))
                    .accessibilityIdentifier("subscription.beneficiaries.tooMany")
            }
            if !model.incompleteMembers.isEmpty {
                MessageBanner(message: Message(level: .warning, text: String(
                    localized: "Complétez les informations des bénéficiaires signalés pour continuer.", bundle: .appLanguage)))
                    .accessibilityIdentifier("subscription.beneficiaries.incomplete")
            }
            VStack(spacing: DS.Spacing.m) {
                ForEach(model.members) { member in
                    MemberRow(member: member, onComplete: { form = MemberForm(relation: member.relation, member: member) }) {
                        model.removeMember(member.ref)
                    }
                }
            }
            .card()
            if let principal = model.principal, model.principalNeedsDetails {
                VStack(alignment: .leading, spacing: DS.Spacing.m) {
                    Text("Vos informations").font(.headline)
                    DatePicker("Date de naissance", selection: Binding(get: { principal.birthDate?.date ?? .now }, set: { model.updatePrincipal(birthDate: LocalDay(date: $0)) }), in: ...Date.now, displayedComponents: .date)
                    Picker("Sexe", selection: Binding(get: { principal.gender ?? .female }, set: { model.updatePrincipal(gender: $0) })) {
                        ForEach(Gender.allCases) { Text($0.label).tag($0) }
                    }
                    .pickerStyle(.segmented)
                }
                .card()
            }
            VStack(spacing: DS.Spacing.m) {
                if model.canAddSpouse {
                    Button { form = MemberForm(relation: .spouse) } label: {
                        Label(model.spouseCount == 0 ? "Ajouter mon conjoint ou ma conjointe" : "Ajouter un(e) autre conjoint(e)", systemImage: "person.badge.plus")
                    }
                        .buttonStyle(.secondary)
                        .accessibilityIdentifier("subscription.addSpouse")
                }
                if model.canAddDependant {
                    Button { form = MemberForm(relation: .child) } label: { Label("Ajouter un enfant", systemImage: "figure.and.child.holdinghands") }
                        .buttonStyle(.secondary)
                        .accessibilityIdentifier("subscription.addChild")
                }
            }
        }
        .sheet(item: $form) { form in
            if let member = form.member {
                MemberFormSheet(member: member) { firstName, lastName, birthDate, gender in
                    model.completeMember(member.ref, firstName: firstName, lastName: lastName, birthDate: birthDate, gender: gender)
                }
            } else {
                MemberFormSheet(relation: form.relation, lastName: model.principal?.lastName ?? "") { firstName, lastName, birthDate, gender in
                    model.addMember(relation: form.relation, firstName: firstName, lastName: lastName, birthDate: birthDate, gender: gender)
                }
            }
        }
    }
}

private struct MemberRow: View {
    let member: ApplicationMember
    let onComplete: () -> Void
    let onRemove: () -> Void

    var body: some View {
        HStack(spacing: DS.Spacing.m) {
            InitialsAvatar(name: member.fullName.isEmpty ? member.relation.label : member.fullName, size: 40)
            VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                Text(member.fullName.isEmpty ? member.relation.label : member.fullName).font(.subheadline.weight(.semibold))
                if let age = member.age {
                    Text("\(member.relation.label) · \(age) ans")
                        .font(.caption).foregroundStyle(DS.Palette.textSecondary)
                } else {
                    Text(member.relation.label).font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
                if !member.isComplete {
                    Text("Informations incomplètes").font(.caption.weight(.semibold)).foregroundStyle(DS.Palette.warning)
                }
            }
            Spacer()
            if !member.isComplete, member.relation != .principal {
                Button("Compléter", action: onComplete)
                    .font(.callout.weight(.semibold))
                    .accessibilityIdentifier("subscription.member.\(member.ref).complete")
            }
            if member.relation != .principal {
                Button(role: .destructive, action: onRemove) { Image(systemName: "minus.circle") }
                    .accessibilityLabel(Text("Retirer \(member.firstName.isEmpty ? member.relation.label : member.firstName)"))
                    .accessibilityIdentifier("subscription.member.\(member.ref).remove")
            }
        }
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier("subscription.member.\(member.ref)")
    }
}

/// Adds the spouse or a child, or completes a dependant: identity, sex, birth date.
private struct MemberFormSheet: View {
    let relation: MemberRelation
    let isCompleting: Bool
    let onSave: (String, String, LocalDay, Gender) -> Void
    @Environment(\.dismiss) private var dismiss
    @State private var firstName: String
    @State private var lastName: String
    @State private var gender: Gender
    @State private var birthDate: Date

    init(relation: MemberRelation, lastName: String, onSave: @escaping (String, String, LocalDay, Gender) -> Void) {
        self.relation = relation
        self.onSave = onSave
        isCompleting = false
        _firstName = State(initialValue: "")
        _lastName = State(initialValue: lastName)
        _gender = State(initialValue: relation == .spouse ? .male : .female)
        _birthDate = State(initialValue: Self.defaultBirthDate(relation))
    }

    /// Completes a dependant: the known fields are prefilled.
    init(member: ApplicationMember, onSave: @escaping (String, String, LocalDay, Gender) -> Void) {
        relation = member.relation
        self.onSave = onSave
        isCompleting = true
        _firstName = State(initialValue: member.firstName)
        _lastName = State(initialValue: member.lastName)
        _gender = State(initialValue: member.gender ?? (member.relation == .spouse ? .male : .female))
        _birthDate = State(initialValue: member.birthDate?.date ?? Self.defaultBirthDate(member.relation))
    }

    private static func defaultBirthDate(_ relation: MemberRelation) -> Date {
        Calendar.current.date(byAdding: .year, value: relation == .spouse ? -30 : -5, to: .now) ?? .now
    }

    private var isValid: Bool {
        !firstName.trimmingCharacters(in: .whitespaces).isEmpty && !lastName.trimmingCharacters(in: .whitespaces).isEmpty
    }

    var body: some View {
        NavigationStack {
            Form {
                TextField("Prénom", text: $firstName).textContentType(.givenName)
                    .accessibilityIdentifier("member.firstName")
                TextField("Nom", text: $lastName).textContentType(.familyName)
                    .accessibilityIdentifier("member.lastName")
                Picker("Sexe", selection: $gender) {
                    ForEach(Gender.allCases) { Text($0.label).tag($0) }
                }
                .pickerStyle(.segmented)
                .accessibilityIdentifier("member.gender")
                DatePicker("Date de naissance", selection: $birthDate, in: ...Date.now, displayedComponents: .date)
                    .accessibilityIdentifier("member.birthDate")
            }
            .navigationTitle(relation.label)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Annuler") { dismiss() } }
                ToolbarItem(placement: .confirmationAction) {
                    Button(isCompleting ? "Enregistrer" : "Ajouter") {
                        onSave(firstName, lastName, LocalDay(date: birthDate), gender)
                        dismiss()
                    }
                    .disabled(!isValid)
                    .accessibilityIdentifier("member.save")
                }
            }
        }
        .presentationDetents([.medium, .large])
    }
}

// MARK: - Medical questionnaire

private struct QuestionnaireStep: View {
    @Bindable var model: SubscriptionViewModel

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            if let member = model.questionnaireMember {
                VStack(alignment: .leading, spacing: DS.Spacing.xs) {
                    Text("Questionnaire de \(member.firstName)").font(DS.Typography.title)
                        .accessibilityIdentifier("subscription.questionnaire.title")
                    Text("\(member.relation.label) · \(member.age ?? 0) ans · bénéficiaire \(model.questionnairePage + 1) sur \(model.members.count)")
                        .font(.callout).foregroundStyle(DS.Palette.textSecondary)
                }
                Text("Répondez pour \(member.firstName) avec exactitude. Vos réponses sont confidentielles et transmises uniquement à l'assureur.")
                    .font(.footnote).foregroundStyle(DS.Palette.textSecondary)
                ForEach(model.sections(for: member)) { group in
                    VStack(alignment: .leading, spacing: DS.Spacing.m) {
                        Text(group.section.title).font(.headline).accessibilityAddTraits(.isHeader)
                        ForEach(group.questions) { question in
                            QuestionRow(model: model, question: question, memberRef: member.ref)
                        }
                    }
                }
            } else {
                Text("Questions générales").font(DS.Typography.title)
                    .accessibilityIdentifier("subscription.questionnaire.title")
                Text("Ces questions sont posées une seule fois pour la demande.")
                    .font(.callout).foregroundStyle(DS.Palette.textSecondary)
                ForEach(model.generalQuestions) { question in
                    QuestionRow(model: model, question: question, memberRef: nil)
                }
            }
            let missing = model.currentPageMissing.count
            if missing > 0 {
                Text("Encore \(missing) réponse(s) à compléter sur cette page.")
                    .font(.footnote.weight(.semibold)).foregroundStyle(DS.Palette.warning)
                    .accessibilityIdentifier("subscription.questionnaire.missing")
            }
        }
    }
}

/// One question of the bulletin. Unknown kinds arrive as `.text` (forward compatibility).
private struct QuestionRow: View {
    @Bindable var model: SubscriptionViewModel
    let question: SubscriptionQuestionnaire.Question
    let memberRef: String?

    private var id: String { "question.\(memberRef ?? "general").\(question.id)" }
    private var answer: QuestionnaireAnswer? { model.answer(question, member: memberRef) }
    private var value: Binding<String> {
        Binding(get: { model.answer(question, member: memberRef)?.value ?? "" }, set: { newValue in
            // Answering a choice ends the typing in a field above: otherwise the focused field keeps pulling the page back to it.
            if [.boolean, .pathologies, .choice].contains(question.kind) { Self.endEditing() }
            model.setValue(newValue, for: question, member: memberRef)
        })
    }

    static func endEditing() {
        UIApplication.shared.sendAction(#selector(UIResponder.resignFirstResponder), to: nil, from: nil, for: nil)
    }
    private var detail: Binding<String> {
        Binding(get: { model.answer(question, member: memberRef)?.detail ?? "" }, set: { model.setDetail($0, for: question, member: memberRef) })
    }
    @State private var showPicker = false

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.s) {
            HStack(alignment: .firstTextBaseline) {
                Text(question.label).font(.subheadline.weight(.semibold))
                if !question.required {
                    Text("(facultatif)").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
            }
            if let help = question.help { Text(help).font(.caption).foregroundStyle(DS.Palette.textSecondary) }
            input
            if let message = model.validationMessage(question, answer: answer) {
                Text(message).font(.caption).foregroundStyle(DS.Palette.danger)
            } else if model.isAttachmentMissing(question, memberRef: memberRef),
                      !model.isUploading(member: memberRef ?? model.principal?.ref ?? "", kind: question.documentKind ?? "other") {
                Text("Pièce obligatoire : joignez le fichier pour continuer.").font(.caption).foregroundStyle(DS.Palette.warning)
                    .accessibilityIdentifier("\(id).required")
            }
        }
        .card(padding: DS.Spacing.m)
    }

    @ViewBuilder private var input: some View {
        switch question.kind {
        case .boolean:
            yesNo
            if value.wrappedValue == "true", let label = question.detailLabel { detailField(label) }
        case .pathologies:
            yesNo
            if value.wrappedValue == "true" {
                VStack(alignment: .leading, spacing: DS.Spacing.s) {
                    Text("Cochez la ou les affections concernées :").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                    ForEach(question.items ?? []) { item in
                        let selected = answer?.items?.contains(item.id) == true
                        Button { Self.endEditing(); model.toggleItem(item.id, for: question, member: memberRef) } label: {
                            Label(item.label, systemImage: selected ? "checkmark.square.fill" : "square")
                                .font(.callout)
                                .foregroundStyle(selected ? DS.Palette.accent : DS.Palette.textPrimary)
                                .frame(maxWidth: .infinity, alignment: .leading)
                                .contentShape(Rectangle())
                        }
                        .buttonStyle(.plain)
                        .accessibilityAddTraits(selected ? .isSelected : [])
                        .accessibilityIdentifier("\(id).item.\(item.id)")
                    }
                }
                if let label = question.detailLabel { detailField(label) }
            }
        case .number:
            HStack {
                TextField(question.unit ?? "", text: value)
                    .keyboardType(.decimalPad)
                    .textFieldStyle(.roundedBorder)
                    .accessibilityIdentifier("\(id).field")
                if let unit = question.unit { Text(unit).foregroundStyle(DS.Palette.textSecondary) }
            }
        case .bloodPressure:
            TextField("120/80", text: value)
                .keyboardType(.numbersAndPunctuation)
                .textFieldStyle(.roundedBorder)
                .accessibilityIdentifier("\(id).field")
        case .choice:
            Picker(question.label, selection: value) {
                Text("Choisir…").tag("")
                ForEach(question.options ?? []) { Text($0.label).tag($0.code) }
            }
            .pickerStyle(.menu)
            .accessibilityIdentifier("\(id).choice")
        case .document:
            attachment
        case .text:
            TextField("", text: value, axis: .vertical)
                .textFieldStyle(.roundedBorder)
                .accessibilityIdentifier("\(id).field")
        }
    }

    /// Same upload as the documents step: the file is attached to this beneficiary and shows there too.
    @ViewBuilder private var attachment: some View {
        let kind = question.documentKind ?? "other"
        let ref = memberRef ?? model.principal?.ref ?? ""
        let document = model.document(member: ref, kind: kind)
        HStack(spacing: DS.Spacing.m) {
            Image(systemName: document == nil ? "doc.badge.plus" : "checkmark.circle.fill")
                .foregroundStyle(document == nil ? DS.Palette.textSecondary : DS.Palette.success)
                .accessibilityHidden(true)
            if let progress = model.uploadProgress[SubscriptionViewModel.uploadKey(member: ref, kind: kind)] {
                ProgressView(value: progress).tint(DS.Palette.accent)
            } else if let document {
                Text(document.fileName ?? String(localized: "Document reçu", bundle: .appLanguage))
                    .font(.caption).foregroundStyle(DS.Palette.success)
            } else {
                Text("Aucun fichier joint").font(.caption).foregroundStyle(DS.Palette.textSecondary)
            }
            Spacer()
            Button(document == nil ? "Joindre" : "Remplacer") { Self.endEditing(); showPicker = true }
                .font(.callout.weight(.semibold))
                .disabled(model.isUploading(member: ref, kind: kind))
                .accessibilityIdentifier("\(id).attach")
        }
        .documentPicker(isPresented: $showPicker, title: question.label, baseName: "\(kind)-\(ref)", sample: .document) { picked in
            Task { await model.upload(picked, member: ref, kind: kind) }
        }
    }

    private var yesNo: some View {
        Picker(question.label, selection: value) {
            Text("Oui").tag("true")
            Text("Non").tag("false")
        }
        .pickerStyle(.segmented)
        .accessibilityIdentifier(id)
    }

    private func detailField(_ label: String) -> some View {
        TextField(label, text: detail, axis: .vertical)
            .textFieldStyle(.roundedBorder)
            .accessibilityIdentifier("\(id).detail")
    }
}

// MARK: - Documents

private struct DocumentTarget: Identifiable, Equatable {
    let memberRef: String
    let kind: String
    let label: String
    var id: String { "\(memberRef)|\(kind)" }
}

private struct DocumentsStep: View {
    @Bindable var model: SubscriptionViewModel
    @State private var target: DocumentTarget?
    @State private var showPicker = false

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            Text("Pièces à fournir").font(DS.Typography.title)
            // Which documents are required is the insurer's setting (server rules), never fixed in the app.
            let labels = model.documentLabels
            Group {
                if labels.required.isEmpty {
                    Text("Toutes les pièces sont facultatives : vous pouvez les joindre maintenant ou continuer sans elles.")
                } else if labels.optional.isEmpty {
                    Text("Pièces obligatoires : \(labels.required.joined(separator: ", ")).")
                } else {
                    Text("Pièces obligatoires : \(labels.required.joined(separator: ", ")). Facultatives : \(labels.optional.joined(separator: ", ")).")
                }
            }
            .font(.callout).foregroundStyle(DS.Palette.textSecondary)
            .accessibilityIdentifier("subscription.documents.intro")
            ForEach(model.members) { member in
                VStack(alignment: .leading, spacing: DS.Spacing.m) {
                    Text(member.fullName).font(.headline)
                    ForEach(model.documentRules(for: member)) { rule in
                        DocumentRow(model: model, member: member, rule: rule) {
                            target = DocumentTarget(memberRef: member.ref, kind: rule.kind, label: rule.label)
                            showPicker = true
                        }
                    }
                }
                .card()
            }
            if !model.missingDocuments.isEmpty {
                Text("Encore \(model.missingDocuments.count) document(s) obligatoire(s).")
                    .font(.footnote.weight(.semibold)).foregroundStyle(DS.Palette.warning)
                    .accessibilityIdentifier("subscription.documents.missing")
            }
        }
        .documentPicker(isPresented: $showPicker, title: target?.label ?? String(localized: "Ajouter un document", bundle: .appLanguage),
                        baseName: target.map { "\($0.kind)-\($0.memberRef)" } ?? "document", sample: .document) { picked in
            guard let target else { return }
            Task { await model.upload(picked, member: target.memberRef, kind: target.kind) }
        }
    }
}

private struct DocumentRow: View {
    let model: SubscriptionViewModel
    let member: ApplicationMember
    let rule: SubscriptionQuestionnaire.DocumentRule
    let onAdd: () -> Void

    private var key: String { "subscription.document.\(member.ref).\(rule.kind)" }

    var body: some View {
        let document = model.document(member: member.ref, kind: rule.kind)
        HStack(spacing: DS.Spacing.m) {
            Image(systemName: document == nil ? "doc.badge.plus" : "checkmark.circle.fill")
                .foregroundStyle(document == nil ? DS.Palette.textSecondary : DS.Palette.success)
                .frame(width: 28)
                .accessibilityHidden(true)
            VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                Text(rule.label).font(.subheadline.weight(.semibold))
                if let progress = model.uploadProgress[SubscriptionViewModel.uploadKey(member: member.ref, kind: rule.kind)] {
                    ProgressView(value: progress).tint(DS.Palette.accent)
                } else if let document {
                    Text(document.fileName ?? String(localized: "Document reçu", bundle: .appLanguage))
                        .font(.caption).foregroundStyle(DS.Palette.success)
                        .accessibilityIdentifier("\(key).status")
                } else {
                    Text(rule.required ? "Obligatoire" : "Facultatif").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
            }
            Spacer()
            Button(document == nil ? "Ajouter" : "Remplacer", action: onAdd)
                .font(.callout.weight(.semibold))
                .disabled(model.isUploading(member: member.ref, kind: rule.kind))
                .accessibilityIdentifier(key)
        }
    }
}

// MARK: - Estimate

private struct EstimateStep: View {
    @Bindable var model: SubscriptionViewModel

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            Text("Votre estimation").font(DS.Typography.title)
            if let estimate = model.estimate {
                EstimateDetails(estimate: estimate)
            } else if model.isSaving {
                SkeletonCard(lines: 4)
            } else {
                Text("Estimation indisponible pour le moment.").font(.callout).foregroundStyle(DS.Palette.textSecondary)
            }
            MissingList(items: model.application?.missing ?? [])
        }
    }
}

/// Per-beneficiary premium, surcharges (%), exclusions and messages, fees, total and waiting periods — as computed
/// by the server. Never final before staff approval.
struct EstimateDetails: View {
    let estimate: Estimate

    private static var disclaimer: String { String(localized: "Estimation sous réserve de validation par l'assureur.", bundle: .appLanguage) }

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            if !estimate.isFinal {
                MessageBanner(message: Message(level: .info, text: Self.disclaimer))
                    .accessibilityIdentifier("subscription.estimate.disclaimer")
            }
            if estimate.provisionalPricing {
                StatusBadge(text: String(localized: "Tarif provisoire", bundle: .appLanguage), tone: .warning)
            }
            ForEach(estimate.messages.filter { $0.text != Self.disclaimer && $0.text != "Estimation sous réserve de validation par l'assureur." }, id: \.self) {
                MessageBanner(message: $0)
            }
            ForEach(estimate.members) { member in
                MemberEstimateCard(member: member)
            }
            VStack(alignment: .leading, spacing: DS.Spacing.s) {
                ForEach(estimate.fees, id: \.self) { InfoRow(label: $0.label, value: Money.format($0.amount)) }
                if !estimate.fees.isEmpty { Divider() }
                HStack(alignment: .firstTextBaseline) {
                    Text(estimate.isFinal ? "Prime définitive" : "Prime estimée").font(.headline)
                    Spacer()
                    VStack(alignment: .trailing, spacing: 0) {
                        Text(Money.format(estimate.totalPremium))
                            .font(DS.Typography.amountSmall)
                            .accessibilityIdentifier("subscription.estimate.total")
                        Text(estimate.periodLabel).font(.caption).foregroundStyle(DS.Palette.textSecondary)
                    }
                }
            }
            .card()
            if !estimate.waitingPeriods.isEmpty {
                VStack(alignment: .leading, spacing: DS.Spacing.xs) {
                    Text("Délais d'attente").font(.headline)
                    ForEach(estimate.waitingPeriods, id: \.self) { Text("• \($0)").font(.callout) }
                }
                .card()
            }
        }
    }
}

private struct MemberEstimateCard: View {
    let member: Estimate.Member

    private func amount(_ value: Int?) -> String {
        guard !member.isPriceMissing, let value else { return "—" }
        return Money.format(value)
    }

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.s) {
            HStack(alignment: .top) {
                VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                    Text(member.fullName).font(.subheadline.weight(.semibold))
                    Text(member.age.map { String(localized: "\(member.relationLabel) · \($0) ans", bundle: .appLanguage) } ?? member.relationLabel)
                        .font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
                Spacer()
                if !member.eligible {
                    StatusBadge(text: String(localized: "Non éligible", bundle: .appLanguage), tone: .danger)
                }
            }
            // No price row ("Tarif manquant", explained in the member's messages): the insurer sets the premium.
            InfoRow(label: String(localized: "Prime de base", bundle: .appLanguage), value: amount(member.basePremium))
                .accessibilityIdentifier("subscription.estimate.member.\(member.ref).base")
            ForEach(member.surcharges, id: \.self) { surcharge in
                InfoRow(label: surcharge.label, value: "+ \(Percent.format(surcharge.rate))")
            }
            if member.surchargeRate > 0 {
                InfoRow(label: String(localized: "Surprime (\(Percent.format(member.surchargeRate)))", bundle: .appLanguage),
                        value: member.isPriceMissing ? "—" : member.surchargeAmount.map { "+ " + Money.format($0) } ?? "—")
            }
            if !member.exclusions.isEmpty {
                InfoRow(label: String(localized: "Exclusions", bundle: .appLanguage), value: member.exclusions.joined(separator: ", "))
            }
            ForEach(member.messages, id: \.self) { MessageBanner(message: $0) }
            Divider()
            InfoRow(label: String(localized: "Prime", bundle: .appLanguage), value: amount(member.premium), emphasized: true)
                .accessibilityIdentifier("subscription.estimate.member.\(member.ref).premium")
        }
        .card()
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier("subscription.estimate.member.\(member.ref)")
    }
}

private struct MissingList: View {
    let items: [String]

    var body: some View {
        if !items.isEmpty {
            VStack(alignment: .leading, spacing: DS.Spacing.xs) {
                Text("Éléments manquants").font(.headline)
                ForEach(items, id: \.self) { Text("• \($0)").font(.callout) }
            }
            .padding(DS.Spacing.m)
            .frame(maxWidth: .infinity, alignment: .leading)
            .background(DS.Palette.warningSoft, in: RoundedRectangle(cornerRadius: DS.Radius.m))
            .accessibilityIdentifier("subscription.missing")
        }
    }
}

// MARK: - Declaration

private struct DeclarationStep: View {
    @Bindable var model: SubscriptionViewModel

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            Text("Déclaration").font(DS.Typography.title)
            VStack(alignment: .leading, spacing: DS.Spacing.s) {
                InfoRow(label: String(localized: "Formule", bundle: .appLanguage), value: model.product?.name ?? "—")
                InfoRow(label: String(localized: "Bénéficiaires", bundle: .appLanguage), value: "\(model.members.count)")
                if let estimate = model.estimate {
                    InfoRow(label: String(localized: "Prime estimée", bundle: .appLanguage), value: Money.format(estimate.totalPremium), emphasized: true)
                }
            }
            .card()
            if let declaration = model.questionnaire?.declaration {
                VStack(alignment: .leading, spacing: DS.Spacing.s) {
                    Text(declaration.text).font(.callout)
                        .accessibilityIdentifier("subscription.declaration.text")
                    Text("Version \(declaration.version)").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                }
                .card()
            }
            Toggle("Je certifie l'exactitude de mes déclarations et j'accepte cette déclaration", isOn: $model.acceptedDeclaration)
                .tint(DS.Palette.accent)
                .accessibilityIdentifier("subscription.acceptDeclaration")
            MissingList(items: model.application?.missing ?? [])
            Text("Après l'envoi, l'assureur étudie votre demande. Vous serez informé de sa décision par e-mail et dans l'application.")
                .font(.footnote).foregroundStyle(DS.Palette.textSecondary)
        }
    }
}

// MARK: - Status screens

/// Payment of the application as the server reports it (`Application.payment`): pay now before the decision, payment
/// held, balance after a higher approval, refund owed or made. Shared by the home card and the status screen.
struct ApplicationPaymentStatus: View {
    let application: Application
    let onPay: () -> Void

    var body: some View {
        if let payment = application.payment, hasContent(payment) {
            VStack(alignment: .leading, spacing: DS.Spacing.s) {
                if let held = payment.held {
                    Label {
                        Text("Paiement reçu (\(Money.format(held.amount))), en attente de validation")
                    } icon: {
                        Image(systemName: "clock.badge.checkmark").foregroundStyle(DS.Palette.accent)
                    }
                    .font(.callout)
                    .accessibilityIdentifier("application.payment.held")
                }
                if payment.topUpDue > 0 {
                    Text("Complément à payer : \(Money.format(payment.topUpDue))")
                        .font(.callout.weight(.semibold))
                        .accessibilityIdentifier("application.payment.topUp")
                    Button("Payer le complément", action: onPay)
                        .buttonStyle(.primary)
                        .accessibilityIdentifier("application.payment.payTopUp")
                } else if application.isUnderReview, payment.held == nil, payment.canPayNow, payment.amountDue > 0 {
                    Button("Payer maintenant (\(Money.format(payment.amountDue)))", action: onPay)
                        .buttonStyle(.primary)
                        .accessibilityIdentifier("application.payment.payNow")
                }
                if let refund = payment.refund {
                    Group {
                        if refund.isDone, let date = refund.refundedAt {
                            Text("Remboursé le \(DateText.day(date)) : \(Money.format(refund.amount))")
                        } else if refund.isDone {
                            Text("Remboursé : \(Money.format(refund.amount))")
                        } else {
                            Text("Remboursement à venir : \(Money.format(refund.amount))")
                        }
                    }
                    .font(.callout)
                    .accessibilityIdentifier("application.payment.refund")
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
        }
    }

    private func hasContent(_ payment: ApplicationPayment) -> Bool {
        payment.held != nil || payment.topUpDue > 0 || payment.refund != nil
            || (application.isUnderReview && payment.canPayNow && payment.amountDue > 0)
    }
}

private struct SubmittedStep: View {
    let model: SubscriptionViewModel
    let onDone: () -> Void
    @State private var confirmCancel = false

    var body: some View {
        VStack(spacing: DS.Spacing.l) {
            Image(systemName: model.heldPaymentConfirmed ? "checkmark.circle.fill" : model.justSubmitted ? "paperplane.circle.fill" : "hourglass.circle.fill")
                .font(.system(size: 64)).foregroundStyle(model.heldPaymentConfirmed ? DS.Palette.success : DS.Palette.accent)
                .accessibilityHidden(true)
            Text(model.heldPaymentConfirmed ? "Paiement reçu" : model.justSubmitted ? "Demande envoyée" : "En cours d'étude").font(DS.Typography.title)
                .accessibilityIdentifier("subscription.submitted.title")
            if model.heldPaymentConfirmed {
                MessageBanner(message: model.heldPaymentMessage).accessibilityIdentifier("subscription.heldPayment")
            }
            if let application = model.application {
                VStack(alignment: .leading, spacing: DS.Spacing.s) {
                    InfoRow(label: String(localized: "N° de demande", bundle: .appLanguage), value: application.number, emphasized: true)
                        .accessibilityIdentifier("subscription.applicationNumber")
                    HStack {
                        Text("Statut").font(.callout).foregroundStyle(DS.Palette.textSecondary)
                        Spacer()
                        StatusBadge(application.status)
                    }
                    ApplicationPaymentStatus(application: application) { model.payNow() }
                }
                .card()
            }
            Text("L'assureur étudie votre dossier. Vous recevrez sa décision par e-mail et dans l'application, avec le montant définitif de votre prime.")
                .font(.callout).foregroundStyle(DS.Palette.textSecondary).multilineTextAlignment(.center)
            Button("Retour à l'accueil", action: onDone)
                .buttonStyle(.primary)
                .accessibilityIdentifier("subscription.done")
            if model.application?.state == .submitted {
                Button("Annuler ma demande", role: .destructive) { confirmCancel = true }
                    .font(.callout.weight(.semibold))
                    .accessibilityIdentifier("subscription.cancelApplication")
            }
        }
        .frame(maxWidth: .infinity)
        .padding(.top, DS.Spacing.xl)
        .confirmationDialog("Annuler votre demande ?", isPresented: $confirmCancel, titleVisibility: .visible) {
            Button("Annuler la demande", role: .destructive) { Task { await model.cancelApplication() } }
            Button("Garder ma demande", role: .cancel) {}
        }
    }
}

private struct ApplicationPaymentStep: View {
    let model: SubscriptionViewModel

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            if model.application?.isUnderReview == true {
                // Paid before the insurer's decision (setting `payBeforeReview`): held until the decision.
                Text("Payer ma cotisation").font(DS.Typography.title)
                MessageBanner(message: Message(level: .info, text: String(localized: "Votre dossier est en cours d'étude. Vous pouvez payer dès maintenant : le paiement est mis en attente jusqu'à la décision de l'assureur, et remboursé si votre demande n'est pas acceptée.", bundle: .appLanguage)))
                    .accessibilityIdentifier("subscription.payBeforeReview")
                if let number = model.application?.number {
                    InfoRow(label: String(localized: "N° de demande", bundle: .appLanguage), value: number).card()
                }
            } else {
                Text("Demande acceptée").font(DS.Typography.title)
                if let message = model.application?.message { MessageBanner(message: message) }
            }
            if let policy = model.application?.policy {
                VStack(alignment: .leading, spacing: DS.Spacing.s) {
                    InfoRow(label: String(localized: "N° de contrat", bundle: .appLanguage), value: policy.number, emphasized: true)
                    if let number = model.application?.number {
                        InfoRow(label: String(localized: "N° de demande", bundle: .appLanguage), value: number)
                    }
                    if let sentTo = policy.paymentLinkSentTo {
                        Text("Un lien de paiement a aussi été envoyé à \(sentTo).").font(.caption).foregroundStyle(DS.Palette.textSecondary)
                    }
                }
                .card()
            }
            if let estimate = model.estimate { EstimateDetails(estimate: estimate) }
            if let payment = model.payment {
                PaymentStepView(model: payment) { Task { await model.paymentSucceeded() } }
            }
            if model.application?.isUnderReview == true, model.payment?.phase == .choosing {
                Button("Payer plus tard") { model.payLater() }
                    .buttonStyle(.secondary)
                    .accessibilityIdentifier("subscription.payLater")
            }
        }
    }
}

private struct PaidStep: View {
    @Bindable var model: SubscriptionViewModel
    @Environment(AppEnvironment.self) private var env

    var body: some View {
        VStack(spacing: DS.Spacing.l) {
            Image(systemName: "checkmark.seal.fill").font(.system(size: 64)).foregroundStyle(DS.Palette.success)
                .accessibilityHidden(true)
            Text("Bienvenue chez \(Tenant.current.displayName) !").font(DS.Typography.title).multilineTextAlignment(.center)
            VStack(alignment: .leading, spacing: DS.Spacing.s) {
                if let memberNumber = model.memberNumber {
                    InfoRow(label: String(localized: "N° d'adhérent", bundle: .appLanguage), value: memberNumber, emphasized: true)
                        .accessibilityIdentifier("subscription.memberNumber")
                }
                if let policy = model.application?.policy {
                    InfoRow(label: String(localized: "N° de contrat", bundle: .appLanguage), value: policy.number)
                        .accessibilityIdentifier("subscription.policyNumber")
                }
            }
            .card()
            Text("Votre contrat est actif. La carte tiers-payant de chaque bénéficiaire est disponible ; la facture et les conditions particulières vous ont été envoyées par e-mail.")
                .font(.callout).foregroundStyle(DS.Palette.textSecondary).multilineTextAlignment(.center)
            Button("Voir ma carte") {
                env.router.presentedSheet = nil
                env.router.selectedTab = .card
            }
            .buttonStyle(.primary)
            .accessibilityIdentifier("subscription.showCard")
            Button {
                Task { await model.openInvoice() }
            } label: {
                if model.isDownloadingInvoice { ProgressView() } else { Text("Télécharger la facture") }
            }
            .buttonStyle(.secondary)
            .disabled(model.isDownloadingInvoice || model.application?.policy == nil)
            .accessibilityIdentifier("subscription.invoice")
            Button("Aller à l'accueil") { env.router.presentedSheet = nil }
                .font(.callout.weight(.semibold))
                .accessibilityIdentifier("subscription.home")
        }
        .frame(maxWidth: .infinity)
        .padding(.top, DS.Spacing.xl)
        .quickLookPreview($model.invoicePreviewURL)
    }
}

private struct ClosedStep: View {
    let model: SubscriptionViewModel
    let onDone: () -> Void

    var body: some View {
        VStack(spacing: DS.Spacing.l) {
            Image(systemName: "doc.text.magnifyingglass").font(.system(size: 56)).foregroundStyle(DS.Palette.textSecondary)
                .accessibilityHidden(true)
            if let application = model.application {
                Text("Demande \(application.number)").font(.headline)
                StatusBadge(application.status).accessibilityIdentifier("subscription.closed.status")
                if let message = application.message { MessageBanner(message: message) }
                ApplicationPaymentStatus(application: application) {}.card()
                if application.state == .cancelled {
                    Button("Nouvelle demande") { model.startNewApplication() }
                        .buttonStyle(.primary)
                        .accessibilityIdentifier("subscription.restart")
                }
            }
            Button("Retour à l'accueil", action: onDone)
                .buttonStyle(.secondary)
                .accessibilityIdentifier("subscription.done")
        }
        .frame(maxWidth: .infinity)
        .padding(.top, DS.Spacing.xl)
    }
}

