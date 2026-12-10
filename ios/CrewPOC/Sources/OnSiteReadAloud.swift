import AVFoundation
import SwiftUI

enum OnSiteReadAloudPolicy {
    static func languageMatches(requested: String, offered: String) -> Bool {
        let pattern = #"^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$"#
        guard requested.range(of: pattern, options: .regularExpression) != nil,
              offered.range(of: pattern, options: .regularExpression) != nil else { return false }
        let wanted = requested.lowercased().split(separator: "-")
        let available = offered.lowercased().split(separator: "-")
        guard wanted.first == available.first, !["und", "mul", "zxx"].contains(String(wanted[0])) else { return false }
        // Do not guess another script or regional variant. Bare tags may use
        // an installed regional voice of the same language.
        return wanted.count == 1 || wanted == available
    }
    static func usable(_ text: String) -> Bool {
        !text.trimmingCharacters(in: .whitespacesAndNewlines).isEmpty && text.utf8.count <= 16000
    }
}

@MainActor
final class OnSiteReadAloud: ObservableObject {
    @Published private(set) var message = ""
    private let synthesizer = AVSpeechSynthesizer()

    func speak(_ text: String, language: String, deviceToken: String?) {
        stop()
        guard let deviceToken, OnSiteSecureStore.deviceToken() == deviceToken,
              OnSiteConfiguration.isOfficeTest, OnSiteReadAloudPolicy.usable(text) else {
            message = "Deze tekst kan niet worden voorgelezen."; return
        }
        let voices = AVSpeechSynthesisVoice.speechVoices().filter {
            OnSiteReadAloudPolicy.languageMatches(requested: language, offered: $0.language)
        }
        let voice = voices.first(where: { $0.language.caseInsensitiveCompare(language) == .orderedSame }) ?? voices.first
        guard let voice else {
            message = "Geen passende systeemstem beschikbaar voor \(language). Controleer de taalinstellingen."; return
        }
        let utterance = AVSpeechUtterance(string: text)
        utterance.voice = voice
        utterance.rate = AVSpeechUtteranceDefaultSpeechRate
        synthesizer.usesApplicationAudioSession = false
        synthesizer.speak(utterance)
        message = ""
    }

    func stop() {
        synthesizer.stopSpeaking(at: .immediate)
        message = ""
    }
}

@MainActor
struct OnSiteReadAloudButtons: View {
    @ObservedObject var reader: OnSiteReadAloud
    let text: String
    let language: String
    let deviceToken: String?
    var title = "Voorlezen"
    var enabled = true
    var beforeSpeak: () -> Void = {}

    var body: some View {
        HStack {
            Button {
                beforeSpeak()
                reader.speak(text, language: language, deviceToken: deviceToken)
            } label: { Label(title, systemImage: "speaker.wave.2") }
                .buttonStyle(.borderless)
                .disabled(!enabled || !OnSiteReadAloudPolicy.usable(text))
            Spacer()
            Button { reader.stop() } label: { Label("Stop", systemImage: "stop.circle") }
                .buttonStyle(.borderless)
        }
        if !reader.message.isEmpty { Text(reader.message).font(.caption).foregroundStyle(.secondary) }
    }
}
