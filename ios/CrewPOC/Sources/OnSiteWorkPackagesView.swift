import SwiftUI
import PDFKit
import UIKit

struct OnSitePackageListResponse: Decodable {
    let ok: Bool
    let contract: String
    let packages: [OnSiteWorkPackage]
}

struct OnSiteWorkPackage: Decodable, Identifiable {
    let projectId: String
    let wbsNodeId: String
    let releaseRevision: Int
    let code: String
    let title: String
    let instructions: String
    let acknowledgedAt: String?
    let documents: [OnSitePackageDocument]
    var id: String { "\(projectId):\(wbsNodeId):\(releaseRevision)" }
    enum CodingKeys: String, CodingKey {
        case projectId = "project_id", wbsNodeId = "wbs_node_id", releaseRevision = "release_revision"
        case code, title, instructions, documents
        case acknowledgedAt = "acknowledged_at"
    }
}

struct OnSitePackageDocument: Decodable, Identifiable {
    let id: String
    let title: String
    let mimeType: String
    let category: String
    enum CodingKeys: String, CodingKey {
        case id, title, category
        case mimeType = "mime_type"
    }
    var categoryLabel: String {
        switch category {
        case "drawing": return "Tekening"
        case "detail": return "Detail"
        case "product_sheet": return "Productblad"
        case "instruction": return "Werkinstructie"
        case "order_form": return "Bestelformulier"
        case "safety": return "Veiligheid"
        case "quality": return "Kwaliteit"
        default: return "Document"
        }
    }
}

struct OnSiteWorkPackagesView: View {
    @Environment(\.scenePhase) private var scenePhase
    @State private var packages: [OnSiteWorkPackage] = []
    @State private var error: String?
    @State private var loading = false
    @State private var generation = UUID()
    private let client = OnSiteAPIClient()

    var body: some View {
        List {
            if loading { ProgressView("Werkpakketten ophalen") }
            if let error { Text(error).foregroundStyle(.secondary) }
            if !loading && error == nil && packages.isEmpty { Text("Geen persoonlijke werkpakketten toegewezen.") }
            ForEach(packages) { package in
                NavigationLink {
                    OnSiteWorkPackageDetail(package: package)
                } label: {
                    VStack(alignment: .leading, spacing: 5) {
                        Text("\(package.code) · \(package.title)").font(.headline)
                        Text("Project \(package.projectId) · revisie \(package.releaseRevision)")
                            .font(.caption).foregroundStyle(.secondary)
                        Label(package.acknowledgedAt == nil ? "Nog te bevestigen" : "Instructie bevestigd",
                              systemImage: package.acknowledgedAt == nil ? "circle" : "checkmark.circle")
                            .font(.caption)
                    }
                }
            }
        }
        .navigationTitle("Mijn werkpakketten")
        .refreshable { await load() }
        .task { await load() }
        .onChange(of: scenePhase) { _, phase in
            if phase == .background { invalidate() }
            if phase == .active { Task { await load() } }
        }
        .accessibilityIdentifier("onsite.work-packages")
    }

    @MainActor private func invalidate() {
        generation = UUID()
        packages = []; loading = false; error = nil
    }
    @MainActor private func load() async {
        invalidate()
        guard let token = OnSiteSecureStore.deviceToken() else {
            error = "Toestel niet gekoppeld."; return
        }
        let request = generation
        loading = true
        do {
            let result = try await client.personalWorkPackages(deviceToken: token)
            guard request == generation, OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            packages = result
        } catch {
            guard request == generation, OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            self.error = "Werkpakketten zijn niet beschikbaar. Vernieuw zodra Office bereikbaar is."
        }
        if request == generation { loading = false }
    }
}

private struct OnSiteWorkPackageDetail: View {
    let package: OnSiteWorkPackage
    @Environment(\.dismiss) private var dismiss
    @Environment(\.scenePhase) private var scenePhase
    @StateObject private var reader = OnSiteReadAloud()
    @State private var readToken: String?
    @State private var acknowledged = false
    @State private var translation: OnSiteLanguageResult?
    @State private var translateConsent = false
    @State private var busy = false
    @State private var error: String?
    @State private var preview: PackagePreview?
    @State private var active = true
    private let client = OnSiteAPIClient()

