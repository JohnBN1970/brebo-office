import SwiftUI
import PDFKit
import UIKit
import AVFoundation
import ImageIO

struct OnSiteOfficeAttachment: Decodable, Identifiable {
    let id: String
    let title: String
    let mimeType: String
    let byteSize: Int
    enum CodingKeys: String, CodingKey {
        case id, title
        case mimeType = "mime_type", byteSize = "byte_size"
    }
    var isPhoto: Bool { ["image/jpeg", "image/png"].contains(mimeType) }
    var valid: Bool {
        id.range(of: "^[1-9][0-9]{0,18}$", options: .regularExpression) != nil &&
        byteSize > 0 && byteSize <= 25 * 1024 * 1024 &&
        ["application/pdf", "image/jpeg", "image/png", "audio/wav"].contains(mimeType) &&
        (mimeType != "audio/wav" || byteSize <= 960044)
    }
}
struct OnSiteAutomaticMessageTranslation: Decodable {
    let status: String
    let language: String
    let text: String?
    var usableText: String? {
        guard status == "translated",
              language.range(of: "^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$", options: .regularExpression) != nil,
              language.utf8.count <= 8,
              let text, !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty,
              text.utf8.count <= 4000 else { return nil }
        return text
    }
}
struct OnSiteOfficeMessage: Decodable, Identifiable {
    let messageId: String
    let projectId: String
    let projectTitle: String
    let sender: String
    let replyEventId: String?
    let body: String
    let automaticTranslation: OnSiteAutomaticMessageTranslation?
    var displayBody: String { automaticTranslation?.usableText ?? body }
    let sentAt: String
    let receivedAt: String?
    let readAt: String?
    let documents: [OnSiteOfficeAttachment]
    var id: String { messageId }
    enum CodingKeys: String, CodingKey {
        case messageId = "message_id", projectId = "project_id", projectTitle = "project_title"
        case sender, body, documents
        case automaticTranslation = "automatic_translation"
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
    @State private var album: OfficeMessageAlbum?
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
                    if !message.displayBody.isEmpty { Text(message.displayBody) }
                    if message.automaticTranslation?.usableText != nil {
                        Text("Automatisch vertaald · AI-voorstel").font(.caption).foregroundStyle(.secondary)
                        DisclosureGroup("Origineel") { Text(message.body) }
                        Text("Controleer het origineel bij maten en veiligheidsinstructies.").font(.caption).foregroundStyle(.secondary)
                    } else if let translation = message.automaticTranslation {
                        Text(translation.status == "pending" ? "Vertaling wordt voorbereid." : "Vertaling niet beschikbaar; origineel getoond.").font(.caption).foregroundStyle(.secondary)
                    }
                    let photos = message.documents.filter(\.isPhoto)
                    if !photos.isEmpty {
                        LazyVGrid(columns: [GridItem(.adaptive(minimum: 110), spacing: 8)], spacing: 8) {
                            ForEach(photos) { photo in
                                Button {
                                    album = OfficeMessageAlbum(message: message, photos: photos, selected: photo.id)
                                } label: {
                                    OfficeMessagePhotoTile(message: message, photo: photo, generation: generation)
                                }
                                .buttonStyle(.plain)
                                .accessibilityLabel("Open foto " + photo.title)
                            }
                        }
                    }
                    ForEach(message.documents.filter { !$0.isPhoto }) { document in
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
        .sheet(item: $album) { item in
            OfficeMessageAlbumView(album: item, generation: generation)
        }
        .accessibilityIdentifier("onsite.office-messages")
    }

