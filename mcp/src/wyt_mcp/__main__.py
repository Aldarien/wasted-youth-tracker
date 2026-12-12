"""Entry point: reads the environment and serves MCP over stdio."""

from __future__ import annotations

import logging
import os
import sys

from .client import ParentApiClient
from .config import Config, ConfigError
from .server import build_server


def main() -> None:
    # Their INFO lines carry every request URL (child ids, action names).
    for name in ("httpx", "httpcore"):
        logging.getLogger(name).setLevel(logging.WARNING)
    try:
        config = Config.from_env(os.environ)
    except ConfigError as error:
        print(f"wyt-mcp: {error}", file=sys.stderr)
        raise SystemExit(2) from None
    build_server(ParentApiClient(config)).run(transport="stdio")


if __name__ == "__main__":
    main()
