//! Rotating log file in the data directory (`%ProgramData%\WYT\wyt-service.log`).
//!
//! A plain file instead of the Windows event log: it needs no registered event source (so no
//! installer step), works identically in `--console` mode and is easy for a parent to read.
//! The file is rotated at [`MAX_BYTES`]; [`KEEP`] old files are kept, so the total stays small
//! (the AHK log was deleted at 1 MiB, CB-115).

use std::fs::{self, File, OpenOptions};
use std::io::Write as _;
use std::path::{Path, PathBuf};
use std::sync::Mutex;

use log::{Level, LevelFilter, Log, Metadata, Record};

pub const LOG_FILE: &str = "wyt-service.log";
pub const MAX_BYTES: u64 = 1024 * 1024;
pub const KEEP: u32 = 3;

/// `wyt-service.log` -> `wyt-service.log.1` -> `.2` -> `.3`; the oldest is dropped.
pub fn rotate(path: &Path, keep: u32) -> std::io::Result<()> {
    let numbered = |n: u32| {
        let mut s = path.as_os_str().to_owned();
        s.push(format!(".{n}"));
        PathBuf::from(s)
    };
    let oldest = numbered(keep);
    if oldest.exists() {
        fs::remove_file(&oldest)?;
    }
    for n in (1..keep).rev() {
        let from = numbered(n);
        if from.exists() {
            fs::rename(&from, numbered(n + 1))?;
        }
    }
    if path.exists() {
        fs::rename(path, numbered(1))?;
    }
    Ok(())
}

/// `2026-01-01T12:00:00Z` from Unix seconds (UTC, civil-from-days algorithm).
pub fn format_utc(secs: i64) -> String {
    let days = secs.div_euclid(86_400);
    let rem = secs.rem_euclid(86_400);
    let z = days + 719_468;
    let era = z.div_euclid(146_097);
    let doe = z.rem_euclid(146_097);
    let yoe = (doe - doe / 1_460 + doe / 36_524 - doe / 146_096) / 365;
    let doy = doe - (365 * yoe + yoe / 4 - yoe / 100);
    let mp = (5 * doy + 2) / 153;
    let d = doy - (153 * mp + 2) / 5 + 1;
    let m = if mp < 10 { mp + 3 } else { mp - 9 };
    let y = yoe + era * 400 + i64::from(m <= 2);
    format!(
        "{y:04}-{m:02}-{d:02}T{:02}:{:02}:{:02}Z",
        rem / 3_600,
        rem % 3_600 / 60,
        rem % 60
    )
}

#[derive(Debug)]
struct Sink {
    file: File,
    written: u64,
}

#[derive(Debug)]
pub struct FileLogger {
    path: PathBuf,
    sink: Mutex<Option<Sink>>,
    max_bytes: u64,
    also_stderr: bool,
    level: LevelFilter,
}

impl FileLogger {
    pub fn new(dir: &Path, also_stderr: bool, level: LevelFilter) -> Self {
        Self::with_limits(dir, also_stderr, level, MAX_BYTES)
    }

    pub fn with_limits(dir: &Path, also_stderr: bool, level: LevelFilter, max_bytes: u64) -> Self {
        Self {
            path: dir.join(LOG_FILE),
            sink: Mutex::new(None),
            max_bytes,
            also_stderr,
            level,
        }
    }

    fn open(&self) -> std::io::Result<Sink> {
        let file = OpenOptions::new()
            .create(true)
            .append(true)
            .open(&self.path)?;
        let written = file.metadata().map(|m| m.len()).unwrap_or(0);
        Ok(Sink { file, written })
    }

    fn write_line(&self, line: &str) {
        let mut guard = self.sink.lock().unwrap_or_else(|e| e.into_inner());
        if guard.as_ref().is_some_and(|s| s.written >= self.max_bytes) {
            *guard = None; // close before renaming (required on Windows)
            let _ = rotate(&self.path, KEEP);
        }
        if guard.is_none() {
            *guard = self.open().ok();
        }
        if let Some(sink) = guard.as_mut() {
            if sink.file.write_all(line.as_bytes()).is_ok() {
                sink.written += line.len() as u64;
            }
        }
    }
}

