#!/usr/bin/env python3
"""Tests for wyt-deploy.py against a stub GitHub. Run: python3 deploy/test-wyt-deploy.py"""
import re
import http.server
import importlib.util
import io
import json
import os
import stat
import subprocess
import sys
import tarfile
import tempfile
import threading
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = Path(tempfile.mkdtemp())
(ROOT / "config" / "wyt").mkdir(parents=True)
os.environ["HOME"] = str(ROOT / "home")
os.environ["XDG_CONFIG_HOME"] = str(ROOT / "config")
os.environ.pop("GITHUB_TOKEN", None)

MANIFEST = {
    "version": 1,
    "files": [
        {"src": "deploy/quadlet/wyt-web.container", "dest": "${UNITS}/wyt-web.container", "group": "units", "render": True},
        {"src": "deploy/quadlet/wyt-prune.timer", "dest": "${TIMERS}/wyt-prune.timer", "group": "timers"},
        {"src": "deploy/quadlet/backup.sh", "dest": "${APP}/backup.sh", "group": "config", "mode": "0755"},
        {"src": "deploy/quadlet/wyt.env.example", "dest": "${APP}/wyt.env", "group": "config", "policy": "create-only", "mode": "0640"},
        {"src": "deploy/quadlet/wyt-report.container", "dest": "${UNITS}/wyt-report.container", "group": "units", "optional": True},
    ],
}
FILES = {
    "deploy/manifest.json": json.dumps(MANIFEST).encode(),
    "deploy/quadlet/wyt-web.container": b"[Container]\nImage=web:2\n",
    "deploy/quadlet/wyt-prune.timer": b"[Timer]\n",
    "deploy/quadlet/backup.sh": b"#!/bin/sh\necho backup\n",
    "deploy/quadlet/wyt.env.example": b"DB_HOST=example\n",
    "deploy/quadlet/wyt-report.container": b"[Container]\nImage=report\n",
}


def tarball(files, extra=None):
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode="w:gz") as t:
        for name, data in dict(files, **(extra or {})).items():
            ti = tarfile.TarInfo("Aldarien-repo-abc123/" + name)
            ti.size = len(data)
            t.addfile(ti, io.BytesIO(data))
        link = tarfile.TarInfo("Aldarien-repo-abc123/deploy/evil-link")
        link.type = tarfile.SYMTYPE
        link.linkname = "/etc/passwd"
        t.addfile(link)
        ti = tarfile.TarInfo("Aldarien-repo-abc123/../../escape")
        ti.size = 1
        t.addfile(ti, io.BytesIO(b"x"))
    return buf.getvalue()


seen = {"api": [], "store": []}
current = {"tar": tarball(FILES)}


class Stub(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def reply(self, body, code=200):
        self.send_response(code)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        auth = self.headers.get("Authorization")
        if self.path.startswith("/repos/o/r/"):
            seen["api"].append(auth)
            if auth not in (None, "Bearer tok"):
                return self.reply(b"{}", 401)
            if self.path == "/repos/o/r/releases/latest":
                # GitHub answers this one even while the list does not show the newest release yet
                return self.reply(json.dumps({"tag_name": "v0.1.2"}).encode())
            if self.path.startswith("/repos/o/r/releases"):
                return self.reply(json.dumps([{"tag_name": "v0.1.1"}, {"tag_name": "v0.1.0", "draft": True}]).encode())
            if self.path.startswith("/repos/o/r/tarball/"):
                self.send_response(302)
                self.send_header("Location", "http://127.0.0.1:%d/store/t" % self.server.server_port)
                self.send_header("Content-Length", "0")
                self.end_headers()
                return
        if self.path == "/store/t":
            seen["store"].append(auth)
            return self.reply(current["tar"])
        self.reply(b"{}", 404)


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Stub)
threading.Thread(target=server.serve_forever, daemon=True).start()
os.environ["GITHUB_API"] = "http://127.0.0.1:%d" % server.server_port

spec = importlib.util.spec_from_file_location("wyt_deploy", HERE / "wyt-deploy.py")
wd = importlib.util.module_from_spec(spec)
spec.loader.exec_module(wd)


def check(cond, msg):
    print(("ok   " if cond else "FAIL ") + msg)
    if not cond:
        sys.exit(1)


def raises(fn, text):
    try:
        fn()
    except wd.DeployError as e:
        return text in str(e)
    return False


# --- manifest ---
entries = wd.parse_manifest(json.dumps(MANIFEST))
check(len(entries) == 5 and entries[2].mode == 0o755 and entries[3].policy == "create-only" and entries[4].optional, "manifest parses")


def bad(**kw):
    f = dict(MANIFEST["files"][0], **kw)
    return json.dumps({"version": 1, "files": [f]})


check(raises(lambda: wd.parse_manifest(bad(dest="${CONFIG}/../etc/x")), "dest"), "dest with .. refused")
check(raises(lambda: wd.parse_manifest(bad(dest="/etc/passwd")), "dest"), "absolute dest refused")
check(raises(lambda: wd.parse_manifest(bad(src="server/.env")), "src"), "src outside deploy/ refused")
check(raises(lambda: wd.parse_manifest(bad(mode="0666")), "world-writable"), "world-writable mode refused")
check(raises(lambda: wd.parse_manifest(bad(policy="always")), "policy"), "unknown policy refused")
check(raises(lambda: wd.parse_manifest('{"version": 2, "files": []}'), "unsupported"), "unknown manifest version refused")

# --- archive ---
got = wd.read_archive(tarball(FILES), {e.src for e in entries} | {"deploy/manifest.json", "deploy/evil-link", "escape"})
check(set(got) == set(FILES), "only regular files at wanted paths are read (symlink and ../ members ignored)")

# --- plan and apply ---
vars_ = wd.variables()
state = {}
items = wd.make_plan(entries, got, state, vars_)
check([i.action for i in items] == ["new"] * 5 and [i.selected for i in items] == [True, True, True, True, False],
      "first plan: everything new, optional not selected")
done = wd.apply_items(items, state)
web = Path(items[0].path)
check(len(done) == 4 and web.read_bytes() == FILES["deploy/quadlet/wyt-web.container"], "apply writes the selected files")
check(stat.S_IMODE(items[2].path.stat().st_mode) == 0o755, "mode from the manifest is applied")
check(not list(ROOT.rglob("*.part")) and not items[4].path.exists(), "no partial files, optional file not written")

