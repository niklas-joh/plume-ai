# Release Process

## How releases work

This repo uses **trunk-based development** with **semantic-release**. You do not manage
versions, tags, changelogs, or release branches manually — everything is derived automatically
from your commit messages.

### The full flow

```
feature/* ──PR──▶ main
                    │
                    ▼ (batched — see "Triggering a release" below)
             release.yml runs
                    │
           reads conventional commits
           since last tag
                    │
         ┌──────────┴──────────────┐
         │ no feat/fix commits?    │ feat/fix commits?
         ▼                         ▼
       nothing                 semantic-release:
       happens                 1. bumps version (semver)
                               2. writes CHANGELOG.md
                               3. bumps plume.php (×2),
                                  readme.txt, package.json
                               4. builds plugin zip
                               5. commits "[skip ci]"
                               6. creates vX.Y.Z tag
                               7. creates the GitHub Release
                                  (a draft) with zip attached
                               8. after the Worker deploy and Pro
                                  upload succeed, the draft is
                                  published, which sends the plugin
                                  to WordPress.org
```

**You never touch versions, tags, or changelogs.**

---

## One release, three places

A release reaches three places: the production Worker, Freemius (Pro) and WordPress.org (Plume).
They are chained so that they cannot drift apart without the run saying so:

1. `semantic-release` makes the version, the tag and the GitHub release as a **draft**
   (`draftRelease` in `.releaserc.json`). WordPress.org does not start from a draft.
2. `deploy-worker` deploys the production Worker, and `upload-pro` uploads Pro to Freemius.
3. Only when both succeed does `publish-release` publish the draft. That is what starts
   `wporg-deploy.yml` (it fires when a release is published), which sends Plume to WordPress.org.
4. If anything in step 2 or 3 fails, the draft stays unpublished, the run is red, and
   `release-alert.yml` opens an issue labelled `release-failure`, assigned to the owner. Fix
   the cause and use **Re-run failed jobs** on the Release run. If you start a new Release run
   instead, it notices the unpublished draft (its tag is already on main), rebuilds Pro from the
   tag, deploys the Worker and publishes it, so nothing is left stranded.
5. If semantic-release crashes after it made the draft (for example in its closing comment
   step), the run only warns and carries on.

`release-alert.yml` also watches **WordPress.org Deploy** and the **Upload Pro zip** runs
(the one the Release run starts, and any started by hand), closes its issue when that workflow next succeeds, and posts to Slack if the repository
secret `RELEASE_ALERT_SLACK_WEBHOOK` is set. The one failure it cannot prevent is the final
WordPress.org push itself failing after the Worker and Pro are out. That is the safe order (the
Worker and Pro are ahead, never behind), and the alert tells you to re-run it.

---

## Triggering a release

Releases are **not triggered automatically on every merge to `main`**. Instead:

| Trigger | When | How |
|---|---|---|
| Weekly | Fridays at 11:00 Europe/Luxembourg | A Claude scheduled task starts **Run workflow**, bundling the week's merged PRs |
| Manual | Any time | Actions tab → **Release** → **Run workflow** |

The workflow has no GitHub schedule, because GitHub starts scheduled runs hours late. The weekly task
lives outside this repository. If it does not run, start the release by hand. It does not start the
workflow while a release summary PR is open.

A run exits cleanly if there are no releasable commits since the last tag —
no release is created and no version is bumped.

Before releasing, the workflow runs the full live test set against the real API, which spends
API credit. A failure, including an empty credit balance, stops the release until the workflow
is run again. Nothing is run when the release is held or there is nothing to release.

### Out-of-band (hotfix) release

If a critical fix needs to ship before Friday:

1. Merge the `fix(scope):` PR to `main` as normal.
2. Go to **Actions → Release → Run workflow** and click **Run workflow**.
3. Semantic-release reads all commits since the last tag (including the hotfix) and cuts
   a patch release.

---

## Commit message convention

Commit messages (and PR titles, which become the squash-merge commit) control versioning:

| Prefix | Example | Version bump |
|---|---|---|
| `fix(scope):` | `fix(api): handle rate limit errors` | patch `0.2.1` |
| `feat(scope):` | `feat(chat): add streaming support` | minor `0.3.0` |
| `feat!:` or `BREAKING CHANGE:` | `feat!: remove legacy endpoint` | major `1.0.0` |
| `chore:` / `docs:` / `refactor:` / `test:` | `chore(deps): update composer` | no release |

