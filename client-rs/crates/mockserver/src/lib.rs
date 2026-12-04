//! Test-only mock of the v1 API (`docs/api/v1.md`): enroll, config, rx and uninstall, with the
//! real signature rules (section 3.3, in that order), so the Windows CI checks
//! (`client-rs/ci/`) can drive the installed client without the PHP server (a Windows runner
//! cannot run Linux containers).
//!
//! It is **not** the server: no database, no parent UI, a single fake child with one limit
//! ("Total", 3600 s). It is replayed against the shared fixtures in `docs/api/fixtures`
//! (`tests/fixtures.rs`), which is what keeps it honest. Control endpoints under `/_mock/` let a
//! script issue tokens and uninstall codes and read back what the client did; they are only
//! served to loopback peers. The request log never contains bodies, so it cannot hold a token.
//!
//! [`Mock::handle`] is pure (the clock is a parameter); [`http`] is the thin socket layer.

pub mod http;

use base64::engine::general_purpose::URL_SAFE_NO_PAD;
use base64::Engine;
use ed25519_dalek::{Signature, Verifier, VerifyingKey};
use serde_json::{json, Map, Value};
use wyt_core::signing::{
    canonical_string, HEADER_DEVICE, HEADER_NONCE, HEADER_SIGNATURE, HEADER_TIMESTAMP,
};

/// Allowed distance between the request timestamp and the server clock (seconds).
pub const WINDOW: i64 = 300;
/// Wrong uninstall guesses that burn the live code.
const MAX_CODE_FAILURES: u32 = 5;

/// One HTTP request.
#[derive(Debug, Clone)]
pub struct Request {
    pub method: String,
    /// Request target as sent: path plus `?query`.
    pub target: String,
    pub headers: Vec<(String, String)>,
    pub body: Vec<u8>,
}

impl Request {
    pub fn header(&self, name: &str) -> Option<&str> {
        self.headers
            .iter()
            .find(|(k, _)| k.eq_ignore_ascii_case(name))
            .map(|(_, v)| v.as_str())
    }
}

#[derive(Debug, Clone)]
pub struct Response {
    pub status: u16,
    pub body: Value,
}

fn ok(status: u16, body: Value) -> Response {
    Response { status, body }
}

fn err(status: u16, code: &str, message: &str, details: Option<Value>) -> Response {
    let mut e = json!({ "code": code, "message": message });
    if let Some(d) = details {
        e["details"] = d;
    }
    ok(status, json!({ "error": e }))
}

fn invalid<S: AsRef<str>>(fields: &[S]) -> Response {
    let fields: Vec<&str> = fields.iter().map(AsRef::as_ref).collect();
    invalid_str(&fields)
}

fn invalid_str(fields: &[&str]) -> Response {
    err(
        400,
        "invalid_request",
        "The request body is invalid.",
        Some(json!({ "fields": fields })),
    )
}

fn missing() -> Response {
    err(
        401,
        "signature_missing",
        "A required X-WYT header is missing.",
        None,
    )
}

fn malformed() -> Response {
    err(
        401,
        "signature_malformed",
        "An X-WYT header is malformed.",
        None,
    )
}

#[derive(Debug, Clone)]
struct Token {
    token: String,
    device_id: Option<u64>,
    expires_at: i64,
    used: bool,
}

#[derive(Debug, Clone)]
struct Device {
    id: u64,
    name: String,
    public_key: Option<[u8; 32]>,
    /// The first SID that reports is mapped to the fake child (v1 "upgrade rule").
    first_sid_maps: bool,
    revoked: bool,
    uninstalled: bool,
}

#[derive(Debug, Clone)]
struct Account {
    device_id: u64,
    sid: String,
    name: String,
    /// `mapped`, `unassigned` or `untracked`.
    mode: String,
}

#[derive(Debug, Clone)]
struct Code {
    device_id: u64,
    code: String,
    expires_at: i64,
    failed: u32,
    used: bool,
}

#[derive(Debug, Clone)]
struct Nonce {
    device_id: u64,
    nonce: String,
    expires_at: i64,
}

