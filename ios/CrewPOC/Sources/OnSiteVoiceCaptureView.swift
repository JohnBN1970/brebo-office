import SwiftUI
import AVFoundation

/// Foreground recording. External processing only after explicit user confirmation.
struct OnSiteVoiceCaptureView: View {
    @Environment(\.scenePhase) private var scenePhase
    @StateObject private var capture = OnSiteVoiceCapture()
    let projectName: String
    var projectId: String? = nil
    var onUse: ((String, String?) -> Void)? = nil
    var onAttach: ((Data) -> Void)? = nil
    @State private var processing = false
    @State private var consent = false
    @State private var result: OnSiteLanguageResult?
    @State private var processingError: String?
    @State private var generation = UUID()
    private let tick = Timer.publish(every: 0.25, on: .main, in: .common).autoconnect()

    var body: some View {
        Form {
            Section("Project") { Text(projectName) }
            Section {
                Text(capture.status).accessibilityIdentifier("onsite.voice.status")
                if projectId != nil && OnSiteConfiguration.isOfficeTest {
                    Text("Spreek in je eigen taal. Verstuur de originele opname; CompanyControl verwerkt de taal automatisch zodra die verwerking is vrijgegeven.")
                        .font(.caption).foregroundStyle(.secondary)
                }
                if capture.isRecording {
                    Button(role: .destructive) { capture.stop() } label: {
                        Label("Stop opnemen", systemImage: "stop.circle")
                    }
                } else {
                    Button { result = nil; processingError = nil; generation = UUID(); capture.start() } label: {
                        Label("Opnemen", systemImage: "mic.circle")
                    }.disabled(capture.requestingPermission || capture.isPlaying || processing)
                }
                if capture.hasAudio && !capture.isRecording {
                    Button { capture.playOrStop() } label: {
                        Label(capture.isPlaying ? "Stop afspelen" : "Terugluisteren",
                              systemImage: capture.isPlaying ? "stop.circle" : "play.circle")
                    }
                    Button("Verwijder opname", role: .destructive) { capture.clear(); result = nil; generation = UUID() }
                    if let onAttach, projectId != nil && OnSiteConfiguration.isOfficeTest {
                        Button {
                            do { onAttach(try capture.canonicalWave()) }
                            catch { processingError = "Geen bruikbare spraakopname. Neem opnieuw op." }
                        } label: { Label("Gebruik opname in bericht", systemImage: "paperclip") }
                        .disabled(processing || capture.isPlaying)
                        .accessibilityIdentifier("onsite.voice.attach")
                    }
                    if projectId != nil && OnSiteConfiguration.isOfficeTest {
                        DisclosureGroup("Optioneel: handmatige taalherkenning") {
                            Button { consent = true } label: { Label("Naar tekst en Nederlands", systemImage: "text.bubble") }.disabled(processing || capture.isPlaying)
                        }
                    }
                }
            } header: {
                Text("Spraakopname")
            } footer: {
                if projectId != nil && onUse != nil && OnSiteConfiguration.isOfficeTest {
                    Text("Maximaal 30 seconden. Gebruik de opname in het bericht en druk op Verzend naar CompanyControl. Handmatig vertalen is niet nodig zodra automatische verwerking is vrijgegeven.")
                } else {
                    Text("Maximaal 30 seconden. Dit is een lokale opname, geen projectmelding. De opname wordt niet naar Office verzonden.")
                }
            }
            if processing { ProgressView("Taal herkennen en vertalen") }
            if projectId != nil && onUse != nil && OnSiteConfiguration.isOfficeTest {
                Section("Verzending") {
                    Text(onAttach == nil
                         ? "Alleen de gecontroleerde tekst kan in deze melding worden gebruikt."
                         : "Het originele privébestand wordt eerst afgeleverd. Na afzonderlijke privacyvrijgave kan CompanyControl de transcriptie en vertaling automatisch voorbereiden. Een storing blokkeert de originele melding niet.")
                        .font(.caption).foregroundStyle(.secondary)
                }
            }
            if let processingError { Text(processingError).foregroundStyle(.secondary) }
            if let result {
                Section("Herkenning") {
                    Text(result.detectedLanguages.isEmpty ? "Taal onzeker" : result.detectedLanguages.joined(separator: ", "))
                    Text(result.sourceText ?? "Geen bruikbare transcriptie")
                    if let translation = result.translatedText { Text("Voorstel Nederlands").font(.caption); Text(translation) }
                    else { Text("Vertaling onzeker of niet ondersteund. Controleer de oorspronkelijke tekst.").font(.caption) }
                    if let source = result.sourceText, let onUse {
                        if let onAttach {
                            Button("Gebruik tekst én originele opname in melding") {
                                do {
                                    let wave = try capture.canonicalWave()
                                    onAttach(wave)
                                    onUse(source, result.detectedLanguages.count == 1 ? result.detectedLanguages[0] : nil)
                                } catch { processingError = "Geen bruikbare spraakopname. De tekst kan afzonderlijk worden gebruikt." }
                            }
                            .disabled(processing || capture.isPlaying)
                            .accessibilityIdentifier("onsite.voice.useBoth")
                        }
                        Button("Gebruik oorspronkelijke tekst in melding") {
                            onUse(source, result.detectedLanguages.count == 1 ? result.detectedLanguages[0] : nil)
                        }
                    }
                }
            }
        }
        .navigationTitle("Inspreken")
        .confirmationDialog("Opname laten verwerken?", isPresented: $consent, titleVisibility: .visible) {
            Button("Herkennen en vertalen") { Task { await transcribe() } }
            Button("Annuleren", role: .cancel) {}
        } message: { Text("De opname wordt via CompanyControl naar de goedgekeurde AI-taalservice gestuurd. Alleen het resultaat wordt als voorstel getoond.") }
        .onReceive(tick) { _ in capture.refresh() }
        .onChange(of: scenePhase) { _, phase in
            if phase != .active { capture.stopActiveAudio() }
            if phase == .background { capture.clear(); result = nil; generation = UUID() }
        }
        .onDisappear { capture.clear(); result = nil; generation = UUID() }
    }

