import json

import httpx
import pytest

from tests.conftest import TOKEN
from wyt_mcp.client import ApiError, ParentApiClient
from wyt_mcp.config import Config


def json_response(status, body):
    return httpx.Response(status, json=body)


async def test_get_sends_bearer_and_returns_json(make_client):
    seen = {}

    def handler(request):
        seen["auth"] = request.headers["authorization"]
        seen["accept"] = request.headers["accept"]
        seen["url"] = str(request.url)
        seen["method"] = request.method
        return json_response(200, [{"id": "ana"}])

    client = make_client(handler)
    assert await client.get("/children", {"history": 2}) == [{"id": "ana"}]
    assert seen["auth"] == f"Bearer {TOKEN}"
    assert seen["accept"] == "application/json"
    assert seen["method"] == "GET"
    assert seen["url"] == "https://wyt.example.lan/api/parent/v1/children?history=2"


async def test_get_without_params_has_no_query(make_client):
    urls = []

    def handler(request):
        urls.append(str(request.url))
        return json_response(200, {})

    await make_client(handler).get("/overview")
    assert urls == ["https://wyt.example.lan/api/parent/v1/overview"]


@pytest.mark.parametrize(
    "status,code",
    [(400, "invalid_request"), (401, "unauthorized"), (403, "forbidden"), (404, "not_found")],
)
async def test_api_errors_carry_code_and_message(make_client, status, code):
    client = make_client(
        lambda r: json_response(status, {"error": {"code": code, "message": "Nope for now."}})
    )
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert info.value.status == status
    assert info.value.code == code
    assert info.value.message == "Nope for now."
    assert str(info.value) == "Nope for now."


async def test_plain_text_500_is_generic(make_client):
    body = "Traceback: PDOException at /var/www/secret.php line 12"
    client = make_client(
        lambda r: httpx.Response(500, text=body, headers={"content-type": "text/plain"})
    )
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert info.value.status == 500
    assert info.value.code is None
    assert "PDOException" not in info.value.message
    assert "secret.php" not in info.value.message
    assert "500" in info.value.message


async def test_json_error_with_unexpected_shape_is_generic(make_client):
    client = make_client(lambda r: json_response(502, {"oops": True}))
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert (info.value.status, info.value.code) == (502, None)


async def test_success_with_non_json_body_is_an_error(make_client):
    client = make_client(lambda r: httpx.Response(200, text="<html>proxy login</html>"))
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert info.value.status == 200
    assert info.value.code is None
    assert "proxy login" not in info.value.message


@pytest.mark.parametrize(
    "error",
    [httpx.ConnectError("refused"), httpx.ReadTimeout("slow"), httpx.ConnectTimeout("slow")],
)
async def test_connection_problems_become_status_zero(make_client, error):
    def handler(request):
        raise error

    with pytest.raises(ApiError) as info:
        await make_client(handler).get("/overview")
    assert info.value.status == 0
    assert info.value.code is None
    assert "wyt.example.lan" in info.value.message


async def test_connection_error_text_is_not_echoed(make_client):
    def handler(request):
        raise httpx.ConnectError(f"boom {TOKEN}")

    with pytest.raises(ApiError) as info:
        await make_client(handler).get("/overview")
    assert TOKEN not in info.value.message


@pytest.mark.parametrize("status", [400, 401, 403, 404, 500])
async def test_token_never_in_raised_message(make_client, status):
    echoed = {"error": {"code": "invalid_request", "message": f"bad {TOKEN} here"}}
    client = make_client(lambda r: json_response(status, echoed))
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert TOKEN not in info.value.message
    assert TOKEN not in str(info.value)
    assert TOKEN not in repr(info.value)


async def test_post_action_sends_json_body_and_exact_path(make_client):
    seen = {}

    def handler(request):
        seen["method"] = request.method
        seen["url"] = str(request.url)
        seen["content_type"] = request.headers["content-type"]
        seen["body"] = json.loads(request.content)
        seen["auth"] = request.headers["authorization"]
        return json_response(200, {"ok": True})

    client = make_client(handler)
    result = await client.post_action("grantMinutes", {"userId": "ana", "minutes": 30})
    assert result == {"ok": True}
    assert seen["method"] == "POST"
    assert seen["url"] == "https://wyt.example.lan/api/parent/v1/actions/grantMinutes"
    assert seen["content_type"].startswith("application/json")
    assert seen["body"] == {"userId": "ana", "minutes": 30}
    assert seen["auth"] == f"Bearer {TOKEN}"


async def test_post_action_name_is_url_encoded(make_client):
    paths = []

    def handler(request):
        paths.append(request.url.raw_path.decode())
        return json_response(200, {})

    await make_client(handler).post_action("a/b c", {})
    assert paths == ["/api/parent/v1/actions/a%2Fb%20c"]


@pytest.mark.parametrize("failure", ["status", "connect", "timeout"])
async def test_post_is_attempted_exactly_once(make_client, failure):
    calls = []

    def handler(request):
        calls.append(request)
        if failure == "connect":
            raise httpx.ConnectError("refused")
        if failure == "timeout":
            raise httpx.ReadTimeout("slow")
        return httpx.Response(500, text="boom")

    with pytest.raises(ApiError):
        await make_client(handler).post_action("grantMinutes", {"minutes": 5})
    assert len(calls) == 1


async def test_get_is_attempted_exactly_once(make_client):
    calls = []

    def handler(request):
        calls.append(request)
        return httpx.Response(500, text="boom")

    with pytest.raises(ApiError):
        await make_client(handler).get("/overview")
    assert len(calls) == 1


async def test_two_posts_send_two_requests(make_client):
    calls = []

    def handler(request):
        calls.append(request)
        return json_response(200, {"ok": True})

    client = make_client(handler)
    await client.post_action("grantMinutes", {"minutes": 5})
    await client.post_action("grantMinutes", {"minutes": 5})
    assert len(calls) == 2


async def test_timeout_is_15_seconds(make_client):
    client = make_client(lambda r: json_response(200, {}))
    assert client._http.timeout == httpx.Timeout(15.0)
    await client.aclose()


def test_ca_file_is_loaded_for_verification(tmp_path):
    cfg = Config(url="https://wyt.example.lan", token=TOKEN, ca_file=str(tmp_path / "missing.pem"))
    with pytest.raises(FileNotFoundError):
        ParentApiClient(cfg)
