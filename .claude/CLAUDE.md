# Plume — Repo-Specific Agent Instructions

> This file adds rules specific to the `niklas-joh/plume` repository.
> It extends (and does not replace) the shared WordPress profile in `CLAUDE.md` → `.agents/profiles/wordpress/AGENTS.md`.

---

## Local Setup (fresh clone)

```bash
npm install   # installs dependencies AND the pre-commit hook via the prepare script
composer install
```

The pre-commit hook (`scripts/pre-commit`) automatically runs `npm run build` and stages
the compiled `assets/` whenever `src/` files are committed. No manual build step needed.

---

## Git & GitHub Workflow

### Branch Protection — Never Commit to `main`

`main` is a protected branch. **All changes must go through a pull request.**

- Always create a feature branch before writing any code:
  ```bash
  git checkout -b feat/short-description   # new feature
  git checkout -b fix/short-description    # bug fix
  git checkout -b chore/short-description  # maintenance
  ```
- Never run `git push origin main` directly.
- Never use `git commit --amend` on commits that have already been pushed to a remote branch.

### Pull Request Rules

- **All PRs target `main` directly.** There is no `develop` branch.
- PR title **must** follow Conventional Commits — CI enforces this via `commitlint`:
  `feat(scope):`, `fix(scope):`, `chore(scope):`, `docs(scope):`, `refactor(scope):`, `test(scope):`
  Scope is strongly recommended (CI warns if absent). A PR title that is not a valid
  conventional commit will cause the "Commit convention (PR title)" check to fail.
- Include a short summary and a test plan in the PR body.
- Fill in the `## Changelog` section of `.github/pull_request_template.md` for every `feat`, `fix` or `perf` PR:
  one `Changelog: <sentence>` line per change a site owner would notice, in plain British English
  without jargon, file names or issue numbers (e.g. `Changelog: You can now see when your monthly
  credits reset.`). Write `Changelog: none` when site owners will not notice the change. The squash
  commit carries the PR description, and the release copies these lines to the WordPress.org
  changelog in `readme.txt`; without one it falls back to the PR title.
- Merging follows `.claude/rules/autonomy-policy.md` and is enforced by the **Merge Gate** (`.github/workflows/merge-gate.yml`, required status `gate/merge`):
  - Every PR gets exactly one `risk:t0|t1|t2` label. Sensitive paths (Worker, Payments/Tiers/Proxy/DB, CI, `uninstall.php`, release pipeline) must be `risk:t2`.
  - The gate passes T0/T1 PRs once the Claude review has completed and no `code-review` + `blocking` issue is open. Once the required CI checks are green it **squash-merges the PR itself** (guarded by the head SHA); agents never merge by hand.
  - T2, `needs-owner` and `agent:blocked` PRs never pass the gate. The owner reviews and merges them.

### Commit Message Convention

