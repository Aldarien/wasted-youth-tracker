//! Two things happen at build time.
//!
//! 1. Windows (MSVC): the executable gets an application manifest with
//!    `requestedExecutionLevel="requireAdministrator"`. Explorer then shows the UAC prompt when the
//!    file is double-clicked, so the MSI that it starts runs with an administrator token (an MSI
//!    on its own cannot ask for that: its enrollment step runs in the starting user's context).
//!    The linker flags need no resource compiler.
//! 2. `WYT_SETUP_MSI=<path>` embeds that MSI into the executable. Without it (a plain
//!    `cargo build` or `cargo test`) the program carries no MSI and says so when started.

use std::{env, fs, path::PathBuf};

fn main() {
    println!("cargo:rerun-if-env-changed=WYT_SETUP_MSI");
    println!("cargo:rerun-if-changed=build.rs");

    if env::var("CARGO_CFG_TARGET_OS").as_deref() == Ok("windows")
        && env::var("CARGO_CFG_TARGET_ENV").as_deref() == Ok("msvc")
    {
        println!("cargo:rustc-link-arg-bins=/MANIFEST:EMBED");
        println!(
            "cargo:rustc-link-arg-bins=/MANIFESTUAC:level='requireAdministrator' uiAccess='false'"
        );
    }

    let out = PathBuf::from(env::var("OUT_DIR").expect("OUT_DIR")).join("payload.rs");
    let source = match env::var("WYT_SETUP_MSI") {
        Ok(path) if !path.is_empty() => {
            let abs = fs::canonicalize(&path)
                .unwrap_or_else(|e| panic!("WYT_SETUP_MSI={path} cannot be used: {e}"));
            println!("cargo:rerun-if-changed={}", abs.display());
            // `include_bytes!` wants a plain string literal: escape for Rust source.
            let lit = abs
                .to_string_lossy()
                .replace('\\', "\\\\")
                .replace('"', "\\\"");
            format!("pub static MSI: Option<&[u8]> = Some(include_bytes!(\"{lit}\"));\n")
        }
        _ => "pub static MSI: Option<&[u8]> = None;\n".to_string(),
    };
    fs::write(out, source).expect("write payload.rs");
}
