//! Framing and serialization.
//!
//! Wire format: `u32` little-endian payload length, then the payload: a UTF-8 JSON object
//! `{"v": 2, "body": {...}}`.
//!
//! **Why JSON.** The messages are tiny and rare (a few per minute), the helper and the service
//! are built from the same workspace, and JSON is trivially inspectable when debugging on a real
//! PC. A binary format would save bytes nobody needs. Safety comes from the framing instead: a
//! hard length limit checked on the header before anything is allocated, a version checked
//! before the body is interpreted, and strict typed decoding (unknown message types and fields
//! of the wrong type are errors).

use std::fmt;
use std::io::{self, Read, Write};

use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};

/// Current protocol version. Bumped on any incompatible change; mismatches are rejected.
pub const PROTOCOL_VERSION: u32 = 2;
/// Largest accepted payload (the length header excluded). A status window with 100 rows is
/// about 15 KiB, so 64 KiB is generous and still harmless to allocate.
pub const MAX_FRAME_LEN: usize = 64 * 1024;
const HEADER_LEN: usize = 4;

#[derive(Debug)]
pub enum CodecError {
    /// The length header exceeds [`MAX_FRAME_LEN`] (or the message to send would).
    TooLarge(usize),
    /// The stream ended inside a frame.
    Truncated,
    /// The stream ended cleanly between frames.
    Closed,
    UnsupportedVersion(u32),
    /// Not valid JSON of the expected shape (including an empty frame).
    Malformed(String),
    Io(io::Error),
}

impl fmt::Display for CodecError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::TooLarge(n) => write!(f, "frame of {n} bytes exceeds the {MAX_FRAME_LEN} limit"),
            Self::Truncated => f.write_str("stream ended inside a frame"),
            Self::Closed => f.write_str("stream closed"),
            Self::UnsupportedVersion(v) => {
                write!(
                    f,
                    "protocol version {v} is not supported (want {PROTOCOL_VERSION})"
                )
            }
            Self::Malformed(m) => write!(f, "malformed frame: {m}"),
            Self::Io(e) => write!(f, "i/o error: {e}"),
        }
    }
}

impl std::error::Error for CodecError {}

impl From<io::Error> for CodecError {
    fn from(e: io::Error) -> Self {
        Self::Io(e)
    }
}

#[derive(Serialize)]
struct EnvelopeRef<'a, T> {
    v: u32,
    body: &'a T,
}

#[derive(Deserialize)]
struct Head {
    v: u32,
}

#[derive(Deserialize)]
struct Envelope<T> {
    body: T,
}

/// Serialize `msg` into one complete frame (header included).
pub fn encode<T: Serialize>(msg: &T) -> Result<Vec<u8>, CodecError> {
    let payload = serde_json::to_vec(&EnvelopeRef {
        v: PROTOCOL_VERSION,
        body: msg,
    })
    .map_err(|e| CodecError::Malformed(e.to_string()))?;
    if payload.len() > MAX_FRAME_LEN {
        return Err(CodecError::TooLarge(payload.len()));
    }
    let len = u32::try_from(payload.len()).map_err(|_| CodecError::TooLarge(payload.len()))?;
    let mut out = Vec::with_capacity(HEADER_LEN + payload.len());
    out.extend_from_slice(&len.to_le_bytes());
    out.extend_from_slice(&payload);
    Ok(out)
}

fn parse_payload<T: DeserializeOwned>(payload: &[u8]) -> Result<T, CodecError> {
    if payload.is_empty() {
        return Err(CodecError::Malformed("empty frame".into()));
    }
    let head: Head =
        serde_json::from_slice(payload).map_err(|e| CodecError::Malformed(e.to_string()))?;
    if head.v != PROTOCOL_VERSION {
        return Err(CodecError::UnsupportedVersion(head.v));
    }
    let env: Envelope<T> =
        serde_json::from_slice(payload).map_err(|e| CodecError::Malformed(e.to_string()))?;
    Ok(env.body)
}

/// Declared payload length from a header, validated against the limit.
fn payload_len(header: [u8; HEADER_LEN]) -> Result<usize, CodecError> {
    let len = u32::from_le_bytes(header) as usize;
    if len > MAX_FRAME_LEN {
        return Err(CodecError::TooLarge(len));
    }
    Ok(len)
}