    var body: some View {
        List {
            Section("Werkinstructie") {
                Text(package.instructions)
                OnSiteReadAloudButtons(reader: reader, text: package.instructions, language: "nl", deviceToken: readToken, title: "Origineel voorlezen", enabled: !busy && active)
                Button("Vertaal naar mijn Office-taal") { translateConsent = true }.disabled(busy)
                if let translation {
                    Text("Vertaalvoorstel · \(translation.targetLanguage)").font(.caption)
                    Text(translation.translatedText ?? "Vertaling onzeker of niet ondersteund.")
                    if translation.status == "translated", let translated = translation.translatedText {
                        OnSiteReadAloudButtons(reader: reader, text: translated, language: translation.targetLanguage, deviceToken: readToken, title: "Vertaling voorlezen", enabled: !busy && active)
                    }
                    Text("Controleer technische en veiligheidsinstructies met de uitvoerder.").font(.caption)
                }
                Text("Revisie \(package.releaseRevision)").font(.caption).foregroundStyle(.secondary)
                Button(acknowledged || package.acknowledgedAt != nil ? "Leesbevestiging verzonden" : "Ik heb deze revisie gelezen") {
                    Task { await acknowledge() }
                }.disabled(busy || acknowledged || package.acknowledgedAt != nil)
            }
            Section("Documenten") {
                if package.documents.isEmpty { Text("Geen documenten vrijgegeven.") }
                ForEach(package.documents) { document in
                    Button {
                        Task { await open(document) }
                    } label: {
                        VStack(alignment: .leading) {
                            Text(document.title)
                            Text(document.categoryLabel).font(.caption).foregroundStyle(.secondary)
                        }
                    }.disabled(busy)
                }
            }
            Section("Terugkoppeling") {
                NavigationLink { OnSiteReportView(projects: [], package: package) } label: {
                    Label("Melding, foto of materiaal", systemImage: "paperplane")
                }
            }
            if busy { ProgressView() }
            if let error { Text(error).foregroundStyle(.secondary) }
        }
        .navigationTitle(package.code)
        .confirmationDialog("Werkinstructie vertalen?", isPresented: $translateConsent, titleVisibility: .visible) {
            Button("Vertalen") { Task { await translate() } }
            Button("Annuleren", role: .cancel) {}
        } message: { Text("De actuele instructie wordt via de goedgekeurde Office-taalservice vertaald. Het origineel blijft leidend.") }
        .sheet(item: $preview) { item in
            NavigationStack {
                Group {
                    if item.mime == "application/pdf", let document = PDFDocument(data: item.data) {
                        OnSitePDFPreview(document: document)
                    } else if ["image/jpeg","image/png"].contains(item.mime), let image = UIImage(data: item.data) {
                        ScrollView([.horizontal,.vertical]) { Image(uiImage: image).resizable().scaledToFit() }
                    } else if item.mime == "text/plain", let text = String(data: item.data, encoding: .utf8) {
                        ScrollView { Text(text).textSelection(.enabled).padding() }
                    } else { Text("Dit document kan niet worden weergegeven.") }
                }
                .navigationTitle(item.title)
                .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Sluiten") { preview = nil } } }
            }
        }
        .onChange(of: scenePhase) { _, phase in
            if phase != .active { reader.stop() }
            if phase == .background { active = false; readToken = nil; preview = nil; translation = nil; dismiss() }
        }
        .onAppear { active = true; readToken = OnSiteSecureStore.deviceToken() }
        .onDisappear { reader.stop(); active = false; readToken = nil; preview = nil; translation = nil }
    }

    @MainActor private func translate() async {
        guard active, !busy, let token = OnSiteSecureStore.deviceToken() else { return }
        reader.stop()
        busy = true; error = nil; defer { busy = false }
        do {
            let result = try await client.translateInstruction(package, deviceToken: token)
            guard active, OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            translation = result
        } catch { if active { self.error = "Taalservice niet beschikbaar. Gebruik de originele instructie." } }
    }

    @MainActor private func acknowledge() async {
        guard active, !busy, let token = OnSiteSecureStore.deviceToken() else { return }
        busy = true; error = nil
        defer { busy = false }
        do {
            try await client.acknowledgeWorkPackage(package, deviceToken: token)
            guard active, OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            acknowledged = true
        } catch {
            guard active else { return }
            self.error = "Bevestiging niet verzonden. Controleer of de revisie nog actueel is."
        }
    }

    @MainActor private func open(_ document: OnSitePackageDocument) async {
        guard active, !busy, let token = OnSiteSecureStore.deviceToken() else { return }
        reader.stop()
        busy = true; error = nil
        defer { busy = false }
        do {
            let data = try await client.downloadWorkPackageDocument(package, document: document, deviceToken: token)
            guard active, OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            preview = PackagePreview(title: document.title, mime: document.mimeType, data: data)
        } catch {
            guard active else { return }
            self.error = "Document niet beschikbaar. Controleer de actuele vrijgave."
        }
    }
}

private struct PackagePreview: Identifiable {
    let id = UUID()
    let title: String
    let mime: String
    let data: Data
}

private struct OnSitePDFPreview: UIViewRepresentable {
    let document: PDFDocument
    func makeUIView(context: Context) -> PDFView {
        let view = PDFView()
        view.autoScales = true
        view.document = document
        return view
    }
    func updateUIView(_ uiView: PDFView, context: Context) { uiView.document = document }
}
