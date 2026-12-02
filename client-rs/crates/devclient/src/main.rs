//! `wyt-devclient`: development and end-to-end test client. **Not shipped.**
//!
//! It composes the real `wyt-service` library (enrollment, key store, signed API client, HTTP
//! transport, main loop, enforcement) with a *scripted* fake window source, a plain file key
//! store and a simulated clock, so the whole client can talk to a real server on Linux.
//!
//! ```text
//! wyt-devclient enroll --server URL --token T [--data-dir DIR]
//! wyt-devclient run    [--ticks N] [--tick-seconds S] [--script FILE] [--data-dir DIR]
//!                      [--sid SID] [--account-name NAME]
//! wyt-devclient probe  KIND [--data-dir DIR]     KIND: config|tampered|replay|stale|unsigned
//! wyt-devclient uninstall --code CODE [--data-dir DIR]   redeem a parent-issued uninstall code
//! ```
//!
//! Every command prints JSON on stdout. `run` prints one report object with a `ticks` array:
//! per tick the requests sent (path, response status, error code), the windows reported and
//! the actions the enforcement core emitted.
//!
//! The simulated clock starts at the real time and advances `--tick-seconds` per tick, so a
//! grace period of 30 s is crossed in a few ticks without waiting (keep `ticks * tick-seconds`
//! below the server's 300 s timestamp window). The offline queue and the limit cache are kept
//! in the data directory between runs (P3-10), so stopping the server, running some ticks and
//! running again after it is back exercises the flush. The key is stored unprotected: never point this
//! at a real child's machine.

use std::cell::RefCell;
use std::collections::BTreeMap;
use std::path::{Path, PathBuf};
use std::process::ExitCode;
use std::sync::atomic::{AtomicI64, Ordering};
use std::sync::{Arc, Mutex};

use serde_json::{json, Value};
use wyt_core::protocol::AccountRef;
use wyt_core::signing::RequestSigner;
use wyt_core::{Action, Clock, Config, ProcessFilter, SystemClock, Window};
use wyt_platform::{CloseOutcome, FakeDesktop, NoAddressBar};
use wyt_service::api::{ApiClient, OsNonce};
use wyt_service::config::ServiceConfig;
use wyt_service::enroll::{enroll, EnrollError, EnrollParams, EnrollToken};
use wyt_service::http::UreqTransport;
use wyt_service::keys::{KeyStore, OsSeed};
use wyt_service::paths::CONFIG_FILE;
use wyt_service::queue::{
    FileBlobStore, OfflineQueue, OsKeyGen, QueueLimits, CACHE_FILE, QUEUE_FILE,
};
use wyt_service::runner::{ActiveAccount, Desktop, Runner, SharedAccounts};
use wyt_service::skew::SkewClock;
use wyt_service::store::{FileKeyStore, PlainProtector};
use wyt_service::transport::{HttpRequest, HttpResponse, Transport, TransportError};

const USAGE: &str = "wyt-devclient (development and e2e only, not shipped)\n  enroll --server URL --token T [--data-dir DIR]\n  run [--ticks N] [--tick-seconds S] [--script FILE] [--data-dir DIR] [--sid SID] [--account-name NAME]\n  probe config|tampered|replay|stale|unsigned [--data-dir DIR]\n  uninstall --code CODE [--data-dir DIR]";

const DEFAULT_SID: &str = "S-1-5-21-1-2-3-1001";

/// Built-in window script (the e2e scenario): a game title with a browser URL, an unclassified
/// title, and a window of an ignored process.
const DEFAULT_SCRIPT: &str = r#"{"ticks":[{"windows":[
  {"title":"Minecraft Wiki https://games.example.org/minecraft - Mozilla Firefox","process":"firefox.exe"},
  {"title":"Quarterly Report - Notepad","process":"notepad.exe"},
  {"title":"File Explorer","process":"explorer.exe"}
]}]}"#;

// ---------------------------------------------------------------- argument parsing

