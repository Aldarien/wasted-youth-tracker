# Releasing

Branching model: gitflow. `master` is release-only (nothing is committed to it directly), work
lands on `develop` through `feature/*` branches merged with `--no-ff`, and every release is cut
as a single squashed commit on `master`, tagged `vX.Y.Z`.

## Steps

1. Make sure `develop` is green (server CI, client CI) and the working tree is clean.
2. Cut the release branch:
   ```
   git switch -c release/0.2.0 develop
   ```
3. Release prep only on this branch (version bumps, changelog, last-minute fixes). Commit them normally.
4. Squash everything the release adds on top of `master` into one commit and land it on `master`:
   ```
   git switch master
   git merge --squash release/0.2.0
   git commit -m "Release 0.2.0"
   git tag -a v0.2.0 -m "Release 0.2.0"
   ```
   `master` history is then a clean sequence of releases.
5. Merge back into `develop`. The squashed `master` commit has different content lineage than the
   release branch, so merge the **release branch**, not `master`:
   ```
   git switch develop
   git merge --no-ff release/0.2.0
   ```
   If the squash causes conflicts here, resolve them keeping `develop`'s version of the code and
   the release-prep changes (version, changelog).
6. Delete the release branch: `git branch -d release/0.2.0` (use `-D` if git does not see it as
   merged into `master` because of the squash; it is merged into `develop`).
7. Push `master`, `develop` and the tag: `git push origin master develop v0.2.0`.

## Docker image (CI)

Pushing a tag matching `v*` triggers `.github/workflows/docker-image.yml`. It builds
`server/Dockerfile` (context `server/`) and pushes to GHCR using the workflow's `GITHUB_TOKEN`
(`packages: write`):

- `ghcr.io/<owner>/wasted-youth-tracker:0.2.0`
- `ghcr.io/<owner>/wasted-youth-tracker:0.2`
- `ghcr.io/<owner>/wasted-youth-tracker:latest`

Note: the current `server/Dockerfile` only provides the PHP runtime (the compose setup mounts the
source at `/app`); it does not copy application code. Extend it with `COPY` and
`composer install --no-dev` before relying on the published image to run standalone.

## Windows client release (MSI)

The client has its own tag, `client-vX.Y.Z`, and its version must equal `version` in
`client-rs/Cargo.toml` (the workflow fails otherwise). Pushing it runs `client-release.yml` (which calls `client-msi.yml`): build the
MSI, then create a GitHub Release "Windows client X.Y.Z" with `wasted-youth-tracker-X.Y.Z.msi` and
its `.sha256` attached; the notes are the `## X.Y.Z` section of `CHANGELOG.md` (keep that
heading), plus an "unsigned" notice when no signing secrets are set. Copy the `.msi` into the
server's `CLIENT_MSI_DIR` folder so parents can download it from the app. The release is only
verified by running it once: push `client-v0.1.0` and check the Releases page.

## Dependency audit policy

CI runs `composer validate --strict` and `composer audit` (see `.github/workflows/server.yml`),
so a known advisory in any locked package, dev packages included, turns the build red.

- Fix an advisory by updating the package (`composer update <pkg> --with-dependencies`),
  running the test gate and e2e, and committing `composer.lock` separately from code changes.
- Do not add `--ignore-id`, `audit.ignore` or `--no-audit` to silence one without a written
  reason (advisory id, why it does not apply, who re-checks and when) next to the flag in the
  workflow or `composer.json`.
- `composer.json` carries `description` and `license` (GPL-3.0-only, matching `LICENSE`);
  `--strict` fails without them.
- Advisories are published continuously, so a green build can turn red with no code change.
  Run `composer audit` in `server/` before tagging a release.
