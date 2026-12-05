import Foundation

/// Shapes of the JSON files in `Resources/MockFixtures`.
struct MockAccountFixture: Decodable {
    struct User: Decodable {
        let phone: String
        let password: String
        let me: Me
    }
    let users: [User]
    let policy: PolicyDetail
    let limits: Limits
    let card: MemberCard
    let dependents: DependentsResponse
    let claims: [Claim]
    let payments: [Payment]
    let vault: [VaultDocument]
    let notifications: [AppNotification]
}

/// `mock-catalog.json`. Its old `products` / `questionnaire` sections (instant-quote journey) are no longer read:
/// formulas and the questionnaire now come from `mock-subscription.json`.
struct MockCatalogFixture: Decodable {
    let paymentMethods: [PaymentMethod]
    let claimTypes: [ClaimType]
    let ocr: OCRResult
    let legal: [LegalDocument]
    let notificationPreferences: NotificationPreferences
}

struct MockProvidersFixture: Decodable {
    let providers: [Provider]
}

/// `mock-subscription.json`, shared byte-for-byte with Android: the public questionnaire, a SAMPLE medical matrix
/// (not the insurer's rates), the provisional formulas and the settings used by `MockUnderwriting`.
struct MockSubscriptionFixture: Decodable {
    struct MatrixItem: Decodable {
        let family: String
        let level3Rate: Int?
        let level2Allowed: Bool?
        let exclusion: Bool?
        let toDefine: Bool?
    }

    struct Matrix: Decodable {
        struct Rules: Decodable { let maxSurchargedFamilies: Int? }
        let version: String
        let rules: Rules?
        let families: [String: String]
        let items: [String: MatrixItem]
    }

    struct Formula: Decodable {
        let id: String
        let code: String
        let name: String
        let tagline: String?
        let description: String?
        let coverageRate: Int
        let territorialities: [Option]
        let annualLimit: Int?
        let feesAmount: Int
        let maxDependents: Int
        let highlight: Bool
        let provisional: Bool
        let guarantees: [Guarantee]
        let prices: [Product.Price]
    }

    struct Settings: Decodable {
        struct AgeRules: Decodable {
            let maxSubscriptionAge: Int
            let maxRenewalAge: Int
            let surchargeFromAge: Int
            let surchargeToAge: Int
            let surchargeRate: Int
        }
        let ageRules: AgeRules
        let memberNumberPrefix: String
        let maxSurchargedFamilies: Int?
        let autoApprove: Bool?
        /// A file under review can be paid at once; the payment is held until the decision.
        let payBeforeReview: Bool?
        /// Staff settings (Barèmes de cotation › Paramètres), as on the server.
        let maxSpouses: Int?
        let adultAge: Int?
        /// Medical case ("1"…"4") → action.
        let medicalCases: [String: MedicalCase]?
        let biometrics: Biometrics?
        /// Document kind (or attachment question id) → required.
        let documentRules: [String: DocumentRule]?

        struct MedicalCase: Decodable, Sendable {
            enum Action: String, Decodable, Sendable { case none, surcharge, review, refuse }
            let action: Action
            let rate: Int?
        }

        struct Biometrics: Decodable, Sendable {
            struct BMI: Decodable, Sendable { let review: Double? }
            struct BloodPressure: Decodable, Sendable { let review: [Int]? }
            let bmi: BMI?
            let bloodPressure: BloodPressure?
        }

        struct DocumentRule: Decodable, Sendable { let required: Bool }
    }

    let questionnaire: SubscriptionQuestionnaire
    let matrix: Matrix
    let formulas: [Formula]
    let settings: Settings
}

enum MockFixtures {
    static func load<T: Decodable>(_ type: T.Type, named name: String, bundle: Bundle = .main) throws -> T {
        guard let url = bundle.url(forResource: name, withExtension: "json") else {
            throw CocoaError(.fileNoSuchFile, userInfo: [NSFilePathErrorKey: name])
        }
        return try JSONCoding.decoder().decode(T.self, from: Data(contentsOf: url))
    }

    static func account(bundle: Bundle = .main) throws -> MockAccountFixture {
        try load(MockAccountFixture.self, named: "mock-account", bundle: bundle)
    }

    static func catalog(bundle: Bundle = .main) throws -> MockCatalogFixture {
        try load(MockCatalogFixture.self, named: "mock-catalog", bundle: bundle)
    }

    static func providers(bundle: Bundle = .main) throws -> MockProvidersFixture {
        try load(MockProvidersFixture.self, named: "mock-providers", bundle: bundle)
    }

    static func subscription(bundle: Bundle = .main) throws -> MockSubscriptionFixture {
        try load(MockSubscriptionFixture.self, named: "mock-subscription", bundle: bundle)
    }

    /// The subscription fixture with other staff settings (tests: what the back office can change).
    static func subscription(bundle: Bundle = .main, settings patch: (inout [String: Any]) -> Void) throws -> MockSubscriptionFixture {
        guard let url = bundle.url(forResource: "mock-subscription", withExtension: "json"),
              var json = try JSONSerialization.jsonObject(with: Data(contentsOf: url)) as? [String: Any] else {
            throw CocoaError(.fileNoSuchFile, userInfo: [NSFilePathErrorKey: "mock-subscription"])
        }
        var settings = json["settings"] as? [String: Any] ?? [:]
        patch(&settings)
        json["settings"] = settings
        return try JSONCoding.decoder().decode(MockSubscriptionFixture.self, from: JSONSerialization.data(withJSONObject: json))
    }
}
