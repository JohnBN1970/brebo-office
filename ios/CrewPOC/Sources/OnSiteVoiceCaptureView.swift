import SwiftUI
import AVFoundation

/// Local, foreground-only audio preview. No Office upload or external speech provider.
struct OnSiteVoiceCaptureView: View {
    @Environment(\.scenePhase) private var scenePhase
    @StateObject private var capture = OnSiteVoiceCapture()
    let projectName: String
    private let tick = Timer.publish(every: 0.25, on: .main, in: .common).autoconnect()

    var body: some View {
        Form {
            Section("Project") { Text(projectName) }
            Section {
                Text(capture.status).accessibilityIdentifier("onsite.voice.status")
                if capture.isRecording {
                    Button(role: .destructive) { capture.stop() } label: {
                        Label("Stop opnemen", systemImage: "stop.circle")
                    }
                } else {
                    Button { capture.start() } label: {
                        Label("Opnemen", systemImage: "mic.circle")
                    }.disabled(capture.requestingPermission || capture.isPlaying)
                }
                if capture.hasAudio && !capture.isRecording {
                    Button { capture.playOrStop() } label: {
                        Label(capture.isPlaying ? "Stop afspelen" : "Terugluisteren",
                              systemImage: capture.isPlaying ? "stop.circle" : "play.circle")
                    }
                    Button("Verwijder opname", role: .destructive) { capture.clear() }
                }
            } header: {
                Text("Spraakopname")
            } footer: {
                Text("Maximaal 2 minuten. Alleen lokaal beluisteren; verzending, transcriptie en vertaling zijn nog niet aangesloten. Bij verlaten van dit scherm wordt de opname verwijderd.")
            }
        }
        .navigationTitle("Inspreken")
        .onReceive(tick) { _ in capture.refresh() }
        .onChange(of: scenePhase) { _, phase in
            if phase != .active { capture.stopActiveAudio() }
            if phase == .background { capture.clear() }
        }
        .onDisappear { capture.clear() }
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
        let url = FileManager.default.temporaryDirectory.appendingPathComponent("onsite-voice-\(UUID().uuidString).m4a")
        file = url
        do {
            // Recover abandoned temporary previews after a previous process termination.
            let folder = FileManager.default.temporaryDirectory
            for old in (try? FileManager.default.contentsOfDirectory(at: folder, includingPropertiesForKeys: nil)) ?? [] {
                if old.lastPathComponent.hasPrefix("onsite-voice-") && old.pathExtension == "m4a" && old != url {
                    try? FileManager.default.removeItem(at: old)
                }
            }
            let session = AVAudioSession.sharedInstance()
            try session.setCategory(.playAndRecord, mode: .default, options: [.defaultToSpeaker])
            try session.setActive(true)
            let audio = try AVAudioRecorder(url: url, settings: [
                AVFormatIDKey: Int(kAudioFormatMPEG4AAC),
                AVSampleRateKey: 16000,
                AVNumberOfChannelsKey: 1,
                AVEncoderAudioQualityKey: AVAudioQuality.medium.rawValue
            ])
            guard audio.prepareToRecord() else { throw CaptureError.unavailable }
            try FileManager.default.setAttributes([.protectionKey: FileProtectionType.complete], ofItemAtPath: url.path)
            guard audio.record(forDuration: 120) else { throw CaptureError.unavailable }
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