/// The state of the fake server.
#[derive(Debug, Default)]
pub struct Mock {
    tokens: Vec<Token>,
    devices: Vec<Device>,
    accounts: Vec<Account>,
    codes: Vec<Code>,
    nonces: Vec<Nonce>,
    batch_keys: Vec<(u64, String)>,
    global_config: Map<String, Value>,
    user_config: Map<String, Value>,
    limit_minutes: Option<i64>,
    /// Added to the real time by the caller (`/_mock/clock`), to test clock-skew handling.
    pub clock_offset: i64,
    /// `ok`, `drop` (close the connection without answering) or `hang` (hold it for 30 s): a
    /// stand-in for a server that is down or a network that is cut (`/_mock/net`).
    pub net: String,
    /// One entry per request: method, path (no query), status, error code, device. Never a body.
    log: Vec<Value>,
}

/// Case, spaces and dashes do not matter.
fn normalize_code(c: &str) -> String {
    c.chars()
        .filter(|c| !c.is_whitespace() && *c != '-')
        .collect::<String>()
        .to_uppercase()
}

fn bad_windows(prefix: &str, w: &[Value]) -> Vec<String> {
    let mut bad = Vec::new();
    for (j, x) in w.iter().enumerate() {
        if !x["title"].as_str().is_some_and(|t| !t.is_empty()) {
            bad.push(format!("{prefix}[{j}].title"));
        }
        if !(x["hostname"].is_null() || x["hostname"].is_string()) {
            bad.push(format!("{prefix}[{j}].hostname"));
        }
        if !x["process"].as_str().is_some_and(|p| !p.is_empty()) {
            bad.push(format!("{prefix}[{j}].process"));
        }
    }
    bad
}

impl Mock {
    pub fn new() -> Self {
        Self::default()
    }

    /// Load the `state` object of a contract fixture (`docs/api/fixtures/README.md`); keys the
    /// mock does not model are ignored, `case_state` replaces named top-level keys.
    pub fn from_fixture_state(state: &Value, case_state: Option<&Value>) -> Self {
        let mut s = state.as_object().cloned().unwrap_or_default();
        if let Some(c) = case_state.and_then(Value::as_object) {
            for (k, v) in c {
                s.insert(k.clone(), v.clone());
            }
        }
        let mut m = Mock::new();
        let arr = |k: &str| {
            s.get(k)
                .and_then(Value::as_array)
                .cloned()
                .unwrap_or_default()
        };
        for d in arr("devices") {
            m.devices.push(Device {
                id: d["id"].as_u64().unwrap_or(0),
                name: d["name"].as_str().unwrap_or("").into(),
                public_key: d["public_key"]
                    .as_str()
                    .and_then(|k| URL_SAFE_NO_PAD.decode(k).ok())
                    .and_then(|k| k.try_into().ok()),
                first_sid_maps: !d["default_user_id"].is_null(),
                revoked: d["revoked"].as_bool().unwrap_or(false),
                uninstalled: false,
            });
        }
        for t in arr("enrollment_tokens") {
            m.tokens.push(Token {
                token: t["token"].as_str().unwrap_or("").into(),
                device_id: t["device_id"].as_u64(),
                expires_at: t["expires_at"].as_i64().unwrap_or(0),
                used: !t["used_at"].is_null(),
            });
        }
        for a in arr("accounts") {
            m.accounts.push(Account {
                device_id: a["device_id"].as_u64().unwrap_or(0),
                sid: a["sid"].as_str().unwrap_or("").into(),
                name: a["name"].as_str().unwrap_or("").into(),
                mode: match (a["mode"].as_str(), a["user_id"].is_null()) {
                    (Some("untracked"), _) => "untracked".into(),
                    (_, false) => "mapped".into(),
                    _ => "unassigned".into(),
                },
            });
        }
        for c in arr("uninstall_codes") {
            m.codes.push(Code {
                device_id: c["device_id"].as_u64().unwrap_or(0),
                code: normalize_code(c["code"].as_str().unwrap_or("")),
                expires_at: c["expires_at"].as_i64().unwrap_or(0),
                failed: u32::try_from(c["failed_attempts"].as_u64().unwrap_or(0)).unwrap_or(0),
                used: !c["used_at"].is_null(),
            });
        }
        for n in arr("nonces") {
            m.nonces.push(Nonce {
                device_id: n["device_id"].as_u64().unwrap_or(0),
                nonce: n["nonce"].as_str().unwrap_or("").into(),
                expires_at: n["expires_at"].as_i64().unwrap_or(0),
            });
        }
        for b in arr("batch_keys") {
            m.batch_keys.push((
                b["device_id"].as_u64().unwrap_or(0),
                b["key"].as_str().unwrap_or("").into(),
            ));
        }
        m.global_config = s
            .get("global_config")
            .and_then(Value::as_object)
            .cloned()
            .unwrap_or_default();
        // The fixtures name the child; the mock has one, so its config is that child's.
        m.user_config = s
            .get("user_config")
            .and_then(Value::as_object)
            .and_then(|u| u.values().next())
            .and_then(Value::as_object)
            .cloned()
            .unwrap_or_default();
        m.limit_minutes = s
            .get("limit_config")
            .and_then(Value::as_object)
            .and_then(|l| l.get("1"))
            .and_then(|l| l["minutes_day"].as_str())
            .and_then(|v| v.parse().ok());
        m
    }

