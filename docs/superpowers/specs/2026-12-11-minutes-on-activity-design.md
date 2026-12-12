# Minutes on an activity: design

Date: 2026-12-11. Status: **approved** (2026-12-11).

## Intent

To give a child "60 minutes of Games a day" the parent adds a limit on the child's page, sets its
minutes, then switches the activity on in Activities. The parent wants to do it in one place, by
activity.

## Approaches

| Approach | Trade-off | |
|---|---|---|
| **A. A daily-minutes box per child on each activity** | One step; uses ordinary limits, so nothing new in time calculation or on the PCs. | **Chosen** |
| B. The same list on each child's page | Same mechanics, but the parent asked to start from the activity. | Not chosen |
| C. One budget per activity shared by all children | A new kind of limit and calculation. | Not chosen |

## Design

Each activity card (not "Everything else") gets a **Daily minutes** section: one row per child with a
number box and a Save button. It works without script.

The box edits the activity's **own limit** of that child: the limit that is not the Total, has the
same name as the activity, and counts it.

| The parent saves | The child has no own limit | The child has one |
|---|---|---|
| a number (0 or more) | create a limit named after the activity, count the activity against it, set its daily minutes | set its daily minutes |
| nothing (empty) | nothing happens | remove the limit, if this activity is the only one counting against it and it has no other settings; otherwise refuse and say to edit it on the child's page |

- The box shows the own limit's daily minutes, empty when there is no own limit.
- If a limit with the activity's name exists but does not count the activity, saving a number counts
  the activity against it and sets its minutes.
- An activity named like the child's Total limit is refused: the Total is not an activity's limit.
- Renaming an activity renames its own limits with it, so the box keeps working.
- Saving an empty box over an own limit that has no daily minutes changes nothing, so an untouched
  box never unblocks an activity (added while planning).
- 0 means no time for that activity, as everywhere else.
- Time in the activity still counts against the Total limit too, as today.
- Weekday minutes, time windows and weekly caps stay on the child's page.

One command, `SetActivityMinutes(child, activity, minutes|empty)`, audited like other changes. All
steps run in one transaction.

## Parent API

`/activities` already lists the limits each activity counts against; each entry gains
`minutes_day` (number or null) and `own` (true for the activity's own limit). Writing through the
API comes with the action catalogue (step 3 of the parent API), at token level **manage**.

## Not included

No new limit type, no shared budget, no change to time calculation or to the Windows client.

## Testing

Strict TDD through the test gate: each row of the table above, rename, the Total-name refusal, the
form on the activity card, and the Spanish texts.