    @MainActor private func transcribe() async {
        guard !processing, let projectId else { return }
        guard let token = OnSiteSecureStore.deviceToken() else {
            processingError = "Toestel niet gekoppeld. De opname kan niet worden herkend."
            return
        }
        let request = generation
        processing = true; defer { processing = false }
        do {
            let wave = try capture.canonicalWave()
            let preview = try await OnSiteAPIClient().transcribeReport(wave, project: projectId, deviceToken: token)
            guard request == generation, OnSiteSecureStore.deviceToken() == token, !Task.isCancelled else { return }
            result = preview; processingError = nil
        } catch {
            guard request == generation, OnSiteSecureStore.deviceToken() == token else { return }
            if let failure = error as? OnSiteReportHTTPFailure {
                switch failure.status {
                case 401, 403: processingError = "Geen toegang tot de taalservice voor dit toestel of project."
                case 413, 422: processingError = "De taalservice accepteert deze opname niet. Neem opnieuw op."
                case 503: processingError = "De Office-taalservice is niet beschikbaar of nog niet vrijgegeven. Controleer de taalstatus in CompanyControl."
                default: processingError = "De taalservice kon de opname niet verwerken."
                }
            } else {
                processingError = "De opname kon niet worden verwerkt. Controleer de verbinding of opname."
            }
            processingError = (processingError ?? "") + " Er is geen projectmelding verzonden. Voeg de originele opname toe of dicteer in het berichtveld."
        }
    }
}

@MainActor
private final class OnSiteVoiceCapture: ObservableObject {
    @Published private(set) var status = "Geen opname"
    @Published private(set) var isRecording = false
    @Published private(set) var isPlaying = false
    @Published private(set) var hasAudio = false
    @Published private(set) var requestingPermission = false
    private var recorder: AVAudioRecorder?
    private var player: AVAudioPlayer?
    private var file: URL?
    private var permissionRequest: UUID?

    func start() {
        guard !isRecording, !isPlaying, !requestingPermission else { return }
        requestingPermission = true
        let request = UUID()
        permissionRequest = request
        AVAudioApplication.requestRecordPermission { [weak self] allowed in
            Task { @MainActor in
                guard let self, self.permissionRequest == request else { return }
                self.permissionRequest = nil
                self.requestingPermission = false
                guard allowed else { self.status = "Microfoontoegang geweigerd. Controleer Instellingen."; return }
                self.beginRecording()
            }
        }
    }

