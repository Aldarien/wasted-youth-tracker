#!/usr/bin/env python3
"""wyt-deploy: fetch the deployment files of Wasted Youth Tracker from GitHub and place them where
deploy/manifest.json says, with a small terminal UI. Run it on the server as the rootless user.

  wyt-deploy                  terminal UI (needs a terminal; falls back to --plain without one)
  wyt-deploy --plain          list the plan and ask once
  wyt-deploy --plan           only print what would change
  wyt-deploy --yes            apply the default selection without asking (new and updated files)
  wyt-deploy --ref v0.1.1     a release tag or branch (default: the latest release)

Settings (~/.config/wyt/deploy.json, all optional):
  {"repo": "owner/name", "token_file": "~/.config/wyt/github_token", "ref": "v0.1.1", "runtime": "podman"}
The token (a fine-grained, read-only "Contents" token; not needed for a public repository) comes
from `token_file`, or the environment variable GITHUB_TOKEN, or a prompt. It is only sent to the
GitHub API, never to the download host, and never printed. Standard library only.

Safety rules: the manifest decides every destination (no path from the archive is ever used);
a file you changed locally is a conflict and is not overwritten unless you select it, and every
replaced file is first copied to `<name>.bak-<time>`; `create-only` files (your wyt.env) are
never touched once they exist.
"""
import argparse
import difflib
import getpass
import hashlib
import io
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import textwrap
import time
import urllib.error
import urllib.request
from dataclasses import dataclass, field
from pathlib import Path

API = os.environ.get("GITHUB_API", "https://api.github.com").rstrip("/")
DEFAULT_REPO = "Aldarien/wasted-youth-tracker"
DIR_KEYS = {"units_dir": "UNITS", "timers_dir": "TIMERS", "config_dir": "APP", "tool_dir": "TOOL", "client_dir": "CLIENT"}
DIR_LABELS = {"UNITS": "Quadlet units (.container .volume .network)", "TIMERS": "systemd timers", "APP": "config files (wyt.env, nginx template, scripts, drop-in base)", "TOOL": "this tool", "CLIENT": "Windows client folder (CLIENT_MSI_DIR on the host)"}
POLICIES = ("managed", "create-only")


class DeployError(Exception):
    pass


# --- manifest ---------------------------------------------------------------------------------

@dataclass
class Entry:
    src: str
    dest: str
    group: str = ""
    mode: int = 0o644
    policy: str = "managed"
    optional: bool = False
    render: bool = False
    env: tuple = ()


ENV_CONTEXTS = ("app", "db", "email", "ntfy", "fetch")
ENV_REQUIRED = ("app", "db")
SPLIT_FILES = {"app": "wyt.env", "db": "db.env", "email": "email.env", "ntfy": "ntfy.env", "fetch": "fetch-client.env"}
SINGLE_FILES = {c: "wyt.env" for c in ENV_CONTEXTS}


def env_contexts(value, i):
    if not isinstance(value, list) or any(v not in ENV_CONTEXTS for v in value):
        raise DeployError("manifest entry %d: env must be a list of %s" % (i, ", ".join(ENV_CONTEXTS)))
    return tuple(c for c in ENV_CONTEXTS if c in value)


def env_files(settings):
    """context -> file name in the config folder. Default: one wyt.env for everything."""
    mapping = dict(SINGLE_FILES)
    for c, name in (settings.get("env_files") or {}).items():
        if c not in ENV_CONTEXTS or not isinstance(name, str) or not re.fullmatch(r"[A-Za-z0-9_.-]+\.env", name):
            raise DeployError("env_files: %r -> %r (contexts: %s; names like db.env)" % (c, name, ", ".join(ENV_CONTEXTS)))
        mapping[c] = name
    return mapping


def parse_manifest(raw):
    try:
        data = json.loads(raw)
    except ValueError as e:
        raise DeployError("manifest.json is not valid JSON: %s" % e)
    if data.get("version") != 1 or not isinstance(data.get("files"), list):
        raise DeployError("unsupported manifest (needs version 1 and a files list); update wyt-deploy first")
    entries = []
    for i, f in enumerate(data["files"], 1):
        src, dest = f.get("src", ""), f.get("dest", "")
        if not re.fullmatch(r"deploy/[A-Za-z0-9_./-]+", src) or ".." in src.split("/"):
            raise DeployError("manifest entry %d: bad src %r" % (i, src))
        m = re.fullmatch(r"\$\{(UNITS|TIMERS|APP|TOOL)\}/([A-Za-z0-9_.@/-]+)", dest)
        if not m or ".." in dest.split("/"):
            raise DeployError("manifest entry %d: dest must start with ${UNITS}, ${TIMERS}, ${APP} or ${TOOL}, got %r" % (i, dest))
        policy = f.get("policy", "managed")
        if policy not in POLICIES:
            raise DeployError("manifest entry %d: unknown policy %r" % (i, policy))
        try:
            mode = int(f.get("mode", "0644"), 8)
        except ValueError:
            raise DeployError("manifest entry %d: bad mode" % i)
        if mode & 0o002:
            raise DeployError("manifest entry %d: world-writable mode refused" % i)
        entries.append(Entry(src, dest, f.get("group", ""), mode, policy, bool(f.get("optional")), bool(f.get("render")), env_contexts(f.get("env", []), i)))
    return entries


def variables(dirs=None, files=None):
    """The folders the manifest refers to. dirs: settings/command-line overrides, e.g. {"units_dir": "/srv/q"}."""
    home = os.path.expanduser("~")
    config = os.environ.get("XDG_CONFIG_HOME") or os.path.join(home, ".config")
    v = {"CONFIG": config, "HOME": home,
         "UNITS": os.path.join(config, "containers", "systemd"), "TIMERS": os.path.join(config, "systemd", "user"),
         "APP": os.path.join(config, "wyt"), "TOOL": os.path.join(home, ".local", "bin"), "CLIENT": os.path.join(home, "wyt", "client")}
    for key, name in DIR_KEYS.items():
        val = (dirs or {}).get(key)
        if val:
            val = os.path.expanduser(str(val))
            if not os.path.isabs(val) or re.search(r"[\s:,%\"']", val) or ".." in val.split(os.sep):
                raise DeployError("%s must be an absolute path without spaces, : , %% or quotes: %r" % (key, val))
            v[name] = val.rstrip("/") or "/"
    v["ENV_FILES"] = dict(files or SINGLE_FILES)
    return v


PIN = re.compile(rb"^(Image=ghcr\.io/[A-Za-z0-9_./-]+/wasted-youth-tracker):latest[ \t]*$", re.M)


def pin_image(data, ref):
    """`Image=ghcr.io/<owner>/wasted-youth-tracker:latest` becomes `:X.Y.Z` for a release `vX.Y.Z`, so
    the units run exactly the version that was deployed (and `podman pull` of that tag is what they
    start). Quadlet does not expand variables in Image=, so the tag is written into the unit. Any
    other ref (a branch) and any other image line is left as it is."""
    m = re.fullmatch(r"v(\d+\.\d+\.\d+)", ref or "")
    if not m:
        return data
    return PIN.sub(lambda g: g.group(1) + b":" + m.group(1).encode(), data)


def render(entry, data, vars_, ref=None):
    """Units keep their systemd specifiers (%E, %h) exactly as in the repository. The only change is
    the EnvironmentFile= line, which becomes one line per settings file the unit reads. No `-` prefix:
    that is systemd's [Service] syntax, Quadlet hands the [Container] value to `podman --env-file`
    as a path, so every listed file has to exist (env_entries creates the missing ones, empty)."""
    if entry.dest.endswith(".container"):
        data = pin_image(data, ref)
    if not entry.render:
        return data
    if entry.env:
        names = []
        for c in entry.env:
            if vars_["ENV_FILES"][c] not in names:
                names.append(vars_["ENV_FILES"][c])
        lines = b"".join(b"EnvironmentFile=%%E/wyt/%s\n" % n.encode() for n in names)
        data = data.replace(b"EnvironmentFile=%E/wyt/wyt.env\n", lines)
    return data


def expand(dest, vars_):
    return Path(re.sub(r"\$\{(\w+)\}", lambda m: vars_[m.group(1)], dest))


# --- plan -------------------------------------------------------------------------------------

@dataclass
class Item:
    entry: Entry
    path: Path
    content: bytes
    action: str          # new | update | conflict | same | keep
    selected: bool = False
    note: str = ""


def sha(data):
    return hashlib.sha256(data).hexdigest()


def local_entries(settings, entries):
    """Drop-ins generated from deploy.json: `requires_mounts_for` (a list of absolute paths, one
    drop-in per unit) and `overrides` ({"wyt-web.container": {"Container": ["Label=x"]}}).
    Returns (entries, contents) to add to the plan. Existing drop-ins of yours are never touched."""
    mounts = settings.get("requires_mounts_for") or []
    overrides = settings.get("overrides") or {}
    if not isinstance(mounts, list) or not isinstance(overrides, dict):
        raise DeployError("requires_mounts_for must be a list and overrides an object")
    for m in mounts:
        if not isinstance(m, str) or not os.path.isabs(m) or re.search(r"[\s%]", m) or ".." in m.split("/"):
            raise DeployError("requires_mounts_for: absolute paths without spaces or %%, got %r" % (m,))
    quadlet = re.compile(r"[A-Za-z0-9_.@-]+\.(container|volume|network)")
    base = {}
    for e in entries:
        m = re.fullmatch(r"\$\{UNITS\}/(%s)" % quadlet.pattern, e.dest)
        if m:
            base[m.group(1)] = e
    out, contents = [], {}

    def add(unit, fname, body, optional):
        dest = "${UNITS}/%s.d/%s" % (unit, fname)
        src = "generated:" + dest
        out.append(Entry(src, dest, "local", 0o644, "managed", optional))
        contents[src] = body.encode()

    note = "# Generated by wyt-deploy from %s in deploy.json. Change the setting, not this file.\n"
    if mounts:
        body = note % "requires_mounts_for" + "[Unit]\nRequiresMountsFor=%s\n" % " ".join(mounts)
        for unit, e in sorted(base.items()):
            add(unit, "10-wyt-mounts.conf", body, e.optional)
    for unit, sections in sorted(overrides.items()):
        if not quadlet.fullmatch(unit) or not isinstance(sections, dict):
            raise DeployError("overrides: %r is not a unit like wyt-web.container with sections" % (unit,))
        body = note % "overrides"
        for section, lines in sections.items():
            if not re.fullmatch(r"[A-Za-z]+", section) or not isinstance(lines, list) or not lines:
                raise DeployError("overrides %s: section %r needs a list of Key=Value lines" % (unit, section))
            body += "[%s]\n" % section
            for ln in lines:
                if not isinstance(ln, str) or "\n" in ln or "\r" in ln or not re.fullmatch(r"[A-Za-z][A-Za-z0-9]*=.*", ln):
                    raise DeployError("overrides %s: %r is not one Key=Value line" % (unit, ln))
                body += ln + "\n"
        add(unit, "50-local.conf", body, unit in base and base[unit].optional)
    return out, contents


def env_entries(entries, vars_):
    """Empty settings files for the contexts the units read (email.env, ntfy.env, ...): a unit lists
    every file it reads and Quadlet cannot skip a missing one, so each must exist. Create-only: a
    file that is there is never touched. Returns (entries, contents) like local_entries."""
    have = {Path(e.dest).name for e in entries}
    out, contents = [], {}
    for e in entries:
        for c in e.env:
            name = vars_["ENV_FILES"][c]
            src = "generated:env:" + name
            if name in have or src in contents:
                continue
            out.append(Entry(src, "${APP}/" + name, "config", 0o640, "create-only", False))
            contents[src] = ("# Settings of the %s part of Wasted Youth Tracker (KEY=value per line), read by the units that need it.\n" % c).encode()
    return out, contents


