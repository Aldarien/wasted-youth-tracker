//! Request signer for the v1 API (`docs/api/v1.md` section 3).
//!
//! Canonical string (LF-joined, no trailing newline):
//! `WYT-V1 \n METHOD \n PATH \n TIMESTAMP \n NONCE \n lower-hex SHA-256(body)`.
//! Headers carry base64url (no padding) nonce and signature. No I/O: the secret key is passed in
//! by value, the time comes from a [`Clock`] and nonces from a [`NonceSource`].

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signer as _, SigningKey};
use sha2::{Digest, Sha256};
use std::fmt::Write as _;

use crate::clock::Clock;

/// Domain separator, first line of the canonical string.
pub const DOMAIN: &str = "WYT-V1";

pub const HEADER_DEVICE: &str = "X-WYT-Device";
pub const HEADER_TIMESTAMP: &str = "X-WYT-Timestamp";
pub const HEADER_NONCE: &str = "X-WYT-Nonce";
pub const HEADER_SIGNATURE: &str = "X-WYT-Signature";

/// Source of fresh nonces: 16 to 64 random bytes per call. The real implementation (OS CSPRNG)
/// lives outside this crate; tests inject fixed bytes.
pub trait NonceSource {
    fn next_nonce(&mut self) -> Vec<u8>;
}

/// The four `X-WYT-*` header values for one request.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct SignedHeaders {
    /// Absent for `/v1/enroll`.
    pub device: Option<u64>,
    pub timestamp: String,
    pub nonce: String,
    pub signature: String,
}

impl SignedHeaders {
    /// `(name, value)` pairs ready to attach to the HTTP request.
    pub fn pairs(&self) -> Vec<(&'static str, String)> {
        let mut v = Vec::with_capacity(4);
        if let Some(id) = self.device {
            v.push((HEADER_DEVICE, id.to_string()));
        }
        v.push((HEADER_TIMESTAMP, self.timestamp.clone()));
        v.push((HEADER_NONCE, self.nonce.clone()));
        v.push((HEADER_SIGNATURE, self.signature.clone()));
        v
    }
}

/// Lower-case hex SHA-256 of `body`.
pub fn body_sha256_hex(body: &[u8]) -> String {
    let digest = Sha256::digest(body);
    let mut s = String::with_capacity(64);
    for b in digest {
        let _ = write!(s, "{b:02x}");
    }
    s
}

/// Build the canonical string. `path` is the request target as sent, including any `?query`.
pub fn canonical_string(
    method: &str,
    path: &str,
    timestamp: &str,
    nonce: &str,
    body: &[u8],
) -> String {
    format!(
        "{DOMAIN}\n{}\n{path}\n{timestamp}\n{nonce}\n{}",
        method.to_ascii_uppercase(),
        body_sha256_hex(body)
    )
}

/// Base64url (no padding) of the public key, as sent in `/v1/enroll`.
pub fn encode_public_key(key: &SigningKey) -> String {
    URL_SAFE_NO_PAD.encode(key.verifying_key().as_bytes())
}

/// Signs requests with a device key.
#[derive(Debug)]
pub struct RequestSigner<C: Clock, N: NonceSource> {
    key: SigningKey,
    clock: C,
    nonces: N,
}

impl<C: Clock, N: NonceSource> RequestSigner<C, N> {
    pub fn new(key: SigningKey, clock: C, nonces: N) -> Self {
        Self { key, clock, nonces }
    }

    pub fn public_key(&self) -> String {
        encode_public_key(&self.key)
    }