/// Decode one frame from the start of `buf`. `Ok(None)` means more bytes are needed. On success
/// returns the message and how many bytes of `buf` it used. An oversized header is rejected as
/// soon as the four header bytes are there, before the body arrives.
pub fn decode_frame<T: DeserializeOwned>(buf: &[u8]) -> Result<Option<(T, usize)>, CodecError> {
    let Some(header) = buf.first_chunk::<HEADER_LEN>() else {
        return Ok(None);
    };
    let len = payload_len(*header)?;
    let Some(payload) = buf.get(HEADER_LEN..HEADER_LEN + len) else {
        return Ok(None);
    };
    Ok(Some((parse_payload(payload)?, HEADER_LEN + len)))
}

/// Accumulates bytes from a non-blocking pipe and yields complete messages.
#[derive(Debug, Default)]
pub struct FrameBuffer {
    buf: Vec<u8>,
}

impl FrameBuffer {
    pub fn new() -> Self {
        Self::default()
    }

    pub fn push(&mut self, bytes: &[u8]) {
        self.buf.extend_from_slice(bytes);
    }

    /// Bytes buffered that do not yet form a message.
    pub fn pending(&self) -> usize {
        self.buf.len()
    }

    /// The next complete message, if any. After an error the buffer is unusable: the connection
    /// must be dropped.
    pub fn next_message<T: DeserializeOwned>(&mut self) -> Result<Option<T>, CodecError> {
        match decode_frame(&self.buf)? {
            Some((msg, used)) => {
                self.buf.drain(..used);
                Ok(Some(msg))
            }
            None => Ok(None),
        }
    }
}

pub fn write_message<T: Serialize, W: Write>(w: &mut W, msg: &T) -> Result<(), CodecError> {
    w.write_all(&encode(msg)?)?;
    w.flush()?;
    Ok(())
}

