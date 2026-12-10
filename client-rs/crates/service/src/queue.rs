//! Local queue of samples that could not be sent (P3-10.1, P3-10.2) and the persistence of the
//! limit cache (P3-10.3).
//!
//! The queue is a bounded list of samples in time order. Flushing sends the oldest ones as one
//! batch with an idempotency key (`docs/api/v1.md` "Offline batches"). The key is generated
//! once, **saved with the queue before the request is made** and reused until the server
//! answers 200, so a lost response or a crash between request and acknowledgement cannot record
//! a batch twice: the retry carries the same key and the server answers `duplicate`.
//!
//! Everything goes through a [`BlobStore`], so the logic runs on Linux with
//! [`MemBlobStore`]; [`FileBlobStore`] writes the bytes through a [`Protector`] (DPAPI on
//! Windows, the same as the device key) into the data directory.

use std::collections::VecDeque;
use std::path::{Path, PathBuf};
use std::sync::{Arc, Mutex};

use serde::{Deserialize, Serialize};
use wyt_core::protocol::{AccountRef, RxBatchRequest, RxSample, RxWindow, MAX_BATCH_SAMPLES};

use crate::store::{write_atomic, Protector};

/// Queue file name in the data directory.
pub const QUEUE_FILE: &str = "queue.bin";
/// Limit cache file name in the data directory.
pub const CACHE_FILE: &str = "limits.bin";

/// Samples kept at most (24 h at one sample per 15 s). The oldest are dropped first (CB-210).
pub const MAX_QUEUED_SAMPLES: usize = 5_760;
/// Approximate in-memory/on-disk size bound. The oldest samples are dropped first (CB-210).
pub const MAX_QUEUE_BYTES: usize = 4 * 1024 * 1024;
/// Samples older than this are not worth sending: the server refuses anything older than three
/// days (`RX_BATCH_MAX_AGE_SECONDS`, default 259200), so keep a margin of one hour (CB-211).
pub const MAX_SAMPLE_AGE_SECONDS: i64 = 259_200 - 3_600;

pub type BlobResult<T> = Result<T, String>;

/// One opaque, replaceable blob (a file).
pub trait BlobStore {
    fn load(&self) -> BlobResult<Option<Vec<u8>>>;
    fn save(&self, data: &[u8]) -> BlobResult<()>;
}

impl BlobStore for Box<dyn BlobStore> {
    fn load(&self) -> BlobResult<Option<Vec<u8>>> {
        (**self).load()
    }
    fn save(&self, data: &[u8]) -> BlobResult<()> {
        (**self).save(data)
    }
}

/// In-memory fake; clones share the same bytes, so a test can "restart" the queue.
#[derive(Debug, Clone, Default)]
pub struct MemBlobStore {
    data: Arc<Mutex<Option<Vec<u8>>>>,
    fail_saves: Arc<Mutex<bool>>,
}

impl MemBlobStore {
    pub fn bytes(&self) -> Option<Vec<u8>> {
        self.data.lock().expect("lock").clone()
    }

    /// Make every later `save` fail (a full disk).
    pub fn set_failing(&self, failing: bool) {
        *self.fail_saves.lock().expect("lock") = failing;
    }
}

impl BlobStore for MemBlobStore {
    fn load(&self) -> BlobResult<Option<Vec<u8>>> {
        Ok(self.data.lock().expect("lock").clone())
    }
    fn save(&self, data: &[u8]) -> BlobResult<()> {
        if *self.fail_saves.lock().expect("lock") {
            return Err("disk full".into());
        }
        *self.data.lock().expect("lock") = Some(data.to_vec());
        Ok(())
    }
}

/// A file in the data directory, protected on the way to the disk.
pub struct FileBlobStore<P: Protector> {
    path: PathBuf,
    protector: P,
}

impl<P: Protector> std::fmt::Debug for FileBlobStore<P> {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("FileBlobStore")
            .field("path", &self.path)
            .finish_non_exhaustive()
    }
}

