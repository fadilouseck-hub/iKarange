import XCTest

/// Acceptance scenario 1 — online subscription with underwriting approval: create an account → choose a formula →
/// add a child → medical questionnaire for each beneficiary → documents → estimate → declaration → submit →
/// (MockAPI approves at once, as the server's `autoApprove`) → pay the premium → member number → a card for each beneficiary.
final class SubscriptionAcceptanceTests: XCTestCase {
    override func setUp() { continueAfterFailure = false }

    private var app: XCUIApplication!

    func testApplySubmitApprovedPayAndGetCards() {
        app = XCUIApplication.mock()
        let next = applyUntilDeclaration(review: false)

        // 7. Declaration, then submission: no medical review needed → the (mock) insurer accepts at once,
        //    straight to the payment of the premium.
        toggleOn(app.switches["subscription.acceptDeclaration"].waitToExist())
        next.tap()
        app.buttons["payment.method.wave"].waitToExist(15)
        XCTAssertFalse(app.descendants(matching: .any)["subscription.payBeforeReview"].firstMatch.exists)
        screenshot(app, "subscription-payment")
        app.buttons["payment.method.wave"].tap()
        app.buttons["payment.pay"].tap()
        app.buttons["payment.continue"].waitToExist(20).tap()

        // 9. Contract active: member number, then a card for each beneficiary.
        let memberNumber = app.descendants(matching: .any)["subscription.memberNumber"].firstMatch.waitToExist(15)
        XCTAssertTrue(memberNumber.label.contains("ASP-"), memberNumber.label)
        XCTAssertTrue(app.descendants(matching: .any)["subscription.policyNumber"].firstMatch.exists)
        screenshot(app, "subscription-confirmation")
        app.buttons["subscription.showCard"].tap()
        app.images["card.qr"].waitToExist(15)
        let beneficiaries = app.buttons.matching(NSPredicate(format: "identifier BEGINSWITH 'card.beneficiary.'"))
        XCTAssertEqual(beneficiaries.count, 2)
        screenshot(app, "subscription-cards")
    }

    /// Payment before the insurer's decision (fixture `payBeforeReview`): a file the insurer must study goes
    /// straight to the payment, which is held; the status shows the held amount until the decision.
    func testReviewSubmissionPaysNowAndTheAmountIsHeld() {
        app = XCUIApplication.mock()
        let next = applyUntilDeclaration(review: true)
        toggleOn(app.switches["subscription.acceptDeclaration"].waitToExist())
        next.tap()
        app.descendants(matching: .any)["subscription.payBeforeReview"].firstMatch.waitToExist(15)
        XCTAssertTrue(app.buttons["subscription.payLater"].exists)
        screenshot(app, "subscription-pay-before-review")
        app.buttons["payment.method.wave"].waitToExist().tap()
        app.buttons["payment.pay"].tap()
        app.buttons["payment.continue"].waitToExist(20).tap()

        // Held: confirmation, still "En cours d'étude", the held amount, no "Payer maintenant".
        app.descendants(matching: .any)["subscription.heldPayment"].firstMatch.waitToExist(15)
        XCTAssertTrue(app.descendants(matching: .any)["application.payment.held"].firstMatch.exists)
        XCTAssertFalse(app.buttons["application.payment.payNow"].exists)
        screenshot(app, "subscription-payment-held")
    }

