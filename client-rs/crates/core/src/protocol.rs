//! Wire types for the v1 client API (`docs/api/v1.md` section 4, `docs/api/openapi.yaml`).
//!
//! Pure data: no I/O. Responses ignore unknown fields (spec section 1); requests serialize
//! exactly the documented fields, in the documented order (the compact JSON is what gets signed).

use serde::{Deserialize, Serialize};

/// State of the Windows account as resolved by the server (spec section 2).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum AccountStatus {
    Mapped,
    Unassigned,
    Untracked,
}

/// `{ "status": ... }` block in `/v1/config` and `/v1/rx` responses.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct AccountState {
    pub status: AccountStatus,
    /// Only for `unassigned` accounts in `/v1/config`: the daily allowance the client enforces
    /// itself, because the server records nothing for such an account.
    #[serde(default)]
    pub default_limit: Option<DefaultLimit>,
}

/// `account.default_limit` of an `unassigned` account (`docs/api/v1.md` section 4.2).
#[derive(Debug, Clone, Copy, PartialEq, Eq, Deserialize)]
pub struct DefaultLimit {
    pub daily_seconds: i64,
}

/// `POST /v1/enroll` request body.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct EnrollRequest {
    pub token: String,
    /// base64url (no padding) Ed25519 public key, 32 bytes.
    pub public_key: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub device_name: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub client_version: Option<String>,
}

/// `201 Created` body of `/v1/enroll`.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct EnrollResponse {
    pub device_id: u64,
    pub server_time: i64,
}

/// The five scalar settings. Until the server always sends all of them (P2-3.2) any may be
/// absent; absent keys keep the client defaults.
#[derive(Debug, Clone, Default, PartialEq, Eq, Deserialize)]
pub struct Settings {
    pub sample_interval_seconds: Option<i64>,
    pub grace_period_seconds: Option<i64>,
    pub kill_after_seconds: Option<i64>,
    pub offline_grace_period_seconds: Option<i64>,
    pub warn_seconds: Option<i64>,
}

/// A process that may have no window; reported as a synthetic window with `title`.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct WatchProcess {
    pub process: String,
    pub title: String,
}

/// `200 OK` body of `GET /v1/config?sid=...`.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct ConfigResponse {
    pub server_time: i64,
    pub account: AccountState,
    #[serde(default)]
    pub settings: Settings,
    #[serde(default)]
    pub ignore_processes: Vec<String>,
    #[serde(default)]
    pub watch_processes: Vec<WatchProcess>,
    #[serde(default)]
    pub access: crate::access::Access,
    #[serde(default)]
    pub enforcement: Enforcement,
    /// Changes whenever the configuration does; absent from older servers.
    #[serde(default)]
    pub settings_version: Option<String>,
    /// As in `RxResponse`: an account that is not tracked reports only once, but keeps fetching
    /// its configuration.
    #[serde(default)]
    pub update: Option<ClientUpdate>,
}

/// What happens at the end of the time (`enforcement` in `/v1/config`): `time_up` after the total
/// limit ran out and the warning and close period passed, `on_return` when the account signs in
/// again while that limit is still used up. `total_limit_id` is the limit both look at.
#[derive(Debug, Clone, Default, PartialEq, Eq, Deserialize)]
#[serde(default)]
pub struct Enforcement {
    pub time_up: crate::action::SessionEnd,
    pub on_return: crate::action::SessionEnd,
    pub total_limit_id: Option<u32>,
}

/// Account identity sent with every `/v1/rx`.
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct AccountRef {
    pub sid: String,
    pub name: String,
}

/// One open window in a `/v1/rx` request. `hostname` is always serialized (`null` if unknown).
#[derive(Debug, Clone, PartialEq, Eq, Serialize, Deserialize)]
pub struct RxWindow {
    pub title: String,
    pub hostname: Option<String>,
    pub process: String,
    /// Full path of the program and, for a browser, the address of the page: shown to the
    /// parent. Left out when unknown.
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub path: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub url: Option<String>,
}

/// `POST /v1/rx` request body.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct RxRequest {
    pub account: AccountRef,
    pub last_error: String,
    pub windows: Vec<RxWindow>,
}

