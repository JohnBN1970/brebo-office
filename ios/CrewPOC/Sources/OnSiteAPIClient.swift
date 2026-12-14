import Foundation

struct OnSiteVerifiedIdentity: Decodable {
    let deviceToken: String
    let employeeId: String
    let displayName: String
    let language: String

    enum CodingKeys: String, CodingKey {
        case deviceToken = "device_token"
        case employee
    }

    enum EmployeeKeys: String, CodingKey {
        case id
        case displayName = "display_name"
        case language
    }

    init(from decoder: Decoder) throws {
        let container = try decoder.container(keyedBy: CodingKeys.self)
        deviceToken = try container.decode(String.self, forKey: .deviceToken)
        let employee = try container.nestedContainer(keyedBy: EmployeeKeys.self, forKey: .employee)
        employeeId = try employee.decode(String.self, forKey: .id)
        displayName = try employee.decode(String.self, forKey: .displayName)
        language = try employee.decode(String.self, forKey: .language)
    }
}



struct OnSiteBootstrap: Codable, Equatable {
    let employee: OnSiteBootstrapEmployee
    let projects: [OnSiteBootstrapProject]
    // Absent until Office exposes an authenticated, reviewed-session projection.
    let approvedEvents: [String: Date]?

    enum CodingKeys: String, CodingKey {
        case employee, projects
        case approvedEvents = "approved_events"
    }

    init(employee: OnSiteBootstrapEmployee, projects: [OnSiteBootstrapProject], approvedEvents: [String: Date]? = nil) {
        self.employee = employee
        self.projects = projects
        self.approvedEvents = approvedEvents
    }
}

struct OnSiteBootstrapEmployee: Codable, Equatable {
    let id: String
    let displayName: String
    let language: String

    enum CodingKeys: String, CodingKey {
        case id
        case displayName = "display_name"
        case language
    }
}

struct OnSiteBootstrapProject: Codable, Identifiable, Equatable {
    let id: String
    let name: String
    let zones: [OnSiteBootstrapZone]
}

struct OnSiteBootstrapZone: Codable, Identifiable, Equatable {
    let id: String
    let name: String
    let latitude: Double
    let longitude: Double
    let radiusMetres: Double

    enum CodingKeys: String, CodingKey {
        case id, name, latitude, longitude
        case radiusMetres = "radius_metres"
    }
}

struct OnSiteActivationResponse: Decodable {
    let deviceToken: String

    enum CodingKeys: String, CodingKey {
        case deviceToken = "device_token"
    }
}

struct OnSitePresenceResponse: Decodable {
    let ok: Bool
}

struct OnSiteChallenge: Decodable {
    let challengeId: String
    let expiresIn: Int

    enum CodingKeys: String, CodingKey {
        case challengeId = "challenge_id"
        case expiresIn = "expires_in"
    }
}

enum OnSiteAPIError: LocalizedError {
    case invalidResponse
    case server(String)
    case unauthorized

    var errorDescription: String? {
        switch self {
        case .unauthorized:
            return "Dit apparaat is niet meer gekoppeld. Vraag een nieuwe activatiecode in Office."
        case .invalidResponse:
            return "Office gaf geen geldige reactie."
        case .server(let message):
            return message
        }
    }
}

struct OnSiteAPIClient {
    private let baseURL: URL
    private let session: URLSession

    init(baseURL: URL = OnSiteConfiguration.apiBaseURL, session: URLSession = .shared) {
        self.baseURL = baseURL
        self.session = session
    }

    func activate(activationToken: String) async throws -> OnSiteActivationResponse {
        try await post(path: "/api/onsite/v1/activate", body: ["activation_token": activationToken])
    }

    func requestCode(mobile: String) async throws -> OnSiteChallenge {
        try await post(path: "/api/onsite/v1/link/request", body: ["mobile": mobile])
    }

    func verifyCode(challengeId: String, code: String) async throws -> OnSiteVerifiedIdentity {
        try await post(path: "/api/onsite/v1/link/verify", body: [
            "challenge_id": challengeId,
            "code": code,
        ])
    }

    func bootstrap(deviceToken: String) async throws -> OnSiteBootstrap {
        try await authorizedGet(path: "/api/onsite/v1/bootstrap", deviceToken: deviceToken)
    }

    func recordPresence(event: CrewPresenceEvent, deviceToken: String) async throws {
        let formatter = ISO8601DateFormatter()
        // Reuse the event's stable UUID for idempotent retries.
        // Office requires an envelope, not a flat presence payload.
        let body: [String: Any] = [
            "event_id": event.id.uuidString,
            "event": [
                "project_id": event.projectId,
                "zone_id": event.zoneId,
                "kind": event.kind == .enteredProject ? "in" : "out",
                "occurred_at": formatter.string(from: event.occurredAt),
            ],
        ]
        let _: OnSitePresenceResponse = try await authorizedPost(
            path: "/api/onsite/v1/presence",
            deviceToken: deviceToken,
            body: body
        )
    }

