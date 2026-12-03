//! The Windows side of the site filter: which session a connection to the proxy comes from, and
//! the registry and file settings that point the browsers at it.

use std::net::{Ipv4Addr, SocketAddr};
use std::path::{Path, PathBuf};

use windows::core::{w, PCWSTR};
use windows::Win32::Foundation::ERROR_INSUFFICIENT_BUFFER;
use windows::Win32::NetworkManagement::IpHelper::{
    GetExtendedTcpTable, TCP_TABLE_OWNER_PID_CONNECTIONS,
};
use windows::Win32::Networking::WinSock::AF_INET;
use windows::Win32::System::Registry::{
    RegCloseKey, RegCreateKeyExW, RegDeleteValueW, RegOpenKeyExW, RegQueryValueExW, RegSetValueExW,
    HKEY, HKEY_LOCAL_MACHINE, KEY_READ, KEY_WOW64_64KEY, KEY_WRITE, REG_OPTION_NON_VOLATILE,
    REG_SZ, REG_VALUE_TYPE,
};
use windows::Win32::System::RemoteDesktop::ProcessIdToSessionId;

use crate::filter::policy::{
    apply_firefox, chromium_values, firefox_install_dirs, remove_firefox, CHROMIUM_POLICY_KEYS,
};
use crate::filter::{BrowserSettings, PeerResolver};

/// Finds the session of a connection through the system's TCP table: the connection from the
/// client's port to the proxy's port belongs to a process, and the process to a session.
#[derive(Debug, Clone, Copy, Default)]
pub struct TcpPeers;

impl PeerResolver for TcpPeers {
    fn session_of(&self, peer: SocketAddr, proxy_port: u16) -> Option<u32> {
        let SocketAddr::V4(peer) = peer else {
            return None;
        };
        let pid = owning_pid(*peer.ip(), peer.port(), proxy_port)?;
        let mut session = 0u32;
        // SAFETY: plain query; `session` outlives the call.
        unsafe { ProcessIdToSessionId(pid, &mut session) }.ok()?;
        Some(session)
    }
}

/// The process that owns the connection `local_ip:local_port -> 127.0.0.1:remote_port`.
fn owning_pid(local_ip: Ipv4Addr, local_port: u16, remote_port: u16) -> Option<u32> {
    let mut size = 0u32;
    let mut buf: Vec<u8> = Vec::new();
    for _ in 0..4 {
        let pointer = (!buf.is_empty()).then(|| buf.as_mut_ptr().cast());
        // SAFETY: `buf` is at least `size` bytes long whenever its pointer is passed.
        let status = unsafe {
            GetExtendedTcpTable(
                pointer,
                &mut size,
                false,
                u32::from(AF_INET.0),
                TCP_TABLE_OWNER_PID_CONNECTIONS,
                0,
            )
        };
        if status == 0 {
            return find_pid(&buf, local_ip, local_port, remote_port);
        }
        if status != ERROR_INSUFFICIENT_BUFFER.0 {
            return None;
        }
        // The table can grow between the two calls: leave room.
        buf = vec![0u8; size as usize + 4096];
    }
    None
}

/// `MIB_TCPTABLE_OWNER_PID`: a count, then rows of six `u32`: state, local address, local port,
/// remote address, remote port, owning process. Addresses and the low 16 bits of ports are in
/// network byte order.
fn find_pid(table: &[u8], ip: Ipv4Addr, port: u16, remote_port: u16) -> Option<u32> {
    let word = |at: usize| -> Option<u32> {
        table
            .get(at..at + 4)
            .map(|b| u32::from_ne_bytes([b[0], b[1], b[2], b[3]]))
    };
    let count = word(0)? as usize;
    for i in 0..count {
        let row = 4 + i * 24;
        let local_ip = Ipv4Addr::from(u32::from_be(word(row + 4)?));
        let local_port = u16::from_be((word(row + 8)? & 0xFFFF) as u16);
        let remote = u16::from_be((word(row + 16)? & 0xFFFF) as u16);
        if local_ip == ip && local_port == port && remote == remote_port {
            return word(row + 20);
        }
    }
    None
}