The scope is recommended: CI warns when it is missing.

---

## Multi-branch features

When a feature spans multiple branches, use an **umbrella branch**:

```
main
  └── feature/ai-streaming          ← umbrella; never merges to main until done
        ├── feature/ai-streaming-backend  → PR → feature/ai-streaming
        └── fix/streaming-timeout         → PR → feature/ai-streaming
```

When the whole feature is ready, open one PR from `feature/ai-streaming` → `main`
with a conventional PR title (`feat(chat): add streaming response support`).
The squash-merge produces one clean commit on main.

---

## Plume Pro zip

Each release also builds the Plume Pro zip with `bin/build-pro.sh`, as part of the
semantic-release prepare step. The script stamps the Freemius product id and public key
into the zip and fails the release if the stamp points moved, the Freemius SDK is missing
from the zip, or a secret is present. The zip is written to `dist-pro/`, kept as the
30 day `plume-pro-zip` workflow artifact, and never attached to the GitHub release.

### Uploading it to Freemius

This happens by itself, as a job of the same **Release** run. After semantic-release has made a
new version, the `upload-pro` job starts `freemius-upload.yml` and waits for it. That workflow
rebuilds the Pro zip from the release tag, checks it, uploads it to Freemius product 47394, and sets
the new version to **Released** so licence holders get the update. It is started with a dispatch
and not called as a sub-workflow, because the `freemius` environment's token does not reach a
called workflow. A Friday with nothing to publish makes
no zip, and the job is skipped.