struct Args {
    rest: Vec<String>,
}

impl Args {
    fn value(&self, name: &str) -> Option<String> {
        let i = self.rest.iter().position(|a| a == name)?;
        self.rest.get(i + 1).cloned()
    }

    fn data_dir(&self) -> PathBuf {
        self.value("--data-dir")
            .or_else(|| std::env::var("WYT_DATA_DIR").ok())
            .map_or_else(|| PathBuf::from("./devclient-data"), PathBuf::from)
    }
}

fn main() -> ExitCode {
    let all: Vec<String> = std::env::args().skip(1).collect();
    let Some(cmd) = all.first().cloned() else {
        eprintln!("{USAGE}");
        return ExitCode::from(2);
    };
    let args = Args {
        rest: all[1..].to_vec(),
    };
    let result = match cmd.as_str() {
        "enroll" => cmd_enroll(&args),
        "run" => cmd_run(&args),
        "probe" => cmd_probe(&args),
        "uninstall" => cmd_uninstall(&args),
        _ => {
            eprintln!("{USAGE}");
            return ExitCode::from(2);
        }
    };
    match result {
        Ok((report, ok)) => {
            println!("{report}");
            if ok {
                ExitCode::SUCCESS
            } else {
                ExitCode::FAILURE
            }
        }
        Err(e) => {
            println!("{}", json!({"ok": false, "error": e}));
            ExitCode::FAILURE
        }
    }
}

type Outcome = Result<(Value, bool), String>;

// ---------------------------------------------------------------- clocks

/// Real time plus a settable offset in seconds (simulated time passing, or deliberate skew).
#[derive(Debug, Clone, Default)]
struct SimClock {
    offset: Arc<AtomicI64>,
}

impl Clock for SimClock {
    fn now(&self) -> i64 {
        SystemClock.now() + self.offset.load(Ordering::SeqCst)
    }
}

// ---------------------------------------------------------------- recording transport

#[derive(Debug, Clone)]
struct Exchange {
    method: &'static str,
    path: String,
    status: Option<u16>,
    code: Option<String>,
    /// Parsed request body (never recorded for `/v1/enroll`: it holds the token).
    request: Value,
    response: Value,
}

type Log = Arc<Mutex<Vec<Exchange>>>;

struct Recording<T: Transport> {
    inner: T,
    log: Log,
}

impl<T: Transport> Transport for Recording<T> {
    fn send(&mut self, req: &HttpRequest) -> Result<HttpResponse, TransportError> {
        let result = self.inner.send(req);
        let (status, response) = match &result {
            Ok(r) => (
                Some(r.status),
                serde_json::from_slice(&r.body).unwrap_or(Value::Null),
            ),
            Err(e) => (None, json!({"transport_error": e.to_string()})),
        };
        let code = response["error"]["code"].as_str().map(str::to_owned);
        let request = if req.path.ends_with("/v1/enroll") {
            Value::Null
        } else {
            serde_json::from_slice(&req.body).unwrap_or(Value::Null)
        };
        self.log.lock().expect("log lock").push(Exchange {
            method: req.method,
            path: req.path.clone(),
            status,
            code,
            request,
            response,
        });
        result
    }
}

// ---------------------------------------------------------------- scripted desktop

/// A desktop whose windows are replaced before every tick, one fake desktop per Windows session
/// (account `n` of the script runs in session `n + 1`). Window ids are stable per
/// (session, title, process) so doom timers can find their window again; a window the
/// enforcement closed stays gone.
#[derive(Default)]
struct ScriptedDesktop {
    inner: RefCell<BTreeMap<u32, FakeDesktop>>,
    ids: RefCell<Vec<(u32, String, String)>>,
    closed: RefCell<Vec<u64>>,
}

impl ScriptedDesktop {
    fn id_for(&self, session: u32, title: &str, process: &str) -> u64 {
        let mut ids = self.ids.borrow_mut();
        let key = (session, title.to_owned(), process.to_owned());
        let pos = ids.iter().position(|k| *k == key).unwrap_or_else(|| {
            ids.push(key);
            ids.len() - 1
        });
        pos as u64 + 1
    }