def make_plan(entries, contents, state, vars_, ref=None):
    """contents: src -> bytes from the archive. state: dest -> sha256 of what we installed last."""
    items = []
    for e in entries:
        if e.src not in contents:
            raise DeployError("%s is listed in the manifest but not in this version" % e.src)
        path, data = expand(e.dest, vars_), render(e, contents[e.src], vars_, ref)
        if not path.exists():
            action, note = "new", ""
        else:
            try:
                local = path.read_bytes()
            except OSError as err:
                raise DeployError("cannot read %s: %s" % (path, err.strerror))
            if e.policy == "create-only":
                action, note = "keep", "yours, never overwritten"
            elif local == data:
                action, note = "same", ""
            elif state.get(str(path)) == sha(local):
                action, note = "update", "repository changed"
            else:
                action, note = "conflict", "edited here (or unknown): review the diff"
        selected = action in ("new", "update") and not e.optional
        items.append(Item(e, path, data, action, selected, note))
    return items


def found_dropins(items):
    """Drop-ins you made yourself: *.conf in <unit>.d (and <unit-name>.service.d for a Quadlet unit)
    next to every unit and timer of the plan, that the plan does not manage. They are listed as
    'keep' (group yours) so you can see them and read them (d); they are never written."""
    planned = {it.path for it in items}
    seen, out = set(), []
    for it in list(items):
        name = it.path.name
        if it.entry.group == "local" or not re.fullmatch(r"[A-Za-z0-9_.@-]+\.(container|volume|network|timer|service)", name):
            continue
        stem = name.rsplit(".", 1)[0]
        dirs = [it.path.with_name(name + ".d")]
        if name.rsplit(".", 1)[1] in ("container", "volume", "network"):
            dirs.append(it.path.with_name(stem + ".service.d"))
        for d in dirs:
            try:
                files = sorted(d.glob("*.conf"))
            except OSError:
                continue
            for f in files:
                if f in planned or f in seen or not f.is_file():
                    continue
                try:
                    data = f.read_bytes()
                except OSError:
                    continue
                seen.add(f)
                out.append(Item(Entry("found:%s" % f, str(f), "yours", 0o644, "create-only", False), f, data, "keep", False, "your own drop-in, never touched"))
    return out


def diff_text(item):
    try:
        old = item.path.read_text(encoding="utf-8", errors="replace").splitlines(keepends=True)
    except OSError:
        old = []
    new = item.content.decode("utf-8", errors="replace").splitlines(keepends=True)
    return "".join(difflib.unified_diff(old, new, "installed: %s" % item.path, "repository: %s" % item.entry.src)) or "(identical)\n"


def apply_items(items, state, now=None):
    """Writes the selected items. Returns [(item, backup_path or None)]. Mutates state."""
    stamp = time.strftime("%Y%m%d%H%M%S", time.localtime(now))
    done = []
    for it in items:
        if not it.selected or it.action in ("keep", "same"):
            if it.action == "same":
                state[str(it.path)] = sha(it.content)
            continue
        backup = None
        it.path.parent.mkdir(parents=True, exist_ok=True)
        if it.path.exists():
            backup = it.path.with_name(it.path.name + ".bak-" + stamp)
            shutil.copy2(it.path, backup)
        tmp = it.path.with_name("." + it.path.name + ".part")
        tmp.write_bytes(it.content)
        os.chmod(tmp, it.entry.mode)
        os.replace(tmp, it.path)
        state[str(it.path)] = sha(it.content)
        done.append((it, backup))
    return done


def load_state(path):
    try:
        return json.loads(Path(path).read_text()).get("files", {})
    except (OSError, ValueError):
        return {}


def save_state(path, ref, files):
    p = Path(path)
    p.parent.mkdir(parents=True, exist_ok=True)
    p.write_text(json.dumps({"ref": ref, "files": files}, indent=1, sort_keys=True))


# --- GitHub -----------------------------------------------------------------------------------

class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


class GitHub:
    def __init__(self, repo, token):
        if not re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", repo):
            raise DeployError("repo must be owner/name")
        self.repo, self.token = repo, token

    def _req(self, path, accept):
        h = {"Accept": accept, "X-GitHub-Api-Version": "2022-11-28", "User-Agent": "wyt-deploy"}
        if self.token:
            h["Authorization"] = "Bearer " + self.token
        return urllib.request.Request(API + path, headers=h)

    def _open(self, req, opener=None, timeout=60):
        try:
            return (opener or urllib.request.build_opener()).open(req, timeout=timeout)
        except urllib.error.HTTPError as e:
            if e.code in (301, 302, 303, 307, 308):
                raise
            hint = " (token missing, expired or without access to this repository?)" if e.code in (401, 403, 404) else ""
            raise DeployError("GitHub answered %d%s" % (e.code, hint))
        except OSError as e:
            raise DeployError("cannot reach GitHub: %s" % e)

    def releases(self, n=10):
        """Release tags, newest first. GitHub's list endpoint can lag behind (a release that exists and
        is answered by /releases/latest was missing from the list for minutes), so the latest release is
        asked for separately and put first."""
        with self._open(self._req("/repos/%s/releases?per_page=%d" % (self.repo, n), "application/vnd.github+json")) as r:
            tags = [x["tag_name"] for x in json.load(r) if not x.get("draft")]
        try:
            with self._open(self._req("/repos/%s/releases/latest" % self.repo, "application/vnd.github+json")) as r:
                latest = json.load(r).get("tag_name")
        except DeployError:
            latest = None  # no release yet (404): the list is all there is
        if isinstance(latest, str) and latest:
            tags = [latest] + [t for t in tags if t != latest]
        return tags

    def notes(self, ref):
        """The text of a release; a branch or other ref has none."""
        if not re.fullmatch(r"v\d+\.\d+\.\d+", ref or ""):
            return ""
        with self._open(self._req("/repos/%s/releases/tags/%s" % (self.repo, ref), "application/vnd.github+json")) as r:
            return json.load(r).get("body") or ""

    def tarball(self, ref):
        if not re.fullmatch(r"[A-Za-z0-9_./-]{1,100}", ref):
            raise DeployError("bad ref %r" % ref)
        req = self._req("/repos/%s/tarball/%s" % (self.repo, ref), "application/vnd.github+json")
        try:
            resp = self._open(req, urllib.request.build_opener(NoRedirect), 120)
        except urllib.error.HTTPError as e:  # redirect to the signed download host: no Authorization there
            loc = e.headers.get("Location")
            if not loc:
                raise DeployError("unexpected redirect from GitHub")
            resp = self._open(urllib.request.Request(loc, headers={"User-Agent": "wyt-deploy"}), timeout=300)
        with resp:
            return resp.read()


def read_archive(blob, wanted):
    """Reads only the wanted repository paths out of a GitHub tarball. Nothing is extracted to disk."""
    found = {}
    try:
        with tarfile.open(fileobj=io.BytesIO(blob), mode="r:gz") as tar:
            for m in tar.getmembers():
                if not m.isfile():
                    continue
                rel = m.name.split("/", 1)[1] if "/" in m.name else ""
                if rel in wanted:
                    found[rel] = tar.extractfile(m).read()
    except (tarfile.TarError, OSError, EOFError) as e:
        raise DeployError("cannot read the downloaded archive: %s" % e)
    return found


def fetch(gh, ref):
    blob = gh.tarball(ref)
    manifest = read_archive(blob, {"deploy/manifest.json"}).get("deploy/manifest.json")
    if manifest is None:
        raise DeployError("%s has no deploy/manifest.json" % ref)
    entries = parse_manifest(manifest)
    contents = read_archive(blob, {e.src for e in entries})
    return entries, contents


# --- settings and token -------------------------------------------------------------------------

def load_settings(path):
    try:
        return json.loads(Path(path).expanduser().read_text())
    except OSError:
        return {}
    except ValueError as e:
        raise DeployError("%s is not valid JSON: %s" % (path, e))


def save_settings(path, settings, dirs):
    """Writes the folder choices back, keeping every other key (repo, token_file, ref)."""
    settings.update(dirs)
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(settings, indent=1, sort_keys=True) + "\n")


def find_token(settings, interactive):
    tf = settings.get("token_file")
    if tf:
        try:
            t = Path(tf).expanduser().read_text().strip()
        except OSError as e:
            raise DeployError("cannot read token_file %s: %s" % (tf, e.strerror))
        if t:
            return t
    if os.environ.get("GITHUB_TOKEN"):
        return os.environ["GITHUB_TOKEN"].strip()
    if interactive:
        return getpass.getpass("GitHub token (empty for a public repository): ").strip()
    return ""


# --- systemd and podman helpers -------------------------------------------------------------------

def run(cmd, stdin=None, timeout=120):
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, input=stdin)
        return r.returncode, (r.stdout + r.stderr).strip()
    except (OSError, subprocess.SubprocessError) as e:
        return 1, str(e)


# --- container runtime ----------------------------------------------------------------------------

RUNTIMES = {"podman": "podman", "docker": "docker", "k8s": "kubectl"}  # name -> the program that proves it is there
SUPPORTED_RUNTIMES = ("podman",)  # the only target wyt-deploy installs for so far (Podman Quadlet units)


def detect_runtime(configured=None, which=shutil.which):
    """Which container runtime this host uses: (name, why). `configured` is the --runtime flag, the
    WYT_RUNTIME variable or the "runtime" key of deploy.json; empty or "auto" means look for
    podman, then docker, then kubectl. When nothing is found it stays podman, the supported one."""
    configured = (configured or "auto").strip().lower()
    if configured != "auto":
        if configured not in RUNTIMES:
            raise DeployError("unknown runtime %r: use one of auto, %s" % (configured, ", ".join(RUNTIMES)))
        return configured, "set by you"
    for name, program in RUNTIMES.items():
        if which(program):
            return name, "%s found" % program
    return "podman", "none of %s found, assuming podman" % ", ".join(RUNTIMES.values())


def ensure_supported(runtime):
    if runtime not in SUPPORTED_RUNTIMES:
        raise DeployError(
            "%s is not supported by wyt-deploy yet: it installs Podman Quadlet units only. "
            "The Kubernetes manifests are in deploy/k8s (kubectl apply -k). Use --runtime podman "
            "on a Podman host." % runtime)


# The units that run the application image, in start order. The jobs that run from timers (alerts,
# report, prune, fetch-client) start a new container each time, so they pick up a new image by themselves.
APP_UNITS = ("wyt-migrate", "wyt-assets", "wyt-php", "wyt-web")


def post_steps(done, items=(), pulled=False):
    """What to run after files were written (and the image pulled): [(description, command)].
    Units whose file changed are restarted; after a successful pull the application units are
    restarted too, because a running container keeps the image it started with."""
    steps = []
    if any(it.entry.dest.startswith(("${UNITS}/", "${TIMERS}/")) for it, _ in done):
        steps.append(("reload systemd", ["systemctl", "--user", "daemon-reload"]))
    names = []
    for it, _ in done:
        if re.fullmatch(r"\$\{UNITS\}/[A-Za-z0-9_.@-]+\.container", it.entry.dest) and it.path.stem not in APP_UNITS:
            names.append(it.path.stem)
    for n in APP_UNITS:
        changed = any(it.path.stem == n for it, _ in done)
        installed = any(it.path.name == n + ".container" and it.path.exists() for it in items)
        if changed or (pulled and installed):
            names.append(n)
    for n in names:
        svc = n + ".service"
        # `if`, not `&& ... || true`: a restart that fails has to be reported as failed
        steps.append(("restart %s if it runs" % svc, ["sh", "-c", "if systemctl --user is-active --quiet %s; then systemctl --user restart %s\nfi" % (svc, svc)]))
    return steps


