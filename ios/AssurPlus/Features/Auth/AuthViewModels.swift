import Foundation
import Observation

/// Sends and verifies one-time codes. Reused by login, sign-up and password reset.
@MainActor
@Observable
final class OTPViewModel {
    let purpose: OTPPurpose
    private let api: AssurAPI

    var phone = ""
    var code = ""
    private(set) var challenge: OTPChallenge?
    private(set) var resendAvailableAt: Date?
    private(set) var isSending = false
    private(set) var isVerifying = false
    var error: APIError?

    init(purpose: OTPPurpose, api: AssurAPI) {
        self.purpose = purpose
        self.api = api
    }

    var phoneIsValid: Bool { PhoneNumber.isValid(phone) }
    var codeIsComplete: Bool { code.count == 6 }

    @discardableResult
    func send() async -> Bool {
        guard let e164 = PhoneNumber.e164(phone) else {
            error = .server(status: 422, code: "invalid_phone", message: String(localized: "Numéro de téléphone invalide.", bundle: .appLanguage), fields: ["phone": String(localized: "Numéro sénégalais à 9 chiffres attendu.", bundle: .appLanguage)])
            return false
        }
        isSending = true
        defer { isSending = false }
        do {
            let challenge = try await api.sendOTP(phone: e164, purpose: purpose)
            self.challenge = challenge
            resendAvailableAt = .now.addingTimeInterval(TimeInterval(challenge.resendAfter))
            code = ""
            error = nil
            return true
        } catch {
            self.error = .wrap(error)
            return false
        }
    }

    /// Returns the verification token on success.
    func verify() async -> String? {
        guard let challenge, codeIsComplete else { return nil }
        isVerifying = true
        defer { isVerifying = false }
        do {
            let verification = try await api.verifyOTP(requestId: challenge.otpRequestId, code: code)
            error = nil
            return verification.verificationToken
        } catch {
            self.error = .wrap(error)
            code = ""
            return nil
        }
    }

    func setCode(_ value: String) {
        code = String(value.filter(\.isNumber).prefix(6))
    }
}

@MainActor
@Observable
final class LoginViewModel {
    enum Mode: String, CaseIterable, Identifiable {
        case password, otp
        var id: Self { self }
        var label: String { self == .password ? String(localized: "Mot de passe", bundle: .appLanguage) : String(localized: "Code SMS", bundle: .appLanguage) }
    }

    private let api: AssurAPI
    private let session: AuthSession
    var otp: OTPViewModel

    var mode: Mode = .password
    /// Username-login tenants sign in with the member login instead of a phone number.
    let identifierKind: Tenant.LoginIdentifier
    var username = ""
    var password = ""
    var showOTPEntry = false
    private(set) var isLoading = false
    var error: APIError?

    init(api: AssurAPI, session: AuthSession, identifierKind: Tenant.LoginIdentifier = .phone) {
        self.api = api
        self.session = session
        self.identifierKind = identifierKind
        otp = OTPViewModel(purpose: .login, api: api)
    }

    var canSubmit: Bool {
        if identifierKind == .username {
            return !username.trimmingCharacters(in: .whitespaces).isEmpty && !password.isEmpty && !isLoading
        }
        return otp.phoneIsValid && (mode == .otp || !password.isEmpty) && !isLoading
    }

    func submit() async {
        if identifierKind == .username {
            isLoading = true
            defer { isLoading = false }
            do {
                session.didAuthenticate(try await api.login(LoginRequest(identifier: username.trimmingCharacters(in: .whitespaces), password: password)))
            } catch {
                self.error = .wrap(error)
            }
            return
        }
        guard let phone = PhoneNumber.e164(otp.phone) else {
            error = .server(status: 422, code: "invalid_phone", message: String(localized: "Numéro de téléphone invalide.", bundle: .appLanguage), fields: [:])
            return
        }
        switch mode {
        case .password:
            isLoading = true
            defer { isLoading = false }
            do {
                session.didAuthenticate(try await api.login(LoginRequest(phone: phone, password: password)))
            } catch {
                self.error = .wrap(error)
            }
        case .otp:
            isLoading = true
            let sent = await otp.send()
            isLoading = false
            if sent { showOTPEntry = true } else { error = otp.error }
        }
    }

    func completeOTP() async {
        guard let token = await otp.verify(), let phone = PhoneNumber.e164(otp.phone) else { return }
        do {
            session.didAuthenticate(try await api.login(LoginRequest(phone: phone, verificationToken: token)))
        } catch {
            otp.error = .wrap(error)
        }
    }
}

/// Account creation for an online applicant (`POST /auth/register`, no SMS verification): identity, e-mail
/// (the login), phone, address, password and CGU. Signs the applicant in on success.
@MainActor
@Observable
final class RegisterViewModel {
    /// Sent when the server publishes no CGU document (`GET /legal/documents` empty) — see the mock legal fixture.
    static let fallbackCGUVersion = "CGU-2026-01"