    fn set_windows(&self, session: u32, windows: &[(String, String)]) {
        let fake = FakeDesktop::new();
        for (title, process) in windows {
            let id = self.id_for(session, title, process);
            if self.closed.borrow().contains(&id) {
                continue;
            }
            let pid = 1000 + u32::try_from(id).unwrap_or(0);
            fake.add_process(pid, process);
            fake.add_window(id, title, pid);
        }
        self.inner.borrow_mut().insert(session, fake);
    }

    /// The account logged off: its session and windows are gone.
    fn clear(&self, session: u32) {
        self.inner.borrow_mut().remove(&session);
    }
}

impl Desktop for ScriptedDesktop {
    fn sample(&self, filter: &ProcessFilter, sessions: &[u32]) -> Result<Vec<Window>, String> {
        let inner = self.inner.borrow();
        let mut out = Vec::new();
        for s in sessions {
            if let Some(d) = inner.get(s) {
                out.extend(d.sample(filter, &[])?);
            }
        }
        Ok(out)
    }

    fn sample_from(
        &self,
        _raw: Vec<wyt_core::RawWindow>,
        _filter: &ProcessFilter,
        _sessions: &[u32],
    ) -> Result<Vec<Window>, String> {
        Err("the scripted desktop has no helpers; it enumerates by itself".into())
    }

    fn window_title(&self, id: u64) -> Option<String> {
        self.inner
            .borrow()
            .values()
            .find_map(|d| d.window_title(id))
    }

    fn close_window(&self, id: u64, expected_title: &str) -> Result<CloseOutcome, String> {
        let inner = self.inner.borrow();
        let desktop = inner
            .values()
            .find(|d| d.window_title(id).is_some())
            .ok_or("no such window")?;
        let out = desktop.close_window(id, expected_title)?;
        self.closed.borrow_mut().push(id);
        Ok(out)
    }

    fn kill_window_owner(&self, id: u64) -> Result<(), String> {
        let inner = self.inner.borrow();
        let desktop = inner
            .values()
            .find(|d| d.window_title(id).is_some())
            .ok_or("no such window")?;
        desktop.kill_window_owner(id)
    }

    fn kill_pid(&self, pid: u32) -> Result<(), String> {
        for d in self.inner.borrow().values() {
            d.kill_pid(pid)?;
        }
        Ok(())
    }
}

/// One Windows account of the script and what it does tick by tick.
struct ScriptAccount {
    sid: String,
    name: String,
    /// Windows per tick; the last entry repeats.
    ticks: Vec<Vec<(String, String)>>,
    /// First tick (0-based) the account is logged on, and the first tick it is gone again.
    logon: usize,
    logoff: Option<usize>,
    /// Ticks (from..to, 0-based) the session has no display (fast user switching).
    disconnected: Option<(usize, usize)>,
}

impl ScriptAccount {
    fn logged_on(&self, tick: usize) -> bool {
        tick >= self.logon && self.logoff.map_or(true, |off| tick < off)
    }

    fn connected(&self, tick: usize) -> bool {
        !self
            .disconnected
            .is_some_and(|(from, to)| tick >= from && tick < to)
    }

    fn windows(&self, tick: usize) -> &[(String, String)] {
        let n = tick.saturating_sub(self.logon);
        self.ticks
            .get(n.min(self.ticks.len().saturating_sub(1)))
            .map_or(&[], Vec::as_slice)
    }
}

fn parse_ticks(v: &Value) -> Result<Vec<Vec<(String, String)>>, String> {
    let ticks = v["ticks"]
        .as_array()
        .ok_or("script needs a `ticks` array")?;
    ticks
        .iter()
        .map(|t| {
            t["windows"]
                .as_array()
                .ok_or("each tick needs a `windows` array")?
                .iter()
                .map(|w| {
                    Ok((
                        w["title"].as_str().ok_or("window.title")?.to_owned(),
                        w["process"].as_str().ok_or("window.process")?.to_owned(),
                    ))
                })
                .collect::<Result<Vec<_>, &str>>()
                .map_err(str::to_owned)
        })
        .collect()
}

