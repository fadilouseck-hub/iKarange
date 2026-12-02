import Foundation
import Testing
@testable import AssurPlus

@MainActor
@Suite("Auth")
struct AuthTests {
    @Test func fixturesDecode() throws {
        let account = try MockFixtures.account()
        let catalog = try MockFixtures.catalog()
        #expect(account.users.count == 2)
        #expect(catalog.paymentMethods.map(\.code) == ["wave", "orange_money", "card"])
        #expect(try !MockFixtures.providers().providers.isEmpty)

        // Shared iOS/Android subscription fixture: public questionnaire, SAMPLE matrix, provisional formulas.
        let subscription = try MockFixtures.subscription()
        #expect(subscription.questionnaire.version == "Q-2026-11")
        #expect(subscription.questionnaire.declaration.version == "DECL-2026-11")
        #expect(subscription.questionnaire.sections.map(\.id) == ["lifestyle", "biometrics", "history", "diseases", "vaccines"])
        #expect(subscription.questionnaire.general.map(\.id) == ["otherInsurance", "formerInsured", "familyDoctor"])
        #expect(subscription.questionnaire.documents.map(\.kind) == ["photo", "identity", "birth_certificate", "vaccination"])
        #expect(subscription.matrix.version == "SAMPLE-1")
        #expect(subscription.formulas.map(\.name) == ["Essentiel", "Sérénité", "Premium"])
        #expect(subscription.formulas.allSatisfy { $0.provisional })
        let kinds = Set(subscription.questionnaire.sections.flatMap(\.questions).map(\.kind))
        #expect(kinds == [.boolean, .text, .number, .choice, .bloodPressure, .pathologies, .document])
        let vaccination = subscription.questionnaire.sections.flatMap(\.questions).first { $0.id == "vaccins" }
        #expect(vaccination?.kind == .document && vaccination?.documentKind == "vaccination")
        let products = MockUnderwriting(fixture: subscription).products()
        #expect(products.map(\.id) == ["frm_1", "frm_2", "frm_3"])
        #expect(products.first?.premiumFrom == 95_000)
    }

    @Test func passwordLogin() async {
        let env = makeMockEnvironment()
        let model = LoginViewModel(api: env.api, session: env.session)
        model.otp.phone = "77 000 00 01"
        model.password = "assur1234"
        #expect(model.canSubmit)
        await model.submit()
        #expect(env.session.state == .signedIn)
        #expect(env.session.user?.firstName == "Awa")
        #expect(env.session.can(.familyManage))
    }

    @Test func wrongPasswordShowsServerMessage() async {
        let env = makeMockEnvironment()
        let model = LoginViewModel(api: env.api, session: env.session)
        model.otp.phone = "770000001"
        model.password = "nope"
        await model.submit()
        #expect(env.session.state != .signedIn)
        #expect(model.error?.userMessage == "Numéro ou mot de passe incorrect.")
    }

    @Test func otpLogin() async {
        let env = makeMockEnvironment()
        let model = LoginViewModel(api: env.api, session: env.session)
        model.mode = .otp
        model.otp.phone = "770000001"
        await model.submit()
        #expect(model.showOTPEntry)
        #expect(model.otp.challenge?.maskedPhone == "+221 77 *** ** 01")

        model.otp.setCode("12-34-56-99")
        #expect(model.otp.code == "123456")
        await model.completeOTP()
        #expect(env.session.state == .signedIn)
    }

    @Test func wrongOTPIsRejected() async {
        let env = makeMockEnvironment()
        let otp = OTPViewModel(purpose: .login, api: env.api)
        otp.phone = "770000001"
        #expect(await otp.send())
        otp.setCode("000000")
        #expect(await otp.verify() == nil)
        #expect(otp.error?.fieldErrors["code"] == "Code incorrect.")
        #expect(otp.code.isEmpty)
    }

    @Test func dependentHasRestrictedPermissions() async throws {
        let env = makeMockEnvironment()
        try await signIn(env, phone: "770000002")
        #expect(env.session.user?.role == .dependent)
        #expect(env.session.can(.cardView))
        #expect(!env.session.can(.familyManage))
        #expect(!env.session.can(.paymentsCreate))
    }

