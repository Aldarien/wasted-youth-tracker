import httpx
import pytest

from wyt_mcp.config import Config

TOKEN = "wyt_pat_SECRETSECRETSECRET"

# A throwaway self-signed certificate, only to prove a CA file loads.
VALID_PEM = """-----BEGIN CERTIFICATE-----
MIIBezCCASGgAwIBAgIUYrsBt3sVELwWe1x5Z7d6H0IzHoQwCgYIKoZIzj0EAwIw
EjEQMA4GA1UEAwwHdGVzdC1jYTAgFw0yNjEyMTIxNTQxMjZaGA8yMTI2MTExODE1
NDEyNlowEjEQMA4GA1UEAwwHdGVzdC1jYTBZMBMGByqGSM49AgEGCCqGSM49AwEH
A0IABL7Mi765H+fvuZ7bpCNkbd3GkTSHl0jb4rkuGEqZ0ssk2kC42huPbox+6RJ5
RxyiclcEwvhUFrmOk+nlgKVU0vKjUzBRMB0GA1UdDgQWBBSl4Q8PJsW6zzEuw+Cj
9WnDc0GSlTAfBgNVHSMEGDAWgBSl4Q8PJsW6zzEuw+Cj9WnDc0GSlTAPBgNVHRMB
Af8EBTADAQH/MAoGCCqGSM49BAMCA0gAMEUCIQCYTWRlCP88Hq7xuHXz0n4gaSZ6
ArWBkz3EktkXK83cBQIgLulm6QJxIqUdfGfmM7zw5dwzkLrQKu1c1Aho7LHgPGw=
-----END CERTIFICATE-----
"""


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