/// Either `{"ticks":[...]}` (one account, `--sid`) or
/// `{"accounts":[{"sid","name","ticks":[...],"logon_tick","logoff_tick","disconnected":[from,to]}]}`.
fn parse_script(
    text: &str,
    default_sid: &str,
    default_name: &str,
) -> Result<Vec<ScriptAccount>, String> {
    let v: Value = serde_json::from_str(text).map_err(|e| format!("script is not JSON: {e}"))?;
    let Some(accounts) = v["accounts"].as_array() else {
        return Ok(vec![ScriptAccount {
            sid: default_sid.to_owned(),
            name: default_name.to_owned(),
            ticks: parse_ticks(&v)?,
            logon: 0,
            logoff: None,
            disconnected: None,
        }]);
    };
    let index = |a: &Value, key: &str| a[key].as_u64().map(|n| n as usize);
    accounts
        .iter()
        .map(|a| {
            Ok(ScriptAccount {
                sid: a["sid"].as_str().ok_or("account.sid")?.to_owned(),
                name: a["name"].as_str().unwrap_or("devclient").to_owned(),
                ticks: parse_ticks(a)?,
                logon: index(a, "logon_tick").unwrap_or(0),
                logoff: index(a, "logoff_tick"),
                disconnected: a["disconnected"].as_array().and_then(|d| {
                    Some((d.first()?.as_u64()? as usize, d.get(1)?.as_u64()? as usize))
                }),
            })
        })
        .collect()
}

// ---------------------------------------------------------------- shared setup

fn key_store(dir: &Path) -> Result<FileKeyStore<PlainProtector>, String> {
    std::fs::create_dir_all(dir).map_err(|e| format!("create {}: {e}", dir.display()))?;
    Ok(FileKeyStore::new(dir, PlainProtector))
}

fn load_identity(dir: &Path) -> Result<(ServiceConfig, u64, ed25519_dalek::SigningKey), String> {
    let cfg = ServiceConfig::load(&dir.join(CONFIG_FILE))
        .map_err(|e| e.to_string())?
        .ok_or("service.toml not found: run `enroll` first")?;
    let id = cfg.device_id.ok_or("not enrolled: run `enroll` first")?;
    let key = key_store(dir)?
        .load()
        .map_err(|e| e.to_string())?
        .ok_or("device key not found")?;
    Ok((cfg, id, key))
}

// ---------------------------------------------------------------- enroll

fn cmd_enroll(args: &Args) -> Outcome {
    let server = args.value("--server").ok_or("--server is required")?;
    let token = args
        .value("--token")
        .or_else(|| std::env::var("WYT_ENROLL_TOKEN").ok())
        .ok_or("--token (or WYT_ENROLL_TOKEN) is required")?;
    let dir = args.data_dir();
    let keys = key_store(&dir)?;
    let probe = ServiceConfig {
        server_url: server.clone(),
        device_id: None,
        helper_path: None,
    };
    let (origin, _) = probe.origin_and_prefix();
    let config_path = dir.join(CONFIG_FILE);
    let params = EnrollParams {
        server_url: &server,
        config_path: &config_path,
        device_name: Some("E2E-DEVCLIENT".to_owned()),
        client_version: Some(env!("CARGO_PKG_VERSION").to_owned()),
    };
    let result = enroll(
        &params,
        EnrollToken::new(token),
        &keys,
        &mut OsSeed,
        UreqTransport::new(&origin),
        SystemClock,
        OsNonce,
    );
    match result {
        Ok(id) => Ok((json!({"ok": true, "device_id": id}), true)),
        Err(EnrollError::Api(wyt_service::api::ApiError::Rejected { status, code, .. })) => {
            Ok((json!({"ok": false, "status": status, "code": code}), false))
        }
        Err(e) => Ok((json!({"ok": false, "error": e.to_string()}), false)),
    }
}

