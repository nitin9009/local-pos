fn main() {
    // The app's own commands are listed here, so each must also be allowed in
    // capabilities/default.json: nothing reaches Rust unless it is named twice.
    tauri_build::try_build(
        tauri_build::Attributes::new()
            .app_manifest(tauri_build::AppManifest::new().commands(&["app_info", "client_log"])),
    )
    .expect("tauri-build failed");
}