    /// Account → formula → a child → questionnaire → documents → estimate; `review` adds an answer the insurer
    /// must study. Returns the "Continuer" button, on the declaration step.
    private func applyUntilDeclaration(review: Bool) -> XCUIElement {

        // 1. Welcome → new application, account step (no SMS).
        app.buttons["welcome.subscribe"].waitToExist().tap()
        type("Ndeye", into: app.textFields["register.firstName"].waitToExist())
        type("Fall", into: app.textFields["register.lastName"])
        type("ndeye.fall@example.com", into: app.textFields["register.email"])
        let phone = app.textFields["auth.phone"]
        // Keystrokes can be dropped while the field formats input: retype until the full number is there.
        for _ in 0..<3 where (phone.value as? String) != "78 111 22 33" {
            focus(phone)
            if let current = phone.value as? String, current != phone.placeholderValue {
                phone.typeText(String(repeating: XCUIKeyboardKey.delete.rawValue, count: current.count))
            }
            phone.typeText("781112233")
        }
        XCTAssertEqual(phone.value as? String, "78 111 22 33")
        type("Mermoz, rue 4", into: app.textFields["register.address"])
        type("Dakar", into: app.textFields["register.city"])
        type("motdepasse", into: app.secureTextFields["register.password"])
        type("motdepasse", into: app.secureTextFields["register.passwordConfirmation"])
        toggleOn(app.switches["register.cgu"])
        let next = app.buttons["subscription.next"]
        tap(next)

        // 2. Formula (provisional barème).
        app.buttons["subscription.product.frm_1"].waitToExist(15).tap()
        screenshot(app, "subscription-formula")
        next.tap()

        // 3. Beneficiaries: add a child.
        app.buttons["subscription.addChild"].waitToExist().tap()
        type("Awa", into: app.textFields["member.firstName"].waitToExist())
        tap(app.buttons["member.save"])
        app.descendants(matching: .any)["subscription.member.m2"].firstMatch.waitToExist()
        next.tap()

        // 4. Medical questionnaire, one page per beneficiary: "Non" everywhere, one "Oui" with an item.
        //    Top to bottom: the fields at the top of the page first (far off-screen elements cannot be scrolled to).
        type("Comptable", into: app.textFields["question.m1.profession.field"].waitToExist(15))
        type("165", into: app.textFields["question.m1.heightCm.field"])
        type("62", into: app.textFields["question.m1.weightKg.field"])
        answerNo(prefix: "question.m1.")
        app.segmentedControls["question.m1.coeur"].buttons[L("Oui", "Yes")].tap()
        app.buttons["question.m1.coeur.item.hypertension"].waitToExist().tap()
        if review {
            let autres = app.segmentedControls["question.m1.autres"]
            var scrolls = 0
            while !autres.isHittable && scrolls < 8 { app.swipeUp(); scrolls += 1 }
            autres.buttons[L("Oui", "Yes")].tap()
            app.buttons["question.m1.autres.item.maladie_non_listee"].waitToExist().tap()
        }
        // Vaccination booklet: an attachment on the questionnaire page (same upload as the documents step).
        var swipes = 0
        while !app.buttons["question.m1.vaccins.attach"].isHittable && swipes < 8 { app.swipeUp(); swipes += 1 }
        app.buttons["question.m1.vaccins.attach"].tap()
        app.buttons[L("Utiliser un document d'exemple", "Use a sample document")].waitToExist().tap()
        XCTAssertTrue(app.buttons["question.m1.vaccins.attach"].waitForExistence(timeout: 10))
        waitUntil(15, { self.app.buttons["question.m1.vaccins.attach"].label == L("Remplacer", "Replace") }, message: "vaccination booklet attached")
        screenshot(app, "subscription-vaccination-attached")
        continueQuestionnaire(next, expecting: "question.m2.heightCm.field")

        type("112", into: app.textFields["question.m2.heightCm.field"])
        type("19", into: app.textFields["question.m2.weightKg.field"])
        answerNo(prefix: "question.m2.")
        continueQuestionnaire(next, expecting: "question.general.otherInsurance", segmented: true)

        answerNo(prefix: "question.general.")
        next.tap()

        // 5. Documents: all optional (never block Continuer). MockAPI offers a sample document (no camera in the
        //    Simulator), same upload pipeline.
        XCTAssertTrue(next.waitToExist().isEnabled)
        XCTAssertFalse(app.descendants(matching: .any)["subscription.documents.missing"].firstMatch.exists)
        for id in ["m1.photo", "m1.identity", "m2.photo", "m2.birth_certificate"] {
            app.buttons["subscription.document.\(id)"].waitToExist().tap()
            app.buttons[L("Utiliser un document d'exemple", "Use a sample document")].waitToExist().tap()
            app.descendants(matching: .any)["subscription.document.\(id).status"].firstMatch.waitToExist(15)
        }
        screenshot(app, "subscription-documents")
        next.tap()

        // 6. Estimate from the server, subject to the insurer's validation.
        app.staticTexts["subscription.estimate.total"].waitToExist(15)
        XCTAssertTrue(app.descendants(matching: .any)["subscription.estimate.disclaimer"].firstMatch.exists)
        XCTAssertTrue(app.descendants(matching: .any)["subscription.estimate.member.m2"].firstMatch.exists)
        screenshot(app, "subscription-estimate")
        next.tap()
        return next
    }