/// One sample of an offline batch: the windows seen at `ts` (Unix seconds, client clock).
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct RxSample {
    pub ts: i64,
    pub windows: Vec<RxWindow>,
}

/// `POST /v1/rx` offline batch (`docs/api/v1.md` "Offline batches"): `samples` replaces
/// `windows`. The key is generated once per batch and reused unchanged on every retry.
#[derive(Debug, Clone, PartialEq, Eq, Serialize)]
pub struct RxBatchRequest {
    pub account: AccountRef,
    pub last_error: String,
    pub idempotency_key: String,
    pub samples: Vec<RxSample>,
}

/// Most samples the server takes in one batch.
pub const MAX_BATCH_SAMPLES: usize = 500;

/// `"HH:MM"` range of a limit slot.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct Slot {
    pub from: String,
    pub to: String,
}

/// One limit of the resolved child.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct Limit {
    pub id: u32,
    pub name: String,
    pub locked: bool,
    pub remaining_seconds: i64,
    pub total_seconds: i64,
    pub current_slot: Option<Slot>,
    pub next_slot: Option<Slot>,
}

/// Per-window limit membership; same index as the request `windows`.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct WindowLimits {
    pub limit_ids: Vec<u32>,
}

/// A newer installer a parent approved for this PC (`docs/api/v1.md` section 4.6).
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct ClientUpdate {
    pub version: String,
    pub size: u64,
    /// Lower-case hex of the file.
    pub sha256: String,
}

/// `200 OK` body of `POST /v1/rx`.
#[derive(Debug, Clone, PartialEq, Eq, Deserialize)]
pub struct RxResponse {
    pub server_time: i64,
    pub account: AccountState,
    pub limits: Vec<Limit>,
    pub windows: Vec<WindowLimits>,
    #[serde(default)]
    pub update: Option<ClientUpdate>,
    /// The server's current `ConfigResponse::settings_version` for this account.
    #[serde(default)]
    pub settings_version: Option<String>,
}

/// Error envelope (spec section 6).
#[derive(Debug, Clone, PartialEq, Deserialize)]
pub struct ErrorResponse {
    pub error: ApiError,
}

#[derive(Debug, Clone, PartialEq, Deserialize)]
pub struct ApiError {
    pub code: String,
    pub message: String,
    #[serde(default)]
    pub details: Option<serde_json::Value>,
}

