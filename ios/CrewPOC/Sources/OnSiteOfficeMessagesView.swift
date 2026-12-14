import SwiftUI
import PDFKit
import UIKit
import AVFoundation

struct OnSiteOfficeAttachment: Decodable, Identifiable {
    let id: String
    let title: String
    let mimeType: String
    let byteSize: Int
    enum CodingKeys: String, CodingKey {
        case id, title
        case mimeType = "mime_type", byteSize = "byte_size"
    }
    var valid: Bool {
        id.range(of: "^[1-9][0-9]{0,18}$", options: .regularExpression) != nil &&
        byteSize > 0 && byteSize <= 25 * 1024 * 1024 &&
        ["application/pdf", "image/jpeg", "image/png", "audio/wav"].contains(mimeType) &&
        (mimeType != "audio/wav" || byteSize <= 960044)
    }
}
struct OnSiteOfficeMessage: Decodable, Identifiable {
    let messageId: String
    let projectId: String
    let projectTitle: String
    let sender: String
    let replyEventId: String?
    let body: String
    let sentAt: String
    let receivedAt: String?
    let readAt: String?
    let documents: [OnSiteOfficeAttachment]
    var id: String { messageId }
    enum CodingKeys: String, CodingKey {
        case messageId = "message_id", projectId = "project_id", projectTitle = "project_title"
        case sender, body, documents
        case replyEventId = "reply_event_id", sentAt = "sent_at", receivedAt = "received_at", readAt = "read_at"
    }
    static func validId(_ id: String) -> Bool {
        id.range(of: "^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$", options: .regularExpression) != nil
    }
    var valid: Bool {
        Self.validId(messageId) &&
        projectId.range(of: "^[1-9][0-9]{0,18}$", options: .regularExpression) != nil &&
        (replyEventId.map(Self.validId) ?? true) &&
        body.utf8.count <= 4000 && documents.count <= 5 && documents.allSatisfy(\.valid) &&
        Set(documents.map(\.id)).count == documents.count &&
        (readAt == nil || receivedAt != nil)
    }
}
struct OnSiteOfficeMessagesResponse: Decodable {
    static let contractName = "onsite-office-messages-v1"
    let ok: Bool
    let contract: String
    let messages: [OnSiteOfficeMessage]
    var valid: Bool {
        ok && contract == Self.contractName && messages.count <= 100 &&
        Set(messages.map(\.id)).count == messages.count && messages.allSatisfy(\.valid)
    }
}
struct OnSiteOfficeReceiptResponse: Decodable {
    let ok: Bool
    let contract: String
    let action: String
    let messageIds: [String]
    enum CodingKeys: String, CodingKey {
        case ok, contract, action
        case messageIds = "message_ids"
    }
    func matches(_ ids: [String], action expected: String) -> Bool {
        ok && contract == OnSiteOfficeMessagesResponse.contractName && action == expected &&
        messageIds.count == ids.count && Set(messageIds) == Set(ids)
    }
}

/// No persistent inbox cache; the current device and project grants are rechecked
/// for every list, receipt and attachment. Explicit reading is never inferred.
struct OnSiteOfficeMessagesView: View {
    @Environment(\.scenePhase) private var scenePhase
    @State private var messages: [OnSiteOfficeMessage] = []
    @State private var confirmedRead: Set<String> = []
    @State private var generation = UUID()
    @State private var error: String?
    @State private var loading = false
    @State private var busy = false
    @State private var active = false
    @State private var preview: OfficeMessagePreview?
    private let client = OnSiteAPIClient()

    var body: some View {
        List {
            Section {
                Button("Vernieuwen") { Task { await load() } }.disabled(loading || busy)
                if loading { ProgressView("Berichten ophalen") }
                if let error { Text(error).foregroundStyle(.secondary) }
                if !loading && messages.isEmpty && error == nil { Text("Geen persoonlijke berichten.") }
            } footer: {
                Text("Maximaal 100 berichten, ongelezen eerst. Een leesbevestiging is geen goedkeuring van werk of uren.")
            }
            ForEach(messages) { message in
                Section {
                    Text(message.sender).font(.caption).foregroundStyle(.secondary)
                    Text(message.sentAt + " UTC").font(.caption)
                    if message.replyEventId != nil { Label("Antwoord op jouw melding", systemImage: "arrowshape.turn.up.left") }
                    if !message.body.isEmpty { Text(message.body) }
                    ForEach(message.documents) { document in
                        Button {
                            Task { await open(document, message: message) }
                        } label: { Label(document.title, systemImage: document.mimeType == "audio/wav" ? "waveform" : "doc") }
                        .disabled(loading || busy)
                    }
                    if message.readAt != nil || confirmedRead.contains(message.id) {
                        Label("Gelezen", systemImage: "checkmark.circle.fill").foregroundStyle(.green)
                    } else {
                        Button("Ik heb dit gelezen") { Task { await markRead(message) } }.disabled(loading || busy)
                    }
                } header: {
                    Text(message.projectTitle)
                }
            }
        }
        .navigationTitle("Ontvangen berichten")
        .refreshable { await load() }
        .task { active = true; await load() }
        .onChange(of: scenePhase) { _, phase in
            if phase == .background { active = false; invalidate() }
            if phase == .active { active = true; Task { await load() } }
        }
        .onDisappear { active = false; invalidate() }
        .sheet(item: $preview) { item in
            NavigationStack {
                OfficeMessagePreviewView(item: item)
                    .navigationTitle(item.title)
                    .navigationBarTitleDisplayMode(.inline)
                    .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Sluiten") { preview = nil } } }
            }
        }
        .accessibilityIdentifier("onsite.office-messages")
    }