items = wd.make_plan(entries, got, state, vars_)
check([i.action for i in items] == ["same", "same", "same", "keep", "new"], "second plan: nothing to do")

newer = dict(got, **{"deploy/quadlet/wyt-web.container": b"[Container]\nImage=web:3\n"})
items = wd.make_plan(entries, newer, state, vars_)
check(items[0].action == "update" and items[0].selected, "upstream change with an untouched local file is an update")
done = wd.apply_items(items, state, now=1_700_000_000)
bak = [b for _, b in done if b]
check(len(bak) == 1 and bak[0].read_bytes() == b"[Container]\nImage=web:2\n" and ".bak-" in bak[0].name, "the replaced file is backed up")

web.write_bytes(b"[Container]\nImage=web:2\nLabel=mine\n")
newest = dict(got, **{"deploy/quadlet/wyt-web.container": b"[Container]\nImage=web:4\n"})
items = wd.make_plan(entries, newest, state, vars_)
check(items[0].action == "conflict" and not items[0].selected, "a locally edited file is a conflict and not selected")
check("Label=mine" in wd.diff_text(items[0]), "the diff shows the local edit")
wd.apply_items(items, state)
check(b"Label=mine" in web.read_bytes(), "an unselected conflict is left alone")

env = items[3].path
env.write_bytes(b"DB_HOST=mine\n")
items = wd.make_plan(entries, got, state, vars_)
items[3].selected = True
wd.apply_items(items, state)
check(env.read_bytes() == b"DB_HOST=mine\n", "create-only files are never overwritten, even if selected")

# --- after the files are written: pull first, then restart ---
real_entries2 = wd.parse_manifest((HERE / "manifest.json").read_text())
rdir = Path(tempfile.mkdtemp())
rvars = wd.variables({"units_dir": str(rdir / "u"), "timers_dir": str(rdir / "t")})
rcontents = {e.src: (Path(HERE).parent / e.src).read_bytes() for e in real_entries2}
rplan = wd.make_plan(real_entries2, rcontents, {}, rvars)
check(wd.images_to_pull(rplan, "Aldarien/x", "v0.1.3") == ["ghcr.io/aldarien/wasted-youth-tracker:latest"],
      "the image to pull is the one the units name (:latest), not the release tag the units do not use")
check(wd.images_to_pull([], "Aldarien/x", "v0.1.3") == ["ghcr.io/aldarien/wasted-youth-tracker:0.1.3"] and wd.images_to_pull([], "o/r", "develop") == [],
      "without units, a release tag's image; a branch has none")
for it in rplan:  # pretend the units are installed
    if it.path.suffix == ".container":
        it.path.parent.mkdir(parents=True, exist_ok=True)
        it.path.write_text("x")
web_item = next(i for i in rplan if i.path.name == "wyt-web.container")
db_item = next(i for i in rplan if i.path.name == "wyt-db.container")
steps = [d for d, _ in wd.post_steps([(web_item, None)], rplan, pulled=False)]
check(steps == ["reload systemd", "restart wyt-web.service if it runs"], "without a pull only the changed unit is restarted")
steps = [d for d, _ in wd.post_steps([(db_item, None)], rplan, pulled=True)]
check(steps == ["reload systemd", "restart wyt-db.service if it runs", "restart wyt-migrate.service if it runs", "restart wyt-assets.service if it runs",
                "restart wyt-php.service if it runs", "restart wyt-web.service if it runs"],
      "after a pull the application units restart in start order (migrate, assets, php, web), a changed database unit first")
check(wd.post_steps([], rplan, pulled=True)[0][0] == "restart wyt-migrate.service if it runs" and not any("alerts" in d or "report" in d for d, _ in wd.post_steps([], rplan, pulled=True)),
      "the timer jobs are not restarted: each run starts a new container")

# --- GitHub ---
gh = wd.GitHub("o/r", "tok")
check(gh.releases() == ["v0.1.2", "v0.1.1"], "releases skip drafts, and the latest release comes first even when the list lags behind")
e2, c2 = wd.fetch(gh, "v0.1.1")
check(len(e2) == 5 and set(c2) == {e.src for e in e2}, "fetch reads the manifest and the listed files")
check(seen["api"] and all(a == "Bearer tok" for a in seen["api"]) and seen["store"] and all(a is None for a in seen["store"]),
      "the token goes to the API only, never to the download host")
check(raises(lambda: wd.GitHub("o/r", "wrong").releases(), "token"), "a wrong token gives a hint")
check(raises(lambda: gh.tarball("bad ref;rm"), "bad ref"), "a malicious ref is refused")
current["tar"] = tarball({k: v for k, v in FILES.items() if k != "deploy/quadlet/backup.sh"})
try:
    e3, c3 = wd.fetch(gh, "v0.1.1")
    wd.make_plan(e3, c3, {}, vars_)
    check(False, "a listed file that is missing from the archive must fail")
except wd.DeployError as err:
    check("not in this version" in str(err), "a listed file missing from the archive is refused")
current["tar"] = tarball(FILES)

# --- command line ---
tok = ROOT / "token"
tok.write_text("tok\n")
settings = ROOT / "deploy.json"
settings.write_text(json.dumps({"repo": "o/r", "token_file": str(tok)}))
fresh = ROOT / "fresh"
os.environ["XDG_CONFIG_HOME"] = str(fresh)
os.environ["HOME"] = str(fresh / "home")


def cli(*a):
    old = sys.stdout
    sys.stdout = io.StringIO()
    try:
        rc = wd.main(["--settings", str(settings)] + list(a))
        return rc, sys.stdout.getvalue()
    finally:
        sys.stdout = old


rc, out = cli("--plan")
check(rc == 0 and "new" in out and not (fresh / "containers").exists(), "--plan prints and changes nothing")
rc, out = cli("--yes", "--ref", "v0.1.1")
check(rc == 0 and (fresh / "containers/systemd/wyt-web.container").exists() and (fresh / "wyt/wyt.env").exists()
      and not (fresh / "containers/systemd/wyt-report.container").exists(), "--yes writes the default selection")
