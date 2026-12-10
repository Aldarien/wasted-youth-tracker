//! Cache of the last server answers, used to keep enforcing while the server is unreachable
//! (P3-10.3). Pure data and arithmetic; persisting it is the service's job (serde).
//!
//! Spec: `docs/client-behavior.md` section 8.8 (CB-200..CB-216), which refines CB-102 and CB-109:
//! the AHK client had no cache and doomed everything once the grace period was over.
//!
//! What is cached per Windows account (SID):
//! - the account-to-child mapping state (`mapped` / `unassigned` / `untracked`),
//! - the limits of the last successful `/v1/rx`, with the remaining seconds at that time,
//! - which limits each window **title** counted against (the classification is the server's, so
//!   only titles seen before can be classified offline).
//!
//! While offline, a limit's remaining time is the cached value minus the seconds in which a
//! window that counts against it was open. A window never seen before cannot be classified and
//! is treated as in CB-102 (doomed after the offline grace period).

use std::collections::BTreeMap;

use serde::{Deserialize, Serialize};

use crate::enforcer::LimitStatus;
use crate::filter::Window;
use crate::protocol::AccountStatus;

/// A cached entry older than this is not trusted any more (CB-206): the parent may have changed
/// limits or the mapping meanwhile, and a long outage is treated like CB-102.
pub const CACHE_MAX_AGE_SECONDS: i64 = 4 * 3600;
/// Titles remembered per account; the least recently seen are dropped first.
pub const MAX_CACHED_TITLES: usize = 500;
/// Accounts remembered; the least recently refreshed are dropped first.
pub const MAX_CACHED_ACCOUNTS: usize = 16;
/// One evaluation accounts for at most this many seconds (a standby must not drain limits).
pub const MAX_STEP_SECONDS: i64 = 120;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct CachedLimit {
    pub id: u32,
    pub name: String,
    pub locked: bool,
    pub remaining: i64,
    pub total: i64,
    pub current_slot: String,
    pub next_slot: String,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
struct CachedTitle {
    title: String,
    limit_ids: Vec<u32>,
    seen_at: i64,
}

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
struct AccountCache {
    status: AccountStatus,
    /// When the server last confirmed this entry.
    saved_at: i64,
    /// Time up to which `consumed` is accounted.
    last_eval: i64,
    limits: Vec<CachedLimit>,
    /// Seconds used per limit id since `saved_at`, measured offline.
    consumed: BTreeMap<u32, i64>,
    titles: Vec<CachedTitle>,
}

/// Result of [`LimitCache::evaluate`].
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Evaluation {
    /// Limits with `remaining` already reduced by the offline usage; `titles` are the sampled
    /// windows that count against each.
    pub limits: Vec<LimitStatus>,
    /// Sampled windows the cache cannot classify.
    pub unknown: Vec<Window>,
}

#[derive(Debug, Clone, Default, PartialEq, Eq, Serialize, Deserialize)]
pub struct LimitCache {
    accounts: BTreeMap<String, AccountCache>,
    /// Time used today of the default allowance of `unassigned` accounts (CB-300).
    #[serde(default)]
    allowance: BTreeMap<String, AllowanceUse>,
}

/// Id of the synthetic limit that stands for the default allowance of an `unassigned` account.
/// Server limits have positive ids, so it never collides (CB-301).
pub const DEFAULT_LIMIT_ID: u32 = 0;
/// Name of that limit in the dialogs.
pub const DEFAULT_LIMIT_NAME: &str = "Default allowance";
const SECONDS_PER_DAY: i64 = 86_400;

#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
struct AllowanceUse {
    /// Local day number the usage belongs to.
    day: i64,
    used: i64,
    /// When usage was last accounted (0: never since the start of the process).
    last: i64,
}

impl LimitCache {
    /// The default allowance of an `unassigned` account as a limit (CB-300..CB-303): `daily`
    /// seconds per local day, used up by every sample interval in which `windows` is not empty.
    /// The usage is kept here so a restart does not hand out a fresh allowance. `utc_offset` is
    /// the local offset in seconds, to find the day boundary.
    pub fn default_allowance(
        &mut self,
        now: i64,
        sid: &str,
        utc_offset: i64,
        daily: i64,
        windows: &[Window],
    ) -> LimitStatus {
        let day = (now + utc_offset).div_euclid(SECONDS_PER_DAY);
        let entry = self
            .allowance
            .entry(sid.to_owned())
            .or_insert(AllowanceUse {
                day,
                used: 0,
                last: 0,
            });
        if entry.day != day {
            *entry = AllowanceUse {
                day,
                used: 0,
                last: 0,
            };
        }
        if !windows.is_empty() && entry.last > 0 {
            entry.used += (now - entry.last).clamp(0, MAX_STEP_SECONDS);
        }
        entry.last = now;
        let used = entry.used;
        while self.allowance.len() > MAX_CACHED_ACCOUNTS {
            let oldest = self
                .allowance
                .iter()
                .min_by_key(|(_, a)| a.last)
                .map(|(k, _)| k.clone());
            match oldest {
                Some(k) => self.allowance.remove(&k),
                None => break,
            };
        }
        LimitStatus {
            id: DEFAULT_LIMIT_ID,
            locked: false,
            remaining: daily - used,
            total: daily,
            current_slot: String::new(),
            next_slot: String::new(),
            name: DEFAULT_LIMIT_NAME.to_owned(),
            titles: windows.iter().map(|w| w.title.clone()).collect(),
        }
    }

    /// Mapping state of `sid` as last reported by the server, if known and not expired.
    pub fn status(&self, sid: &str, now: i64) -> Option<AccountStatus> {
        self.fresh(sid, now).map(|a| a.status)
    }

    fn fresh(&self, sid: &str, now: i64) -> Option<&AccountCache> {
        self.accounts
            .get(sid)
            .filter(|a| now - a.saved_at <= CACHE_MAX_AGE_SECONDS)
    }

    /// `/v1/config` answered: remember the mapping state (CB-200). Only the state changes here;
    /// limits and titles come from `/v1/rx`.
    pub fn record_status(&mut self, now: i64, sid: &str, status: AccountStatus) {
        let entry = self
            .accounts
            .entry(sid.to_owned())
            .or_insert_with(|| AccountCache::empty(status, now));
        if entry.status != status {
            *entry = AccountCache::empty(status, now);
        }
        if status != AccountStatus::Mapped {
            // A "not mapped" answer stays fresh while the server keeps repeating it.
            // A mapped entry only becomes fresh through a real `/v1/rx`.
            entry.saved_at = now;
        }
        self.evict_accounts();
    }

    /// `/v1/rx` answered (CB-201). `titles` pairs every sampled window title with the limit ids
    /// the server assigned to it.
    pub fn record_rx(
        &mut self,
        now: i64,
        sid: &str,
        status: AccountStatus,
        limits: Vec<CachedLimit>,
        titles: Vec<(String, Vec<u32>)>,
    ) {
        let entry = self
            .accounts
            .entry(sid.to_owned())
            .or_insert_with(|| AccountCache::empty(status, now));
        entry.status = status;
        entry.saved_at = now;
        entry.last_eval = now;
        entry.limits = limits;
        entry.consumed.clear();
        for (title, limit_ids) in titles {
            if let Some(t) = entry.titles.iter_mut().find(|t| t.title == title) {
                t.limit_ids = limit_ids;
                t.seen_at = now;
            } else {
                entry.titles.push(CachedTitle {
                    title,
                    limit_ids,
                    seen_at: now,
                });
            }
        }
        if entry.titles.len() > MAX_CACHED_TITLES {
            entry.titles.sort_by_key(|t| std::cmp::Reverse(t.seen_at));
            entry.titles.truncate(MAX_CACHED_TITLES);
        }
        self.evict_accounts();
    }

    fn evict_accounts(&mut self) {
        while self.accounts.len() > MAX_CACHED_ACCOUNTS {
            let oldest = self
                .accounts
                .iter()
                .min_by_key(|(_, a)| a.saved_at)
                .map(|(k, _)| k.clone());
            match oldest {
                Some(k) => self.accounts.remove(&k),
                None => break,
            };
        }
    }

    /// The server is unreachable and `windows` were sampled: what the cache says about them
    /// (CB-202..CB-205). `None` when there is no usable entry (never seen, or older than
    /// [`CACHE_MAX_AGE_SECONDS`]); the caller falls back to CB-102.
    pub fn evaluate(&mut self, now: i64, sid: &str, windows: &[Window]) -> Option<Evaluation> {
        self.fresh(sid, now)?;
        let entry = self.accounts.get_mut(sid)?;
        if entry.status != AccountStatus::Mapped {
            // Nothing is tracked for this account: nothing to enforce (CB-203).
            entry.last_eval = now;
            return Some(Evaluation {
                limits: Vec::new(),
                unknown: Vec::new(),
            });
        }
        let step = (now - entry.last_eval).clamp(0, MAX_STEP_SECONDS);
        entry.last_eval = now;

        let mut unknown = Vec::new();
        let mut membership: Vec<(&Window, &[u32])> = Vec::new();
        for w in windows {
            match entry.titles.iter().find(|t| t.title == w.title) {
                Some(t) => membership.push((w, &t.limit_ids)),
                None => unknown.push(w.clone()),
            }
        }

        let mut limits = Vec::new();
        for l in &entry.limits {
            let titles: Vec<String> = membership
                .iter()
                .filter(|(_, ids)| ids.contains(&l.id))
                .map(|(w, _)| w.title.clone())
                .collect();
            if !titles.is_empty() {
                *entry.consumed.entry(l.id).or_insert(0) += step;
            }
            let used = entry.consumed.get(&l.id).copied().unwrap_or(0);
            limits.push(LimitStatus {
                id: l.id,
                locked: l.locked,
                remaining: l.remaining - used,
                total: l.total,
                current_slot: l.current_slot.clone(),
                next_slot: l.next_slot.clone(),
                name: l.name.clone(),
                titles,
            });
        }
        Some(Evaluation { limits, unknown })
    }
}

impl AccountCache {
    fn empty(status: AccountStatus, now: i64) -> Self {
        Self {
            status,
            saved_at: now,
            last_eval: now,
            limits: Vec::new(),
            consumed: BTreeMap::new(),
            titles: Vec::new(),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    const SID: &str = "S-1-5-21-1";

    fn window(title: &str) -> Window {
        Window {
            title: title.into(),
            ids: vec![1],
            process: "x.exe".into(),
            pid: None,
            path: None,
        }
    }

    fn limit(id: u32, remaining: i64) -> CachedLimit {
        CachedLimit {
            id,
            name: format!("L{id}"),
            locked: false,
            remaining,
            total: 3600,
            current_slot: String::new(),
            next_slot: String::new(),
        }
    }

    fn cache_with_game(remaining: i64) -> LimitCache {
        let mut c = LimitCache::default();
        c.record_rx(
            1000,
            SID,
            AccountStatus::Mapped,
            vec![limit(1, 7200), limit(2, remaining)],
            vec![("Game".into(), vec![1, 2]), ("Notes".into(), vec![1])],
        );
        c
    }

    #[test]
    fn cb201_known_titles_are_classified_from_the_last_answer() {
        let mut c = cache_with_game(600);
        let ev = c
            .evaluate(1015, SID, &[window("Game"), window("Notes")])
            .unwrap();
        assert!(ev.unknown.is_empty());
        assert_eq!(ev.limits[1].titles, ["Game"]);
        assert_eq!(ev.limits[0].titles, ["Game", "Notes"]);
    }

    #[test]
    fn cb202_remaining_shrinks_by_the_time_a_counting_window_was_open() {
        let mut c = cache_with_game(40);
        let w = [window("Game")];
        assert_eq!(c.evaluate(1015, SID, &w).unwrap().limits[1].remaining, 25);
        assert_eq!(c.evaluate(1030, SID, &w).unwrap().limits[1].remaining, 10);
        // A tick without the game does not consume its limit.
        let notes = [window("Notes")];
        assert_eq!(
            c.evaluate(1045, SID, &notes).unwrap().limits[1].remaining,
            10
        );
        assert_eq!(c.evaluate(1060, SID, &w).unwrap().limits[1].remaining, -5);
    }

    #[test]
    fn cb204_unknown_titles_are_reported_unclassified() {
        let mut c = cache_with_game(600);
        let ev = c
            .evaluate(1015, SID, &[window("Game"), window("New tab")])
            .unwrap();
        assert_eq!(ev.unknown.len(), 1);
        assert_eq!(ev.unknown[0].title, "New tab");
    }

    #[test]
    fn cb203_unassigned_and_untracked_accounts_have_nothing_to_enforce() {
        let mut c = LimitCache::default();
        c.record_status(1000, SID, AccountStatus::Untracked);
        let ev = c.evaluate(1015, SID, &[window("Anything")]).unwrap();
        assert!(ev.limits.is_empty() && ev.unknown.is_empty());
        assert_eq!(c.status(SID, 1015), Some(AccountStatus::Untracked));
    }

    #[test]
    fn cb206_expired_or_missing_entries_are_not_used() {
        let mut c = cache_with_game(600);
        assert!(c.evaluate(1000 + CACHE_MAX_AGE_SECONDS, SID, &[]).is_some());
        assert!(c.evaluate(1001 + CACHE_MAX_AGE_SECONDS, SID, &[]).is_none());
        assert!(c.evaluate(1000, "S-other", &[]).is_none());
        assert_eq!(c.status(SID, 1001 + CACHE_MAX_AGE_SECONDS), None);
    }

    #[test]
    fn cb207_a_fresh_answer_resets_the_offline_usage() {
        let mut c = cache_with_game(100);
        c.evaluate(1015, SID, &[window("Game")]);
        c.record_rx(
            1030,
            SID,
            AccountStatus::Mapped,
            vec![limit(1, 7000), limit(2, 90)],
            vec![("Game".into(), vec![1, 2])],
        );
        let ev = c.evaluate(1045, SID, &[window("Game")]).unwrap();
        assert_eq!(ev.limits[1].remaining, 75);
        // The title list is merged, not replaced: "Notes" is still known.
        assert!(c
            .evaluate(1046, SID, &[window("Notes")])
            .unwrap()
            .unknown
            .is_empty());
    }

    #[test]
    fn a_standby_gap_does_not_drain_limits() {
        let mut c = cache_with_game(1000);
        let ev = c.evaluate(1000 + 3000, SID, &[window("Game")]).unwrap();
        assert_eq!(ev.limits[1].remaining, 1000 - MAX_STEP_SECONDS);
    }

    #[test]
    fn a_status_change_drops_stale_limits() {
        let mut c = cache_with_game(600);
        c.record_status(1100, SID, AccountStatus::Unassigned);
        let ev = c.evaluate(1110, SID, &[window("Game")]).unwrap();
        assert!(ev.limits.is_empty() && ev.unknown.is_empty());
    }

    #[test]
    fn titles_and_accounts_are_bounded() {
        let mut c = LimitCache::default();
        let titles: Vec<_> = (0..MAX_CACHED_TITLES + 10)
            .map(|i| (format!("t{i}"), vec![]))
            .collect();
        c.record_rx(5, SID, AccountStatus::Mapped, vec![], titles);
        assert_eq!(c.accounts[SID].titles.len(), MAX_CACHED_TITLES);
        for i in 0..MAX_CACHED_ACCOUNTS + 3 {
            c.record_status(10 + i as i64, &format!("S-{i}"), AccountStatus::Mapped);
        }
        assert_eq!(c.accounts.len(), MAX_CACHED_ACCOUNTS);
    }

    #[test]
    fn cb300_default_allowance_counts_only_intervals_with_windows() {
        let mut c = LimitCache::default();
        let w = [window("Game")];
        let at = |c: &mut LimitCache, t: i64, w: &[Window]| {
            c.default_allowance(t, SID, 0, 1800, w).remaining
        };
        assert_eq!(at(&mut c, 1000, &w), 1800, "first sample counts nothing");
        assert_eq!(at(&mut c, 1015, &w), 1785);
        assert_eq!(at(&mut c, 1030, &[]), 1785, "no window, no usage");
        assert_eq!(at(&mut c, 1045, &w), 1770);
        // Accounts never share the allowance.
        let other = c.default_allowance(1045, "S-other", 0, 1800, &w);
        assert_eq!(other.remaining, 1800);
        assert_eq!(other.id, DEFAULT_LIMIT_ID);
        assert_eq!(other.titles, ["Game"]);
    }

    #[test]
    fn cb301_default_allowance_starts_over_on_a_new_local_day_and_survives_a_restart() {
        let mut c = LimitCache::default();
        let w = [window("Game")];
        // 23:59:00 local with a +1 h offset is 22:59:00 UTC.
        let late = 86_400 - 3600 - 60;
        c.default_allowance(late, SID, 3600, 600, &w);
        assert_eq!(
            c.default_allowance(late + 30, SID, 3600, 600, &w).remaining,
            570
        );
        let mut back: LimitCache =
            serde_json::from_slice(&serde_json::to_vec(&c).unwrap()).unwrap();
        // The saved usage and time of the last sample come back with the cache.
        assert_eq!(
            back.default_allowance(late + 40, SID, 3600, 600, &w)
                .remaining,
            560
        );
        // 00:00:10 local on the next day.
        assert_eq!(
            back.default_allowance(late + 70, SID, 3600, 600, &w)
                .remaining,
            600
        );
    }

    #[test]
    fn cb302_default_allowance_of_zero_is_time_up_at_once() {
        let mut c = LimitCache::default();
        let l = c.default_allowance(1000, SID, 0, 0, &[window("Game")]);
        assert!(l.remaining <= 0);
    }

    #[test]
    fn serializes_and_restores() {
        let c = cache_with_game(600);
        let back: LimitCache = serde_json::from_slice(&serde_json::to_vec(&c).unwrap()).unwrap();
        assert_eq!(back, c);
    }
}