fn wide(text: &str) -> Vec<u16> {
    text.encode_utf16().chain(std::iter::once(0)).collect()
}

/// An open registry key; closed when dropped.
struct Key(HKEY);

impl Drop for Key {
    fn drop(&mut self) {
        // SAFETY: the handle was opened by us and is closed once.
        let _ = unsafe { RegCloseKey(self.0) };
    }
}

fn create_key(path: &str) -> Result<Key, String> {
    let path = wide(path);
    let mut key = HKEY::default();
    // SAFETY: `path` is NUL terminated and `key` receives the handle.
    let status = unsafe {
        RegCreateKeyExW(
            HKEY_LOCAL_MACHINE,
            PCWSTR(path.as_ptr()),
            0,
            PCWSTR::null(),
            REG_OPTION_NON_VOLATILE,
            KEY_READ | KEY_WRITE | KEY_WOW64_64KEY,
            None,
            &mut key,
            None,
        )
    };
    status.ok().map(|()| Key(key)).map_err(|e| e.to_string())
}

fn open_key(path: &str) -> Option<Key> {
    let path = wide(path);
    let mut key = HKEY::default();
    // SAFETY: `path` is NUL terminated and `key` receives the handle.
    unsafe {
        RegOpenKeyExW(
            HKEY_LOCAL_MACHINE,
            PCWSTR(path.as_ptr()),
            0,
            KEY_READ | KEY_WRITE | KEY_WOW64_64KEY,
            &mut key,
        )
    }
    .ok()
    .ok()
    .map(|()| Key(key))
}

fn read_string(key: &Key, name: PCWSTR) -> Option<String> {
    let mut kind = REG_VALUE_TYPE::default();
    let mut size = 0u32;
    // SAFETY: the first call only asks for the size.
    unsafe { RegQueryValueExW(key.0, name, None, Some(&mut kind), None, Some(&mut size)) }
        .ok()
        .ok()?;
    if kind != REG_SZ || size == 0 {
        return None;
    }
    let mut data = vec![0u8; size as usize];
    // SAFETY: `data` has the size the first call asked for.
    unsafe {
        RegQueryValueExW(
            key.0,
            name,
            None,
            Some(&mut kind),
            Some(data.as_mut_ptr()),
            Some(&mut size),
        )
    }
    .ok()
    .ok()?;
    let units: Vec<u16> = data
        .chunks_exact(2)
        .map(|c| u16::from_le_bytes([c[0], c[1]]))
        .take_while(|u| *u != 0)
        .collect();
    Some(String::from_utf16_lossy(&units))
}

fn write_string(key: &Key, name: &str, value: &str) -> Result<(), String> {
    let name = wide(name);
    let data: Vec<u8> = wide(value).iter().flat_map(|u| u.to_le_bytes()).collect();
    // SAFETY: `name` is NUL terminated and `data` holds the value with its terminator.
    unsafe { RegSetValueExW(key.0, PCWSTR(name.as_ptr()), 0, REG_SZ, Some(&data)) }
        .ok()
        .map_err(|e| e.to_string())
}

fn apply_chromium(port: u16) -> Vec<String> {
    let mut report = Vec::new();
    for path in CHROMIUM_POLICY_KEYS {
        let key = match create_key(path) {
            Ok(k) => k,
            Err(e) => {
                report.push(format!("HKLM\\{path}: {e}"));
                continue;
            }
        };
        let mut changed = false;
        for (name, value) in chromium_values(port) {
            let wname = wide(name);
            if read_string(&key, PCWSTR(wname.as_ptr())).as_deref() == Some(value.as_str()) {
                continue;
            }
            match write_string(&key, name, &value) {
                Ok(()) => changed = true,
                Err(e) => report.push(format!("HKLM\\{path}\\{name}: {e}")),
            }
        }
        if changed {
            report.push(format!("HKLM\\{path}: proxy and DNS settings written"));
        }
    }
    report
}

