#!/usr/bin/env python3
"""wyt-deploy: fetch the deployment files of Wasted Youth Tracker from GitHub and place them where
deploy/manifest.json says, with a small terminal UI. Run it on the server as the rootless user.

  wyt-deploy                  terminal UI (needs a terminal; falls back to --plain without one)
  wyt-deploy --plain          list the plan and ask once
  wyt-deploy --plan           only print what would change
  wyt-deploy --yes            apply the default selection without asking (new and updated files)
  wyt-deploy --ref v0.1.1     a release tag or branch (default: the latest release)

Settings (~/.config/wyt/deploy.json, all optional):
  {"repo": "owner/name", "token_file": "~/.config/wyt/github_token", "ref": "v0.1.1"}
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
import subprocess
import sys
import tarfile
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
        entries.append(Entry(src, dest, f.get("group", ""), mode, policy, bool(f.get("optional")), bool(f.get("render"))))
    return entries


def variables(dirs=None):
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
    return v


def render(entry, data, vars_):
    """Units refer to %E/wyt (config files) and %h/wyt/client (client folder). With the default
    folders they stay exactly as in the repository; with chosen ones they are pointed there."""
    if not entry.render:
        return data
    if vars_["APP"] != os.path.join(vars_["CONFIG"], "wyt"):
        data = data.replace(b"%E/wyt", vars_["APP"].encode())
    if vars_["CLIENT"] != os.path.join(vars_["HOME"], "wyt", "client"):
        data = data.replace(b"%h/wyt/client", vars_["CLIENT"].encode())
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


def make_plan(entries, contents, state, vars_):
    """contents: src -> bytes from the archive. state: dest -> sha256 of what we installed last."""
    items = []
    for e in entries:
        if e.src not in contents:
            raise DeployError("%s is listed in the manifest but not in this version" % e.src)
        path, data = expand(e.dest, vars_), render(e, contents[e.src], vars_)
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
        with self._open(self._req("/repos/%s/releases?per_page=%d" % (self.repo, n), "application/vnd.github+json")) as r:
            return [x["tag_name"] for x in json.load(r) if not x.get("draft")]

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

def run(cmd):
    try:
        r = subprocess.run(cmd, capture_output=True, text=True, timeout=120)
        return r.returncode, (r.stdout + r.stderr).strip()
    except (OSError, subprocess.SubprocessError) as e:
        return 1, str(e)


def post_steps(done):
    """What to run after files were written: [(description, command)]."""
    steps = []
    if any(it.entry.dest.startswith(("${UNITS}/", "${TIMERS}/")) for it, _ in done):
        steps.append(("reload systemd", ["systemctl", "--user", "daemon-reload"]))
    for it, _ in done:
        if re.fullmatch(r"\$\{UNITS\}/[A-Za-z0-9_.@-]+\.container", it.entry.dest):
            svc = it.path.stem + ".service"
            steps.append(("restart %s if it runs" % svc, ["sh", "-c", "systemctl --user is-active --quiet %s && systemctl --user restart %s || true" % (svc, svc)]))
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
    return out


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
    for desc, cmd in post_steps(done):
        rc, out = run(cmd)
        print("%s: %s" % (desc, "ok" if rc == 0 else "failed: " + out))
    img = image_for(gh.repo, ref)
    if img and (args.yes or input("Pull %s now? [y/N] " % img).strip().lower() == "y"):
        rc, out = run(["podman", "pull", img])
        print("podman pull: %s" % ("ok" if rc == 0 else "failed: " + out))
    return 0


# --- curses UI --------------------------------------------------------------------------------------

def tui(items, state, state_file, ref, gh, releases, reload_fn, ctx, repath_fn):
    import curses

    def main(scr):
        curses.curs_set(0)
        curses.use_default_colors()
        for i, c in enumerate((curses.COLOR_GREEN, curses.COLOR_YELLOW, curses.COLOR_RED, curses.COLOR_CYAN), 1):
            curses.init_pair(i, c, -1)
        colour = {"new": 1, "update": 2, "conflict": 3, "same": 0, "keep": 4}
        cur, top, status = 0, 0, "Space toggles, d diff, a all safe, n none, v version, Enter apply, q quit"
        nonlocal items, ref
        while True:
            h, w = scr.getmaxyx()
            scr.erase()
            scr.addnstr(0, 0, "wyt-deploy  %s  version %s" % (gh.repo, ref), w - 1, curses.A_BOLD)
            rows = max(1, h - 3)
            cur = max(0, min(cur, len(items) - 1))
            top = min(top, cur)
            if cur >= top + rows:
                top = cur - rows + 1
            for r, it in enumerate(items[top:top + rows]):
                line = "[%s] %s %-8s %s%s" % ("x" if it.selected else " ", MARK[it.action], it.entry.group, it.path, "  " + it.note if it.note else "")
                attr = curses.color_pair(colour[it.action]) | (curses.A_REVERSE if top + r == cur else 0)
                scr.addnstr(1 + r, 0, line, w - 1, attr)
            scr.addnstr(h - 1, 0, status, w - 1, curses.A_DIM)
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
            elif k == ord(" ") and items[cur].action != "keep":
                items[cur].selected = not items[cur].selected
            elif k == ord("a"):
                for it in items:
                    it.selected = it.action in ("new", "update") and not it.entry.optional
            elif k == ord("n"):
                for it in items:
                    it.selected = False
            elif k == ord("d"):
                pager(scr, diff_text(items[cur]), "%s" % items[cur].path)
            elif k == ord("p"):
                current = {key: ctx["vars"][name] for key, name in DIR_KEYS.items()}
                chosen = dict(current)
                for key, name in DIR_KEYS.items():
                    v = ask(scr, "%s [%s]: " % (DIR_LABELS[name].split(" (")[0], current[key]))
                    if v:
                        chosen[key] = v
                try:
                    items = repath_fn(chosen)
                    cur, top = 0, 0
                    status = "; ".join(dir_warnings(ctx["vars"])) or "folders saved and plan updated"
                except DeployError as e:
                    status = str(e)
            elif k == ord("v"):
                new = choose(scr, releases + ["(type a ref)"], "Version")
                if new == "(type a ref)":
                    new = ask(scr, "Tag or branch: ")
                if new:
                    try:
                        ctx["ref"] = new
                        items = reload_fn(new)
                        ref, cur, top = new, 0, 0
                        status = "loaded %s" % new
                    except DeployError as e:
                        status = str(e)
            elif k in (10, 13, curses.KEY_ENTER):
                n = sum(1 for it in items if it.selected)
                if n and ask(scr, "Write %d file(s)? (y/N) " % n).lower() == "y":
                    return ("apply", items, ref)
                status = "nothing selected" if not n else "cancelled"

    def pager(scr, text, title):
        lines, pos = text.splitlines() or [""], 0
        while True:
            h, w = scr.getmaxyx()
            scr.erase()
            scr.addnstr(0, 0, title, w - 1, curses.A_BOLD)
            for r, ln in enumerate(lines[pos:pos + h - 2]):
                col = curses.color_pair(1) if ln.startswith("+") else curses.color_pair(3) if ln.startswith("-") else 0
                scr.addnstr(1 + r, 0, ln, w - 1, col)
            scr.addnstr(h - 1, 0, "up/down scroll, q back", w - 1, curses.A_DIM)
            k = scr.getch()
            if k in (ord("q"), 27, 10):
                return
            pos = max(0, min(pos + (1 if k in (curses.KEY_DOWN, ord("j")) else -1 if k in (curses.KEY_UP, ord("k")) else 0), len(lines) - 1))

    def choose(scr, options, title):
        i = 0
        while True:
            scr.erase()
            scr.addnstr(0, 0, title, 60, curses.A_BOLD)
            for r, o in enumerate(options):
                scr.addnstr(1 + r, 2, o, 60, curses.A_REVERSE if r == i else 0)
            k = scr.getch()
            if k in (curses.KEY_UP, ord("k")):
                i = max(0, i - 1)
            elif k in (curses.KEY_DOWN, ord("j")):
                i = min(len(options) - 1, i + 1)
            elif k in (10, 13):
                return options[i]
            elif k in (ord("q"), 27):
                return None

    def ask(scr, prompt):
        h, w = scr.getmaxyx()
        curses.curs_set(1)
        curses.echo()
        scr.addnstr(h - 1, 0, " " * (w - 1), w - 1)
        scr.addnstr(h - 1, 0, prompt, w - 1, curses.A_BOLD)
        s = scr.getstr(h - 1, len(prompt), 60).decode("utf-8", "replace").strip()
        curses.noecho()
        curses.curs_set(0)
        return s

    return curses.wrapper(main)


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
    ap.add_argument("--save", action="store_true", help="remember the folders given on the command line")
    args = ap.parse_args(argv)
    try:
        settings = load_settings(args.settings)
        settings_path = Path(args.settings).expanduser()
        repo = args.repo or settings.get("repo") or DEFAULT_REPO
        interactive = sys.stdin.isatty() and not args.yes
        gh = GitHub(repo, find_token(settings, interactive))
        dirs = {k: getattr(args, k) or settings.get(k) for k in DIR_KEYS}
        ctx = {"vars": variables(dirs)}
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
            return make_plan(entries, contents, state, ctx["vars"])

        def repath(new_dirs):
            """The user changed folders in the UI: remember them and plan again."""
            ctx["vars"] = variables(new_dirs)
            save_settings(settings_path, settings, new_dirs)
            return load(ctx["ref"])

        ctx["ref"] = ref
        for w in dir_warnings(ctx["vars"]):
            print("note: " + w, file=sys.stderr)
        items = load(ref)
        if not releases:
            try:
                releases = gh.releases()
            except DeployError:
                releases = []
        use_tui = sys.stdin.isatty() and sys.stdout.isatty() and not (args.plain or args.plan or args.yes)
        if not use_tui:
            return plain(items, state, state_file, ref, gh, args)
        result = tui(items, state, state_file, ref, gh, releases or [ref], load, ctx, repath)
        if not result:
            print("nothing changed")
            return 0
        _, items, ref = result
        done = apply_items(items, state)
        save_state(state_file, ref, state)
        print(summary(done))
        for desc, cmd in post_steps(done):
            if input("%s? [Y/n] " % desc).strip().lower() in ("", "y"):
                rc, out = run(cmd)
                print("  %s" % ("ok" if rc == 0 else "failed: " + out))
        img = image_for(repo, ref)
        if img and input("Pull %s now? [y/N] " % img).strip().lower() == "y":
            rc, out = run(["podman", "pull", img])
            print("  %s" % ("ok" if rc == 0 else "failed: " + out))
        return 0
    except DeployError as e:
        print("wyt-deploy: %s" % e, file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        return 130


if __name__ == "__main__":
    sys.exit(main())
