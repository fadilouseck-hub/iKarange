import SwiftUI

enum AuthRoute: Hashable { case login, forgotPassword }

struct AuthFlowView: View {
    @State private var path: [AuthRoute] = []

    var body: some View {
        NavigationStack(path: $path) {
            WelcomeView(path: $path)
                .navigationDestination(for: AuthRoute.self) { route in
                    switch route {
                    case .login: LoginView(path: $path)
                    case .forgotPassword: ForgotPasswordView()
                    }
                }
        }
    }
}

struct WelcomeView: View {
    @Binding var path: [AuthRoute]
    @Environment(AppEnvironment.self) private var env

    var body: some View {
        VStack(spacing: DS.Spacing.xl) {
            Spacer()
            BrandMark(size: 72)
            VStack(spacing: DS.Spacing.s) {
                Text("Votre santé, simplement assurée")
                    .font(DS.Typography.title)
                    .multilineTextAlignment(.center)
                Text("Carte tiers-payant, remboursements et réseau de soins dans votre poche.")
                    .font(.callout)
                    .foregroundStyle(DS.Palette.textSecondary)
                    .multilineTextAlignment(.center)
            }
            VStack(alignment: .leading, spacing: DS.Spacing.m) {
                FeatureLine(symbol: "qrcode", text: "Présentez votre carte digitale chez le prestataire")
                FeatureLine(symbol: "camera.viewfinder", text: "Déclarez un sinistre en photographiant la facture")
                FeatureLine(symbol: "map", text: "Trouvez une pharmacie ou une clinique conventionnée")
            }
            .card()
            Spacer()
            VStack(spacing: DS.Spacing.m) {
                if env.features.selfRegistration {
                    // Both start the online application at its account step (no SMS verification).
                    Button("Nouvelle souscription") { env.router.presentedSheet = .subscription }
                        .buttonStyle(.primary)
                        .accessibilityIdentifier("welcome.subscribe")
                    Button("Se connecter") { path.append(.login) }
                        .buttonStyle(.secondary)
                        .accessibilityIdentifier("welcome.login")
                    Button("Créer un compte") { env.router.presentedSheet = .subscription }
                        .font(.callout.weight(.semibold))
                        .tint(DS.Palette.accent)
                        .accessibilityIdentifier("welcome.register")
                } else {
                    Button("Se connecter") { path.append(.login) }
                        .buttonStyle(.primary)
                        .accessibilityIdentifier("welcome.login")
                }
            }
            Text(verbatim: "Copyright © \(Tenant.current.copyrightHolder)").font(.caption).foregroundStyle(DS.Palette.textSecondary)
        }
        .padding(DS.Spacing.xl)
        .screenBackground()
        .toolbar(.hidden, for: .navigationBar)
    }
}

private struct FeatureLine: View {
    let symbol: String
    /// Catalog key (French source), translated like any `Text` literal.
    let text: LocalizedStringKey

    var body: some View {
        HStack(spacing: DS.Spacing.m) {
            Image(systemName: symbol)
                .frame(width: 28)
                .foregroundStyle(DS.Palette.accent)
                .accessibilityHidden(true)
            Text(text).font(.callout)
        }
    }
}

/// `+221` prefix and formatted national number.
struct PhoneField: View {
    @Binding var phone: String
    var error: String?
    /// Raw field text, reformatted on every change (a transforming Binding would not refresh the field
    /// once the formatted value stops changing, letting extra digits show).
    @State private var text = ""

    var body: some View {
        LabeledField(label: String(localized: "Numéro de téléphone", bundle: .appLanguage), error: error) {
            HStack(spacing: DS.Spacing.s) {
                Text("🇸🇳 +221").foregroundStyle(DS.Palette.textSecondary).accessibilityHidden(true)
                TextField("77 123 45 67", text: $text)
                    .onAppear { text = phone }
                    .onChange(of: text) { _, newValue in
                        let formatted = PhoneNumber.formatInput(newValue)
                        if formatted != newValue { text = formatted }
                        phone = formatted
                    }
                    .keyboardType(.phonePad)
                    .textContentType(.telephoneNumber)
                    .accessibilityLabel(Text("Numéro de téléphone, indicatif plus 221"))
                    .accessibilityIdentifier("auth.phone")
            }
        }
    }
}