def dir_warnings(vars_):
    """Quadlet and systemd only read fixed folders: tell the user when a chosen one will not be seen."""
    config = vars_["CONFIG"]
    std = {"UNITS": [os.path.join(config, "containers", "systemd"), os.path.join(vars_["HOME"], ".config", "containers", "systemd")],
           "TIMERS": [os.path.join(config, "systemd", "user"), os.path.join(vars_["HOME"], ".config", "systemd", "user")]}
    out = []
    for key, ok in std.items():
        if vars_[key] not in ok:
            out.append("%s folder %s is not one Quadlet/systemd reads by itself: link it into %s or the units will not load" % (key.lower(), vars_[key], ok[0]))
    # the units keep %E/wyt and %h/wyt/client, so those folders must be where the units look
    for key, spec, want in (("APP", "%E/wyt", os.path.join(config, "wyt")), ("CLIENT", "%h/wyt/client", os.path.join(vars_["HOME"], "wyt", "client"))):
        if vars_[key] != want:
            out.append("the units refer to %s (%s): link %s to %s" % (spec, want, vars_[key], want))
    return out


def podman_names():
    """Names of the running containers, for picking DB_HOST. Empty when podman is not available."""
    rc, out = run(["podman", "ps", "--format", "{{.Names}}"])
    return sorted(n for n in out.split() if re.fullmatch(r"[A-Za-z0-9_.-]+", n)) if rc == 0 else []


def images_to_pull(items, repo, ref):
    """The image(s) the units will start: the ghcr.io `Image=` lines of the planned units (so `:latest`
    is pulled when the units say `:latest`, and a pinned tag when they pin one). Without any, the
    image of the release tag."""
    found = []
    for it in items:
        if it.entry.dest.endswith(".container}") or it.path.suffix == ".container":
            for m in re.finditer(rb"^Image=(ghcr\.io/[A-Za-z0-9_./:-]+)\s*$", it.content, re.M):
                img = m.group(1).decode()
                if img not in found:
                    found.append(img)
    if found:
        return found
    one = image_for(repo, ref)
    return [one] if one else []


def installed_images(items, repo, ref):
    """The image(s) the installed units name, read from the files on disk, so a pull or restart on
    its own acts on what runs and not on what the chosen version would install. Falls back to the plan."""
    found = []
    for it in items:
        if it.path.suffix == ".container" and it.path.exists():
            for m in re.finditer(r"^Image=(ghcr\.io/[A-Za-z0-9_./:-]+)\s*$", it.path.read_text(encoding="utf-8", errors="replace"), re.M):
                if m.group(1) not in found:
                    found.append(m.group(1))
    return found or images_to_pull(items, repo, ref)


def pull_now(items, repo, ref, say=print):
    """Pull the installed image(s) without writing any file. Returns True when all pulls worked."""
    imgs = installed_images(items, repo, ref)
    if not imgs:
        say("no image to pull: no unit names one")
        return False
    ok = True
    for img in imgs:
        rc, out = run(["podman", "pull", img], timeout=900)
        say("podman pull %s: %s" % (img, "ok" if rc == 0 else "failed: " + out))
        ok = ok and rc == 0
    return ok


def restart_now(items, say=print):
    """Restart the installed application units that run, without writing any file. Returns True when all worked."""
    steps = post_steps([], items, pulled=True)
    if not steps:
        say("no application unit is installed")
        return False
    ok = True
    for desc, cmd in steps:
        rc, out = run(cmd)
        say("%s: %s" % (desc, "ok" if rc == 0 else "failed: " + out))
        ok = ok and rc == 0
    return ok


def image_for(repo, ref):
    m = re.fullmatch(r"v(\d+\.\d+\.\d+)", ref)
    if not m:
        return None
    return "ghcr.io/%s/wasted-youth-tracker:%s" % (repo.split("/")[0].lower(), m.group(1))


# --- output ---------------------------------------------------------------------------------------

MARK = {"new": "new   ", "update": "update", "conflict": "EDITED", "same": "same  ", "keep": "keep  "}


def table(items):
    out = []
    for i, it in enumerate(items, 1):
        out.append("%3d [%s] %s %-9s %s%s%s" % (
            i, "x" if it.selected else " ", MARK[it.action], it.entry.group, it.path,
            "  (optional)" if it.entry.optional else "", "  " + it.note if it.note else ""))
    return "\n".join(out)


def summary(done):
    return "\n".join("wrote %s%s" % (it.path, "  (backup %s)" % b.name if b else "") for it, b in done) or "nothing to write"


# --- wyt.env editor ---------------------------------------------------------------------------------

def _s(key, group, hint, **kw):
    return dict(kw, key=key, group=group, hint=hint)


ENV_SCHEMA = [
    _s("DB_HOST", "database", "name of the database container on the Podman network"),
    _s("DB_NAME", "database", "database name; the MySQL user needs rights on it"),
    _s("DB_USER", "database", "database user"),
    _s("DB_PASS", "database", "password: kept in a Podman secret, not in this file", secret="wyt-db-password"),
    _s("FORCE_HTTPS", "web", "true behind a TLS proxy such as Traefik", kind="bool"),
    _s("AUTH_MODE", "web", "session = parent login (/login, /setup); proxy = the proxy authenticates", kind="choice", choices=["session", "proxy"]),
    _s("SESSION_DRIVER", "web", "database keeps parents logged in across restarts", kind="choice", choices=["database", "file"]),
    _s("CLIENT_MSI_DIR", "web", "folder with the .msi inside the container (/srv/client); empty turns the download off"),
    _s("LOGIN_MAX_FAILURES", "web", "failed sign-ins before a lockout", kind="int"),
    _s("LOGIN_LOCKOUT_SECONDS", "web", "lockout length in seconds", kind="int"),
    _s("LOG_LEVEL", "logging", "log level", kind="choice", choices=["DEBUG", "INFO", "WARNING", "ERROR"]),
    _s("LOG_STDERR", "logging", "log to the journal (keep true)", kind="bool"),
    _s("LOG_DIRECTORY", "logging", "leave unset: the image root is read-only; empty turns file logs off"),
    _s("LOG_MAX_FILES", "logging", "rotated log files kept", kind="int"),
    _s("LOG_SLOW_REQUEST_MS", "logging", "log requests slower than this", kind="int"),
    _s("SMTP_HOST", "email", "SMTP server; email is on when this, MAIL_FROM and MAIL_TO are set"),
    _s("SMTP_PORT", "email", "587 starttls, 465 tls, 25 none", kind="int"),
    _s("SMTP_ENCRYPTION", "email", "starttls, tls or none", kind="choice", choices=["starttls", "tls", "none"]),
    _s("SMTP_USERNAME", "email", "SMTP user"),
    _s("SMTP_PASSWORD", "email", "password: Podman secret wyt-smtp-password + the smtp.conf drop-in", secret="wyt-smtp-password"),
    _s("MAIL_FROM", "email", "sender address"),
    _s("MAIL_TO", "email", "recipients, comma separated"),
    _s("NTFY_URL", "ntfy", "full topic URL, e.g. https://ntfy.example.internal/wyt-alerts"),
    _s("NTFY_PRIORITY", "ntfy", "default priority 1 to 5", kind="int"),
    _s("NTFY_TOKEN", "ntfy", "token for a protected topic: Podman secret wyt-ntfy-token + the ntfy.conf drop-in", secret="wyt-ntfy-token"),
    _s("GITHUB_REPO", "fetch", "owner/name, only for the wyt-fetch-client unit"),
]
ENV_BY_KEY = {e["key"]: e for e in ENV_SCHEMA}


def env_context(key):
    if key.startswith("DB_"):
        return "db"
    if key.startswith(("SMTP_", "MAIL_")):
        return "email"
    if key.startswith("NTFY_"):
        return "ntfy"
    if key == "GITHUB_REPO":
        return "fetch"
    return "app"


def env_parse(text):
    """Active KEY=VALUE lines (the last one wins), comments ignored."""
    out = {}
    for ln in text.splitlines():
        m = re.fullmatch(r"([A-Z][A-Z0-9_]*)=(.*)", ln.strip())
        if m:
            out[m.group(1)] = m.group(2)
    return out


def env_check(key, value):
    spec = ENV_BY_KEY.get(key)
    if spec is None and not re.fullmatch(r"[A-Z][A-Z0-9_]*", key):
        raise DeployError("%r is not an environment variable name" % key)
    if spec and spec.get("secret"):
        raise DeployError("%s is a secret: store it with a Podman secret (%s), not in wyt.env" % (key, spec["secret"]))
    if not isinstance(value, str) or re.search(r"[\r\n]", value):
        raise DeployError("%s: the value must be one line" % key)
    if spec:
        kind = spec.get("kind", "str")
        if value and kind == "bool" and value not in ("true", "false"):
            raise DeployError("%s must be true or false" % key)
        if value and kind == "int" and not re.fullmatch(r"\d{1,9}", value):
            raise DeployError("%s must be a whole number" % key)
        if value and kind == "choice" and value not in spec["choices"]:
            raise DeployError("%s must be one of: %s" % (key, ", ".join(spec["choices"])))


def env_set(text, key, value):
    """Sets KEY=value keeping comments and order. value None comments the line out. Returns the new text."""
    lines = text.splitlines()
    active = next((i for i, ln in enumerate(lines) if re.fullmatch(r"%s=.*" % re.escape(key), ln.strip())), None)
    commented = next((i for i, ln in enumerate(lines) if re.fullmatch(r"#\s*%s=.*" % re.escape(key), ln.strip())), None)
    if value is None:
        if active is not None:
            lines[active] = "#" + lines[active].strip()
    elif active is not None:
        lines[active] = "%s=%s" % (key, value)
    elif commented is not None:
        lines[commented] = "%s=%s" % (key, value)
    else:
        lines.append("%s=%s" % (key, value))
    return "\n".join(lines) + "\n"


def env_apply(path, changes, now=None):
    """changes: key -> value or None (unset). Validates everything first, backs the file up, writes atomically."""
    for k, v in changes.items():
        if v is not None:
            env_check(k, v)
    try:
        text = Path(path).read_text(encoding="utf-8")
    except OSError:
        raise DeployError("%s does not exist yet: apply the files first (the tool creates it from the example)" % path)
    for k, v in changes.items():
        text = env_set(text, k, v)
    p = Path(path)
    backup = p.with_name(p.name + ".bak-" + time.strftime("%Y%m%d%H%M%S", time.localtime(now)))
    shutil.copy2(p, backup)
    mode = stat.S_IMODE(p.stat().st_mode)
    tmp = p.with_name("." + p.name + ".part")
    tmp.write_text(text, encoding="utf-8")
    os.chmod(tmp, mode)
    os.replace(tmp, p)
    return backup


def parse_set(pairs):
    out = {}
    for pair in pairs or []:
        if "=" not in pair:
            raise DeployError("--set wants KEY=VALUE, got %r" % pair)
        k, v = pair.split("=", 1)
        out[k.strip()] = v if v != "" else None
    return out


