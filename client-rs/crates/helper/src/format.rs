//! Pure text and ordering rules of the helper windows (`docs/client-behavior.md` section 6).

use wyt_ipc::StatusRow;

/// `FormatSeconds` (CB-130..CB-134): `H:MM:SS`, hours unpadded and unbounded, `-` for negatives.
pub fn format_seconds(seconds: i64) -> String {
    let sign = if seconds < 0 { "-" } else { "" };
    let s = seconds.unsigned_abs();
    format!("{sign}{}:{:02}:{:02}", s / 3600, s / 60 % 60, s % 60)
}

/// Status rows in display order (CB-144, CB-145): limits that have an active title first, one
/// row per title, then limits without a title; each group by limit name, case-insensitive. The
/// sort is stable and keeps limits that share a name (the AHK client dropped one).
pub fn order_status_rows(rows: &[StatusRow]) -> Vec<StatusRow> {
    let mut out = rows.to_vec();
    out.sort_by_cached_key(|r| (r.title.is_empty(), r.limit.to_lowercase()));
    out
}

/// One table row of the status window (CB-135, CB-136).
pub fn status_cells(r: &StatusRow) -> Vec<String> {
    vec![
        if r.locked { "L" } else { "" }.to_owned(),
        r.limit.clone(),
        r.title.clone(),
        format_seconds(r.remaining_seconds),
        r.current_slot.clone(),
        r.next_slot.clone(),
        format_seconds(r.total_seconds),
    ]
}

/// Column headers of the status table (AHK `BuildTimeGui`, section 6.2).
pub const STATUS_HEADERS: [&str; 7] = [
    "Lock",
    "Limit",
    "Title",
    "Now Left",
    "Current Slot",
    "Next Slot",
    "Total Left",
];

/// Rows shown without scrolling (CB-137).
pub fn visible_rows(count: usize) -> usize {
    count.min(20)
}

/// Fixed-width text table for a read-only monospace control. Cells are flattened to one line.
pub fn render_table(headers: &[&str], rows: &[Vec<String>]) -> String {
    let clean = |s: &str| s.replace(['\r', '\n', '\t'], " ");
    let rows: Vec<Vec<String>> = rows
        .iter()
        .map(|r| r.iter().map(|c| clean(c)).collect())
        .collect();
    let mut widths: Vec<usize> = headers.iter().map(|h| h.chars().count()).collect();
    for r in &rows {
        for (i, c) in r.iter().enumerate() {
            if i < widths.len() {
                widths[i] = widths[i].max(c.chars().count());
            }
        }
    }
    let line = |cells: &[String]| {
        let mut s = String::new();
        for (i, w) in widths.iter().enumerate() {
            let c = cells.get(i).map_or("", String::as_str);
            s.push_str(c);
            if i + 1 < widths.len() {
                s.push_str(&" ".repeat(w - c.chars().count() + 2));
            }
        }
        s
    };
    let head: Vec<String> = headers.iter().map(|h| (*h).to_owned()).collect();
    let mut lines = vec![line(&head)];
    lines.extend(rows.iter().map(|r| line(r)));
    lines.join("\r\n")
}

#[cfg(test)]
mod tests {
    use super::*;

    fn row(limit: &str, title: &str) -> StatusRow {
        StatusRow {
            locked: false,
            limit: limit.into(),
            title: title.into(),
            remaining_seconds: 61,
            current_slot: "a".into(),
            next_slot: "b".into(),
            total_seconds: 3661,
        }
    }

    #[test]
    fn format_seconds_matches_ahk() {
        // CB-130..CB-134
        for (s, t) in [
            (0, "0:00:00"),
            (59, "0:00:59"),
            (60, "0:01:00"),
            (3599, "0:59:59"),
            (3600, "1:00:00"),
            (3661, "1:01:01"),
            (360_000, "100:00:00"),
            (-5, "-0:00:05"),
            (-3661, "-1:01:01"),
        ] {
            assert_eq!(format_seconds(s), t);
        }
        assert_eq!(format_seconds(i64::MIN).chars().next(), Some('-'));
    }

    #[test]
    fn status_cells_follow_the_row_layout() {
        // CB-135, CB-136
        let mut r = row("Games", "Doom");
        assert_eq!(
            status_cells(&r),
            ["", "Games", "Doom", "0:01:01", "a", "b", "1:01:01"]
        );
        r.locked = true;
        assert_eq!(status_cells(&r)[0], "L");
    }

    #[test]
    fn status_rows_titled_first_then_by_name_keeping_duplicates() {
        // CB-144, CB-145
        let rows = [
            row("zeta", ""),
            row("beta", "w2"),
            row("Alpha", ""),
            row("beta", "w1"),
            row("Beta", "w3"),
        ];
        let o: Vec<_> = order_status_rows(&rows)
            .iter()
            .map(|r| (r.limit.clone(), r.title.clone()))
            .collect();
        let want = [
            ("beta", "w2"),
            ("beta", "w1"),
            ("Beta", "w3"),
            ("Alpha", ""),
            ("zeta", ""),
        ];
        assert_eq!(o.len(), want.len());
        for (g, w) in o.iter().zip(want) {
            assert_eq!((g.0.as_str(), g.1.as_str()), w);
        }
    }

    #[test]
    fn at_most_twenty_rows_are_visible() {
        // CB-137
        assert_eq!(visible_rows(25), 20);
        assert_eq!(visible_rows(3), 3);
    }

    #[test]
    fn table_pads_columns_and_flattens_cells() {
        let t = render_table(&["A", "Bee"], &[vec!["xxx".into(), "y\nz".into()]]);
        assert_eq!(t, "A    Bee\r\nxxx  y z");
    }
}
