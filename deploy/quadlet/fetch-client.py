#!/usr/bin/env python3
"""Downloads the newest Windows client installer (the MSI and, when the release has one, the setup .exe) from a private GitHub repository's latest release into
CLIENT_MSI_DIR, so the app's download page can offer it (deploy/quadlet/README.md). Once the release
is in place, installers of older versions in that folder are removed.

Needs a fine-grained token with read access to "Contents" of that one repository, in the file
GITHUB_TOKEN_FILE (a Podman secret). The token is only ever sent to the GitHub API, never to the
download host, and is never printed. Standard library only.

  GITHUB_REPO        owner/name (required)
  GITHUB_TOKEN_FILE  default /run/secrets/github_token
  CLIENT_MSI_DIR     default /srv/client
  GITHUB_API         default https://api.github.com (the tests point it at a stub)
"""
import hashlib
import json
import os
import re
import sys
import urllib.error
import urllib.request

API = os.environ.get("GITHUB_API", "https://api.github.com").rstrip("/")
REPO = os.environ.get("GITHUB_REPO", "")
TOKEN_FILE = os.environ.get("GITHUB_TOKEN_FILE", "/run/secrets/github_token")
DEST = os.environ.get("CLIENT_MSI_DIR", "/srv/client")
NAME = re.compile(r"^wasted-youth-tracker[A-Za-z0-9_.-]*-\d+\.\d+\.\d+\.msi$")
# The setup launcher (one file that asks for administrator rights, then installs the MSI it carries).
SETUP = re.compile(r"^wasted-youth-tracker-\d+\.\d+\.\d+-setup\.exe$")


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def fail(msg):
    print("fetch-client: " + msg, file=sys.stderr)
    sys.exit(1)


def read_token():
    try:
        with open(TOKEN_FILE, encoding="utf-8") as f:
            token = f.read().strip()
    except OSError as e:
        fail("cannot read the token file %s: %s" % (TOKEN_FILE, e.strerror))
    if not token:
        fail("the token file is empty")
    return token


def api_request(path, token, accept):
    return urllib.request.Request(API + path, headers={
        "Authorization": "Bearer " + token,
        "Accept": accept,
        "X-GitHub-Api-Version": "2022-11-28",
        "User-Agent": "wyt-fetch-client",
    })


def get_json(path, token):
    try:
        with urllib.request.urlopen(api_request(path, token, "application/vnd.github+json"), timeout=30) as r:
            return json.load(r)
    except urllib.error.HTTPError as e:
        hint = " (token expired or without access to this repository?)" if e.code in (401, 403, 404) else ""
        fail("GitHub answered %d for %s%s" % (e.code, path, hint))
    except OSError as e:
        fail("cannot reach GitHub: %s" % e)


def get_asset(asset, token):
    """The asset API redirects to a signed storage URL: follow it without the Authorization header."""
    opener = urllib.request.build_opener(NoRedirect)
    req = api_request("/repos/%s/releases/assets/%d" % (REPO, asset["id"]), token, "application/octet-stream")
    try:
        return opener.open(req, timeout=60)
    except urllib.error.HTTPError as e:
        location = e.headers.get("Location")
        if e.code not in (301, 302, 303, 307, 308) or not location:
            fail("GitHub answered %d for asset %s" % (e.code, asset["name"]))
        plain = urllib.request.Request(location, headers={"User-Agent": "wyt-fetch-client"})
        return urllib.request.urlopen(plain, timeout=300)


def sha256_of(path):
    h = hashlib.sha256()
    with open(path, "rb") as f:
        for chunk in iter(lambda: f.read(1 << 20), b""):
            h.update(chunk)
    return h.hexdigest()


def main():
    if not re.fullmatch(r"[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+", REPO):
        fail("set GITHUB_REPO to owner/name")
    token = read_token()
    release = get_json("/repos/%s/releases/latest" % REPO, token)
    assets = {a["name"]: a for a in release.get("assets", [])}
    msis = [n for n in assets if NAME.match(n)]
    if len(msis) != 1:
        fail("expected exactly one wasted-youth-tracker-X.Y.Z.msi in release %s, found %d"
             % (release.get("tag_name"), len(msis)))
    setups = [n for n in assets if SETUP.match(n)]
    if len(setups) > 1:
        fail("expected at most one wasted-youth-tracker-X.Y.Z-setup.exe in release %s, found %d"
             % (release.get("tag_name"), len(setups)))
    for name in msis + setups:
        install(release, assets, name, token)
    # Only after every file of the release is in place: a failed fetch keeps what was there.
    remove_older(version_of(msis[0]))


def version_of(name):
    return tuple(int(n) for n in re.search(r"-(\d+)\.(\d+)\.(\d+)(?:-setup\.exe|\.msi)$", name).groups())


def remove_older(version):
    """The app only ever offers the highest version, so older installers just take up space."""
    removed = []
    for name in sorted(os.listdir(DEST)):
        path = os.path.join(DEST, name)
        if not (NAME.match(name) or SETUP.match(name)) or version_of(name) >= version or not os.path.isfile(path):
            continue
        try:
            os.remove(path)
            removed.append(name)
        except OSError as e:
            print("fetch-client: cannot remove %s: %s" % (name, e.strerror), file=sys.stderr)
    if removed:
        print("fetch-client: removed older installers: " + ", ".join(removed))


def install(release, assets, name, token):
    if name + ".sha256" not in assets:
        fail("release %s has no %s.sha256: refusing to install an unchecked file"
             % (release.get("tag_name"), name))

    with get_asset(assets[name + ".sha256"], token) as r:
        m = re.match(r"([0-9a-fA-F]{64})\b", r.read(4096).decode("ascii", "replace"))
    if not m:
        fail("cannot read the checksum file of %s" % name)
    want = m.group(1).lower()

    target = os.path.join(DEST, name)
    if os.path.isfile(target) and sha256_of(target) == want:
        print("fetch-client: %s is already up to date" % name)
        return
    os.makedirs(DEST, exist_ok=True)
    tmp = os.path.join(DEST, "." + name + ".part")
    h = hashlib.sha256()
    with get_asset(assets[name], token) as r, open(tmp, "wb") as out:
        for chunk in iter(lambda: r.read(1 << 20), b""):
            h.update(chunk)
            out.write(chunk)
    if h.hexdigest() != want:
        os.remove(tmp)
        fail("checksum mismatch for %s: not installed" % name)
    os.chmod(tmp, 0o644)
    os.replace(tmp, target)  # atomic: the app never sees a half-written file
    print("fetch-client: installed %s (%s)" % (name, release.get("tag_name")))

if __name__ == "__main__":
    main()
