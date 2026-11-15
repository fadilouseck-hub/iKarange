import XCTest

/// End-to-end check against a real backend (local copy or staging). Skipped unless configured:
///   TEST_RUNNER_LIVE_API_URL=http://localhost:8080/api/mobile/v1 TEST_RUNNER_LIVE_USER=… TEST_RUNNER_LIVE_PASSWORD=… \
///   xcodebuild test -scheme AssurPlus -only-testing:AssurPlusUITests/LiveBackendTests …
/// Use a synthetic test member only — never real member credentials.
final class LiveBackendTests: XCTestCase {
    override func setUp() { continueAfterFailure = false }

    func testLoginDashboardCardClaimAndNetwork() throws {
        let env = ProcessInfo.processInfo.environment
        guard let url = env["LIVE_API_URL"], let user = env["LIVE_USER"], let password = env["LIVE_PASSWORD"] else {
            throw XCTSkip("Live backend not configured")
        }
        let app = XCUIApplication()
        app.launchArguments = ["-APIBaseURL", url, "-ResetState", "-AppleLanguages", "(fr)"]
        app.launch()

        XCTAssertTrue(app.buttons["welcome.login"].waitToExist().exists)
        XCTAssertTrue(app.buttons["welcome.subscribe"].exists, "online applicants create their account in the app")
        app.buttons["welcome.login"].tap()
        let username = app.textFields["auth.username"].waitToExist()
        username.tap()
        username.typeText(user)
        app.secureTextFields["auth.password"].tap()
        app.secureTextFields["auth.password"].typeText(password)
        app.buttons["auth.submit"].tap()
        sleep(4)
        screenshot(app, "live-after-submit") // shows the server's error message if sign-in fails

        app.descendants(matching: .any)["home.policyCard"].firstMatch.waitToExist(15)
        screenshot(app, "live-home")

        app.buttons["tab.card"].tap()
        app.images["card.qr"].waitToExist(10)
        screenshot(app, "live-card")

        // Claim: no server OCR → manual entry.
        app.buttons["tab.claims"].tap()
        app.buttons["claims.new"].waitToExist().tap()
        app.buttons.matching(NSPredicate(format: "identifier BEGINSWITH 'claim.beneficiary.'")).firstMatch.waitToExist().tap()
        app.buttons["claim.type.pharmacie"].waitToExist().tap()
        app.buttons["claim.addReceipt"].waitToExist().tap()
        app.buttons["Importer un fichier"].waitToExist()
        // A photo/file picker needs a real device or library; the upload API is covered by the curl checks.
        app.buttons["Annuler"].firstMatch.tap()
        app.buttons["claim.close"].tap()

        app.buttons["tab.network"].tap()
        XCTAssertTrue(app.descendants(matching: .any).matching(NSPredicate(format: "identifier BEGINSWITH 'network.provider.'")).firstMatch.waitForExistence(timeout: 10))
        screenshot(app, "live-network")
    }

    /// Online subscription, payment of an APPROVED application on the server's test checkout page.
    ///
    /// The former instant-quote journey (quote → contract → payment in one go, `POST quotes` / `POST policies`) no longer
    /// exists: an application now waits for a staff decision between submission and payment, so this test starts after
    /// that decision. Prerequisites (synthetic data only, local copy or staging):
    ///   1. an applicant account created in the app (Welcome › Nouvelle souscription) whose application was submitted;
    ///   2. that application approved in the back-office (Souscriptions › Approuver, see docs/subscription/OPERATIONS.md §8);
    ///   3. TEST_RUNNER_LIVE_SUB_USER = the applicant's e-mail, TEST_RUNNER_LIVE_SUB_PASSWORD = their password.
    /// The submission part of the journey is covered by `SubscriptionAcceptanceTests` on MockAPI.
    func testOnlineSubscriptionWithTestPayment() throws {
        let env = ProcessInfo.processInfo.environment
        guard let url = env["LIVE_API_URL"], let user = env["LIVE_SUB_USER"], let password = env["LIVE_SUB_PASSWORD"] else {
            throw XCTSkip("Live applicant with an approved application not configured (see the prerequisites above)")
        }
        let app = XCUIApplication()
        app.launchArguments = ["-APIBaseURL", url, "-ResetState", "-AppleLanguages", "(fr)"]
        app.launch()
        app.buttons["welcome.login"].waitToExist().tap()
        let username = app.textFields["auth.username"].waitToExist()
        username.tap()
        username.typeText(user)
        app.secureTextFields["auth.password"].tap()
        app.secureTextFields["auth.password"].typeText(password)
        app.buttons["auth.submit"].tap()

        // No contract yet: no card tab, the home screen shows the approved application.
        let pay = app.buttons["home.application.pay"]
        guard pay.waitForExistence(timeout: 15) else {
            screenshot(app, "live-sub-home")
            throw XCTSkip("The tester's application is not approved yet (approve it in the back-office first)")
        }
        XCTAssertFalse(app.buttons["tab.card"].exists)
        screenshot(app, "live-sub-home")
        pay.tap()

        // Card needs no phone number. The system asks before opening the hosted page.
        app.buttons["payment.method.card"].waitToExist(15).tap()
        app.buttons["payment.pay"].tap()
        let springboard = XCUIApplication(bundleIdentifier: "com.apple.springboard")
        let allow = springboard.buttons["Continuer"].exists ? springboard.buttons["Continuer"] : springboard.buttons["Continue"]
        if allow.waitForExistence(timeout: 10) { allow.tap() }
        let simulate = app.webViews.buttons["Simuler un paiement réussi"]
        simulate.waitToExist(20)
        screenshot(app, "live-sub-test-payment")
        simulate.tap()

        app.buttons["payment.continue"].waitToExist(20).tap()
        let memberNumber = app.descendants(matching: .any)["subscription.memberNumber"].firstMatch.waitToExist(15)
        XCTAssertTrue(memberNumber.label.contains("ASP-"), memberNumber.label)
        screenshot(app, "live-sub-confirmation")
        app.buttons["subscription.showCard"].tap()
        app.images["card.qr"].waitToExist(15)
        screenshot(app, "live-sub-card")
    }
}