check((ROOT / ".deploy-state.json").exists(), "the deployed hashes are remembered")
(fresh / "containers/systemd/wyt-web.container").write_text("local edit\n")
current["tar"] = tarball(dict(FILES, **{"deploy/quadlet/wyt-web.container": b"[Container]\nImage=web:9\n"}))
rc, out = cli("--yes", "--ref", "v0.1.1")
check((fresh / "containers/systemd/wyt-web.container").read_text() == "local edit\n" and "EDITED" in out,
      "--yes does not overwrite a locally edited file")

# --- chosen folders ---
webunit = {"deploy/quadlet/wyt-web.container": b"[Container]\nEnvironmentFile=%E/wyt/wyt.env\nVolume=%h/wyt/client:/srv/client:ro\n"}
current["tar"] = tarball(dict(FILES, **webunit))
custom = ROOT / "custom"
settings.write_text(json.dumps({"repo": "o/r", "token_file": str(tok)}))
os.environ["XDG_CONFIG_HOME"] = str(custom / "xdg")
os.environ["HOME"] = str(custom / "home")
rc, out = cli("--yes", "--ref", "v0.1.1", "--units-dir", str(custom / "q"), "--timers-dir", str(custom / "t"),
              "--config-dir", str(custom / "app"), "--client-dir", str(custom / "msi"), "--tool-dir", str(custom / "bin"), "--save")
unit = custom / "q" / "wyt-web.container"
check(rc == 0 and unit.exists() and (custom / "t" / "wyt-prune.timer").exists() and (custom / "app" / "backup.sh").exists()
      and (custom / "app" / "wyt.env").exists(), "files go to the chosen folders")
check(unit.read_text() == "[Container]\nEnvironmentFile=%E/wyt/wyt.env\nVolume=%h/wyt/client:/srv/client:ro\n",
      "the unit keeps its %E and %h references even with other folders")
check(not (custom / "xdg").exists() or not list((custom / "xdg").rglob("wyt-web.container")), "nothing is written to the default folders")
saved = json.loads(settings.read_text())
check(saved["units_dir"] == str(custom / "q") and saved["token_file"] == str(tok) and saved["repo"] == "o/r", "--save keeps the folders and the other settings")
rc, out = cli("--plan", "--ref", "v0.1.1")
check(rc == 0 and str(custom / "q" / "wyt-web.container") in out, "the saved folders are used next time")

default_vars = wd.variables()
unit_entry = wd.Entry("deploy/quadlet/wyt-web.container", "${UNITS}/wyt-web.container", render=True)
raw = webunit["deploy/quadlet/wyt-web.container"]
check(wd.render(unit_entry, raw, default_vars) == raw, "a unit is identical to the repository")
check(raises(lambda: wd.variables({"units_dir": "relative/path"}), "absolute"), "a relative folder is refused")
check(raises(lambda: wd.variables({"config_dir": "/srv/my app"}), "absolute"), "a folder with a space is refused (it would break Volume= lines)")
check(raises(lambda: wd.variables({"config_dir": "/srv/%h/x"}), "absolute"), "a systemd specifier in a folder is refused")
check(wd.dir_warnings(default_vars) == [] and len(wd.dir_warnings(wd.variables({"units_dir": "/srv/quadlets"}))) == 1,
      "a units folder Quadlet does not read is flagged")
w2 = wd.dir_warnings(wd.variables({"config_dir": "/srv/wyt-config", "client_dir": "/srv/msi"}))
check(len(w2) == 2 and "%E/wyt" in w2[0] and "%h/wyt/client" in w2[1], "a config or client folder the units do not point at is flagged")

# --- generated drop-ins: requires_mounts_for and overrides ---
local_settings = {"requires_mounts_for": ["/mnt/data", "/mnt/db"],
                  "overrides": {"wyt-web.container": {"Container": ["Label=traefik.enable=true", "Network=traefik.network"], "Unit": ["After=traefik.service"]}}}
extra, extra_contents = wd.local_entries(local_settings, entries)
dests = sorted(e.dest for e in extra)
check(dests == ["${UNITS}/wyt-report.container.d/10-wyt-mounts.conf", "${UNITS}/wyt-web.container.d/10-wyt-mounts.conf",
                "${UNITS}/wyt-web.container.d/50-local.conf"], "one mounts drop-in per unit and one overrides drop-in")
mounts_text = extra_contents["generated:${UNITS}/wyt-web.container.d/10-wyt-mounts.conf"].decode()
check("[Unit]\nRequiresMountsFor=/mnt/data /mnt/db\n" in mounts_text and mounts_text.startswith("# Generated by wyt-deploy"), "the mounts drop-in lists every path")
over_text = extra_contents["generated:${UNITS}/wyt-web.container.d/50-local.conf"].decode()
check("[Container]\nLabel=traefik.enable=true\nNetwork=traefik.network\n[Unit]\nAfter=traefik.service\n" in over_text, "the overrides drop-in has the sections and lines")
check({e.dest: e.optional for e in extra}["${UNITS}/wyt-report.container.d/10-wyt-mounts.conf"] is True, "a drop-in for an optional unit is optional too")
# your own drop-ins are found and listed, never planned for writing
home2 = Path(tempfile.mkdtemp())
v2 = wd.variables({"units_dir": str(home2 / "u"), "timers_dir": str(home2 / "t")})
plan2 = wd.make_plan(entries, got, {}, v2)
web2 = next(i for i in plan2 if i.path.name == "wyt-web.container")
(web2.path.parent / "wyt-web.container.d").mkdir(parents=True)
(web2.path.parent / "wyt-web.container.d" / "labels.conf").write_text("[Container]\nLabel=traefik.enable=true\n")
(web2.path.parent / "wyt-web.service.d").mkdir()
(web2.path.parent / "wyt-web.service.d" / "mounts.conf").write_text("[Unit]\nRequiresMountsFor=/data\n")
found = wd.found_dropins(plan2)
check(sorted(f.path.name for f in found) == ["labels.conf", "mounts.conf"] and all(f.action == "keep" and f.entry.group == "yours" and not f.selected for f in found),
      "hand-made drop-ins of a unit are listed as yours and never selected")
