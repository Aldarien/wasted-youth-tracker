//! Windows key protection (P3-7.2): DPAPI machine scope and the data directory ACL.
//!
//! Every `unsafe` block sits in a small function with a `// SAFETY:` comment. Needs a real
//! Windows machine to verify; see `README.md`.

use std::path::Path;

use windows::core::{w, PCWSTR};
use windows::Win32::Foundation::{LocalFree, HLOCAL};
use windows::Win32::Security::Authorization::{
    ConvertStringSecurityDescriptorToSecurityDescriptorW, SetNamedSecurityInfoW, SDDL_REVISION_1,
    SE_FILE_OBJECT,
};
use windows::Win32::Security::Cryptography::{
    CryptProtectData, CryptUnprotectData, CRYPTPROTECT_LOCAL_MACHINE, CRYPTPROTECT_UI_FORBIDDEN,
    CRYPT_INTEGER_BLOB,
};
use windows::Win32::Security::{
    GetSecurityDescriptorDacl, ACL, DACL_SECURITY_INFORMATION, PROTECTED_DACL_SECURITY_INFORMATION,
    PSECURITY_DESCRIPTOR,
};

use crate::keys::{KeyError, Result};
use crate::store::Protector;

/// DACL: full control for SYSTEM (`SY`) and Administrators (`BA`), inherited by files and
/// subfolders (`OICI`); `P` blocks inheritance from `%ProgramData%`, which grants Users read.
const SDDL_ADMINS_ONLY: PCWSTR = w!("D:PAI(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)");

fn os_err(what: &str, e: &windows::core::Error) -> KeyError {
    KeyError::Storage(format!("{what}: {e}"))
}

/// Free memory that Windows allocated with `LocalAlloc`.
fn local_free(ptr: *mut core::ffi::c_void) {
    if !ptr.is_null() {
        // SAFETY: `ptr` came from a Windows API documented to return LocalAlloc memory and is
        // freed exactly once by the caller.
        unsafe {
            let _ = LocalFree(HLOCAL(ptr));
        }
    }
}

/// Copy a Windows-allocated blob into a `Vec` and free the original.
fn take_blob(blob: &CRYPT_INTEGER_BLOB) -> Vec<u8> {
    if blob.pbData.is_null() {
        return Vec::new();
    }
    // SAFETY: on success CryptProtectData/CryptUnprotectData fill `pbData` with `cbData`
    // readable bytes allocated by LocalAlloc.
    let out = unsafe { std::slice::from_raw_parts(blob.pbData, blob.cbData as usize) }.to_vec();
    local_free(blob.pbData.cast());
    out
}

/// DPAPI with `CRYPTPROTECT_LOCAL_MACHINE`: any process on this machine can decrypt, which is
/// why the file also lives in an ACL-restricted directory ([`restrict_dir_to_admins`]).
#[derive(Debug, Clone, Copy, Default)]
pub struct DpapiProtector;

impl Protector for DpapiProtector {
    fn protect(&self, plain: &[u8]) -> Result<Vec<u8>> {
        let input = CRYPT_INTEGER_BLOB {
            cbData: u32::try_from(plain.len()).map_err(|_| KeyError::Storage("too big".into()))?,
            pbData: plain.as_ptr().cast_mut(),
        };
        let mut out = CRYPT_INTEGER_BLOB::default();
        // SAFETY: `input` points at `plain`, alive for the call and only read; `out` is a valid
        // destination that receives a LocalAlloc buffer, which `take_blob` copies and frees.
        unsafe {
            CryptProtectData(
                &input,
                w!("wyt device key"),
                None,
                None,
                None,
                CRYPTPROTECT_LOCAL_MACHINE | CRYPTPROTECT_UI_FORBIDDEN,
                &mut out,
            )
        }
        .map_err(|e| os_err("CryptProtectData", &e))?;
        Ok(take_blob(&out))
    }

    fn unprotect(&self, protected: &[u8]) -> Result<Vec<u8>> {
        let input = CRYPT_INTEGER_BLOB {
            cbData: u32::try_from(protected.len())
                .map_err(|_| KeyError::Corrupt("too big".into()))?,
            pbData: protected.as_ptr().cast_mut(),
        };
        let mut out = CRYPT_INTEGER_BLOB::default();
        // SAFETY: as in `protect`; the description out-parameter is not requested.
        unsafe {
            CryptUnprotectData(
                &input,
                None,
                None,
                None,
                None,
                CRYPTPROTECT_UI_FORBIDDEN,
                &mut out,
            )
        }
        .map_err(|e| KeyError::Corrupt(format!("CryptUnprotectData: {e}")))?;
        Ok(take_blob(&out))
    }
}

/// Create `dir` if needed and replace its ACL with "SYSTEM and Administrators only, inheritance
/// from the parent blocked".
pub fn restrict_dir_to_admins(dir: &Path) -> Result<()> {
    std::fs::create_dir_all(dir).map_err(|e| KeyError::Storage(format!("create data dir: {e}")))?;
    let wide: Vec<u16> = dir
        .as_os_str()
        .to_string_lossy()
        .encode_utf16()
        .chain(std::iter::once(0))
        .collect();

    let mut descriptor = PSECURITY_DESCRIPTOR::default();
    // SAFETY: the SDDL string is a valid constant; `descriptor` receives a LocalAlloc buffer
    // that is freed below after the DACL it contains has been applied.
    unsafe {
        ConvertStringSecurityDescriptorToSecurityDescriptorW(
            SDDL_ADMINS_ONLY,
            SDDL_REVISION_1,
            &mut descriptor,
            None,
        )
    }
    .map_err(|e| os_err("parse SDDL", &e))?;

    let result = apply_dacl(&wide, descriptor);
    local_free(descriptor.0);
    result
}

fn apply_dacl(wide_path: &[u16], descriptor: PSECURITY_DESCRIPTOR) -> Result<()> {
    let mut present = windows::Win32::Foundation::BOOL::default();
    let mut defaulted = windows::Win32::Foundation::BOOL::default();
    let mut acl: *mut ACL = std::ptr::null_mut();
    // SAFETY: `descriptor` is the valid descriptor created by the caller; the out-pointers are
    // valid locals. `acl` points inside `descriptor`, which outlives the next call.
    unsafe { GetSecurityDescriptorDacl(descriptor, &mut present, &mut acl, &mut defaulted) }
        .map_err(|e| os_err("GetSecurityDescriptorDacl", &e))?;
    // SAFETY: `wide_path` is NUL terminated and alive for the call; `acl` is valid (see above).
    let status = unsafe {
        SetNamedSecurityInfoW(
            PCWSTR(wide_path.as_ptr()),
            SE_FILE_OBJECT,
            DACL_SECURITY_INFORMATION | PROTECTED_DACL_SECURITY_INFORMATION,
            None,
            None,
            Some(acl),
            None,
        )
    };
    if status.is_err() {
        return Err(KeyError::Storage(format!(
            "SetNamedSecurityInfoW failed: {}",
            status.0
        )));
    }
    Ok(())
}