// ---------------------------------------------------------------- uninstall

/// The same flow the MSI runs on removal (`wyt_service::uninstall::authorize`): signed
/// `POST /v1/uninstall`, then the local key and settings are deleted on success.
fn cmd_uninstall(args: &Args) -> Outcome {
    use wyt_service::uninstall::{authorize, Outcome as Authorized, UninstallError};

    let code = args.value("--code").ok_or("--code is required")?;
    let dir = args.data_dir();
    let (cfg, _, _) = load_identity(&dir)?;
    let (origin, _) = cfg.origin_and_prefix();
    let keys = key_store(&dir)?;
    match authorize(
        &dir,
        &code,
        &keys,
        UreqTransport::new(&origin),
        SystemClock,
        OsNonce,
    ) {
        Ok(Authorized::Authorized) => Ok((json!({"ok": true, "outcome": "authorized"}), true)),
        Ok(Authorized::NotEnrolled) => Ok((json!({"ok": true, "outcome": "not_enrolled"}), true)),
        Err(UninstallError::Api(wyt_service::api::ApiError::Rejected { status, code, .. })) => {
            Ok((json!({"ok": false, "status": status, "code": code}), false))
        }
        Err(e) => Ok((json!({"ok": false, "error": e.to_string()}), false)),
    }
}

// ---------------------------------------------------------------- run

fn action_json(a: &Action) -> Value {
    match a {
        Action::Warn(rows) => {
            json!({"kind": "warn", "windows": rows.iter().map(|r| json!({"limit_id": r.limit_id, "title": r.title})).collect::<Vec<_>>()})
        }
        Action::AskClose(rows) => {
            json!({"kind": "ask_close", "windows": rows.iter().map(|r| json!({"limit_id": r.limit_id, "title": r.title})).collect::<Vec<_>>()})
        }
        Action::OfflineNotice => json!({"kind": "offline_notice"}),
        Action::Close { id, title } => json!({"kind": "close", "id": id, "title": title}),
        Action::Kill { id } => json!({"kind": "kill", "id": id}),
        Action::KillProcess { pid } => json!({"kind": "kill_process", "pid": pid}),
        Action::Skipped(msg) => json!({"kind": "skipped", "message": msg}),
        Action::Blocked(titles) => json!({"kind": "blocked", "titles": titles}),
        Action::EndingSoon { kind, seconds } => {
            json!({"kind": "ending_soon", "end": kind.describe(), "seconds": seconds})
        }
        Action::EndSession(kind) => json!({"kind": "end_session", "end": kind.describe()}),
    }
}

fn exchange_json(e: &Exchange) -> Value {
    let mut v = json!({"method": e.method, "path": e.path, "status": e.status});
    if e.path.contains("/v1/config") {
        v["account_status"] = e.response["account"]["status"].clone();
        v["default_limit"] = e.response["account"]["default_limit"].clone();
    }
    if let Some(code) = &e.code {
        v["code"] = json!(code);
    }
    if e.path.contains("/v1/rx") && e.request.get("samples").is_some() {
        v["batch"] = json!({
            "idempotency_key": e.request["idempotency_key"],
            "samples": e.request["samples"].as_array().map_or(0, Vec::len),
            "first_ts": e.request["samples"][0]["ts"],
            "duplicate": e.response["batch"]["duplicate"],
            "accepted": e.response["batch"]["accepted"],
        });
    } else if e.path.contains("/v1/rx") {
        v["account_sid"] = e.request["account"]["sid"].clone();
        v["windows_sent"] = e.request["windows"].clone();
        v["limits"] = e.response["limits"].clone();
        v["window_limit_ids"] = e.response["windows"].clone();
        v["account_status"] = e.response["account"]["status"].clone();
    }
    v
}

