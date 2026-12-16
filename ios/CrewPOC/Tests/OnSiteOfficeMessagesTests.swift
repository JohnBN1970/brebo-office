import XCTest
@testable import BreboCrewPOC

final class OnSiteOfficeMessagesTests: XCTestCase {
    private let id = "00000000-0000-4000-8000-000000000001"
    private func response(_ changes: [String: Any] = [:]) throws -> OnSiteOfficeMessagesResponse {
        var message: [String: Any] = [
            "message_id": id, "project_id": "10", "project_title": "Fixture", "sender": "Projectleiding",
            "reply_event_id": NSNull(), "body": "OK", "sent_at": "2026-12-14 08:00:00",
            "received_at": NSNull(), "read_at": NSNull(),
            "documents": [["id": "12", "title": "Tekening", "mime_type": "application/pdf", "byte_size": 1024]]
        ]
        for (key, value) in changes { message[key] = value }
        let data = try JSONSerialization.data(withJSONObject: ["ok": true, "contract": OnSiteOfficeMessagesResponse.contractName, "messages": [message]])
        return try JSONDecoder().decode(OnSiteOfficeMessagesResponse.self, from: data)
    }
    func testPersonalMessageAndAttachmentContract() throws {
        let result = try response()
        XCTAssertTrue(result.valid)
        XCTAssertEqual(result.messages.first?.body, "OK")
        XCTAssertNil(result.messages.first?.readAt)
        XCTAssertFalse(try response(["read_at": "2026-12-14 08:01:00"]).valid)
        XCTAssertFalse(try response(["message_id": "wrong"]).valid)
        XCTAssertFalse(try response(["documents": [["id": "12", "title": "Bad", "mime_type": "text/html", "byte_size": 100]]]).valid)
        XCTAssertFalse(try response(["documents": [["id": "12", "title": "Bad", "mime_type": "audio/wav", "byte_size": 960045]]]).valid)
    }
    func testAutomaticTranslationKeepsOriginalAndReceipt() throws {
        let translated = try response(["automatic_translation": ["status":"translated","language":"pl","text":"Dobrze"]])
        XCTAssertTrue(translated.valid)
        XCTAssertEqual(translated.messages.first?.body, "OK")
        XCTAssertEqual(translated.messages.first?.displayBody, "Dobrze")
        XCTAssertNil(translated.messages.first?.readAt)
        let pending = try response(["automatic_translation": ["status":"pending","language":"pl","text":NSNull()]])
        XCTAssertEqual(pending.messages.first?.displayBody, "OK")
        let invalid = try response(["automatic_translation": ["status":"translated","language":"pl","text":String(repeating:"a",count:4001)]])
        XCTAssertEqual(invalid.messages.first?.displayBody, "OK")
    }
    func testPhotoAlbumExcludesNonImageAttachments() throws {
        let docs = [
            ["id":"12","title":"Foto 1","mime_type":"image/jpeg","byte_size":1024] as [String:Any],
            ["id":"13","title":"Foto 2","mime_type":"image/png","byte_size":2048],
            ["id":"14","title":"Tekening","mime_type":"application/pdf","byte_size":1024],
            ["id":"15","title":"Spraak","mime_type":"audio/wav","byte_size":6400]
        ]
        let result = try response(["documents":docs])
        XCTAssertTrue(result.valid)
        XCTAssertEqual(result.messages.first?.documents.filter(\.isPhoto).map(\.id), ["12","13"])
    }
    func testReceiptMustMatchActionAndExactIds() throws {
        let data = try JSONSerialization.data(withJSONObject: ["ok": true, "contract": OnSiteOfficeMessagesResponse.contractName, "action": "received", "message_ids": [id]])
        let receipt = try JSONDecoder().decode(OnSiteOfficeReceiptResponse.self, from: data)
        XCTAssertTrue(receipt.matches([id], action: "received"))
        XCTAssertFalse(receipt.matches([id], action: "read"))
        XCTAssertFalse(receipt.matches([], action: "received"))
    }
}
