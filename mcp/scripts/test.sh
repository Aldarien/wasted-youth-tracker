#!/usr/bin/env bash
# Runs the MCP tests inside Docker. The whole repo is mounted read-only so
# tests can read docs/api; the project is installed from a copy, so nothing
# is written into the working tree. Extra arguments go to pytest.
set -euo pipefail
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
if command -v cygpath >/dev/null 2>&1; then repo="$(cygpath -m "$repo")"; fi
MSYS_NO_PATHCONV=1 docker run --rm \
  -v "$repo:/repo:ro" -w /repo/mcp \
  -e PYTHONDONTWRITEBYTECODE=1 -e PIP_DISABLE_PIP_VERSION_CHECK=1 \
  python:3.12-slim sh -c '
    cp -r /repo/mcp /tmp/mcp-build &&
    pip install -q --root-user-action=ignore "/tmp/mcp-build[test]" &&
    exec python -m pytest -p no:cacheprovider "$@"' sh "$@"