    private let api: AssurAPI
    private let session: AuthSession

    var firstName = ""
    var lastName = ""
    var birthDate = Calendar.current.date(byAdding: .year, value: -30, to: .now) ?? .now
    var gender: Gender = .female
    var email = ""
    var phone = ""
    var address = ""
    var city = ""
    var password = ""
    var passwordConfirmation = ""
    var acceptedCGU = false
    private(set) var cgu: LegalDocument?
    private var cguLoaded = false
    private(set) var isLoading = false
    var error: APIError?

    init(api: AssurAPI, session: AuthSession) {
        self.api = api
        self.session = session
    }

    var cguVersion: String { cgu?.version ?? Self.fallbackCGUVersion }
    private var trimmedEmail: String { email.trimmingCharacters(in: .whitespaces).lowercased() }

    static func isValidEmail(_ value: String) -> Bool {
        let parts = value.split(separator: "@", omittingEmptySubsequences: false)
        guard parts.count == 2, !parts[0].isEmpty, !value.contains(" ") else { return false }
        let domain = parts[1]
        return domain.contains(".") && !domain.hasPrefix(".") && !domain.hasSuffix(".")
    }

    var emailError: String? {
        if let server = error?.fieldErrors["email"] { return server }
        guard !email.isEmpty else { return nil }
        return Self.isValidEmail(trimmedEmail) ? nil : String(localized: "Adresse e-mail invalide.", bundle: .appLanguage)
    }

    var phoneError: String? {
        if let server = error?.fieldErrors["phone"] { return server }
        guard !phone.isEmpty, !PhoneNumber.isValid(phone) else { return nil }
        return String(localized: "Numéro sénégalais à 9 chiffres attendu.", bundle: .appLanguage)
    }

    var passwordError: String? {
        if let server = error?.fieldErrors["password"] { return server }
        guard !password.isEmpty, password.count < 8 else { return nil }
        return String(localized: "8 caractères minimum.", bundle: .appLanguage)
    }

    var confirmationError: String? {
        guard !passwordConfirmation.isEmpty, password != passwordConfirmation else { return nil }
        return String(localized: "Les mots de passe ne correspondent pas.", bundle: .appLanguage)
    }

    var canSubmit: Bool {
        !firstName.trimmingCharacters(in: .whitespaces).isEmpty
            && !lastName.trimmingCharacters(in: .whitespaces).isEmpty
            && Self.isValidEmail(trimmedEmail) && PhoneNumber.isValid(phone)
            && password.count >= 8 && password == passwordConfirmation
            && acceptedCGU && !isLoading
    }

    func loadCGU() async {
        guard !cguLoaded else { return }
        cguLoaded = true
        cgu = try? await api.legalDocuments().first { $0.id == "cgu" }
    }

    /// Creates the account and signs in. Returns false (with `error` set) on failure.
    @discardableResult
    func submit() async -> Bool {
        guard canSubmit, let e164 = PhoneNumber.e164(phone) else { return false }
        isLoading = true
        defer { isLoading = false }
        error = nil
        let address = address.trimmingCharacters(in: .whitespaces)
        let city = city.trimmingCharacters(in: .whitespaces)
        let request = RegisterRequest(
            firstName: firstName.trimmingCharacters(in: .whitespaces),
            lastName: lastName.trimmingCharacters(in: .whitespaces),
            birthDate: LocalDay(date: birthDate), gender: gender,
            email: trimmedEmail, phone: e164,
            address: address.isEmpty ? nil : address, city: city.isEmpty ? nil : city,
            password: password, cguVersion: cguVersion)
        do {
            session.didAuthenticate(try await api.register(request))
            return true
        } catch {
            self.error = .wrap(error)
            return false
        }
    }
}

@MainActor
@Observable
final class ForgotPasswordViewModel {
    enum Step { case phone, otp, newPassword }

    private let api: AssurAPI
    private let session: AuthSession
    var otp: OTPViewModel
    var step: Step = .phone
    private var verificationToken: String?
    var password = ""
    var confirmation = ""
    private(set) var isLoading = false
    var error: APIError?

    init(api: AssurAPI, session: AuthSession) {
        self.api = api
        self.session = session
        otp = OTPViewModel(purpose: .resetPassword, api: api)
    }

    var canSave: Bool { password.count >= 8 && password == confirmation && !isLoading }

    func sendCode() async { if await otp.send() { step = .otp } }

    func verifyCode() async {
        if let token = await otp.verify() {
            verificationToken = token
            step = .newPassword
        }
    }

    func save() async {
        guard let verificationToken, let phone = PhoneNumber.e164(otp.phone) else { return }
        isLoading = true
        defer { isLoading = false }
        do {
            try await api.resetPassword(PasswordResetRequest(verificationToken: verificationToken, newPassword: password))
            session.didAuthenticate(try await api.login(LoginRequest(phone: phone, password: password)))
        } catch {
            self.error = .wrap(error)
        }
    }
}