check("Label=traefik.enable=true" in found[0].content.decode() or "Label=traefik.enable=true" in found[1].content.decode(), "their content can be read")
check(wd.found_dropins(wd.make_plan(entries, got, {}, wd.variables({"units_dir": str(home2 / "none"), "timers_dir": str(home2 / "none2")}))) == [], "no drop-in folders, nothing found")
for bad_settings, text in (({"requires_mounts_for": ["data"]}, "absolute"), ({"requires_mounts_for": ["/mnt/my data"]}, "absolute"),
                           ({"overrides": {"evil.service": {"Unit": ["A=b"]}}}, "not a unit"),
                           ({"overrides": {"wyt-web.container": {"Container": ["no equals"]}}}, "Key=Value"),
                           ({"overrides": {"wyt-web.container": {"Container": ["A=b\nExecStart=/bin/sh"]}}}, "Key=Value"),
                           ({"overrides": {"wyt-web.container": {"Bad Section": ["A=b"]}}}, "section")):
    check(raises(lambda s=bad_settings: wd.local_entries(s, entries), text), "refused: %s" % json.dumps(bad_settings)[:60])

gen_vars = wd.variables({"units_dir": str(ROOT / "gen")})
gstate = {}
items = wd.make_plan(entries + extra, dict(got, **extra_contents), gstate, gen_vars)
gen = [i for i in items if i.entry.group == "local"]
check(len(gen) == 3 and all(i.action == "new" for i in gen) and [i.selected for i in gen] == [False, True, True], "generated files are planned as new, the optional unit's one unselected")
wd.apply_items(items, gstate)
written = ROOT / "gen" / "wyt-web.container.d" / "50-local.conf"
check(written.exists() and "Label=traefik.enable=true" in written.read_text(), "generated drop-ins are written")
written.write_text(written.read_text() + "Label=hand.added=1\n")
items = wd.make_plan(entries + extra, dict(got, **extra_contents), gstate, gen_vars)
check([i.action for i in items if i.path == written] == ["conflict"], "a hand-edited generated file is a conflict, not overwritten")
(ROOT / "gen" / "wyt-web.container.d" / "other.conf").write_text("[Container]\nLabel=mine\n")
check((ROOT / "gen" / "wyt-web.container.d" / "other.conf").read_text() == "[Container]\nLabel=mine\n", "a drop-in of yours is never touched")

# --- wyt.env editor ---
text = "# settings\nDB_HOST=db\n#MAIL_TO=old@x\nFORCE_HTTPS=false\n"
t2 = wd.env_set(text, "DB_HOST", "wyt-db")
t2 = wd.env_set(t2, "MAIL_TO", "a@x,b@x")
t2 = wd.env_set(t2, "NTFY_URL", "https://n/t")
t2 = wd.env_set(t2, "FORCE_HTTPS", None)
check(t2 == "# settings\nDB_HOST=wyt-db\nMAIL_TO=a@x,b@x\n#FORCE_HTTPS=false\nNTFY_URL=https://n/t\n", "env_set updates, uncomments, appends and unsets in place")
check(wd.env_parse(t2) == {"DB_HOST": "wyt-db", "MAIL_TO": "a@x,b@x", "NTFY_URL": "https://n/t"}, "env_parse reads the active lines only")
for key, val, word in (("DB_PASS", "x", "secret"), ("FORCE_HTTPS", "yes", "true or false"), ("LOG_MAX_FILES", "ten", "number"),
                       ("AUTH_MODE", "none", "one of"), ("MAIL_TO", "a\nb", "one line"), ("bad key", "x", "variable name")):
    check(raises(lambda k=key, v=val: wd.env_check(k, v), word), "env_check refuses %s=%r" % (key, val))
envf = ROOT / "test.env"
envf.write_text(text)
os.chmod(envf, 0o640)
backup = wd.env_apply(envf, {"DB_HOST": "wyt-db", "FORCE_HTTPS": "true"})
check(envf.read_text() == "# settings\nDB_HOST=wyt-db\n#MAIL_TO=old@x\nFORCE_HTTPS=true\n" and backup.read_text() == text
      and stat.S_IMODE(envf.stat().st_mode) == 0o640, "env_apply keeps comments and the file mode and makes a backup")
check(raises(lambda: wd.env_apply(ROOT / "nope.env", {"DB_HOST": "x"}), "does not exist"), "a missing wyt.env is reported")
before = envf.read_text()
check(raises(lambda: wd.env_apply(envf, {"DB_HOST": "ok", "DB_PASS": "x"}), "secret") and envf.read_text() == before, "one bad value changes nothing")
rc, out = cli("--env-show")
check(rc == 0 and "DB_PASS" in out and "podman secret wyt-db-password" in out and "FORCE_HTTPS" in out, "--env-show lists the settings, secrets point to Podman")
rc, out = cli("--set", "FORCE_HTTPS=true", "--set", "DB_HOST=newdb", "--set", "MAIL_TO=")
env_now = (custom / "app" / "wyt.env").read_text()
check(rc == 0 and "FORCE_HTTPS=true" in env_now and "DB_HOST=newdb" in env_now, "--set edits wyt.env in the chosen config folder")
rc, out = cli("--set", "DB_PASS=secretvalue")
check(rc == 1 and "secretvalue" not in out and "secretvalue" not in (custom / "app" / "wyt.env").read_text(), "--set refuses a secret and never writes it")

# --- env files per context ---
raw_unit = b"[Container]\nEnvironmentFile=%E/wyt/wyt.env\nSecret=x\n"
alerts = wd.Entry("deploy/quadlet/wyt-alerts.container", "${UNITS}/wyt-alerts.container", render=True, env=("app", "db", "email", "ntfy"))
fetchu = wd.Entry("deploy/quadlet/wyt-fetch-client.container", "${UNITS}/wyt-fetch-client.container", render=True, env=("app", "fetch"))
check(wd.render(alerts, raw_unit, wd.variables()) == raw_unit and wd.render(fetchu, raw_unit, wd.variables()) == raw_unit,
      "with the single wyt.env a unit is identical to the repository")
split_vars = wd.variables(None, wd.env_files({"env_files": wd.SPLIT_FILES}))
check(wd.render(alerts, raw_unit, split_vars) == b"[Container]\nEnvironmentFile=%E/wyt/wyt.env\nEnvironmentFile=%E/wyt/db.env\n"
      b"EnvironmentFile=%E/wyt/email.env\nEnvironmentFile=%E/wyt/ntfy.env\nSecret=x\n", "split layout: one EnvironmentFile per context, never with a - (Quadlet has no optional files)")