    private func beginRecording() {
        clear()
        let url = FileManager.default.temporaryDirectory.appendingPathComponent("onsite-voice-\(UUID().uuidString).wav")
        file = url
        do {
            // Recover abandoned temporary previews after a previous process termination.
            let folder = FileManager.default.temporaryDirectory
            for old in (try? FileManager.default.contentsOfDirectory(at: folder, includingPropertiesForKeys: nil)) ?? [] {
                if old.lastPathComponent.hasPrefix("onsite-voice-") && ["m4a","wav"].contains(old.pathExtension) && old != url {
                    try? FileManager.default.removeItem(at: old)
                }
            }
            let session = AVAudioSession.sharedInstance()
            try session.setCategory(.playAndRecord, mode: .default, options: [.defaultToSpeaker])
            try session.setActive(true)
            let audio = try AVAudioRecorder(url: url, settings: [
                AVFormatIDKey: Int(kAudioFormatLinearPCM),
                AVSampleRateKey: 16000,
                AVNumberOfChannelsKey: 1,
                AVLinearPCMBitDepthKey: 16,
                AVLinearPCMIsFloatKey: false,
                AVLinearPCMIsBigEndianKey: false
            ])
            guard audio.prepareToRecord() else { throw CaptureError.unavailable }
            try FileManager.default.setAttributes([.protectionKey: FileProtectionType.complete], ofItemAtPath: url.path)
            guard audio.record(forDuration: 30) else { throw CaptureError.unavailable }
            recorder = audio
            isRecording = true
            status = "Opname actief"
        } catch {
            deactivate()
            clear()
            status = "Opnemen niet gelukt."
        }
    }

    func refresh() {
        if isRecording, let recorder {
            if recorder.isRecording {
                status = "Opname actief · \(Int(recorder.currentTime)) s"
            } else { stop() }
        }
        if isPlaying, player?.isPlaying != true { stopPlayback() }
    }

    func stop() {
        guard isRecording else { return }
        recorder?.stop()
        recorder = nil
        isRecording = false
        deactivate()
        if let file, let audio = try? AVAudioPlayer(contentsOf: file), audio.duration > 0 {
            hasAudio = true
            status = "Lokale opname · \(Int(audio.duration.rounded())) s"
        } else {
            clear()
            status = "Geen bruikbare opname."
        }
    }

    func playOrStop() {
        if isPlaying { stopPlayback(); return }
        guard !isRecording, hasAudio, let file else { return }
        do {
            let session = AVAudioSession.sharedInstance()
            try session.setCategory(.playback, mode: .default)
            try session.setActive(true)
            let audio = try AVAudioPlayer(contentsOf: file)
            guard audio.play() else { throw CaptureError.unavailable }
            player = audio
            isPlaying = true
        } catch { stopPlayback(); status = "Afspelen niet gelukt." }
    }

    func canonicalWave() throws -> Data {
        guard hasAudio, !isRecording, !isPlaying, let file else { throw CaptureError.unavailable }
        let audio = try AVAudioFile(forReading: file, commonFormat: .pcmFormatInt16, interleaved: true)
        guard audio.processingFormat.sampleRate == 16000, audio.processingFormat.channelCount == 1,
              audio.length >= 3200, audio.length <= 480000,
              let buffer = AVAudioPCMBuffer(pcmFormat: audio.processingFormat, frameCapacity: AVAudioFrameCount(audio.length)) else {
            throw CaptureError.unavailable
        }
        try audio.read(into: buffer)
        guard let samples = buffer.int16ChannelData?[0] else { throw CaptureError.unavailable }
        return try OnSitePCM.wave(Data(bytes: samples, count: Int(buffer.frameLength) * 2))
    }

    func stopActiveAudio() {
        if isRecording { stop() }
        if isPlaying { stopPlayback() }
    }

    private func stopPlayback() {
        player?.stop()
        player = nil
        isPlaying = false
        deactivate()
    }

    func clear() {
        permissionRequest = nil
        requestingPermission = false
        let hadActiveAudio = isRecording || isPlaying
        recorder?.stop()
        recorder = nil
        player?.stop()
        player = nil
        if hadActiveAudio { deactivate() }
        if let file { try? FileManager.default.removeItem(at: file) }
        file = nil
        isRecording = false
        isPlaying = false
        hasAudio = false
        status = "Geen opname"
    }

    private func deactivate() {
        try? AVAudioSession.sharedInstance().setActive(false, options: .notifyOthersOnDeactivation)
    }
    private enum CaptureError: Error { case unavailable }
}


enum OnSitePCM {
    static func wave(_ samples: Data) throws -> Data {
        guard samples.count >= 6400, samples.count <= 960000, samples.count % 2 == 0 else { throw OnSiteAPIError.invalidResponse }
        var result = Data()
        func string(_ s: String) { result.append(contentsOf: s.utf8) }
        func u32(_ n: UInt32) { var v = n.littleEndian; withUnsafeBytes(of: &v) { result.append(contentsOf: $0) } }
        func u16(_ n: UInt16) { var v = n.littleEndian; withUnsafeBytes(of: &v) { result.append(contentsOf: $0) } }
        string("RIFF"); u32(UInt32(samples.count + 36)); string("WAVEfmt "); u32(16)
        u16(1); u16(1); u32(16000); u32(32000); u16(2); u16(16); string("data"); u32(UInt32(samples.count))
        result.append(samples)
        return result
    }
}