def env_remove(text, key):
    kept = [ln for ln in text.splitlines() if not re.fullmatch(r"%s=.*" % re.escape(key), ln.strip())]
    return "\n".join(kept) + "\n"


def env_path(vars_, key):
    return Path(vars_["APP"]) / vars_["ENV_FILES"][env_context(key)]


def env_read(vars_):
    """key -> (value, path) over every context file that exists."""
    out = {}
    for name in dict.fromkeys(vars_["ENV_FILES"].values()):
        path = Path(vars_["APP"]) / name
        try:
            for k, v in env_parse(path.read_text(encoding="utf-8")).items():
                out[k] = (v, path)
        except OSError:
            pass
    return out


def env_apply_multi(vars_, changes, now=None):
    """Each key goes to the file of its context; missing files are created (0640). Returns [(path, backup|None)]."""
    for k, v in changes.items():
        if v is not None:
            env_check(k, v)
    by_file = {}
    for k, v in changes.items():
        by_file.setdefault(env_path(vars_, k), {})[k] = v
    done = []
    for path, ch in by_file.items():
        if not path.exists():
            if all(v is None for v in ch.values()):
                continue
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("# Wasted Youth Tracker settings, kept with wyt-deploy; edit freely.\n", encoding="utf-8")
            os.chmod(path, 0o640)
            done.append((path, None))
            env_apply_in_place(path, ch, now, backup=False)
        else:
            done.append((path, env_apply(path, ch, now)))
    return done


def env_apply_in_place(path, changes, now, backup=True):
    text = path.read_text(encoding="utf-8")
    for k, v in changes.items():
        text = env_set(text, k, v)
    path.write_text(text, encoding="utf-8")


def relocate_env(old_vars, new_vars, now=None):
    """Moves every known, non-secret setting to the file new_vars says for its context.
    Returns [(key, from_path, to_path)]. One write and one backup per file; other lines stay."""
    moves = []
    for k, (v, old_path) in env_read(old_vars).items():
        spec = ENV_BY_KEY.get(k)
        if spec is None or spec.get("secret"):
            continue
        new_path = env_path(new_vars, k)
        if new_path != old_path:
            moves.append((k, v, old_path, new_path))
    if not moves:
        return []
    env_apply_multi(new_vars, {k: v for k, v, _, _ in moves}, now)  # backs up files that existed
    stamp = time.strftime("%Y%m%d%H%M%S", time.localtime(now))
    by_old = {}
    for k, _, old_path, _ in moves:
        by_old.setdefault(old_path, []).append(k)
    for old_path, keys in by_old.items():
        backup = old_path.with_name(old_path.name + ".bak-" + stamp)
        if not backup.exists():
            shutil.copy2(old_path, backup)
        text = old_path.read_text(encoding="utf-8")
        for k in keys:
            text = env_remove(text, k)
        old_path.write_text(text, encoding="utf-8")
    return [(k, o, n) for k, _, o, n in moves]


def split_env(vars_, now=None):
    """Moves everything out of the single wyt.env into the files vars_['ENV_FILES'] names."""
    old = dict(vars_, ENV_FILES=SINGLE_FILES)
    if not env_read(old):
        raise DeployError("%s has no settings yet" % (Path(vars_["APP"]) / SINGLE_FILES["app"]))
    return relocate_env(old, vars_, now)


def create_secret(name, value):
    run(["podman", "secret", "rm", name])
    rc, out = run(["podman", "secret", "create", name, "-"], stdin=value)
    if rc != 0:
        raise DeployError("podman secret create failed: %s" % out.replace(value, "***") if value else out)


# --- your own edits of a unit -> overrides ---------------------------------------------------------

LIST_KEYS = {"Label", "Volume", "Environment", "EnvironmentFile", "PublishPort", "Secret", "Tmpfs", "Network", "AddCapability",
             "DropCapability", "Mount", "Exec", "PodmanArgs", "Annotation", "Sysctl", "AddDevice", "Ulimit", "Mask", "Unmask"}


def parse_unit(text):
    """[(section, 'Key=Value')] in file order; comments, blank lines and section headers are dropped."""
    out, section = [], ""
    for raw in text.splitlines():
        ln = raw.strip()
        m = re.fullmatch(r"\[([A-Za-z]+)\]", ln)
        if m:
            section = m.group(1)
        elif ln and not ln.startswith(("#", ";")) and re.fullmatch(r"[A-Za-z][A-Za-z0-9]*=.*", ln):
            out.append((section, ln))
    return out


def adopt_diff(local_text, repo_text):
    """What you changed in a unit: (keep, lost). keep: [(section, line, note)] a drop-in can express;
    lost: [(section, line)] repository lines you removed that a drop-in cannot take away again."""
    local, repo = parse_unit(local_text), parse_unit(repo_text)
    rset, lset = set(repo), set(local)
    keep, lost = [], [x for x in repo if x not in lset]
    for sec, ln in local:
        if (sec, ln) in rset:
            continue
        key = ln.split("=", 1)[0]
        old = [r for s2, r in lost if s2 == sec and r.split("=", 1)[0] == key]
        if key in LIST_KEYS:
            note = "added next to the repository's %s line(s)" % key if any(s2 == sec and r.startswith(key + "=") for s2, r in repo) else "added"
        elif old:
            note = "replaces %s" % old[0]
        else:
            note = "added"
        keep.append((sec, ln, note))
    lost = [(s2, r) for s2, r in lost if not any(s2 == k[0] and r.split("=", 1)[0] == k[1].split("=", 1)[0] and r.split("=", 1)[0] not in LIST_KEYS for k in keep)]
    return keep, lost


def pick_lines(keep, answer):
    """The lines chosen by an answer: '' or 'all' = every line, 'none' = no line, '1,3' or '1 3' = those numbers."""
    a = answer.strip().lower()
    if a in ("", "all", "a"):
        return list(keep)
    if a in ("none", "n", "0"):
        return []
    try:
        nums = {int(x) for x in re.split(r"[ ,]+", a) if x}
    except ValueError:
        raise DeployError("answer all, none or line numbers like 1,3")
    if not nums or any(n < 1 or n > len(keep) for n in nums):
        raise DeployError("line numbers go from 1 to %d" % len(keep))
    return [x for n, x in enumerate(keep, 1) if n in nums]


def merge_overrides(overrides, unit, keep):
    out = {u: {sec: list(lines) for sec, lines in secs.items()} for u, secs in (overrides or {}).items()}
    for sec, ln, _ in keep:
        lines = out.setdefault(unit, {}).setdefault(sec, [])
        if ln not in lines:
            lines.append(ln)
    return out


def adopt_report(unit, keep, lost):
    out = ["Your edits in %s that become override lines (a drop-in, kept across updates):" % unit, ""]
    out += ["  %d. [%s] %s    (%s)" % (n, sec, ln, note) for n, (sec, ln, note) in enumerate(keep, 1)] or ["  (none)"]
    if lost:
        out += ["", "Repository lines you removed or replaced (a drop-in cannot remove them; for list settings the repository's",
                "line stays and yours is added, so check the result):"] + ["  [%s] %s" % x for x in lost]
    out += ["", "After saving, the file is replaced by the repository version (a backup .bak-<time> stays next to it)", "and the override lines are written to <unit>.d/50-local.conf."]
    return "\n".join(out)


# --- plain mode -------------------------------------------------------------------------------------

def plain(items, state, state_file, ref, gh, args):
    print("version %s\n%s" % (ref, table(items)))
    if args.plan:
        return 0
    if not args.yes:
        ans = input("\nApply the selected files? [y/N, or numbers to toggle, e.g. 3 5] ").strip().lower()
        while re.fullmatch(r"[\d ]+", ans or "x"):
            for n in ans.split():
                if 1 <= int(n) <= len(items) and items[int(n) - 1].action != "keep":
                    items[int(n) - 1].selected = not items[int(n) - 1].selected
            print(table(items))
            ans = input("Apply? [y/N, or more numbers] ").strip().lower()
        if ans != "y":
            print("nothing changed")
            return 0
    done = apply_items(items, state)
    save_state(state_file, ref, state)
    print(summary(done))
    # pull first: a restart before the pull would start the old image again
    imgs = images_to_pull(items, gh.repo, ref)
    pulled = False
    if imgs and (args.yes or input("Pull %s now, before the units restart? [y/N] " % ", ".join(imgs)).strip().lower() == "y"):
        pulled = True
        for img in imgs:
            rc, out = run(["podman", "pull", img], timeout=900)
            print("podman pull %s: %s" % (img, "ok" if rc == 0 else "failed: " + out))
            pulled = pulled and rc == 0
    for desc, cmd in post_steps(done, items, pulled):
        rc, out = run(cmd)
        print("%s: %s" % (desc, "ok" if rc == 0 else "failed: " + out))
    return 0


# --- what the screen shows -------------------------------------------------------------------------

MAIN_KEYS = "Space select  d diff  Enter apply  . all files  ? help  q quit"
CONFIRM_KEYS = "y apply  p pull  r restart  f client  i release notes  q back"
HELP = """Files
  up/down, PgUp/PgDn, Home/End   move
  Space     select or unselect the file
  a         select the safe ones (new, updated, installed optional units)
  n         select none
  .         show or hide the files that need nothing (same, keep)
  d         diff full screen        [ ]   scroll the diff beside the list
  m         keep my edits of a unit as override lines
  Enter     review what will happen, then apply

Windows client
  When the latest release is newer than the installer in the client folder and wyt-fetch-client is
  installed, the screen says so, and Enter offers to fetch it (f on the review screen).

Version
  v         pick another release or a branch
  i         release notes of the chosen version

Settings
  e         settings files (wyt.env and friends)
  p         folders
  l         required mounts and unit override lines

Without writing files
  u         pull the image the installed units name
  r         restart the application units

  q         quit (Esc cancels a menu or a text prompt)

States: new, update (the repository changed), EDITED (you changed it: not selected),
same, keep (yours, never overwritten)."""


def ui_selected(it):
    """What the screen preselects: like --yes, plus updates of the optional files you installed."""
    return it.action == "update" or (it.action == "new" and not it.entry.optional)


def visible_items(items, show_all):
    return [it for it in items if show_all or it.action not in ("same", "keep")]


def grouped_rows(items, vars_):
    """[("folder", path, None) | ("item", name, item)]: names short enough to read, folders as headers."""
    roots = sorted((vars_[k] for k in ("UNITS", "TIMERS", "APP", "TOOL")), key=len, reverse=True)
    groups = {}
    for it in items:
        path = str(it.path)
        root = next((r for r in roots if path.startswith(r.rstrip(os.sep) + os.sep)), str(it.path.parent))
        groups.setdefault(root, []).append((os.path.relpath(path, root), it))
    rows = []
    for root, members in groups.items():
        rows.append(("folder", root, None))
        rows += [("item", name, it) for name, it in members]
    return rows


def installed_versions(items):
    """The application image tags the unit files on disk name (more than one: a unit was left behind)."""
    found = set()
    for it in items:
        if it.path.suffix != ".container" or not it.path.exists():
            continue
        text = it.path.read_text(encoding="utf-8", errors="replace")
        found.update(re.findall(r"^Image=ghcr\.io/[A-Za-z0-9_./-]+/wasted-youth-tracker:([A-Za-z0-9_.-]+)\s*$", text, re.M))
    return sorted(found)


