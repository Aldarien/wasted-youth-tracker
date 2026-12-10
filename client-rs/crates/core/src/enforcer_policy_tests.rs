//! Tests of the block and session-end parts of the enforcer (kept apart from `enforcer.rs`).

use super::*;
use crate::clock::FakeClock;
use std::collections::HashMap;

fn window(id: u64, title: &str) -> Window {
    Window {
        title: title.into(),
        ids: vec![id],
        process: "chrome.exe".into(),
        pid: None,
        path: None,
    }
}

fn limit(id: u32, remaining: i64, titles: &[&str]) -> LimitStatus {
    LimitStatus {
        id,
        locked: false,
        remaining,
        total: 3600,
        current_slot: String::new(),
        next_slot: String::new(),
        name: format!("L{id}"),
        titles: titles.iter().map(|t| (*t).to_owned()).collect(),
    }
}

fn enforcer(policy: Policy) -> (FakeClock, Enforcer<FakeClock>) {
    let clock = FakeClock::new(0);
    let mut e = Enforcer::new(clock.clone(), &Config::default());
    e.set_policy(policy);
    (clock, e)
}

fn lookup(ws: &[Window]) -> HashMap<u64, String> {
    ws.iter()
        .flat_map(|w| w.ids.iter().map(|&id| (id, w.title.clone())))
        .collect()
}

fn policy(time_up: SessionEnd, on_return: SessionEnd) -> Policy {
    Policy {
        time_up,
        on_return,
        total_limit_id: Some(7),
    }
}

fn total_exhausted(titles: &[&str]) -> [LimitStatus; 1] {
    [limit(7, 0, titles)]
}

fn ends(actions: &[Action]) -> bool {
    actions.iter().any(|a| matches!(a, Action::EndSession(_)))
}

#[test]
fn a_blocked_window_is_closed_after_the_short_grace_not_the_usual_one() {
    let (clock, mut e) = enforcer(Policy::default());
    let ws = [window(1, "Funny videos - Google Chrome")];
    assert_eq!(
        e.block(&ws),
        vec![Action::Blocked(vec!["Funny videos - Google Chrome".into()])]
    );
    assert!(e.block(&ws).is_empty(), "the message is shown once");
    clock.advance(BLOCKED_GRACE_SECONDS - 1);
    assert!(e.tick(&lookup(&ws)).is_empty());
    clock.advance(1);
    assert_eq!(
        e.tick(&lookup(&ws)),
        vec![Action::Close {
            id: 1,
            title: "Funny videos - Google Chrome".into()
        }]
    );
}

#[test]
fn a_window_over_its_time_limit_is_never_given_a_longer_life_by_a_block() {
    let (clock, mut e) = enforcer(Policy::default());
    let ws = [window(1, "Game")];
    e.on_sample(&ws, &[limit(1, 0, &["Game"])]); // doomed with the usual 30 s grace
    clock.advance(2);
    assert!(e.block(&ws).is_empty(), "already doomed: no second message");
    clock.advance(BLOCKED_GRACE_SECONDS - 2);
    assert!(
        e.tick(&lookup(&ws)).is_empty(),
        "the usual grace still runs"
    );
    clock.advance(30);
    let due = e.tick(&lookup(&ws));
    assert!(
        due.iter().any(|a| matches!(a, Action::Close { id: 1, .. })),
        "closed on the old schedule: {due:?}"
    );
}

#[test]
fn at_the_end_of_the_time_the_session_is_ended_after_the_close_period() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::None));
    let ws = [window(1, "Game")];
    // the sign-in itself: time left
    assert!(e.on_sample(&ws, &[limit(7, 5000, &["Game"])]).is_empty());
    clock.advance(15);
    let actions = e.on_sample(&ws, &total_exhausted(&["Game"]));
    let wait = 30 + 10 + TIME_UP_EXTRA_SECONDS;
    assert!(actions.contains(&Action::EndingSoon {
        kind: SessionEnd::Logoff,
        seconds: wait
    }));
    clock.advance(wait - 1);
    assert!(!ends(&e.tick(&lookup(&ws))));
    clock.advance(1);
    assert!(e
        .tick(&lookup(&ws))
        .contains(&Action::EndSession(SessionEnd::Logoff)));
    assert!(!ends(&e.tick(&lookup(&ws))), "only once");
}

#[test]
fn time_added_before_it_happens_cancels_the_end() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Lock, SessionEnd::None));
    let ws = [window(1, "Game")];
    e.on_sample(&ws, &[limit(7, 100, &["Game"])]);
    e.on_sample(&ws, &total_exhausted(&["Game"]));
    clock.advance(20);
    e.on_sample(&ws, &[limit(7, 600, &["Game"])]); // ten minutes were added
    clock.advance(120);
    assert!(!ends(&e.tick(&lookup(&ws))));
}

#[test]
fn the_session_is_ended_even_with_nothing_open() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::None));
    e.on_sample(&[], &[limit(7, 100, &[])]);
    let actions = e.on_sample(&[], &total_exhausted(&[]));
    let wait = 30 + 10 + TIME_UP_EXTRA_SECONDS;
    assert_eq!(
        actions,
        vec![Action::EndingSoon {
            kind: SessionEnd::Logoff,
            seconds: wait
        }]
    );
    clock.advance(wait);
    assert_eq!(
        e.tick(&lookup(&[])),
        vec![Action::EndSession(SessionEnd::Logoff)]
    );
}

