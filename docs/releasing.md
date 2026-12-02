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

## What the tag does (CI)

Pushing the tag `vX.Y.Z` (step 7) runs `.github/workflows/release.yml`, one run for the whole
release. `X.Y.Z` must equal `version` in `client-rs/Cargo.toml`, or the MSI build fails.

1. **image** (`docker-image.yml`): builds `server/Dockerfile` (target `production`), checks it
   with `server/scripts/verify-prod-image.sh` and publishes it to GHCR with the workflow's
   `GITHUB_TOKEN`: `ghcr.io/<owner>/wasted-youth-tracker:X.Y.Z`, `:X.Y` and `:latest`.
2. **msi** (`client-msi.yml`): builds the Windows installer; it is signed only if the secrets
   `WINDOWS_SIGN_PFX_BASE64` and `WINDOWS_SIGN_PFX_PASSWORD` exist, otherwise it is UNSIGNED.
3. **release**: creates the GitHub Release "X.Y.Z" with `wasted-youth-tracker-X.Y.Z.msi` and its
   `.sha256` attached. The notes are the `## X.Y.Z` section of `CHANGELOG.md` (keep that
   heading), the image to pull, and an "unsigned" notice when applicable. Running the workflow
   again for the same tag replaces the files and notes.

After it is green: make the GHCR package public the first time (or `podman login ghcr.io` on the
host), pull the image and restart the Quadlet units (`deploy/quadlet/README.md`), and put the
`.msi` in the server's `CLIENT_MSI_DIR` folder, by hand or with the `wyt-fetch-client` unit, so
parents can download it from the app. If a step fails after the tag was pushed, fix it, merge the
fix to `master` as a follow-up commit, move the tag (`git tag -fa vX.Y.Z`, `git push --force
origin vX.Y.Z`) and the workflow runs again; nothing consumed the failed run.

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