    func personalWorkPackages(deviceToken: String) async throws -> [OnSiteWorkPackage] {
        let request = try workPackageRequest(deviceToken: deviceToken)
        let data = try await packageData(request, limit: 900_000)
        let result = try JSONDecoder().decode(OnSitePackageListResponse.self, from: data)
        guard result.ok, result.contract == "onsite-work-packages-v1" else { throw OnSiteAPIError.invalidResponse }
        return result.packages
    }

    func acknowledgeWorkPackage(_ package: OnSiteWorkPackage, deviceToken: String) async throws {
        var request = try workPackageRequest(deviceToken: deviceToken)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.httpBody = try JSONSerialization.data(withJSONObject: [
            "action": "acknowledge", "project_id": package.projectId,
            "wbs_node_id": package.wbsNodeId, "release_revision": package.releaseRevision
        ])
        let data = try await packageData(request, limit: 4096)
        struct Ack: Decodable { let ok: Bool; let acknowledged: Bool }
        let result = try JSONDecoder().decode(Ack.self, from: data)
        guard result.ok, result.acknowledged else { throw OnSiteAPIError.invalidResponse }
    }

    func downloadWorkPackageDocument(_ package: OnSiteWorkPackage, document: OnSitePackageDocument,
                                     deviceToken: String) async throws -> Data {
        var request = try workPackageRequest(deviceToken: deviceToken)
        guard let url = request.url, var components = URLComponents(url: url, resolvingAgainstBaseURL: false) else {
            throw OnSiteAPIError.invalidResponse
        }
        components.queryItems = [
            URLQueryItem(name: "project_id", value: package.projectId),
            URLQueryItem(name: "wbs_node_id", value: package.wbsNodeId),
            URLQueryItem(name: "release_revision", value: String(package.releaseRevision)),
            URLQueryItem(name: "document_id", value: document.id)
        ]
        request.url = components.url
        return try await packageData(request, limit: 25 * 1024 * 1024, document: true)
    }

    func submitProjectReport(_ payload: Data, deviceToken: String) async throws -> OnSiteReportReceipt {
        guard payload.count <= OnSiteReportPayload.limit else { throw OnSiteAPIError.invalidResponse }
        let event = try OnSiteReportPayload.eventId(payload)
        var request = try workPackageRequest(deviceToken: deviceToken)
        request.url = endpointURL("/api/onsite/v1/reports")
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.httpBody = payload
        let data = try await reportData(request)
        let result = try JSONDecoder().decode(OnSiteReportResponse.self, from: data)
        guard result.ok, result.contract == OnSiteReportPayload.contract, result.receipt.eventId == event else {
            throw OnSiteAPIError.invalidResponse
        }
        return result.receipt
    }

    private func officeMessageRequest(deviceToken: String, document: OnSiteOfficeAttachment? = nil, message: OnSiteOfficeMessage? = nil) throws -> URLRequest {
        var request = try workPackageRequest(deviceToken: deviceToken)
        var components = URLComponents(url: endpointURL("/api/onsite/v1/reports"), resolvingAgainstBaseURL: false)!
        var items = [URLQueryItem(name: "mailbox", value: "1")]
        if let document, let message {
            guard message.valid, document.valid, message.documents.contains(where: { $0.id == document.id }) else { throw OnSiteAPIError.invalidResponse }
            items += [URLQueryItem(name: "message_id", value: message.id), URLQueryItem(name: "document_id", value: document.id)]
        } else if document != nil || message != nil { throw OnSiteAPIError.invalidResponse }
        components.queryItems = items
        request.url = components.url
        return request
    }
    func officeMessages(deviceToken: String) async throws -> [OnSiteOfficeMessage] {
        let request = try officeMessageRequest(deviceToken: deviceToken)
        let data = try await packageData(request, limit: 900_000)
        let result = try JSONDecoder().decode(OnSiteOfficeMessagesResponse.self, from: data)
        guard result.valid else { throw OnSiteAPIError.invalidResponse }
        return result.messages
    }
    func acknowledgeOfficeMessages(_ ids: [String], action: String, deviceToken: String) async throws {
        guard !ids.isEmpty, ids.count <= 100, Set(ids).count == ids.count,
              ids.allSatisfy(OnSiteOfficeMessage.validId), ["received", "read"].contains(action) else { throw OnSiteAPIError.invalidResponse }
        var request = try officeMessageRequest(deviceToken: deviceToken)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.httpBody = try JSONSerialization.data(withJSONObject: [
            "contract": OnSiteOfficeMessagesResponse.contractName, "action": action, "message_ids": ids
        ])
        let data = try await packageData(request, limit: 16_000)
        let result = try JSONDecoder().decode(OnSiteOfficeReceiptResponse.self, from: data)
        guard result.matches(ids, action: action) else { throw OnSiteAPIError.invalidResponse }
    }
    func downloadOfficeMessageAttachment(_ message: OnSiteOfficeMessage, document: OnSiteOfficeAttachment, deviceToken: String) async throws -> Data {
        let request = try officeMessageRequest(deviceToken: deviceToken, document: document, message: message)
        let data = try await packageData(request, limit: document.byteSize, document: true)
        guard data.count == document.byteSize else { throw OnSiteAPIError.invalidResponse }
        return data
    }

