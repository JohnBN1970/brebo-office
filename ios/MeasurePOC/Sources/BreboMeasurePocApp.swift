import SwiftUI

@main
struct BreboMeasurePocApp: App {
    var body: some Scene {
        WindowGroup {
            TabView {
                ScanContentView()
                    .tabItem {
                        Label("Inmeten", systemImage: "ruler")
                    }

                MeasureKozijnWorkspace()
                    .tabItem {
                        Label("Kozijnopname", systemImage: "rectangle.and.pencil.and.ellipsis")
                    }
            }
        }
    }
}