    /// Handle one request at server time `now`.
    pub fn handle(&mut self, now: i64, req: &Request) -> Response {
        let (path, query) = req.target.split_once('?').unwrap_or((&req.target, ""));
        let res = match (req.method.as_str(), path) {
            ("GET", "/health") => ok(200, json!({ "status": "ok" })),
            ("POST", "/v1/enroll") => self.enroll(now, req),
            ("GET", "/v1/config") => self.config(now, req, query),
            ("POST", "/v1/rx") => self.rx(now, req),
            ("POST", "/v1/uninstall") => self.uninstall(now, req),
            (_, "/v1/enroll" | "/v1/config" | "/v1/rx" | "/v1/uninstall") => err(
                405,
                "method_not_allowed",
                "Wrong method for this route.",
                None,
            ),
            _ => err(404, "not_found", "Unknown route.", None),
        };
        let device = req
            .header(HEADER_DEVICE)
            .and_then(|d| d.parse::<u64>().ok());
        self.log.push(json!({
            "n": self.log.len() + 1,
            "method": req.method,
            "path": path,
            "status": res.status,
            "error": res.body["error"]["code"].as_str().unwrap_or(""),
            "device": device,
        }));
        res
    }

    // ---- control surface (loopback only, see `http`) --------------------------------------

    /// `/_mock/...`: `token`, `uninstall-code`, `revoke`, `clock`, `config`, `state`.
    pub fn control(&mut self, now: i64, method: &str, path: &str, body: &Value) -> Response {
        let i = |k: &str| body[k].as_i64();
        match (method, path) {
            ("POST", "/_mock/token") => {
                let Some(t) = body["token"].as_str() else {
                    return invalid(&["token"]);
                };
                self.tokens.push(Token {
                    token: t.into(),
                    device_id: None,
                    expires_at: now + i("expires_in").unwrap_or(86_400),
                    used: false,
                });
                ok(200, json!({ "ok": true }))
            }
            ("POST", "/_mock/uninstall-code") => {
                let (Some(d), Some(c)) = (body["device_id"].as_u64(), body["code"].as_str()) else {
                    return invalid(&["device_id", "code"]);
                };
                // At most one live code per device: a new one replaces the old one.
                self.codes.retain(|x| x.device_id != d);
                self.codes.push(Code {
                    device_id: d,
                    code: normalize_code(c),
                    expires_at: now + i("expires_in").unwrap_or(1800),
                    failed: 0,
                    used: false,
                });
                ok(200, json!({ "ok": true }))
            }
            ("POST", "/_mock/revoke") => {
                let id = body["device_id"].as_u64();
                match self.devices.iter_mut().find(|d| Some(d.id) == id) {
                    Some(d) => {
                        d.revoked = true;
                        ok(200, json!({ "ok": true }))
                    }
                    None => err(404, "not_found", "No such device.", None),
                }
            }
            ("POST", "/_mock/clock") => {
                self.clock_offset = i("offset").unwrap_or(0);
                ok(200, json!({ "offset": self.clock_offset }))
            }
            ("POST", "/_mock/net") => {
                let mode = body["mode"].as_str().unwrap_or("ok");
                if !["ok", "drop", "hang"].contains(&mode) {
                    return invalid(&["mode"]);
                }
                self.net = mode.into();
                ok(200, json!({ "mode": mode }))
            }
            ("POST", "/_mock/config") => {
                // {"global": {"warn_seconds": "120"}} merges into the global config.
                if let Some(g) = body["global"].as_object() {
                    self.global_config.extend(g.clone());
                }
                ok(200, json!({ "ok": true }))
            }
            ("GET", "/_mock/state") => ok(
                200,
                json!({
                    "devices": self.devices.iter().map(|d| json!({
                        "id": d.id, "name": d.name, "enrolled": d.public_key.is_some(),
                        "revoked": d.revoked, "uninstalled": d.uninstalled,
                    })).collect::<Vec<_>>(),
                    "accounts": self.accounts.iter().map(|a| json!({
                        "device_id": a.device_id, "sid": a.sid, "name": a.name, "mode": a.mode,
                    })).collect::<Vec<_>>(),
                    "tokens": self.tokens.iter().map(|t| json!({ "used": t.used })).collect::<Vec<_>>(),
                    "requests": self.log,
                }),
            ),
            _ => err(404, "not_found", "Unknown control route.", None),
        }
    }

