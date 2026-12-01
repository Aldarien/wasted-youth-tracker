//! The real named pipe (Windows only; needs a real PC to verify, see `MANUAL-CHECKS.md` HI-*).
//!
//! * One listening instance is always waiting; every accepted client gets its own instance.
//! * DACL (SDDL below): SYSTEM full control, interactive users read/write data but **not**
//!   `FILE_CREATE_PIPE_INSTANCE`, so a user process cannot create a look-alike instance of our
//!   pipe. Nobody else (no `Network`, no `Everyone`, no anonymous) gets access.
//! * `PIPE_REJECT_REMOTE_CLIENTS`: no connection from another machine, whatever the DACL says.
//! * `FILE_FLAG_FIRST_PIPE_INSTANCE` on the first instance: creation fails if some other process
//!   already owns the name (pipe squatting).
//! * Instances are non-blocking (`PIPE_NOWAIT`) so the main loop can poll them; reads use
//!   `PeekNamedPipe` first. The peer's identity comes from its token
//!   (`wyt_platform::win_token::Token::of_pipe_client`), never from a message.

use windows::core::PCWSTR;
use windows::Win32::Foundation::{LocalFree, HANDLE, HLOCAL, INVALID_HANDLE_VALUE};
use windows::Win32::Security::Authorization::{
    ConvertStringSecurityDescriptorToSecurityDescriptorW, SDDL_REVISION_1,
};
use windows::Win32::Security::{PSECURITY_DESCRIPTOR, SECURITY_ATTRIBUTES};
use windows::Win32::Storage::FileSystem::{
    ReadFile, WriteFile, FILE_FLAG_FIRST_PIPE_INSTANCE, PIPE_ACCESS_DUPLEX,
};
use windows::Win32::System::Pipes::{
    ConnectNamedPipe, CreateNamedPipeW, DisconnectNamedPipe, GetNamedPipeClientProcessId,
    PeekNamedPipe, PIPE_NOWAIT, PIPE_READMODE_BYTE, PIPE_REJECT_REMOTE_CLIENTS, PIPE_TYPE_BYTE,
    PIPE_UNLIMITED_INSTANCES,
};
use wyt_core::protocol::AccountRef;
use wyt_ipc::{encode, FrameBuffer, HelperMessage, ServiceMessage, MAX_FRAME_LEN};
use wyt_platform::win_token::Token;

use crate::pipe::{
    classify_connect, ConnectState, Connection, PeerIdentity, PipeError, PipeServer, PIPE_SDDL,
};

const BUFFER: u32 = (MAX_FRAME_LEN + 4) as u32;

/// An owned pipe handle.
#[derive(Debug)]
struct PipeHandle(HANDLE);

// SAFETY: a pipe handle is just a kernel object reference; it is used from one thread at a time
// (the hub serialises access behind a mutex).
unsafe impl Send for PipeHandle {}

impl Drop for PipeHandle {
    fn drop(&mut self) {
        // SAFETY: the handle is owned by this value and closed exactly once; disconnecting first
        // makes the client see a closed pipe at once.
        unsafe {
            let _ = DisconnectNamedPipe(self.0);
            let _ = windows::Win32::Foundation::CloseHandle(self.0);
        }
    }
}

fn err(what: &str, e: impl std::fmt::Display) -> PipeError {
    PipeError(format!("{what}: {e}"))
}

fn create_instance(name: &[u16], first: bool) -> Result<PipeHandle, PipeError> {
    let sddl: Vec<u16> = PIPE_SDDL.encode_utf16().chain(Some(0)).collect();
    let mut sd = PSECURITY_DESCRIPTOR::default();
    // SAFETY: SDDL is a valid NUL-terminated string; `sd` receives a LocalAlloc block freed below.
    unsafe {
        ConvertStringSecurityDescriptorToSecurityDescriptorW(
            PCWSTR(sddl.as_ptr()),
            SDDL_REVISION_1,
            &mut sd,
            None,
        )
    }
    .map_err(|e| err("security descriptor", e))?;
    let attrs = SECURITY_ATTRIBUTES {
        nLength: std::mem::size_of::<SECURITY_ATTRIBUTES>() as u32,
        lpSecurityDescriptor: sd.0,
        bInheritHandle: false.into(),
    };
    let mut open = PIPE_ACCESS_DUPLEX;
    if first {
        open |= FILE_FLAG_FIRST_PIPE_INSTANCE;
    }
    // SAFETY: `name` is NUL-terminated UTF-16; `attrs` and the descriptor behind it live until
    // after the call.
    let handle = unsafe {
        CreateNamedPipeW(
            PCWSTR(name.as_ptr()),
            open,
            PIPE_TYPE_BYTE | PIPE_READMODE_BYTE | PIPE_NOWAIT | PIPE_REJECT_REMOTE_CLIENTS,
            PIPE_UNLIMITED_INSTANCES,
            BUFFER,
            BUFFER,
            0,
            Some(&attrs),
        )
    };
    // SAFETY: `sd` was allocated by the conversion call above and is no longer needed (the
    // kernel copied it into the pipe).
    unsafe {
        let _ = LocalFree(HLOCAL(sd.0));
    }
    if handle == INVALID_HANDLE_VALUE {
        return Err(err("CreateNamedPipeW", windows::core::Error::from_win32()));
    }
    Ok(PipeHandle(handle))
}

