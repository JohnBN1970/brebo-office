import Foundation
import CryptoKit

/// Language is Office-owned and transported as a BCP-47 language tag.
struct OnSiteLanguage: RawRepresentable, Codable, Equatable, Hashable {
    let rawValue: String

    init?(rawValue: String) {
        let normalized = rawValue.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !normalized.isEmpty else { return nil }
        self.rawValue = normalized
    }

    static let dutch = OnSiteLanguage(rawValue: "nl")!

    static func bootstrap(from preferredLanguages: [String] = Locale.preferredLanguages) -> OnSiteLanguage {
        guard let preferred = preferredLanguages.first,
              let language = OnSiteLanguage(rawValue: preferred) else {
            return .dutch
        }
        return language
    }
}

/// Parse only the exact Office-test invitation contract; never navigate to pasted URLs.
enum OnSiteTestActivationLink {
    static func token(from input: String) -> String? {
        let value = input.trimmingCharacters(in: .whitespacesAndNewlines)
        func valid(_ token: String) -> String? {
            guard token.utf8.count == 43,
                  token.utf8.allSatisfy({ (65...90).contains($0) || (97...122).contains($0) ||
                      (48...57).contains($0) || $0 == 45 || $0 == 95 }) else { return nil }
            return token
        }
        if let token = valid(value) { return token }
        guard let url = URLComponents(string: value),
              url.user == nil, url.password == nil, url.port == nil else { return nil }
        if url.scheme?.lowercased() == "brebo-onsite", url.host?.lowercased() == "activate",
           (url.path.isEmpty || url.path == "/"), url.fragment == nil,
           let items = url.queryItems, items.count == 1, items[0].name == "token",
           let token = items[0].value {
            return valid(token)
        }
        if url.scheme?.lowercased() == "https",
           url.host?.lowercased() == "office-test.brebobv.nl",
           url.path == "/office-test/inzet/onsite/activatie-uitgeven", url.query == nil,
           let fragment = url.fragment, fragment.hasPrefix("activation=") {
            return valid(String(fragment.dropFirst("activation=".count)))
        }
        return nil
    }

    /// Keep a pending invitation reachable if startup bootstrap changes the visible screen.
    static func needsReplacementConfirmation(input: String, state: OnSiteLinkState, submitting: Bool) -> Bool {
        guard !submitting, case .linked = state else { return false }
        return token(from: input) != nil
    }
}

enum OnSiteLinkState: Equatable {
    case unlinked
    case requestingCode
    case codeSent(phoneNumber: String, challengeId: String)
    case verifying(phoneNumber: String, challengeId: String)
    case linked(employeeId: String, displayName: String, language: OnSiteLanguage)
}

@MainActor
final class OnSiteIdentityStore: ObservableObject {
    @Published private(set) var state: OnSiteLinkState = .unlinked
    @Published private(set) var language: OnSiteLanguage = .bootstrap()
    @Published private(set) var errorMessage: String?
    @Published private(set) var assignedProjects: [OnSiteBootstrapProject] = []
    @Published private(set) var officeApprovals: [UUID: Date]?

    private let apiClient: OnSiteAPIClient
    private let defaults: UserDefaults
    private let deviceToken: () -> String?
    private let clearDeviceToken: () -> Void
    @Published private(set) var activationInProgress = false
    private var redeemedActivationToken: String?
    private var refreshingTokens = Set<String>()
    private var linkedCredentialKey: String?
    private var cacheKey: String { Self.bootstrapCacheKey(for: deviceToken() ?? "unlinked") }
    static func bootstrapCacheKey(for token: String) -> String {
        let digest = SHA256.hash(data: Data(token.utf8)).map { String(format: "%02x", $0) }.joined()
        return "brebo.onsite.bootstrap.v2." + digest
    }

    init(apiClient: OnSiteAPIClient = OnSiteAPIClient(), defaults: UserDefaults = .standard,
         deviceToken: @escaping () -> String? = OnSiteSecureStore.deviceToken,
         clearDeviceToken: @escaping () -> Void = OnSiteSecureStore.clear) {
        self.apiClient = apiClient
        self.defaults = defaults
        self.deviceToken = deviceToken
        self.clearDeviceToken = clearDeviceToken
        restoreCachedIdentity()
    }

    func restoreCachedIdentity() {
        guard let token = deviceToken() else { return }
        let credentialKey = Self.bootstrapCacheKey(for: token)
        if let linkedCredentialKey, linkedCredentialKey != credentialKey {
            assignedProjects = []
            officeApprovals = nil
            state = .unlinked
            self.linkedCredentialKey = nil
        }
        guard
              let data = defaults.data(forKey: cacheKey),
              let bootstrap = try? JSONDecoder().decode(OnSiteBootstrap.self, from: data) else { return }
        apply(bootstrap)
    }

