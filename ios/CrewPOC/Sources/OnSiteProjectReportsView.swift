import SwiftUI
import UIKit
import CryptoKit
import UniformTypeIdentifiers
import PhotosUI
import ImageIO

struct OnSiteReportReceipt: Codable, Identifiable {
    let eventId: String
    let receivedAt: String
    let duplicate: Bool?
    let reviewedAt: String?
    let kind: String?
    var id: String { eventId }
    enum CodingKeys: String, CodingKey {
        case eventId = "event_id", receivedAt = "received_at", reviewedAt = "reviewed_at", duplicate, kind
    }
}
struct OnSiteReportResponse: Decodable {
    let ok: Bool
    let contract: String
    let receipt: OnSiteReportReceipt
}
struct OnSiteReportReceiptsResponse: Decodable {
    let ok: Bool
    let contract: String
    let receipts: [OnSiteReportReceipt]
}

enum OnSiteReportKind: String, CaseIterable, Identifiable {
    case progress, question, defect, safety, materialRequest = "material_request", ready
    var id: String { rawValue }
    var title: String {
        switch self {
        case .progress: return "Voortgang"
        case .question: return "Vraag"
        case .defect: return "Gebrek"
        case .safety: return "Veiligheidsmelding"
        case .materialRequest: return "Materiaalaanvraag"
        case .ready: return "Gereedmelding"
        }
    }
}

struct OnSiteReportMaterial {
    var material = ""
    var quantity = ""
    var unit = ""
    var neededOn = Date()
    var location = ""
    func dictionary() throws -> [String: String] {
        let q = quantity.replacingOccurrences(of: ",", with: ".").trimmingCharacters(in: .whitespaces)
        guard q.range(of: #"^(?:0|[1-9][0-9]{0,6})(?:\.[0-9]{1,3})?$"#, options: .regularExpression) != nil,
              let value = Decimal(string: q, locale: Locale(identifier: "en_US_POSIX")), value > 0 else {
            throw OnSiteAPIError.server("Vul een positieve hoeveelheid in, met maximaal drie decimalen.")
        }
        let formatter = DateFormatter()
        formatter.calendar = Calendar(identifier: .gregorian)
        formatter.locale = Locale(identifier: "en_US_POSIX")
        formatter.dateFormat = "yyyy-MM-dd"
        return ["material": try OnSiteReportPayload.text(material, limit: 250), "quantity": q,
                "unit": try OnSiteReportPayload.text(unit, limit: 32), "needed_on": formatter.string(from: neededOn),
                "delivery_location": try OnSiteReportPayload.text(location, limit: 250)]
    }
}

struct OnSiteReportDocument {
    static let maxBytes = 3_000_000
    let filename: String
    let bytes: Data

    func dictionary() throws -> [String: String] {
        guard !filename.isEmpty, filename.utf8.count <= 200,
              filename == filename.trimmingCharacters(in: .whitespacesAndNewlines),
              !filename.contains("/"), !filename.contains("\\"),
              !filename.unicodeScalars.contains(where: { $0.value < 32 || $0.value == 127 }),
              filename.lowercased().hasSuffix(".pdf"), bytes.count <= Self.maxBytes,
              bytes.starts(with: Data("%PDF-".utf8)),
              Data(bytes.suffix(1024)).range(of: Data("%%EOF".utf8)) != nil else {
            throw OnSiteAPIError.server("Kies een geldig PDF-bestand van maximaal 3 MB.")
        }
        return ["filename": filename, "base64": bytes.base64EncodedString()]
    }

