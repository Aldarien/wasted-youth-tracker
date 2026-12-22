import logging

import pytest

from conftest import TOKEN
from wyt_mcp.__main__ import main


def test_a_bad_config_exits_2_with_the_message_on_stderr(monkeypatch, capsys):
    monkeypatch.delenv("WYT_URL", raising=False)
    monkeypatch.setenv("WYT_TOKEN", TOKEN)
    with pytest.raises(SystemExit) as exit_info:
        main()
    out, err = capsys.readouterr()
    assert exit_info.value.code == 2
    assert out == ""
    assert "WYT_URL" in err
    assert TOKEN not in err


def test_http_client_logs_are_kept_at_warning(monkeypatch):
    monkeypatch.delenv("WYT_URL", raising=False)
    with pytest.raises(SystemExit):
        main()
    for name in ("httpx", "httpcore"):
        assert logging.getLogger(name).level == logging.WARNING