    private func apply(_ bootstrap: OnSiteBootstrap) {
        linkedCredentialKey = cacheKey
        let officeLanguage = OnSiteLanguage(rawValue: bootstrap.employee.language) ?? .dutch
        if case let .linked(employeeId, _, _) = state, employeeId != bootstrap.employee.id {
            officeApprovals = nil
        }
        // Bind the per-employee queue before publishing this employee's approvals.
        state = .linked(employeeId: bootstrap.employee.id,
                        displayName: bootstrap.employee.displayName, language: officeLanguage)
        language = officeLanguage
        assignedProjects = bootstrap.projects
        // Nil means the Office endpoint has not provided an authoritative snapshot.
        // Do not treat an omitted field as a revocation or as approval.
        if let approvals = bootstrap.approvedEvents {
            var verified: [UUID: Date] = [:]
            for (key, value) in approvals {
                guard let id = UUID(uuidString: key), value <= Date() else { continue }
                verified[id] = value
            }
            officeApprovals = verified
        }
        state = .linked(employeeId: bootstrap.employee.id,
                        displayName: bootstrap.employee.displayName, language: officeLanguage)
    }

    @discardableResult
    func activate(activationToken: String) async -> Bool {
        let token = activationToken.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !token.isEmpty, !activationInProgress else { return false }
        activationInProgress = true
        defer { activationInProgress = false }
        if redeemedActivationToken == token, deviceToken() != nil {
            await refreshBootstrap()
            if case .linked = state { return true }
            return false
        }

        errorMessage = nil
        do {
            let activated = try await apiClient.activate(activationToken: token)
            try OnSiteSecureStore.saveDeviceToken(activated.deviceToken)
            defaults.removeObject(forKey: cacheKey)
            assignedProjects = []
            officeApprovals = nil
            linkedCredentialKey = nil
            state = .unlinked
            redeemedActivationToken = token
            await refreshBootstrap()
            if case .linked = state { return true }
            return false
        } catch {
            errorMessage = error.localizedDescription
            return false
        }
    }

    func requestCode(phoneNumber: String) async {
        let normalized = phoneNumber.filter { $0.isNumber || $0 == "+" }
        guard normalized.count >= 8 else {
            errorMessage = "Controleer het mobiele nummer."
            return
        }

        state = .requestingCode
        errorMessage = nil

        do {
            let challenge = try await apiClient.requestCode(mobile: normalized)
            state = .codeSent(phoneNumber: normalized, challengeId: challenge.challengeId)
        } catch {
            state = .unlinked
            errorMessage = error.localizedDescription
        }
    }

    func verifyCode(phoneNumber: String, challengeId: String, code: String) async {
        guard code.filter({ $0.isNumber }).count == 6 else {
            errorMessage = "Vul de 6-cijferige verificatiecode in."
            return
        }

        state = .verifying(phoneNumber: phoneNumber, challengeId: challengeId)
        errorMessage = nil

        do {
            let verified = try await apiClient.verifyCode(challengeId: challengeId, code: code)
            try OnSiteSecureStore.saveDeviceToken(verified.deviceToken)
            linkedCredentialKey = cacheKey
            let officeLanguage = OnSiteLanguage(rawValue: verified.language) ?? .dutch
            language = officeLanguage
            state = .linked(
                employeeId: verified.employeeId,
                displayName: verified.displayName,
                language: officeLanguage
            )
            await refreshBootstrap()
        } catch {
            state = .codeSent(phoneNumber: phoneNumber, challengeId: challengeId)
            errorMessage = error.localizedDescription
        }
    }

    func restoreLinkedDevice() async {
        restoreCachedIdentity()
        await refreshBootstrap()
    }

    func refreshBootstrap() async {
        // A refresh for an old credential must not block bootstrap for a new one.
        guard let token = deviceToken(), refreshingTokens.insert(token).inserted else { return }
        defer { refreshingTokens.remove(token) }
        do {
            let bootstrap = try await apiClient.bootstrap(deviceToken: token)
            // Do not apply an old request after reset or a new activation.
            guard token == deviceToken() else { return }
            if let data = try? JSONEncoder().encode(bootstrap) {
                defaults.set(data, forKey: cacheKey)
            }
            apply(bootstrap)
            errorMessage = nil
        } catch OnSiteAPIError.unauthorized {
            guard token == deviceToken() else { return }
            reset()
            errorMessage = "Dit apparaat is niet meer gekoppeld."
        } catch {
            // Preserve cached identity and zones on network/server failures.
            guard token == deviceToken() else { return }
            errorMessage = error.localizedDescription
        }
    }

    func reset() {
        defaults.removeObject(forKey: cacheKey)
        clearDeviceToken()
        assignedProjects = []
        officeApprovals = nil
        linkedCredentialKey = nil
        state = .unlinked
        language = .bootstrap()
        redeemedActivationToken = nil
        errorMessage = nil
    }
}