fn cmd_run(args: &Args) -> Outcome {
    let ticks: usize = args
        .value("--ticks")
        .map_or(Ok(3), |v| v.parse())
        .map_err(|_| "--ticks must be a number")?;
    let tick_seconds: i64 = args
        .value("--tick-seconds")
        .map_or(Ok(15), |v| v.parse())
        .map_err(|_| "--tick-seconds must be a number")?;
    if i64::try_from(ticks).unwrap_or(i64::MAX) * tick_seconds > 240 {
        return Err("ticks * tick-seconds must stay below 240 (server timestamp window)".into());
    }
    let sid = args.value("--sid").unwrap_or_else(|| DEFAULT_SID.into());
    let name = args
        .value("--account-name")
        .unwrap_or_else(|| "devclient".into());
    let script = match args.value("--script") {
        Some(f) => parse_script(
            &std::fs::read_to_string(&f).map_err(|e| format!("{f}: {e}"))?,
            &sid,
            &name,
        )?,
        None => parse_script(DEFAULT_SCRIPT, &sid, &name)?,
    };
    if script.is_empty() || script.iter().any(|a| a.ticks.is_empty()) {
        return Err("script has no ticks".into());
    }

    let dir = args.data_dir();
    let (cfg, device_id, key) = load_identity(&dir)?;
    let (origin, prefix) = cfg.origin_and_prefix();

    let clock = SimClock::default();
    let (skew_clock, skew) = SkewClock::new(clock.clone());
    let log: Log = Arc::default();
    let transport = Recording {
        inner: UreqTransport::new(&origin),
        log: Arc::clone(&log),
    };
    let signer = RequestSigner::new(key, skew_clock, OsNonce);
    let api = ApiClient::new(transport, signer, &prefix, Some(device_id)).with_skew(skew);

    let desktop = ScriptedDesktop::default();
    let accounts = SharedAccounts::default();
    // The queue and the limit cache live in the data directory, so they outlive the process:
    // an offline run followed by a later run is the e2e test of the flush.
    let queue = OfflineQueue::open(
        Box::new(FileBlobStore::new(&dir, QUEUE_FILE, PlainProtector)),
        Box::new(OsKeyGen),
        QueueLimits::default(),
    );
    let mut runner = Runner::new(api, clock.clone(), &desktop, &NoAddressBar, &accounts)
        .with_offline(
            queue,
            Box::new(FileBlobStore::new(&dir, CACHE_FILE, PlainProtector)),
        );

    let mut report = Vec::new();
    for n in 0..ticks {
        if n > 0 {
            clock.offset.fetch_add(tick_seconds, Ordering::SeqCst);
        }
        // Logons, logoffs and the windows of every account of this tick.
        let mut logged_on = Vec::new();
        for (i, a) in script.iter().enumerate() {
            let session = u32::try_from(i).unwrap_or(0) + 1;
            if a.logged_on(n) {
                desktop.set_windows(session, a.windows(n));
                logged_on.push(ActiveAccount {
                    account: AccountRef {
                        sid: a.sid.clone(),
                        name: a.name.clone(),
                    },
                    sessions: vec![session],
                    connected: a.connected(n),
                });
            } else {
                desktop.clear(session);
            }
        }
        accounts.set(logged_on);
        let before = log.lock().expect("log lock").len();
        let by_account = runner.step_by_account();
        let actions: Vec<&Action> = by_account.iter().flat_map(|(_, a)| a).collect();
        let exchanges: Vec<Value> = log.lock().expect("log lock")[before..]
            .iter()
            .map(exchange_json)
            .collect();
        report.push(json!({
            "tick": n,
            "simulated_seconds": n as i64 * tick_seconds,
            "requests": exchanges,
            "queued_samples": runner.queued_samples(),
            "actions": actions.iter().map(|a| action_json(a)).collect::<Vec<_>>(),
            "actions_by_account": by_account.iter().map(|(sid, a)| (sid.clone(), a.iter().map(action_json).collect::<Vec<_>>())).collect::<BTreeMap<_, _>>(),
            "tracked": runner.tracked_sids(),
        }));
    }
    runner.flush_state();
    let c: &Config = runner.config();
    Ok((
        json!({
            "ok": true,
            "device_id": device_id,
            "settings": {
                "sample_interval_seconds": c.sample_interval_seconds,
                "grace_period_seconds": c.grace_period_seconds,
                "kill_after_seconds": c.kill_after_seconds,
                "warn_seconds": c.warn_seconds,
            },
            "ticks": report,
        }),
        true,
    ))
}

