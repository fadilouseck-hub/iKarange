import CoreLocation
import Foundation

/// In-process fake backend for the MockAPI configuration and UI tests. It implements the OpenAPI contract
/// on top of the JSON fixtures and keeps state for the session (registration, applications, payments, claims…).
///
/// Everything "business" in here (premiums, underwriting, statuses progressing) is FAKE server behaviour, kept
/// out of the app on purpose. Test credentials: see `ios/README.md`. OTP code is always `123456`.
///
/// Online subscription: `MockUnderwriting` ports the server engine on the SAMPLE matrix of `mock-subscription.json`.
/// MOCK AUTO-APPROVAL (server setting `autoApprove`): `submit` returns the application `approved` (final estimate +
/// contract `pending_payment`) unless the decision is `review` or `ineligible`; then it stays `submitted` for the
/// insurer. A successful payment activates the contract.
actor MockServer: HTTPTransport {
    static let baseURL = URL(string: "https://mock.assurplus.local/v1")!
    static let otpCode = "123456"

    struct Household {
        var policy: PolicyDetail?
        var limits: Limits?
        var card: MemberCard
        var dependents: DependentsResponse
        var claims: [Claim]
        var payments: [Payment]
        var vault: [VaultDocument]
        var notifications: [AppNotification]
        var preferences: NotificationPreferences
    }

    struct Account {
        var me: Me
        var password: String?
        var householdId: String
        var beneficiaryId: String
    }

    /// Server-side state of an online application (`sub_applications`).
    struct ApplicationRecord {
        var id: String
        var number: String
        var status: String
        var productId: String?
        var coverageRate: Int?
        var territoriality: String?
        var members: [ApplicationMember] = []
        var general: [QuestionnaireAnswer] = []
        var documents: [ApplicationDocument] = []
        var message: Message?
        var submittedAt: Date?
        var decidedAt: Date?
        var policy: ApplicationPolicy?
        var finalEstimate: Estimate?
        /// Set at submission: the next read takes the (mock) staff decision.
        var awaitingDecision = false
        /// Provisional contract opened at a review submission (`payBeforeReview`), at the estimated total.
        var provisionalPolicyId: String?
        var provisionalNumber: String?
        var provisionalAmount = 0
        /// Sum of the succeeded payments (held before the decision, then the balance).
        var paid = 0
        var firstPaidAt: Date?
        /// Accepted premium once approved (the contract's total).
        var policyTotal: Int?
        var refundAmount = 0
        var refundedAt: Date?

        var isUnderReview: Bool { status == "submitted" || status == "info_requested" }
    }

    /// Applicant permissions before activation (DESIGN §5.1).
    static let applicantPermissions: [Permission] = [.subscriptionCreate, .paymentsCreate, .paymentsView, .profileEdit]

    private let latency: Duration
    private let qrLifetime: TimeInterval
    private let catalog: MockCatalogFixture
    private let providers: [Provider]
    private let underwriting: MockUnderwriting

    private var accounts: [String: Account] = [:] // by user id
    private var households: [String: Household] = [:]
    private var accessTokens: [String: String] = [:]
    private var refreshTokens: [String: String] = [:]
    private var otpRequests: [String: (phone: String, purpose: OTPPurpose)] = [:]
    private var verifications: [String: String] = [:] // token → phone
    private var applications: [String: ApplicationRecord] = [:] // by user id
    private var invoices: [String: String] = [:] // policy id → invoice number
    private var paymentPolls: [String: Int] = [:]
    private var ocrPolls: [String: Int] = [:]
    private var claimPolls: [String: Int] = [:]
    private var uploads: [String: (size: Int, data: Data)] = [:]
    private var counter = 1000

    init(latency: Duration = .milliseconds(350), qrLifetime: TimeInterval = 60, bundle: Bundle = .main, subscription: MockSubscriptionFixture? = nil) {
        self.latency = latency
        self.qrLifetime = qrLifetime
        // Fixtures ship with the app; failing to decode them is a programming error caught by unit tests.
        let account = try! MockFixtures.account(bundle: bundle)
        catalog = try! MockFixtures.catalog(bundle: bundle)
        providers = (try? MockFixtures.providers(bundle: bundle).providers) ?? []
        underwriting = MockUnderwriting(fixture: subscription ?? (try! MockFixtures.subscription(bundle: bundle)))

        households["hh_demo"] = Household(
            policy: account.policy, limits: account.limits, card: account.card, dependents: account.dependents,
            claims: account.claims, payments: account.payments, vault: account.vault,
            notifications: account.notifications, preferences: catalog.notificationPreferences)
        let beneficiaryIds = ["usr_principal": "ben_awa", "usr_dependent": "ben_moussa"]
        for user in account.users {
            accounts[user.me.id] = Account(
                me: user.me, password: user.password, householdId: "hh_demo",
                beneficiaryId: beneficiaryIds[user.me.id] ?? "ben_awa")
        }
    }

    // MARK: Transport

    func send(_ request: URLRequest) async throws -> (Data, HTTPURLResponse) {
        try await Task.sleep(for: latency)
        let url = request.url ?? Self.baseURL
        let path = url.path.replacingOccurrences(of: Self.baseURL.path + "/", with: "")
        let parts = path.split(separator: "/").map(String.init)
        let method = HTTPMethod(rawValue: request.httpMethod ?? "GET") ?? .get
        let query = Dictionary(
            (URLComponents(url: url, resolvingAgainstBaseURL: false)?.queryItems ?? []).map { ($0.name, $0.value ?? "") },
            uniquingKeysWith: { $1 })
        do {
            let reply = try route(method: method, parts: parts, query: query, request: request)
            return (reply.body, HTTPURLResponse(url: url, statusCode: reply.status, httpVersion: "HTTP/1.1", headerFields: ["Content-Type": reply.contentType])!)
        } catch let failure as Failure {
            let body = try JSONSerialization.data(withJSONObject: ["error": ["code": failure.code, "message": failure.message, "fields": failure.fields]])
            return (body, HTTPURLResponse(url: url, statusCode: failure.status, httpVersion: "HTTP/1.1", headerFields: ["Content-Type": "application/json"])!)
        }
    }

    private struct Reply {
        var status = 200
        var body: Data
        var contentType = "application/json"
    }

    private struct Failure: Error {
        let status: Int
        let code: String
        let message: String
        var fields: [String: String] = [:]
    }

    private func json(_ value: some Encodable, status: Int = 200) throws -> Reply {
        Reply(status: status, body: try JSONCoding.encoder().encode(value))
    }

    private var empty: Reply { Reply(status: 204, body: Data()) }

    private func body<T: Decodable>(_ type: T.Type, _ request: URLRequest) throws -> T {
        guard let data = request.httpBody, let value = try? JSONCoding.decoder().decode(T.self, from: data) else {
            throw Failure(status: 400, code: "bad_request", message: "Requête invalide.")
        }
        return value
    }

    private func nextId(_ prefix: String) -> String {
        counter += 1
        return "\(prefix)_\(counter)"
    }

    // MARK: Routing

    private func route(method: HTTPMethod, parts: [String], query: [String: String], request: URLRequest) throws -> Reply {
        switch (method, parts.first) {
        case (_, "auth"): return try routeAuth(method: method, parts: Array(parts.dropFirst()), request: request)
        case (.get, "legal"): return try json(catalog.legal)
        // Public: the formulas and the questionnaire are readable before the account exists.
        case (.get, "products"): return try json(underwriting.products())
        case (.get, "subscription") where parts == ["subscription", "questionnaire"]: return try json(underwriting.questionnaire)
        default: break
        }

        let userId = try authenticate(request)
        let (template, ids) = Self.template(for: parts)
        switch (method, template) {
        case (.get, "me"): return try json(account(userId).me)
        case (.patch, "me"):
            let update = try body(MeUpdate.self, request)
            try mutateAccount(userId) {
                if let email = update.email { $0.me.email = email.isEmpty ? nil : email }
                if let address = update.address { $0.me.address = address }
                if let city = update.city { $0.me.city = city }
                if let language = update.preferredLanguage { $0.me.preferredLanguage = language }
            }
            return try json(account(userId).me)
        case (.put, "me/photo"):
            return try json(account(userId).me)
        case (.post, "me/password"):
            let change = try body(PasswordChangeRequest.self, request)
            guard try account(userId).password == change.currentPassword else {
                throw Failure(status: 422, code: "invalid_password", message: "Le mot de passe actuel est incorrect.", fields: ["currentPassword": "Mot de passe incorrect."])
            }
            try mutateAccount(userId) { $0.password = change.newPassword }
            return empty
        case (.get, "me/notification-preferences"): return try json(household(userId).preferences)
        case (.put, "me/notification-preferences"):
            let prefs = try body(NotificationPreferences.self, request)
            try mutateHousehold(userId) { $0.preferences = prefs }
            return try json(prefs)
        case (.post, "me/deletion-request"):
            return try json(ServerStatus(code: "requested", label: "Demande enregistrée — traitement sous 30 jours"))
        case (.get, "me/dashboard"): return try json(dashboard(userId))
        case (.get, "me/card"): return try json(card(userId))
        case (.get, "me/card/qr-token"):
            let token = "AP1." + UUID().uuidString.replacingOccurrences(of: "-", with: "").lowercased() + ".sig"
            return try json(QRToken(token: token, expiresAt: Date.now.addingTimeInterval(qrLifetime)))
        case (.get, "me/card/wallet-pass"):
            return Reply(body: Data("MOCK-PKPASS".utf8), contentType: "application/vnd.apple.pkpass")

        case (.get, "subscription/application"):
            return try json(ApplicationEnvelope(application: readApplication(userId)))
        case (.put, "subscription/application"):
            return try json(saveApplication(userId, try body(ApplicationUpdate.self, request)))
        case (.post, "subscription/application/documents"):
            return try json(addApplicationDocument(userId, try body(ApplicationDocumentCreate.self, request)), status: 201)
        case (.delete, "subscription/application/documents/:id"):
            let id = ids[0]
            guard var record = applications[userId], record.documents.contains(where: { $0.id == id }) else { throw notFound }
            guard Self.editable.contains(record.status) else { throw notEditable }
            record.documents.removeAll { $0.id == id }
            applications[userId] = record
            return empty
        case (.post, "subscription/application/submit"):
            return try json(submitApplication(userId, try body(ApplicationSubmit.self, request)))
        case (.post, "subscription/application/cancel"):
            return try json(cancelApplication(userId))
        // Instant contracts are gone: an application must be approved by staff first.
        case (.post, "quotes"), (.post, "policies"):
            throw Failure(status: 410, code: "app_update_required", message: "Mettez à jour l'application pour souscrire.")
        case (.get, "policies/:id/invoice.pdf"):
            let id = ids[0]
            guard let policy = try household(userId).policy, policy.summary.id == id, let invoice = invoices[id] else { throw notFound }
            return Reply(body: invoicePDF(policy, number: invoice), contentType: "application/pdf")
        case (.get, "policies/:id"):
            guard let policy = try household(userId).policy else { throw notFound }
            return try json(policy)
        case (.get, "policies/:id/conditions.pdf"):
            guard let policy = try household(userId).policy else { throw notFound }
            return Reply(body: conditionsPDF(policy), contentType: "application/pdf")
        case (.post, "policies/:id/termination-requests"):
            let status = ServerStatus(code: "requested", label: "Demande de résiliation envoyée")
            return try json(status, status: 201)

        case (.get, "dependents"): return try json(household(userId).dependents)
        case (.post, "dependents/requests"):
            let add = try body(DependentAddRequest.self, request)
            let pending = DependentRequest(
                id: nextId("dreq"), kind: .add, fullName: "\(add.firstName) \(add.lastName)",
                status: ServerStatus(code: "pending", label: "En attente de validation"), createdAt: .now,
                message: "Votre gestionnaire vérifiera les pièces justificatives.")
            try mutateHousehold(userId) { $0.dependents = DependentsResponse(dependents: $0.dependents.dependents, requests: [pending] + $0.dependents.requests, canRequestChanges: true, info: $0.dependents.info) }
            return try json(pending, status: 201)
        case (.delete, "dependents/:id"):
            let id = ids[0]
            let removal = try body(DependentRemoveRequest.self, request)
            guard let dependent = try household(userId).dependents.dependents.first(where: { $0.id == id }) else { throw notFound }
            let pending = DependentRequest(
                id: nextId("dreq"), kind: .remove, fullName: dependent.fullName,
                status: ServerStatus(code: "pending", label: "En attente de validation"), createdAt: .now,
                message: removal.reason)
            try mutateHousehold(userId) { $0.dependents = DependentsResponse(dependents: $0.dependents.dependents, requests: [pending] + $0.dependents.requests, canRequestChanges: true, info: $0.dependents.info) }
            return try json(pending, status: 202)

        case (.get, "payment-methods"): return try json(catalog.paymentMethods)
        case (.post, "payments"): return try json(createPayment(userId, try body(PaymentCreateRequest.self, request)), status: 201)
        case (.get, "payments"): return try json(household(userId).payments)
        case (.get, "payments/:id"):
            let id = ids[0]
            return try json(pollPayment(userId, id: id))

        case (.get, "claim-types"): return try json(catalog.claimTypes)
        case (.get, "claims"): return try json(visibleClaims(userId).map(summary))
        case (.post, "claims"): return try json(createClaim(userId, try body(ClaimCreateRequest.self, request)), status: 201)
        case (.get, "claims/:id"):
            let id = ids[0]
            return try json(pollClaim(userId, id: id))
        case (.patch, "claims/:id"):
            let id = ids[0]
            return try json(updateClaim(userId, id: id, try body(ClaimUpdate.self, request)))
        case (.post, "claims/:id/documents"):
            let id = ids[0]
            return try json(attachDocument(userId, claimId: id, try body(ClaimDocumentAttach.self, request)), status: 201)
        case (.get, "claims/:id/ocr"):
            let id = ids[0]
            return try json(pollOCR(id))
        case (.post, "claims/:id/submit"):
            let id = ids[0]
            return try json(submitClaim(userId, id: id))

        case (.get, "vault/documents"):
            let docs = try household(userId).vault
            return try json(query["category"].map { category in docs.filter { $0.category.rawValue == category } } ?? docs)
        case (.post, "vault/documents"):
            let create = try body(VaultDocumentCreate.self, request)
            guard let upload = uploads[create.uploadId] else { throw Failure(status: 422, code: "upload_missing", message: "Fichier introuvable, veuillez réessayer.") }
            let doc = VaultDocument(
                id: nextId("vlt"), category: create.category, title: create.title, fileName: "document.jpg",
                mimeType: "image/jpeg", size: upload.size, createdAt: .now, beneficiaryName: try account(userId).me.fullName)
            try mutateHousehold(userId) { $0.vault.insert(doc, at: 0) }
            return try json(doc, status: 201)
        case (.get, "vault/documents/:id/file"):
            let id = ids[0]
            guard let doc = try household(userId).vault.first(where: { $0.id == id }) else { throw notFound }
            return Reply(body: MockDocuments.pdf(title: doc.title, lines: [doc.category.label, DateText.day(doc.createdAt)]), contentType: "application/pdf")
        case (.delete, "vault/documents/:id"):
            let id = ids[0]
            try mutateHousehold(userId) { $0.vault.removeAll { $0.id == id } }
            return empty

        case (.get, "providers"): return try json(ProvidersResponse(providers: searchProviders(query)))
        case (.get, "providers/network.pdf"):
            let list = searchProviders(query).map { "\($0.name) — \($0.type.label) — \($0.address), \($0.city) — \($0.phone ?? "")" }
            return Reply(body: MockDocuments.pdf(title: "Réseau de soins conventionné", lines: list), contentType: "application/pdf")

        case (.get, "notifications"):
            let list = try household(userId).notifications
            return try json(NotificationsResponse(notifications: list, unreadCount: list.filter { !$0.read }.count))
        case (.post, "notifications/read-all"):
            try mutateHousehold(userId) { $0.notifications = $0.notifications.map { var n = $0; n.read = true; return n } }
            return empty
        case (.post, "notifications/:id/read"):
            let id = ids[0]
            try mutateHousehold(userId) { $0.notifications = $0.notifications.map { var n = $0; if n.id == id { n.read = true }; return n } }
            return empty
        case (.post, "devices"): return empty

        case (.get, "prescriptions"): return try json(PrescriptionsResponse(prescriptions: Self.samplePrescriptions))
        case (.get, "teleconsultations"): return try json(TeleconsultationsResponse(teleconsultations: Self.sampleTeleconsultations()))

        case (.post, "feedback"):
            let feedback = try body(FeedbackRequest.self, request)
            guard feedback.message.trimmingCharacters(in: .whitespacesAndNewlines).count >= 5 else {
                let message = "Décrivez votre message en quelques mots."
                throw Failure(status: 422, code: "invalid_feedback", message: message, fields: ["message": message])
            }
            return try json(FeedbackReceipt(id: nextId("fbk"), status: ServerStatus(code: "received", label: "Reçu"), createdAt: .now), status: 201)
        case (.get, "assistant"):
            return try json(AssistantInfo(
                available: true,
                suggestions: ["Comment déclarer un sinistre ?", "Comment utiliser ma carte chez un prestataire ?", "Quels sont mes taux de couverture ?"],
                disclaimer: "Réponses générées par une IA : elles peuvent contenir des erreurs et ne remplacent ni votre gestionnaire ni un avis médical."))
        case (.post, "assistant/messages"):
            let conversation = try body(AssistantRequest.self, request)
            guard let question = conversation.messages.last, question.role == .user else {
                throw Failure(status: 422, code: "invalid_message", message: "Écrivez votre question.")
            }
            return try json(AssistantReply(message: AssistantMessage(role: .assistant, content: Self.cannedAnswer(to: question.content))))

        case (.post, "uploads"):
            let create = try body(UploadCreateRequest.self, request)
            guard create.size <= 15_000_000 else { throw Failure(status: 413, code: "too_large", message: "Le fichier dépasse 15 Mo.") }
            let id = nextId("upl")
            uploads[id] = (create.size, Data())
            return try json(UploadSession(uploadId: id, chunkSize: 256 * 1024, offset: 0), status: 201)
        case (.get, "uploads/:id"):
            let id = ids[0]
            guard let upload = uploads[id] else { throw notFound }
            return try json(UploadSession(uploadId: id, chunkSize: 256 * 1024, offset: upload.data.count))
        case (.patch, "uploads/:id"):
            let id = ids[0]
            guard var upload = uploads[id] else { throw notFound }
            let offset = Int(request.value(forHTTPHeaderField: "Upload-Offset") ?? "") ?? -1
            guard offset == upload.data.count else {
                throw Failure(status: 409, code: "offset_mismatch", message: "Reprise du téléversement…")
            }
            upload.data.append(request.httpBody ?? Data())
            uploads[id] = upload
            return try json(UploadSession(uploadId: id, chunkSize: 256 * 1024, offset: upload.data.count))

        default:
            throw notFound
        }
    }

    private static let staticSegments: Set<String> = [
        "me", "dashboard", "card", "qr-token", "wallet-pass", "photo", "password", "notification-preferences",
        "deletion-request", "products", "health-questionnaire", "quotes", "policies", "conditions.pdf", "invoice.pdf",
        "subscription", "questionnaire", "application", "cancel",
        "termination-requests", "dependents", "requests", "payment-methods", "payments", "claim-types", "claims",
        "documents", "ocr", "submit", "vault", "file", "providers", "network.pdf", "notifications", "read-all",
        "read", "devices", "uploads", "feedback", "assistant", "messages", "prescriptions", "teleconsultations",
    ]

    /// Fictional prescriptions (no prices: the member never sees them).
    static let samplePrescriptions: [Prescription] = [
        Prescription(
            id: "ord_1", number: "ORD-7KQ2MX", prescribedOn: LocalDay(year: 2026, month: 11, day: 28), expiresOn: LocalDay(year: 2027, month: 2, day: 26),
            status: ServerStatus(code: "issued", label: "Émise"), prescriber: "Dr Mamadou Sarr", provider: "Clinique de la Madeleine",
            notes: nil,
            lines: [
                .init(id: "ol_1", label: "Amoxicilline 1 g comprimé", dosage: "1 comprimé matin et soir pendant 7 jours", prescribed: 2, dispensed: 0, remaining: 2),
                .init(id: "ol_2", label: "Paracétamol 500 mg comprimé", dosage: "1 à 2 comprimés si douleur, 3 fois par jour maximum", prescribed: 1, dispensed: 0, remaining: 1),
            ],
            dispensings: []),
        Prescription(
            id: "ord_2", number: "ORD-3HT9WA", prescribedOn: LocalDay(year: 2026, month: 10, day: 14), expiresOn: LocalDay(year: 2027, month: 1, day: 12),
            status: ServerStatus(code: "partially_dispensed", label: "Partiellement délivrée"), prescriber: "Dr Aïssatou Ba", provider: "Cabinet médical Mermoz",
            notes: nil,
            lines: [
                .init(id: "ol_3", label: "Metformine 850 mg comprimé", dosage: "1 comprimé à chaque repas", prescribed: 3, dispensed: 1, remaining: 2),
            ],
            dispensings: [.init(date: LocalDay(year: 2026, month: 10, day: 15), pharmacy: "Pharmacie Mermoz")]),
    ]

    /// One teleconsultation that can be joined now, one completed.
    static func sampleTeleconsultations(now: Date = .now) -> [Teleconsultation] {
        [
            Teleconsultation(
                id: "tlc_1", number: "TLC-8RN4QD", scheduledAt: now.addingTimeInterval(5 * 60), durationMinutes: 20,
                opensAt: now.addingTimeInterval(-25 * 60), closesAt: now.addingTimeInterval(65 * 60), phase: .open,
                status: ServerStatus(code: "scheduled", label: "Planifiée"), provider: "Clinique de la Madeleine", doctor: "Dr Mamadou Sarr",
                reason: "Suivi tension artérielle", message: nil, joinURL: URL(string: "https://assurplus.mcedge.sn/visio/demo")),
            Teleconsultation(
                id: "tlc_2", number: "TLC-2PC7LE", scheduledAt: now.addingTimeInterval(-9 * 86_400), durationMinutes: 30,
                opensAt: now.addingTimeInterval(-9 * 86_400 - 1_800), closesAt: now.addingTimeInterval(-9 * 86_400 + 3_600), phase: .closed,
                status: ServerStatus(code: "completed", label: "Terminée"), provider: "Cabinet médical Mermoz", doctor: "Dr Aïssatou Ba",
                reason: nil, message: "Téléconsultation terminée.", joinURL: nil),
        ]
    }

    /// Scripted answers standing in for the server-side model (MockAPI has no network).
    static func cannedAnswer(to question: String) -> String {
        let text = question.folding(options: [.diacriticInsensitive, .caseInsensitive], locale: nil)
        if text.contains("sinistre") || text.contains("claim") || text.contains("rembours") {
            return "Ouvrez l'onglet Sinistres puis « Nouveau sinistre » : choisissez le type de soin, photographiez la facture, vérifiez les montants et envoyez. Vous suivez ensuite le traitement dans le détail du sinistre."
        }
        if text.contains("carte") || text.contains("card") || text.contains("qr") {
            return "Présentez le QR code de l'onglet Carte chez un prestataire du réseau. Il se renouvelle automatiquement toutes les minutes."
        }
        if text.contains("taux") || text.contains("couverture") || text.contains("coverage") || text.contains("plafond") {
            return "Vos taux et plafonds sont détaillés dans Accueil > Mon contrat. Votre gestionnaire peut préciser un cas particulier."
        }
        return "Je peux vous aider à utiliser l'application et à comprendre votre couverture. Pour une question sur un dossier précis, contactez votre gestionnaire."
    }

    /// `["claims", "clm_1", "ocr"]` → (`"claims/:id/ocr"`, `["clm_1"]`).
    static func template(for parts: [String]) -> (String, [String]) {
        var ids: [String] = []
        let template = parts.map { part -> String in
            if staticSegments.contains(part) { return part }
            ids.append(part)
            return ":id"
        }
        return (template.joined(separator: "/"), ids)
    }

    private var notFound: Failure { Failure(status: 404, code: "not_found", message: "Élément introuvable.") }

    // MARK: Auth

    private func routeAuth(method: HTTPMethod, parts: [String], request: URLRequest) throws -> Reply {
        switch (method, parts.joined(separator: "/")) {
        case (.post, "otp/send"):
            let send = try body(OTPSendRequest.self, request)
            guard let phone = PhoneNumber.e164(send.phone) else {
                throw Failure(status: 422, code: "invalid_phone", message: "Numéro de téléphone invalide.", fields: ["phone": "Numéro sénégalais à 9 chiffres attendu."])
            }
            let exists = accounts.values.contains { $0.me.phone == phone }
            if send.purpose == .register, exists {
                throw Failure(status: 409, code: "phone_taken", message: "Un compte existe déjà avec ce numéro. Connectez-vous.")
            }
            if send.purpose != .register, !exists {
                throw Failure(status: 404, code: "unknown_phone", message: "Aucun compte n'est associé à ce numéro.")
            }
            let id = nextId("otp")
            otpRequests[id] = (phone, send.purpose)
            let digits = PhoneNumber.nationalDigits(phone) ?? ""
            return try json(OTPChallenge(otpRequestId: id, expiresIn: 300, resendAfter: 30, maskedPhone: "+221 \(digits.prefix(2)) *** ** \(digits.suffix(2))"))
        case (.post, "otp/verify"):
            let verify = try body(OTPVerifyRequest.self, request)
            guard let otp = otpRequests[verify.otpRequestId] else {
                throw Failure(status: 410, code: "otp_expired", message: "Ce code a expiré. Demandez-en un nouveau.")
            }
            guard verify.code == Self.otpCode else {
                throw Failure(status: 422, code: "otp_invalid", message: "Code incorrect.", fields: ["code": "Code incorrect."])
            }
            let token = "ver_" + UUID().uuidString
            verifications[token] = otp.phone
            return try json(OTPVerification(verificationToken: token))
        case (.post, "login"):
            let login = try body(LoginRequest.self, request)
            let raw = (login.phone ?? login.identifier ?? "").trimmingCharacters(in: .whitespaces)
            let phone = PhoneNumber.e164(raw) ?? raw
            let match: Account?
            if let token = login.verificationToken {
                match = verifications[token] == phone ? accounts.values.first { $0.me.phone == phone } : nil
            } else {
                // Phone (demo accounts) or e-mail (online applicants, login = e-mail in lower case).
                match = accounts.values.first { ($0.me.phone == phone || $0.me.email?.lowercased() == raw.lowercased()) && $0.password == login.password }
            }
            guard let match else {
                throw Failure(status: 401, code: "invalid_credentials", message: "Numéro ou mot de passe incorrect.")
            }
            return try json(issueTokens(for: match))
        case (.post, "register"):
            // Applicant account (no SMS verification; `verificationToken` accepted and ignored).
            let register = try body(RegisterRequest.self, request)
            let email = register.email.trimmingCharacters(in: .whitespaces).lowercased()
            var fields: [String: String] = [:]
            if register.firstName.trimmingCharacters(in: .whitespaces).isEmpty { fields["firstName"] = "Prénom obligatoire." }
            if register.lastName.trimmingCharacters(in: .whitespaces).isEmpty { fields["lastName"] = "Nom obligatoire." }
            let emailParts = email.split(separator: "@")
            if emailParts.count != 2 || !emailParts[1].contains(".") { fields["email"] = "Adresse e-mail invalide." }
            if PhoneNumber.e164(register.phone) == nil { fields["phone"] = "Numéro de téléphone invalide." }
            if register.password.count < 8 { fields["password"] = "8 caractères minimum." }
            if register.birthDate > LocalDay(date: .now) { fields["birthDate"] = "Date de naissance invalide." }
            guard fields.isEmpty else {
                throw Failure(status: 422, code: "invalid_request", message: "Vérifiez les informations saisies.", fields: fields)
            }
            guard !accounts.values.contains(where: { $0.me.email?.lowercased() == email }) else {
                throw Failure(status: 409, code: "email_taken", message: "Un compte existe déjà avec cet e-mail. Connectez-vous.", fields: ["email": "E-mail déjà utilisé."])
            }
            let phone = PhoneNumber.e164(register.phone) ?? register.phone
            guard !accounts.values.contains(where: { $0.me.phone == phone }) else {
                throw Failure(status: 409, code: "phone_taken", message: "Un compte existe déjà avec ce numéro. Connectez-vous.", fields: ["phone": "Numéro déjà utilisé."])
            }
            let userId = nextId("usr")
            let householdId = nextId("hh")
            households[householdId] = Household(
                policy: nil, limits: nil, card: MemberCard(beneficiaries: []),
                dependents: DependentsResponse(dependents: [], requests: [], canRequestChanges: false, info: nil),
                claims: [], payments: [], vault: [],
                notifications: [AppNotification(id: nextId("ntf"), category: "welcome", title: "Bienvenue sur Assur Plus", body: "Votre compte est créé. Complétez votre demande d'adhésion pour obtenir votre carte.", createdAt: .now, read: false, target: DeepLinkTarget(kind: .subscription, id: nil))],
                preferences: catalog.notificationPreferences)
            let me = Me(
                id: userId, firstName: register.firstName.trimmingCharacters(in: .whitespaces),
                lastName: register.lastName.trimmingCharacters(in: .whitespaces), phone: phone, email: email,
                birthDate: register.birthDate, gender: register.gender, address: register.address, city: register.city,
                photoURL: nil, role: .principal, permissions: Self.applicantPermissions.map(\.rawValue), memberNumber: nil,
                hasActivePolicy: false, preferredLanguage: "fr")
            let account = Account(me: me, password: register.password, householdId: householdId, beneficiaryId: nextId("adh"))
            accounts[userId] = account
            return try json(issueTokens(for: account), status: 201)
        case (.post, "refresh"):
            let refresh = try body([String: String].self, request)
            guard let token = refresh["refreshToken"], let userId = refreshTokens.removeValue(forKey: token), let account = accounts[userId] else {
                throw Failure(status: 401, code: "invalid_refresh", message: "Session expirée.")
            }
            return try json(issueTokens(for: account).tokens)
        case (.post, "logout"):
            return empty
        case (.post, "password/reset"):
            let reset = try body(PasswordResetRequest.self, request)
            guard let phone = verifications.removeValue(forKey: reset.verificationToken),
                  let userId = accounts.first(where: { $0.value.me.phone == phone })?.key else {
                throw Failure(status: 422, code: "verification_required", message: "Vérification expirée, recommencez.")
            }
            accounts[userId]?.password = reset.newPassword
            return empty
        default:
            throw notFound
        }
    }

    private func issueTokens(for account: Account) -> AuthResponse {
        let access = "acc_" + UUID().uuidString
        let refresh = "ref_" + UUID().uuidString
        accessTokens[access] = account.me.id
        refreshTokens[refresh] = account.me.id
        return AuthResponse(tokens: AuthTokens(accessToken: access, refreshToken: refresh, expiresIn: 900), user: account.me)
    }

    private func authenticate(_ request: URLRequest) throws -> String {
        let header = request.value(forHTTPHeaderField: "Authorization") ?? ""
        guard header.hasPrefix("Bearer "), let userId = accessTokens[String(header.dropFirst(7))] else {
            throw Failure(status: 401, code: "unauthorized", message: "Authentification requise.")
        }
        return userId
    }

    // MARK: State helpers

    private func account(_ userId: String) throws -> Account {
        guard let account = accounts[userId] else { throw notFound }
        return account
    }

    private func household(_ userId: String) throws -> Household {
        guard let household = households[try account(userId).householdId] else { throw notFound }
        return household
    }

    private func mutateAccount(_ userId: String, _ change: (inout Account) -> Void) throws {
        guard var account = accounts[userId] else { throw notFound }
        change(&account)
        accounts[userId] = account
    }

    private func mutateHousehold(_ userId: String, _ change: (inout Household) -> Void) throws {
        let id = try account(userId).householdId
        guard var household = households[id] else { throw notFound }
        change(&household)
        households[id] = household
    }

    private func isPrincipal(_ userId: String) -> Bool { accounts[userId]?.me.role == .principal }

    // MARK: Dashboard & card

    private func dashboard(_ userId: String) throws -> Dashboard {
        let account = try account(userId)
        let household = try household(userId)
        let claims = try visibleClaims(userId)
        var alerts: [Message] = []
        if household.policy == nil, applications[userId] == nil || applications[userId]?.status == "cancelled" {
            alerts.append(Message(level: .info, text: "Vous n'avez pas encore de contrat actif."))
        }
        if claims.contains(where: { $0.status == .documentsRequested }) {
            alerts.append(Message(level: .warning, text: "Un document complémentaire est demandé pour l'un de vos sinistres."))
        }
        let dependents = isPrincipal(userId) ? household.dependents.dependents.map {
            DependentSummary(id: $0.id, fullName: $0.fullName, relationLabel: $0.relationLabel, status: $0.status)
        } : []
        let limits = isPrincipal(userId) ? household.limits : household.dependents.dependents.first { $0.id == account.beneficiaryId }?.limits ?? household.limits
        return Dashboard(
            fullName: account.me.fullName, memberNumber: account.me.memberNumber, policy: household.policy?.summary,
            limits: limits, dependents: dependents, recentClaims: Array(claims.prefix(3)).map(summary),
            unreadNotifications: household.notifications.filter { !$0.read }.count, alerts: alerts)
    }

    private func card(_ userId: String) throws -> MemberCard {
        let account = try account(userId)
        let card = try household(userId).card
        guard !isPrincipal(userId) else { return card }
        return MemberCard(beneficiaries: card.beneficiaries.filter { $0.id == account.beneficiaryId })
    }

    // MARK: Online subscription (fake underwriting — the real rules live on the server)

    private static let editable: Set<String> = ["draft", "info_requested"]
    private static let statusLabels = [
        "draft": "Brouillon", "submitted": "En cours d'étude", "info_requested": "Informations demandées",
        "approved": "Acceptée — en attente de paiement", "active": "Contrat actif", "rejected": "Refusée", "cancelled": "Annulée",
    ]

    private var notEditable: Failure {
        Failure(status: 409, code: "not_editable", message: "Cette demande ne peut plus être modifiée.")
    }

    private func render(_ record: ApplicationRecord) -> Application {
        let formula = underwriting.formula(record.productId)
        let estimate = record.finalEstimate ?? formula.map { underwriting.estimate(members: record.members, formula: $0) }
        let missing = underwriting.missing(productId: record.productId, members: record.members, general: record.general, documents: record.documents)
        let canEdit = Self.editable.contains(record.status)
        return Application(
            id: record.id, number: record.number,
            status: ServerStatus(code: record.status, label: Self.statusLabels[record.status] ?? record.status),
            productId: record.productId, productName: formula?.name, coverageRate: record.coverageRate,
            territoriality: record.territoriality, members: record.members, general: record.general, documents: record.documents,
            requiredDocuments: underwriting.requiredDocuments(members: record.members, documents: record.documents),
            missing: canEdit ? missing : [], estimate: estimate, canEdit: canEdit, canSubmit: canEdit && missing.isEmpty,
            message: record.message ?? defaultMessage(record), submittedAt: record.submittedAt, decidedAt: record.decidedAt,
            policy: record.policy, payment: paymentState(record))
    }

    /// `Application.payment`, as the server's paymentState().
    private func paymentState(_ record: ApplicationRecord) -> ApplicationPayment {
        var canPay = false, policyId: String?, due = 0, topUp = 0
        if record.isUnderReview, let id = record.provisionalPolicyId {
            policyId = id
            if underwriting.payBeforeReview, record.paid == 0 {
                canPay = true
                due = record.provisionalAmount
            }
        } else if record.status == "approved", let policy = record.policy {
            policyId = policy.id
            due = policy.amountDue
            canPay = due > 0
            if record.paid > 0 { topUp = due }
        }
        let held = record.paid > 0 && (record.isUnderReview || record.status == "approved")
            ? ApplicationPayment.Held(amount: record.paid, paidAt: record.firstPaidAt) : nil
        let refund = record.refundAmount > 0 ? ApplicationPayment.Refund(
            amount: record.refundAmount,
            status: record.refundedAt != nil ? ServerStatus(code: "refunded", label: "Remboursé") : ServerStatus(code: "due", label: "Remboursement à venir"),
            refundedAt: record.refundedAt) : nil
        return ApplicationPayment(canPayNow: canPay, policyId: policyId, amountDue: canPay ? due : 0, held: held, topUpDue: topUp, refund: refund)
    }

    /// Default status text when staff wrote none (server publicMessage()).
    private func defaultMessage(_ record: ApplicationRecord) -> Message? {
        if record.isUnderReview, record.paid > 0 {
            return Message(level: .info, text: "Paiement de \(Money.format(record.paid)) reçu et mis en attente : votre contrat sera activé dès la décision de l'assureur.")
        }
        if record.status == "approved", record.paid > 0, let policy = record.policy {
            return Message(level: .success, text: "Votre demande est acceptée. Réglez le complément de \(Money.format(policy.amountDue)) pour activer votre contrat.")
        }
        return nil
    }

    /// Latest non-cancelled application; takes the mock staff decision after a submission.
    private func readApplication(_ userId: String) throws -> Application? {
        // A cancelled application stays visible while the refund of a payment made before the decision is owed.
        guard var record = applications[userId], record.status != "cancelled" || record.refundAmount > 0 else { return nil }
        if record.status == "submitted", record.awaitingDecision {
            record.awaitingDecision = false
            try approveIfNoReview(userId, &record)
            applications[userId] = record
        }
        return render(record)
    }

    /// Mock insurer decision, as the server's `autoApprove`: accepted when no medical review is needed
    /// (decision `standard` or `surcharge`), with the final estimate and a contract waiting for payment.
    @discardableResult
    private func approveIfNoReview(_ userId: String, _ record: inout ApplicationRecord) throws -> Bool {
        guard let formula = underwriting.formula(record.productId) else { return false }
        let estimate = underwriting.estimate(members: record.members, formula: formula, final: true)
        guard estimate.decision != .review, estimate.decision != .ineligible else { return false }
        try approve(userId, &record, estimate: estimate, total: estimate.totalPremium)
        return true
    }

    /// Approval at `total`: the provisional contract (if any) becomes the contract. A payment held before the decision
    /// counts: equal → active at once, lower → balance due (`topUpDue`), higher → active and refund owed.
    private func approve(_ userId: String, _ record: inout ApplicationRecord, estimate: Estimate, total: Int) throws {
        record.status = "approved"
        record.decidedAt = .now
        record.finalEstimate = estimate
        record.policyTotal = total
        let due = max(0, total - record.paid)
        record.message = record.paid > 0 ? nil
            : Message(level: .success, text: "Votre demande est acceptée. Réglez votre première prime pour activer votre contrat.")
        let email = try account(userId).me.email ?? ""
        record.policy = ApplicationPolicy(
            id: record.provisionalPolicyId ?? nextId("pol"), number: record.provisionalNumber ?? "ASP-2026-\(String(format: "%06d", counter))", amountDue: due,
            status: ServerStatus(code: "pending_payment", label: "En attente de paiement"),
            paymentLinkSentTo: email.isEmpty ? nil : String(email.prefix(1)) + "***@" + (email.split(separator: "@").last.map(String.init) ?? ""))
        let number = record.number
        try mutateHousehold(userId) {
            $0.notifications.insert(AppNotification(id: nextId("ntf"), category: "subscription", title: "Demande acceptée", body: "Votre demande \(number) est acceptée. Payez votre prime pour activer le contrat.", createdAt: .now, read: false, target: DeepLinkTarget(kind: .subscription, id: nil)), at: 0)
        }
        if record.paid > 0, due == 0, let policyId = record.policy?.id {
            if record.paid > total { record.refundAmount = record.paid - total }
            applications[userId] = record
            activateApplication(userId, policyId: policyId)
            record = applications[userId] ?? record
        }
    }

    // MARK: Mock staff (tests): the insurer's decision on a file under review

    private func userId(ofApplication number: String) throws -> String {
        guard let userId = applications.first(where: { $0.value.number == number })?.key else { throw notFound }
        return userId
    }

    /// Approves a file under review, at `total` (default: the final estimate).
    func staffApprove(applicationNumber: String, total: Int? = nil) throws {
        let userId = try userId(ofApplication: applicationNumber)
        guard var record = applications[userId], record.status == "submitted", let formula = underwriting.formula(record.productId) else { throw notEditable }
        let estimate = underwriting.estimate(members: record.members, formula: formula, final: true)
        record.awaitingDecision = false
        try approve(userId, &record, estimate: estimate, total: total ?? estimate.totalPremium)
        applications[userId] = record
    }

    /// Refuses a file under review; a payment held before the decision is owed back in full.
    func staffReject(applicationNumber: String, reason: String) throws {
        let userId = try userId(ofApplication: applicationNumber)
        guard var record = applications[userId], record.isUnderReview else { throw notEditable }
        record.status = "rejected"
        record.decidedAt = .now
        record.awaitingDecision = false
        record.message = Message(level: .error, text: reason)
        if record.paid > 0 { record.refundAmount = record.paid }
        applications[userId] = record
    }

    /// Staff recorded the refund (made outside the platform).
    func staffMarkRefunded(applicationNumber: String) throws {
        let userId = try userId(ofApplication: applicationNumber)
        guard var record = applications[userId], record.refundAmount > 0 else { throw notFound }
        record.refundedAt = .now
        applications[userId] = record
    }

    private func saveApplication(_ userId: String, _ update: ApplicationUpdate) throws -> Application {
        var record: ApplicationRecord
        if let existing = applications[userId], existing.status != "cancelled" {
            guard Self.editable.contains(existing.status) else { throw notEditable }
            record = existing
        } else {
            record = ApplicationRecord(id: nextId("app"), number: "DEM-2026-\(String(format: "%05d", counter))", status: "draft")
        }
        guard let formula = underwriting.formula(update.productId) else {
            throw Failure(status: 422, code: "invalid_request", message: "Formule inconnue.", fields: ["productId": "Choisissez une formule."])
        }
        let principals = update.members.filter { $0.relation == .principal }.count
        let spouses = update.members.filter { $0.relation == .spouse }.count
        let dependants = update.members.count - principals
        // Partial members are accepted while drafting (listed in `missing` until completed), as on the server.
        let maxSpouses = underwriting.questionnaire.rules?.maxSpouses ?? SubscriptionViewModel.defaultMaxSpouses
        if principals != 1 || spouses > maxSpouses || dependants > formula.maxDependents {
            throw Failure(status: 422, code: "invalid_request", message: "Bénéficiaires invalides.",
                          fields: ["members": "Un assuré principal, \(maxSpouses) conjoint(e)s au plus et \(formula.maxDependents) ayants droit au maximum."])
        }
        let me = try account(userId).me
        record.productId = formula.id
        record.coverageRate = update.coverageRate ?? formula.coverageRate
        record.territoriality = update.territoriality ?? formula.territorialities.first?.code
        record.members = update.members.map { member in
            var member = member
            member.firstName = member.firstName.trimmingCharacters(in: .whitespaces)
            member.lastName = member.lastName.trimmingCharacters(in: .whitespaces)
            if member.relation == .principal {
                // The principal is the applicant: missing identity fields come from the account.
                if member.firstName.isEmpty { member.firstName = me.firstName }
                if member.lastName.isEmpty { member.lastName = me.lastName }
                member.birthDate = member.birthDate ?? me.birthDate
                member.gender = member.gender ?? me.gender
            }
            return member
        }
        record.general = update.general
        let refs = Set(update.members.map(\.ref))
        record.documents.removeAll { !refs.contains($0.memberRef) }
        applications[userId] = record
        return render(record)
    }

    private func addApplicationDocument(_ userId: String, _ create: ApplicationDocumentCreate) throws -> ApplicationDocument {
        guard var record = applications[userId], record.status != "cancelled" else { throw notFound }
        guard Self.editable.contains(record.status) else { throw notEditable }
        guard uploads[create.uploadId] != nil else { throw Failure(status: 422, code: "upload_missing", message: "Fichier introuvable, veuillez réessayer.") }
        guard record.members.contains(where: { $0.ref == create.memberRef }),
              let rule = underwriting.questionnaire.documents.first(where: { $0.kind == create.kind }) else {
            throw Failure(status: 422, code: "invalid_request", message: "Document inattendu.", fields: ["kind": "Type de document inconnu."])
        }
        if ["photo", "identity", "birth_certificate"].contains(create.kind) {
            record.documents.removeAll { $0.memberRef == create.memberRef && $0.kind == create.kind }
        }
        let document = ApplicationDocument(id: nextId("doc"), memberRef: create.memberRef, kind: create.kind, label: rule.label, fileName: "\(create.kind).jpg", createdAt: .now)
        record.documents.append(document)
        applications[userId] = record
        return document
    }

    private func submitApplication(_ userId: String, _ submit: ApplicationSubmit) throws -> Application {
        guard var record = applications[userId], record.status != "cancelled" else { throw notFound }
        guard Self.editable.contains(record.status) else { throw notEditable }
        guard submit.acceptedDeclaration, submit.declarationVersion == underwriting.questionnaire.declaration.version else {
            throw Failure(status: 422, code: "invalid_request", message: "Acceptez la déclaration pour envoyer votre demande.", fields: ["acceptedDeclaration": "Obligatoire."])
        }
        let missing = underwriting.missing(productId: record.productId, members: record.members, general: record.general, documents: record.documents)
        guard missing.isEmpty else {
            throw Failure(status: 422, code: "incomplete", message: "Votre demande est incomplète.", fields: ["missing": missing.joined(separator: "\n")])
        }
        record.status = "submitted"
        record.submittedAt = .now
        record.message = nil
        // As on the server (`autoApprove`): no medical review needed → accepted at once, straight to payment.
        // Otherwise the file waits for the insurer; without `autoApprove` the mock insurer decides on the next read.
        if underwriting.autoApprove, try approveIfNoReview(userId, &record) {
            applications[userId] = record
            return render(record)
        }
        record.awaitingDecision = !underwriting.autoApprove
        // `payBeforeReview`: a provisional contract at the estimated total, so the applicant can pay at once.
        if underwriting.payBeforeReview, record.paid == 0, let formula = underwriting.formula(record.productId) {
            let estimate = underwriting.estimate(members: record.members, formula: formula)
            if estimate.decision != .ineligible, estimate.totalPremium > 0 {
                if record.provisionalPolicyId == nil {
                    record.provisionalPolicyId = nextId("pol")
                    record.provisionalNumber = "ASP-2026-\(String(format: "%06d", counter))"
                }
                record.provisionalAmount = estimate.totalPremium
            }
        }
        applications[userId] = record
        try mutateHousehold(userId) {
            $0.notifications.insert(AppNotification(id: nextId("ntf"), category: "subscription", title: "Demande reçue", body: "Votre demande \(record.number) a bien été reçue. L'assureur l'étudie.", createdAt: .now, read: false, target: DeepLinkTarget(kind: .subscription, id: nil)), at: 0)
        }
        return render(record)
    }

    private func cancelApplication(_ userId: String) throws -> Application {
        guard var record = applications[userId], record.status != "cancelled" else { throw notFound }
        guard ["draft", "submitted", "info_requested"].contains(record.status) else {
            throw Failure(status: 409, code: "not_cancellable", message: "Cette demande ne peut plus être annulée.")
        }
        record.status = "cancelled"
        record.awaitingDecision = false
        if record.paid > 0 { record.refundAmount = record.paid } // held payment owed back
        applications[userId] = record
        return render(record)
    }

    /// Payment confirmed: members with member numbers, active contract, card per beneficiary, invoice, notification.
    private func activateApplication(_ userId: String, policyId: String) {
        guard var record = applications[userId], record.status == "approved", var policy = record.policy, policy.id == policyId,
              let formula = underwriting.formula(record.productId), var account = accounts[userId] else { return }
        let calendar = Calendar.current
        let start = LocalDay(date: .now)
        let endDate = calendar.date(byAdding: DateComponents(year: 1, day: -1), to: start.date) ?? .now
        let end = LocalDay(date: endDate)
        let active = ServerStatus(code: "active", label: "Actif")
        // The contract's premium (the balance may be lower after a payment held before the decision).
        policy = ApplicationPolicy(id: policy.id, number: policy.number, amountDue: record.policyTotal ?? policy.amountDue, status: policy.status, paymentLinkSentTo: policy.paymentLinkSentTo)
        let prefix = underwriting.memberNumberPrefix
        func memberNumber() -> String {
            counter += 1
            return "\(prefix)-\(String(format: "%06d", counter))"
        }

        account.me.memberNumber = memberNumber()
        account.me.hasActivePolicy = true
        // Same list as the server's SUB_MEMBER_PERMISSIONS (DESIGN §5.7).
        account.me.permissions = [Permission.policyView, .cardView, .claimsView, .claimsCreate, .familyView,
                                  .vaultView, .vaultManage, .paymentsView, .profileEdit].map(\.rawValue)
        accounts[userId] = account

        let territoriality = formula.territorialities.first { $0.code == record.territoriality }?.label
        let summary = PolicySummary(
            id: policy.id, number: policy.number, productName: "Santé", formulaName: formula.name, startDate: start, endDate: end,
            status: active, coverageRate: record.coverageRate ?? formula.coverageRate, territoriality: territoriality)
        var members: [PolicyMember] = []
        var beneficiaries: [CardBeneficiary] = []
        var dependents: [Dependent] = []
        for member in record.members {
            let isPrincipal = member.relation == .principal
            let id = isPrincipal ? account.beneficiaryId : nextId("adh")
            let number = isPrincipal ? (account.me.memberNumber ?? memberNumber()) : memberNumber()
            let relationLabel = isPrincipal ? "Assuré(e) principal(e)" : member.relation.label
            members.append(PolicyMember(id: id, fullName: member.fullName, relationLabel: relationLabel, birthDate: member.birthDate))
            beneficiaries.append(CardBeneficiary(
                id: id, fullName: member.fullName, relationLabel: relationLabel, memberNumber: number, policyNumber: policy.number,
                insurerName: "Assur Plus", formulaName: formula.name, coverageRate: summary.coverageRate, validUntil: end,
                photoURL: nil, status: active, birthDate: member.birthDate))
            if !isPrincipal {
                dependents.append(Dependent(
                    id: id, firstName: member.firstName, lastName: member.lastName,
                    relation: member.relation == .spouse ? .spouse : member.relation == .child ? .child : .other,
                    relationLabel: relationLabel, birthDate: member.birthDate ?? start, status: active,
                    guarantees: formula.guarantees.map(\.label), limits: nil, pendingRequest: nil))
            }
        }
        let estimate = record.finalEstimate
        let exclusions = (estimate?.members ?? []).flatMap { member in member.exclusions.map { "\($0) (\(member.fullName))" } }
        let waiting = (underwriting.questionnaire.rules?.waitingPeriods ?? []).map { period in
            let until = calendar.date(byAdding: .month, value: period.months, to: start.date) ?? start.date
            return "\(period.label) : \(period.months) mois (jusqu'au \(DateText.day(until)))"
        }
        let detail = PolicyDetail(
            summary: summary, insurerName: "Assur Plus", premiumLabel: Money.format(policy.amountDue) + " / an",
            members: members, guarantees: formula.guarantees, exclusions: exclusions, waitingPeriods: waiting, deductibleLabel: nil,
            renewal: RenewalInfo(renewalDate: LocalDay(date: calendar.date(byAdding: .day, value: 1, to: endDate) ?? endDate), tacitRenewal: true, terminationDeadline: nil, canRequestTermination: false, info: "Contrat à tacite reconduction."),
            conditionsVersion: underwriting.questionnaire.declaration.version, pendingTermination: nil)
        invoices[policy.id] = "FAC-2026-\(String(format: "%05d", counter))"
        let limit = formula.annualLimit ?? 0
        let principalNumber = account.me.memberNumber ?? ""
        try? mutateHousehold(userId) {
            $0.policy = detail
            $0.limits = Limits(annualLimit: limit, consumed: 0, reimbursed: 0, remaining: limit)
            $0.card = MemberCard(beneficiaries: beneficiaries)
            $0.dependents = DependentsResponse(dependents: dependents, requests: [], canRequestChanges: true, info: nil)
            $0.notifications.insert(AppNotification(id: "ntf_act_\(policy.id)", category: "contract", title: "Contrat activé", body: "Votre contrat \(policy.number) est actif (adhérent \(principalNumber)). La carte tiers-payant de chaque bénéficiaire est disponible.", createdAt: .now, read: false, target: DeepLinkTarget(kind: .card, id: nil)), at: 0)
        }
        record.status = "active"
        record.policy = ApplicationPolicy(id: policy.id, number: policy.number, amountDue: 0, status: active, paymentLinkSentTo: policy.paymentLinkSentTo)
        applications[userId] = record
    }

    // MARK: Payments

    private func createPayment(_ userId: String, _ create: PaymentCreateRequest) throws -> Payment {
        let amount: Int
        let policyNumber: String?
        var held = false
        let alreadyPaid = Failure(status: 409, code: "already_paid", message: "Ce contrat est déjà payé.")
        if let record = applications[userId], record.isUnderReview, let id = record.provisionalPolicyId, id == create.policyId {
            // Before the decision: one payment, held until the decision.
            guard underwriting.payBeforeReview, record.paid == 0 else { throw alreadyPaid }
            amount = record.provisionalAmount
            policyNumber = record.provisionalNumber
            held = true
        } else if let record = applications[userId], record.status == "approved", let policy = record.policy, policy.id == create.policyId {
            guard policy.amountDue > 0 else { throw alreadyPaid }
            amount = policy.amountDue
            policyNumber = policy.number
        } else if let policy = try household(userId).policy, policy.summary.id == create.policyId {
            amount = 245_000
            policyNumber = policy.summary.number
        } else {
            throw notFound
        }
        // As the server: the contract, then the amount due (409 already_paid), then the method and the phone.
        guard let method = catalog.paymentMethods.first(where: { $0.code == create.method }) else {
            throw Failure(status: 422, code: "invalid_method", message: "Moyen de paiement indisponible.")
        }
        if method.requiresPhone, create.phone.flatMap(PhoneNumber.e164) == nil {
            throw Failure(status: 422, code: "invalid_phone", message: "Numéro de téléphone invalide.", fields: ["phone": "Numéro invalide."])
        }
        let id = nextId("pay")
        let payment = Payment(
            id: id, reference: "TX-2026-\(String(format: "%07d", counter))", amount: amount, methodLabel: method.label,
            status: ServerStatus(code: "pending", label: "En attente de validation"), createdAt: .now, policyNumber: policyNumber,
            purposeLabel: held ? "Souscription — paiement mis en attente" : create.purpose == "subscription" ? "Souscription — première cotisation" : "Cotisation",
            checkoutURL: URL(string: "https://checkout.mock.assurplus.local/\(id)"),
            appURL: method.kind == .wave ? URL(string: "wave://mock/\(id)") : nil)
        paymentPolls[id] = 0
        try mutateHousehold(userId) { $0.payments.insert(payment, at: 0) }
        pendingPaymentPolicy[id] = create.policyId
        return payment
    }

    private var pendingPaymentPolicy: [String: String] = [:]

    /// A subscription payment succeeded: held before the decision, otherwise counted until the premium is paid.
    private func applicationPaid(_ userId: String, policyId: String, amount: Int) throws {
        guard var record = applications[userId] else { return }
        if record.isUnderReview, record.provisionalPolicyId == policyId {
            record.paid += amount
            record.firstPaidAt = record.firstPaidAt ?? .now
            applications[userId] = record
            try mutateHousehold(userId) {
                $0.notifications.insert(AppNotification(id: nextId("ntf"), category: "subscription", title: "Paiement reçu", body: "Paiement de \(Money.format(amount)) reçu et mis en attente : votre contrat sera activé dès la décision de l'assureur.", createdAt: .now, read: false, target: DeepLinkTarget(kind: .subscription, id: nil)), at: 0)
            }
        } else if record.status == "approved", let policy = record.policy, policy.id == policyId {
            record.paid += amount
            let total = record.policyTotal ?? policy.amountDue
            record.policy = ApplicationPolicy(id: policy.id, number: policy.number, amountDue: max(0, total - record.paid), status: policy.status, paymentLinkSentTo: policy.paymentLinkSentTo)
            applications[userId] = record
            if record.paid >= total { activateApplication(userId, policyId: policyId) }
        } else {
            activateApplication(userId, policyId: policyId)
        }
    }

    /// Pending → processing → succeeded after a few polls (simulates the provider webhook).
    private func pollPayment(_ userId: String, id: String) throws -> Payment {
        guard var payment = try household(userId).payments.first(where: { $0.id == id }) else { throw notFound }
        guard !payment.isFinal else { return payment }
        let polls = (paymentPolls[id] ?? 0) + 1
        paymentPolls[id] = polls
        let status = polls >= 3 ? ServerStatus(code: "succeeded", label: "Réussi") : ServerStatus(code: "processing", label: "En cours de confirmation")
        payment = Payment(
            id: payment.id, reference: payment.reference, amount: payment.amount, methodLabel: payment.methodLabel, status: status,
            createdAt: payment.createdAt, policyNumber: payment.policyNumber, purposeLabel: payment.purposeLabel,
            checkoutURL: payment.checkoutURL, appURL: payment.appURL)
        let updated = payment
        try mutateHousehold(userId) { $0.payments = $0.payments.map { $0.id == id ? updated : $0 } }
        if payment.isSuccessful, let policyId = pendingPaymentPolicy.removeValue(forKey: id) {
            try applicationPaid(userId, policyId: policyId, amount: payment.amount)
        }
        return payment
    }

    // MARK: Claims

    private func visibleClaims(_ userId: String) throws -> [Claim] {
        let claims = try household(userId).claims
        guard !isPrincipal(userId) else { return claims }
        let beneficiaryId = try account(userId).beneficiaryId
        return claims.filter { $0.beneficiaryId == beneficiaryId }
    }

    private func summary(_ claim: Claim) -> ClaimSummary {
        ClaimSummary(
            id: claim.id, number: claim.number, status: claim.status, typeLabel: claim.typeLabel,
            beneficiaryName: claim.beneficiaryName, providerName: claim.fields.first { $0.key == "provider" }?.value,
            amount: claim.fields.first { $0.key == "total" }.flatMap { Int($0.value) }, createdAt: claim.createdAt,
            updatedAt: claim.timeline.last?.date ?? claim.createdAt)
    }

    private func findClaim(_ userId: String, _ id: String) throws -> Claim {
        guard let claim = try visibleClaims(userId).first(where: { $0.id == id }) else { throw notFound }
        return claim
    }

    private func saveClaim(_ userId: String, _ claim: Claim) throws {
        try mutateHousehold(userId) { household in
            if let index = household.claims.firstIndex(where: { $0.id == claim.id }) {
                household.claims[index] = claim
            } else {
                household.claims.insert(claim, at: 0)
            }
        }
    }

    private func createClaim(_ userId: String, _ create: ClaimCreateRequest) throws -> Claim {
        guard let type = catalog.claimTypes.first(where: { $0.code == create.typeCode }) else { throw notFound }
        let beneficiary = try card(userId).beneficiaries.first { $0.id == create.beneficiaryId }
        guard let beneficiary else {
            throw Failure(status: 403, code: "forbidden", message: "Vous ne pouvez pas déclarer de sinistre pour ce bénéficiaire.")
        }
        let claim = Claim(
            id: nextId("clm"), number: nil, status: .draft, typeCode: type.code, typeLabel: type.label,
            beneficiaryId: beneficiary.id, beneficiaryName: beneficiary.fullName, createdAt: .now, submittedAt: nil,
            fields: [], lines: [], documents: [], timeline: [ClaimEvent(status: .draft, date: .now, message: nil)],
            documentRequests: [], settlement: nil, rejectionReason: nil)
        try saveClaim(userId, claim)
        return claim
    }

    private func attachDocument(_ userId: String, claimId: String, _ attach: ClaimDocumentAttach) throws -> ClaimDocument {
        let claim = try findClaim(userId, claimId)
        guard uploads[attach.uploadId] != nil else { throw Failure(status: 422, code: "upload_missing", message: "Fichier introuvable, veuillez réessayer.") }
        let document = ClaimDocument(id: nextId("doc"), kind: attach.kind, fileName: "justificatif.jpg", createdAt: .now)
        var requests = claim.documentRequests
        var status = claim.status
        var timeline = claim.timeline
        if let requestId = attach.requestId, let index = requests.firstIndex(where: { $0.id == requestId }) {
            requests[index] = DocumentRequest(id: requestId, label: requests[index].label, fulfilled: true)
            if requests.allSatisfy(\.fulfilled), status == .documentsRequested {
                status = .inReview
                timeline.append(ClaimEvent(status: .inReview, date: .now, message: "Pièces reçues, analyse reprise."))
            }
        }
        if attach.kind == "receipt" { ocrPolls[claimId] = 0 }
        try saveClaim(userId, Claim(
            id: claim.id, number: claim.number, status: status, typeCode: claim.typeCode, typeLabel: claim.typeLabel,
            beneficiaryId: claim.beneficiaryId, beneficiaryName: claim.beneficiaryName, createdAt: claim.createdAt,
            submittedAt: claim.submittedAt, fields: claim.fields, lines: claim.lines, documents: claim.documents + [document],
            timeline: timeline, documentRequests: requests, settlement: claim.settlement, rejectionReason: claim.rejectionReason))
        return document
    }

    private func pollOCR(_ claimId: String) -> OCRResult {
        let polls = (ocrPolls[claimId] ?? 0) + 1
        ocrPolls[claimId] = polls
        guard polls >= 3 else {
            return OCRResult(state: .processing, progress: Double(polls) / 3, fields: [], lines: [], reviewThreshold: catalog.ocr.reviewThreshold, message: "Lecture du justificatif…")
        }
        return catalog.ocr
    }

    private func updateClaim(_ userId: String, id: String, _ update: ClaimUpdate) throws -> Claim {
        let claim = try findClaim(userId, id)
        guard claim.status == .draft else { throw Failure(status: 409, code: "not_editable", message: "Ce sinistre ne peut plus être modifié.") }
        let template = catalog.ocr.fields
        let fields = update.fields.map { key, value in
            OCRField(key: key, label: template.first { $0.key == key }?.label ?? key, value: value, confidence: template.first { $0.key == key }?.confidence)
        }.sorted { a, b in (template.firstIndex { $0.key == a.key } ?? 99) < (template.firstIndex { $0.key == b.key } ?? 99) }
        let updated = Claim(
            id: claim.id, number: nil, status: .draft, typeCode: claim.typeCode, typeLabel: claim.typeLabel,
            beneficiaryId: claim.beneficiaryId, beneficiaryName: claim.beneficiaryName, createdAt: claim.createdAt,
            submittedAt: nil, fields: fields, lines: update.lines, documents: claim.documents, timeline: claim.timeline,
            documentRequests: [], settlement: nil, rejectionReason: nil)
        try saveClaim(userId, updated)
        return updated
    }

    private func submitClaim(_ userId: String, id: String) throws -> Claim {
        let claim = try findClaim(userId, id)
        guard claim.status == .draft else { return claim }
        guard !claim.documents.isEmpty else {
            throw Failure(status: 422, code: "document_required", message: "Ajoutez au moins un justificatif avant de soumettre.")
        }
        let submitted = Claim(
            id: claim.id, number: "SIN-2026-\(String(format: "%06d", counter))", status: .submitted, typeCode: claim.typeCode,
            typeLabel: claim.typeLabel, beneficiaryId: claim.beneficiaryId, beneficiaryName: claim.beneficiaryName,
            createdAt: claim.createdAt, submittedAt: .now, fields: claim.fields, lines: claim.lines, documents: claim.documents,
            timeline: claim.timeline + [ClaimEvent(status: .submitted, date: .now, message: "Déclaration reçue. Vous serez notifié à chaque étape.")],
            documentRequests: [], settlement: nil, rejectionReason: nil)
        counter += 1
        claimPolls[id] = 0
        try saveClaim(userId, submitted)
        try mutateHousehold(userId) {
            $0.notifications.insert(AppNotification(id: nextId("ntf"), category: "claim", title: "Sinistre reçu", body: "Votre déclaration \(submitted.number ?? "") a bien été reçue.", createdAt: .now, read: false, target: DeepLinkTarget(kind: .claim, id: id)), at: 0)
        }
        return submitted
    }

    /// A freshly submitted claim moves to "En analyse" on a later fetch, so status tracking is visible.
    private func pollClaim(_ userId: String, id: String) throws -> Claim {
        let claim = try findClaim(userId, id)
        guard claim.status == .submitted, let polls = claimPolls[id] else { return claim }
        claimPolls[id] = polls + 1
        guard polls >= 1 else { return claim }
        claimPolls[id] = nil
        let reviewed = Claim(
            id: claim.id, number: claim.number, status: .inReview, typeCode: claim.typeCode, typeLabel: claim.typeLabel,
            beneficiaryId: claim.beneficiaryId, beneficiaryName: claim.beneficiaryName, createdAt: claim.createdAt,
            submittedAt: claim.submittedAt, fields: claim.fields, lines: claim.lines, documents: claim.documents,
            timeline: claim.timeline + [ClaimEvent(status: .inReview, date: .now, message: "Votre dossier est en cours d'analyse.")],
            documentRequests: [], settlement: nil, rejectionReason: nil)
        try saveClaim(userId, reviewed)
        return reviewed
    }

    // MARK: Providers

    private func searchProviders(_ query: [String: String]) -> [Provider] {
        var list = providers
        if let type = query["type"], !type.isEmpty { list = list.filter { $0.type.rawValue == type } }
        if let text = query["q"]?.lowercased(), !text.isEmpty {
            list = list.filter { $0.name.lowercased().contains(text) || $0.city.lowercased().contains(text) || ($0.specialty?.lowercased().contains(text) ?? false) }
        }
        guard let lat = query["lat"].flatMap(Double.init), let lng = query["lng"].flatMap(Double.init) else {
            return list.sorted { $0.name < $1.name }
        }
        let radius = query["radius"].flatMap(Double.init).map { $0 * 1000 }
        return list.map { provider in
            Provider(
                id: provider.id, name: provider.name, type: provider.type, specialty: provider.specialty, address: provider.address,
                city: provider.city, phone: provider.phone, latitude: provider.latitude, longitude: provider.longitude,
                distanceMeters: provider.coordinate.map { Int(Self.distance(lat, lng, $0.latitude, $0.longitude)) },
                tiersPayant: provider.tiersPayant, openingHours: provider.openingHours)
        }
        .filter { radius == nil || Double($0.distanceMeters ?? 0) <= radius! }
        .sorted { ($0.distanceMeters ?? 0) < ($1.distanceMeters ?? 0) }
    }

    private static func distance(_ lat1: Double, _ lng1: Double, _ lat2: Double, _ lng2: Double) -> Double {
        let r = 6_371_000.0
        let dLat = (lat2 - lat1) * .pi / 180
        let dLng = (lng2 - lng1) * .pi / 180
        let a = sin(dLat / 2) * sin(dLat / 2) + cos(lat1 * .pi / 180) * cos(lat2 * .pi / 180) * sin(dLng / 2) * sin(dLng / 2)
        return r * 2 * atan2(sqrt(a), sqrt(1 - a))
    }

    private func invoicePDF(_ policy: PolicyDetail, number: String) -> Data {
        var lines = [
            "Facture n° \(number)",
            "Contrat n° \(policy.summary.number) — formule \(policy.summary.formulaName)",
            "Période : du \(DateText.day(policy.summary.startDate)) au \(DateText.day(policy.summary.endDate))",
            "",
            "Bénéficiaires :",
        ]
        lines += policy.members.map { "• \($0.fullName) — \($0.relationLabel)" }
        lines += ["", "Prime annuelle : \(policy.premiumLabel ?? "")", "Statut : payée"]
        return MockDocuments.pdf(title: "Facture", lines: lines)
    }

    private func conditionsPDF(_ policy: PolicyDetail) -> Data {
        var lines = [
            "Contrat n° \(policy.summary.number)",
            "Assureur : \(policy.insurerName)",
            "Formule : \(policy.summary.formulaName) — couverture \(policy.summary.coverageRate) %",
            "Période : du \(DateText.day(policy.summary.startDate)) au \(DateText.day(policy.summary.endDate))",
            "",
            "Bénéficiaires :",
        ]
        lines += policy.members.map { "• \($0.fullName) — \($0.relationLabel)" }
        lines += ["", "Garanties :"] + policy.guarantees.map { "• \($0.label) — \($0.limitLabel ?? "")" }
        lines += ["", "Exclusions :"] + policy.exclusions.map { "• \($0)" }
        return MockDocuments.pdf(title: "Conditions particulières", lines: lines)
    }
}