impl<P: Protector> FileBlobStore<P> {
    pub fn new(dir: &Path, file: &str, protector: P) -> Self {
        Self {
            path: dir.join(file),
            protector,
        }
    }

    pub fn path(&self) -> &Path {
        &self.path
    }
}

impl<P: Protector> BlobStore for FileBlobStore<P> {
    fn load(&self) -> BlobResult<Option<Vec<u8>>> {
        let blob = match std::fs::read(&self.path) {
            Ok(b) => b,
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Ok(None),
            Err(e) => return Err(format!("read {}: {e}", self.path.display())),
        };
        self.protector
            .unprotect(&blob)
            .map(Some)
            .map_err(|e| e.to_string())
    }

    fn save(&self, data: &[u8]) -> BlobResult<()> {
        let blob = self.protector.protect(data).map_err(|e| e.to_string())?;
        write_atomic(&self.path, &blob).map_err(|e| e.to_string())
    }
}

/// Source of idempotency keys.
pub trait KeyGen {
    fn new_key(&mut self) -> String;
}

/// 128 random bits from the OS RNG as 32 hex characters (the spec allows 16-64 of
/// `A-Za-z0-9-_`).
#[derive(Debug, Clone, Copy, Default)]
pub struct OsKeyGen;

impl KeyGen for OsKeyGen {
    fn new_key(&mut self) -> String {
        use std::fmt::Write as _;
        let mut b = [0u8; 16];
        getrandom::getrandom(&mut b).expect("OS random number generator unavailable");
        b.iter().fold(String::with_capacity(32), |mut s, x| {
            let _ = write!(s, "{x:02x}");
            s
        })
    }
}

/// Bounds of the queue (see the constants).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct QueueLimits {
    pub max_samples: usize,
    pub max_bytes: usize,
    pub max_age_seconds: i64,
}

impl Default for QueueLimits {
    fn default() -> Self {
        Self {
            max_samples: MAX_QUEUED_SAMPLES,
            max_bytes: MAX_QUEUE_BYTES,
            max_age_seconds: MAX_SAMPLE_AGE_SECONDS,
        }
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct QueuedSample {
    pub ts: i64,
    pub account: AccountRef,
    pub windows: Vec<RxWindow>,
}

impl QueuedSample {
    fn approx_bytes(&self) -> usize {
        96 + self.account.sid.len()
            + self
                .windows
                .iter()
                .map(|w| {
                    64 + w.title.len()
                        + w.process.len()
                        + w.hostname.as_ref().map_or(0, String::len)
                        + w.path.as_ref().map_or(0, String::len)
                        + w.url.as_ref().map_or(0, String::len)
                })
                .sum::<usize>()
    }
}

/// The batch that was sent (or is about to be): the first `count` samples, under `key`.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
struct InFlight {
    key: String,
    count: usize,
    /// The account the batch belongs to: its first `count` samples. Empty in a queue written
    /// before several accounts were tracked (then the account of the first sample).
    #[serde(default)]
    sid: String,
}

#[derive(Debug, Default, Serialize, Deserialize)]
struct State {
    #[serde(default)]
    samples: VecDeque<QueuedSample>,
    #[serde(default)]
    in_flight: Option<InFlight>,
}

pub struct OfflineQueue {
    store: Box<dyn BlobStore>,
    keys: Box<dyn KeyGen>,
    limits: QueueLimits,
    state: State,
    bytes: usize,
}

impl std::fmt::Debug for OfflineQueue {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.debug_struct("OfflineQueue")
            .field("len", &self.state.samples.len())
            .field("in_flight", &self.state.in_flight)
            .finish_non_exhaustive()
    }
}

impl OfflineQueue {
    /// Load the queue from `store`. An unreadable or corrupt file is logged and replaced by an
    /// empty queue: losing old activity must never stop the service from enforcing.
    pub fn open(store: Box<dyn BlobStore>, keys: Box<dyn KeyGen>, limits: QueueLimits) -> Self {
        let state = match store.load() {
            Ok(Some(bytes)) => serde_json::from_slice(&bytes).unwrap_or_else(|e| {
                log::warn!("offline queue is corrupt, starting empty: {e}");
                State::default()
            }),
            Ok(None) => State::default(),
            Err(e) => {
                log::warn!("offline queue unreadable, starting empty: {e}");
                State::default()
            }
        };
        let bytes = state.samples.iter().map(QueuedSample::approx_bytes).sum();
        let mut q = Self {
            store,
            keys,
            limits,
            state,
            bytes,
        };
        q.normalize_in_flight();
        q
    }

