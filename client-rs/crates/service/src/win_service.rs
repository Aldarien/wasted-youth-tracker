//! Windows service skeleton (P3-6.1): service control manager integration. Windows only; the
//! logic it starts lives in [`crate::app`]. Needs a real PC to verify (see `README.md`).

use std::ffi::OsString;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::mpsc;
use std::sync::Arc;
use std::time::Duration;

use windows_service::service::{
    PowerEventParam, ServiceControl, ServiceControlAccept, ServiceExitCode, ServiceState,
    ServiceStatus, ServiceType,
};
use windows_service::service_control_handler::{self, ServiceControlHandlerResult};
use windows_service::{define_windows_service, service_dispatcher};

use crate::{app, logging, paths};

pub const SERVICE_NAME: &str = "WytService";

define_windows_service!(ffi_service_main, service_main);

/// Hand the process to the service control manager. Returns when the service has stopped.
pub fn run_dispatcher() -> Result<(), windows_service::Error> {
    service_dispatcher::start(SERVICE_NAME, ffi_service_main)
}

fn service_main(_arguments: Vec<OsString>) {
    // The error has nowhere to go but the log; the SCM only sees the exit code.
    if let Err(e) = run_service() {
        log::error!("service failed: {e}");
    }
}

fn status(state: ServiceState, accept: ServiceControlAccept, exit: u32) -> ServiceStatus {
    ServiceStatus {
        service_type: ServiceType::OWN_PROCESS,
        current_state: state,
        controls_accepted: accept,
        exit_code: ServiceExitCode::Win32(exit),
        checkpoint: 0,
        wait_hint: Duration::default(),
        process_id: None,
    }
}

fn run_service() -> Result<(), String> {
    let data_dir = paths::data_dir();
    // Logging is best effort: a service must start even when the log file cannot be opened.
    let _ = std::fs::create_dir_all(&data_dir);
    let _ = logging::init(&data_dir, false);

    let (stop_tx, stop_rx) = mpsc::channel::<()>();
    let resume = Arc::new(AtomicBool::new(false));
    let resume_for_handler = Arc::clone(&resume);

    let handler = move |control| match control {
        ServiceControl::Stop | ServiceControl::Shutdown => {
            let _ = stop_tx.send(());
            ServiceControlHandlerResult::NoError
        }
        ServiceControl::PowerEvent(
            PowerEventParam::ResumeAutomatic
            | PowerEventParam::ResumeSuspend
            | PowerEventParam::ResumeCritical,
        ) => {
            resume_for_handler.store(true, Ordering::SeqCst);
            ServiceControlHandlerResult::NoError
        }
        ServiceControl::PowerEvent(_) | ServiceControl::Interrogate => {
            ServiceControlHandlerResult::NoError
        }
        _ => ServiceControlHandlerResult::NotImplemented,
    };
    let handle = service_control_handler::register(SERVICE_NAME, handler)
        .map_err(|e| format!("register control handler: {e}"))?;

    let accept = ServiceControlAccept::STOP
        | ServiceControlAccept::SHUTDOWN
        | ServiceControlAccept::POWER_EVENT;
    handle
        .set_service_status(status(ServiceState::Running, accept, 0))
        .map_err(|e| e.to_string())?;

    let result = app::run_loop(&data_dir, stop_rx, resume);

    let exit = u32::from(result.is_err());
    let _ = handle.set_service_status(status(
        ServiceState::Stopped,
        ServiceControlAccept::empty(),
        exit,
    ));
    result
}
