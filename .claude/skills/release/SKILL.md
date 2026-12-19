---
name: release
description: Use this skill to release Field Day Commander or to get dev ready for main. Triggers include a version bump, a release, tagging (vYY.MM.N), "ship it", "promote dev", "PR dev to main", "scan dev and open a PR into main", a request to run Sonar on dev and watch SonarCloud on the PR, or a pre-release, release candidate or "rc" image (vYY.MM.N-rc.K). It runs a local Sonar scan and Trivy on the lock files and the Docker image until clean, updates packages, opens the "Release vYY.MM.N" PR from dev into main and fixes what SonarCloud reports on it, bumps the version, and then fast-forwards main and tags. Never bump or tag without completing the earlier steps.
---

# Release

One flow takes `dev` from "finished work" to a tagged release on `main`. Run the steps in order. Don't skip or reorder them, and don't bump the version early.

1. Local Sonar scan, fixed until clean
2. Trivy on the lock files and the Docker image, fixed until clean
3. Package updates
4. Push `dev` and demo, open the `Release vYY.MM.N` PR
5. SonarCloud on the PR, fixed until clean
6. Version bump
7. Ship: fast-forward `main`, SonarCloud on `main`, tag, check the Windows installer
8. Open the next version on `dev`, demo and clean up

A **pre-release** (release candidate) skips all of this: see "Pre-release" at the end.

**Where to stop:** "promote dev", "PR dev to main" and similar requests stop after step 6, with the PR green and carrying the new version. A request to release, tag or ship runs all the way through. If a promote run already happened (`VERSION` on `dev` has no `-dev` suffix and no tag yet, and the PR is open), a release picks up at step 7, after checking that `dev` hasn't moved since: if it has, re-run steps 1–2 and 5 on the new commits.

Work in the **main checkout**. The `branch-workflow` skill covers the checkouts, merge rules and how to run PHP tooling. Run targeted tests while fixing things, and the full suite in parallel (see `branch-workflow`) before each merge into `dev`.

**Pushing:** invoking this skill is the user's request to push `dev` and `feature/demo-mode`, in steps 4, 5 and 6. Push `main` (step 7) and the tag only when the user asks for it in this session. Never force-push.

```bash
S=.claude/skills/release/scripts/sonar-local.sh
```

## 0. Prepare

```bash
git status --short                                   # must be clean
git switch dev && git pull --ff-only
git -C ../fielddaycommander-demo status --short      # must be clean
git fetch origin && git merge-base --is-ancestor origin/main dev && echo "main can fast-forward"
```

If either checkout has uncommitted changes, stop and ask.

If `main` can't fast-forward, it has a commit `dev` lacks, usually a merge commit left by GitHub's merge button. Check that it changes nothing (`git diff <commit>^2 <commit>` is empty, and its second parent is on `dev`). Then ask the user before merging `origin/main` into `dev` with `--no-ff`. That's the only time `main` merges into `dev`. If it changes files, stop and tell the user.

Work out the version. The scheme is `vYY.MM.N`, where `N` counts releases within the month.

Between releases, `VERSION` on `dev` names the next release with a `-dev` suffix (`26.12.1-dev`), so every build from `dev` reports the version it's heading for and sorts below it. Start from that number without the suffix. It was chosen when the last release shipped, so check it still fits: if its year and month aren't the current month, use `YY.MM.1` for the current month, and if `git tag` already has it, use the next free `N`. (`php artisan app:release` prints the same answer from the tags.) If `VERSION` has no `-dev` suffix and its number isn't tagged, a promote run already bumped it: see "Where to stop".

Fixes in steps 1–3 and 5 go on short branches off `dev` (`fix/sonar-<topic>`, `fix/deps-<pkg>`, `chore/deps-update`). Merge each into `dev` (`--no-ff` for one commit, squash for more), delete it, and bring `dev` into demo as the `branch-workflow` skill describes. Run `npm run build` there only if assets changed, `view:clear` or `optimize:clear` for view or config changes, and migrations only if the merge brought new ones.

## 1. Local Sonar scan (iterate until clean)

`sonar-local.sh` runs a throwaway local SonarQube server with SonarCloud's own **"Sonar way comprehensive"** profiles, so local results match SonarCloud's rules. Never scan with the community image's default profiles. `up` warns if SonarCloud's project uses anything other than comprehensive for a language:

