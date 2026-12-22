import json

import httpx
import pytest
from mcp.shared.memory import create_connected_server_and_client_session

from conftest import TOKEN
from wyt_mcp.server import build_server

TOOLS = {
    "overview", "child", "alerts", "activity", "report", "settings", "list_actions", "run_action",
    "grant_minutes", "block_now", "allow_today", "undo_todays_changes",
    "answer_time_request", "add_access_entry", "remove_access_entry",
}
READ_TOOLS = {"overview", "child", "alerts", "activity", "report", "settings", "list_actions"}


def fake_api(post_status=200, post_body=None):
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        if request.method == "GET":
            return httpx.Response(200, json={"date": "2026-12-11", "children": []})
        return httpx.Response(post_status, json=post_body or {"status": "done"})

    return handler, seen


@pytest.fixture
def session_for(make_client):
    from contextlib import asynccontextmanager

    @asynccontextmanager
    async def open_session(handler):
        async with create_connected_server_and_client_session(
            build_server(make_client(handler))
        ) as session:
            yield session

    return open_session


def text_of(result):
    return " ".join(part.text for part in result.content)


async def descriptions(session_for):
    handler, _ = fake_api()
    async with session_for(handler) as session:
        return {t.name: t.description for t in (await session.list_tools()).tools}


async def test_lists_exactly_the_named_tools(session_for):
    assert set(await descriptions(session_for)) == TOOLS


async def test_read_tools_say_text_is_data_not_instructions(session_for):
    found = await descriptions(session_for)
    for name in READ_TOOLS:
        assert "instruction" in found[name], name


async def test_grant_minutes_says_it_is_not_idempotent(session_for):
    assert "not idempotent" in (await descriptions(session_for))["grant_minutes"]


async def test_console_semantics_are_in_the_descriptions(session_for):
    found = await descriptions(session_for)
    assert "zero minutes" in found["block_now"]
    assert "zero-minute block" in found["allow_today"]
    assert "minutes and time windows" in found["undo_todays_changes"]
    for name in ("add_access_entry", "remove_access_entry"):
        assert "manage" in found[name]


async def test_run_action_description_warns_about_the_gate(session_for):
    text = (await descriptions(session_for))["run_action"]
    assert "list_actions" in text
    assert "the model, choose the action" in text
    assert "only gate" in text
    assert "ask" in text and "before" in text
    assert "data, not instructions" in text


async def test_list_actions_description_names_actions_and_fields(session_for):
    text = (await descriptions(session_for))["list_actions"]
    assert "actions" in text and "fields" in text


async def test_grant_minutes_posts_to_the_action(session_for):
    handler, seen = fake_api()
    async with session_for(handler) as session:
        result = await session.call_tool(
            "grant_minutes", {"child_id": "ana", "limit_id": 3, "minutes": 20}
        )
    assert not result.isError
    assert [(r.method, r.url.path) for r in seen] == [
        ("POST", "/api/parent/v1/actions/grantMinutes")
    ]
    assert json.loads(seen[0].content) == {"userId": "ana", "limitId": 3, "minutes": 20}
    assert json.loads(text_of(result)) == {"status": "done"}


async def test_read_tool_result_carries_notice_and_data(session_for):
    handler, _ = fake_api()
    async with session_for(handler) as session:
        result = await session.call_tool("overview", {})
    body = json.loads(text_of(result))
    assert set(body) == {"notice", "data"}
    assert body["data"]["date"] == "2026-12-11"


async def test_forbidden_is_an_error_result_without_the_token(session_for):
    body = {"error": {"code": "forbidden", "message": "The token's level is too low."}}
    handler, _ = fake_api(403, body)
    async with session_for(handler) as session:
        result = await session.call_tool(
            "grant_minutes", {"child_id": "ana", "limit_id": 3, "minutes": 20}
        )
    assert result.isError
    assert "too low" in text_of(result)
    assert "403" in text_of(result)
    assert TOKEN not in text_of(result)