Follow [Conventional Commits](https://www.conventionalcommits.org/):

```
<type>(<optional scope>): <short summary>

[optional body]
```

Examples:
- `feat(chat): add streaming response support`
- `fix(api): handle missing API key gracefully`
- `chore: bump version to 0.3.0`

### Pick the type by what ships, not by what you did

`semantic-release` turns `feat` into a minor release and `fix`/`perf` into a patch, whatever the scope.
`feat(ci):` or `fix(ci):` therefore still bumps the plugin version and writes a changelog entry.
Changes that do not alter the shipped plugin zip must use a non-releasing type:

- CI workflows, `.github/` scripts, screenshot/gallery tooling, release tooling: `ci(scope):`
- Tests only: `test(scope):`; dev-only docs: `docs(scope):`; repo housekeeping: `chore(scope):`
- Use `feat`/`fix` only when a site owner or the plugin's behaviour changes.

Check the PR title against `.releaserc.json` before opening the PR. The squash commit takes the PR title,
so fixing it after merge is too late. See *Release Process → How it works* for the full type-to-release mapping.

---

## Agent Artifacts & Handoff Documents

All transient files created by agents MUST go in `.artifacts/` — this directory is gitignored and never committed.

| Sub-directory | Use |
|---|---|
| `.artifacts/reports/` | Handoff documents, review reports, JSON exports |
| `.artifacts/screenshots/` | Playwright screenshots, visual comparisons |

**Never write handoff docs, plans, or reports to the repository root or any tracked directory.**

Create the directories if missing:
```bash
mkdir -p .artifacts/reports .artifacts/screenshots
```

---

## GitHub Label Permissions

The following label-related MCP tools are explicitly allowed in `.claude/settings.json`:

| Tool | Purpose |
|---|---|
| `mcp__github__create_label` | Create labels like `auto-fix`, `code-review`, `blocking`, `enhancement` when they don't yet exist |
| `mcp__github__update_label` | Update label colour/description if needed |
| `mcp__github__list_labels` | Check which labels already exist before creating |
| `mcp__github__add_labels_to_issue` | Apply `auto-fix` (and others) to issues created by the code-review workflow |
| `mcp__github__remove_labels_from_issue` | Remove labels when triaging or resolving issues |

**`mcp__github__delete_label` is intentionally NOT allowed.**
Label creation was originally blocked by a missing permission (see issue #34).
The solution was to add `create_label` — not `delete_label`. Deleting labels
is destructive (it removes them from all issues/PRs in the repo) and is never
needed by the automated review or auto-fix workflows. The `auto-fix` label
used by `.github/workflows/auto-fix-review-issue.yml` only needs to be
*created* and *applied* — never deleted.

---

## Writing PRs and messages

- Refer to PRs by number (`#1234`), never by internal plan labels such as `S1` or `E2`. The
  owner does not know those labels.
- Never mention the owner's local test environments or staging sites in PR descriptions or
  messages.

---

## Release Process

Releases are fully automated via `semantic-release`. Agents must never trigger a release
without explicit user instruction.

### How it works

1. All PRs target `main` directly and are merged as **squash merges**.
   The squash commit message = the PR title, which must be a valid Conventional Commit.
2. `release.yml` runs `npx semantic-release` on a schedule (see `RELEASING.md` for the cadence) or by manual dispatch. Merging to `main` does not release by itself. **Exception:** `deploy-proxy.yml` deploys the **dev** Worker on every push to `main` that touches `plume-proxy/`, which is why such PRs are T2. The production Worker is deployed by `release.yml`.
3. `semantic-release` reads commit messages since the last `vX.Y.Z` tag to determine
   whether a release is warranted and what version bump to apply:
   - `feat(scope):` → minor bump
   - `fix(scope):` / `perf(scope):` → patch bump
   - Breaking change (`!` or `BREAKING CHANGE:`) → major bump
   - `chore:`, `docs:`, `test:`, `refactor:`, `style:`, `build:`, `ci:` → **no release**
4. If a release is warranted, `semantic-release` automatically:
   - Updates the version in `plume.php` (header + constant), `readme.txt`, `package.json`
   - Writes `CHANGELOG.md`
   - Commits those changes back with `[skip ci]` to prevent an infinite loop
   - Creates a `vX.Y.Z` tag
   - Builds a plugin zip into `dist/`
   - Publishes a GitHub Release with the zip attached

### Agent rules

- **NEVER bump versions manually** (no `sed`, no `npm version`, no hand-editing version strings).
  `semantic-release` owns all version state.
- **NEVER push `v*` tags directly.** Tags are created by `semantic-release` during the scheduled release.
- **NEVER trigger `release.yml`** or any release workflow without explicit user instruction.
- The `[skip ci]` commit that `semantic-release` pushes back must never be amended or force-pushed.

### Worker deploys

Worker deploys are part of the normal process (dev on merge to `main`, production in
`release.yml`). Do not warn about them in PR descriptions or messages, and do not ask the
owner to confirm them. Agents still never run a deploy command or dispatch a deploy workflow
themselves.

### PR targets

- All work (features, fixes, chores): PR targets `main`
- There is no `develop` branch

---

## Review / Auto-fix Contract

Every open `code-review` issue for a PR is either auto-fixed or reported as **not fixed
with a reason**. Nothing is silently skipped, and the bots must never say "Skipped: none"
while open review issues remain.

- The review queues every issue by default. It may exclude one only for (a) an external
  value or business decision, or (b) a genuinely large change (advisory). "Needs CI" and
  "needs human review" are not valid reasons.
- An exclusion is recorded on the issue when it is created: label `needs-manual-fix` plus a
  body line `**Not auto-fixed:** <reason>`. The batch auto-fix also applies the label to
  issues it could not fix, so a re-run does not re-queue them.
- Queueing, outcomes and reports are computed deterministically (no LLM prose) by
  `.github/scripts/autofix-status.mjs`, which always runs from a default-branch copy. The
  PR gets exactly ONE edit-in-place status comment (marker `plume-review-status`): the
  review posts the queued view, the batch run rewrites it with Fixed (each with a short
  summary: the model's line in `/tmp/autofix-summary.tsv`, else the commit subject, else
  the issue title) / Not fixed (with reason) / Not queued by review (with reason). Summaries
  are display text only and never decide Fixed. Legacy `plume-review-queue` and
  `plume-autofix-report` bot comments are upgraded or deleted automatically.
- Review and reporting stay non-blocking, and review triggers on `opened` only (no loops).
- `auto-fix-review-issue.yml` (label path) does not yet follow this contract: it can close
  an issue it could not fix. Tracked as a follow-up.

---

## Code Documentation — @since Tags

The `@since` PHPDoc tag marks the version in which a method or class was introduced.
**The next release version is unknown until `semantic-release` runs**, so agents must
never guess it. Use the following rules without exception:

- **New or unreleased code**: always write `@since NEXT_VERSION` (the exact literal string).
  `semantic-release` runs `bin/stamp-since-tags.sh` during the release pipeline, which
  replaces every `@since NEXT_VERSION` with the real version (e.g., `@since 1.9.0`)
  before the release commit is created.
- **Already-released code**: leave the existing `@since x.y.z` unchanged. Never alter it.
- **Never write `@since 1.0.0`** (or any other guessed version) for new code.
