import XCTest

final class OnSiteNavigationUITests: XCTestCase {
    @MainActor
    func testEmployeeNavigationAndProjectDetails() {
        let app = XCUIApplication()
        app.launchArguments = ["--onsite-menu-preview", "-AppleLanguages", "(nl)", "-AppleLocale", "nl_NL"]
        app.launch()

        XCTAssertTrue(app.navigationBars["Vandaag"].waitForExistence(timeout: 15))
        XCTAssertTrue(app.staticTexts["Hallo, Alex"].exists)
        capture("01-vandaag")

        app.tabBars.buttons["Projecten"].tap()
        XCTAssertTrue(app.navigationBars["Projecten"].exists)
        capture("02-projecten")
        app.staticTexts["Voorbeeldproject"].tap()
        XCTAssertTrue(app.navigationBars["Project"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.buttons["Route naar projectzone"].exists)
        capture("03-projectdetail")

        app.tabBars.buttons["Registraties"].tap()
        XCTAssertTrue(app.navigationBars["Registraties"].exists)
        XCTAssertTrue(app.staticTexts["IN"].exists)
        capture("04-registraties")

        app.tabBars.buttons["Mijn profiel"].tap()
        XCTAssertTrue(app.navigationBars["Mijn profiel"].exists)
        let employeeName = app.descendants(matching: .any).matching(identifier: "onsite.profile.name").firstMatch
        XCTAssertTrue(employeeName.waitForExistence(timeout: 5))
        XCTAssertEqual(employeeName.value as? String, "Alex")
        capture("05-profiel")

        app.tabBars.buttons["Vandaag"].tap()
        XCTAssertTrue(app.staticTexts["Hallo, Alex"].exists)
    }

    @MainActor
    func testUploadedHistoryRemainsOnRegistrationTabAfterRestart() {
        let app = XCUIApplication()
        let arguments = ["--onsite-history-preview", "-AppleLanguages", "(nl)", "-AppleLocale", "nl_NL"]
        app.launchArguments = arguments + ["--reset-history-fixture"]
        app.launch()
        XCTAssertTrue(app.navigationBars["Vandaag"].waitForExistence(timeout: 15))
        app.tabBars.buttons["Registraties"].tap()
        XCTAssertTrue(app.buttons["onsite.registrations.latest-day"].waitForExistence(timeout: 5))
        app.buttons["onsite.registrations.latest-day"].tap()
        XCTAssertTrue(app.staticTexts["IN"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.staticTexts["Verzonden naar Office"].exists)
        capture("06-bewaarde-registratie")

        app.terminate()
        app.launchArguments = arguments
        app.launch()
        XCTAssertTrue(app.navigationBars["Vandaag"].waitForExistence(timeout: 15))
        app.tabBars.buttons["Registraties"].tap()
        app.buttons["onsite.registrations.latest-day"].tap()
        XCTAssertTrue(app.staticTexts["IN"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.staticTexts["Verzonden naar Office"].exists)
        capture("07-historie-na-herstart")
    }

    @MainActor
    func testVoiceReportEntrancesReachProjectBoundReport() {
        let app = XCUIApplication()
        app.launchArguments = ["--onsite-menu-preview", "-AppleLanguages", "(nl)", "-AppleLocale", "nl_NL"]
        app.launch()
        XCTAssertTrue(app.navigationBars["Vandaag"].waitForExistence(timeout: 15))
        let voiceLinks = app.buttons.matching(NSPredicate(format: "identifier BEGINSWITH %@", "onsite.voice-report.today."))
        let voice = voiceLinks.firstMatch
        for _ in 0..<4 {
            if voice.exists && voice.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(voice.waitForExistence(timeout: 5))
        voice.tap()
        XCTAssertTrue(app.navigationBars["Inspreken"].waitForExistence(timeout: 8))
        XCTAssertTrue(app.buttons["Sluiten"].exists)
        app.buttons["Sluiten"].tap()
        XCTAssertTrue(app.navigationBars["Melding doorgeven"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.buttons["onsite.report.voice"].exists)
        XCTAssertTrue(app.buttons["onsite.report.send"].exists)
        app.tabBars.buttons["Projecten"].tap()
        app.staticTexts["Voorbeeldproject"].tap()
        XCTAssertTrue(app.navigationBars["Project"].waitForExistence(timeout: 5))
        let projectVoice = app.buttons.matching(NSPredicate(format: "identifier BEGINSWITH %@", "onsite.voice-report.project.")).firstMatch
        for _ in 0..<4 {
            if projectVoice.exists && projectVoice.isHittable { break }
            app.swipeUp()
        }
        XCTAssertTrue(projectVoice.waitForExistence(timeout: 5))
        projectVoice.tap()
        XCTAssertTrue(app.navigationBars["Inspreken"].waitForExistence(timeout: 8))
        app.buttons["Sluiten"].tap()
        XCTAssertTrue(app.navigationBars["Melding doorgeven"].waitForExistence(timeout: 5))
        XCTAssertTrue(app.buttons["onsite.report.send"].exists)
    }

    @MainActor
    private func capture(_ name: String) {
        let attachment = XCTAttachment(screenshot: XCUIApplication().screenshot())
        attachment.name = name
        attachment.lifetime = .keepAlways
        add(attachment)
    }
}
