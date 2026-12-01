# client-rs

Rust replacement for the AutoHotkey client (see `../docs/IMPROVEMENT-PLAN.md`, Phase 3, and the
behavior spec in `../docs/client-behavior.md`).

| Crate | Purpose |
|-------|---------|
| `wyt-core` | Pure logic with no OS calls: clock, protocol types, enforcement state machine. Everything here is unit tested on any platform. |
| `wyt-ipc` | Message types and codec for the service <-> session helper named pipe. |
| `wyt-service` | Windows service (runs as SYSTEM): sampling, server communication, enforcement. See `crates/service/README.md` (also the Windows-target lint recipe and the manual Windows checklist). |
| `wyt-helper` | Per-session helper: dialogs, sounds, status window, reports the Windows account. |
| `wyt-installer` | MSI custom actions (enroll at install, parent-only uninstall), WiX source, build/sign scripts. See `../docs/client-installer.md` and `crates/installer/MANUAL-CHECKS.md`. |

## Checks

```
cargo fmt --all --check
cargo clippy --workspace --all-targets -- -D warnings
cargo test --workspace
```

CI runs the same on Windows (`.github/workflows/client-rs.yml`).