    /// Account creation without SMS: e-mail (the login), phone, password, CGU → signed in as an applicant.
    @Test func registrationWithoutOTP() async {
        let env = makeMockEnvironment()
        let model = RegisterViewModel(api: env.api, session: env.session)
        await model.loadCGU()
        #expect(model.cguVersion == "CGU-2026-01")
        #expect(!model.canSubmit)

        model.firstName = "Khady"
        model.lastName = "Sarr"
        model.email = "Khady.Sarr@example"
        #expect(model.emailError == "Adresse e-mail invalide.")
        model.email = " Khady.Sarr@Example.com "
        #expect(model.emailError == nil)
        model.phone = "78 123 45"
        #expect(model.phoneError != nil)
        model.phone = "78 123 45 67"
        #expect(model.phoneError == nil)
        model.address = "Sicap Liberté 2"
        model.city = "Dakar"
        model.password = "court"
        #expect(model.passwordError == "8 caractères minimum.")
        model.password = "motdepasse"
        model.passwordConfirmation = "motdepass"
        #expect(model.confirmationError == "Les mots de passe ne correspondent pas.")
        model.passwordConfirmation = "motdepasse"
        #expect(!model.canSubmit) // CGU not accepted yet
        model.acceptedCGU = true
        #expect(model.canSubmit)

        #expect(await model.submit())
        #expect(env.session.state == .signedIn)
        let user = env.session.user
        #expect(user?.hasActivePolicy == false)
        #expect(user?.memberNumber == nil)
        #expect(user?.email == "khady.sarr@example.com")
        #expect(user?.address == "Sicap Liberté 2")
        #expect(env.session.permissions == [.subscriptionCreate, .paymentsCreate, .paymentsView, .profileEdit])

        // The applicant signs in again with the e-mail.
        let other = makeMockEnvironment()
        _ = try? await other.api.register(RegisterRequest(
            firstName: "Khady", lastName: "Sarr", birthDate: LocalDay(year: 1995, month: 1, day: 2), gender: .female,
            email: "khady@example.com", phone: "+221761234567", password: "motdepasse", cguVersion: "CGU-2026-01"))
        let login = LoginViewModel(api: other.api, session: other.session, identifierKind: .username)
        login.username = "KHADY@example.com"
        login.password = "motdepasse"
        await login.submit()
        #expect(other.session.state == .signedIn)
    }

    @Test func registeringAnExistingEmailFails() async {
        let env = makeMockEnvironment()
        let model = RegisterViewModel(api: env.api, session: env.session)
        model.firstName = "Awa"
        model.lastName = "Diop"
        model.email = "awa.diop@example.com" // demo principal
        model.phone = "78 765 43 21"
        model.password = "motdepasse"
        model.passwordConfirmation = "motdepasse"
        model.acceptedCGU = true
        #expect(await model.submit() == false)
        #expect(env.session.state != .signedIn)
        #expect(model.error?.userMessage.contains("existe déjà") == true)
        #expect(model.emailError == "E-mail déjà utilisé.")
    }

    @Test func passwordResetThenLogin() async {
        let env = makeMockEnvironment()
        let model = ForgotPasswordViewModel(api: env.api, session: env.session)
        model.otp.phone = "770000001"
        await model.sendCode()
        model.otp.setCode(MockServer.otpCode)
        await model.verifyCode()
        #expect(model.step == .newPassword)
        model.password = "nouveau123"
        model.confirmation = "nouveau123"
        await model.save()
        #expect(env.session.state == .signedIn)
    }

    @Test func logoutClearsEverything() async throws {
        let env = makeMockEnvironment()
        try await signIn(env)
        env.cache.store(["x"], key: .dashboard)
        await env.session.logout()
        #expect(env.session.state == .signedOut)
        #expect(env.session.user == nil)
        #expect(env.cache.load([String].self, key: .dashboard) == nil)
    }

    /// The online application (medical answers, documents) is never shown above the biometric lock screen.
    @Test func subscriptionSheetIsNeverShownWhileLocked() async throws {
        let env = makeMockEnvironment()
        // Opened at launch: waits for the session state, and survives a launch that ends signed out.
        env.router.open(url: try #require(URL(string: "assurplus://subscribe")))
        #expect(env.router.presentedSheet == .subscription)
        #expect(!env.presentsSubscription)
        await env.session.bootstrap()
        #expect(env.session.state == .signedOut)
        #expect(env.presentsSubscription) // account step

        try await signIn(env)
        #expect(env.presentsSubscription) // continues after the sign-in
        env.settings.biometricLockEnabled = true
        env.session.lock()
        #expect(env.session.state == .locked)
        #expect(!env.presentsSubscription)
        #expect(env.router.presentedSheet == .subscription) // comes back once unlocked
        env.session.unlock()
        #expect(env.presentsSubscription)

        // A link or a notification received while locked waits for the unlock.
        env.router.presentedSheet = nil
        env.session.lock()
        env.router.open(DeepLinkTarget(kind: .subscription, id: nil))
        #expect(!env.presentsSubscription)
        env.session.unlock()
        #expect(env.presentsSubscription)

        // Signing out from the lock screen drops it.
        env.session.lock()
        await env.session.logout()
        #expect(env.router.presentedSheet == nil)
        #expect(!env.presentsSubscription)
    }
}