    func projectReportReceipts(deviceToken: String) async throws -> [OnSiteReportReceipt] {
        var request = try workPackageRequest(deviceToken: deviceToken)
        request.url = endpointURL("/api/onsite/v1/reports")
        let data = try await reportData(request)
        let result = try JSONDecoder().decode(OnSiteReportReceiptsResponse.self, from: data)
        guard result.ok, result.contract == OnSiteReportPayload.contract, result.receipts.count <= 100 else {
            throw OnSiteAPIError.invalidResponse
        }
        return result.receipts
    }

    func transcribeReport(_ wave: Data, project: String, deviceToken: String) async throws -> OnSiteLanguageResult {
        try await employeeLanguage(["action":"report_speech","project_id":project,"audio_base64":wave.base64EncodedString()], deviceToken: deviceToken)
    }

    func translateInstruction(_ package: OnSiteWorkPackage, deviceToken: String) async throws -> OnSiteLanguageResult {
        let result = try await employeeLanguage(["action":"instruction","project_id":package.projectId,
            "wbs_node_id":package.wbsNodeId,"release_revision":package.releaseRevision], deviceToken: deviceToken)
        guard result.sourceText == package.instructions else { throw OnSiteAPIError.invalidResponse }
        return result
    }

    private func employeeLanguage(_ fields: [String: Any], deviceToken: String) async throws -> OnSiteLanguageResult {
        var request = try workPackageRequest(deviceToken: deviceToken)
        request.url = endpointURL("/api/onsite/v1/language")
        request.timeoutInterval = 100
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        var body = fields
        body["contract"] = "onsite-employee-language-v1"
        body["processing_consent"] = true
        request.httpBody = try JSONSerialization.data(withJSONObject: body, options: [.withoutEscapingSlashes])
        guard let size = request.httpBody?.count, size <= 1_300_000 else { throw OnSiteAPIError.invalidResponse }
        let data = try await reportData(request)
        let response = try JSONDecoder().decode(OnSiteLanguageResponse.self, from: data)
        guard response.ok, response.contract == "onsite-employee-language-v1", response.result.humanReviewRequired,
              ["translated","uncertain","unsupported"].contains(response.result.status) else { throw OnSiteAPIError.invalidResponse }
        return response.result
    }

    private func reportData(_ request: URLRequest) async throws -> Data {
        let (bytes, response) = try await session.bytes(for: request, delegate: OnSitePackageNoRedirect())
        guard let http = response as? HTTPURLResponse else { throw OnSiteAPIError.invalidResponse }
        guard [200, 201].contains(http.statusCode) else { throw OnSiteReportHTTPFailure(status: http.statusCode) }
        guard http.mimeType == "application/json", http.expectedContentLength <= 200_000 else { throw OnSiteAPIError.invalidResponse }
        var data = Data()
        for try await byte in bytes {
            guard data.count < 200_000 else { throw OnSiteAPIError.invalidResponse }
            data.append(byte)
        }
        return data
    }

    private func workPackageRequest(deviceToken: String) throws -> URLRequest {
        // Do not send new employee data to an old or production host.
        guard OnSiteConfiguration.isOfficeTest, baseURL.scheme == "https", baseURL.host == "office-test.brebobv.nl",
              baseURL.user == nil, baseURL.password == nil, baseURL.port == nil || baseURL.port == 443,
              baseURL.path.trimmingCharacters(in: CharacterSet(charactersIn: "/")) == "office-test" else {
            throw OnSiteAPIError.server("Werkpakketten zijn alleen beschikbaar op Office-test.")
        }
        var request = URLRequest(url: endpointURL("/api/onsite/v1/work-packages"),
                                 cachePolicy: .reloadIgnoringLocalCacheData, timeoutInterval: 30)
        request.setValue("Bearer \(deviceToken)", forHTTPHeaderField: "Authorization")
        return request
    }