- **Where the token lives.** The job runs in the `freemius` GitHub environment, which holds
  `FREEMIUS_DEPLOY_TOKEN` (the product's API Bearer Authorization Token). For an unattended
  run the environment must have **no required reviewers**, and its "Deployment branches and
  tags" rule must allow `main` only. That rule is what keeps the token away from other branches,
  because a branch can carry its own copy of a workflow. Set the branch rule first, check it
  (`gh api repos/niklas-joh/plume-ai/environments/freemius --jq .deployment_branch_policy`),
  and only then remove the reviewer.
- **Holding a version back.** Set the repository variable `FREEMIUS_AUTO_RELEASE` to `false`
  (Settings, Secrets and variables, Actions, Variables). The zip is still uploaded but stays
  pending, which no buyer can see, until you set it to Released in the Freemius dashboard.
  Remove the variable, or set it to `true`, to go back to releasing automatically. Turning it
  back on and re-running releases the version that was held, so clear a hold you want to keep
  in the dashboard instead.
- **Safe to repeat.** If the version is already on Freemius the workflow finds it and stops. A
  version left pending by an earlier failed run is released. A version that is already released
  or beta is never touched.
- **Retries.** The upload is tried up to three times, a minute apart, before the job fails.
- **If it still fails.** The Release run turns red and the WordPress.org publish does not happen
  (see "One release, three places" above). Fix the cause, then use **Re-run failed jobs** on
  that Release run. Two alert issues can open, one for Release and one for the upload; both close
  when the next run succeeds.
- **Rebuilding a zip.** The Release run always rebuilds the zip from the release tag before it
  uploads it. To do that by hand, for example for a version that is not on Freemius yet, run **Upload Pro zip to Freemius** from the Actions tab with `tag` set to the release
  tag (for example `v2.4.0`). It rebuilds the zip from that tag and uploads it. You can also
  give `run_id` to take the zip from an earlier Release run. A manual run needs one of the two.
- **The artifact** lasts 30 days, and a release only makes a zip when it publishes a version.

---

## WP.org SVN submission

Stable release deployment to WordPress.org is automated via `wporg-deploy.yml`.
It fires automatically on every stable (non-pre-release) GitHub Release.

Pre-release tags (`v0.3.0-beta.1`) publish a GitHub Release marked as pre-release
and are **not** deployed to WordPress.org.

### First-time setup

The plugin was approved on WordPress.org on 19 October 2026 (slug `plume`,
SVN `https://plugins.svn.wordpress.org/plume`, committer `niklasjohansson`).

Add these two repository secrets (Settings → Secrets and variables → Actions)
**before** the first release is cut:

| Secret | Value |
|---|---|
| `WPORG_USERNAME` | `niklasjohansson` |
| `WPORG_PASSWORD` | Your **SVN password**: profiles.wordpress.org → Edit Profile → Account & Security → SVN credentials. Your login password and application passwords do not work for SVN. |

### First WordPress.org release (2.0.0)

1. Add the two secrets above.
2. Merge the launch PR. Its squash commit must start with `feat(wporg)!:` (the `!`
   marks a breaking change, which bumps 1.x to 2.0.0). Check the commit message
   in GitHub's merge dialog before confirming.
3. Run **Actions → Release → Run workflow** (or wait for the Friday release).
4. The `v2.0.0` GitHub Release triggers **WordPress.org Deploy**, which commits
   the zip to `trunk/`, copies it to `tags/2.0.0/` and uploads `wp-org-assets/`
   to SVN `assets/`.
5. Check https://wordpress.org/plugins/plume/. Search results can take up to
   72 hours to update.

If the deploy job fails (for example, missing secrets), fix the cause and re-run
**WordPress.org Deploy** with tag `v2.0.0`. Re-running is safe.

### readme.txt and changelog

`readme.txt` controls the public plugin page, including its Changelog tab
(WordPress.org does not read `CHANGELOG.md`). On every release semantic-release
sets `Stable tag`, and `bin/readme-changelog.mjs` adds a Changelog entry built
from the new `CHANGELOG.md` section: new features, bug fixes and performance
items, without links, commit hashes or internal scopes (`ci`, `proxy`,
`telemetry`, `docs` and similar). Only the latest 10 versions are kept; older
ones stay in `CHANGELOG.md`, which the readme links to.

Each PR can say what site owners should read, Yoast style, in the `## Changelog`
section of its description (see `.github/pull_request_template.md`):

```
Changelog: See when your monthly credits reset, and get a warning before you run out.
Changelog: Choose which SEO and Images features you use, and see your choice on every screen.
```

The writing rules (what the person can now do, a verb first, no internal terms, never
implying the plugin was poor before) are in `.claude/CLAUDE.md`, "Writing the Changelog line".

A squash commit holds only the PR title, so these lines are read from the PR
description on GitHub, not from git (`bin/pr-changelog.mjs`: the PR number in the
commit subject, or else the PRs GitHub lists for the commit). The release uses them
instead of the PR title, as a New or Fix note.
`Changelog: none` leaves the PR out of the plugin page (it stays in `CHANGELOG.md`).
At release time a PR with no line falls back to its cleaned-up title, and so does
every PR if GitHub cannot be reached (the run logs a warning). The release summary
also uses the title of any `feat`, `fix` or `perf` PR with no line (unless its scope is
internal: `ci`, `docs` and so on), but names it in a warning and at the top of the review
PR, so you see the gap where you can act on it. To fix one, edit the description of the PR on
GitHub, even after it has merged, then run **Release summary** with "redraft" ticked.

Three signals decide which plugin page a note goes to, in this order (see "Which readme" in
`.claude/CLAUDE.md`):

1. A tag on the line, `Changelog (free):`, `Changelog (pro):` or `Changelog (both):`. It is an optional
   override for the mixed case and always wins.
2. The PR's `Plan:` line: `free` goes to Plume AI, `pro` to Plume Pro, `both` to both pages and `internal` to
   neither, so an internal PR publishes nothing. The line sits in the `## Plan and social` section that the
   PR template change adds. The Plan also decides where the plain PR title goes for a `feat`, `fix` or `perf`
   PR that has no Changelog line.
3. The files the PR changes, only when there is no Plan line (or it is blank, invalid, or on a PR merged
   before it existed): only Plume Pro files means Plume Pro, anything else means Plume AI, and a PR that
   changes files from both plugins must have a Plan or a tag.

The `Changelog target` job in `pr-title.yml` checks this on every PR. It fails for a tag or a `Plan:` value
it cannot read, and for an untagged line on a PR with no Plan that changes both plugins. It warns, and does
not fail, for `Plan: internal` with a filled Changelog line and for `Plan: free` on a PR that changes Plume
Pro files. A missing Plan line is not an error. The step summary says where each note goes and which signal
decided it. A line with no usable tag, or a Plan that cannot be read, at release time is treated as absent,
with a warning in the run.

To replace the generated text for a whole release, add your own notes
under a `= NEXT_VERSION =` heading in the Changelog section: the script then
leaves it alone and the release renames the heading to the real version and the release
date (see "Release date in the heading" below). The same heading works in Upgrade Notice, where only
the version is written. Plugin page images live in `wp-org-assets/`
(icons, banners, `screenshot-N.png` matching the readme's Screenshots captions)
and are synced on every deploy.

### Plume Pro readme

`plume-pro/readme.txt` has its own Changelog tab. Free and Pro share one version number, so on every
release `bin/readme-changelog-pro.mjs` adds an entry for that version, built from the PRs merged since the
previous release tag (passed in by semantic-release as `lastRelease.gitTag`). It takes the `Changelog (pro):`
and `Changelog (both):` lines of a PR of any type, so a `chore(pro)` PR counts, plus untagged lines on a PR
whose Plan is `pro` or `both` (or, with no Plan, that changes only Plume Pro files). A `feat`, `fix` or `perf`
PR with no line contributes its plain title under the same rule. The entry is a version line and bold `New features`, `Bug fixes` and
`Performance` headings with plain bullets: no area lines and no `New` or `Fix` labels. Its heading gets the release date like the Plume AI one.

- A release with no Plume Pro notes adds nothing to the Plume Pro readme, so its top entry stays at the older
  version.
- A hand-written `= NEXT_VERSION =` entry, or an entry for the version, in `plume-pro/readme.txt` is left
  alone, as for `readme.txt`. Never leave a hand-written `= NEXT_VERSION =` entry on `main`: it would win over
  the generated one at every release. Put the line in the PR description instead.
- The step never fails a release. A GitHub problem, a missing tag or any other error is a warning in the
  release log and leaves the file as it is.
- The Thursday release summary drafts this readme too (see "Release summary"), routing each note by the same
  three signals as the release: the tag, then the Plan, then the files. The release step is the fallback for a
  week with no approved summary.
  The Merge Gate's hold after an approved summary covers both readmes: it lasts while `readme.txt` or
  `plume-pro/readme.txt` on main still has a `= NEXT_VERSION =` entry, so a week with only Plume Pro notes holds
  shipping PRs until the release uses it.
- Descriptions are read when the release runs, and an author can still edit one after the merge. A `Plan:` line
  or a tag therefore decides where a note goes up to that moment, as the note text already did. Notes stay
  plain text and are checked for links either way.
- When GitHub cannot list the files of a PR that has no tag and no Plan, or the PR changes files that ship in
  both plugins, an untagged line goes to `readme.txt` with a warning in the log, as it did before targets
  existed. Set a Plan on the PR to avoid depending on that.

### Manual deploy / testing

You can trigger a deployment manually via the Actions tab:
select **WordPress.org Deploy** → **Run workflow** → supply the release tag (e.g. `v1.3.3`).

---

## Release summary

Before each Friday release an AI drafts the plugin page changelog and you review it. The review
happens in a pull request, because the release itself runs start to finish in one go (it picks
the version, tags and publishes in a single step) and cannot stop half way to ask for edits.
So the review comes first and the release follows it:

1. **Thursday 15:00 UTC** (or run **Actions → Release summary** by hand), `release-summary.yml`
   reads every `Changelog:` line merged since the last tag from the PR descriptions
   (`bin/readme-changelog-draft.mjs`; a PR with no line is named in the run log and in the review PR),
   asks Claude to turn them into final copy by the rules in `.claude/CLAUDE.md`, and opens a PR
   that adds a `= NEXT_VERSION =` entry to `readme.txt` and, when there are notes for Plume Pro, to
   `plume-pro/readme.txt`. Each entry opens with a one line summary of the release, above the detail.
   It is labelled `release-pending`, `risk:t2` and `needs-owner`. Nothing is drafted when nothing
   user-facing has merged.
2. **While that PR is open, and after you merge it until the release runs**, the Merge Gate holds PRs
   whose title is `feat`, `fix`, `perf` or a breaking change (`shipsInRelease` in `merge-gate.mjs`), so
   the summary cannot go stale. Other PRs (docs, tests, CI, refactors) merge as usual. Held PRs show
   `Held: release summary ...` and merge the next time the gate runs after the hold lifts (when a
   workflow it listens to finishes, or at the scheduled re-check, which can take hours). `release.yml`
   does nothing, and skips the Worker deploy, while the PR is open (it only leaves a warning in the run).
3. **You approve** by merging the PR, or **ask for changes** by editing `readme.txt` on its
   branch or commenting `@claude` on it. To start over, run the workflow with "redraft" ticked.
   To drop the summary and release with the generated notes, close the PR.
4. **Finish the release** with **Run workflow** on Release straight after you merge, or wait for the
   next Friday release. The release finds your `= NEXT_VERSION =` entry, leaves it alone and renames its heading
   to the version and date, which lifts the hold. If you must release without it, delete that entry from
   `readme.txt` on `main`. This is also the way out if the release finds nothing to release after you
   merged the summary.

Good to know:

- If the summary run itself fails (GitHub could not be read, or a draft had a link or the wrong layout),
  no summary PR is opened, so nothing holds Friday's release: it then goes out with the
  notes generated from the PR titles, unreviewed. Run **Release summary** again before Friday.
  Commits that belong to no PR (a push straight to `main`) are left out of the summary with a warning,
  whereas the release itself still uses their titles.

- The hold covers PRs the Merge Gate merges. PRs you merge by hand (T2) are not held, so check
  the summary still covers them. A `BREAKING CHANGE:` footer under a title that does not end in
  `!` is not detected either.
- The Merge Gate stops re-checking a PR after 14 days without an update; a held PR then waits
  for a push or a label change.
- The draft is checked before it reaches `readme.txt`: plain text only, no links, and the fixed
  layout. A draft that fails the check fails the workflow run, and nothing is opened. Run the
  workflow again to try once more. Questionable wording and overlong lines never fail the run:
  the review PR names them by file and line for the owner to judge.

Two drafts, one review PR. The script writes two input files, and the model writes a draft for each one that
exists:

| Input | Draft | Readme | Notes |
|---|---|---|---|
| `release-summary-input.md` | `release-summary-draft.md` | `readme.txt` (Plume AI) | `feat`, `fix` and `perf` PRs, grouped by area |
| `release-summary-input-pro.md` | `release-summary-draft-pro.md` | `plume-pro/readme.txt` (Plume Pro) | A PR of any type, flat, no areas, no labels |

Each note goes where the release would put it: the tag on the line, then the PR's `Plan:` line, then the files
the PR changes (see "Which readme" in `.claude/CLAUDE.md`). A `Plan: internal` PR is in neither input, and a
PR whose notes are all for the other page is left out of this one. A PR that changes files from both plugins,
with no Plan and no tag, is drafted for Plume AI only, with a warning. A PR with no line is named in the log
and in the review PR, whichever readme its title is drafted for. Notes that look like a link or address never reach
either input: the PR title stands in for them (for the model to reword), or they are left out, with a warning.
Both drafts pass the same checks (size limit, secret scan, fixed layout); `apply --pro` also
refuses area lines. The Plume Pro input is skipped while `plume-pro/readme.txt` on `main` already holds a
`= NEXT_VERSION =` entry, because the release would leave a new one alone. A week with notes for only one
readme drafts only that one, and the review PR changes only the files that have a draft.

Each readme entry is a version line and a list
grouped by area (Chat, SEO, Images and so on, in the order of `AREAS` in `bin/readme-changelog.mjs`, then
General), one note per line, such as `**Chat**: *New*: Message`. Features carry `*New*`, bug fixes `*Fix*`,
and performance notes carry no label. The writer (AI draft or the release's own fallback) sorts notes by the heading
they come under, so the labels cannot be missed or invented. The draft carries no date: the release
writes it into the heading. The readme carries no PR links, since site owners do not need
them. The GitHub Release page keeps the linked PR and commit for each change. Older entries in `readme.txt`
keep their earlier layout.

The summary changes the WordPress.org changelog only. `CHANGELOG.md` and the GitHub Release page
are still generated from the commits. The version is not known until the release runs, which is why
the entry uses the `NEXT_VERSION` heading rather than a file named after the version.

### Release date in the heading

`bin/stamp-changelog-heading.mjs` runs near the end of the release's prepare step. It gives the new
entry in both `readme.txt` and `plume-pro/readme.txt` the version and the release date, for example
`= 2.5.0 - 2026-12-18 =`. The entry has either the `= NEXT_VERSION =` heading (an approved summary
wrote it) or the plain `= 2.5.0 =` heading (the release wrote it from the commits). The date is the UTC
day the prepare step runs, in ISO form, and both readmes get the same one. Only the Changelog section is
dated: a `= NEXT_VERSION =` heading under Upgrade Notice becomes the plain version, because WordPress.org
reads versions there. A readme with no heading to stamp is fine and is only logged, as in a week with no
Plume Pro notes. A readme that cannot be read or written stops the release before anything is published,
because it would otherwise go out with its placeholder heading; the same goes for a hand-edited
placeholder heading the script cannot match. A leftover `Release Date: NEXT_DATE`
line from an older summary draft is removed. Running the script again changes nothing. To try it, run `node bin/stamp-changelog-heading.mjs --date 2026-12-18 2.5.0 <readme>`
on a temporary copy of a readme.

## Workflows in use

All files are in `.github/workflows/`.

| File | Trigger | Purpose |
|---|---|---|
| `ci.yml` | PR to `main`, or by hand | PHPCS, PHPUnit and JS/CSS lint for both plugins |
| `pr-checks.yml` | PR to `main` (not Markdown or docs only), or by hand | PHPStan, compatibility, audit, Semgrep, Plugin Check, Lighthouse, E2E, integration and live tests |
| `pr-title.yml` | PR to `main`, and on every title or description edit | Conventional Commit lint of the PR title, and a check of where the PR's Changelog line goes (Plume AI, Plume Pro or both) |
| `release-checks.yml` | PR that changes shipped files, called by `release.yml`, or by hand | Installs and upgrades the built plugins; before a release also compares Plume AI with the last release on popular themes and plugins |
| `merge-gate.yml` | PR changes, finished checks, issue changes and a schedule | Sets `gate/merge` and merges what it may |
| `pr-screenshots.yml` | Push to `main`, PR closed, or by hand | Keeps the baseline screenshots and prunes old ones |
| `claude-code-review.yml` | PR opened, or by hand | Automated code review |
| `batch-auto-fix.yml` | Dispatched after a review | Fixes review issues |
| `auto-fix-ci.yml` | `CI` fails | Fixes lint and test failures |
| `auto-fix-review-issue.yml` | Issue labelled | Queues one review issue for the batch fix |
| `claude.yml` | Comment, review or issue that mentions the agent | Claude Code agent tasks |
| `connected-check.yml` | By hand | Live tests on Claude connected in WordPress (spends API credit) |
| `deploy-proxy.yml` | Push to `main` that changes the Worker, or by hand | Deploys the dev Worker |
| `release-summary.yml` | Weekly (Thu 15:00 UTC), or by hand | Drafts the plugin page changelog as a PR for the owner |
| `release.yml` | `workflow_dispatch` (by hand, or the Friday Claude scheduled task) | Full semantic-release pipeline (draft release, Worker deploy, Pro upload, then publish); waits while a release summary PR is open |
| `freemius-upload.yml` | Started by `release.yml` (a dispatch it waits for), or by hand | Uploads the Pro zip to Freemius (can rebuild it from a tag) |
| `wporg-deploy.yml` | Stable release published, or by hand | Deploy ZIP + `wp-org-assets/` to WordPress.org SVN |
| `release-alert.yml` | Release, WordPress.org Deploy or Pro upload finishes | Opens or closes a `release-failure` issue; optional Slack post |
| `analytics-export.yml` | Daily, or by hand | Copies usage statistics to the warehouse |
| `mirror-wp-env-images.yml` | Daily, when the image list changes, or by hand | Keeps the wp-env Docker images in GitHub's registry |

## Deleted workflows (no longer needed)

The following were removed as part of the trunk-based migration:

- `build-release-branch.yml` — release branches no longer exist
- `tag-feature-merge.yml` — `merged/*` tags no longer exist
- `tag-release-merge.yml` — semantic-release creates tags directly
- `backfill-merged-tags.yml` — one-time utility, removed
- `backfill-semantic-tags.yml` — one-time utility, removed