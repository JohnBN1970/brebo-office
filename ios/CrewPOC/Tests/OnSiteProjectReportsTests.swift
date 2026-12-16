import XCTest
import UIKit
@testable import BreboCrewPOC

final class OnSiteProjectReportsTests: XCTestCase {
    func testReadAloudNeverFallsBackToAnotherLanguageOrScript() {
        XCTAssertTrue(OnSiteReadAloudPolicy.languageMatches(requested: "uk", offered: "uk-UA"))
        XCTAssertTrue(OnSiteReadAloudPolicy.languageMatches(requested: "ar-SA", offered: "AR-sa"))
        XCTAssertFalse(OnSiteReadAloudPolicy.languageMatches(requested: "pl", offered: "nl-NL"))
        XCTAssertFalse(OnSiteReadAloudPolicy.languageMatches(requested: "zh-Hant", offered: "zh-Hans"))
        XCTAssertFalse(OnSiteReadAloudPolicy.languageMatches(requested: "pt-PT", offered: "pt-BR"))
        XCTAssertFalse(OnSiteReadAloudPolicy.languageMatches(requested: "und", offered: "und"))
        XCTAssertFalse(OnSiteReadAloudPolicy.usable("   "))
        XCTAssertFalse(OnSiteReadAloudPolicy.usable(String(repeating: "a", count: 16001)))
        XCTAssertTrue(OnSiteReadAloudPolicy.usable("Maat 1200 mm"))
    }
    func testCanonicalWaveUsesExactProviderFormat() throws {
        let wave = try OnSitePCM.wave(Data(repeating: 0, count: 6400))
        XCTAssertEqual(wave.count, 6444)
        XCTAssertEqual(String(data: wave.prefix(4), encoding: .ascii), "RIFF")
        XCTAssertEqual(String(data: wave[8..<16], encoding: .ascii), "WAVEfmt ")
        XCTAssertEqual(String(data: wave[36..<40], encoding: .ascii), "data")
        XCTAssertThrowsError(try OnSitePCM.wave(Data(repeating: 0, count: 6398)))
        XCTAssertThrowsError(try OnSitePCM.wave(Data(repeating: 0, count: 960002)))
    }
    func testReportPreservesOriginalAndExplicitNulls() throws {
        let id = UUID(uuidString: "00000000-0000-4000-8000-000000000001")!
        let payload = try OnSiteReportPayload.make(event: id, project: "10", package: nil,
            kind: .progress, original: "Wymiar 1200 mm", language: "pl", material: OnSiteReportMaterial(), photos: [])
        let body = try XCTUnwrap(try JSONSerialization.jsonObject(with: payload) as? [String: Any])
        XCTAssertEqual(body.count, 10)
        XCTAssertEqual(body["original_text"] as? String, "Wymiar 1200 mm")
        XCTAssertEqual(body["source_language"] as? String, "pl")
        XCTAssertTrue(body["wbs_node_id"] is NSNull)
        XCTAssertTrue(body["release_revision"] is NSNull)
        XCTAssertTrue(body["material_request"] is NSNull)
        XCTAssertEqual(try OnSiteReportPayload.eventId(payload), id.uuidString.lowercased())
    }
    func testMaterialRequestUsesExactQuantityAndOpenLanguageTag() throws {
        var material = OnSiteReportMaterial()
        material.material = "Glas"; material.quantity = "2,500"; material.unit = "m2"; material.location = "Blok A"
        let payload = try OnSiteReportPayload.make(project: "10", package: nil, kind: .materialRequest,
            original: "", language: "zh-Hant", material: material, photos: [])
        let body = try XCTUnwrap(try JSONSerialization.jsonObject(with: payload) as? [String: Any])
        let request = try XCTUnwrap(body["material_request"] as? [String: String])
        XCTAssertEqual(request["quantity"], "2.500")
        XCTAssertEqual(body["source_language"] as? String, "zh-Hant")
        material.quantity = "0"
        XCTAssertThrowsError(try material.dictionary())
    }
    func testPdfOnlyReportAndUnchangedOriginalContract() throws {
        let pdf = Data("%PDF-1.4\n%%EOF\n".utf8)
        let document = OnSiteReportDocument(filename: "Tekening.pdf", bytes: pdf)
        let payload = try OnSiteReportPayload.make(project: "10", package: nil, kind: .progress,
            original: "", language: "", material: OnSiteReportMaterial(), photos: [], document: document)
        let body = try XCTUnwrap(try JSONSerialization.jsonObject(with: payload) as? [String: Any])
        let files = try XCTUnwrap(body["documents"] as? [[String: String]])
        XCTAssertEqual(files, [["filename": "Tekening.pdf", "base64": pdf.base64EncodedString()]])
        XCTAssertEqual(body.count, 11)
        XCTAssertThrowsError(try OnSiteReportDocument(filename: "../bad.pdf", bytes: pdf).dictionary())
        XCTAssertThrowsError(try OnSiteReportDocument(filename: "bad.pdf", bytes: Data("not PDF".utf8)).dictionary())
        XCTAssertThrowsError(try OnSiteReportPayload.make(project: "10", package: nil, kind: .progress,
            original: "", language: "", material: OnSiteReportMaterial(), photos: [Data([1]), Data([2])], document: document))
        OnSiteReportOutbox.clear()
        defer { OnSiteReportOutbox.clear() }
        let token = "pdf-fixture-device-token"
        try OnSiteReportOutbox.enqueue(payload, token: token)
        XCTAssertEqual(try OnSiteReportOutbox.pending(token)?.payload, payload)
    }
    @MainActor
    func testSelectedGalleryImageUsesBoundedJpegPipeline() throws {
        let format = UIGraphicsImageRendererFormat()
        format.scale = 1
        let image = UIGraphicsImageRenderer(size: CGSize(width: 2000, height: 1000), format: format).image { context in
            UIColor.blue.setFill()
            context.fill(CGRect(x: 0, y: 0, width: 2000, height: 1000))
        }
        let bytes = try XCTUnwrap(image.pngData())
        let jpeg = try OnSiteReportView.galleryJPEG(bytes)
        let result = try XCTUnwrap(UIImage(data: jpeg))
        XCTAssertEqual(result.size.width, 1600)
        XCTAssertEqual(result.size.height, 800)
        XCTAssertLessThanOrEqual(jpeg.count, 1_500_000)
        XCTAssertThrowsError(try OnSiteReportView.galleryJPEG(Data("not an image".utf8)))
    }
    func testVoiceOnlyReportWithoutTranscription() throws {
        let wave = try OnSitePCM.wave(Data(repeating: 0, count: 6400))
        let payload = try OnSiteReportPayload.make(project: "10", package: nil, kind: .progress,
            original: "", language: "", material: OnSiteReportMaterial(), photos: [], voice: wave)
        let body = try XCTUnwrap(try JSONSerialization.jsonObject(with: payload) as? [String: Any])
        XCTAssertEqual(body["voice"] as? String, wave.base64EncodedString())
        XCTAssertEqual(body["original_text"] as? String, "")
        XCTAssertThrowsError(try OnSiteReportPayload.make(project: "10", package: nil, kind: .progress,
            original: "", language: "", material: OnSiteReportMaterial(), photos: [], voice: Data([1])))
        XCTAssertThrowsError(try OnSiteReportPayload.make(project: "10", package: nil, kind: .progress,
            original: "", language: "", material: OnSiteReportMaterial(), photos: [Data([1]), Data([2])], voice: wave))
        let token = "voice-fixture-device-token"
        OnSiteReportOutbox.clear()
        defer { OnSiteReportOutbox.clear() }
        try OnSiteReportOutbox.enqueue(payload, token: token)
        XCTAssertEqual(try OnSiteReportOutbox.pending(token)?.payload, payload)
    }
    func testEncryptedOutboxCannotBeReadByDifferentIdentityOrOverwritten() throws {
        OnSiteReportOutbox.clear()
        defer { OnSiteReportOutbox.clear() }
        let token = "fixture-test-device-token-123456"
        let payload = try OnSiteReportPayload.make(project: "10", package: nil, kind: .question,
            original: "Fixture", language: "", material: OnSiteReportMaterial(), photos: [])
        try OnSiteReportOutbox.enqueue(payload, token: token)
        XCTAssertEqual(try OnSiteReportOutbox.pending(token)?.payload, payload)
        XCTAssertThrowsError(try OnSiteReportOutbox.pending("other-device-token"))
        XCTAssertThrowsError(try OnSiteReportOutbox.enqueue(payload, token: token))
        try OnSiteReportOutbox.block(payload, token: token, status: 403)
        XCTAssertEqual(try OnSiteReportOutbox.pending(token)?.blockedStatus, 403)
        try OnSiteReportOutbox.acknowledge(payload, token: token)
        XCTAssertNil(try OnSiteReportOutbox.pending(token))
    }
}
