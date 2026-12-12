import json

import httpx
import pytest

from wyt_mcp import tools
from wyt_mcp.client import ApiError

SERVER_DATE = "2026-12-11"  # deliberately not the test machine's date


def fake_api(post_status=200, post_body=None):
    """(request handler, list of the requests it saw): /overview then actions."""
    seen: list[httpx.Request] = []

    def handler(request: httpx.Request) -> httpx.Response:
        seen.append(request)
        if request.method == "GET":
            return httpx.Response(200, json={"date": SERVER_DATE, "children": []})
        return httpx.Response(post_status, json=post_body or {"status": "done"})

    return handler, seen


def sent(request: httpx.Request):
    return request.method, request.url.path, json.loads(request.content)


def action(name):
    return "POST", f"/api/parent/v1/actions/{name}"


async def test_grant_minutes(make_client):
    handler, seen = fake_api()
    result = await tools.grant_minutes(make_client(handler), "ana", 3, 20)
    assert result == {"status": "done"}
    assert [sent(r) for r in seen] == [
        (*action("grantMinutes"), {"userId": "ana", "limitId": 3, "minutes": 20})
    ]


@pytest.mark.parametrize("minutes", [1, 240])
async def test_grant_minutes_accepts_the_bounds(make_client, minutes):
    handler, seen = fake_api()
    await tools.grant_minutes(make_client(handler), "ana", 3, minutes)
    assert json.loads(seen[0].content)["minutes"] == minutes


@pytest.mark.parametrize("minutes", [0, 241, -5, 1.5, "5", True, None])
async def test_grant_minutes_refuses_bad_minutes_before_any_request(make_client, minutes):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.grant_minutes(make_client(handler), "ana", 3, minutes)
    assert seen == []


@pytest.mark.parametrize("limit_id", [0, -1, 1.0, "3", True, None])
async def test_limit_id_must_be_a_positive_int(make_client, limit_id):
    handler, seen = fake_api()
    client = make_client(handler)
    for call in (
        tools.grant_minutes(client, "ana", limit_id, 5),
        tools.block_now(client, "ana", limit_id),
        tools.allow_today(client, "ana", limit_id),
        tools.undo_todays_changes(client, "ana", limit_id),
    ):
        with pytest.raises(ValueError):
            await call
    assert seen == []


async def test_grant_minutes_twice_sends_two_requests(make_client):
    handler, seen = fake_api()
    client = make_client(handler)
    await tools.grant_minutes(client, "ana", 3, 10)
    await tools.grant_minutes(client, "ana", 3, 10)
    assert len(seen) == 2


@pytest.mark.parametrize("child_id", ["", "  ", ".", ".."])
async def test_action_tools_refuse_a_bad_child_id(make_client, child_id):
    handler, seen = fake_api()
    client = make_client(handler)
    for call in (
        tools.grant_minutes(client, child_id, 3, 5),
        tools.block_now(client, child_id, 3),
        tools.allow_today(client, child_id, 3),
        tools.undo_todays_changes(client, child_id, 3),
        tools.add_access_entry(client, "site", "block", "x.com", child_id=child_id),
        tools.remove_access_entry(client, "key", child_id=child_id),
    ):
        with pytest.raises(ValueError):
            await call
    assert seen == []


@pytest.mark.parametrize("duration", ["now", "today", "forever"])
async def test_block_now(make_client, duration):
    handler, seen = fake_api()
    await tools.block_now(make_client(handler), "ana", 3, duration)
    assert [sent(r) for r in seen] == [
        (*action("quickBlock"), {"userId": "ana", "limitId": 3, "duration": duration})
    ]


async def test_block_now_defaults_to_now(make_client):
    handler, seen = fake_api()
    await tools.block_now(make_client(handler), "ana", 3)
    assert json.loads(seen[0].content)["duration"] == "now"


@pytest.mark.parametrize("duration", ["later", "", "NOW", None, 1])
async def test_block_now_refuses_a_bad_duration(make_client, duration):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.block_now(make_client(handler), "ana", 3, duration)
    assert seen == []


@pytest.mark.parametrize(
    "func, name",
    [(tools.allow_today, "unlockOverride"), (tools.undo_todays_changes, "clearOverrides")],
)
async def test_dated_actions_use_the_servers_date(make_client, func, name):
    handler, seen = fake_api()
    result = await func(make_client(handler), "ana", 3)
    assert result == {"status": "done"}
    assert [(r.method, r.url.path) for r in seen] == [
        ("GET", "/api/parent/v1/overview"),
        action(name),
    ]
    assert json.loads(seen[1].content) == {
        "userId": "ana",
        "overrideDate": SERVER_DATE,
        "limitId": 3,
    }


async def test_dated_action_stops_when_overview_fails(make_client):
    seen = []

    def handler(request):
        seen.append(request)
        return httpx.Response(401, json={"error": {"code": "unauthorized", "message": "No."}})

    with pytest.raises(ApiError):
        await tools.allow_today(make_client(handler), "ana", 3)
    assert [r.method for r in seen] == ["GET"]


@pytest.mark.parametrize("body", [{}, {"date": None}, {"date": 5}, [], None])
async def test_dated_action_refuses_an_overview_without_a_date(make_client, body):
    seen = []

    def handler(request):
        seen.append(request)
        return httpx.Response(200, json=body)

    with pytest.raises(ApiError):
        await tools.allow_today(make_client(handler), "ana", 3)
    assert [r.method for r in seen] == ["GET"]


