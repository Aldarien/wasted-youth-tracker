//! Device key handling (P3-7.1): Ed25519 key generation on first run behind a [`KeyStore`].
//!
//! The private key is a 32-byte seed. Storage backends implement [`KeyStore`]; the in-memory
//! one is for tests, the file-backed one lives in [`crate::store`].

use std::fmt;
use std::sync::Mutex;

use ed25519_dalek::SigningKey;

/// Why a key operation failed. Messages never contain key material.
#[derive(Debug)]
pub enum KeyError {
    /// The OS random number generator failed.
    Rng(String),
    /// The storage backend failed (I/O, DPAPI, ...).
    Storage(String),
    /// Stored bytes are not a valid key (corrupt, wrong size, or unprotect failed).
    Corrupt(String),
}

impl fmt::Display for KeyError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            KeyError::Rng(m) => write!(f, "random number generator failed: {m}"),
            KeyError::Storage(m) => write!(f, "key storage failed: {m}"),
            KeyError::Corrupt(m) => write!(f, "stored key is unusable: {m}"),
        }
    }
}

impl std::error::Error for KeyError {}

pub type Result<T> = std::result::Result<T, KeyError>;

/// Persistent home of the device's private key seed.
pub trait KeyStore {
    /// The stored key, or `None` when none was ever saved.
    fn load(&self) -> Result<Option<SigningKey>>;
    /// Persist the key, replacing any existing one.
    fn save(&self, key: &SigningKey) -> Result<()>;
}

/// Source of the 32 random bytes of a new seed.
pub trait SeedSource {
    fn seed(&mut self) -> Result<[u8; 32]>;
}

/// Operating-system RNG (`BCryptGenRandom` on Windows, `getrandom(2)` on Linux).
#[derive(Debug, Clone, Copy, Default)]
pub struct OsSeed;

impl SeedSource for OsSeed {
    fn seed(&mut self) -> Result<[u8; 32]> {
        let mut seed = [0u8; 32];
        getrandom::getrandom(&mut seed).map_err(|e| KeyError::Rng(e.to_string()))?;
        Ok(seed)
    }
}

/// Generate a fresh key from `source`.
pub fn generate(source: &mut dyn SeedSource) -> Result<SigningKey> {
    Ok(SigningKey::from_bytes(&source.seed()?))
}

/// The stored key, or a newly generated and saved one on first run. The bool is `true` when a
/// key was created. A key that exists but cannot be read is an error, never silently replaced:
/// replacing it would orphan the enrolled device.
pub fn load_or_create(
    store: &dyn KeyStore,
    source: &mut dyn SeedSource,
) -> Result<(SigningKey, bool)> {
    if let Some(key) = store.load()? {
        return Ok((key, false));
    }
    let key = generate(source)?;
    store.save(&key)?;
    Ok((key, true))
}

/// In-memory store for tests.
#[derive(Default)]
pub struct InMemoryKeyStore {
    seed: Mutex<Option<[u8; 32]>>,
}

impl fmt::Debug for InMemoryKeyStore {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str("InMemoryKeyStore { .. }")
    }
}

impl KeyStore for InMemoryKeyStore {
    fn load(&self) -> Result<Option<SigningKey>> {
        let seed = self.seed.lock().expect("key store lock");
        Ok(seed.as_ref().map(SigningKey::from_bytes))
    }

    fn save(&self, key: &SigningKey) -> Result<()> {
        *self.seed.lock().expect("key store lock") = Some(key.to_bytes());
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    struct Counter(u8);

    impl SeedSource for Counter {
        fn seed(&mut self) -> Result<[u8; 32]> {
            self.0 += 1;
            Ok([self.0; 32])
        }
    }

    #[test]
    fn os_seed_is_not_constant() {
        let mut s = OsSeed;
        assert_ne!(s.seed().unwrap(), s.seed().unwrap());
    }

    #[test]
    fn first_run_creates_and_saves() {
        let store = InMemoryKeyStore::default();
        let (key, created) = load_or_create(&store, &mut Counter(0)).unwrap();
        assert!(created);
        assert_eq!(key.to_bytes(), [1; 32]);
        assert_eq!(store.load().unwrap().unwrap().to_bytes(), [1; 32]);
    }

    #[test]
    fn second_run_reuses_the_stored_key() {
        let store = InMemoryKeyStore::default();
        load_or_create(&store, &mut Counter(0)).unwrap();
        let (key, created) = load_or_create(&store, &mut Counter(10)).unwrap();
        assert!(!created);
        assert_eq!(key.to_bytes(), [1; 32]);
    }

    struct BrokenStore;

    impl KeyStore for BrokenStore {
        fn load(&self) -> Result<Option<SigningKey>> {
            Err(KeyError::Corrupt("bad".into()))
        }
        fn save(&self, _: &SigningKey) -> Result<()> {
            panic!("must not overwrite an unreadable key");
        }
    }

    #[test]
    fn unreadable_key_is_never_replaced() {
        assert!(load_or_create(&BrokenStore, &mut Counter(0)).is_err());
    }

    #[test]
    fn debug_output_has_no_key_material() {
        let store = InMemoryKeyStore::default();
        load_or_create(&store, &mut Counter(0)).unwrap();
        assert!(!format!("{store:?}").contains('1'));
    }
}