fn remove_chromium(port: u16) -> Vec<String> {
    let mut report = Vec::new();
    for path in CHROMIUM_POLICY_KEYS {
        let Some(key) = open_key(path) else {
            continue;
        };
        // Only when the proxy is ours: someone else's setting stays.
        let ours = read_string(&key, w!("ProxyServer")).as_deref()
            == Some(format!("127.0.0.1:{port}").as_str());
        if !ours {
            continue;
        }
        for (name, _) in chromium_values(port) {
            let wname = wide(name);
            // SAFETY: `wname` is NUL terminated; a missing value is not an error that matters.
            let _ = unsafe { RegDeleteValueW(key.0, PCWSTR(wname.as_ptr())) };
        }
        report.push(format!("HKLM\\{path}: our settings removed"));
    }
    report
}

/// The folders programs are installed in: `%ProgramFiles%`, its 32 bit sibling and `%ProgramW6432%`.
fn program_dirs() -> Vec<PathBuf> {
    let mut dirs: Vec<PathBuf> = Vec::new();
    for var in ["ProgramFiles", "ProgramW6432", "ProgramFiles(x86)"] {
        if let Some(dir) = std::env::var_os(var).map(PathBuf::from) {
            if !dirs.contains(&dir) {
                dirs.push(dir);
            }
        }
    }
    dirs
}

/// Where Windows says these programs are (`App Paths`), for installs outside Program Files.
fn registered_programs() -> Vec<PathBuf> {
    let mut found = Vec::new();
    for program in [
        "firefox.exe",
        "librewolf.exe",
        "waterfox.exe",
        "floorp.exe",
        "mullvadbrowser.exe",
        "zen.exe",
    ] {
        let path = format!(r"SOFTWARE\Microsoft\Windows\CurrentVersion\App Paths\{program}");
        let Some(key) = open_key(&path) else {
            continue;
        };
        if let Some(exe) = read_string(&key, PCWSTR::null()) {
            found.push(PathBuf::from(exe.trim_matches('"')));
        }
    }
    found
}

fn firefox_dirs() -> Vec<PathBuf> {
    firefox_install_dirs(&program_dirs(), &registered_programs(), &|p: &Path| {
        p.is_file()
    })
}

/// The registry and file settings of the browsers on this PC.
#[derive(Debug, Clone, Copy, Default)]
pub struct WinBrowserSettings;

impl BrowserSettings for WinBrowserSettings {
    fn apply(&self, port: u16) -> Vec<String> {
        let mut report = apply_chromium(port);
        report.extend(apply_firefox(&firefox_dirs(), port));
        report
    }

    fn remove(&self, port: u16) -> Vec<String> {
        let mut report = remove_chromium(port);
        report.extend(remove_firefox(&firefox_dirs(), port));
        report
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn table(rows: &[(Ipv4Addr, u16, Ipv4Addr, u16, u32)]) -> Vec<u8> {
        let mut out = (rows.len() as u32).to_ne_bytes().to_vec();
        for (lip, lport, rip, rport, pid) in rows {
            for word in [
                5u32,
                u32::from(*lip).to_be(),
                u32::from(lport.to_be()),
                u32::from(*rip).to_be(),
                u32::from(rport.to_be()),
                *pid,
            ] {
                out.extend(word.to_ne_bytes());
            }
        }
        out
    }

    #[test]
    fn the_owner_of_a_connection_is_read_from_the_tcp_table() {
        let lo = Ipv4Addr::LOCALHOST;
        let t = table(&[
            (lo, 50001, lo, 443, 11),
            (lo, 50002, lo, 17180, 222),
            (lo, 50003, lo, 17180, 333),
        ]);
        assert_eq!(find_pid(&t, lo, 50003, 17180), Some(333));
        assert_eq!(find_pid(&t, lo, 50002, 17180), Some(222));
        assert_eq!(find_pid(&t, lo, 50001, 17180), None, "another remote port");
        assert_eq!(find_pid(&t, lo, 59999, 17180), None);
        assert_eq!(find_pid(&[], lo, 1, 1), None);
        assert_eq!(
            find_pid(&[9, 0, 0, 0], lo, 1, 1),
            None,
            "a count without rows"
        );
    }
}
