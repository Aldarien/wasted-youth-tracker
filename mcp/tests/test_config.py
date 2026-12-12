import pytest

from tests.conftest import VALID_PEM
from wyt_mcp.config import Config, ConfigError

ENV = {"WYT_URL": "https://wyt.example.lan", "WYT_TOKEN": "wyt_pat_abc"}


def env(**changes):
    merged = {**ENV, **changes}
    return {k: v for k, v in merged.items() if v is not None}


def test_valid_https():
    config = Config.from_env(ENV)
    assert config.url == "https://wyt.example.lan"
    assert config.token == "wyt_pat_abc"
    assert config.ca_file is None
    assert config.api_base == "https://wyt.example.lan/api/parent/v1"


def test_trailing_slash_is_stripped():
    config = Config.from_env(env(WYT_URL="https://wyt.example.lan/"))
    assert config.url == "https://wyt.example.lan"
    assert config.api_base == "https://wyt.example.lan/api/parent/v1"


def test_port_is_kept():
    config = Config.from_env(env(WYT_URL="https://wyt.example.lan:8443"))
    assert config.api_base == "https://wyt.example.lan:8443/api/parent/v1"


def test_http_to_remote_host_is_rejected():
    with pytest.raises(ConfigError, match="https"):
        Config.from_env(env(WYT_URL="http://wyt.example.lan"))


@pytest.mark.parametrize(
    "url", ["http://localhost:8080", "http://127.0.0.1", "http://[::1]:8080"]
)
def test_http_to_local_host_is_accepted(url):
    assert Config.from_env(env(WYT_URL=url)).url == url


def test_http_to_lookalike_host_is_rejected():
    with pytest.raises(ConfigError):
        Config.from_env(env(WYT_URL="http://localhost.evil.example"))


@pytest.mark.parametrize(
    "url", ["ftp://wyt.example.lan", "wyt.example.lan", "//wyt.example.lan"]
)
def test_other_schemes_are_rejected(url):
    with pytest.raises(ConfigError):
        Config.from_env(env(WYT_URL=url))


@pytest.mark.parametrize(
    "url",
    [
        "https://wyt.example.lan/wyt",
        "https://wyt.example.lan/api/parent/v1",
        "https://wyt.example.lan?x=1",
        "https://wyt.example.lan/#top",
    ],
)
def test_url_with_a_path_is_rejected(url):
    with pytest.raises(ConfigError, match="path"):
        Config.from_env(env(WYT_URL=url))


def test_url_with_credentials_is_rejected():
    with pytest.raises(ConfigError):
        Config.from_env(env(WYT_URL="https://user:pw@wyt.example.lan"))


@pytest.mark.parametrize("name", ["WYT_URL", "WYT_TOKEN"])
@pytest.mark.parametrize("value", [None, "", "   "])
def test_missing_variable(name, value):
    with pytest.raises(ConfigError, match=name):
        Config.from_env(env(**{name: value}))


def test_unreadable_ca_file(tmp_path):
    missing = tmp_path / "nope.pem"
    with pytest.raises(ConfigError, match="WYT_CA_FILE"):
        Config.from_env(env(WYT_CA_FILE=str(missing)))


def test_readable_ca_file(tmp_path):
    pem = tmp_path / "ca.pem"
    pem.write_text(VALID_PEM)
    assert Config.from_env(env(WYT_CA_FILE=str(pem))).ca_file == str(pem)


def test_token_is_not_in_repr_or_str():
    config = Config.from_env(ENV)
    assert "wyt_pat_abc" not in repr(config)
    assert "wyt_pat_abc" not in str(config)


def test_config_error_does_not_contain_token():
    with pytest.raises(ConfigError) as info:
        Config.from_env(env(WYT_URL="http://wyt.example.lan"))
    assert "wyt_pat_abc" not in str(info.value)


def test_garbage_ca_file_is_reported_as_invalid_pem(tmp_path):
    bad = tmp_path / "bad.pem"
    bad.write_text("this is not a certificate")
    with pytest.raises(ConfigError, match="not a valid PEM certificate"):
        Config.from_env(env(WYT_CA_FILE=str(bad)))