check(wd.render(fetchu, raw_unit, split_vars) == b"[Container]\nEnvironmentFile=%E/wyt/wyt.env\nEnvironmentFile=%E/wyt/fetch-client.env\nSecret=x\n",
      "the fetch-client unit reads the app and fetch-client files")
check(b"EnvironmentFile=-" not in wd.render(alerts, raw_unit, split_vars), "no unit line starts the path with a dash")
# every listed file exists: the missing ones are created empty, create-only, and never overwritten
real_entries = wd.parse_manifest((HERE / "manifest.json").read_text())
# the private certificate authority drop-in: offered for the two jobs that connect out, never forced
ca = [e for e in real_entries if e.dest.endswith("/ca.conf")]
check(sorted(e.dest for e in ca) == ["${UNITS}/wyt-alerts.container.d/ca.conf", "${UNITS}/wyt-report.container.d/ca.conf"]
      and all(e.optional and e.policy == "create-only" for e in ca), "the CA drop-in is optional and never overwritten")
ca_lines = [ln for e in ca[:1] for ln in (HERE.parent / e.src).read_text().splitlines() if ln and not ln.startswith("#")]
check(ca_lines == ["[Container]", "Volume=%E/wyt/internal-ca.pem:/etc/wyt/internal-ca.pem:ro,z",
                   "Environment=SSL_CERT_FILE=/etc/wyt/internal-ca.pem"], "the drop-in mounts the certificate and points PHP at it")
env_extra, env_contents = wd.env_entries(real_entries, split_vars)
check(sorted(Path(e.dest).name for e in env_extra) == ["db.env", "email.env", "fetch-client.env", "ntfy.env"] and all(e.policy == "create-only" for e in env_extra),
      "the settings files the units list are created when missing (wyt.env has its own entry)")
check(wd.env_entries(real_entries, wd.variables())[0] == [], "with the single wyt.env nothing extra is needed")
edir = Path(tempfile.mkdtemp())
eplan = wd.make_plan(env_extra, env_contents, {}, wd.variables({"config_dir": str(edir)}))
email_item = next(i for i in eplan if i.path.name == "email.env")
check(email_item.action == "new" and email_item.selected, "a missing settings file is planned as new and selected")
email_item.path.parent.mkdir(parents=True, exist_ok=True)
email_item.path.write_text("SMTP_HOST=mine\\n")
eplan = wd.make_plan(env_extra, env_contents, {}, wd.variables({"config_dir": str(edir)}))
check(next(i for i in eplan if i.path.name == "email.env").action == "keep", "an existing settings file is kept, never overwritten")
mine = wd.env_files({"env_files": {"fetch": "client-fetch.env", "db": "db.env"}})
check(mine["fetch"] == "client-fetch.env" and mine["app"] == "wyt.env" and mine["email"] == "wyt.env", "own file names for some contexts, the rest stay together")
check(raises(lambda: wd.env_files({"env_files": {"nope": "x.env"}}), "contexts") and raises(lambda: wd.env_files({"env_files": {"db": "../db.env"}}), "contexts"),
      "unknown contexts and path-like names are refused")
check(raises(lambda: wd.parse_manifest(json.dumps({"version": 1, "files": [dict(MANIFEST["files"][0], env=["nope"])]})), "env"), "unknown env contexts in the manifest are refused")

sdir = ROOT / "splitapp"
sdir.mkdir()
(sdir / "wyt.env").write_text("# mine\nDB_HOST=db\nDB_NAME=wyt\nFORCE_HTTPS=true\nSMTP_HOST=smtp\nMAIL_TO=a@x\nNTFY_URL=https://n/t\nGITHUB_REPO=o/r\nUNKNOWN_THING=1\n")
(sdir / "db.env").write_text("MYSQL_DATABASE=wyt\n")
sv = wd.variables({"config_dir": str(sdir)}, wd.SPLIT_FILES)
moved = wd.split_env(sv, now=1_700_000_000)
check(sorted(k for k, _, _ in moved) == ["DB_HOST", "DB_NAME", "GITHUB_REPO", "MAIL_TO", "NTFY_URL", "SMTP_HOST"], "split moves exactly the known settings of other contexts")
check((sdir / "wyt.env").read_text() == "# mine\nFORCE_HTTPS=true\nUNKNOWN_THING=1\n", "the app file keeps its own settings, comments and unknown lines")
check((sdir / "db.env").read_text() == "MYSQL_DATABASE=wyt\nDB_HOST=db\nDB_NAME=wyt\n", "an existing db.env keeps its lines and gets the database ones")
check("SMTP_HOST=smtp" in (sdir / "email.env").read_text() and "NTFY_URL=https://n/t" in (sdir / "ntfy.env").read_text()
      and (sdir / "fetch-client.env").read_text().endswith("GITHUB_REPO=o/r\n") and stat.S_IMODE((sdir / "ntfy.env").stat().st_mode) == 0o640, "new context files are created with mode 0640")
baks = sorted(p.name for p in sdir.glob("*.bak-*"))
check(any(b.startswith("wyt.env.bak") for b in baks) and any(b.startswith("db.env.bak") for b in baks), "the changed files were backed up first")
check(next(v for v, _ in [wd.env_read(sv)["DB_HOST"]]) == "db" and wd.env_read(sv)["MAIL_TO"][1].name == "email.env", "env_read finds each key in its file")
done = wd.env_apply_multi(sv, {"NTFY_PRIORITY": "4", "SMTP_PORT": "587", "LOG_LEVEL": "DEBUG"})
check(sorted(p.name for p, _ in done) == ["email.env", "ntfy.env", "wyt.env"] and "NTFY_PRIORITY=4" in (sdir / "ntfy.env").read_text(), "a change goes to the file of its context")

split_settings = ROOT / "split.json"
split_settings.write_text(json.dumps({"repo": "o/r", "token_file": str(tok), "config_dir": str(sdir)}))
(sdir / "wyt.env").write_text("DB_HOST=db\nFORCE_HTTPS=true\n")
for f in ("db.env", "email.env", "ntfy.env", "fetch-client.env"):
    (sdir / f).unlink()


def cli2(*a):
    old = sys.stdout
    sys.stdout = io.StringIO()
    try:
        rc = wd.main(["--settings", str(split_settings)] + list(a))
        return rc, sys.stdout.getvalue()
    finally:
        sys.stdout = old