#[test]
fn an_action_chosen_after_the_time_ran_out_still_happens() {
    let (clock, mut e) = enforcer(policy(SessionEnd::None, SessionEnd::None));
    e.on_sample(&[], &[limit(7, 100, &[])]);
    assert!(e.on_sample(&[], &total_exhausted(&[])).is_empty());
    e.set_policy(policy(SessionEnd::Logoff, SessionEnd::None));
    e.on_sample(&[], &total_exhausted(&[]));
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&[]))));
}

#[test]
fn after_it_ran_it_repeats_only_while_something_is_open() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Lock, SessionEnd::None));
    e.on_sample(&[], &[limit(7, 100, &[])]);
    e.on_sample(&[], &total_exhausted(&[]));
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&[]))));
    // locked, nothing open: no further warnings
    e.set_policy(policy(SessionEnd::Lock, SessionEnd::None)); // the periodic config refresh
    assert!(e.on_sample(&[], &total_exhausted(&[])).is_empty());
    // unlocked and using something again
    let ws = [window(1, "Game")];
    e.on_sample(&ws, &total_exhausted(&["Game"]));
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&ws))));
    // time added and used up again: back to the start
    e.on_sample(&[], &[limit(7, 100, &[])]);
    e.on_sample(&[], &total_exhausted(&[]));
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&[]))));
}

#[test]
fn coming_back_after_the_time_was_up_ends_the_session_after_a_warning() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::Shutdown));
    // the very first answer of this sign-in already says "no time left"
    let actions = e.on_sample(&[], &total_exhausted(&[]));
    assert_eq!(
        actions,
        vec![Action::EndingSoon {
            kind: SessionEnd::Shutdown,
            seconds: RETURN_WARNING_SECONDS
        }]
    );
    clock.advance(RETURN_WARNING_SECONDS);
    assert_eq!(
        e.tick(&lookup(&[])),
        vec![Action::EndSession(SessionEnd::Shutdown)]
    );
}

#[test]
fn a_normal_sign_in_with_time_left_is_not_a_return() {
    let (_clock, mut e) = enforcer(policy(SessionEnd::None, SessionEnd::Shutdown));
    assert!(e.on_sample(&[], &[limit(7, 5000, &[])]).is_empty());
    // running out later in the same session is "time up", not a return: no return action
    let actions = e.on_sample(&[window(1, "x")], &total_exhausted(&["x"]));
    assert!(!actions
        .iter()
        .any(|a| matches!(a, Action::EndingSoon { .. })));
}

#[test]
fn without_a_total_limit_or_with_actions_off_nothing_ever_ends() {
    for p in [
        Policy {
            time_up: SessionEnd::Logoff,
            on_return: SessionEnd::Logoff,
            total_limit_id: None,
        },
        Policy::default(),
    ] {
        let (clock, mut e) = enforcer(p);
        e.on_sample(&[window(1, "x")], &total_exhausted(&["x"]));
        clock.advance(1000);
        assert!(!ends(&e.tick(&lookup(&[window(1, "x")]))));
    }
}

#[test]
fn with_enforcement_disabled_the_end_is_only_reported() {
    let clock = FakeClock::new(0);
    let config = Config {
        disable_enforcement: true,
        ..Config::default()
    };
    let mut e = Enforcer::new(clock.clone(), &config);
    e.set_policy(policy(SessionEnd::Logoff, SessionEnd::None));
    e.on_sample(&[window(1, "g")], &[limit(7, 5, &["g"])]);
    e.on_sample(&[window(1, "g")], &total_exhausted(&["g"]));
    clock.advance(1000);
    let actions = e.tick(&lookup(&[window(1, "g")]));
    assert!(actions
        .iter()
        .any(|a| matches!(a, Action::Skipped(m) if m.contains("signed out"))));
    assert!(!ends(&actions));
}

#[test]
fn an_activity_that_does_not_count_against_the_total_keeps_the_session_while_it_has_time() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::None));
    let ws = [window(1, "Homework")];
    e.on_sample(&ws, &[limit(7, 100, &[]), limit(8, 3000, &["Homework"])]);
    // the total ran out, the homework is on its own limit and still has time
    let now = [limit(7, 0, &[]), limit(8, 2900, &["Homework"])];
    assert!(e.on_sample(&ws, &now).is_empty());
    clock.advance(1000);
    assert!(!ends(&e.tick(&lookup(&ws))));
}

#[test]
fn the_session_ends_when_the_free_activity_runs_out_too() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::None));
    let ws = [window(1, "Homework")];
    e.on_sample(&ws, &[limit(7, 0, &[]), limit(8, 100, &["Homework"])]);
    let out = [limit(7, 0, &[]), limit(8, 0, &["Homework"])];
    assert!(!e.on_sample(&ws, &out).is_empty());
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&ws))));
}

#[test]
fn something_that_counts_against_the_total_still_ends_the_session() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::None));
    let ws = [window(1, "Homework"), window(2, "Game")];
    let now = [limit(7, 0, &["Game"]), limit(8, 2900, &["Homework"])];
    assert!(!e.on_sample(&ws, &now).is_empty());
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&ws))));
}

#[test]
fn opening_something_that_counts_after_the_free_activity_ends_the_session() {
    let (clock, mut e) = enforcer(policy(SessionEnd::Logoff, SessionEnd::None));
    let school = [window(1, "Homework")];
    assert!(e
        .on_sample(&school, &[limit(7, 0, &[]), limit(8, 2900, &["Homework"])])
        .is_empty());
    let both = [window(1, "Homework"), window(2, "Game")];
    let now = [limit(7, 0, &["Game"]), limit(8, 2900, &["Homework"])];
    assert!(!e.on_sample(&both, &now).is_empty());
    clock.advance(300);
    assert!(ends(&e.tick(&lookup(&both))));
}