    // ---- authentication (v1.md section 3.3) -----------------------------------------------

    /// Steps 1 and 2 of section 3.3; returns device id (if asked for), timestamp, nonce and
    /// the signature bytes.
    fn parse_headers(
        now: i64,
        req: &Request,
        with_device: bool,
    ) -> Result<(Option<u64>, String, String, Vec<u8>), Response> {
        let h = |n: &str| req.header(n);
        let (Some(ts), Some(nonce), Some(sig)) =
            (h(HEADER_TIMESTAMP), h(HEADER_NONCE), h(HEADER_SIGNATURE))
        else {
            return Err(missing());
        };
        let device = if with_device {
            let Some(d) = h(HEADER_DEVICE) else {
                return Err(missing());
            };
            match d.parse::<u64>() {
                Ok(d) => Some(d),
                Err(_) => return Err(malformed()),
            }
        } else {
            None
        };
        let Ok(ts_n) = ts.parse::<i64>() else {
            return Err(malformed());
        };
        let nonce_ok = (22..=86).contains(&nonce.len())
            && URL_SAFE_NO_PAD
                .decode(nonce)
                .is_ok_and(|b| (16..=64).contains(&b.len()));
        let sig_bytes = URL_SAFE_NO_PAD.decode(sig).unwrap_or_default();
        if !nonce_ok || sig_bytes.len() != 64 {
            return Err(malformed());
        }
        if (now - ts_n).abs() > WINDOW {
            return Err(err(
                401,
                "timestamp_out_of_window",
                "Request timestamp is outside the allowed 300 second window.",
                Some(json!({ "server_time": now })),
            ));
        }
        Ok((device, ts.into(), nonce.into(), sig_bytes))
    }

    fn signature_ok(key: &[u8; 32], req: &Request, ts: &str, nonce: &str, sig: &[u8]) -> bool {
        let canon = canonical_string(&req.method, &req.target, ts, nonce, &req.body);
        let (Ok(vk), Ok(sig)) = (VerifyingKey::from_bytes(key), Signature::from_slice(sig)) else {
            return false;
        };
        vk.verify(canon.as_bytes(), &sig).is_ok()
    }

    /// Full device authentication; returns the device id.
    fn authenticate(&mut self, now: i64, req: &Request) -> Result<u64, Response> {
        let (device, ts, nonce, sig) = Self::parse_headers(now, req, true)?;
        let id = device.unwrap_or(0);
        let Some(dev) = self.devices.iter().find(|d| d.id == id) else {
            return Err(err(401, "unknown_device", "Unknown device.", None));
        };
        let Some(key) = dev.public_key else {
            return Err(err(401, "unknown_device", "Unknown device.", None));
        };
        if dev.revoked {
            return Err(err(401, "device_revoked", "This device was revoked.", None));
        }
        if !Self::signature_ok(&key, req, &ts, &nonce, &sig) {
            return Err(err(
                401,
                "bad_signature",
                "Signature does not verify.",
                None,
            ));
        }
        self.use_nonce(now, id, &nonce, &ts)?;
        Ok(id)
    }

