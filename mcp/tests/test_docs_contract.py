"""The named tools must send what docs/api/parent-v1.md says the actions take."""

import json
import re
from pathlib import Path

import httpx
import pytest

from wyt_mcp import tools

DOC = Path(__file__).resolve().parents[2] / "docs" / "api" / "parent-v1.md"
ROW = re.compile(r"^\| `(\w+)` \| [^|]+ \| (.*) \|$")


def documented_actions() -> dict[str, set[str]]:
    in_actions = False
    table = {}
    for line in DOC.read_text(encoding="utf-8").splitlines():
        if line.startswith("### Actions"):
            in_actions = True
        elif in_actions and line.startswith("#"):
            break
        elif in_actions and (row := ROW.match(line)):
            table[row.group(1)] = fields_of(row.group(2))
    return table


def split_items(cell: str) -> list[str]:
    """Comma separated items, ignoring commas inside parentheses."""
    items, depth, current = [], 0, ""
    for char in cell:
        depth += (char == "(") - (char == ")")
        if char == "," and depth == 0:
            items.append(current)
            current = ""
        else:
            current += char
    return items + [current]


def fields_of(cell: str) -> dict[str, bool]:
    """field -> required, from the first backticked word of each item. An item
    with a parenthesised note (optional, conditional) is not counted as required."""
    found = {}
    for item in split_items(cell):
        if word := re.search(r"`(\w+)`", item):
            found[word.group(1)] = "(" not in item
    return found


def test_the_action_table_was_found():
    table = documented_actions()
    assert len(table) > 30
    assert set(table["grantMinutes"]) == {"userId", "limitId", "minutes"}
    assert table["addAccessRule"]["ruleKind"] and not table["addAccessRule"]["ruleMinutes"]
    assert "except" not in table["addAccessRule"]


@pytest.mark.parametrize("tool", sorted(tools.ACTION_FOR_TOOL))
def test_declared_actions_and_fields_are_documented(tool):
    table = documented_actions()
    for action, fields in tools.ACTION_FOR_TOOL[tool].items():
        assert action in table, f"{tool}: {action} is not in the doc"
        assert set(fields) <= set(table[action]), f"{tool}: {action} fields differ from the doc"


async def sent_by(make_client, call):
    seen = []

    def handler(request: httpx.Request) -> httpx.Response:
        if request.method == "GET":
            return httpx.Response(200, json={"date": "2026-12-11"})
        seen.append((request.url.path.rsplit("/", 1)[1], set(json.loads(request.content))))
        return httpx.Response(200, json={"status": "done"})

    await call(make_client(handler))
    return seen


CALLS = {
    "grant_minutes": [lambda c: tools.grant_minutes(c, "ana", 1, 5)],
    "block_now": [lambda c: tools.block_now(c, "ana", 1, "today")],
    "allow_today": [lambda c: tools.allow_today(c, "ana", 1)],
    "undo_todays_changes": [lambda c: tools.undo_todays_changes(c, "ana", 1)],
    "answer_time_request": [
        lambda c: tools.answer_time_request(c, 1, True, 10),
        lambda c: tools.answer_time_request(c, 1, False),
    ],
    "add_access_entry": [
        lambda c: tools.add_access_entry(c, "site", "except", "x.com", "ana", 30),
    ],
    "remove_access_entry": [lambda c: tools.remove_access_entry(c, "k", "ana")],
}


def test_every_declared_tool_has_a_call_to_check():
    assert set(CALLS) == set(tools.ACTION_FOR_TOOL)


@pytest.mark.parametrize("tool", sorted(CALLS))
async def test_what_a_tool_really_sends_is_what_is_declared(make_client, tool):
    declared = tools.ACTION_FOR_TOOL[tool]
    table = documented_actions()
    for call in CALLS[tool]:
        for action, fields in await sent_by(make_client, call):
            assert action in declared
            assert fields <= set(declared[action])
            # Required means: no parenthesised note in the doc's cell (conditional
            # and optional fields have one, so they are not checked here).
            required = {f for f, needed in table[action].items() if needed}
            assert required <= fields, f"{tool}: {action} lacks {required - fields}"
    # and every declared action is exercised by some call
    exercised = {a for call in CALLS[tool] for a, _ in await sent_by(make_client, call)}
    assert exercised == set(declared)