struct LoginView: View {
    @Binding var path: [AuthRoute]

    var body: some View {
        WithModel({ LoginViewModel(api: $0.api, session: $0.session, identifierKind: $0.loginIdentifier) }) { model in
            LoginForm(model: model, path: $path)
        }
        .navigationTitle("Connexion")
        .navigationBarTitleDisplayMode(.inline)
        .screenBackground()
    }
}

private struct LoginForm: View {
    @Bindable var model: LoginViewModel
    @Binding var path: [AuthRoute]
    @Environment(AppEnvironment.self) private var env

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: DS.Spacing.l) {
                Text("Heureux de vous revoir").font(DS.Typography.title)
                if env.features.otpLogin {
                    Picker("Méthode", selection: $model.mode) {
                        ForEach(LoginViewModel.Mode.allCases) { Text($0.label).tag($0) }
                    }
                    .pickerStyle(.segmented)
                }

                if model.identifierKind == .username {
                    // Members use their portal login; online applicants use their e-mail.
                    LabeledField(label: String(localized: "Identifiant ou e-mail", bundle: .appLanguage)) {
                        TextField("Votre identifiant ou e-mail", text: $model.username)
                            .textContentType(.username)
                            .keyboardType(.emailAddress)
                            .textInputAutocapitalization(.never)
                            .autocorrectionDisabled()
                            .accessibilityIdentifier("auth.username")
                    }
                } else {
                    PhoneField(phone: $model.otp.phone, error: model.error?.fieldErrors["phone"])
                }

                if model.mode == .password {
                    LabeledField(label: String(localized: "Mot de passe", bundle: .appLanguage)) {
                        SecureField("Votre mot de passe", text: $model.password)
                            .textContentType(.password)
                            .accessibilityIdentifier("auth.password")
                    }
                    if env.features.passwordReset {
                        Button("Mot de passe oublié ?") { path.append(.forgotPassword) }
                            .font(.callout.weight(.semibold))
                    } else {
                        Text("Mot de passe oublié ? Contactez votre gestionnaire.")
                            .font(.footnote).foregroundStyle(DS.Palette.textSecondary)
                    }
                } else {
                    Text("Nous vous enverrons un code à 6 chiffres par SMS.")
                        .font(.callout).foregroundStyle(DS.Palette.textSecondary)
                }

                if let error = model.error, error.fieldErrors.isEmpty {
                    MessageBanner(message: Message(level: .error, text: error.userMessage))
                }

                Button(model.mode == .password ? "Se connecter" : "Recevoir le code") {
                    Task { await model.submit() }
                }
                .buttonStyle(.primary(loading: model.isLoading))
                .disabled(!model.canSubmit)
                .accessibilityIdentifier("auth.submit")
            }
            .padding(DS.Spacing.xl)
        }
        .scrollDismissesKeyboard(.interactively)
        .navigationDestination(isPresented: $model.showOTPEntry) {
            OTPEntryView(model: model.otp) { await model.completeOTP() }
        }
    }
}

struct OTPEntryView: View {
    @Bindable var model: OTPViewModel
    let onComplete: () async -> Void
    @FocusState private var focused: Bool

