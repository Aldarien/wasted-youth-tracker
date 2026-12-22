"""Async HTTP client of the parent API. Maps every failure to ApiError."""

from __future__ import annotations

import ssl
from typing import Any
from urllib.parse import quote, urlsplit

import httpx

from .config import Config

TIMEOUT_SECONDS = 15.0
MAX_MESSAGE = 300

_GENERIC = {
    400: "The server refused the request as invalid.",
    401: "The server did not accept the token (missing, unknown, expired or revoked).",
    403: "The token's level does not allow this.",
    404: "The server has no such address, child, action or limit.",
    405: "The server does not accept this method here.",
}


class ApiError(Exception):
    """A failed call: status 0 for connection problems, else the HTTP status."""

    def __init__(self, status: int, code: str | None, message: str) -> None:
        super().__init__(message)
        self.status = status
        self.code = code
        self.message = message


class ParentApiClient:
    def __init__(
        self, config: Config, transport: httpx.AsyncBaseTransport | None = None
    ) -> None:
        self._base = config.api_base
        self._token = config.token
        self._host = urlsplit(config.url).netloc
        verify: ssl.SSLContext | bool = True
        if config.ca_file:
            verify = ssl.create_default_context(cafile=config.ca_file)
        self._http = httpx.AsyncClient(
            headers={
                "Authorization": f"Bearer {config.token}",
                "Accept": "application/json",
            },
            timeout=TIMEOUT_SECONDS,
            verify=verify,
            transport=transport,
        )

    async def get(self, path: str, params: dict | None = None) -> Any:
        return await self._send("GET", self._base + path, params=params)

    async def post_action(self, name: str, fields: dict) -> dict:
        url = f"{self._base}/actions/{quote(name, safe='')}"
        return await self._send("POST", url, json=fields)

    async def aclose(self) -> None:
        await self._http.aclose()

    async def _send(self, method: str, url: str, **kwargs: Any) -> Any:
        # One attempt only: a POST must never be repeated.
        failure: ApiError | None = None
        try:
            response = await self._http.request(method, url, **kwargs)
        except httpx.TimeoutException:
            failure = ApiError(0, None, f"The server at {self._host} did not answer in time.")
        except (httpx.HTTPError, httpx.InvalidURL):
            failure = ApiError(
                0,
                None,
                f"Could not reach the server at {self._host} "
                "(check the address, network and certificate).",
            )
        if failure is not None:
            # Raised outside the except block so the httpx error (whose
            # request holds the Authorization header) is not kept as context.
            raise failure
        try:
            body = response.json()
        except ValueError:
            body = None
        if response.status_code >= 400:
            raise self._error(response.status_code, body)
        if body is None and response.content.strip() != b"null":
            raise ApiError(
                response.status_code, None, "The server answered with something that is not JSON."
            )
        return body

    def _error(self, status: int, body: Any) -> ApiError:
        error = body.get("error") if isinstance(body, dict) else None
        if isinstance(error, dict) and isinstance(error.get("message"), str):
            code = error.get("code")
            code = self._scrub(code) if isinstance(code, str) else None
            return ApiError(status, code, self._scrub(error["message"])[:MAX_MESSAGE])
        return ApiError(status, None, _GENERIC.get(status, f"The server failed with status {status}."))

    def _scrub(self, text: str) -> str:
        return text.replace(self._token, "[token]")