impl ApiError {
    /// `details.server_time`, carried by `timestamp_out_of_window`, for clock correction.
    pub fn server_time(&self) -> Option<i64> {
        self.details.as_ref()?.get("server_time")?.as_i64()
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::{json, Value};

    #[test]
    fn enroll_request_serializes_all_fields() {
        let req = EnrollRequest {
            token: "tok".into(),
            public_key: "smsRz2L7b2c6M4Bl8ekUIc87GfB_48Iylu9moo1DUGo".into(),
            device_name: Some("KEVIN-PC".into()),
            client_version: Some("0.1.0".into()),
        };
        assert_eq!(
            serde_json::to_value(&req).unwrap(),
            json!({
                "token": "tok",
                "public_key": "smsRz2L7b2c6M4Bl8ekUIc87GfB_48Iylu9moo1DUGo",
                "device_name": "KEVIN-PC",
                "client_version": "0.1.0"
            })
        );
    }

    #[test]
    fn enroll_request_omits_optional_fields() {
        let req = EnrollRequest {
            token: "t".into(),
            public_key: "k".into(),
            device_name: None,
            client_version: None,
        };
        assert_eq!(
            serde_json::to_value(&req).unwrap(),
            json!({"token": "t", "public_key": "k"})
        );
    }

    #[test]
    fn enroll_response_parses_spec_sample() {
        let r: EnrollResponse =
            serde_json::from_str(r#"{ "device_id": 7, "server_time": 1767225600 }"#).unwrap();
        assert_eq!(
            r,
            EnrollResponse {
                device_id: 7,
                server_time: 1_767_225_600
            }
        );
    }

    const CONFIG_SAMPLE: &str = r#"{
      "server_time": 1767225600,
      "account": { "status": "mapped" },
      "settings": {
        "sample_interval_seconds": 15,
        "grace_period_seconds": 30,
        "kill_after_seconds": 10,
        "offline_grace_period_seconds": 60,
        "warn_seconds": 300
      },
      "ignore_processes": ["explorer.exe", "LogiOverlay.exe"],
      "watch_processes": [
        { "process": "spotify.exe", "title": "Spotify (no window)" }
      ]
    }"#;

    #[test]
    fn config_response_parses_spec_sample() {
        let r: ConfigResponse = serde_json::from_str(CONFIG_SAMPLE).unwrap();
        assert_eq!(r.server_time, 1_767_225_600);
        assert_eq!(r.account.status, AccountStatus::Mapped);
        assert_eq!(
            r.settings,
            Settings {
                sample_interval_seconds: Some(15),
                grace_period_seconds: Some(30),
                kill_after_seconds: Some(10),
                offline_grace_period_seconds: Some(60),
                warn_seconds: Some(300),
            }
        );
        assert_eq!(r.ignore_processes, ["explorer.exe", "LogiOverlay.exe"]);
        assert_eq!(
            r.watch_processes,
            [WatchProcess {
                process: "spotify.exe".into(),
                title: "Spotify (no window)".into()
            }]
        );
    }

    #[test]
    fn config_response_tolerates_missing_and_unknown_fields() {
        let r: ConfigResponse = serde_json::from_str(
            r#"{"server_time":1,"account":{"status":"unassigned","extra":1},
                "settings":{"warn_seconds":120,"future_key":true},"new_top":[]}"#,
        )
        .unwrap();
        assert_eq!(r.account.status, AccountStatus::Unassigned);
        assert_eq!(r.settings.warn_seconds, Some(120));
        assert_eq!(r.settings.sample_interval_seconds, None);
        assert!(r.ignore_processes.is_empty());
        assert!(r.watch_processes.is_empty());
    }

    #[test]
    fn default_limit_of_an_unassigned_account_parses() {
        let r: ConfigResponse = serde_json::from_str(
            r#"{"server_time":1,"account":{"status":"unassigned","default_limit":{"daily_seconds":1800}}}"#,
        )
        .unwrap();
        assert_eq!(r.account.default_limit.unwrap().daily_seconds, 1800);
    }

    #[test]
    fn account_status_untracked_parses() {
        let r: ConfigResponse =
            serde_json::from_str(r#"{"server_time":1,"account":{"status":"untracked"}}"#).unwrap();
        assert_eq!(r.account.status, AccountStatus::Untracked);
    }

    #[test]
    fn rx_request_serializes_like_spec_sample() {
        let spec: Value = serde_json::from_str(
            r#"{
              "account": { "sid": "S-1-5-21-1-2-3-1001", "name": "kevin" },
              "last_error": "",
              "windows": [
                { "title": "YouTube - Mozilla Firefox", "hostname": "www.youtube.com", "process": "firefox.exe" },
                { "title": "Notepad", "hostname": null, "process": "notepad.exe" }
              ]
            }"#,
        )
        .unwrap();
        let req = RxRequest {
            account: AccountRef {
                sid: "S-1-5-21-1-2-3-1001".into(),
                name: "kevin".into(),
            },
            last_error: String::new(),
            windows: vec![
                RxWindow {
                    title: "YouTube - Mozilla Firefox".into(),
                    hostname: Some("www.youtube.com".into()),
                    process: "firefox.exe".into(),
                    path: None,
                    url: None,
                },
                RxWindow {
                    title: "Notepad".into(),
                    hostname: None,
                    process: "notepad.exe".into(),
                    path: None,
                    url: None,
                },
            ],
        };
        assert_eq!(serde_json::to_value(&req).unwrap(), spec);
    }