    var body: some View {
        ScrollView {
            VStack(alignment: .leading, spacing: DS.Spacing.l) {
                Text("Vérification").font(DS.Typography.title)
                Text("Saisissez le code envoyé au \(model.challenge?.maskedPhone ?? PhoneNumber.display(model.phone)).")
                    .font(.callout).foregroundStyle(DS.Palette.textSecondary)

                CodeBoxes(code: model.code)
                    .overlay {
                        TextField("", text: Binding(get: { model.code }, set: { model.setCode($0) }))
                            .keyboardType(.numberPad)
                            .textContentType(.oneTimeCode)
                            .focused($focused)
                            .foregroundStyle(.clear)
                            .tint(.clear)
                            .accessibilityLabel(Text("Code de vérification à 6 chiffres"))
                            .accessibilityIdentifier("auth.otp")
                    }
                    .onTapGesture { focused = true }

                if let error = model.error {
                    Text(error.fieldErrors["code"] ?? error.userMessage).font(.callout).foregroundStyle(DS.Palette.danger)
                }

                Button("Valider") { Task { await onComplete() } }
                    .buttonStyle(.primary(loading: model.isVerifying))
                    .disabled(!model.codeIsComplete || model.isVerifying)
                    .accessibilityIdentifier("auth.otp.submit")

                TimelineView(.periodic(from: .now, by: 1)) { context in
                    let remaining = Int((model.resendAvailableAt ?? .distantPast).timeIntervalSince(context.date).rounded(.up))
                    Button(remaining > 0 ? "Renvoyer le code (\(remaining) s)" : "Renvoyer le code") {
                        Task { await model.send() }
                    }
                    .disabled(remaining > 0 || model.isSending)
                    .font(.callout.weight(.semibold))
                    .frame(maxWidth: .infinity)
                }
            }
            .padding(DS.Spacing.xl)
        }
        .screenBackground()
        .navigationBarTitleDisplayMode(.inline)
        .onAppear { focused = true }
        .onChange(of: model.code) { _, code in
            if code.count == 6 { Task { await onComplete() } }
        }
    }
}

private struct CodeBoxes: View {
    let code: String

    var body: some View {
        HStack(spacing: DS.Spacing.s) {
            ForEach(0..<6, id: \.self) { index in
                let digit = index < code.count ? String(Array(code)[index]) : ""
                Text(digit)
                    .font(.title2.monospacedDigit().weight(.semibold))
                    .frame(maxWidth: .infinity, minHeight: 56)
                    .background(DS.Palette.surface, in: RoundedRectangle(cornerRadius: DS.Radius.m))
                    .overlay(RoundedRectangle(cornerRadius: DS.Radius.m)
                        .strokeBorder(index == code.count ? DS.Palette.accent : DS.Palette.border, lineWidth: index == code.count ? 2 : 1))
            }
        }
        .accessibilityHidden(true)
    }
}

/// Account step of the online application (`POST /auth/register`): identity, contact, password, CGU.
/// The submit button belongs to the hosting flow.
struct AccountForm: View {
    @Bindable var model: RegisterViewModel
    @Environment(\.openURL) private var openURL

    var body: some View {
        VStack(alignment: .leading, spacing: DS.Spacing.l) {
            Text("Créez votre compte pour commencer votre demande. Votre e-mail servira d'identifiant.")
                .font(.callout).foregroundStyle(DS.Palette.textSecondary)
            LabeledField(label: String(localized: "Prénom", bundle: .appLanguage), error: model.error?.fieldErrors["firstName"]) {
                TextField("Prénom", text: $model.firstName).textContentType(.givenName)
                    .accessibilityIdentifier("register.firstName")
            }
            LabeledField(label: String(localized: "Nom", bundle: .appLanguage), error: model.error?.fieldErrors["lastName"]) {
                TextField("Nom", text: $model.lastName).textContentType(.familyName)
                    .accessibilityIdentifier("register.lastName")
            }
            LabeledField(label: String(localized: "Date de naissance", bundle: .appLanguage), error: model.error?.fieldErrors["birthDate"]) {
                DatePicker("Date de naissance", selection: $model.birthDate, in: ...Date.now, displayedComponents: .date)
                    .labelsHidden()
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .accessibilityIdentifier("register.birthDate")
            }
            Picker("Sexe", selection: $model.gender) {
                ForEach(Gender.allCases) { Text($0.label).tag($0) }
            }
            .pickerStyle(.segmented)
            .accessibilityIdentifier("register.gender")
            LabeledField(label: String(localized: "E-mail", bundle: .appLanguage), error: model.emailError) {
                TextField("nom@exemple.com", text: $model.email)
                    .keyboardType(.emailAddress).textContentType(.emailAddress).textInputAutocapitalization(.never)
                    .autocorrectionDisabled()
                    .accessibilityIdentifier("register.email")
            }
            PhoneField(phone: $model.phone, error: model.phoneError)
            LabeledField(label: String(localized: "Adresse (commune, quartier)", bundle: .appLanguage), error: model.error?.fieldErrors["address"]) {
                TextField("Sicap Liberté, rue 10", text: $model.address).textContentType(.streetAddressLine1)
                    .accessibilityIdentifier("register.address")
            }
            LabeledField(label: String(localized: "Ville", bundle: .appLanguage), error: model.error?.fieldErrors["city"]) {
                TextField("Dakar", text: $model.city).textContentType(.addressCity)
                    .accessibilityIdentifier("register.city")
            }
            LabeledField(label: String(localized: "Mot de passe (8 caractères min.)", bundle: .appLanguage), error: model.passwordError) {
                SecureField("Mot de passe", text: $model.password).textContentType(.newPassword)
                    .accessibilityIdentifier("register.password")
            }
            LabeledField(label: String(localized: "Confirmation", bundle: .appLanguage), error: model.confirmationError) {
                SecureField("Confirmez", text: $model.passwordConfirmation).textContentType(.newPassword)
                    .accessibilityIdentifier("register.passwordConfirmation")
            }
            Toggle(isOn: $model.acceptedCGU) {
                VStack(alignment: .leading, spacing: DS.Spacing.xxs) {
                    Text("J'accepte les conditions générales d'utilisation")
                    if let url = model.cgu?.url ?? Tenant.current.termsOfUseURL ?? Tenant.current.privacyURL {
                        Button("Lire les CGU (version \(model.cguVersion))") { openURL(url) }
                            .font(.footnote.weight(.semibold))
                    }
                }
            }
            .tint(DS.Palette.accent)
            .accessibilityIdentifier("register.cgu")
            if let error = model.error, error.fieldErrors.isEmpty {
                MessageBanner(message: Message(level: .error, text: error.userMessage))
            }
        }
        .task { await model.loadCGU() }
    }
}