    pub fn len(&self) -> usize {
        self.state.samples.len()
    }

    pub fn is_empty(&self) -> bool {
        self.state.samples.is_empty()
    }

    /// Key of the batch that is waiting for its acknowledgement, if any.
    pub fn in_flight_key(&self) -> Option<&str> {
        self.state.in_flight.as_ref().map(|f| f.key.as_str())
    }

    fn normalize_in_flight(&mut self) {
        let available = |sid: &str| {
            self.state
                .samples
                .iter()
                .filter(|s| sid.is_empty() || s.account.sid == sid)
                .count()
        };
        if self
            .state
            .in_flight
            .as_ref()
            .is_some_and(|f| f.count == 0 || f.count > available(&f.sid))
        {
            self.state.in_flight = None;
        }
    }

    fn persist(&self) {
        match serde_json::to_vec(&self.state) {
            Ok(bytes) => {
                if let Err(e) = self.store.save(&bytes) {
                    log::warn!("cannot save the offline queue: {e}");
                }
            }
            Err(e) => log::warn!("cannot serialize the offline queue: {e}"),
        }
    }

    /// Drop samples from the front. The batch in flight changes with them, so it loses its key
    /// (the body differs; a new key is generated for the next attempt).
    fn drop_front(&mut self, n: usize) {
        for _ in 0..n {
            if let Some(s) = self.state.samples.pop_front() {
                self.bytes = self.bytes.saturating_sub(s.approx_bytes());
            }
        }
        if n > 0 {
            self.state.in_flight = None;
        }
    }

    /// Append a sample taken at `sample.ts` (CB-210, CB-211: bounded by count, size and age).
    pub fn push(&mut self, sample: QueuedSample, now: i64) {
        self.bytes += sample.approx_bytes();
        self.state.samples.push_back(sample);
        self.prune(now);
        self.persist();
    }

    fn prune(&mut self, now: i64) {
        let too_old = self
            .state
            .samples
            .iter()
            .take_while(|s| now - s.ts > self.limits.max_age_seconds)
            .count();
        self.drop_front(too_old);
        let over_count = self
            .state
            .samples
            .len()
            .saturating_sub(self.limits.max_samples);
        self.drop_front(over_count);
        // Always keep the newest sample, however large.
        while self.bytes > self.limits.max_bytes && self.state.samples.len() > 1 {
            self.drop_front(1);
        }
    }

    /// The next batch to send, in time order, or `None` when the queue is empty. A batch holds
    /// the leading run of samples of one account (the request names one account), at most
    /// [`MAX_BATCH_SAMPLES`]. While a batch is unacknowledged the same samples are returned with
    /// the same key.
    pub fn next_batch(&mut self, last_error: &str, now: i64) -> Option<RxBatchRequest> {
        self.prune(now);
        self.normalize_in_flight();
        let first = self.state.samples.front()?;
        // The account of the oldest sample goes first; with several accounts on one PC their
        // samples interleave, so the batch is the first samples *of that account* (CB-214).
        let sid = match &self.state.in_flight {
            Some(f) if !f.sid.is_empty() => f.sid.clone(),
            _ => first.account.sid.clone(),
        };
        let count = match &self.state.in_flight {
            Some(f) => f.count,
            None => self
                .state
                .samples
                .iter()
                .filter(|s| s.account.sid == sid)
                .take(MAX_BATCH_SAMPLES)
                .count(),
        };
        if self.state.in_flight.is_none() {
            self.state.in_flight = Some(InFlight {
                key: self.keys.new_key(),
                count,
                sid: sid.clone(),
            });
            // The key must be on disk before the request is made (CB-213).
            self.persist();
        }
        let key = self.state.in_flight.as_ref()?.key.clone();
        let mine = || self.state.samples.iter().filter(|s| s.account.sid == sid);
        Some(RxBatchRequest {
            // The display name may have changed since: send the newest one of the batch.
            account: mine().nth(count - 1)?.account.clone(),
            last_error: last_error.to_owned(),
            idempotency_key: key,
            samples: mine()
                .take(count)
                .map(|s| RxSample {
                    ts: s.ts,
                    windows: s.windows.clone(),
                })
                .collect(),
        })
    }