    @MainActor private func invalidate() {
        generation = UUID(); messages = []; confirmedRead = []; preview = nil
        loading = false; busy = false; error = nil
    }
    @MainActor private func current(_ request: UUID, _ token: String) -> Bool {
        active && generation == request && OnSiteSecureStore.deviceToken() == token
    }
    @MainActor private func load() async {
        guard active && !busy else { return }
        invalidate()
        guard let token = OnSiteSecureStore.deviceToken() else { self.error = "Toestel niet gekoppeld."; return }
        let request = generation
        loading = true
        do {
            let result = try await client.officeMessages(deviceToken: token)
            guard !Task.isCancelled, current(request, token) else { return }
            messages = result
            let pending = result.filter { $0.receivedAt == nil }.map(\.id)
            if !pending.isEmpty {
                do { try await client.acknowledgeOfficeMessages(pending, action: "received", deviceToken: token) }
                catch { if current(request, token) { self.error = "Berichten opgehaald, ontvangst nog niet bevestigd. Vernieuw om opnieuw te proberen." } }
            }
            if current(request, token) { loading = false }
        } catch {
            if current(request, token) { loading = false; self.error = "Ontvangen berichten niet beschikbaar. Controleer de Office-test-vrijgave en verbinding." }
        }
    }
    @MainActor private func markRead(_ message: OnSiteOfficeMessage) async {
        guard active, !loading, !busy, let token = OnSiteSecureStore.deviceToken() else { return }
        let request = generation
        busy = true; error = nil
        do {
            try await client.acknowledgeOfficeMessages([message.id], action: "read", deviceToken: token)
            if current(request, token) { confirmedRead.insert(message.id); busy = false }
        } catch { if current(request, token) { busy = false; self.error = "Leesbevestiging niet verzonden. Probeer opnieuw." } }
    }
    @MainActor private func open(_ document: OnSiteOfficeAttachment, message: OnSiteOfficeMessage) async {
        guard active, !loading, !busy, let token = OnSiteSecureStore.deviceToken() else { return }
        let request = generation
        busy = true; error = nil
        do {
            let data = try await client.downloadOfficeMessageAttachment(message, document: document, deviceToken: token)
            if current(request, token) { preview = OfficeMessagePreview(title: document.title, mime: document.mimeType, data: data); busy = false }
        } catch { if current(request, token) { busy = false; self.error = "Bijlage niet beschikbaar. Vernieuw de vrijgave." } }
    }
}

private struct OfficeMessagePreview: Identifiable {
    let id = UUID()
    let title: String
    let mime: String
    let data: Data
}
private struct OfficeMessagePreviewView: View {
    let item: OfficeMessagePreview
    @State private var player: AVAudioPlayer?
    @State private var error: String?
    var body: some View {
        Group {
            if item.mime == "application/pdf", let document = PDFDocument(data: item.data) {
                OfficeMessagePDFView(document: document)
            } else if ["image/jpeg", "image/png"].contains(item.mime), let image = UIImage(data: item.data) {
                ScrollView { Image(uiImage: image).resizable().scaledToFit() }
            } else if item.mime == "audio/wav" {
                VStack(spacing: 16) {
                    Button("Spraakbericht afspelen") {
                        do {
                            player?.stop()
                            let audio = try AVAudioPlayer(data: item.data)
                            player = audio
                            if !audio.play() { self.error = "Afspelen niet gelukt." }
                        } catch { self.error = "Afspelen niet gelukt." }
                    }
                    Button("Stop") { player?.stop() }
                    if let error { Text(error) }
                }
            } else { Text("Bijlage kan niet worden weergegeven.") }
        }
        .onDisappear { player?.stop(); player = nil }
    }
}
private struct OfficeMessagePDFView: UIViewRepresentable {
    let document: PDFDocument
    func makeUIView(context: Context) -> PDFView {
        let view = PDFView()
        view.autoScales = true; view.document = document
        return view
    }
    func updateUIView(_ uiView: PDFView, context: Context) { uiView.document = document }
}