def pending_count(items):
    """Files that differ from the chosen version (optional ones you never installed do not count)."""
    return sum(1 for it in items if it.action in ("update", "conflict") or (it.action == "new" and not it.entry.optional))


CLIENT_UNIT = "wyt-fetch-client"
CLIENT_MSI = re.compile(r"^wasted-youth-tracker[A-Za-z0-9_.-]*-(\d+\.\d+\.\d+)\.msi$")


def version_key(version):
    return tuple(int(n) for n in version.split("."))


def client_version(vars_):
    """The newest installer version in the client folder, or None."""
    try:
        names = os.listdir(vars_["CLIENT"])
    except OSError:
        return None
    found = [m.group(1) for m in map(CLIENT_MSI.match, names) if m]
    return max(found, key=version_key) if found else None


def client_update(items, vars_, releases):
    """(version in the folder or None, version of the latest release) when wyt-fetch-client has something
    to fetch. None when it is up to date, or when the optional unit is neither installed nor selected."""
    unit = CLIENT_UNIT + ".container"
    if not (Path(vars_["UNITS"], unit).exists() or any(it.path.name == unit for it in to_write(items))):
        return None
    want = next((t[1:] for t in releases if re.fullmatch(r"v\d+\.\d+\.\d+", t)), None)  # newest first
    have = client_version(vars_)
    if want is None or (have is not None and version_key(have) >= version_key(want)):
        return None
    return have, want


def header_text(repo, items, ref, client=None):
    have = installed_versions(items)
    pending = pending_count(items)
    return "wyt-deploy  installed %s  target %s  %s  %d selected  %s%s" % (
        ", ".join(have) or "none", ref, "%d to review" % pending if pending else "up to date",
        sum(1 for it in items if it.selected),
        "client %s -> %s  " % (client[0] or "none", client[1]) if client else "", repo)


def to_write(items):
    return [it for it in items if it.selected and it.action not in ("keep", "same")]


def apply_summary(items, repo, ref, pull, restart, client=None, fetch=False):
    """The lines of the confirmation screen: everything that is about to happen."""
    files = to_write(items)
    out = ["Write %d file(s), keeping a backup of each replaced one:" % len(files) if files else "No file is written."]
    out += ["  %s %s%s" % (MARK[it.action], it.path, "   replaces your edits" if it.action == "conflict" else "") for it in files]
    imgs = images_to_pull(items, repo, ref)
    if imgs:
        out += ["", "[%s] p  pull %s" % ("x" if pull else " ", ", ".join(imgs))]
    steps = post_steps([(it, None) for it in files], items, pulled=pull and bool(imgs))
    names = [m.group(1) for d, _ in steps for m in [re.match(r"restart (\S+)\.service", d)] if m]
    out.append("[%s] r  restart what is running: %s" % ("x" if restart else " ", ", ".join(names) or "nothing to restart"))
    if client:
        out.append("[%s] f  fetch the Windows client %s (the client folder has %s)" % ("x" if fetch else " ", client[1], client[0] or "none"))
    return out


def run_apply(items, state, state_file, ref, repo, pull, restart, say, fetch=False):
    """Write, reload systemd, pull, restart, reporting each step through say(). After a failed pull
    nothing is restarted: the running containers keep serving. The client installer is fetched last.
    Returns True when everything worked."""
    done = apply_items(items, state)
    if done:  # fetching the client alone installs no version
        save_state(state_file, ref, state)
    for line in summary(done).splitlines():
        say(line)
    ok, pulled = True, False
    imgs = images_to_pull(items, repo, ref) if pull else []
    for img in imgs:
        say("pulling %s (this can take minutes)..." % img)
        rc, out = run(["podman", "pull", img], timeout=900)
        say("  ok" if rc == 0 else "  failed: " + out)
        ok = ok and rc == 0
    pulled = bool(imgs) and ok
    for desc, cmd in post_steps(done, items, pulled):
        if desc.startswith("restart "):
            if not restart:
                continue
            if not ok:
                say("%s: skipped, an earlier step failed" % desc)
                continue
        say("%s..." % desc)
        rc, out = run(cmd)
        say("  ok" if rc == 0 else "  failed: " + out)
        ok = ok and rc == 0
    if fetch and not ok:
        say("fetch the Windows client: skipped, an earlier step failed")
    elif fetch:
        ok = fetch_client(say)
    say("done" if ok else "finished with errors")
    return ok


def fetch_client(say):
    """Runs wyt-fetch-client once (a oneshot: start waits for it) and shows what it logged."""
    say("fetching the Windows client...")
    rc, out = run(["systemctl", "--user", "start", CLIENT_UNIT + ".service"], timeout=900)
    say("  ok" if rc == 0 else "  failed: " + out)
    _, log = run(["journalctl", "--user", "-u", CLIENT_UNIT + ".service", "-n", "20", "--no-pager", "-o", "cat"])
    for line in [ln for ln in log.splitlines() if ln.startswith("fetch-client: ")][-3:]:
        say("  " + line)
    return rc == 0


def wrap_lines(lines, width):
    """Long lines continue below, indented, so nothing is cut off at the edge of the screen."""
    return [part for ln in lines for piece in (ln.splitlines() or [""])
            for part in (textwrap.wrap(piece, max(20, width), subsequent_indent="      ", break_on_hyphens=False, replace_whitespace=False) or [""])]


def notes_lines(text, width):
    """Release notes wrapped for the screen, without control characters."""
    out = []
    for line in text.replace("\r", "").split("\n"):
        line = "".join(c for c in line.expandtabs() if c.isprintable())
        indent = " " * (len(line) - len(line.lstrip(" -*")))
        out += textwrap.wrap(line, max(20, width), subsequent_indent=indent) or [""]
    return out


# --- curses UI --------------------------------------------------------------------------------------