    /// Sign one request: stamps the current clock time and a fresh nonce. `device` is `None`
    /// only for `/v1/enroll`.
    pub fn sign(
        &mut self,
        device: Option<u64>,
        method: &str,
        path: &str,
        body: &[u8],
    ) -> SignedHeaders {
        let timestamp = self.clock.now().to_string();
        let nonce = URL_SAFE_NO_PAD.encode(self.nonces.next_nonce());
        let canonical = canonical_string(method, path, &timestamp, &nonce, body);
        let signature = URL_SAFE_NO_PAD.encode(self.key.sign(canonical.as_bytes()).to_bytes());
        SignedHeaders {
            device,
            timestamp,
            nonce,
            signature,
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::clock::FakeClock;
    use serde_json::Value;

    /// Vectors shared with the PHP `SignatureVerifier` tests.
    const VECTORS: &str = include_str!("../../../../docs/api/fixtures/signature-vectors.json");

    struct FixedNonce(Vec<u8>);

    impl NonceSource for FixedNonce {
        fn next_nonce(&mut self) -> Vec<u8> {
            self.0.clone()
        }
    }

    fn fixture() -> Value {
        serde_json::from_str(VECTORS).unwrap()
    }

    fn signing_key(fx: &Value) -> SigningKey {
        let seed = URL_SAFE_NO_PAD
            .decode(fx["keypair"]["seed"].as_str().unwrap())
            .unwrap();
        SigningKey::from_bytes(&seed.try_into().unwrap())
    }

    #[test]
    fn public_key_matches_fixture() {
        let fx = fixture();
        assert_eq!(
            encode_public_key(&signing_key(&fx)),
            fx["keypair"]["public_key"].as_str().unwrap()
        );
    }

    #[test]
    fn secret_key_in_fixture_is_seed_then_public_key() {
        let fx = fixture();
        let secret = URL_SAFE_NO_PAD
            .decode(fx["keypair"]["secret_key"].as_str().unwrap())
            .unwrap();
        assert_eq!(secret, signing_key(&fx).to_keypair_bytes());
    }

    #[test]
    fn reproduces_every_vector_byte_for_byte() {
        let fx = fixture();
        let vectors = fx["vectors"].as_array().unwrap();
        assert!(vectors.len() >= 3);
        for v in vectors {
            let s = |k: &str| v[k].as_str().unwrap();
            let name = s("name");
            let body = s("body").as_bytes();

            assert_eq!(body_sha256_hex(body), s("body_sha256"), "{name}: hash");
            assert_eq!(
                canonical_string(s("method"), s("path"), s("timestamp"), s("nonce"), body),
                s("canonical_string"),
                "{name}: canonical"
            );

            // Full signer path: clock and nonce injected; the nonce string in the fixture is
            // the base64url of the random bytes.
            let nonce_bytes = URL_SAFE_NO_PAD.decode(s("nonce")).unwrap();
            let clock = FakeClock::new(s("timestamp").parse().unwrap());
            let mut signer = RequestSigner::new(signing_key(&fx), clock, FixedNonce(nonce_bytes));
            let h = signer.sign(Some(7), s("method"), s("path"), body);
            assert_eq!(h.timestamp, s("timestamp"), "{name}: timestamp");
            assert_eq!(h.nonce, s("nonce"), "{name}: nonce");
            assert_eq!(h.signature, s("signature"), "{name}: signature");
        }
    }

    #[test]
    fn headers_include_device_only_when_enrolled() {
        let fx = fixture();
        let mut signer = RequestSigner::new(
            signing_key(&fx),
            FakeClock::new(1_767_225_600),
            FixedNonce(vec![7; 16]),
        );
        let names = |h: SignedHeaders| -> Vec<&'static str> {
            h.pairs().into_iter().map(|(n, _)| n).collect()
        };
        assert_eq!(
            names(signer.sign(None, "POST", "/v1/enroll", b"{}")),
            [HEADER_TIMESTAMP, HEADER_NONCE, HEADER_SIGNATURE]
        );
        let h = signer.sign(Some(7), "GET", "/v1/config?sid=x", b"");
        assert_eq!(h.pairs()[0], (HEADER_DEVICE, "7".to_string()));
        assert_eq!(names(h).len(), 4);
    }

    #[test]
    fn method_is_upper_cased_in_canonical_string() {
        assert_eq!(
            canonical_string("get", "/v1/config", "1", "n", b""),
            canonical_string("GET", "/v1/config", "1", "n", b"")
        );
    }

    #[test]
    fn timestamp_follows_the_clock() {
        let fx = fixture();
        let clock = FakeClock::new(100);
        let mut signer =
            RequestSigner::new(signing_key(&fx), clock.clone(), FixedNonce(vec![1; 16]));
        assert_eq!(signer.sign(None, "GET", "/v1/x", b"").timestamp, "100");
        clock.advance(15);
        assert_eq!(signer.sign(None, "GET", "/v1/x", b"").timestamp, "115");
    }
}
