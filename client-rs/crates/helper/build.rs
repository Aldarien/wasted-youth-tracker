//! Windows: the helper executable gets the logo (branding/logo.ico) as its icon, so Explorer and the
//! windows it opens show it. Other targets need nothing.

use std::{env, fs, path::PathBuf};

fn main() {
    println!("cargo:rerun-if-changed=build.rs");
    println!("cargo:rerun-if-changed=../../../branding/logo.ico");
    if env::var("CARGO_CFG_TARGET_OS").as_deref() != Ok("windows") {
        return;
    }
    let manifest = PathBuf::from(env::var("CARGO_MANIFEST_DIR").expect("CARGO_MANIFEST_DIR"));
    // The resource compiler wants forward slashes and no \?\ prefix, so no canonicalize.
    let icon = manifest.join("../../../branding/logo.ico");
    let icon = icon.to_string_lossy().replace('\\', "/");
    let rc = PathBuf::from(env::var("OUT_DIR").expect("OUT_DIR")).join("icon.rc");
    // Resource id 1 is what the window class asks for (win.rs) and what Explorer shows.
    fs::write(&rc, format!("1 ICON \"{icon}\"\n")).expect("write icon.rc");
    embed_resource::compile_for(&rc, ["wyt-helper"], embed_resource::NONE);
}