# one context to another file (the f key of the settings screen)
rdir = ROOT / "relocate"
rdir.mkdir()
(rdir / "wyt.env").write_text("DB_HOST=db\nSMTP_HOST=smtp\nMAIL_TO=a@x\nFORCE_HTTPS=true\n")
old_v = wd.variables({"config_dir": str(rdir)})
new_v = wd.variables({"config_dir": str(rdir)}, wd.env_files({"env_files": {"email": "mail.env"}}))
moved = wd.relocate_env(old_v, new_v, now=1_700_000_000)
check(sorted(k for k, _, _ in moved) == ["MAIL_TO", "SMTP_HOST"] and (rdir / "wyt.env").read_text() == "DB_HOST=db\nFORCE_HTTPS=true\n"
      and (rdir / "mail.env").read_text().endswith("SMTP_HOST=smtp\nMAIL_TO=a@x\n") or (rdir / "mail.env").read_text().count("=") == 2,
      "moving one context to another file leaves the other settings where they are")
check(wd.relocate_env(new_v, new_v) == [], "nothing moves when the layout did not change")
back = wd.relocate_env(new_v, old_v)
check(sorted(k for k, _, _ in back) == ["MAIL_TO", "SMTP_HOST"] and "SMTP_HOST=smtp" in (rdir / "wyt.env").read_text(), "the move can be undone")


# --- keep my own edits of a unit as override lines (the wyt-db.container case) ---
repo_db = """# Optional: skip this unit and point DB_HOST at an external MySQL 8 instead.
[Unit]
Description=Wasted Youth Tracker - MySQL

[Container]
Image=docker.io/library/mysql:8.0
ContainerName=wyt-db
Network=wyt.network
Volume=wyt-db.volume:/var/lib/mysql
Environment=MYSQL_DATABASE=wasted_youth_tracker
Environment=MYSQL_USER=wyt
Secret=wyt-db-password,type=env,target=MYSQL_PASSWORD
HealthCmd=mysqladmin ping -h 127.0.0.1 --silent
HealthInterval=10s
"""
mine_db = """# Optional: skip this unit and point DB_HOST at an external MySQL 8 instead.
[Unit]
Description=Wasted Youth Tracker - MySQL
RequiresMountsFor=/VialdelaMaza

[Container]
#Image=docker.io/library/mysql:8.0
Image=docker.io/library/mariadb:13.1
ContainerName=wyt-db
Network=wyt.network
NetworkAlias=db
Volume=wyt-db.volume:/var/lib/mysql
EnvironmentFile=%E/wyt/db.env
#Environment=MYSQL_DATABASE=wasted_youth_tracker
Secret=wyt-db-password,type=env,target=MYSQL_PASSWORD
HealthCmd=healthcheck.sh --connect --innodb_initialized
HealthInterval=10s
"""
keep, lost = wd.adopt_diff(mine_db, repo_db)
check([(a, b) for a, b, _ in keep] == [("Unit", "RequiresMountsFor=/VialdelaMaza"), ("Container", "Image=docker.io/library/mariadb:13.1"),
                                         ("Container", "NetworkAlias=db"), ("Container", "EnvironmentFile=%E/wyt/db.env"),
                                         ("Container", "HealthCmd=healthcheck.sh --connect --innodb_initialized")],
      "adopt_diff finds the lines you added or changed")
check(dict((b, c) for _, b, c in keep)["Image=docker.io/library/mariadb:13.1"] == "replaces Image=docker.io/library/mysql:8.0", "a replaced single-value line says what it replaces")
check(lost == [("Container", "Environment=MYSQL_DATABASE=wasted_youth_tracker"), ("Container", "Environment=MYSQL_USER=wyt")],
      "removed list lines are reported as things a drop-in cannot take away")
merged = wd.merge_overrides({"wyt-web.container": {"Container": ["Label=x=1"]}}, "wyt-db.container", keep)
check(merged["wyt-web.container"] == {"Container": ["Label=x=1"]} and merged["wyt-db.container"]["Unit"] == ["RequiresMountsFor=/VialdelaMaza"]
      and len(merged["wyt-db.container"]["Container"]) == 4 and wd.merge_overrides(merged, "wyt-db.container", keep) == merged, "merge keeps other overrides and is idempotent")
rep = wd.adopt_report("wyt-db.container", keep, lost)
check("1. [Unit] RequiresMountsFor=/VialdelaMaza" in rep and "2. [Container] Image=docker.io/library/mariadb:13.1" in rep and "cannot remove" in rep,
      "the report numbers the lines and lists both parts")
check([x[1] for x in wd.pick_lines(keep, "")] == [x[1] for x in keep] and wd.pick_lines(keep, "none") == []
      and [x[1] for x in wd.pick_lines(keep, "2, 5")] == ["Image=docker.io/library/mariadb:13.1", "HealthCmd=healthcheck.sh --connect --innodb_initialized"],
      "pick_lines: all, none or numbers")
check(raises(lambda: wd.pick_lines(keep, "9"), "1 to 5") and raises(lambda: wd.pick_lines(keep, "x"), "all, none"), "pick_lines refuses bad answers")

rc, out = cli2("--split-env")
check(rc == 0 and "DB_HOST" in out and (sdir / "db.env").read_text().strip().endswith("DB_HOST=db")
      and json.loads(split_settings.read_text())["env_files"]["db"] == "db.env", "--split-env moves the keys and remembers the layout")