/// Blocking read of one message. [`CodecError::Closed`] when the stream ends between frames,
/// [`CodecError::Truncated`] when it ends inside one.
pub fn read_message<T: DeserializeOwned, R: Read>(r: &mut R) -> Result<T, CodecError> {
    let mut header = [0u8; HEADER_LEN];
    let mut got = 0;
    while got < HEADER_LEN {
        match r.read(&mut header[got..])? {
            0 if got == 0 => return Err(CodecError::Closed),
            0 => return Err(CodecError::Truncated),
            n => got += n,
        }
    }
    let len = payload_len(header)?;
    let mut payload = vec![0u8; len];
    r.read_exact(&mut payload).map_err(|e| {
        if e.kind() == io::ErrorKind::UnexpectedEof {
            CodecError::Truncated
        } else {
            CodecError::Io(e)
        }
    })?;
    parse_payload(&payload)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::message::{
        AccountClaim, HelperMessage, LimitRow, ServiceMessage, StatusRow, WindowInfo,
    };
    use proptest::prelude::*;

    fn row() -> impl Strategy<Value = LimitRow> {
        (any::<u32>(), ".{0,40}").prop_map(|(limit_id, title)| LimitRow { limit_id, title })
    }

    fn status_row() -> impl Strategy<Value = StatusRow> {
        (
            any::<bool>(),
            ".{0,20}",
            ".{0,40}",
            any::<i64>(),
            ".{0,12}",
            ".{0,12}",
            any::<i64>(),
        )
            .prop_map(|(locked, limit, title, r, c, n, t)| StatusRow {
                locked,
                limit,
                title,
                remaining_seconds: r,
                current_slot: c,
                next_slot: n,
                total_seconds: t,
            })
    }

    fn service_msg() -> impl Strategy<Value = ServiceMessage> {
        prop_oneof![
            prop::collection::vec(row(), 0..8)
                .prop_map(|rows| ServiceMessage::ShowWarning { rows }),
            (
                prop::collection::vec(row(), 0..8),
                prop::option::of(".{0,60}")
            )
                .prop_map(|(rows, message)| ServiceMessage::ShowTimeUp { rows, message }),
            prop::collection::vec(status_row(), 0..8)
                .prop_map(|rows| ServiceMessage::ShowStatus { rows }),
            ".{0,80}".prop_map(|text| ServiceMessage::ShowError { text }),
            (any::<u64>(), ".{0,40}")
                .prop_map(|(hwnd, title)| ServiceMessage::CloseWindow { hwnd, title }),
            (any::<u64>(), ".{0,40}")
                .prop_map(|(hwnd, title)| ServiceMessage::KillWindow { hwnd, title }),
            prop::collection::vec(".{0,30}", 0..5)
                .prop_map(|titles| ServiceMessage::ShowBlocked { titles }),
            any::<bool>().prop_map(|enabled| ServiceMessage::ShowErrors { enabled }),
            any::<u64>().prop_map(|request| ServiceMessage::ListWindows { request }),
            "[a-z]{0,10}".prop_map(|kind| ServiceMessage::EndSession { kind }),
            (".{0,40}", any::<bool>())
                .prop_map(|(message, can_ask)| ServiceMessage::ShowEnding { message, can_ask }),
            Just(ServiceMessage::Ack),
            ".{0,40}".prop_map(|message| ServiceMessage::Error { message }),
        ]
    }

    fn helper_msg() -> impl Strategy<Value = HelperMessage> {
        prop_oneof![
            (
                any::<u32>(),
                any::<u32>(),
                prop::option::of((".{0,30}", ".{0,20}"))
            )
                .prop_map(|(pid, session, a)| HelperMessage::Hello {
                    pid,
                    session,
                    account: a.map(|(sid, name)| AccountClaim { sid, name }),
                }),
            Just(HelperMessage::Ack),
            Just(HelperMessage::RequestTime),
            (
                any::<u64>(),
                prop::collection::vec((any::<u64>(), ".{0,30}", ".{0,20}"), 0..6),
                prop::option::of(any::<u64>()),
                any::<bool>()
            )
                .prop_map(|(request, w, foreground, truncated)| {
                    HelperMessage::Windows {
                        request,
                        windows: w
                            .into_iter()
                            .map(|(id, title, process)| WindowInfo {
                                id,
                                title,
                                process,
                                url: None,
                                path: None,
                            })
                            .collect(),
                        foreground,
                        truncated,
                    }
                }),
            ".{0,40}".prop_map(|message| HelperMessage::Error { message }),
        ]
    }

    proptest! {
        #[test]
        fn service_messages_round_trip(m in service_msg()) {
            let bytes = encode(&m).unwrap();
            let (back, used) = decode_frame::<ServiceMessage>(&bytes).unwrap().unwrap();
            prop_assert_eq!(back, m);
            prop_assert_eq!(used, bytes.len());
        }

        #[test]
        fn helper_messages_round_trip_through_a_stream(m in helper_msg()) {
            let mut wire = Vec::new();
            write_message(&mut wire, &m).unwrap();
            let back: HelperMessage = read_message(&mut wire.as_slice()).unwrap();
            prop_assert_eq!(back, m);
        }

        /// Whatever the bytes are, decoding returns a value or an error and never panics.
        #[test]
        fn arbitrary_bytes_never_panic(bytes in prop::collection::vec(any::<u8>(), 0..300)) {
            let _ = decode_frame::<ServiceMessage>(&bytes);
            let _ = read_message::<HelperMessage, _>(&mut bytes.as_slice());
        }

        /// Every strict prefix of a frame is "incomplete", every split delivery reassembles.
        #[test]
        fn prefixes_are_incomplete_and_chunks_reassemble(m in service_msg(), cut in 1usize..40) {
            let bytes = encode(&m).unwrap();
            for n in 0..bytes.len() {
                prop_assert!(decode_frame::<ServiceMessage>(&bytes[..n]).unwrap().is_none());
            }
            let mut fb = FrameBuffer::new();
            for chunk in bytes.chunks(cut) {
                fb.push(chunk);
            }
            prop_assert_eq!(fb.next_message::<ServiceMessage>().unwrap(), Some(m));
            prop_assert_eq!(fb.pending(), 0);
        }
    }

    #[test]
    fn two_frames_in_one_buffer_come_out_in_order() {
        let mut fb = FrameBuffer::new();
        fb.push(&encode(&ServiceMessage::Ack).unwrap());
        fb.push(&encode(&ServiceMessage::ShowError { text: "x".into() }).unwrap());
        assert_eq!(
            fb.next_message::<ServiceMessage>().unwrap(),
            Some(ServiceMessage::Ack)
        );
        assert_eq!(
            fb.next_message::<ServiceMessage>().unwrap(),
            Some(ServiceMessage::ShowError { text: "x".into() })
        );
        assert_eq!(fb.next_message::<ServiceMessage>().unwrap(), None);
    }

    #[test]
    fn oversized_header_is_rejected_before_the_body_arrives() {
        let header = u32::try_from(MAX_FRAME_LEN + 1).unwrap().to_le_bytes();
        assert!(matches!(
            decode_frame::<ServiceMessage>(&header),
            Err(CodecError::TooLarge(n)) if n == MAX_FRAME_LEN + 1
        ));
        let huge = u32::MAX.to_le_bytes();
        assert!(matches!(
            read_message::<ServiceMessage, _>(&mut huge.as_slice()),
            Err(CodecError::TooLarge(_))
        ));
    }

    #[test]
    fn a_frame_exactly_at_the_limit_is_accepted_by_the_length_check() {
        let header = u32::try_from(MAX_FRAME_LEN).unwrap().to_le_bytes();
        // Header only: incomplete, not an error.
        assert!(decode_frame::<ServiceMessage>(&header).unwrap().is_none());
    }

    #[test]
    fn encoding_a_message_over_the_limit_fails() {
        let big = ServiceMessage::ShowError {
            text: "x".repeat(MAX_FRAME_LEN),
        };
        assert!(matches!(encode(&big), Err(CodecError::TooLarge(_))));
    }

    #[test]
    fn truncated_streams_are_told_apart_from_a_clean_close() {
        let bytes = encode(&ServiceMessage::Ack).unwrap();
        assert!(matches!(
            read_message::<ServiceMessage, _>(&mut [].as_slice()),
            Err(CodecError::Closed)
        ));
        for n in 1..bytes.len() {
            assert!(
                matches!(
                    read_message::<ServiceMessage, _>(&mut &bytes[..n]),
                    Err(CodecError::Truncated)
                ),
                "prefix of {n} bytes"
            );
        }
    }

    fn frame(json: &str) -> Vec<u8> {
        let mut v = u32::try_from(json.len()).unwrap().to_le_bytes().to_vec();
        v.extend_from_slice(json.as_bytes());
        v
    }

    #[test]
    fn unknown_version_is_rejected_even_if_the_body_is_garbage() {
        let f = frame(r#"{"v":99,"body":"whatever"}"#);
        assert!(matches!(
            decode_frame::<ServiceMessage>(&f),
            Err(CodecError::UnsupportedVersion(99))
        ));
        // A version 1 peer (before ListWindows) is refused, not half understood.
        let f = frame(r#"{"v":1,"body":{"type":"ack"}}"#);
        assert!(matches!(
            decode_frame::<ServiceMessage>(&f),
            Err(CodecError::UnsupportedVersion(1))
        ));
        let f = frame(r#"{"v":0,"body":{"type":"ack"}}"#);
        assert!(matches!(
            decode_frame::<ServiceMessage>(&f),
            Err(CodecError::UnsupportedVersion(0))
        ));
    }

    #[test]
    fn malformed_payloads_are_errors() {
        for json in [
            "",
            "not json",
            "[]",
            r#"{"body":{"type":"ack"}}"#,
            r#"{"v":2}"#,
            r#"{"v":2,"body":{"type":"launch_missiles"}}"#,
            r#"{"v":2,"body":{"type":"close_window","hwnd":"x","title":"t"}}"#,
            r#"{"v":2,"body":{"type":"close_window","hwnd":-1,"title":"t"}}"#,
        ] {
            assert!(
                matches!(
                    decode_frame::<ServiceMessage>(&frame(json)),
                    Err(CodecError::Malformed(_))
                ),
                "{json}"
            );
        }
    }

    #[test]
    fn a_helper_message_is_not_a_service_message() {
        let bytes = encode(&HelperMessage::Hello {
            pid: 1,
            session: 2,
            account: None,
        })
        .unwrap();
        assert!(decode_frame::<ServiceMessage>(&bytes).is_err());
    }

    #[test]
    fn the_wire_format_is_stable() {
        let bytes = encode(&ServiceMessage::Ack).unwrap();
        assert_eq!(&bytes[4..], br#"{"v":2,"body":{"type":"ack"}}"#);
        let bytes = encode(&ServiceMessage::ListWindows { request: 7 }).unwrap();
        assert_eq!(
            &bytes[4..],
            br#"{"v":2,"body":{"type":"list_windows","request":7}}"#
        );
        let bytes = encode(&HelperMessage::Windows {
            request: 7,
            windows: vec![WindowInfo {
                id: 1,
                title: "t".into(),
                process: "p.exe".into(),
                url: None,
                path: None,
            }],
            foreground: Some(1),
            truncated: false,
        })
        .unwrap();
        assert_eq!(
            &bytes[4..],
            br#"{"v":2,"body":{"type":"windows","request":7,"windows":[{"id":1,"title":"t","process":"p.exe"}],"foreground":1,"truncated":false}}"#
        );
        assert_eq!(
            u32::from_le_bytes(bytes[..4].try_into().unwrap()) as usize,
            bytes.len() - 4
        );
    }
}