```bash
$S up        # ~1 min the first time; reuses the server if it's already running
$S scan      # scans HEAD plus uncommitted changes; prints issues, hotspots and gap checks
$S cloud     # SonarCloud's gate and open issues for main
$S pr <n>    # waits for SonarCloud's analysis of a PR, then prints its gate and issues
```

Repeat until the scan shows **0 issues and 0 hotspots** and the "SonarCloud-only rule checks" print `none`:

1. Fix every reported issue. Severity doesn't matter: SonarCloud's Reliability gate fails on any minor bug.
2. Before fixing, check whether SonarCloud already has the finding Accepted or Won't fix:

   ```bash
   T=$(grep -E '^SONAR_TOKEN=' .env | cut -d= -f2- | tr -d '"')
   curl -fsS -u "$T:" "https://sonarcloud.io/api/issues/search?componentKeys=ckoval7_fd-commander&rules=<rule>&ps=50" \
     | jq -r '.issues[]|[.component,.line,.issueStatus,.resolution]|@tsv'
   ```

   If it does, add the matching `sonar.issue.ignore.multicriteria` entry to `sonar-project.properties` so the local scan agrees. Don't change the code.
3. For a finding that really is intentional, document it in `sonar-project.properties` and ask the user before marking it Won't fix. Don't mark it yourself. SonarCloud closes these through `issues/add_comment` and then `issues/do_transition` with `transition=wontfix`.
4. Run Pint and the targeted tests for each fix, then `$S scan` again.

Sonar-only fixes that nobody would notice don't get a changelog entry.

The local file's ignore entries hide findings from the local scan that SonarCloud still reports, because SonarCloud doesn't read `sonar-project.properties`. Some are broad (all of `app/Livewire/**`, `app/Http/**`), so expect step 5 to turn up findings in those paths.

The scan covers all of `dev`, so findings can be old. Hand-check what `dev` changed since `main` (`git diff --stat origin/main..dev`) for rules the local analyzers miss:

- `.github/workflows/*.yml`: permissions set per job, not at the top level (`githubactions:S8264`/`S8233`)
- `.sh` files: `$1` and other positional parameters used directly in a function instead of assigned to a `local` first (`shelldre:S7679`, accepted for the one-line log helpers in `deploy.sh` and `update.sh`), unused `local` variables, repeated string literals, `curl -L` without `--proto '=https' --tlsv1.2`, `install -m 755`
- PHP closures and methods: unused parameters (`php:S1172`)
- Views: `@click`, `x-on:click` or `wire:click` on `<div>`, `<tr>`, `<li>`, `<span>`, `<svg>` or `<img>`. Use a native `<button>`.
- `role="dialog"` (`Web:S6819`): use a native `<dialog class="modal">` with `showModal()`.
- `alt` text that repeats "photo", "image" or "picture" (`Web:S6851`)

Known false positive: the HTML analyzer parses `<html>`, `<body>` and similar tag names inside a CSS or HTML comment as real markup, then reports `Web:PageWithoutTitleCheck` and `Web:S5254` on a page that already has a `<title>` and `lang`. Reword the comment so it doesn't contain the tag.

## 2. Trivy (iterate until clean)

```bash
docker pull -q aquasec/trivy:latest
docker run --rm -v "$PWD":/project:ro -v fielddaycommander_sail-trivy-cache:/root/.cache/trivy \
  aquasec/trivy:latest fs --scanners vuln --quiet \
  --skip-files /project/vendor/mockery/mockery/docs/requirements.txt \
  --skip-dirs /project/storage --skip-dirs /project/node_modules --skip-dirs /project/vendor \
  /project
```

This scans `composer.lock` and `package-lock.json`. The Mockery docs file is excluded on purpose (see the comment in `docker-compose.sail.yml`).

To fix a vulnerability, upgrade the affected package on a `fix/deps-<pkg>` branch: `composer update vendor/pkg --with-dependencies`, or for npm follow the lock-file rules in step 3. Re-scan until both targets show `0`. Commit as `fix(deps): upgrade <pkg> to <ver> (<CVE or GHSA id>)`, and run `$S scan` again if the upgrade changed code.

### The Docker image

The lock-file scan doesn't see what the image adds on top of the app: the Debian packages in the FrankenPHP base image, the FrankenPHP binary with its Caddy and Go modules, PHP itself, and the extensions and `supervisor` that the Dockerfile installs. Build the production image the way CI does and scan it too:

```bash
docker build --pull -t fdc-release-scan .
docker run --rm -v /var/run/docker.sock:/var/run/docker.sock \
  -v fielddaycommander_sail-trivy-cache:/root/.cache/trivy \
  aquasec/trivy:latest image --scanners vuln --quiet --ignore-unfixed fdc-release-scan
docker image rm fdc-release-scan
```

`--pull` builds on the base image tag as the registry has it now, which is what the tag's CI build will get. The tag is pinned by name, not digest, so upstream can rebuild it between releases. `--ignore-unfixed` leaves out findings that have no fixed version anywhere, because nothing in this repository can clear them.

Fix what it reports by where it comes from:

- **Debian packages from the base image:** check whether `dunglas/frankenphp` has published a newer build of the same tag (the `--pull` build already uses it) or a newer FrankenPHP release (step 3). If neither has the fix yet, tell the user which packages and CVEs are open and ask whether to wait or ship. Don't add `apt-get upgrade` to the Dockerfile without asking.
- **FrankenPHP, Caddy, Go modules or PHP:** these come with the FrankenPHP release, so upgrade it as step 3 describes.
- **PHP extensions or `supervisor`:** these come from the Dockerfile's own install step, and a `--pull` rebuild usually picks up the fixed versions.

Re-scan until the image shows `0` too, or until the user has decided on what's left. The PR's Checks section (step 4) reports the image result next to the lock-file results.

## 3. Update packages

On a `chore/deps-update` branch off `dev`. Run Composer in a one-off container (host PHP is too old):

```bash
run() { docker run --rm -v "$PWD":/var/www/html -w /var/www/html -u 1000:1000 \
  -e DEMO_MODE=false -e DB_CONNECTION=sqlite --entrypoint "$1" sail-8.4/app "${@:2}"; }
run composer outdated --direct      # list available updates first
run composer update                 # updates within the existing constraints only
```

For npm, the lock file must pass `npm ci` with npm 10, because deploys use npm 10:

```bash
npx -y npm@10.8.2 update || npx -y npm@11 update     # npm 10 crashes with "edgesOut"? Use 11.
mkdir -p ~/.cache/fdc-npmci && cp package.json package-lock.json ~/.cache/fdc-npmci/
npx -y npm@10.8.2 ci --ignore-scripts --prefix ~/.cache/fdc-npmci
npx -y npm@10.9.4 ci --ignore-scripts --prefix ~/.cache/fdc-npmci
npm run build
```

Neither Composer nor npm tracks FrankenPHP or the Dockerfile's build images, so check those by hand:

- **FrankenPHP:** compare the pinned version with the newest release on [php/frankenphp](https://github.com/php/frankenphp/releases). It's pinned in three places, and all three move together on a `chore/deps-frankenphp` branch: the `dunglas/frankenphp:<version>-php8.4` base image in `Dockerfile`, `FRANKENPHP_VERSION` in `deploy.sh` (which `update.sh` reads), and `FRANKENPHP_VERSION` with `FRANKENPHP_SHA256` in `windows/build-installer.sh`. Take the SHA-256 from the release asset's `digest` on GitHub, as `frankenphp_asset_sha256` in `deploy.sh` does. A FrankenPHP release that carries PHP or Go security fixes gets a **Security** changelog entry.
- **Windows installer downloads:** check the other pins in `windows/build-installer.sh` (WinSW and the Visual C++ runtime) the same way.
- **Build images:** `composer:` and `node:` in `Dockerfile` only build `vendor/` and `public/build` and don't ship, but move them to the newest patch release of the same major version.

- **Major version bumps** change the dependencies, so the user must approve them. A new PHP minor version in the base image tag (`php8.4` to `php8.5`) counts as one. List them with what would change, ask, and only bump the ones they approve.
- **Testing:** run the targeted tests for the areas the updated packages touch. Livewire and maryUI updates need tests that exercise components. Then run the full suite in parallel before merging the updates into `dev`.
- **Re-scan:** run both Trivy scans again (lock files and image), and `$S scan` too if updates changed any code, such as published vendor assets or config.
- **Commit:** `chore(deps): update composer and npm packages`. Merge into `dev` and demo.

## 4. Push and open the PR

```bash
git push origin dev
git -C ../fielddaycommander-demo push origin feature/demo-mode
gh pr list --base main --head dev
```

If a push is rejected because the remote moved, stop and tell the user. Don't pull, rebase or force-push without asking.

The PR is titled `Release vYY.MM.N`, with the version from step 0. If one is already open, the push has updated it; fix its title if it names a different version (`gh pr edit <n> --title "Release vYY.MM.N"`). Otherwise:

```bash
gh pr create --base main --head dev --title "Release vYY.MM.N" --body-file <scratchpad>/pr.md
```

Build the body from **Unreleased** in `CHANGELOG.md`: a short highlights list, then a Checks section with the local scan and both Trivy results (lock files and image). End it with the PR attribution lines from the system reminder.

## 5. SonarCloud on the PR

```bash
$S pr <number>     # waits for the SonarCloud check on the PR head, then prints gate, issues, hotspots
```

Run it in the background, and don't pipe it through `tail` or `head`, which hides its exit code. It exits 0 only when the gate is `OK` with 0 open issues and 0 hotspots. Fix what it reports as in step 1 (on a branch, into `dev` and demo), push again, and re-run until it passes.

When SonarCloud flags something the local scan missed for a reason other than the local ignore entries, add the rule to the hand checks in step 1, and to `sonarcloud_gap_checks` in the script if it's greppable.

## 6. Version bump

Once both PR checks pass (`gh pr checks <number>`):

1. Re-check the version from step 0. If the month has rolled over or a tag has taken that number, work it out again and retitle the PR.
2. `git switch -c release/vYY.MM.N` off `dev`.
3. Check **Unreleased** in `CHANGELOG.md` against `git log --no-merges <last tag>..dev`. Every change a user or self-hoster would notice needs an entry, including this release's own fixes and package updates, following the Changelog section of `CONTRIBUTING.md`. A fix for a bug that never reached a release gets no entry. Write new entries through the `docs-prose` skill. Then read the whole section once as a release note and have the prose writer fix anything its Changelog entries rules catch: the same change in two entries, entries that contradict each other, **Fixed** entries for features new in this release, and several bullets about one screen. If the section is empty, ask whether there's anything to release.
4. Change exactly three files:
   - `VERSION`: the new version, without the `v` or the `-dev` suffix (`26.12.1-dev` becomes `26.12.1`)
   - `charts/fd-commander/Chart.yaml`: `appVersion: "YY.MM.N"`. Leave the chart's own `version:` alone: the Docker image workflow publishes the chart at the tag's version, and fails if `appVersion` doesn't match the tag. If this release changes anything hosting relies on (`values-hosted.yaml`, `setup:apply`'s file format, sign-in link signatures, or the `system_config` and `events` columns), raise `fieldday.tools/hosted-contract` in the same file and tell the user, since hosted Field Day Commander won't offer the release until it supports the new number.
   - `CHANGELOG.md`: rename `## Unreleased` to `## YY.MM.N - YYYY-MM-DD` and add a fresh, empty `## Unreleased` above it.
5. Commit as `chore(release): vYY.MM.N`, merge into `dev` with `--no-ff`, delete the branch, and bring `dev` into demo.
6. Push both branches, then run `$S pr <number>` again until it passes on the bump commit.

A fix that lands after the bump but before the release goes out belongs to this version: put its changelog entry in the `YY.MM.N` section, not Unreleased.

For "promote dev", stop here and report: the PR link, the SonarCloud gate, the Trivy result, the version, and what was fixed. Run `$S down` first.

## 7. Ship

Never merge the PR with GitHub's buttons. Squash, merge commit and rebase all leave `main` with commits `dev` doesn't have, which breaks the next fast-forward. `main` only ever fast-forwards to `dev`; GitHub marks the PR merged once `main` contains its head.