    fn use_nonce(&mut self, now: i64, id: u64, nonce: &str, ts: &str) -> Result<(), Response> {
        self.nonces.retain(|n| n.expires_at >= now);
        if self
            .nonces
            .iter()
            .any(|n| n.device_id == id && n.nonce == nonce)
        {
            return Err(err(401, "nonce_replayed", "Nonce already used.", None));
        }
        self.nonces.push(Nonce {
            device_id: id,
            nonce: nonce.into(),
            expires_at: ts.parse::<i64>().unwrap_or(now) + WINDOW,
        });
        Ok(())
    }

    // ---- endpoints ---------------------------------------------------------------------------

    fn enroll(&mut self, now: i64, req: &Request) -> Response {
        let (_, ts, nonce, sig) = match Self::parse_headers(now, req, false) {
            Ok(v) => v,
            Err(e) => return e,
        };
        let Ok(body) = serde_json::from_slice::<Value>(&req.body) else {
            return invalid(&["body"]);
        };
        let Some(token) = body["token"].as_str().filter(|t| !t.is_empty()) else {
            return invalid(&["token"]);
        };
        let key: Option<[u8; 32]> = body["public_key"]
            .as_str()
            .and_then(|k| URL_SAFE_NO_PAD.decode(k).ok())
            .and_then(|k| k.try_into().ok());
        let Some(key) = key else {
            return invalid(&["public_key"]);
        };
        let name = body["device_name"].as_str().unwrap_or("");
        if body
            .get("device_name")
            .is_some_and(|v| !v.is_string() && !v.is_null())
            || name.chars().count() > 100
        {
            return invalid(&["device_name"]);
        }
        if !Self::signature_ok(&key, req, &ts, &nonce, &sig) {
            return err(401, "bad_signature", "Signature does not verify.", None);
        }
        if let Err(e) = self.use_nonce(now, 0, &nonce, &ts) {
            return e;
        }
        let Some(t) = self.tokens.iter().position(|t| t.token == token && !t.used) else {
            return err(
                403,
                "token_invalid",
                "Unknown or used enrollment token.",
                None,
            );
        };
        if self.tokens[t].expires_at < now {
            return err(
                403,
                "token_expired",
                "The enrollment token has expired.",
                None,
            );
        }
        if self.devices.iter().any(|d| d.public_key == Some(key)) {
            return err(
                409,
                "key_already_enrolled",
                "This key is already enrolled.",
                None,
            );
        }
        self.tokens[t].used = true;
        let id = match self.tokens[t].device_id {
            Some(id) if self.devices.iter().any(|d| d.id == id) => id,
            _ => {
                let id = self.devices.iter().map(|d| d.id).max().unwrap_or(0) + 1;
                self.devices.push(Device {
                    id,
                    name: String::new(),
                    public_key: None,
                    first_sid_maps: true,
                    revoked: false,
                    uninstalled: false,
                });
                id
            }
        };
        if let Some(d) = self.devices.iter_mut().find(|d| d.id == id) {
            d.public_key = Some(key);
            if !name.is_empty() {
                d.name = name.into();
            }
        }
        ok(201, json!({ "device_id": id, "server_time": now }))
    }

    /// Resolve (device, sid) to a mode, creating the account the first time (v1.md section 2).
    fn account_mode(&mut self, device: u64, sid: &str, name: Option<&str>) -> String {
        if let Some(a) = self
            .accounts
            .iter_mut()
            .find(|a| a.device_id == device && a.sid == sid)
        {
            if let Some(n) = name {
                a.name = n.into();
            }
            return a.mode.clone();
        }
        let first_maps = self
            .devices
            .iter()
            .find(|d| d.id == device)
            .is_some_and(|d| d.first_sid_maps)
            && !self
                .accounts
                .iter()
                .any(|a| a.device_id == device && a.mode == "mapped");
        let mode = if first_maps { "mapped" } else { "unassigned" };
        self.accounts.push(Account {
            device_id: device,
            sid: sid.into(),
            name: name.unwrap_or("").into(),
            mode: mode.into(),
        });
        mode.into()
    }

    fn setting(&self, key: &str, mapped: bool, default: i64) -> i64 {
        let from = |m: &Map<String, Value>| {
            m.get(key)
                .and_then(|v| v.as_str()?.trim().parse::<i64>().ok())
        };
        let u = if mapped {
            from(&self.user_config)
        } else {
            None
        };
        u.or(from(&self.global_config))
            .filter(|v| *v >= 0)
            .unwrap_or(default)
    }

