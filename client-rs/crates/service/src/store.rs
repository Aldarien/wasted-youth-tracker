//! File-backed [`KeyStore`] (P3-7.2).
//!
//! The 32-byte seed is passed through a [`Protector`] and written to one file in the data
//! directory (`%ProgramData%\WYT\device.key`). On Windows the protector is DPAPI with machine
//! scope and the directory gets an ACL for SYSTEM and Administrators only (see `win_store`).
//! DPAPI machine scope alone lets any local process decrypt, so the ACL is the real barrier.

use std::fmt;
use std::fs;
use std::io::Write as _;
use std::path::{Path, PathBuf};

use ed25519_dalek::SigningKey;

use crate::keys::{KeyError, KeyStore, Result};

/// Name of the key file inside the data directory.
pub const KEY_FILE: &str = "device.key";

/// Reversible transformation applied to the seed before it touches the disk.
pub trait Protector {
    fn protect(&self, plain: &[u8]) -> Result<Vec<u8>>;
    fn unprotect(&self, protected: &[u8]) -> Result<Vec<u8>>;
}

/// Stores the protected seed in `dir/device.key`.
pub struct FileKeyStore<P: Protector> {
    path: PathBuf,
    protector: P,
}

impl<P: Protector> fmt::Debug for FileKeyStore<P> {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("FileKeyStore")
            .field("path", &self.path)
            .finish_non_exhaustive()
    }
}

impl<P: Protector> FileKeyStore<P> {
    pub fn new(dir: &Path, protector: P) -> Self {
        Self {
            path: dir.join(KEY_FILE),
            protector,
        }
    }

    pub fn path(&self) -> &Path {
        &self.path
    }
}

fn io_err(what: &str, e: &std::io::Error) -> KeyError {
    KeyError::Storage(format!("{what}: {e}"))
}

impl<P: Protector> KeyStore for FileKeyStore<P> {
    fn load(&self) -> Result<Option<SigningKey>> {
        let blob = match fs::read(&self.path) {
            Ok(b) => b,
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(io_err("read key file", &e)),
        };
        let plain = self.protector.unprotect(&blob)?;
        let seed: [u8; 32] = plain
            .as_slice()
            .try_into()
            .map_err(|_| KeyError::Corrupt(format!("expected 32 bytes, got {}", plain.len())))?;
        Ok(Some(SigningKey::from_bytes(&seed)))
    }

    fn save(&self, key: &SigningKey) -> Result<()> {
        let blob = self.protector.protect(&key.to_bytes())?;
        write_atomic(&self.path, &blob)
    }
}

/// Write `data` to `path` through a temporary file and rename, so a crash never leaves a
/// half-written key.
pub fn write_atomic(path: &Path, data: &[u8]) -> Result<()> {
    let mut tmp = path.as_os_str().to_owned();
    tmp.push(".tmp");
    let tmp = PathBuf::from(tmp);
    let result = (|| -> std::io::Result<()> {
        let mut f = fs::File::create(&tmp)?;
        f.write_all(data)?;
        f.sync_all()?;
        fs::rename(&tmp, path)
    })();
    if let Err(e) = result {
        let _ = fs::remove_file(&tmp);
        return Err(io_err("write key file", &e));
    }
    Ok(())
}

/// Development-only protector that stores the seed as is. Never use on a child's machine; the
/// Windows service uses DPAPI instead. Exists so `--console` works on Linux against a dev server.
#[derive(Debug, Clone, Copy, Default)]
pub struct PlainProtector;

impl Protector for PlainProtector {
    fn protect(&self, plain: &[u8]) -> Result<Vec<u8>> {
        Ok(plain.to_vec())
    }
    fn unprotect(&self, protected: &[u8]) -> Result<Vec<u8>> {
        Ok(protected.to_vec())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::keys::{load_or_create, SeedSource};

    /// Reversible but not the identity, so tests prove the protector is really applied.
    struct XorProtector;

    impl Protector for XorProtector {
        fn protect(&self, plain: &[u8]) -> Result<Vec<u8>> {
            Ok(plain.iter().map(|b| b ^ 0xA5).collect())
        }
        fn unprotect(&self, protected: &[u8]) -> Result<Vec<u8>> {
            self.protect(protected)
        }
    }

    struct Fixed;

    impl SeedSource for Fixed {
        fn seed(&mut self) -> Result<[u8; 32]> {
            Ok([7; 32])
        }
    }

    #[test]
    fn missing_file_means_no_key() {
        let dir = tempfile::tempdir().unwrap();
        let store = FileKeyStore::new(dir.path(), XorProtector);
        assert!(store.load().unwrap().is_none());
    }

    #[test]
    fn roundtrip_and_file_holds_protected_bytes_only() {
        let dir = tempfile::tempdir().unwrap();
        let store = FileKeyStore::new(dir.path(), XorProtector);
        let (key, created) = load_or_create(&store, &mut Fixed).unwrap();
        assert!(created);
        let on_disk = fs::read(store.path()).unwrap();
        assert_eq!(on_disk, vec![7 ^ 0xA5; 32]);
        assert_ne!(on_disk, key.to_bytes());
        let again = FileKeyStore::new(dir.path(), XorProtector);
        assert_eq!(again.load().unwrap().unwrap().to_bytes(), key.to_bytes());
    }

    #[test]
    fn wrong_size_is_corrupt_not_replaced() {
        let dir = tempfile::tempdir().unwrap();
        let store = FileKeyStore::new(dir.path(), PlainProtector);
        fs::write(store.path(), b"short").unwrap();
        assert!(matches!(store.load(), Err(KeyError::Corrupt(_))));
        assert!(load_or_create(&store, &mut Fixed).is_err());
        assert_eq!(fs::read(store.path()).unwrap(), b"short");
    }

    #[test]
    fn save_leaves_no_temp_file() {
        let dir = tempfile::tempdir().unwrap();
        let store = FileKeyStore::new(dir.path(), PlainProtector);
        load_or_create(&store, &mut Fixed).unwrap();
        let names: Vec<_> = fs::read_dir(dir.path())
            .unwrap()
            .map(|e| e.unwrap().file_name())
            .collect();
        assert_eq!(names, [KEY_FILE]);
    }
}
