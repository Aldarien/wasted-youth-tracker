"""Configuration from environment variables."""

from __future__ import annotations

import ipaddress
import re
import ssl
from collections.abc import Mapping
from dataclasses import dataclass
from urllib.parse import urlsplit

LOCAL_HOSTS = {"localhost", "127.0.0.1", "::1"}
API_PATH = "/api/parent/v1"
_HOSTNAME = re.compile(r"^[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?(\.[A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?)*$")


class ConfigError(Exception):
    """The environment cannot be used; the message says what to fix."""


@dataclass(frozen=True, repr=False)
class Config:
    url: str
    token: str
    ca_file: str | None = None

    @property
    def api_base(self) -> str:
        return self.url + API_PATH

    def __repr__(self) -> str:
        return f"Config(url={self.url!r}, token='***', ca_file={self.ca_file!r})"

    __str__ = __repr__

    @classmethod
    def from_env(cls, env: Mapping[str, str]) -> Config:
        url = _required(env, "WYT_URL")
        token = _required(env, "WYT_TOKEN")
        if not (token.isascii() and token.isprintable()) or " " in token:
            raise ConfigError("WYT_TOKEN must be printable ASCII without spaces.")
        ca_file = (env.get("WYT_CA_FILE") or "").strip() or None
        if ca_file is not None:
            try:
                ssl.create_default_context(cafile=ca_file)
            except ssl.SSLError:
                raise ConfigError(f"WYT_CA_FILE is not a valid PEM certificate: {ca_file}") from None
            except OSError:  # after SSLError, its subclass
                raise ConfigError(f"WYT_CA_FILE is not a readable file: {ca_file}") from None
        return cls(url=_check_url(url), token=token, ca_file=ca_file)


def _required(env: Mapping[str, str], name: str) -> str:
    value = (env.get(name) or "").strip()
    if not value:
        raise ConfigError(f"{name} is not set.")
    return value


def _check_url(url: str) -> str:
    try:
        parts = urlsplit(url)
        host = parts.hostname
        parts.port  # raises ValueError for a bad port
    except ValueError:
        raise ConfigError("WYT_URL is not a valid address.") from None
    if parts.scheme not in ("http", "https") or not host:
        raise ConfigError("WYT_URL must be an address such as https://wyt.example.lan.")
    if not _valid_host(host):
        raise ConfigError("WYT_URL has a host name that cannot be used.")
    if parts.scheme == "http" and host not in LOCAL_HOSTS:
        raise ConfigError(
            "WYT_URL must use https://. Plain http:// is accepted only for "
            "localhost, 127.0.0.1 or ::1."
        )
    if parts.username is not None or parts.password is not None:
        raise ConfigError("WYT_URL must not contain a user name or password.")
    if parts.path not in ("", "/") or parts.query or parts.fragment:
        raise ConfigError(
            "WYT_URL must be the base address only, without a path, query or "
            "fragment; the client adds /api/parent/v1."
        )
    return f"{parts.scheme}://{parts.netloc}"


def _valid_host(host: str) -> bool:
    try:
        ipaddress.ip_address(host)
        return True
    except ValueError:
        return bool(_HOSTNAME.match(host))