    #[test]
    fn batch_request_serializes_in_documented_order() {
        let req = RxBatchRequest {
            account: AccountRef {
                sid: "S-1".into(),
                name: "kevin".into(),
            },
            last_error: String::new(),
            idempotency_key: "9f1c2d7e-4b0a-4c3e-8a55-0123456789ab".into(),
            samples: vec![RxSample {
                ts: 1_767_225_540,
                windows: vec![RxWindow {
                    title: "Notepad".into(),
                    hostname: None,
                    process: "notepad.exe".into(),
                    path: None,
                    url: None,
                }],
            }],
        };
        assert_eq!(
            serde_json::to_string(&req).unwrap(),
            r#"{"account":{"sid":"S-1","name":"kevin"},"last_error":"","idempotency_key":"9f1c2d7e-4b0a-4c3e-8a55-0123456789ab","samples":[{"ts":1767225540,"windows":[{"title":"Notepad","hostname":null,"process":"notepad.exe"}]}]}"#
        );
    }

    #[test]
    fn rx_request_matches_signature_vector_body_bytes() {
        // Body of the `rx_post` vector in docs/api/fixtures/signature-vectors.json.
        let req = RxRequest {
            account: AccountRef {
                sid: "S-1-5-21-1-2-3-1001".into(),
                name: "kevin".into(),
            },
            last_error: String::new(),
            windows: vec![RxWindow {
                title: "YouTube - Mozilla Firefox".into(),
                hostname: Some("www.youtube.com".into()),
                process: "firefox.exe".into(),
                path: None,
                url: None,
            }],
        };
        assert_eq!(
            serde_json::to_string(&req).unwrap(),
            r#"{"account":{"sid":"S-1-5-21-1-2-3-1001","name":"kevin"},"last_error":"","windows":[{"title":"YouTube - Mozilla Firefox","hostname":"www.youtube.com","process":"firefox.exe"}]}"#
        );
    }

    #[test]
    fn rx_response_parses_spec_sample() {
        let r: RxResponse = serde_json::from_str(
            r#"{
              "server_time": 1767225600,
              "account": { "status": "mapped" },
              "limits": [
                {
                  "id": 3,
                  "name": "Games",
                  "locked": false,
                  "remaining_seconds": 1500,
                  "total_seconds": 3600,
                  "current_slot": { "from": "14:00", "to": "18:00" },
                  "next_slot": null
                }
              ],
              "windows": [
                { "limit_ids": [3] },
                { "limit_ids": [] }
              ]
            }"#,
        )
        .unwrap();
        assert_eq!(r.limits.len(), 1);
        let l = &r.limits[0];
        assert_eq!((l.id, l.name.as_str(), l.locked), (3, "Games", false));
        assert_eq!((l.remaining_seconds, l.total_seconds), (1500, 3600));
        assert_eq!(
            l.current_slot,
            Some(Slot {
                from: "14:00".into(),
                to: "18:00".into()
            })
        );
        assert_eq!(l.next_slot, None);
        assert_eq!(r.windows[0].limit_ids, [3]);
        assert!(r.windows[1].limit_ids.is_empty());
    }

    #[test]
    fn rx_response_for_unassigned_account_is_empty() {
        let r: RxResponse = serde_json::from_str(
            r#"{"server_time":1,"account":{"status":"unassigned"},"limits":[],"windows":[{"limit_ids":[]}]}"#,
        )
        .unwrap();
        assert!(r.limits.is_empty());
    }

    #[test]
    fn error_response_parses_spec_sample_with_server_time() {
        let r: ErrorResponse = serde_json::from_str(
            r#"{
              "error": {
                "code": "timestamp_out_of_window",
                "message": "Request timestamp is outside the allowed 300 second window.",
                "details": { "server_time": 1767225600 }
              }
            }"#,
        )
        .unwrap();
        assert_eq!(r.error.code, "timestamp_out_of_window");
        assert_eq!(r.error.server_time(), Some(1_767_225_600));
    }

    #[test]
    fn error_without_details_has_no_server_time() {
        let r: ErrorResponse =
            serde_json::from_str(r#"{"error":{"code":"bad_signature","message":"x"}}"#).unwrap();
        assert_eq!(r.error.server_time(), None);
    }

    #[test]
    fn utf8_titles_serialize_unescaped() {
        let w = RxWindow {
            title: "Canción – Ñandú ✓".into(),
            hostname: None,
            process: "spotify.exe".into(),
            path: None,
            url: None,
        };
        let json = serde_json::to_string(&w).unwrap();
        assert!(json.contains("Canción – Ñandú ✓"));
    }
}