struct ForgotPasswordView: View {
    var body: some View {
        WithModel({ ForgotPasswordViewModel(api: $0.api, session: $0.session) }) { model in
            ForgotSteps(model: model)
        }
        .navigationTitle("Mot de passe oublié")
        .navigationBarTitleDisplayMode(.inline)
        .screenBackground()
    }
}

private struct ForgotSteps: View {
    @Bindable var model: ForgotPasswordViewModel

    var body: some View {
        switch model.step {
        case .phone:
            ScrollView {
                VStack(alignment: .leading, spacing: DS.Spacing.l) {
                    Text("Saisissez votre numéro : vous recevrez un code pour choisir un nouveau mot de passe.")
                        .font(.callout).foregroundStyle(DS.Palette.textSecondary)
                    PhoneField(phone: $model.otp.phone, error: model.otp.error?.fieldErrors["phone"])
                    if let error = model.otp.error, error.fieldErrors.isEmpty {
                        MessageBanner(message: Message(level: .error, text: error.userMessage))
                    }
                    Button("Recevoir le code") { Task { await model.sendCode() } }
                        .buttonStyle(.primary(loading: model.otp.isSending))
                        .disabled(!model.otp.phoneIsValid)
                }
                .padding(DS.Spacing.xl)
            }
        case .otp:
            OTPEntryView(model: model.otp) { await model.verifyCode() }
        case .newPassword:
            ScrollView {
                VStack(alignment: .leading, spacing: DS.Spacing.l) {
                    LabeledField(label: String(localized: "Nouveau mot de passe (8 caractères min.)", bundle: .appLanguage)) {
                        SecureField("Mot de passe", text: $model.password).textContentType(.newPassword)
                    }
                    LabeledField(label: String(localized: "Confirmation", bundle: .appLanguage), error: !model.confirmation.isEmpty && model.confirmation != model.password ? String(localized: "Les mots de passe ne correspondent pas.", bundle: .appLanguage) : nil) {
                        SecureField("Confirmez", text: $model.confirmation).textContentType(.newPassword)
                    }
                    if let error = model.error {
                        MessageBanner(message: Message(level: .error, text: error.userMessage))
                    }
                    Button("Enregistrer et se connecter") { Task { await model.save() } }
                        .buttonStyle(.primary(loading: model.isLoading))
                        .disabled(!model.canSave)
                }
                .padding(DS.Spacing.xl)
            }
        }
    }
}