    /// The server answered 200 (or refused the batch for good): forget the batch in flight.
    pub fn ack(&mut self) {
        if let Some(f) = self.state.in_flight.take() {
            let sid = if f.sid.is_empty() {
                self.state.samples.front().map(|s| s.account.sid.clone())
            } else {
                Some(f.sid)
            };
            let Some(sid) = sid else { return };
            let mut left = f.count;
            let bytes = &mut self.bytes;
            self.state.samples.retain(|s| {
                if left > 0 && s.account.sid == sid {
                    left -= 1;
                    *bytes = bytes.saturating_sub(s.approx_bytes());
                    false
                } else {
                    true
                }
            });
            self.persist();
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[derive(Default)]
    struct SeqKeys(u32);
    impl KeyGen for SeqKeys {
        fn new_key(&mut self) -> String {
            self.0 += 1;
            format!("key-{:028}", self.0)
        }
    }

    fn account(sid: &str) -> AccountRef {
        AccountRef {
            sid: sid.into(),
            name: "kevin".into(),
        }
    }

    fn sample(ts: i64, sid: &str, title: &str) -> QueuedSample {
        QueuedSample {
            ts,
            account: account(sid),
            windows: vec![RxWindow {
                title: title.into(),
                hostname: None,
                process: "x.exe".into(),
                path: None,
                url: None,
            }],
        }
    }

    fn open(store: &MemBlobStore) -> OfflineQueue {
        open_with(store, QueueLimits::default())
    }

    fn open_with(store: &MemBlobStore, limits: QueueLimits) -> OfflineQueue {
        OfflineQueue::open(Box::new(store.clone()), Box::<SeqKeys>::default(), limits)
    }

    #[test]
    fn cb210_batches_are_in_time_order_with_one_key() {
        let store = MemBlobStore::default();
        let mut q = open(&store);
        for i in 0..3 {
            q.push(sample(1000 + i * 15, "S-1", &format!("w{i}")), 1100);
        }
        let b = q.next_batch("err", 1100).unwrap();
        assert_eq!(
            b.samples.iter().map(|s| s.ts).collect::<Vec<_>>(),
            [1000, 1015, 1030]
        );
        assert_eq!(b.idempotency_key.len(), 32);
        assert_eq!(b.last_error, "err");
        assert_eq!(b.account.sid, "S-1");
    }

    #[test]
    fn cb212_same_key_until_acknowledged_then_a_new_one() {
        let store = MemBlobStore::default();
        let mut q = open(&store);
        q.push(sample(1000, "S-1", "a"), 1000);
        let first = q.next_batch("", 1001).unwrap();
        // Retry after a failure: same key, same samples.
        let retry = q.next_batch("", 1002).unwrap();
        assert_eq!(first.idempotency_key, retry.idempotency_key);
        // A sample taken meanwhile joins the *next* batch, not the one in flight.
        q.push(sample(1015, "S-1", "b"), 1015);
        let still = q.next_batch("", 1016).unwrap();
        assert_eq!(still, retry);
        assert_eq!(still.samples.len(), 1);
        q.ack();
        let next = q.next_batch("", 1017).unwrap();
        assert_ne!(next.idempotency_key, first.idempotency_key);
        assert_eq!(next.samples.len(), 1);
        assert_eq!(next.samples[0].ts, 1015);
        q.ack();
        assert!(q.is_empty() && q.next_batch("", 1018).is_none());
    }

    #[test]
    fn cb213_key_survives_a_restart() {
        let store = MemBlobStore::default();
        let mut q = open(&store);
        q.push(sample(1000, "S-1", "a"), 1000);
        let before = q.next_batch("", 1001).unwrap();
        drop(q); // the service stops after sending, before the answer
        let mut q = open(&store);
        assert_eq!(q.len(), 1);
        assert_eq!(q.in_flight_key(), Some(before.idempotency_key.as_str()));
        assert_eq!(q.next_batch("", 1002).unwrap(), before);
    }

    #[test]
    fn cb214_a_batch_never_mixes_accounts_and_stops_at_the_server_limit() {
        let store = MemBlobStore::default();
        let mut q = open_with(
            &store,
            QueueLimits {
                max_samples: 10_000,
                ..QueueLimits::default()
            },
        );
        for i in 0..502 {
            q.push(sample(1000 + i, "S-1", "a"), 2000);
        }
        q.push(sample(1600, "S-2", "b"), 2000);
        let b = q.next_batch("", 2000).unwrap();
        assert_eq!(b.samples.len(), MAX_BATCH_SAMPLES);
        q.ack();
        let b = q.next_batch("", 2000).unwrap();
        assert_eq!((b.account.sid.as_str(), b.samples.len()), ("S-1", 2));
        q.ack();
        let b = q.next_batch("", 2000).unwrap();
        assert_eq!((b.account.sid.as_str(), b.samples.len()), ("S-2", 1));
    }

    #[test]
    fn cb214_interleaved_accounts_make_one_batch_each() {
        let store = MemBlobStore::default();
        let mut q = open(&store);
        for i in 0..3 {
            q.push(sample(1000 + 2 * i, "S-1", "a"), 2000);
            q.push(sample(1001 + 2 * i, "S-2", "b"), 2000);
        }
        let b = q.next_batch("", 2000).unwrap();
        let ts: Vec<i64> = b.samples.iter().map(|s| s.ts).collect();
        assert_eq!(
            (b.account.sid.as_str(), ts),
            ("S-1", vec![1000, 1002, 1004])
        );
        // The batch keeps its key and content across a restart (CB-213).
        let key = b.idempotency_key.clone();
        drop(q);
        let mut q = open(&store);
        let again = q.next_batch("", 2000).unwrap();
        assert_eq!((again.idempotency_key, again.samples.len()), (key, 3));
        q.ack();
        assert_eq!(q.len(), 3);
        let b = q.next_batch("", 2000).unwrap();
        let ts: Vec<i64> = b.samples.iter().map(|s| s.ts).collect();
        assert_eq!(
            (b.account.sid.as_str(), ts),
            ("S-2", vec![1001, 1003, 1005])
        );
        q.ack();
        assert!(q.is_empty());
    }

    #[test]
    fn cb210_count_bound_drops_the_oldest() {
        let store = MemBlobStore::default();
        let mut q = open_with(
            &store,
            QueueLimits {
                max_samples: 3,
                ..QueueLimits::default()
            },
        );
        for i in 0..5 {
            q.push(sample(1000 + i, "S-1", "a"), 1010);
        }
        let b = q.next_batch("", 1010).unwrap();
        assert_eq!(
            b.samples.iter().map(|s| s.ts).collect::<Vec<_>>(),
            [1002, 1003, 1004]
        );
    }

    #[test]
    fn cb210_size_bound_drops_the_oldest_but_keeps_the_newest() {
        let store = MemBlobStore::default();
        let mut q = open_with(
            &store,
            QueueLimits {
                max_bytes: 400,
                ..QueueLimits::default()
            },
        );
        for i in 0..10 {
            q.push(sample(1000 + i, "S-1", &"t".repeat(100)), 1010);
        }
        assert!(!q.is_empty() && q.len() < 10);
        assert_eq!(
            q.next_batch("", 1010).unwrap().samples.last().unwrap().ts,
            1009
        );
        let mut tiny = open_with(
            &MemBlobStore::default(),
            QueueLimits {
                max_bytes: 1,
                ..QueueLimits::default()
            },
        );
        tiny.push(sample(1, "S-1", "huge"), 1);
        assert_eq!(tiny.len(), 1);
    }

    #[test]
    fn cb211_samples_too_old_for_the_server_are_dropped() {
        let store = MemBlobStore::default();
        let mut q = open(&store);
        q.push(sample(1000, "S-1", "old"), 1000);
        q.push(
            sample(1000 + MAX_SAMPLE_AGE_SECONDS, "S-1", "ok"),
            1000 + MAX_SAMPLE_AGE_SECONDS,
        );
        // The first push is 1 s over the limit at the time of the second.
        assert_eq!(q.len(), 2);
        q.push(
            sample(1001 + MAX_SAMPLE_AGE_SECONDS, "S-1", "new"),
            1001 + MAX_SAMPLE_AGE_SECONDS,
        );
        assert_eq!(q.len(), 2);
        assert_eq!(
            q.next_batch("", 1001 + MAX_SAMPLE_AGE_SECONDS)
                .unwrap()
                .samples[0]
                .ts,
            1000 + MAX_SAMPLE_AGE_SECONDS
        );
    }

    #[test]
    fn dropping_samples_under_a_batch_in_flight_gives_it_a_new_key() {
        let store = MemBlobStore::default();
        let mut q = open_with(
            &store,
            QueueLimits {
                max_samples: 2,
                ..QueueLimits::default()
            },
        );
        q.push(sample(1000, "S-1", "a"), 1000);
        q.push(sample(1001, "S-1", "b"), 1001);
        let before = q.next_batch("", 1001).unwrap();
        q.push(sample(1002, "S-1", "c"), 1002); // pushes "a" out
        let after = q.next_batch("", 1002).unwrap();
        assert_ne!(before.idempotency_key, after.idempotency_key);
        assert_eq!(after.samples.len(), 2);
    }

    #[test]
    fn cb215_a_failing_disk_keeps_the_queue_in_memory() {
        let store = MemBlobStore::default();
        store.set_failing(true);
        let mut q = open(&store);
        q.push(sample(1000, "S-1", "a"), 1000);
        assert_eq!(q.len(), 1);
        assert!(q.next_batch("", 1001).is_some());
    }

    #[test]
    fn cb215_a_corrupt_file_starts_an_empty_queue() {
        let store = MemBlobStore::default();
        store.save(b"not json").unwrap();
        let mut q = open(&store);
        assert!(q.is_empty());
        q.push(sample(1000, "S-1", "a"), 1000);
        assert_eq!(open(&store).len(), 1);
    }

    #[test]
    fn file_store_writes_protected_bytes_only() {
        struct Xor;
        impl Protector for Xor {
            fn protect(&self, p: &[u8]) -> crate::keys::Result<Vec<u8>> {
                Ok(p.iter().map(|b| b ^ 0x5A).collect())
            }
            fn unprotect(&self, p: &[u8]) -> crate::keys::Result<Vec<u8>> {
                self.protect(p)
            }
        }
        let dir = tempfile::tempdir().unwrap();
        let fs = FileBlobStore::new(dir.path(), QUEUE_FILE, Xor);
        assert_eq!(fs.load().unwrap(), None);
        fs.save(b"{\"title\":\"secret\"}").unwrap();
        let raw = std::fs::read(fs.path()).unwrap();
        assert!(!String::from_utf8_lossy(&raw).contains("secret"));
        assert_eq!(fs.load().unwrap().unwrap(), b"{\"title\":\"secret\"}");
        let names: Vec<_> = std::fs::read_dir(dir.path())
            .unwrap()
            .map(|e| e.unwrap().file_name())
            .collect();
        assert_eq!(names, [QUEUE_FILE]);
    }

    #[test]
    fn os_keys_are_32_hex_and_distinct() {
        let (a, b) = (OsKeyGen.new_key(), OsKeyGen.new_key());
        assert_eq!(a.len(), 32);
        assert!(a.bytes().all(|c| c.is_ascii_hexdigit()));
        assert_ne!(a, b);
    }
}