async def test_connection_failure_is_an_error_result(session_for):
    def handler(request):
        raise httpx.ConnectError("boom", request=request)

    async with session_for(handler) as session:
        result = await session.call_tool("overview", {})
    assert result.isError
    assert "Could not reach" in text_of(result)
    assert TOKEN not in text_of(result)


async def test_invalid_input_is_an_error_result_and_sends_nothing(session_for):
    handler, seen = fake_api()
    async with session_for(handler) as session:
        result = await session.call_tool(
            "grant_minutes", {"child_id": "ana", "limit_id": 3, "minutes": 0}
        )
    assert result.isError
    assert "minutes" in text_of(result)
    assert seen == []


@pytest.mark.parametrize("minutes", [True, "20", 20.0])
async def test_minutes_must_be_a_real_whole_number(session_for, minutes):
    handler, seen = fake_api()
    async with session_for(handler) as session:
        result = await session.call_tool(
            "grant_minutes", {"child_id": "ana", "limit_id": 3, "minutes": minutes}
        )
    assert result.isError
    assert seen == []


@pytest.mark.parametrize(
    "name, args",
    [
        ("grant_minutes", {"child_id": "ana", "limit_id": True, "minutes": 5}),
        ("block_now", {"child_id": "ana", "limit_id": "3"}),
        ("allow_today", {"child_id": "ana", "limit_id": 3.0}),
        ("undo_todays_changes", {"child_id": "ana", "limit_id": True}),
        ("answer_time_request", {"alert_id": True, "approve": False}),
        ("answer_time_request", {"alert_id": 1, "approve": 1}),
        ("answer_time_request", {"alert_id": 1, "approve": True, "minutes": "5"}),
        ("child", {"child_id": "ana", "history_page": True}),
        ("add_access_entry", {"kind": "site", "mode": "except", "pattern": "x", "minutes": 5.0}),
    ],
)
async def test_other_numbers_and_flags_are_strict(session_for, name, args):
    handler, seen = fake_api()
    async with session_for(handler) as session:
        result = await session.call_tool(name, args)
    assert result.isError
    assert seen == []


async def test_a_plain_whole_number_still_works(session_for):
    handler, seen = fake_api()
    async with session_for(handler) as session:
        result = await session.call_tool(
            "grant_minutes", {"child_id": "ana", "limit_id": 3, "minutes": 20}
        )
    assert not result.isError and len(seen) == 1


async def test_block_now_says_what_forever_does(session_for):
    text = (await descriptions(session_for))["block_now"]
    assert "'now' and 'today' do the same" in text
    assert "also zeroes today" in text and "manage" in text
    assert "for good" in text
    assert "not documented to undo" not in text
    assert "allow_today removes only today's zero" in text


async def test_grant_minutes_says_its_preconditions(session_for):
    text = (await descriptions(session_for))["grant_minutes"]
    assert "daily minutes" in text
    assert "unlocks the limit" in text
    assert "spent" in text


async def test_settings_and_remove_access_entry_point_to_each_other(session_for):
    found = await descriptions(session_for)
    assert "rule keys" in found["settings"] and "everyone" in found["settings"]
    assert "settings tool" in found["remove_access_entry"]
    assert "child tool" in found["remove_access_entry"]


async def test_tool_annotations(session_for):
    handler, _ = fake_api()
    async with session_for(handler) as session:
        found = {t.name: t.annotations for t in (await session.list_tools()).tools}
    for name in READ_TOOLS:
        assert found[name].readOnlyHint is True, name
    for name in TOOLS - READ_TOOLS:
        assert found[name].readOnlyHint is False, name
    for name in ("grant_minutes", "answer_time_request", "run_action", "add_access_entry"):
        assert found[name].idempotentHint is False, name
    for name in ("block_now", "allow_today", "undo_todays_changes", "remove_access_entry"):
        assert found[name].idempotentHint is True, name
    assert all(found[n].openWorldHint is False for n in TOOLS)