def tui(items, state, state_file, ref, gh, releases, reload_fn, ctx, repath_fn, envmap_fn):
    """Returns None when you leave without applying, else (what happened as lines, all went well)."""
    import curses

    def main(scr):
        curses.curs_set(0)
        if hasattr(curses, "set_escdelay"):
            curses.set_escdelay(25)  # Esc cancels at once instead of after a second
        curses.use_default_colors()
        for i, c in enumerate((curses.COLOR_GREEN, curses.COLOR_YELLOW, curses.COLOR_RED, curses.COLOR_CYAN), 1):
            curses.init_pair(i, c, -1)
        curses.init_pair(5, curses.COLOR_WHITE, curses.COLOR_BLUE)
        bar_attr = curses.color_pair(5) | curses.A_BOLD
        colour = {"new": 1, "update": 2, "conflict": 3, "same": 0, "keep": 4}

        def bar(y, text):
            """A full-width line with a background colour (header and status bars)."""
            h, w = scr.getmaxyx()
            scr.addnstr(y, 0, text.ljust(w - 1)[:w - 1], w - 1, bar_attr)

        def footer(help_text, message):
            """Key help on the last line (always), a one-key-press message on the line above."""
            h, w = scr.getmaxyx()
            if message:
                scr.addnstr(h - 2, 0, message[:w - 1], w - 1, curses.color_pair(2) | curses.A_BOLD)
            bar(h - 1, help_text)

        def diff_attr(ln):
            if ln.startswith("@@"):
                return curses.color_pair(4)
            if ln.startswith("+") and not ln.startswith("+++"):
                return curses.color_pair(1)
            if ln.startswith("-") and not ln.startswith("---"):
                return curses.color_pair(3)
            return curses.A_DIM if ln.startswith(("+++", "---")) else 0

        def read_line(prompt, limit, hidden=False):
            """Text typed on the last line. Esc gives an empty answer, which every caller treats as cancel."""
            typed = []
            curses.curs_set(1)
            try:
                while True:
                    h, w = scr.getmaxyx()
                    shown = "" if hidden else "".join(typed)
                    room = max(0, w - 2 - len(prompt))
                    bar(h - 1, prompt + shown[max(0, len(shown) - room):])
                    scr.move(h - 1, min(len(prompt) + min(len(shown), room), w - 2))
                    k = scr.get_wch()
                    if k in ("\n", "\r", curses.KEY_ENTER):
                        return "".join(typed)
                    if k == "\x1b":
                        return ""
                    if k in ("\x7f", "\b", curses.KEY_BACKSPACE):
                        del typed[-1:]
                    elif isinstance(k, str) and k.isprintable() and len(typed) < limit:
                        typed.append(k)
            finally:
                curses.curs_set(0)

        def ask(prompt):
            return read_line(prompt, 200).strip()

        def ask_secret(prompt):
            return read_line(prompt, 200, hidden=True)

        def choose(options, title, start=0):
            i, top = min(max(start, 0), len(options) - 1), 0
            while True:
                h, w = scr.getmaxyx()
                rows = max(1, h - 2)
                top = min(top, i)
                if i >= top + rows:
                    top = i - rows + 1
                scr.erase()
                bar(0, title)
                bar(h - 1, "up/down, Enter picks, q cancels")
                for r, o in enumerate(options[top:top + rows]):
                    scr.addnstr(1 + r, 2, o, max(1, w - 3), curses.A_REVERSE if top + r == i else 0)
                k = scr.getch()
                if k in (curses.KEY_UP, ord("k")):
                    i = max(0, i - 1)
                elif k in (curses.KEY_DOWN, ord("j")):
                    i = min(len(options) - 1, i + 1)
                elif k in (10, 13):
                    return options[i]
                elif k in (ord("q"), 27):
                    return None

        def browse(start, title):
            """Pick a folder: Enter opens, Backspace goes up, s chooses the folder shown, m makes one."""
            path = Path(start).expanduser()
            while not path.is_dir() and path != path.parent:
                path = path.parent
            hidden, i, top = False, 0, 0
            help_text = "Enter open  Bksp up  s choose  m new  / type path  . hidden  q cancel"
            msg = ""
            while True:
                h, w = scr.getmaxyx()
                try:
                    subs = sorted(c.name for c in path.iterdir() if c.is_dir() and (hidden or not c.name.startswith(".")))
                except OSError as err:
                    subs, msg = [], "cannot read %s: %s" % (path, err.strerror)
                names = ([".."] if path.parent != path else []) + subs
                i = max(0, min(i, len(names) - 1))
                rows = max(1, h - 4)
                top = min(top, i)
                if i >= top + rows:
                    top = i - rows + 1
                scr.erase()
                bar(0, title)
                scr.addnstr(1, 0, str(path), w - 1, curses.A_BOLD)
                for r, n in enumerate(names[top:top + rows]):
                    scr.addnstr(2 + r, 2, n + ("" if n == ".." else "/"), w - 3, curses.A_REVERSE if top + r == i else 0)
                if not names:
                    scr.addnstr(2, 2, "(no sub-folders)", w - 3, curses.A_DIM)
                footer(help_text, msg)
                msg = ""
                k = scr.getch()
                if k in (ord("q"), 27):
                    return None
                if k in (curses.KEY_UP, ord("k")):
                    i -= 1
                elif k in (curses.KEY_DOWN, ord("j")):
                    i += 1
                elif k == curses.KEY_NPAGE:
                    i += rows
                elif k == curses.KEY_PPAGE:
                    i -= rows
                elif k == curses.KEY_HOME:
                    i = 0
                elif k == curses.KEY_END:
                    i = len(names) - 1
                elif k in (curses.KEY_BACKSPACE, 127, 8, curses.KEY_LEFT):
                    path, i = path.parent, 0
                elif k in (10, 13, curses.KEY_RIGHT) and names:
                    path, i = (path.parent if names[i] == ".." else path / names[i]), 0
                elif k == ord("."):
                    hidden = not hidden
                elif k == ord("s"):
                    return str(path)
                elif k == ord("m"):
                    name = ask("New folder name: ")
                    if name and re.fullmatch(r"[A-Za-z0-9_.@ -]+", name) and name not in (".", ".."):
                        try:
                            (path / name).mkdir()
                            path, i = path / name, 0
                            msg = "created; s chooses it"
                        except OSError as err:
                            msg = "cannot create it: %s" % err.strerror
                    elif name:
                        msg = "a plain folder name, no slashes"
                elif k == ord("/"):
                    typed = Path(ask("Path: ")).expanduser()
                    if typed.is_dir():
                        path, i = typed, 0
                    elif str(typed) not in (".", ""):
                        msg = "%s is not a folder (m makes one in the folder you are in)" % typed

        def folders_screen():
            """The five folders as a list: Enter browses, t types, r resets one, w saves and plans again."""
            defaults = variables(None)
            current = {key: ctx["vars"][name] for key, name in DIR_KEYS.items()}
            chosen, i = dict(current), 0
            keys = list(DIR_KEYS)
            help_text = "Enter browse  t type a path  r default  w save  q back"
            msg = ""
            while True:
                h, w = scr.getmaxyx()
                scr.erase()
                bar(0, "folders  (saved in the deploy settings)")
                for r, key in enumerate(keys):
                    name = DIR_KEYS[key]
                    line = "%-40s %s%s" % (DIR_LABELS[name].split(" (")[0], chosen[key], "  *" if chosen[key] != current[key] else "")
                    scr.addnstr(1 + r, 0, line, w - 1, curses.A_REVERSE if r == i else 0)
                scr.addnstr(h - 3, 0, DIR_LABELS[DIR_KEYS[keys[i]]], w - 1, curses.A_DIM)
                footer(help_text, msg)
                msg = ""
                k = scr.getch()
                key = keys[i]
                if k in (ord("q"), 27):
                    return None, None
                if k in (curses.KEY_UP, ord("k")):
                    i = max(0, i - 1)
                elif k in (curses.KEY_DOWN, ord("j")):
                    i = min(len(keys) - 1, i + 1)
                elif k in (10, 13, curses.KEY_ENTER):
                    got = browse(chosen[key], DIR_LABELS[DIR_KEYS[key]].split(" (")[0])
                    if got:
                        chosen[key] = got
                elif k == ord("t"):
                    got = ask("%s: " % DIR_LABELS[DIR_KEYS[key]].split(" (")[0])
                    if got:
                        chosen[key] = got
                elif k == ord("r"):
                    chosen[key] = defaults[DIR_KEYS[key]]
                elif k == ord("w"):
                    try:
                        new_items = repath_fn(chosen)
                    except DeployError as err:
                        msg = str(err)
                        continue
                    return new_items, "; ".join(dir_warnings(ctx["vars"])) or "folders saved and plan updated"

        def local_screen():
            """requires_mounts_for and overrides of the deploy settings: a (mount), o (override line), x remove, w save."""
            st = ctx["settings"]
            mounts = list(st.get("requires_mounts_for") or [])
            overrides = {u: {sec: list(lines) for sec, lines in secs.items()} for u, secs in (st.get("overrides") or {}).items()}
            units = sorted({m.group(1) for it in items for m in [re.fullmatch(r"\$\{UNITS\}/([A-Za-z0-9_.@-]+\.(?:container|volume|network))", it.entry.dest)] if m})
            sections = {"container": ["Container", "Unit", "Service"], "volume": ["Volume", "Unit", "Service"], "network": ["Network", "Unit", "Service"]}
            i, top, dirty = 0, 0, False
            help_text = "a add a required mount  o add an override line  x remove  w save  q back"
            msg = ""

            def rows():
                out = [("mount", m, None, None) for m in mounts]
                for u in sorted(overrides):
                    for sec, lines in overrides[u].items():
                        out += [("override", u, sec, ln) for ln in lines]
                return out

            while True:
                h, w = scr.getmaxyx()
                lst = rows()
                i = max(0, min(i, len(lst) - 1))
                visible = max(1, h - 5)
                top = min(top, i)
                if i >= top + visible:
                    top = i - visible + 1
                scr.erase()
                bar(0, "local settings  (requires_mounts_for and overrides in the deploy settings)%s" % ("  *" if dirty else ""))
                if not lst:
                    scr.addnstr(2, 2, "nothing yet: a adds a required mount (RequiresMountsFor=), o adds a line to a unit", w - 3, curses.A_DIM)
                for r, (kind, a, sec, ln) in enumerate(lst[top:top + visible]):
                    text = "mount     %s" % a if kind == "mount" else "override  %-26s [%s] %s" % (a, sec, ln)
                    scr.addnstr(1 + r, 0, text, w - 1, curses.A_REVERSE if top + r == i else 0)
                scr.addnstr(h - 3, 0, "every unit waits for the mounts; override lines go to <unit>.d/50-local.conf", w - 1, curses.A_DIM)
                footer(help_text, msg)
                msg = ""
                k = scr.getch()
                if k in (ord("q"), 27):
                    if dirty and ask("Discard the changes? (y/N) ").lower() != "y":
                        continue
                    return None
                if k in (curses.KEY_UP, ord("k")):
                    i -= 1
                elif k in (curses.KEY_DOWN, ord("j")):
                    i += 1
                elif k == ord("a"):
                    got = browse("/mnt" if os.path.isdir("/mnt") else "/", "Required mount: the folder or disk a unit must wait for")
                    if got and got not in mounts:
                        mounts.append(got)
                        dirty, msg = True, "added %s" % got
                elif k == ord("o"):
                    unit = choose(units + ["(type a unit name)"], "Which unit gets the line?")
                    if unit == "(type a unit name)":
                        unit = ask("Unit file name (wyt-web.container): ")
                    if not unit:
                        continue
                    kinds = sections.get(unit.rsplit(".", 1)[-1], sections["container"])
                    sec = choose(kinds, "Section in %s" % unit)
                    if not sec:
                        continue
                    ln = ask("%s Key=Value: " % sec)
                    if not re.fullmatch(r"[A-Za-z][A-Za-z0-9]*=.*", ln or ""):
                        msg = "one Key=Value line, for example Label=traefik.enable=true"
                        continue
                    overrides.setdefault(unit, {}).setdefault(sec, []).append(ln)
                    dirty, msg = True, "added to %s" % unit
                elif k in (ord("x"), curses.KEY_DC) and lst:
                    kind, a, sec, ln = lst[i]
                    if kind == "mount":
                        mounts.remove(a)
                    else:
                        overrides[a][sec].remove(ln)
                        if not overrides[a][sec]:
                            del overrides[a][sec]
                        if not overrides[a]:
                            del overrides[a]
                    dirty, msg = True, "removed; w saves"
                elif k == ord("w") and dirty:
                    try:
                        ctx["local_fn"](mounts, overrides)
                    except DeployError as err:
                        msg = str(err)
                        continue
                    return "local settings saved; the generated drop-ins are in the list (group local)"

        def adopt_screen(name, keep, lost):
            """Line by line: Space keeps or ignores a changed line, Enter saves the kept ones."""
            chosen = [True] * len(keep)
            i, top = 0, 0
            help_text = "Space keep/ignore  a all  n none  Enter save the kept lines  q cancel"
            msg = "Kept lines go to %s.d/50-local.conf; ignored lines are dropped when the file is replaced" % name
            while True:
                h, w = scr.getmaxyx()
                scr.erase()
                bar(0, "your edits of %s: which lines to keep as overrides?" % name)
                visible = max(1, h - 4 - (len(lost) + 2 if lost else 0))
                top = min(top, i)
                if i >= top + visible:
                    top = i - visible + 1
                for r, (sec, ln, note) in enumerate(keep[top:top + visible]):
                    text = "[%s] [%s] %s   (%s)" % ("x" if chosen[top + r] else " ", sec, ln, note)
                    scr.addnstr(1 + r, 0, text, w - 1, curses.A_REVERSE if top + r == i else 0)
                y = 1 + min(visible, len(keep)) + 1
                if lost:
                    scr.addnstr(y, 0, "Repository lines you removed (a drop-in cannot remove them, they come back):", w - 1, curses.A_DIM)
                    for r, (sec, ln) in enumerate(lost[:max(0, h - y - 4)]):
                        scr.addnstr(y + 1 + r, 2, "[%s] %s" % (sec, ln), w - 3, curses.color_pair(3))
                footer(help_text, msg)
                msg = ""
                k = scr.getch()
                if k in (ord("q"), 27):
                    return None
                if k in (curses.KEY_UP, ord("k")):
                    i = max(0, i - 1)
                elif k in (curses.KEY_DOWN, ord("j")):
                    i = min(len(keep) - 1, i + 1)
                elif k == ord(" "):
                    chosen[i] = not chosen[i]
                elif k == ord("a"):
                    chosen = [True] * len(keep)
                elif k == ord("n"):
                    chosen = [False] * len(keep)
                elif k in (10, 13, curses.KEY_ENTER):
                    return [x for x, c in zip(keep, chosen) if c]

        def pager(text, title, attr=diff_attr):
            lines, pos = text.splitlines() or [""], 0
            while True:
                h, w = scr.getmaxyx()
                page = max(1, h - 3)
                scr.erase()
                bar(0, title)
                for r, ln in enumerate(lines[pos:pos + page + 1]):
                    scr.addnstr(1 + r, 0, ln, w - 1, attr(ln))
                bar(h - 1, "up/down line, PgUp/PgDn or b/space page, Home/End, q back  (%d-%d of %d)" % (pos + 1, min(len(lines), pos + page + 1), len(lines)))
                k = scr.getch()
                if k in (ord("q"), 27, 10):
                    return
                last = max(0, len(lines) - 1)
                if k in (curses.KEY_DOWN, ord("j")):
                    pos += 1
                elif k in (curses.KEY_UP, ord("k")):
                    pos -= 1
                elif k in (curses.KEY_NPAGE, ord(" "), ord("f")):
                    pos += page
                elif k in (curses.KEY_PPAGE, ord("b")):
                    pos -= page
                elif k in (curses.KEY_HOME, ord("g")):
                    pos = 0
                elif k in (curses.KEY_END, ord("G")):
                    pos = last
                pos = max(0, min(pos, last))

        def env_screen():
            """Edit the settings files: Enter changes a value, - unsets, f picks the file of a context, w writes."""
            def view():
                v = ctx["vars"]
                return v, {k: val for k, (val, _) in env_read(v).items()}

            vars_, current = view()
            if not Path(vars_["APP"]).exists():
                return "%s does not exist yet: apply the files first" % vars_["APP"]
            pending, cur, top = {}, 0, 0
            help_text = "Enter edit (- unsets)  f file of context  S split all  w write  q back"
            msg = ""
            rows = ENV_SCHEMA
            while True:
                h, w = scr.getmaxyx()
                scr.erase()
                bar(0, "settings in %s" % vars_["APP"])
                visible = max(1, h - 5)
                top = min(top, cur)
                if cur >= top + visible:
                    top = cur - visible + 1
                for r, e in enumerate(rows[top:top + visible]):
                    k = e["key"]
                    if e.get("secret"):
                        val = "(secret: podman secret %s)" % e["secret"]
                    elif k in pending:
                        val = ("(unset)" if pending[k] is None else pending[k]) + "  *"
                    else:
                        val = current.get(k, "(unset)")
                    line = "%-8s %-16s %-22s %s" % (e["group"], vars_["ENV_FILES"][env_context(k)], k, val)
                    scr.addnstr(1 + r, 0, line, w - 1, curses.A_REVERSE if top + r == cur else 0)
                e = rows[cur]
                hint = e["hint"] + ("  [%s]" % "/".join(e["choices"]) if e.get("choices") else "")
                scr.addnstr(h - 3, 0, hint, w - 1, curses.A_DIM)
                footer(help_text, msg)
                msg = ""
                c = scr.getch()
                if c in (ord("q"), 27):
                    if pending and ask("Discard %d change(s)? (y/N) " % len(pending)).lower() != "y":
                        continue
                    return None
                if c in (curses.KEY_UP, ord("k")):
                    cur = max(0, cur - 1)
                elif c in (curses.KEY_DOWN, ord("j")):
                    cur = min(len(rows) - 1, cur + 1)
                elif c == curses.KEY_NPAGE:
                    cur = min(len(rows) - 1, cur + visible)
                elif c == curses.KEY_PPAGE:
                    cur = max(0, cur - visible)
                elif c in (ord("f"), ord("S")):
                    context = env_context(e["key"])
                    if c == ord("f"):
                        existing = sorted(c.name for c in Path(vars_["APP"]).glob("*.env"))
                        options = existing + ["(a new file name)"]
                        cur_name = vars_["ENV_FILES"][context]
                        pick = choose(options, "File for the %s settings  (now: %s)" % (context, cur_name), options.index(cur_name) if cur_name in options else 0)
                        if pick is None:
                            continue
                        name = ask("File name (ends in .env): ") if pick == "(a new file name)" else pick
                        if not name or name == cur_name:
                            continue
                        new_map = dict(vars_["ENV_FILES"], **{context: name})
                    else:
                        if ask("Split every context into its own file? (y/N) ").lower() != "y":
                            continue
                        new_map = dict(vars_["ENV_FILES"], **SPLIT_FILES)
                    try:
                        moved = envmap_fn(new_map)
                    except DeployError as err:
                        msg = str(err)
                        continue
                    vars_, current = view()
                    msg = "%d setting(s) moved; the units are re-planned, apply them from the list" % moved
                elif c in (10, 13, curses.KEY_ENTER):
                    if e.get("secret"):
                        val = ask_secret("New value for secret %s (hidden, empty cancels): " % e["secret"])
                        if val:
                            try:
                                create_secret(e["secret"], val)
                                msg = "secret %s stored; restart the units that use it" % e["secret"]
                            except DeployError as err:
                                msg = str(err)
                        continue
                    now = pending.get(e["key"], current.get(e["key"], ""))
                    kind = e.get("kind", "str")
                    if kind in ("bool", "choice"):
                        options = (["true", "false"] if kind == "bool" else list(e["choices"])) + ["(unset)"]
                        pick = choose(options, "%s  (now: %s)" % (e["key"], now or "unset"), options.index(now) if now in options else 0)
                        if pick is None:
                            continue
                        val = "-" if pick == "(unset)" else pick
                    elif e["key"] == "DB_HOST" and podman_names():
                        options = podman_names() + ["(type a value)"]
                        pick = choose(options, "DB_HOST: a running container  (now: %s)" % (now or "unset"), options.index(now) if now in options else 0)
                        if pick is None:
                            continue
                        val = ask("DB_HOST [%s]: " % now) if pick == "(type a value)" else pick
                    else:
                        val = ask("%s [%s]: " % (e["key"], now))
                    if val == "":
                        continue
                    new = None if val == "-" else val
                    try:
                        if new is not None:
                            env_check(e["key"], new)
                        pending[e["key"]] = new
                        msg = "changed, w writes"
                    except DeployError as err:
                        msg = str(err)
                elif c == ord("w") and pending:
                    try:
                        written = env_apply_multi(vars_, pending)
                    except DeployError as err:
                        msg = str(err)
                        continue
                    return "wrote %d setting(s) to %s; restart wyt-php and the units that use them" % (len(pending), ", ".join(p.name for p, _ in written))

        def release_notes():
            try:
                body = gh.notes(ref)
            except DeployError as err:
                return "no release notes: %s" % err
            if not body.strip():
                return "%s has no release notes" % ref
            pager("\n".join(notes_lines(body, scr.getmaxyx()[1] - 2)), "release notes %s" % ref, lambda ln: 0)
            return ""

        def confirm_screen():
            """Everything that will happen, in one place. Returns (pull, restart, fetch) or None."""
            files = bool(to_write(items))  # only the client to fetch: leave the server alone
            client = client_update(items, ctx["vars"], releases)
            pull, restart, fetch, top, msg = files, files, client is not None, 0, ""
            while True:
                h, w = scr.getmaxyx()
                lines = wrap_lines(apply_summary(items, gh.repo, ref, pull, restart, client, fetch), w - 1)
                rows = max(1, h - 3)
                top = max(0, min(top, len(lines) - rows))
                scr.erase()
                bar(0, "apply %s?" % ref)
                for r, ln in enumerate(lines[top:top + rows]):
                    scr.addnstr(1 + r, 0, ln, w - 1, curses.color_pair(3) if ln.endswith("replaces your edits") else 0)
                footer(CONFIRM_KEYS, msg)
                msg = ""
                k = scr.getch()
                if k in (ord("q"), ord("n"), 27):
                    return None
                if k == ord("y"):
                    return pull, restart, fetch
                if k == ord("p"):
                    pull = not pull
                elif k == ord("r"):
                    restart = not restart
                elif k == ord("f") and client:
                    fetch = not fetch
                elif k == ord("i"):
                    msg = release_notes()
                elif k in (curses.KEY_UP, ord("k")):
                    top -= 1
                elif k in (curses.KEY_DOWN, ord("j")):
                    top += 1

        def apply_screen(pull, restart, fetch):
            """Runs the steps, showing each one as it happens; stays until you press a key."""
            log = []

            def draw(last):
                h, w = scr.getmaxyx()
                scr.erase()
                bar(0, "applying %s" % ref)
                shown = wrap_lines(log, w - 1)
                for r, ln in enumerate(shown[-max(1, h - 2):]):
                    scr.addnstr(1 + r, 0, ln, w - 1, curses.color_pair(3) if "failed" in ln else 0)
                bar(h - 1, last)
                scr.refresh()

            def say(line):
                log.append(line)
                draw("working, please wait...")

            try:
                ok = run_apply(items, state, state_file, ref, gh.repo, pull, restart, say, fetch)
            except OSError as err:
                say("failed: %s" % err)
                ok = False
            draw("finished: press Enter to leave" if ok else "finished with errors: press Enter to leave")
            curses.flushinp()  # keys pressed while it worked do not count
            while scr.getch() not in (10, 13, curses.KEY_ENTER, ord("q"), 27):
                pass
            return log, ok

        def fresh(new_items):
            for it in new_items:
                it.selected = ui_selected(it)
            return new_items

        nonlocal items, ref
        items = fresh(items)
        cur = top = dpos = 0
        last_cur = None
        show_all = False
        status = ""
        while True:
            h, w = scr.getmaxyx()
            scr.erase()
            wide = w >= 110
            lw = max(60, (w * 45) // 100) if wide else w  # 60: the longest file row
            rows = max(1, h - 3)
            shown = grouped_rows(visible_items(items, show_all), ctx["vars"])
            order = [x[2] for x in shown if x[0] == "item"]
            cur = max(0, min(cur, len(order) - 1))
            here = order[cur] if order else None
            at = next((n for n, x in enumerate(shown) if x[2] is here and here is not None), 0)
            top = min(top, max(0, at - 1))  # keep the folder header of the first file in sight
            if at >= top + rows:
                top = at - rows + 1
            if here is not last_cur:
                dpos, last_cur = 0, here
            client = client_update(items, ctx["vars"], releases)
            bar(0, header_text(gh.repo, items, ref, client))
            for r, (kind, name, it) in enumerate(shown[top:top + rows]):
                if kind == "folder":
                    scr.addnstr(1 + r, 0, name, lw - 1, curses.A_BOLD)
                    continue
                line = "  [%s] %s %s%s" % ("x" if it.selected else " ", MARK[it.action], name, "  (optional)" if it.entry.optional else "")
                scr.addnstr(1 + r, 0, line, lw - 1, curses.color_pair(colour[it.action]) | (curses.A_REVERSE if it is here else 0))
            if here is None:
                scr.addnstr(2, 2, "No file needs anything. Press . to show them all.", lw - 3, curses.A_DIM)
            if wide:
                lines = (diff_text(here).splitlines() if here else []) or [""]
                dpos = max(0, min(dpos, len(lines) - 1))
                for r in range(rows):
                    scr.addstr(1 + r, lw - 1, "│")
                for r, ln in enumerate(lines[dpos:dpos + rows]):
                    scr.addnstr(1 + r, lw + 1, ln, w - lw - 2, diff_attr(ln))
            footer(MAIN_KEYS, status)
            if client and not status:  # said on its own line: the header is cut off on a narrow screen
                text = "Windows client %s is available (folder: %s): Enter offers to fetch it" % (client[1], client[0] or "none")
                scr.addnstr(h - 2, 0, text, w - 1, curses.color_pair(2) | curses.A_BOLD)
            elif here is not None and not status:
                text = str(here.path) + ("  (%s)" % here.note if here.note else "")
                scr.addnstr(h - 2, 0, text, w - 1, curses.A_DIM)
            status = ""
            k = scr.getch()
            if k in (ord("q"), 27):
                return None
            if k in (curses.KEY_UP, ord("k")):
                cur -= 1
            elif k in (curses.KEY_DOWN, ord("j")):
                cur += 1
            elif k == curses.KEY_NPAGE:
                cur += rows
            elif k == curses.KEY_PPAGE:
                cur -= rows
            elif k in (curses.KEY_HOME, ord("g")):
                cur = 0
            elif k in (curses.KEY_END, ord("G")):
                cur = len(order) - 1
            elif k == ord("]"):
                dpos += max(1, rows - 1)
            elif k == ord("["):
                dpos = max(0, dpos - max(1, rows - 1))
            elif k == ord("?"):
                pager(HELP, "keys", lambda ln: 0)
            elif k == ord("."):
                show_all = not show_all
                now = [x[2] for x in grouped_rows(visible_items(items, show_all), ctx["vars"]) if x[0] == "item"]
                cur = next((n for n, it in enumerate(now) if it is here), 0)
                status = "showing every file" if show_all else "showing the files that need something"
            elif k == ord(" ") and here is not None and here.action != "keep":
                here.selected = not here.selected
            elif k == ord("a"):
                fresh(items)
            elif k == ord("n"):
                for it in items:
                    it.selected = False
            elif k == ord("d") and here is not None:
                pager(diff_text(here), "%s" % here.path)
            elif k == ord("i"):
                status = release_notes()
            elif k == ord("m") and here is not None:
                it = here
                name = it.path.name
                if it.action != "conflict" or not re.fullmatch(r"[A-Za-z0-9_.@-]+\.(container|volume|network)", name):
                    status = "m works on an EDITED Quadlet unit (.container, .volume, .network)"
                    continue
                try:
                    keep, lost = adopt_diff(it.path.read_text(encoding="utf-8"), it.content.decode("utf-8", "replace"))
                except OSError as err:
                    status = "cannot read %s: %s" % (it.path, err.strerror)
                    continue
                if not keep:
                    status = "nothing of yours to keep as override lines" + ("; %d repository line(s) were removed" % len(lost) if lost else "")
                    continue
                keep = adopt_screen(name, keep, lost)
                if keep is None:
                    status = "cancelled"
                    continue
                if not keep:
                    status = "no line kept: the file is left as it is"
                    continue
                st = ctx["settings"]
                try:
                    ctx["local_fn"](list(st.get("requires_mounts_for") or []), merge_overrides(st.get("overrides"), name, keep))
                except DeployError as err:
                    status = str(err)
                    continue
                items = fresh(ctx.pop("items"))
                for other in items:
                    if other.path == it.path and other.entry.group == "units":
                        other.selected = True
                status = "saved; %s is selected, Enter replaces it with the repository version" % name
            elif k == ord("l"):
                status = local_screen() or "local settings closed"
                if "items" in ctx:
                    items = fresh(ctx.pop("items"))
            elif k == ord("e"):
                status = env_screen() or "settings closed"
                if "items" in ctx:
                    items = fresh(ctx.pop("items"))
            elif k == ord("p"):
                new_items, note = folders_screen()
                if new_items is not None:
                    items, cur, top = fresh(new_items), 0, 0
                status = note or "folders unchanged"
            elif k == ord("v"):
                new = choose(releases + ["(type a ref)"], "Version")
                if new == "(type a ref)":
                    new = ask("Tag or branch: ")
                if new:
                    try:
                        ctx["ref"] = new
                        items = fresh(reload_fn(new))
                        ref, cur, top = new, 0, 0
                        status = "loaded %s" % new
                    except DeployError as e:
                        ctx["ref"] = ref
                        status = str(e)
            elif k in (ord("u"), ord("r")):
                pull = k == ord("u")
                what = "Pull %s now" % ", ".join(installed_images(items, gh.repo, ref)) if pull else "Restart the application units now"
                if ask(what + "? No file is written. (y/N) ").lower() == "y":
                    footer(MAIN_KEYS, "working, this can take a while...")
                    scr.refresh()
                    lines = []
                    ok = pull_now(items, gh.repo, ref, lines.append) if pull else restart_now(items, lines.append)
                    status = ("pulled" if pull else "restarted") + " ok" if ok else "; ".join(lines)
                else:
                    status = "cancelled"
            elif k in (10, 13, curses.KEY_ENTER):
                if not to_write(items) and not client:
                    status = "nothing selected (u pulls and r restarts without writing files)"
                    continue
                choice = confirm_screen()
                if choice is None:
                    status = "cancelled"
                    continue
                return apply_screen(*choice)

    return curses.wrapper(main)


def env_command(args, settings, settings_path):
    dirs = {k: getattr(args, k) or settings.get(k) for k in DIR_KEYS}
    if args.split_env:
        old_vars = variables(dirs, env_files(settings))
        settings = dict(settings, env_files=dict(SPLIT_FILES, **(settings.get("env_files") or {})))
        vars_ = variables(dirs, env_files(settings))
        if not env_read(old_vars):
            raise DeployError("no settings found in %s yet" % old_vars["APP"])
        moved = relocate_env(old_vars, vars_)
        save_settings(settings_path, settings, {"env_files": settings["env_files"]})
        for k, src, dst in moved:
            print("moved %-22s %s -> %s" % (k, src.name, dst.name))
        print("layout saved to %s. Run wyt-deploy again to point the units at the new files, then restart them." % settings_path)
        return 0
    vars_ = variables(dirs, env_files(settings))
    if args.env_show:
        cur = env_read(vars_)
        if not cur and not Path(vars_["APP"]).exists():
            raise DeployError("%s does not exist yet" % vars_["APP"])
        for e in ENV_SCHEMA:
            k = e["key"]
            print("%-22s %-10s %-14s %s" % (k, e["group"], vars_["ENV_FILES"][env_context(k)], "(secret: podman secret %s)" % e["secret"] if e.get("secret") else cur.get(k, ("(unset)",))[0]))
    if args.set:
        for path, backup in env_apply_multi(vars_, parse_set(args.set)):
            print("wrote %s%s" % (path, " (backup %s)" % backup.name if backup else " (new file)"))
        print("restart the units that use it, e.g. systemctl --user restart wyt-php wyt-migrate")
    return 0


# --- main -------------------------------------------------------------------------------------------

def main(argv=None):
    ap = argparse.ArgumentParser(description="Fetch the Wasted Youth Tracker deployment files and place them.")
    ap.add_argument("--repo")
    ap.add_argument("--ref", help="release tag or branch (default: the latest release)")
    ap.add_argument("--settings", default="~/.config/wyt/deploy.json")
    ap.add_argument("--plain", action="store_true")
    ap.add_argument("--plan", action="store_true", help="print the plan and change nothing")
    ap.add_argument("--yes", action="store_true", help="apply new and updated files without asking")
    for opt, key in (("units", "units_dir"), ("timers", "timers_dir"), ("config", "config_dir"), ("tool", "tool_dir"), ("client", "client_dir")):
        ap.add_argument("--%s-dir" % opt, dest=key, help="folder for %s (saved with --save)" % DIR_LABELS[DIR_KEYS[key]])
    ap.add_argument("--pull", action="store_true", help="pull the image the installed units name and change no file; with --restart, pull first")
    ap.add_argument("--restart", action="store_true", help="restart the installed application units and change no file")
    ap.add_argument("--save", action="store_true", help="remember the folders given on the command line")
    ap.add_argument("--set", action="append", metavar="KEY=VALUE", help="set a wyt.env value (empty VALUE unsets it); repeatable; no other file is touched")
    ap.add_argument("--split-env", action="store_true", help="split wyt.env into db.env, email.env, ntfy.env and fetch-client.env by context and remember the layout")
    ap.add_argument("--adopt", metavar="UNIT", help="show your own edits of a unit (wyt-web.container) as override lines; with --yes save them as overrides")
    ap.add_argument("--env-show", action="store_true", help="print the wyt.env settings the tool knows and their values")
    ap.add_argument("--runtime", choices=["auto"] + list(RUNTIMES), help="container runtime of this host (default: the \"runtime\" key of deploy.json, else detected); only podman is supported so far")
    args = ap.parse_args(argv)
    try:
        settings = load_settings(args.settings)
        settings_path = Path(args.settings).expanduser()
        runtime, why = detect_runtime(args.runtime or os.environ.get("WYT_RUNTIME") or settings.get("runtime"))
        print("note: runtime %s (%s)" % (runtime, why), file=sys.stderr)
        ensure_supported(runtime)
        if args.save and args.runtime:
            save_settings(settings_path, settings, {"runtime": args.runtime})
        if args.set or args.env_show or args.split_env:
            return env_command(args, settings, settings_path)
        repo = args.repo or settings.get("repo") or DEFAULT_REPO
        interactive = sys.stdin.isatty() and not args.yes
        gh = GitHub(repo, find_token(settings, interactive))
        dirs = {k: getattr(args, k) or settings.get(k) for k in DIR_KEYS}
        ctx = {"vars": variables(dirs, env_files(settings)), "dirs": dirs}
        if args.save:
            save_settings(settings_path, settings, {k: v for k, v in dirs.items() if v})
        state_file = settings_path.parent / ".deploy-state.json"
        state = load_state(state_file)
        releases = [] if args.ref else gh.releases()
        ref = args.ref or settings.get("ref") or (releases[0] if releases else "master")
        cache = {}

        def load(r):
            if r not in cache:
                cache[r] = fetch(gh, r)
            entries, contents = cache[r]
            extra, extra_contents = local_entries(settings, entries)
            envs, env_contents = env_entries(entries, ctx["vars"])
            plan = make_plan(entries + envs + extra, dict(contents, **env_contents, **extra_contents), state, ctx["vars"], r)
            return plan + found_dropins(plan)

        def repath(new_dirs):
            """The user changed folders in the UI: remember them and plan again."""
            ctx["dirs"] = new_dirs
            ctx["vars"] = variables(new_dirs, env_files(settings))
            save_settings(settings_path, settings, new_dirs)
            return load(ctx["ref"])

        def envmap(new_map):
            """The user picked another file for a context: move its settings, remember it, plan the units again."""
            candidate = dict(settings, env_files=new_map)
            new_vars = variables(ctx["dirs"], env_files(candidate))  # validates the names
            moved = relocate_env(ctx["vars"], new_vars)
            settings["env_files"] = {c: n for c, n in new_map.items()}
            save_settings(settings_path, settings, {"env_files": settings["env_files"]})
            ctx["vars"] = new_vars
            ctx["items"] = load(ctx["ref"])
            return len(moved)

        def localset(mounts, overrides):
            """The user edited requires_mounts_for / overrides: validate, remember, plan the drop-ins again."""
            candidate = dict(settings, requires_mounts_for=mounts, overrides=overrides)
            local_entries(candidate, cache[ctx["ref"]][0])
            settings["requires_mounts_for"], settings["overrides"] = mounts, overrides
            save_settings(settings_path, settings, {"requires_mounts_for": mounts, "overrides": overrides})
            ctx["items"] = load(ctx["ref"])

        ctx["settings"], ctx["local_fn"] = settings, localset
        ctx["ref"] = ref
        for w in dir_warnings(ctx["vars"]):
            print("note: " + w, file=sys.stderr)
        items = load(ref)
        if not releases:
            try:
                releases = gh.releases()
            except DeployError as err:
                releases = []
                print("note: could not list the releases (%s); type a tag with v" % err, file=sys.stderr)
        if args.adopt:
            it = next((i for i in items if i.path.name == args.adopt and i.entry.group == "units"), None)
            if it is None:
                raise DeployError("%s is not a unit of this release" % args.adopt)
            if it.action != "conflict":
                print("%s is %s: there is nothing of yours to keep" % (args.adopt, "not installed yet" if it.action == "new" else "identical to the repository or unchanged by you"))
                return 0
            keep, lost = adopt_diff(it.path.read_text(encoding="utf-8"), it.content.decode("utf-8", "replace"))
            print(adopt_report(args.adopt, keep, lost))
            if keep and (args.yes or sys.stdin.isatty()):
                chosen = keep if args.yes else pick_lines(keep, input("\nKeep which lines? [all, none or numbers like 1,3] "))
                if chosen:
                    localset(list(settings.get("requires_mounts_for") or []), merge_overrides(settings.get("overrides"), args.adopt, chosen))
                    print("\nsaved %d line(s). Run wyt-deploy and select %s to replace it with the repository version." % (len(chosen), args.adopt))
                else:
                    print("\nnothing kept; nothing changed")
            elif keep:
                print("\nAdd --yes to keep all of these lines as overrides, or run it in a terminal to choose.")
            return 0
        if args.pull or args.restart:
            ok = (not args.pull or pull_now(items, repo, ref)) and (not args.restart or restart_now(items))
            return 0 if ok else 1
        use_tui = sys.stdin.isatty() and sys.stdout.isatty() and not (args.plain or args.plan or args.yes)
        if not use_tui:
            return plain(items, state, state_file, ref, gh, args)
        result = tui(items, state, state_file, ref, gh, releases or [ref], load, ctx, repath, envmap)
        if not result:
            print("nothing changed")
            return 0
        lines, ok = result
        print("\n".join(lines))  # the screen is gone: leave the record in the terminal
        return 0 if ok else 1
    except DeployError as e:
        print("wyt-deploy: %s" % e, file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        return 130


if __name__ == "__main__":
    sys.exit(main())