/// The listening side.
#[derive(Debug)]
pub struct WinPipeServer {
    name: Vec<u16>,
    listening: Option<PipeHandle>,
}

impl WinPipeServer {
    /// Create the first instance. Fails if the name is already taken by another process.
    pub fn create(pipe_name: &str) -> Result<Self, PipeError> {
        let name: Vec<u16> = pipe_name.encode_utf16().chain(Some(0)).collect();
        let listening = create_instance(&name, true)?;
        Ok(Self {
            name,
            listening: Some(listening),
        })
    }
}

impl PipeServer for WinPipeServer {
    fn try_accept(&mut self) -> Result<Option<Box<dyn Connection>>, PipeError> {
        if self.listening.is_none() {
            self.listening = Some(create_instance(&self.name, false)?);
        }
        let Some(instance) = &self.listening else {
            return Ok(None);
        };
        // SAFETY: valid server pipe handle; no OVERLAPPED because the instance is non-blocking.
        let result = unsafe { ConnectNamedPipe(instance.0, None) };
        let code = result.as_ref().err().map(|e| {
            // HRESULT_FROM_WIN32 -> the plain Win32 code
            (e.code().0 as u32) & 0xFFFF
        });
        match classify_connect(code) {
            ConnectState::Connected => {}
            ConnectState::Listening => return Ok(None),
            ConnectState::Broken => {
                // Never keep a dead instance as "the listener": drop it (disconnect + close) so
                // the next poll creates a fresh one.
                self.listening = None;
                let e = result.expect_err("broken implies an error");
                return Err(err("ConnectNamedPipe", e));
            }
        }
        let handle = self.listening.take().expect("checked above");
        Ok(Some(Box::new(WinConnection {
            handle,
            buffer: FrameBuffer::new(),
            peer: None,
        })))
    }
}

struct WinConnection {
    handle: PipeHandle,
    buffer: FrameBuffer,
    peer: Option<PeerIdentity>,
}

impl WinConnection {
    /// Bytes waiting in the pipe.
    fn available(&self) -> Result<u32, PipeError> {
        let mut avail = 0u32;
        // SAFETY: valid pipe handle; only the "bytes available" out-parameter is requested.
        unsafe { PeekNamedPipe(self.handle.0, None, 0, None, Some(&mut avail), None) }
            .map_err(|e| err("PeekNamedPipe", e))?;
        Ok(avail)
    }
}

impl Connection for WinConnection {
    fn send(&mut self, msg: &ServiceMessage) -> Result<(), PipeError> {
        let frame = encode(msg).map_err(|e| err("encode", e))?;
        let mut written = 0u32;
        // SAFETY: valid pipe handle; `frame` is readable for its whole length.
        unsafe { WriteFile(self.handle.0, Some(&frame), Some(&mut written), None) }
            .map_err(|e| err("WriteFile", e))?;
        if written as usize == frame.len() {
            Ok(())
        } else {
            // A non-blocking pipe took only part of it: the helper is not reading. Treat as dead.
            Err(PipeError("pipe full".into()))
        }
    }

    fn try_recv(&mut self) -> Result<Option<HelperMessage>, PipeError> {
        loop {
            // A complete frame may already be buffered (several messages in one read).
            if let Some(m) = self
                .buffer
                .next_message::<HelperMessage>()
                .map_err(|e| err("decode", e))?
            {
                return Ok(Some(m));
            }
            // An oversized or garbage header errors above; a flood of valid-looking partial data
            // is bounded because the decoder rejects any length over MAX_FRAME_LEN.
            let avail = self.available()?;
            if avail == 0 {
                return Ok(None);
            }
            let mut chunk = [0u8; 4096];
            let want = (avail as usize).min(chunk.len());
            let mut read = 0u32;
            // SAFETY: valid pipe handle; `chunk[..want]` is writable.
            unsafe {
                ReadFile(
                    self.handle.0,
                    Some(&mut chunk[..want]),
                    Some(&mut read),
                    None,
                )
            }
            .map_err(|e| err("ReadFile", e))?;
            self.buffer.push(&chunk[..read as usize]);
        }
    }

    fn peer(&mut self) -> Result<PeerIdentity, PipeError> {
        if let Some(p) = &self.peer {
            return Ok(p.clone());
        }
        // The token of the pipe client, as Windows recorded it when the client connected.
        let token = Token::of_pipe_client(self.handle.0)
            .ok_or_else(|| PipeError("cannot read the client token".into()))?;
        let session = token
            .session_id()
            .ok_or_else(|| PipeError("client token has no session".into()))?;
        let account = token
            .account()
            .ok_or_else(|| PipeError("client token has no user".into()))?;
        let mut pid = 0u32;
        // SAFETY: valid server pipe handle; `pid` is a valid out-pointer.
        unsafe { GetNamedPipeClientProcessId(self.handle.0, &mut pid) }
            .map_err(|e| err("GetNamedPipeClientProcessId", e))?;
        let identity = PeerIdentity {
            session,
            account: AccountRef {
                sid: account.sid,
                name: account.name,
            },
            pid,
        };
        self.peer = Some(identity.clone());
        Ok(identity)
    }
}