    private func packageData(_ request: URLRequest, limit: Int, document: Bool = false) async throws -> Data {
        let (bytes, response) = try await session.bytes(for: request, delegate: OnSitePackageNoRedirect())
        guard let http = response as? HTTPURLResponse else { throw OnSiteAPIError.invalidResponse }
        if http.statusCode == 401 { throw OnSiteAPIError.unauthorized }
        guard http.statusCode == 200,
              http.expectedContentLength < 0 || http.expectedContentLength <= Int64(limit),
              http.mimeType == (document ? "application/octet-stream" : "application/json") else {
            throw OnSiteAPIError.invalidResponse
        }
        var data = Data()
        for try await byte in bytes {
            guard data.count < limit else { throw OnSiteAPIError.invalidResponse }
            data.append(byte)
        }
        return data
    }

    private func endpointURL(_ path: String) -> URL {
        // Preserve a configured /office-test prefix while keeping API paths stable.
        let prefix = baseURL.path.trimmingCharacters(in: CharacterSet(charactersIn: "/"))
        let suffix = path.trimmingCharacters(in: CharacterSet(charactersIn: "/"))
        var components = URLComponents(url: baseURL, resolvingAgainstBaseURL: false)!
        components.path = "/" + (prefix.isEmpty ? suffix : prefix + "/" + suffix)
        components.query = nil
        components.fragment = nil
        return components.url!
    }

    private func authorizedGet<T: Decodable>(path: String, deviceToken: String) async throws -> T {
        let url = endpointURL(path)
        var request = URLRequest(url: url)
        request.httpMethod = "GET"
        request.setValue("Bearer \(deviceToken)", forHTTPHeaderField: "Authorization")
        return try await execute(request)
    }

    private func authorizedPost<T: Decodable>(
        path: String,
        deviceToken: String,
        body: [String: Any]
    ) async throws -> T {
        let url = endpointURL(path)
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.setValue("Bearer \(deviceToken)", forHTTPHeaderField: "Authorization")
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.httpBody = try JSONSerialization.data(withJSONObject: body)
        return try await execute(request)
    }

    private func execute<T: Decodable>(_ request: URLRequest) async throws -> T {
        let (data, response) = try await session.data(for: request)
        guard let http = response as? HTTPURLResponse else {
            throw OnSiteAPIError.invalidResponse
        }
        if http.statusCode == 401 { throw OnSiteAPIError.unauthorized }
        guard 200..<300 ~= http.statusCode else {
            let payload = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any]
            let error = payload?["error"] as? String ?? "request_failed"
            throw OnSiteAPIError.server(error)
        }
        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        return try decoder.decode(T.self, from: data)
    }

    private func post<T: Decodable>(path: String, body: [String: String]) async throws -> T {
        let url = endpointURL(path)
        var request = URLRequest(url: url)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.httpBody = try JSONSerialization.data(withJSONObject: body)

        let (data, response) = try await session.data(for: request)
        guard let http = response as? HTTPURLResponse else {
            throw OnSiteAPIError.invalidResponse
        }

        if path == "/api/onsite/v1/activate" {
            // An invitation rejection is not the revocation of a device credential.
            if http.statusCode == 401 {
                throw OnSiteAPIError.server("Office heeft de activatiecode geweigerd. Gebruik de nieuwste, nog geldige uitnodiging.")
            }
            if http.statusCode == 400 {
                throw OnSiteAPIError.server("De activatiecode is ongeldig. Kopieer de volledige persoonlijke uitnodiging.")
            }
        }
        if http.statusCode == 401 { throw OnSiteAPIError.unauthorized }
        guard 200..<300 ~= http.statusCode else {
            let payload = (try? JSONSerialization.jsonObject(with: data)) as? [String: Any]
            let error = payload?["error"] as? String ?? "verification_failed"
            throw OnSiteAPIError.server(error)
        }

        return try JSONDecoder().decode(T.self, from: data)
    }
}

enum OnSiteConfiguration {
    static var isOfficeTest: Bool {
        (Bundle.main.object(forInfoDictionaryKey: "OnSiteEnvironment") as? String) == "office-test"
    }

    static var apiBaseURL: URL {
        if let configured = Bundle.main.object(forInfoDictionaryKey: "OnSiteAPIBaseURL") as? String,
           let url = URL(string: configured) {
            return url
        }
        return URL(string: "https://sboffice.brebobv.nl")!
    }
}


private final class OnSitePackageNoRedirect: NSObject, URLSessionTaskDelegate {
    func urlSession(_ session: URLSession, task: URLSessionTask,
                    willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest,
                    completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}


struct OnSiteLanguageResponse: Decodable {
    let ok: Bool
    let contract: String
    let result: OnSiteLanguageResult
}
struct OnSiteLanguageResult: Decodable {
    let sourceText: String?
    let detectedLanguages: [String]
    let targetLanguage: String
    let translatedText: String?
    let status: String
    let humanReviewRequired: Bool
    enum CodingKeys: String, CodingKey {
        case sourceText = "source_text", detectedLanguages = "detected_languages", targetLanguage = "target_language"
        case translatedText = "translated_text", status, humanReviewRequired = "human_review_required"
    }
}
