#!/usr/bin/env python3
"""Tests fetch-client.py against a stub GitHub. Run: python3 deploy/quadlet/test-fetch-client.py"""
import hashlib
import http.server
import json
import os
import subprocess
import sys
import tempfile
import threading

HERE = os.path.dirname(os.path.abspath(__file__))
BODY = b"fake msi bytes" * 1000
GOOD = hashlib.sha256(BODY).hexdigest()
NAME = "wasted-youth-tracker-0.1.0.msi"
SETUP = "wasted-youth-tracker-0.1.0-setup.exe"
SETUP_BODY = b"fake setup bytes" * 1000
state = {"sha": GOOD, "assets": None, "api_auth": [], "store_auth": []}


class Stub(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        auth = self.headers.get("Authorization")
        if self.path == "/repos/o/r/releases/latest":
            if auth != "Bearer tok":
                self.send_response(404)
                self.end_headers()
                return
            state["api_auth"].append(auth)
            assets = state["assets"] or [{"id": 1, "name": NAME}, {"id": 2, "name": NAME + ".sha256"}]
            self.reply(json.dumps({"tag_name": "client-v0.1.0", "assets": assets}).encode())
        elif self.path.startswith("/repos/o/r/releases/assets/"):
            state["api_auth"].append(auth)
            self.send_response(302)
            self.send_header("Location", "http://127.0.0.1:%d/store/%s" % (self.server.server_port, self.path.rsplit("/", 1)[1]))
            self.end_headers()
        elif self.path in ("/store/1", "/store/2"):
            state["store_auth"].append(auth)
            self.reply(BODY if self.path == "/store/1" else (state["sha"] + "  " + NAME + "\n").encode())
        elif self.path in ("/store/3", "/store/4"):
            state["store_auth"].append(auth)
            self.reply(SETUP_BODY if self.path == "/store/3" else (hashlib.sha256(SETUP_BODY).hexdigest() + "  " + SETUP + "\n").encode())
        else:
            self.send_response(404)
            self.end_headers()

    def reply(self, body):
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)


server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Stub)
threading.Thread(target=server.serve_forever, daemon=True).start()
tmp = tempfile.mkdtemp()
good_token = os.path.join(tmp, "tok")
with open(good_token, "w") as f:
    f.write("tok\n")
dest = os.path.join(tmp, "client")


def run(token=good_token, repo="o/r"):
    env = dict(os.environ, GITHUB_API="http://127.0.0.1:%d" % server.server_port, GITHUB_REPO=repo,
               GITHUB_TOKEN_FILE=token, CLIENT_MSI_DIR=dest)
    return subprocess.run([sys.executable, os.path.join(HERE, "fetch-client.py")], env=env,
                          capture_output=True, text=True)


def check(cond, msg):
    print(("ok   " if cond else "FAIL ") + msg)
    if not cond:
        sys.exit(1)


r = run()
check(r.returncode == 0 and os.path.isfile(os.path.join(dest, NAME)), "installs the msi " + r.stdout + r.stderr)
with open(os.path.join(dest, NAME), "rb") as f:
    check(f.read() == BODY, "content is intact")
check(state["api_auth"] and all(a == "Bearer tok" for a in state["api_auth"]) and state["store_auth"]
      and all(a is None for a in state["store_auth"]), "the token goes to the API only, never to the storage host")
r = run()
check("already up to date" in r.stdout, "a second run changes nothing")
os.remove(os.path.join(dest, NAME))
state["sha"] = "0" * 64
r = run()
check(r.returncode == 1 and "checksum mismatch" in r.stderr and not os.path.exists(os.path.join(dest, NAME))
      and not [x for x in os.listdir(dest) if x.endswith(".part")], "a bad checksum installs nothing and leaves no partial file")
state["sha"] = GOOD
state["assets"] = [{"id": 1, "name": NAME}]
r = run()
check(r.returncode == 1 and "has no " + NAME + ".sha256" in r.stderr, "a release without a checksum file is refused")
state["assets"] = [{"id": 1, "name": "evil.msi"}, {"id": 2, "name": "evil.msi.sha256"}]
r = run()
check(r.returncode == 1 and "found 0" in r.stderr, "only wasted-youth-tracker-X.Y.Z.msi names are accepted")
# the setup launcher is fetched next to the msi when the release has one, with its own checksum
state["assets"] = [{"id": 1, "name": NAME}, {"id": 2, "name": NAME + ".sha256"},
                   {"id": 3, "name": SETUP}, {"id": 4, "name": SETUP + ".sha256"}]
r = run()
check(r.returncode == 0 and os.path.isfile(os.path.join(dest, SETUP)) and os.path.isfile(os.path.join(dest, NAME)),
      "the setup launcher is installed next to the msi " + r.stderr)
with open(os.path.join(dest, SETUP), "rb") as f:
    check(f.read() == SETUP_BODY, "the setup launcher is intact")
# installers older than the release are removed; newer ones and other files stay
OLD = ["wasted-youth-tracker-0.0.10.msi", "wasted-youth-tracker-0.0.9-setup.exe"]
KEPT = ["wasted-youth-tracker-0.1.1.msi", "wasted-youth-tracker-0.10.0-setup.exe",
        "wasted-youth-tracker.msi", "other-0.0.1.msi", "notes.txt"]


def put(names):
    for n in names:
        with open(os.path.join(dest, n), "wb") as f:
            f.write(b"x")


def there(names):
    return [n for n in names if os.path.exists(os.path.join(dest, n))]


put(OLD + KEPT)
os.remove(os.path.join(dest, NAME))
state["sha"] = "0" * 64
r = run()
check(r.returncode == 1 and there(OLD) == OLD, "a failed fetch removes nothing")
state["sha"] = GOOD
r = run()
check(r.returncode == 0 and not there(OLD), "older installers are removed " + r.stdout + r.stderr)
check(there(KEPT + [NAME, SETUP]) == KEPT + [NAME, SETUP], "the release's files, newer ones and other files stay")
check([x for x in r.stdout.splitlines() if "removed" in x]
      == ["fetch-client: removed older installers: " + ", ".join(sorted(OLD))], "one line says what was removed " + r.stdout)
put(OLD)
r = run()
check("already up to date" in r.stdout and not there(OLD), "also removed when there is nothing to download")
state["assets"] = [{"id": 1, "name": NAME}, {"id": 2, "name": NAME + ".sha256"}, {"id": 3, "name": SETUP}]
r = run()
check(r.returncode == 1 and "has no " + SETUP + ".sha256" in r.stderr, "a setup launcher without a checksum file is refused")
state["assets"] = None
wrong = os.path.join(tmp, "wrong")
with open(wrong, "w") as f:
    f.write("nope")
r = run(token=wrong)
check(r.returncode == 1 and "token expired" in r.stderr and "nope" not in r.stderr + r.stdout,
      "a wrong token gives a hint and is never printed")
r = run(token=os.path.join(tmp, "missing"))
check(r.returncode == 1 and "cannot read the token file" in r.stderr, "a missing token file is reported")
r = run(repo="x")
check(r.returncode == 1 and "owner/name" in r.stderr, "a bad repository name is refused")
print("all passed")
