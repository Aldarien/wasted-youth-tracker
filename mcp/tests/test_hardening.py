import httpx
import pytest

from tests.conftest import TOKEN
from wyt_mcp.client import ApiError, ParentApiClient
from wyt_mcp.config import Config, ConfigError

ENV = {"WYT_URL": "https://wyt.example.lan", "WYT_TOKEN": "wyt_pat_abc"}


def env(**changes):
    return {**ENV, **changes}


# --- config ---------------------------------------------------------------


def test_invalid_pem_in_ca_file_is_a_config_error(tmp_path):
    pem = tmp_path / "ca.pem"
    pem.write_text("this is not a certificate")
    with pytest.raises(ConfigError, match="WYT_CA_FILE"):
        Config.from_env(env(WYT_CA_FILE=str(pem)))


@pytest.mark.parametrize("url", ["HTTPS://wyt.example.lan", "HTTP://LOCALHOST:8080"])
def test_uppercase_scheme_and_host_are_accepted(url):
    config = Config.from_env(env(WYT_URL=url))
    assert config.url.startswith(("https://", "http://"))


def test_uppercase_http_to_remote_host_is_rejected():
    with pytest.raises(ConfigError):
        Config.from_env(env(WYT_URL="HTTP://wyt.example.lan"))


def test_userinfo_on_a_local_http_host_is_rejected():
    with pytest.raises(ConfigError):
        Config.from_env(env(WYT_URL="http://user@localhost"))


def test_ipv6_over_https_is_accepted():
    config = Config.from_env(env(WYT_URL="https://[2001:db8::1]:8443"))
    assert config.api_base == "https://[2001:db8::1]:8443/api/parent/v1"


@pytest.mark.parametrize(
    "url", ["https://wyt .lan", "https://wy$t.lan", "https://-wyt.lan", "https://wyt..lan"]
)
def test_host_with_invalid_characters_is_rejected(url):
    with pytest.raises(ConfigError):
        Config.from_env(env(WYT_URL=url))


@pytest.mark.parametrize("token", ["wyt_pat_café", "wyt pat", "wyt_pat\nabc", "wyt_pat\x00"])
def test_token_must_be_printable_ascii(token):
    with pytest.raises(ConfigError) as info:
        Config.from_env(env(WYT_TOKEN=token))
    assert "WYT_TOKEN" in str(info.value)
    assert token not in str(info.value)
    assert "wyt_pat" not in str(info.value)


# --- client ---------------------------------------------------------------


def chain(error):
    seen = []
    while error is not None and error not in seen:
        seen.append(error)
        error = error.__cause__ or error.__context__
    return seen


@pytest.mark.parametrize(
    "failure",
    [httpx.ConnectError, httpx.ReadTimeout, httpx.InvalidURL, httpx.UnsupportedProtocol],
)
async def test_no_exception_in_the_chain_exposes_the_token(make_client, failure):
    def handler(request):
        raise failure(f"boom {TOKEN}")

    with pytest.raises(ApiError) as info:
        await make_client(handler).get("/overview")
    assert info.value.status == 0
    for error in chain(info.value):
        assert TOKEN not in repr(error) + str(error) + repr(error.args)
    assert info.value.__cause__ is None
    assert info.value.__context__ is None


async def test_token_in_error_code_is_scrubbed(make_client):
    body = {"error": {"code": f"x{TOKEN}", "message": "m"}}
    client = make_client(lambda r: httpx.Response(400, json=body))
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert TOKEN not in info.value.code


async def test_long_message_is_capped(make_client):
    body = {"error": {"code": "invalid_request", "message": "a" * 5000}}
    client = make_client(lambda r: httpx.Response(400, json=body))
    with pytest.raises(ApiError) as info:
        await client.get("/overview")
    assert len(info.value.message) == 300


async def test_redirect_is_not_followed_and_is_an_error(make_client):
    calls = []

    def handler(request):
        calls.append(request)
        return httpx.Response(302, headers={"location": "https://evil.example/"})

    with pytest.raises(ApiError) as info:
        await make_client(handler).get("/overview")
    assert len(calls) == 1
    assert info.value.status == 302
    assert "evil.example" not in info.value.message


async def test_405_has_its_own_sentence(make_client):
    with pytest.raises(ApiError) as info:
        await make_client(lambda r: httpx.Response(405, text="")).get("/overview")
    assert (info.value.status, info.value.code) == (405, None)
    assert "method" in info.value.message


async def test_unknown_status_gets_a_generic_sentence_with_the_status(make_client):
    with pytest.raises(ApiError) as info:
        await make_client(lambda r: httpx.Response(418, text="teapot")).get("/overview")
    assert info.value.status == 418
    assert "418" in info.value.message
    assert "teapot" not in info.value.message


async def test_null_json_body_is_returned_as_none(make_client):
    client = make_client(lambda r: httpx.Response(200, content=b"null"))
    assert await client.get("/overview") is None