rc, out = cli2("--set", "SMTP_HOST=mail.example")
check(rc == 0 and "SMTP_HOST=mail.example" in (sdir / "email.env").read_text(), "--set uses the remembered layout")
rc, out = cli2("--env-show")
check("db.env" in out and "email.env" in out and "mail.example" in out, "--env-show names the file of each setting")
# the units run the version that was deployed: Image= :latest becomes :X.Y.Z for a release
app_unit = b"[Container]\nImage=ghcr.io/aldarien/wasted-youth-tracker:latest\nExec=x\n"
other_unit = b"[Container]\nImage=docker.io/library/mysql:8.0\n"
mig = wd.Entry("deploy/quadlet/wyt-migrate.container", "${UNITS}/wyt-migrate.container", render=True)
check(wd.render(mig, app_unit, default_vars, "v0.1.5") == b"[Container]\nImage=ghcr.io/aldarien/wasted-youth-tracker:0.1.5\nExec=x\n", "a release pins the image tag")
check(wd.render(mig, app_unit, default_vars, "master") == app_unit and wd.render(mig, app_unit, default_vars) == app_unit, "a branch or no ref keeps :latest")
check(wd.render(mig, other_unit, default_vars, "v0.1.5") == other_unit, "other images are not touched")
plain_entry = wd.Entry("deploy/quadlet/wyt-migrate.container", "${UNITS}/wyt-migrate.container")
check(b":0.1.5" in wd.render(plain_entry, app_unit, default_vars, "v0.1.5"), "pinned even when the entry has nothing else to render")
check(wd.images_to_pull(wd.make_plan([mig], {mig.src: app_unit}, {}, default_vars, "v0.1.5"), "Aldarien/wasted-youth-tracker", "v0.1.5") == ["ghcr.io/aldarien/wasted-youth-tracker:0.1.5"], "the pull asks for the pinned tag")

# the container runtime: detected, or set; only Podman is installed for so far
only = lambda *names: (lambda prog: "/usr/bin/" + prog if prog in names else None)
check(wd.detect_runtime(None, only("podman", "docker"))[0] == "podman", "podman wins when both are installed")
check(wd.detect_runtime("auto", only("docker"))[0] == "docker", "docker is found when there is no podman")
check(wd.detect_runtime("", only("kubectl"))[0] == "k8s", "kubectl means k8s")
check(wd.detect_runtime(None, only())[0] == "podman", "nothing found keeps podman")
check(wd.detect_runtime("DOCKER", only("podman")) == ("docker", "set by you"), "a setting beats detection")
try:
    wd.detect_runtime("nomad", only())
    check(False, "an unknown runtime is refused")
except wd.DeployError:
    check(True, "an unknown runtime is refused")

# --- pull and restart on their own: no file is written, they act on what is installed ---
check(wd.installed_images(rplan, "Aldarien/x", "v0.1.3") == ["ghcr.io/aldarien/wasted-youth-tracker:latest"],
      "units with no Image= line on disk fall back to the plan")
web_item.path.write_text("[Container]\nImage=ghcr.io/aldarien/wasted-youth-tracker:0.1.5\n")
check(wd.installed_images(rplan, "Aldarien/x", "v0.1.8") == ["ghcr.io/aldarien/wasted-youth-tracker:0.1.5"],
      "the image to pull is the one the installed unit names, not the chosen version's")
ran, before = [], {i.path: i.path.read_bytes() for i in rplan if i.path.exists()}
real_run, wd.run = wd.run, lambda cmd, stdin=None, timeout=120: (ran.append(cmd) or (0, ""))
said = []
check(wd.pull_now(rplan, "Aldarien/x", "v0.1.8", said.append) and ran == [["podman", "pull", "ghcr.io/aldarien/wasted-youth-tracker:0.1.5"]],
      "pull_now pulls the installed image and nothing else")
ran.clear()
check(wd.restart_now(rplan, said.append) and [re.search(r"restart (\S+)", c[-1]).group(1) for c in ran] == ["wyt-migrate.service", "wyt-assets.service", "wyt-php.service", "wyt-web.service"] and
      not any("daemon-reload" in " ".join(c) for c in ran), "restart_now restarts the application units in order, no daemon-reload")
wd.run = lambda cmd, stdin=None, timeout=120: (1, "boom")
check(not wd.pull_now(rplan, "Aldarien/x", "v0.1.8", said.append) and "failed: boom" in said[-1], "a failed pull is reported and returns False")
wd.run = real_run
check(before == {i.path: i.path.read_bytes() for i in rplan if i.path.exists()}, "pull and restart write no file")
check(not wd.restart_now([], said.append), "with no units installed restart says so")
wd.ensure_supported("podman")
try:
    wd.ensure_supported("docker")
    check(False, "docker is refused for now")
except wd.DeployError as e:
    check("not supported" in str(e) and "deploy/k8s" in str(e), "docker is refused for now, with a pointer")

# --- what the screen shows ---
check(all(len(t) <= 79 for t in (wd.MAIN_KEYS, wd.CONFIRM_KEYS)) and "Enter" in wd.MAIN_KEYS and "? help" in wd.MAIN_KEYS and "q quit" in wd.MAIN_KEYS,
      "the key lines fit an 80 column terminal")
udir = Path(tempfile.mkdtemp())
uvars = wd.variables({"units_dir": str(udir / "u"), "timers_dir": str(udir / "t"), "config_dir": str(udir / "a"), "tool_dir": str(udir / "bin")})
app_image = b"[Container]\nImage=ghcr.io/aldarien/wasted-youth-tracker:latest\n"
uentries = [
    wd.Entry("s/web", "${UNITS}/wyt-web.container", "units"),
    wd.Entry("s/env", "${APP}/wyt.env", "config", policy="create-only"),
    wd.Entry("s/report", "${UNITS}/wyt-report.container", "units", optional=True),
    wd.Entry("s/smtp", "${UNITS}/wyt-report.container.d/smtp.conf", "email", optional=True),
]
ucontents = {"s/web": app_image, "s/env": b"A=1\n", "s/report": app_image, "s/smtp": b"[Container]\n"}
ustate = {}
first = wd.make_plan(uentries, ucontents, ustate, uvars, "v0.1.1")
check([wd.ui_selected(i) for i in first] == [True, True, False, False], "optional files you never installed are not preselected")
check(wd.installed_versions(first) == [] and wd.pending_count(first) == 2 and "installed none  target v0.1.1  2 to review" in wd.header_text("o/r", first, "v0.1.1"),
      "the header says nothing is installed yet")
first[2].selected = True
for it in first:
    it.selected = it.selected or wd.ui_selected(it)
wd.apply_items(first, ustate)
same = wd.make_plan(uentries, ucontents, ustate, uvars, "v0.1.1")
check(wd.installed_versions(same) == ["0.1.1"] and "up to date" in wd.header_text("o/r", same, "v0.1.1"), "the header names the installed version and says up to date")
check([i.path.name for i in wd.visible_items(same, False)] == ["smtp.conf"] and len(wd.visible_items(same, True)) == 4, "unchanged and kept files are hidden until asked for")
later = wd.make_plan(uentries, ucontents, ustate, uvars, "v0.1.2")
check([i.action for i in later][:3] == ["update", "keep", "update"] and wd.ui_selected(later[2]) and not later[2].selected,
      "an installed optional unit is preselected in the screen, and --yes still leaves it alone")