// ---------------------------------------------------------------- probe

fn summarize(r: Result<HttpResponse, TransportError>) -> Value {
    match r {
        Ok(resp) => {
            let body: Value = serde_json::from_slice(&resp.body).unwrap_or(Value::Null);
            json!({"status": resp.status, "code": body["error"]["code"], "body": body})
        }
        Err(e) => json!({"status": null, "transport_error": e.to_string()}),
    }
}

fn cmd_probe(args: &Args) -> Outcome {
    let kind = args.rest.first().ok_or("probe needs a kind")?.clone();
    let dir = args.data_dir();
    let (cfg, device_id, key) = load_identity(&dir)?;
    let (origin, prefix) = cfg.origin_and_prefix();
    let mut transport = UreqTransport::new(&origin);

    let clock = SimClock::default();
    if kind == "stale" {
        clock.offset.store(-1000, Ordering::SeqCst);
    }
    let mut signer = RequestSigner::new(key, clock, OsNonce);

    let rx_body = |title: &str| {
        serde_json::to_vec(&json!({
            "account": {"sid": DEFAULT_SID, "name": "devclient"},
            "last_error": "",
            "windows": [{"title": title, "hostname": null, "process": "notepad.exe"}]
        }))
        .expect("json")
    };
    let build = |signer: &mut RequestSigner<SimClock, OsNonce>,
                 method: &'static str,
                 route: &str,
                 body: Vec<u8>,
                 signed_over: &[u8],
                 signed: bool| {
        let path = format!("{prefix}{route}");
        let mut headers = vec![("Accept".to_owned(), "application/json".to_owned())];
        if signed {
            let h = signer.sign(Some(device_id), method, &path, signed_over);
            headers.extend(h.pairs().into_iter().map(|(k, v)| (k.to_owned(), v)));
        }
        if method == "POST" {
            headers.push(("Content-Type".into(), "application/json".into()));
        }
        HttpRequest {
            method,
            path,
            headers,
            body,
        }
    };

    let responses = match kind.as_str() {
        "config" => {
            let route = format!("/v1/config?sid={DEFAULT_SID}");
            let req = build(&mut signer, "GET", &route, Vec::new(), b"", true);
            vec![summarize(transport.send(&req))]
        }
        "tampered" => {
            // Signed over one body, sent with another: the server must reject the signature.
            let signed_body = rx_body("Notepad");
            let req = build(
                &mut signer,
                "POST",
                "/v1/rx",
                rx_body("Tampered"),
                &signed_body,
                true,
            );
            vec![summarize(transport.send(&req))]
        }
        "replay" => {
            let body = rx_body("Notepad");
            let req = build(&mut signer, "POST", "/v1/rx", body.clone(), &body, true);
            vec![
                summarize(transport.send(&req)),
                summarize(transport.send(&req)),
            ]
        }
        "stale" => {
            let body = rx_body("Notepad");
            let req = build(&mut signer, "POST", "/v1/rx", body.clone(), &body, true);
            vec![summarize(transport.send(&req))]
        }
        "unsigned" => {
            let body = rx_body("Notepad");
            let req = build(&mut signer, "POST", "/v1/rx", body.clone(), &body, false);
            vec![summarize(transport.send(&req))]
        }
        other => return Err(format!("unknown probe kind '{other}'")),
    };
    Ok((
        json!({"ok": true, "kind": kind, "responses": responses}),
        true,
    ))
}
