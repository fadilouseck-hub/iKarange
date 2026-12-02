import XCTest

/// Mes ordonnances and Mes téléconsultations (member portal tabs), on the MockAPI.
final class CareTests: XCTestCase {
    override func setUp() { continueAfterFailure = false }

    func testPrescriptionsAndTeleconsultations() {
        let app = XCUIApplication.mock(signedInAs: "principal")
        app.descendants(matching: .any)["home.policyCard"].firstMatch.waitToExist()
        app.swipeUp()
        app.buttons["home.action.prescriptions"].waitToExist().tap()
        app.staticTexts["prescription.number.ord_1"].waitToExist()
        XCTAssertFalse(app.staticTexts.containing(NSPredicate(format: "label CONTAINS 'FCFA'")).firstMatch.exists, "no prices")
        screenshot(app, "30-prescriptions")
        app.navigationBars.buttons.element(boundBy: 0).tap()

        app.swipeUp()
        app.buttons["home.action.teleconsultations"].waitToExist().tap()
        app.buttons["teleconsultation.join.tlc_1"].waitToExist()
        XCTAssertFalse(app.buttons["teleconsultation.join.tlc_2"].exists)
        screenshot(app, "31-teleconsultations")
    }
}