impl Log for FileLogger {
    fn enabled(&self, metadata: &Metadata<'_>) -> bool {
        metadata.level() <= self.level
    }

    fn log(&self, record: &Record<'_>) {
        if !self.enabled(record.metadata()) {
            return;
        }
        let now = std::time::SystemTime::now()
            .duration_since(std::time::UNIX_EPOCH)
            .map_or(0, |d| i64::try_from(d.as_secs()).unwrap_or(0));
        let level = match record.level() {
            Level::Error => "ERROR",
            Level::Warn => "WARN ",
            Level::Info => "INFO ",
            Level::Debug => "DEBUG",
            Level::Trace => "TRACE",
        };
        // One line per record: a message with newlines must not forge extra log lines.
        let msg = record.args().to_string().replace(['\r', '\n'], " // ");
        let line = format!("{} {level} {msg}\n", format_utc(now));
        if self.also_stderr {
            eprint!("{line}");
        }
        self.write_line(&line);
    }

    fn flush(&self) {}
}

/// Install the logger. Fails if one is already installed.
pub fn init(dir: &Path, console: bool) -> Result<(), log::SetLoggerError> {
    let level = match std::env::var("WYT_LOG").ok().as_deref() {
        Some("debug") => LevelFilter::Debug,
        Some("warn") => LevelFilter::Warn,
        Some("error") => LevelFilter::Error,
        _ => LevelFilter::Info,
    };
    log::set_boxed_logger(Box::new(FileLogger::new(dir, console, level)))?;
    log::set_max_level(level);
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn utc_formatting_matches_known_instants() {
        assert_eq!(format_utc(0), "1970-01-01T00:00:00Z");
        assert_eq!(format_utc(1_767_225_600), "2026-01-01T00:00:00Z");
        assert_eq!(format_utc(1_709_210_096), "2024-02-29T12:34:56Z");
    }

    fn log_line(l: &FileLogger, level: Level, msg: &str) {
        l.log(
            &Record::builder()
                .level(level)
                .args(format_args!("{msg}"))
                .build(),
        );
    }

    #[test]
    fn writes_lines_and_respects_the_level() {
        let dir = tempfile::tempdir().unwrap();
        let l = FileLogger::new(dir.path(), false, LevelFilter::Info);
        log_line(&l, Level::Info, "hello");
        log_line(&l, Level::Debug, "hidden");
        let text = fs::read_to_string(dir.path().join(LOG_FILE)).unwrap();
        assert_eq!(text.lines().count(), 1);
        assert!(text.contains("INFO  hello"), "{text}");
    }

    #[test]
    fn newlines_cannot_forge_log_lines() {
        let dir = tempfile::tempdir().unwrap();
        let l = FileLogger::new(dir.path(), false, LevelFilter::Info);
        log_line(&l, Level::Warn, "a\n2026 INFO forged");
        let text = fs::read_to_string(dir.path().join(LOG_FILE)).unwrap();
        assert_eq!(text.lines().count(), 1);
    }

    #[test]
    fn rotates_and_keeps_a_bounded_number_of_files() {
        let dir = tempfile::tempdir().unwrap();
        let l = FileLogger::with_limits(dir.path(), false, LevelFilter::Info, 200);
        for i in 0..200 {
            log_line(&l, Level::Info, &format!("line number {i}"));
        }
        let mut names: Vec<String> = fs::read_dir(dir.path())
            .unwrap()
            .map(|e| e.unwrap().file_name().to_string_lossy().into_owned())
            .collect();
        names.sort();
        assert_eq!(
            names,
            [
                "wyt-service.log",
                "wyt-service.log.1",
                "wyt-service.log.2",
                "wyt-service.log.3"
            ]
        );
        let newest = fs::read_to_string(dir.path().join(LOG_FILE)).unwrap();
        assert!(newest.contains("line number 199"));
    }
}