async def test_approve_time_request(make_client):
    handler, seen = fake_api()
    await tools.answer_time_request(make_client(handler), 7, True, 15)
    assert [sent(r) for r in seen] == [
        (*action("approveTimeRequest"), {"alertId": 7, "minutes": 15})
    ]


async def test_deny_time_request(make_client):
    handler, seen = fake_api()
    await tools.answer_time_request(make_client(handler), 7, False)
    assert [sent(r) for r in seen] == [(*action("acknowledgeAlert"), {"alertId": 7})]


@pytest.mark.parametrize(
    "alert_id, approve, minutes",
    [
        (7, True, None),
        (7, True, 0),
        (7, True, 241),
        (7, True, 1.5),
        (7, True, True),
        (7, False, 5),
        (7, "yes", 5),
        (7, 1, 5),
        (0, False, None),
        ("7", False, None),
        (True, False, None),
    ],
)
async def test_answer_time_request_refuses_bad_input(make_client, alert_id, approve, minutes):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.answer_time_request(make_client(handler), alert_id, approve, minutes)
    assert seen == []


async def test_add_access_entry_for_a_child(make_client):
    handler, seen = fake_api()
    await tools.add_access_entry(
        make_client(handler), "site", "block", "games.example", child_id="ana"
    )
    assert [sent(r) for r in seen] == [
        (
            *action("addAccessRule"),
            {
                "accessScope": "ana",
                "ruleKind": "site",
                "ruleMode": "block",
                "rulePattern": "games.example",
            },
        )
    ]


async def test_add_access_entry_for_everyone_with_minutes(make_client):
    handler, seen = fake_api()
    await tools.add_access_entry(make_client(handler), "app", "except", "game.exe", minutes=30)
    assert json.loads(seen[0].content) == {
        "accessScope": "",
        "ruleKind": "app",
        "ruleMode": "except",
        "rulePattern": "game.exe",
        "ruleMinutes": 30,
    }


@pytest.mark.parametrize("minutes", [1, 1440])
async def test_add_access_entry_minutes_bounds(make_client, minutes):
    handler, seen = fake_api()
    await tools.add_access_entry(make_client(handler), "site", "except", "x.com", minutes=minutes)
    assert json.loads(seen[0].content)["ruleMinutes"] == minutes


@pytest.mark.parametrize(
    "kind, mode, minutes",
    [
        ("site", "except", None),
        ("site", "except", 0),
        ("site", "except", 1441),
        ("site", "except", 1.5),
        ("site", "block", 5),
        ("site", "allow", 5),
        ("url", "block", None),
        ("site", "deny", None),
        ("Site", "block", None),
    ],
)
async def test_add_access_entry_refuses_bad_input(make_client, kind, mode, minutes):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.add_access_entry(make_client(handler), kind, mode, "x.com", minutes=minutes)
    assert seen == []


async def test_remove_access_entry(make_client):
    handler, seen = fake_api()
    await tools.remove_access_entry(make_client(handler), "site|block|x.com", child_id="ana")
    await tools.remove_access_entry(make_client(handler), "site|block|x.com")
    assert [sent(r) for r in seen] == [
        (*action("removeAccessRule"), {"accessScope": "ana", "ruleKey": "site|block|x.com"}),
        (*action("removeAccessRule"), {"accessScope": "", "ruleKey": "site|block|x.com"}),
    ]


async def test_run_action_sends_fields_as_given(make_client):
    handler, seen = fake_api()
    fields = {"userId": "ana", "limitId": 3, "extra": [1, "x"]}
    result = await tools.run_action(make_client(handler), "removeLimit", fields)
    assert result == {"status": "done"}
    assert [sent(r) for r in seen] == [(*action("removeLimit"), fields)]


async def test_run_action_allows_no_fields(make_client):
    handler, seen = fake_api()
    await tools.run_action(make_client(handler), "acknowledgeAllAlerts", {})
    assert json.loads(seen[0].content) == {}


@pytest.mark.parametrize("name", ["../x", "a/b", "", "grant1", "grant minutes", "x?y", None, 5])
async def test_run_action_refuses_a_bad_name(make_client, name):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.run_action(make_client(handler), name, {})
    assert seen == []


@pytest.mark.parametrize("fields", [None, [], "x", 5])
async def test_run_action_refuses_non_dict_fields(make_client, fields):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.run_action(make_client(handler), "grantMinutes", fields)
    assert seen == []


async def test_a_403_surfaces_as_api_error(make_client):
    handler, _ = fake_api(403, {"error": {"code": "forbidden", "message": "Level too low."}})
    with pytest.raises(ApiError) as caught:
        await tools.block_now(make_client(handler), "ana", 3, "forever")
    assert (caught.value.status, caught.value.code) == (403, "forbidden")


@pytest.mark.parametrize(
    "fields",
    [{"userId": object()}, {"userId": {1, 2}}, {1: "ana"}, {"a": float("nan")}],
)
async def test_run_action_refuses_fields_json_cannot_carry(make_client, fields):
    handler, seen = fake_api()
    with pytest.raises(ValueError):
        await tools.run_action(make_client(handler), "grantMinutes", fields)
    assert seen == []


async def test_missing_server_date_is_reported_without_a_fake_status(make_client):
    def handler(request):
        return httpx.Response(200, json={"children": []})

    with pytest.raises(ApiError) as caught:
        await tools.allow_today(make_client(handler), "ana", 1)
    assert caught.value.message == "The server's overview did not include a date."
    assert caught.value.status == 0