    @MainActor private func invalidate() {
        generation = UUID(); messages = []; confirmedRead = []; preview = nil; album = nil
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
                OfficeZoomablePhoto(image: image)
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

private struct OfficeMessageAlbum: Identifiable {
    let message: OnSiteOfficeMessage
    let photos: [OnSiteOfficeAttachment]
    let selected: String
    var id: String { message.id }
}

private func officePhoto(_ data: Data, maximum: Int) -> UIImage? {
    guard let source = CGImageSourceCreateWithData(data as CFData, [kCGImageSourceShouldCache: false] as CFDictionary),
          let image = CGImageSourceCreateThumbnailAtIndex(source, 0, [
              kCGImageSourceCreateThumbnailFromImageAlways: true,
              kCGImageSourceCreateThumbnailWithTransform: true,
              kCGImageSourceThumbnailMaxPixelSize: maximum
          ] as CFDictionary) else { return nil }
    return UIImage(cgImage: image)
}

/// Private in-memory image; each request uses the current device grant.
private struct OfficeMessagePhotoTile: View {
    let message: OnSiteOfficeMessage
    let photo: OnSiteOfficeAttachment
    let generation: UUID
    @Environment(\.scenePhase) private var scenePhase
    @State private var image: UIImage?
    @State private var failed = false
    var body: some View {
        VStack {
            Group {
                if let image { Image(uiImage: image).resizable().scaledToFit() }
                else if failed { Label("Foto niet beschikbaar", systemImage: "photo").font(.caption) }
                else { ProgressView() }
            }
            .frame(height: 110)
            Text(photo.title).font(.caption).lineLimit(1)
        }
        .frame(maxWidth: .infinity)
        .task(id: generation) {
            image = nil; failed = false
            guard let token = OnSiteSecureStore.deviceToken() else { failed = true; return }
            do {
                let data = try await OnSiteAPIClient().downloadOfficeMessageAttachment(message, document: photo, deviceToken: token)
                guard !Task.isCancelled, OnSiteSecureStore.deviceToken() == token, scenePhase == .active else { return }
                image = officePhoto(data, maximum: 480); failed = image == nil
            } catch {
                if !Task.isCancelled && OnSiteSecureStore.deviceToken() == token && scenePhase == .active { failed = true }
            }
        }
        .onDisappear { image = nil }
        .onChange(of: scenePhase) { _, phase in if phase != .active { image = nil } }
    }
}

private struct OfficeMessageAlbumView: View {
    let album: OfficeMessageAlbum
    let generation: UUID
    @Environment(\.dismiss) private var dismiss
    @Environment(\.scenePhase) private var scenePhase
    @State private var selected: String
    @State private var image: UIImage?
    @State private var failed = false
    init(album: OfficeMessageAlbum, generation: UUID) {
        self.album = album; self.generation = generation
        _selected = State(initialValue: album.selected)
    }
    var body: some View {
        NavigationStack {
            VStack {
                if let image { OfficeZoomablePhoto(image: image, previous: index > 0 ? { move(-1) } : nil,
                                                     next: index + 1 < album.photos.count ? { move(1) } : nil).id(selected) }
                else if failed { ContentUnavailableView("Foto niet beschikbaar", systemImage: "photo") }
                else { ProgressView("Foto ophalen").frame(maxHeight: .infinity) }
                HStack {
                    Button { move(-1) } label: { Label("Vorige", systemImage: "chevron.left") }
                        .disabled(index == 0)
                    Spacer()
                    Text("\(index + 1) / \(album.photos.count)").monospacedDigit()
                    Spacer()
                    Button { move(1) } label: { Label("Volgende", systemImage: "chevron.right") }
                        .disabled(index + 1 >= album.photos.count)
                }.padding()
            }
            .navigationTitle(album.photos[index].title)
            .navigationBarTitleDisplayMode(.inline)
            .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Sluiten") { dismiss() } } }
            .task(id: selected) { await load(selected) }
        }
        .onChange(of: scenePhase) { _, phase in if phase != .active { image = nil; dismiss() } }
        .onDisappear { image = nil }
    }
    private var index: Int { album.photos.firstIndex { $0.id == selected } ?? 0 }
    private func move(_ step: Int) {
        let next = index + step
        guard album.photos.indices.contains(next) else { return }
        image = nil; failed = false; selected = album.photos[next].id
    }
    @MainActor private func load(_ id: String) async {
        image = nil; failed = false
        guard let photo = album.photos.first(where: { $0.id == id }),
              let token = OnSiteSecureStore.deviceToken() else { failed = true; return }
        do {
            let data = try await OnSiteAPIClient().downloadOfficeMessageAttachment(album.message, document: photo, deviceToken: token)
            guard !Task.isCancelled, selected == id, OnSiteSecureStore.deviceToken() == token, scenePhase == .active else { return }
            image = officePhoto(data, maximum: 4096); failed = image == nil
        } catch {
            if !Task.isCancelled && selected == id && OnSiteSecureStore.deviceToken() == token && scenePhase == .active { failed = true }
        }
    }
}

private struct OfficeZoomablePhoto: UIViewRepresentable {
    let image: UIImage
    var previous: (() -> Void)? = nil
    var next: (() -> Void)? = nil
    func makeCoordinator() -> Coordinator { Coordinator() }
    func makeUIView(context: Context) -> UIScrollView {
        let scroll = UIScrollView()
        scroll.minimumZoomScale = 1; scroll.maximumZoomScale = 6
        scroll.delegate = context.coordinator
        scroll.backgroundColor = .black
        context.coordinator.scroll = scroll
        context.coordinator.previous = previous
        context.coordinator.next = next
        for direction in [UISwipeGestureRecognizer.Direction.left, .right] {
            let swipe = UISwipeGestureRecognizer(target: context.coordinator, action: #selector(Coordinator.swipe(_:)))
            swipe.direction = direction
            swipe.delegate = context.coordinator
            scroll.addGestureRecognizer(swipe)
            scroll.panGestureRecognizer.require(toFail: swipe)
        }
        let photo = context.coordinator.photo
        photo.contentMode = .scaleAspectFit
        photo.image = image
        photo.translatesAutoresizingMaskIntoConstraints = false
        scroll.addSubview(photo)
        NSLayoutConstraint.activate([
            photo.leadingAnchor.constraint(equalTo: scroll.contentLayoutGuide.leadingAnchor),
            photo.trailingAnchor.constraint(equalTo: scroll.contentLayoutGuide.trailingAnchor),
            photo.topAnchor.constraint(equalTo: scroll.contentLayoutGuide.topAnchor),
            photo.bottomAnchor.constraint(equalTo: scroll.contentLayoutGuide.bottomAnchor),
            photo.widthAnchor.constraint(equalTo: scroll.frameLayoutGuide.widthAnchor),
            photo.heightAnchor.constraint(equalTo: scroll.frameLayoutGuide.heightAnchor)
        ])
        return scroll
    }
    func updateUIView(_ scroll: UIScrollView, context: Context) {
        context.coordinator.previous = previous
        context.coordinator.next = next
        if context.coordinator.photo.image !== image {
            scroll.setZoomScale(1, animated: false)
            context.coordinator.photo.image = image
        }
    }
    final class Coordinator: NSObject, UIScrollViewDelegate, UIGestureRecognizerDelegate {
        let photo = UIImageView()
        weak var scroll: UIScrollView?
        var previous: (() -> Void)?
        var next: (() -> Void)?
        func viewForZooming(in scrollView: UIScrollView) -> UIView? { photo }
        func gestureRecognizerShouldBegin(_ gestureRecognizer: UIGestureRecognizer) -> Bool {
            guard let scroll, scroll.zoomScale <= 1.01, let swipe = gestureRecognizer as? UISwipeGestureRecognizer else { return false }
            return swipe.direction == .left ? next != nil : previous != nil
        }
        @objc func swipe(_ recognizer: UISwipeGestureRecognizer) {
            guard let scroll, scroll.zoomScale <= 1.01 else { return }
            if recognizer.direction == .left { next?() } else { previous?() }
        }
    }
}