    static func read(_ url: URL) throws -> Self {
        let scoped = url.startAccessingSecurityScopedResource()
        defer { if scoped { url.stopAccessingSecurityScopedResource() } }
        let handle = try FileHandle(forReadingFrom: url)
        defer { try? handle.close() }
        var data = Data()
        while data.count <= maxBytes {
            let count = min(65_536, maxBytes + 1 - data.count)
            guard count > 0 else { break }
            let chunk = try handle.read(upToCount: count) ?? Data()
            if chunk.isEmpty { break }
            data.append(chunk)
        }
        let file = Self(filename: url.lastPathComponent, bytes: data)
        _ = try file.dictionary()
        return file
    }
}

enum OnSiteReportPayload {
    static let contract = "onsite-project-report-v1"
    static let limit = 4_300_000
    static func text(_ value: String, limit: Int, blank: Bool = false) throws -> String {
        guard value.utf8.count <= limit,
              !value.unicodeScalars.contains(where: { $0.value < 32 && ![9,10,13].contains($0.value) || $0.value == 127 }),
              blank || !value.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty else {
            throw OnSiteAPIError.server("Controleer de lengte en inhoud van de invoer.")
        }
        return value
    }
    static func make(event: UUID = UUID(), project: String, package: OnSiteWorkPackage?,
                     kind: OnSiteReportKind, original: String, language: String, material: OnSiteReportMaterial,
                     photos: [Data], document: OnSiteReportDocument? = nil, voice: Data? = nil) throws -> Data {
        guard project.range(of: #"^[1-9][0-9]{0,18}$"#, options: .regularExpression) != nil,
              package == nil || package?.projectId == project,
              photos.count + (document == nil ? 0 : 1) + (voice == nil ? 0 : 1) <= 2, photos.allSatisfy({ !$0.isEmpty && $0.count <= 1_500_000 }) else {
            throw OnSiteAPIError.server("Ongeldige projectkeuze of bijlage.")
        }
        let source = language.trimmingCharacters(in: .whitespacesAndNewlines)
        guard source.isEmpty || (source.utf8.count <= 64 &&
                source.range(of: #"^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$"#, options: .regularExpression) != nil) else {
            throw OnSiteAPIError.server("Gebruik een geldige taalcode, bijvoorbeeld uk, ar of zh-Hant, of laat leeg.")
        }
        let body = try text(original, limit: 8000, blank: true)
        guard !body.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty || !photos.isEmpty || document != nil || voice != nil || kind == .materialRequest else {
            throw OnSiteAPIError.server("Schrijf een bericht, voeg een foto, PDF of spraakopname toe of vul een materiaalaanvraag in.")
        }
        let node: Any = package.map { $0.wbsNodeId as Any } ?? NSNull()
        let revision: Any = package.map { $0.releaseRevision as Any } ?? NSNull()
        let sourceValue: Any = source.isEmpty ? NSNull() : source as Any
        let materialValue: Any = kind == .materialRequest ? try material.dictionary() as Any : NSNull()
        var fields: [String: Any] = [
            "contract": contract, "event_id": event.uuidString.lowercased(), "project_id": project,
            "wbs_node_id": node, "release_revision": revision, "kind": kind.rawValue,
            "source_language": sourceValue, "original_text": body, "material_request": materialValue,
            "photos": photos.map { $0.base64EncodedString() }
        ]
        if let document { fields["documents"] = [try document.dictionary()] }
        if let voice {
            guard voice.count >= 6444, voice.count <= 960044,
                  try OnSitePCM.wave(Data(voice.dropFirst(44))) == voice else {
                throw OnSiteAPIError.server("Ongeldige spraakopname.")
            }
            fields["voice"] = voice.base64EncodedString()
        }
        let json = try JSONSerialization.data(withJSONObject: fields, options: [.sortedKeys, .withoutEscapingSlashes])
        guard json.count <= limit else { throw OnSiteAPIError.server("Melding te groot.") }
        return json
    }
    static func eventId(_ payload: Data) throws -> String {
        guard let json = try JSONSerialization.jsonObject(with: payload) as? [String: Any],
              json["contract"] as? String == contract, let event = json["event_id"] as? String,
              UUID(uuidString: event) != nil else { throw OnSiteAPIError.invalidResponse }
        return event
    }
}

/// One explicitly submitted, immutable report per linked device. No plaintext on disk.
/// The token-derived encryption key is never persisted with the ciphertext.
enum OnSiteReportOutbox {
    struct Pending: Codable {
        let payload: Data
        var blockedStatus: Int?
    }
    private static let mutex = NSLock()
    private static func file() throws -> URL {
        var dir = try FileManager.default.url(for: .applicationSupportDirectory, in: .userDomainMask,
                                              appropriateFor: nil, create: true).appendingPathComponent("OnSiteReportOutbox", isDirectory: true)
        try FileManager.default.createDirectory(at: dir, withIntermediateDirectories: true,
                                                attributes: [.protectionKey: FileProtectionType.complete])
        var values = URLResourceValues()
        values.isExcludedFromBackup = true
        try dir.setResourceValues(values)
        return dir.appendingPathComponent("pending.sealed")
    }
    private static func key(_ token: String) -> SymmetricKey {
        SymmetricKey(data: SHA256.hash(data: Data(("OnSite report outbox v1:" + token).utf8)))
    }
    private static func read(_ token: String, at url: URL) throws -> Pending? {
        guard FileManager.default.fileExists(atPath: url.path) else { return nil }
        let encrypted = try Data(contentsOf: url)
        guard encrypted.count <= 6_000_000 else { throw OnSiteAPIError.invalidResponse }
        let plain = try AES.GCM.open(AES.GCM.SealedBox(combined: encrypted), using: key(token))
        let pending = try JSONDecoder().decode(Pending.self, from: plain)
        guard pending.payload.count <= OnSiteReportPayload.limit else { throw OnSiteAPIError.invalidResponse }
        _ = try OnSiteReportPayload.eventId(pending.payload)
        return pending
    }
    private static func write(_ value: Pending, token: String, at url: URL) throws {
        let sealed = try AES.GCM.seal(JSONEncoder().encode(value), using: key(token))
        guard let bytes = sealed.combined else { throw OnSiteAPIError.invalidResponse }
        try bytes.write(to: url, options: [.atomic, .completeFileProtection])
    }
    static func pending(_ token: String) throws -> Pending? {
        mutex.lock(); defer { mutex.unlock() }
        return try read(token, at: file())
    }
    static func enqueue(_ payload: Data, token: String) throws {
        mutex.lock(); defer { mutex.unlock() }
        guard !payload.isEmpty, payload.count <= OnSiteReportPayload.limit else { throw OnSiteAPIError.invalidResponse }
        _ = try OnSiteReportPayload.eventId(payload)
        let url = try file()
        guard try read(token, at: url) == nil else { throw OnSiteAPIError.server("Verzend eerst de openstaande melding.") }
        try write(Pending(payload: payload, blockedStatus: nil), token: token, at: url)
    }
    static func block(_ payload: Data, token: String, status: Int) throws {
        mutex.lock(); defer { mutex.unlock() }
        let url = try file()
        guard var current = try read(token, at: url), current.payload == payload else { return }
        current.blockedStatus = status
        try write(current, token: token, at: url)
    }
    static func acknowledge(_ payload: Data, token: String) throws {
        mutex.lock(); defer { mutex.unlock() }
        let url = try file()
        guard try read(token, at: url)?.payload == payload else { return }
        try FileManager.default.removeItem(at: url)
    }
    static func clear() {
        mutex.lock(); defer { mutex.unlock() }
        if let url = try? file() { try? FileManager.default.removeItem(at: url) }
    }
}

@MainActor
final class OnSiteReportDelivery: ObservableObject {
    static let shared = OnSiteReportDelivery()
    @Published private(set) var busy = false
    @Published private(set) var pending = false
    @Published private(set) var blocked = false
    @Published private(set) var status = ""
    @Published private(set) var lastReceipt: OnSiteReportReceipt?
    private var observedToken: String?
    func refresh() {
        let token = OnSiteSecureStore.deviceToken()
        if token != observedToken { lastReceipt = nil; status = ""; observedToken = token }
        guard let token else { pending = false; blocked = false; return }
        do {
            let item = try OnSiteReportOutbox.pending(token)
            pending = item != nil; blocked = item?.blockedStatus != nil
        } catch { pending = true; blocked = true; status = "Opgeslagen melding niet leesbaar. Controleer de koppeling." }
    }
    func enqueue(_ payload: Data) async -> Bool {
        guard !busy, let token = OnSiteSecureStore.deviceToken(), OnSiteConfiguration.isOfficeTest else { return false }
        do { try OnSiteReportOutbox.enqueue(payload, token: token) }
        catch { status = error.localizedDescription; refresh(); return false }
        refresh()
        await flush(manual: true)
        return true
    }
    func flush(manual: Bool = false) async {
        guard OnSiteConfiguration.isOfficeTest, !busy, let token = OnSiteSecureStore.deviceToken() else { return }
        refresh()
        guard pending, manual || !blocked else { return }
        busy = true; defer { busy = false; refresh() }
        do {
            guard let item = try OnSiteReportOutbox.pending(token) else { return }
            status = "Melding verzenden…"
            do {
                let receipt = try await OnSiteAPIClient().submitProjectReport(item.payload, deviceToken: token)
                guard OnSiteSecureStore.deviceToken() == token else { return }
                try OnSiteReportOutbox.acknowledge(item.payload, token: token)
                lastReceipt = receipt
                status = "Ontvangen door CompanyControl."
            } catch let failure as OnSiteReportHTTPFailure {
                guard OnSiteSecureStore.deviceToken() == token else { return }
                if [400,401,403,404,409,413,415,422].contains(failure.status) {
                    try OnSiteReportOutbox.block(item.payload, token: token, status: failure.status)
                    status = "Office heeft de melding niet aanvaard (\(failure.status)). Controleer de toewijzing of verwijder de melding."
                } else if failure.status == 503 {
                    status = "Meldingenservice in Office niet beschikbaar. Melding veilig bewaard; nog niet ontvangen. Probeer opnieuw na vrijgave."
                } else { status = "Nog niet ontvangen. Veilig bewaard voor opnieuw verzenden." }
            } catch {
                if OnSiteSecureStore.deviceToken() == token { status = "Nog niet ontvangen. Veilig bewaard voor opnieuw verzenden." }
            }
        } catch { status = "Opgeslagen melding niet leesbaar." }
    }
    func discard() {
        guard !busy else { return }
        OnSiteReportOutbox.clear(); status = "Lokale melding verwijderd."; refresh()
    }
}

@MainActor
struct OnSiteReportView: View {
    let projects: [OnSiteBootstrapProject]
    var package: OnSiteWorkPackage? = nil
    var startWithVoice = false
    @ObservedObject private var delivery = OnSiteReportDelivery.shared
    @State private var project = ""
    @State private var kind = OnSiteReportKind.progress
    @State private var text = ""
    @State private var language = ""
    @State private var material = OnSiteReportMaterial()
    @State private var photos: [Data] = []
    @State private var selectedPhoto: PhotosPickerItem?
    @State private var document: OnSiteReportDocument?
    @State private var voiceAttachment: Data?
    @State private var chooseDocument = false
    @State private var camera = false
    @State private var voice = false
    @State private var initialVoicePresented = false
    @State private var speechDraftReady = false
    @State private var discardConfirm = false
    @State private var error: String?
    @State private var receipts: [OnSiteReportReceipt] = []
    @State private var receiptError = false
    private var attachmentCount: Int { photos.count + (document == nil ? 0 : 1) + (voiceAttachment == nil ? 0 : 1) }

    var body: some View {
        Form {
            Section("Verzending") {
                if delivery.pending {
                    Label(delivery.blocked ? "Melding vereist aandacht" : "1 melding wacht op ontvangst", systemImage: "icloud.and.arrow.up")
                    Button("Opnieuw verzenden") { Task { await delivery.flush(manual: true); await loadReceipts() } }.disabled(delivery.busy)
                    Button("Lokale melding verwijderen", role: .destructive) { discardConfirm = true }.disabled(delivery.busy)
                }
                if delivery.busy { ProgressView() }
                if !delivery.status.isEmpty { Text(delivery.status).font(.callout) }
                if let receipt = delivery.lastReceipt { Text("Ontvangstnummer: \(receipt.eventId)").font(.caption) }
            }
            if !delivery.pending && !delivery.busy {
                Section("Project en werkpakket") {
                    if let package {
                        Text("\(package.code) · \(package.title)")
                        Text("Revisie \(package.releaseRevision)").font(.caption)
                    } else {
                        Picker("Project", selection: $project) {
                            Text("Kies project").tag("")
                            ForEach(projects) { Text($0.name).tag($0.id) }
                        }
                    }
                    Picker("Soort melding", selection: $kind) {
                        ForEach(OnSiteReportKind.allCases) { Text($0.title).tag($0) }
                    }
                }
                Section("Bericht") {
                    TextField("Schrijf of dicteer een bericht", text: $text, axis: .vertical).lineLimit(4...9)
                    Button { voice = true } label: { Label("Inspreken / spraakbericht", systemImage: "mic.circle") }
                        .disabled(package == nil && project.isEmpty)
                        .accessibilityIdentifier("onsite.report.voice")
                    if voiceAttachment != nil {
                        HStack {
                            Label("Spraakopname bijgevoegd", systemImage: "waveform")
                            Spacer()
                            Button(role: .destructive) { voiceAttachment = nil } label: { Image(systemName: "trash") }.buttonStyle(.borderless)
                        }
                        Text("De opname wordt pas bij Verzenden opgeslagen in het projectdossier.").font(.caption)
                    }
                    if speechDraftReady {
                        Label("Spraaktekst klaar. Controleer en verzend de melding hieronder.", systemImage: "text.bubble")
                            .font(.callout)
                    }
                    Text("Je kunt ook de dicteermicrofoon van het iPhone-toetsenbord gebruiken in het berichtveld.")
                        .font(.caption).foregroundStyle(.secondary)
                    TextField("Taalcode (optioneel)", text: $language).textInputAutocapitalization(.never).autocorrectionDisabled()
                    Text("Gebruik iedere taal. Laat de taalcode leeg als deze onbekend is. Controleer AI-transcripties altijd.").font(.caption).foregroundStyle(.secondary)
                }
                if kind == .materialRequest {
                    Section("Materiaal aanvragen") {
                        TextField("Materiaal / productcode", text: $material.material)
                        TextField("Hoeveelheid", text: $material.quantity).keyboardType(.decimalPad)
                        TextField("Eenheid", text: $material.unit)
                        DatePicker("Gewenste leverdatum", selection: $material.neededOn, displayedComponents: .date)
                        TextField("Afleverlocatie / woning", text: $material.location)
                        Text("Dit is een aanvraag, geen bestelling.").font(.caption)
                    }
                }
                Section("Projectfoto's") {
                    ForEach(photos.indices, id: \.self) { index in
                        if let image = UIImage(data: photos[index]) {
                            HStack {
                                Image(uiImage: image).resizable().scaledToFit().frame(width: 84, height: 68)
                                Text("Foto \(index + 1)")
                                Spacer()
                                Button(role: .destructive) { photos.remove(at: index) } label: { Image(systemName: "trash") }.buttonStyle(.borderless)
                            }
                        }
                    }
                    Button { camera = true } label: { Label("Foto maken", systemImage: "camera") }
                        .disabled(selectedPhoto != nil || attachmentCount >= 2 || !UIImagePickerController.isSourceTypeAvailable(.camera))
                    PhotosPicker(selection: $selectedPhoto, matching: .images, photoLibrary: .shared()) {
                        Label("Foto kiezen uit galerij", systemImage: "photo.on.rectangle")
                    }
                    .disabled(selectedPhoto != nil || attachmentCount >= 2 || (package?.projectId ?? project).isEmpty)
                    .accessibilityIdentifier("onsite.report.gallery")
                    if selectedPhoto != nil { ProgressView("Foto voorbereiden…") }
                    Text("Maximaal 2 bijlagen samen. Office verwijdert technische fotometadata.").font(.caption)
                }
                Section("Documenten") {
                    if let document {
                        HStack {
                            Label(document.filename, systemImage: "doc.fill")
                            Spacer()
                            Button(role: .destructive) { self.document = nil } label: { Image(systemName: "trash") }.buttonStyle(.borderless)
                        }
                    }
                    Button { chooseDocument = true } label: { Label("PDF toevoegen", systemImage: "paperclip") }
                        .disabled(selectedPhoto != nil || document != nil || attachmentCount >= 2)
                        .accessibilityIdentifier("onsite.report.document")
                    Text("Eén PDF van maximaal 3 MB. Melding inclusief alle bijlagen maximaal 4,3 MB.").font(.caption)
                }
                if let error { Text(error).foregroundStyle(.secondary) }
            }
            Section("Mijn meldingen") {
                if receipts.isEmpty { Text(receiptError ? "Ontvangsten niet beschikbaar." : "Geen ontvangen meldingen.") }
                ForEach(receipts) { receipt in
                    VStack(alignment: .leading) {
                        Text(OnSiteReportKind(rawValue: receipt.kind ?? "")?.title ?? "Melding")
                        Text(receipt.reviewedAt == nil ? "Ontvangen · \(receipt.receivedAt)" : "Beoordeeld · \(receipt.reviewedAt!)").font(.caption)
                    }
                }
                Button("Ontvangsten vernieuwen") { Task { await loadReceipts() } }
            }
        }
        .safeAreaInset(edge: .bottom) {
            if !delivery.pending && !delivery.busy {
                Button { Task { await submit() } } label: {
                    Label("Verzend naar CompanyControl", systemImage: "paperplane.fill")
                        .frame(maxWidth: .infinity)
                }
                .buttonStyle(.borderedProminent)
                .disabled(selectedPhoto != nil || (package == nil && project.isEmpty))
                .accessibilityIdentifier("onsite.report.send")
                .padding()
                .background(.regularMaterial)
            }
        }
        .navigationTitle("Melding doorgeven")
        .task {
            if project.isEmpty { project = package?.projectId ?? projects.first?.id ?? "" }
            delivery.refresh()
            if startWithVoice && !initialVoicePresented && !delivery.pending && !delivery.busy
                && !(package?.projectId ?? project).isEmpty {
                initialVoicePresented = true
                voice = true
            }
            await loadReceipts()
        }
        .task(id: selectedPhoto) {
            guard let item = selectedPhoto else { return }
            await importPhoto(item)
        }
        .sheet(isPresented: $voice) {
            NavigationStack {
                OnSiteVoiceCaptureView(projectName: package?.title ?? projects.first(where: { $0.id == project })?.name ?? "Project",
                    projectId: package?.projectId ?? project, onUse: { source, detected in
                        let empty = text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty
                        text = empty ? source : text + "\n" + source
                        language = empty ? (detected ?? "") : ""
                        speechDraftReady = true
                        voice = false
                    }, onAttach: (attachmentCount < 2 || voiceAttachment != nil) ? { data in
                        voiceAttachment = data
                        voice = false
                    } : nil)
                    .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Sluiten") { voice = false } } }
            }
        }
        .sheet(isPresented: $camera) {
            OnSiteReportCamera { image in
                camera = false
                guard let image, attachmentCount < 2 else { return }
                do { photos.append(try Self.jpeg(image)) } catch { self.error = error.localizedDescription }
            }.ignoresSafeArea()
        }
        .fileImporter(isPresented: $chooseDocument, allowedContentTypes: [.pdf]) { result in
            do {
                guard !delivery.pending, !delivery.busy, attachmentCount < 2 else { return }
                document = try OnSiteReportDocument.read(result.get())
                error = nil
            } catch { self.error = error.localizedDescription }
        }
        .confirmationDialog("Lokale melding verwijderen?", isPresented: $discardConfirm, titleVisibility: .visible) {
            Button("Verwijderen", role: .destructive) { delivery.discard() }
            Button("Annuleren", role: .cancel) {}
        } message: { Text("Een eventueel al ontvangen melding in Office wordt niet verwijderd.") }
    }
    @MainActor private func importPhoto(_ item: PhotosPickerItem) async {
        defer { if selectedPhoto == item { selectedPhoto = nil } }
        let target = package?.projectId ?? project
        guard let token = OnSiteSecureStore.deviceToken(), !target.isEmpty, attachmentCount < 2 else { return }
        do {
            guard let data = try await item.loadTransferable(type: Data.self) else {
                throw OnSiteAPIError.server("Foto niet beschikbaar.")
            }
            guard !Task.isCancelled, selectedPhoto == item, OnSiteSecureStore.deviceToken() == token,
                  target == (package?.projectId ?? project), !delivery.pending, !delivery.busy, attachmentCount < 2 else { return }
            photos.append(try Self.galleryJPEG(data))
            error = nil
        } catch {
            if !Task.isCancelled, selectedPhoto == item, OnSiteSecureStore.deviceToken() == token {
                self.error = error.localizedDescription
            }
        }
    }

    // Decode at thumbnail size before the normal metadata-free JPEG conversion.
    static func galleryJPEG(_ data: Data) throws -> Data {
        guard !data.isEmpty, data.count <= 30_000_000,
              let source = CGImageSourceCreateWithData(data as CFData, nil),
              let properties = CGImageSourceCopyPropertiesAtIndex(source, 0, nil) as? [CFString: Any],
              let width = properties[kCGImagePropertyPixelWidth] as? Int,
              let height = properties[kCGImagePropertyPixelHeight] as? Int,
              width > 0, height > 0, width <= 20_000, height <= 20_000 else {
            throw OnSiteAPIError.server("Foto niet bruikbaar of te groot.")
        }
        let options: [CFString: Any] = [
            kCGImageSourceCreateThumbnailFromImageAlways: true,
            kCGImageSourceCreateThumbnailWithTransform: true,
            kCGImageSourceThumbnailMaxPixelSize: 1600,
            kCGImageSourceShouldCacheImmediately: true
        ]
        guard let image = CGImageSourceCreateThumbnailAtIndex(source, 0, options as CFDictionary) else {
            throw OnSiteAPIError.server("Foto niet bruikbaar.")
        }
        return try jpeg(UIImage(cgImage: image))
    }

    @MainActor private func submit() async {
        guard selectedPhoto == nil else { return }
        do {
            let payload = try OnSiteReportPayload.make(project: package?.projectId ?? project, package: package,
                kind: kind, original: text, language: language, material: material, photos: photos, document: document, voice: voiceAttachment)
            error = nil
            if await delivery.enqueue(payload) {
                text = ""; photos = []; document = nil; voiceAttachment = nil; material = OnSiteReportMaterial(); language = ""; speechDraftReady = false
            }
            await loadReceipts()
        } catch { self.error = error.localizedDescription }
    }
    @MainActor private func loadReceipts() async {
        guard let token = OnSiteSecureStore.deviceToken() else { receipts = []; return }
        do {
            let result = try await OnSiteAPIClient().projectReportReceipts(deviceToken: token)
            guard OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            receipts = result; receiptError = false
        } catch { receipts = []; receiptError = true }
    }
    static func jpeg(_ image: UIImage) throws -> Data {
        let dimension = max(image.size.width, image.size.height)
        guard dimension > 0, dimension.isFinite else { throw OnSiteAPIError.invalidResponse }
        let ratio = min(1, 1600 / dimension)
        let size = CGSize(width: max(1, image.size.width * ratio), height: max(1, image.size.height * ratio))
        let format = UIGraphicsImageRendererFormat(); format.scale = 1; format.opaque = true
        let rendered = UIGraphicsImageRenderer(size: size, format: format).image { context in
            UIColor.white.setFill(); context.fill(CGRect(origin: .zero, size: size))
            image.draw(in: CGRect(origin: .zero, size: size))
        }
        for quality in [CGFloat(0.85), 0.65, 0.45, 0.25] {
            if let data = rendered.jpegData(compressionQuality: quality), data.count <= 1_500_000 { return data }
        }
        throw OnSiteAPIError.server("Foto te groot.")
    }
}

private struct OnSiteReportCamera: UIViewControllerRepresentable {
    let completion: (UIImage?) -> Void
    func makeCoordinator() -> Coordinator { Coordinator(completion) }
    func makeUIViewController(context: Context) -> UIImagePickerController {
        let picker = UIImagePickerController()
        picker.sourceType = .camera; picker.delegate = context.coordinator
        return picker
    }
    func updateUIViewController(_ controller: UIImagePickerController, context: Context) {}
    final class Coordinator: NSObject, UIImagePickerControllerDelegate, UINavigationControllerDelegate {
        let completion: (UIImage?) -> Void
        init(_ completion: @escaping (UIImage?) -> Void) { self.completion = completion }
        func imagePickerControllerDidCancel(_ picker: UIImagePickerController) { completion(nil) }
        func imagePickerController(_ picker: UIImagePickerController, didFinishPickingMediaWithInfo info: [UIImagePickerController.InfoKey: Any]) {
            completion(info[.originalImage] as? UIImage)
        }
    }
}
struct OnSiteReportHTTPFailure: Error { let status: Int }