    fn config(&mut self, now: i64, req: &Request, query: &str) -> Response {
        let id = match self.authenticate(now, req) {
            Ok(id) => id,
            Err(e) => return e,
        };
        let sid = query
            .split('&')
            .find_map(|p| p.strip_prefix("sid="))
            .unwrap_or("");
        if sid.is_empty() || sid.len() > 184 {
            return invalid(&["sid"]);
        }
        let mode = self.account_mode(id, sid, None);
        let mut body = self.config_body(&mode);
        body["settings_version"] = json!(version_of(&body));
        body["server_time"] = json!(now);
        ok(200, body)
    }

    /// `GET /v1/config` for an account in `mode`, without `server_time` and `settings_version`.
    fn config_body(&self, mode: &str) -> Value {
        let mapped = mode == "mapped";
        let mut account = json!({ "status": mode });
        if mode == "unassigned" {
            let minutes = self
                .global_config
                .get("unassigned_daily_minutes")
                .and_then(|v| v.as_str()?.trim().parse::<i64>().ok())
                .filter(|m| *m >= 0)
                .unwrap_or(30);
            account["default_limit"] = json!({ "daily_seconds": minutes * 60 });
        }
        let list = |prefix: &str| -> Vec<String> {
            let mut keys: Vec<&String> = self
                .global_config
                .keys()
                .filter(|k| k.starts_with(prefix))
                .collect();
            keys.sort();
            keys.iter()
                .filter_map(|k| self.global_config[*k].as_str().map(str::to_owned))
                .collect()
        };
        let mut ignore = list("ignore_process");
        if ignore.is_empty() {
            ignore = [
                "explorer.exe",
                "AutoHotkey.exe",
                "Wasted Youth Tracker.exe",
                "LogiOverlay.exe",
            ]
            .map(String::from)
            .to_vec();
        }
        let watch: Vec<Value> = list("watch_process")
            .iter()
            .filter_map(|w| w.split_once('='))
            .map(|(p, t)| json!({ "process": p, "title": t }))
            .collect();
        json!({
                "account": account,
                "settings": {
                    "sample_interval_seconds": self.setting("sample_interval_seconds", mapped, 15),
                    "grace_period_seconds": self.setting("grace_period_seconds", mapped, 30),
                    "kill_after_seconds": self.setting("kill_after_seconds", mapped, 10),
                    "offline_grace_period_seconds": self.setting("offline_grace_period_seconds", mapped, 60),
                    "warn_seconds": self.setting("warn_seconds", mapped, 300),
                },
                "ignore_processes": ignore,
                "watch_processes": watch,
                "access": {
                    "block_sites": [],
                    "allow_sites": [],
                    "block_apps": [],
                    "allow_apps": [],
                    "except_sites": [],
                    "except_apps": [],
                    "only_allowed_sites": false,
                    "only_allowed_apps": false,
                    "expires_at": null,
                },
                "enforcement": {
                    "time_up": "none",
                    "on_return": "none",
                    "total_limit_id": if mapped { Some(1) } else { None },
                },
        })
    }