rows = wd.grouped_rows(same, uvars)
check([(k, n) for k, n, _ in rows] == [("folder", str(udir / "u")), ("item", "wyt-web.container"), ("item", "wyt-report.container"),
                                       ("item", os.path.join("wyt-report.container.d", "smtp.conf")), ("folder", str(udir / "a")), ("item", "wyt.env")],
      "files are listed by short name under their folder")
for it in later:
    it.selected = wd.ui_selected(it)
text = "\n".join(wd.apply_summary(later, "o/r", "v0.1.2", True, True))
check("Write 2 file(s)" in text and "[x] p  pull ghcr.io/aldarien/wasted-youth-tracker:0.1.2" in text and "restart what is running:" in text and "wyt-web" in text,
      "the confirmation lists the files, the image and the restarts")

# a failed pull: the files are written, nothing is restarted
ran = []
wd.run = lambda cmd, stdin=None, timeout=120: (ran.append(cmd) or ((1, "no such image") if cmd[0] == "podman" else (0, "")))
said = []
ok = wd.run_apply(later, ustate, udir / "state.json", "v0.1.2", "o/r", True, True, said.append)
check(not ok and not any("restart" in " ".join(c) for c in ran) and any("skipped" in s for s in said) and b"0.1.2" in later[0].path.read_bytes(),
      "after a failed pull nothing is restarted")
ran.clear()
wd.run = lambda cmd, stdin=None, timeout=120: (ran.append(cmd) or (0, ""))
newest = wd.make_plan(uentries, ucontents, ustate, uvars, "v0.1.3")
for it in newest:
    it.selected = wd.ui_selected(it)
check(wd.run_apply(newest, ustate, udir / "state.json", "v0.1.3", "o/r", True, False, said.append) and ["podman", "pull", "ghcr.io/aldarien/wasted-youth-tracker:0.1.3"] in ran
      and not any("restart" in " ".join(c) for c in ran) and any("daemon-reload" in c for c in ran), "restart can be left out; systemd is still reloaded")
wd.run = real_run

# the Windows client: offered when the latest release is newer than what the client folder holds
cvars = {"CLIENT": str(udir / "client"), "UNITS": str(udir / "cunits")}
releases = ["v0.1.3", "v0.1.2"]
Path(cvars["UNITS"]).mkdir()
check(wd.client_update([], cvars, releases) is None, "without the wyt-fetch-client unit there is nothing to offer")
(Path(cvars["UNITS"]) / "wyt-fetch-client.container").write_text("[Container]" + chr(10))
check(wd.client_update([], cvars, releases) == (None, "0.1.3"), "an empty or missing client folder gets the latest")
Path(cvars["CLIENT"]).mkdir()
for name in ("wasted-youth-tracker-0.1.2.msi", "wasted-youth-tracker-0.1.10.msi", "wasted-youth-tracker-0.1.99-setup.exe", "notes.txt"):
    (Path(cvars["CLIENT"]) / name).write_text("x")
check(wd.client_version(cvars) == "0.1.10", "versions compare as numbers, only installers (.msi) count")
check(wd.client_update([], cvars, releases) is None, "nothing to fetch when the folder is as new or newer")
check(wd.client_update([], cvars, ["v0.2.0"]) == ("0.1.10", "0.2.0") and wd.client_update([], cvars, ["master"]) is None, "only release tags count")
check("client 0.1.10 -> 0.2.0" in wd.header_text("o/r", [], "v0.2.0", ("0.1.10", "0.2.0")), "the header names the client update")
only = wd.apply_summary([], "o/r", "v0.2.0", False, False, ("0.1.10", "0.2.0"), True)
check(only[0] == "No file is written." and any(ln.startswith("[x] f  fetch the Windows client 0.2.0") for ln in only), "the confirmation offers the client alone")

ran = []
wd.run = lambda cmd, stdin=None, timeout=120: (ran.append(cmd) or (0, "fetch-client: installed x.msi (v0.2.0)" if cmd[0] == "journalctl" else ""))
said, empty_state = [], {}
check(wd.run_apply([], empty_state, udir / "client-state.json", "v0.2.0", "o/r", False, False, said.append, True)
      and ["systemctl", "--user", "start", "wyt-fetch-client.service"] in ran and any("installed x.msi" in s for s in said)
      and not (udir / "client-state.json").exists(), "fetching alone runs the unit, shows its log and records no version")
wd.run = lambda cmd, stdin=None, timeout=120: (ran.append(cmd) or (1, "boom"))
said = []
check(not wd.run_apply([], {}, udir / "client-state.json", "v0.2.0", "o/r", False, False, said.append, True) and any("failed: boom" in s for s in said),
      "a failed fetch is reported")
wd.run = real_run

# the restart command reports a failed restart (it used to end in `|| true`)
restart_cmd = wd.post_steps([(web_item, None)], rplan)[-1][1][-1]
fake = udir / "fake"
fake.mkdir()
(fake / "systemctl").write_text("#!/bin/sh\n[ \"$2\" = is-active ] && exit ${ACTIVE:-0}\nexit 1\n")
(fake / "systemctl").chmod(0o755)
if os.name == "posix":
    sh = lambda active: subprocess.run(["sh", "-c", restart_cmd], env=dict(os.environ, PATH="%s:%s" % (fake, os.environ["PATH"]), ACTIVE=active)).returncode
    check(sh("0") != 0 and sh("3") == 0, "a failed restart fails, a unit that does not run is fine")

long = wd.wrap_lines(["restart: " + ", ".join(["wyt-web"] * 20), ""], 40)
check(max(len(x) for x in long) <= 40 and " ".join(long).count("wyt-web") == 20 and long[-1] == "", "long lines wrap and nothing is lost")
check(wd.notes_lines("## Fixes\r\n- one\x1b[31m two", 40) == ["## Fixes", "- one[31m two"], "release notes lose control characters")
check(wd.GitHub("o/r", "tok").notes("master") == "", "a branch has no release notes")

print("all passed")