    // MARK: Helpers

    /// With a hardware keyboard, iOS shows AutoFill suggestions (name, e-mail, address…) in a full-screen window
    /// that swallows the next tap: close it first. The popup is labelled by the system in the UI language
    /// ("Suggestions" in French, "Suggested" in English); its close button is the `xmark` image in both.
    private func dismissAutoFillSuggestions() {
        let suggestions = app.otherElements.matching(NSPredicate(format: "label IN %@", Self.autoFillLabels)).firstMatch
        guard suggestions.exists else { return }
        // The popup can close by itself between the check and the tap: only tap what is still there.
        let close = suggestions.images["xmark"]
        if close.exists, close.isHittable { close.tap() } else if app.keyboards.buttons["Return"].firstMatch.exists { app.keyboards.buttons["Return"].firstMatch.tap() }
    }

    private static let autoFillLabels = ["Suggestions", "Suggested"]

    private func tap(_ element: XCUIElement) {
        element.waitToExist()
        dismissAutoFillSuggestions()
        element.tap()
    }

    /// Taps until the field owns the keyboard (a tap can land while the keyboard or the sheet is still moving).
    private func focus(_ field: XCUIElement) {
        field.waitToExist()
        for _ in 0..<4 {
            dismissAutoFillSuggestions()
            field.tap()
            if (field.value(forKey: "hasKeyboardFocus") as? Bool) == true { return }
            Thread.sleep(forTimeInterval: 0.4)
        }
    }

    private func type(_ text: String, into field: XCUIElement) {
        focus(field)
        field.typeText(text)
    }

    /// Taps "Non" on every yes/no question whose identifier starts with `prefix` (one beneficiary's page).
    private func answerNo(prefix: String) {
        dismissKeyboard()
        let questions = app.segmentedControls.matching(NSPredicate(format: "identifier BEGINSWITH %@", prefix))
        XCTAssertTrue(questions.firstMatch.waitForExistence(timeout: 10), "no question for \(prefix)")
        for question in questions.allElementsBoundByIndex {
            question.buttons[L("Non", "No")].tap()
        }
    }

    private func continueQuestionnaire(_ next: XCUIElement, expecting id: String, segmented: Bool = false) {
        dismissKeyboard()
        XCTAssertTrue(next.isEnabled, "questionnaire page incomplete")
        next.tap()
        if segmented {
            app.segmentedControls[id].waitToExist(15)
        } else {
            app.textFields[id].waitToExist(15)
        }
    }

    private func dismissKeyboard() {
        dismissAutoFillSuggestions()
        if app.keyboards.count > 0 { app.navigationBars.firstMatch.tap() }
    }

    private func toggleOn(_ toggle: XCUIElement) {
        toggle.waitToExist()
        dismissKeyboard()
        // Tap the switch itself (trailing edge), not the label.
        toggle.coordinate(withNormalizedOffset: CGVector(dx: 0.93, dy: 0.5)).tap()
        if (toggle.value as? String) != "1" { toggle.switches.firstMatch.tap() }
        XCTAssertEqual(toggle.value as? String, "1")
    }
}
