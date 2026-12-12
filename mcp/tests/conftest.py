import httpx
import pytest

from wyt_mcp.config import Config

TOKEN = "wyt_pat_SECRETSECRETSECRET"


@pytest.fixture
def config():
    return Config(url="https://wyt.example.lan", token=TOKEN, ca_file=None)


@pytest.fixture
def make_client(config):
    """make_client(handler) -> a ParentApiClient talking to a fake API."""
    from wyt_mcp.client import ParentApiClient

    def build(handler):
        return ParentApiClient(config, transport=httpx.MockTransport(handler))

    return build