1. Fast-forward `main` to `dev`: `git switch main && git merge --ff-only dev`, then `git switch dev`. If it doesn't fast-forward, go back to step 0's check.
2. Push `main` when the user asks for it. Otherwise tell them `main` is ready to push and stop.
3. Wait for SonarCloud's analysis of the new `origin/main` HEAD. `$S cloud` prints the revision of the last analysis; it must match `origin/main` and show gate `OK` with 0 open issues. If it doesn't, fix on a branch off `dev` and go back to step 4.
4. Create the annotated tag on `main`'s HEAD: `git tag -a vYY.MM.N -m vYY.MM.N`. Push it (`git push origin vYY.MM.N`) only when the user asks. The tag builds and publishes the Docker image and the Windows installer.
5. Once the tag is pushed, check the Windows installer reached the release. The `Windows installer` workflow builds it (about 5 minutes) and attaches it to the tag's release, or creates a draft release with the tag's changelog notes if none exists yet:

   ```bash
   gh run watch --exit-status "$(gh run list --workflow windows-installer.yml --event push --limit 1 --json databaseId --jq '.[0].databaseId')"
   gh release view vYY.MM.N --json isDraft,assets --jq '{isDraft, assets: [.assets[].name]}'
   ```

   The assets must be `field-day-commander-server-setup.exe` and `field-day-commander-server-setup.sha256`, with no version in either name: the website's Download page links to them under `releases/latest/download/`, which only works when the names stay the same from release to release. If the run failed, read its log (`gh run view <id> --log-failed`), fix on a branch off `dev`, and tell the user: the installer is missing from this release until a rerun (`gh run rerun <id>`) or the next tag. If it made a draft, tell the user to title and publish that draft rather than creating a new release for the tag, which would leave two.
6. Once the `Docker image` run for the tag has passed (watch it as the Pre-release section shows), scan the published image with step 2's `trivy image` command, using `ghcr.io/ckoval7/fielddaycommander:YY.MM.N` in place of `fdc-release-scan` and without the socket mount. If it shows something step 2's scan didn't, the base image changed between the two. Tell the user what's open: the fix ships in the next release.

## 8. Open the next version, demo and clean up

As soon as the tag exists, move `dev` on to the next version so nothing built from `dev` reports the number just released:

1. Work out the next number: `YY.MM.(N+1)` for the version just tagged. Don't skip ahead to next month even if the release is late in the month; step 0 renumbers it if the next release slips into a new month.
2. `git switch -c chore/next-version dev`, set `VERSION` to `YY.MM.(N+1)-dev`, and change nothing else. `Chart.yaml`'s `appVersion` stays at the release just tagged: the chart's `image.tag` defaults to it, so a chart installed from a `dev` checkout still pulls an image that exists. `CHANGELOG.md` already has its empty **Unreleased** section from step 6.
3. Commit as `chore(release): open YY.MM.(N+1) on dev`, merge into `dev` with `--no-ff`, and delete the branch. `main` stays on the tag; it picks this commit up at the next release's fast-forward, which is when step 6 replaces it.
4. Push `dev` only when the user asks, as for `main` in step 7.

Then bring `dev` into `feature/demo-mode` and rebuild, following the `branch-workflow` skill, and remove the scan server:

```bash
$S down
```

## Pre-release

A pre-release tag on `dev` publishes a Docker image for testing the next release early. It's a tag only: no Sonar or Trivy run, no package updates, no PR, no version bump and no changelog change.

1. Run step 0's first two commands, so `dev` is clean and matches `origin/dev`. The tag must be on `origin/dev` (or `origin/main`), or the image workflow fails.
2. Work out the number the next release will get: `VERSION` on `dev` without its `-dev` suffix, checked against the month and tags as in step 0. Then `K`: one more than the highest existing `vYY.MM.N-rc.K` for that number (`git tag -l 'vYY.MM.N-*'`), starting at 1. `-beta.K` and `-alpha.K` also work, but use `-rc.K` unless the user asks.
3. `git tag -a vYY.MM.N-rc.K -m vYY.MM.N-rc.K` on `dev`'s HEAD. Push it (`git push origin vYY.MM.N-rc.K`) only when the user asks.

The `Docker image` workflow publishes `:YY.MM.N-rc.K` and moves `:next`, stamping the tag's version into the image's `VERSION`. It never moves `:latest` or `:YY.MM`. It also pushes the Helm chart at `YY.MM.N-rc.K` (appVersion set to the tag), which Helm skips unless asked for by version or with `--devel`. Hosted Field Day Commander records it, and offers it to staff only while its Release candidates setting is on. The `Windows installer` workflow ignores pre-release tags. Check the run with:

```bash
gh run watch --exit-status "$(gh run list --workflow docker-image.yml --event push --limit 1 --json databaseId --jq '.[0].databaseId')"
```