    fn rx(&mut self, now: i64, req: &Request) -> Response {
        let id = match self.authenticate(now, req) {
            Ok(id) => id,
            Err(e) => return e,
        };
        let Ok(body) = serde_json::from_slice::<Value>(&req.body) else {
            return invalid(&["body"]);
        };
        let sid = body["account"]["sid"].as_str().unwrap_or("");
        let name = body["account"]["name"].as_str();
        let batch = body.get("samples").is_some();
        let mut bad: Vec<String> = Vec::new();
        if sid.is_empty() || sid.len() > 184 {
            bad.push("account.sid".into());
        }
        if name.is_none() {
            bad.push("account.name".into());
        }
        if !body["last_error"].is_string() {
            bad.push("last_error".into());
        }
        let mut count = 0;
        if batch {
            let key = body["idempotency_key"].as_str().unwrap_or("");
            if !(16..=64).contains(&key.len())
                || !key
                    .chars()
                    .all(|c| c.is_ascii_alphanumeric() || c == '-' || c == '_')
            {
                bad.push("idempotency_key".into());
            }
            if body.get("windows").is_some() {
                bad.push("windows".into());
            }
            match body["samples"]
                .as_array()
                .filter(|s| (1..=500).contains(&s.len()))
            {
                None => bad.push("samples".into()),
                Some(samples) => {
                    let mut prev = 0;
                    for (i, s) in samples.iter().enumerate() {
                        match s["ts"].as_i64().filter(|t| *t > 0 && *t >= prev) {
                            Some(t) => prev = t,
                            None => bad.push(format!("samples[{i}].ts")),
                        }
                        match s["windows"].as_array() {
                            Some(w) => {
                                bad.extend(bad_windows(&format!("samples[{i}].windows"), w));
                                if i + 1 == samples.len() {
                                    count = w.len();
                                }
                            }
                            None => bad.push(format!("samples[{i}].windows")),
                        }
                    }
                }
            }
        } else if let Some(w) = body["windows"].as_array() {
            bad.extend(bad_windows("windows", w));
            count = w.len();
        } else {
            bad.push("windows".into());
        }
        if !bad.is_empty() {
            return invalid(&bad);
        }
        let name = name.unwrap_or("");
        let mode = self.account_mode(id, sid, Some(name));
        let mapped = mode == "mapped";
        let limits = if mapped {
            let total = self.limit_minutes.map_or(3600, |m| m * 60);
            json!([{ "id": 1, "name": "Total", "locked": false, "remaining_seconds": total,
                     "total_seconds": total, "current_slot": null, "next_slot": null }])
        } else {
            json!([])
        };
        let ids = if mapped { json!([1]) } else { json!([]) };
        let mut windows: Vec<Value> = (0..count).map(|_| json!({ "limit_ids": ids })).collect();
        let mut res =
            json!({ "server_time": now, "account": { "status": mode }, "limits": limits });
        if batch {
            let key = body["idempotency_key"].as_str().unwrap_or("").to_owned();
            let duplicate = self.batch_keys.iter().any(|(d, k)| *d == id && *k == key);
            if !duplicate {
                self.batch_keys.push((id, key.clone()));
            }
            let n = body["samples"].as_array().map_or(0, Vec::len);
            if duplicate {
                windows.clear();
            }
            let accepted = if duplicate || !mapped { 0 } else { n };
            res["batch"] = json!({ "id": key, "accepted": accepted, "skipped": if duplicate { 0 } else { n - accepted },
                                   "duplicate": duplicate });
        }
        res["windows"] = Value::Array(windows);
        res["settings_version"] = json!(version_of(&self.config_body(&mode)));
        ok(200, res)
    }

    fn uninstall(&mut self, now: i64, req: &Request) -> Response {
        let id = match self.authenticate(now, req) {
            Ok(id) => id,
            Err(e) => return e,
        };
        let Ok(body) = serde_json::from_slice::<Value>(&req.body) else {
            return invalid(&["code"]);
        };
        let Some(typed) = body["code"].as_str().filter(|c| !c.is_empty()) else {
            return invalid(&["code"]);
        };
        let typed = normalize_code(typed);
        let invalid_code = || {
            err(
                403,
                "uninstall_code_invalid",
                "That uninstall code is not valid.",
                None,
            )
        };
        let Some(c) = self
            .codes
            .iter_mut()
            .find(|c| c.device_id == id && !c.used && c.failed < MAX_CODE_FAILURES)
        else {
            return invalid_code();
        };
        if c.code != typed {
            c.failed += 1;
            return invalid_code();
        }
        if c.expires_at < now {
            return err(
                403,
                "uninstall_code_expired",
                "That uninstall code has expired.",
                None,
            );
        }
        c.used = true;
        if let Some(d) = self.devices.iter_mut().find(|d| d.id == id) {
            d.revoked = true;
            d.uninstalled = true;
        }
        ok(200, json!({ "ok": true }))
    }
}

/// Opaque like the real server's: it changes exactly when the configuration does.
fn version_of(config: &Value) -> String {
    let mut hasher = std::collections::hash_map::DefaultHasher::new();
    std::hash::Hash::hash(&config.to_string(), &mut hasher);
    format!("{:016x}", std::hash::Hasher::finish(&hasher))
}
