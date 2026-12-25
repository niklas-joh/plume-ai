# File Hygiene — Agent Artifacts

## Rule: All agent-generated files go in `.artifacts/`

Agents MUST save all transient files to `.artifacts/` in the repository root.
This directory is gitignored. Nothing in it is ever committed.

### Sub-directories

| Sub-directory | Use |
|---|---|
| `.artifacts/screenshots/` | Playwright screenshots, MCP browser captures, visual comparisons |
| `.artifacts/reports/` | File-based review reports, HTML diffs, JSON exports |

### Naming convention for screenshots

```
{timestamp}-{context}-{breakpoint}.{ext}
```

- `timestamp`: `date +%Y%m%d-%H%M%S` — always first, enables chronological sorting and bulk deletion
- `context`: what is being reviewed (e.g. `review-homepage`, `verify-blog-grid`, `coder-site-editor`)
- `breakpoint`: viewport width in px (e.g. `1280`, `900`, `375`) or `full`
- `ext`: `jpeg` for screenshots, `png` for diagrams/overlays

Example: `.artifacts/screenshots/20260323-143022-review-homepage-1280.jpeg`

### Create the directories if missing

Paths are relative to the repository root, so this works on any machine, in cloud sessions and in CI:

```bash
ROOT="$(git rev-parse --show-toplevel)"
mkdir -p "$ROOT/.artifacts/screenshots" "$ROOT/.artifacts/reports"
```

### Cleanup policy

Each agent deletes **only the specific files it created**, never a wholesale directory wipe.
This is safe for parallel agents. At task completion, delete only files you saved:

```bash
# List the exact files you created and delete only those
rm -f .artifacts/screenshots/20260323-143022-review-homepage-1280.jpeg
rm -f .artifacts/screenshots/20260323-143055-verify-blog-grid-375.jpeg
```

**Never** run `rm -f .artifacts/screenshots/*` — other agents may be running concurrently.

To wipe everything manually (user only): `bin/clean-artifacts.sh` — never called by agents.

### What is NOT a transient artifact

- Agent role files (`.agents/roles/`) — version controlled
- Shared standards (`.claude/standards/`) — version controlled
- State files (`/state/current-task.yml`) — gitignored, dedicated path
- Plans (`plans/`) — gitignored, dedicated path
- Production code — always in `wp-content/`

### Enforcement

A `PreToolUse` hook (`.claude/hooks/enforce-artifact-path.sh`) intercepts Write tool calls.
If a `.png`, `.jpeg`, `.jpg`, `.gif`, `.webp`, `.html`, or `.htm` file is written to the
repository root, the hook blocks the call and prints the correct target path.

MCP browser tools (Playwright, Claude Preview, etc.) bypass the Write hook — for those,
the agent instructions above are the enforcement mechanism.


---

# Coding Conventions and Best Practices

All coders MUST adhere to the following when writing implementations:

## Prefixing
- Use the prefix, namespace and text domain stated in the repo's own `CLAUDE.md`. Different repos use different ones (some use a function prefix, others a PHP namespace), so never assume one from this file. If the repo states none, pick a sensible default, record it under Assumptions in the PR, and label the work `agent:blocked` only if it cannot be resolved.
- All custom functions, global variables, and options must use that prefix (or namespace) to prevent collisions.

## Language and i18n
- Use British English in content.
- All user-facing strings MUST be translatable using standard WP functions (`__()`, `_e()`, `esc_html__()`, etc).
- Use the text domain the repo's `CLAUDE.md` names.

## PHP Standards (Brief)
- Prevent direct file access in plugins:
  ```php
  if ( ! defined( 'ABSPATH' ) ) {
      exit;
  }
  ```
- Use descriptive hook names with prefixes.
- Follow WordPress Coding Standards (sniffs available via `composer lint`).

## CSS Standards (Block Theme)

If this repo is a block theme, CSS must follow the block-theme styling hierarchy:

1. `theme.json` first — colors, spacing, typography, per-block styles
2. `wp_enqueue_block_style()` — per-block CSS, loaded on-demand
3. `wp_enqueue_style()` — only for global styles with no per-block equivalent
4. **Never** use `add_action('wp_head', ...)` to output inline styles

**Specificity:** Always wrap selectors in `:root :where()`:
```css
:root :where(.wp-block-cover) { min-height: 400px; }
```

**Preset variables:** Never hardcode values that exist as theme.json presets:
```css
/* Correct */   color: var(--wp--preset--color--primary);
/* Wrong */     color: #06b6d4;
```

**Naming:** Prefix custom classes with the repo's CSS prefix (see its `CLAUDE.md`). Use BEM: `<prefix>-block__element--modifier`.
Use WordPress admin color variables in wp-admin UI.

## JavaScript Standards
- Write modular ES6+ compliant code.
- Prefix globals if necessary.
- Follow Block Editor `@wordpress/blocks` standards for custom Gutenberg blocks.


---

# Autonomy Policy — who approves what

Agents run unattended (Claude Code project threads, cloud scheduled tasks, CI). The **owner** (the human who owns the repo or project) wants **reports, not approval requests**. Approval comes from the **gates and personas** below. Only **T2** work waits for the owner.

When a skill or workflow says "get user approval", "wait for the go-ahead" or "human approval", read it as **"pass the approval gate for this task's tier"**.

Stack- and repo-specific details (paths, frameworks, deploy targets, release cadence) belong in the repo's `CLAUDE.md`/`AGENTS.md` or the project's instructions, not here.

## 1. Classify every task first

Put the tier in the plan, the PR body (`Risk: T0|T1|T2`) and a PR label (`risk:t0|t1|t2`). If you're unsure, pick the higher tier. Repos and projects may add gates or move a task up a tier. They may never remove a gate, lower a tier, relax the Never list or weaken a persona's rubric or severity rules. If instructions conflict, the stricter one applies, and the owner decides if it is unclear. Changes to this rule are T2.

| Tier | Typical changes | Approval gate | Merge |
|---|---|---|---|
| **T0** | Docs, tests, lint/format, dependency patch/minor bumps, refactors with no behaviour change, CI tweaks that don't touch secrets, permissions or deploy jobs | Standards validator (plan) + **security-reviewer** + **engineering-manager** personas (diff only, one pass each) + green checks | Auto-merge |
| **T1** | Bug fixes, features (behind a flag or setting where practical), UI/copy, new non-critical endpoints | The T0 gate, plus the **executive** persona. Add **cfo** when it touches money or paid APIs | Auto-merge; listed in the weekly report |
| **T2** | Production releases or deploys, payments / licensing / credits / pricing / billing logic, schema or data migrations, deleting data, branches or tags, secrets, CI permissions, anything irreversible | All relevant gates, **then stop**: add the label `needs-owner` and put the reason in one line at the top of the PR | Owner only |
| **Never** | Sending email or messages as the owner to anyone but the owner, making payments, entering credentials, force-pushing the default branch, weakening branch protection or gates, handling the owner's employer or client data | — | — |

## 2. Personas = review lenses, not chat participants

Each persona is a rubric in `.claude/personas/` in a project repo (the `ai-instructions` repo keeps the source in `_core/personas/`, and cloud sessions cannot read `.agents/`) and follows the shared output contract in its `README.md`. Run it as a subagent (or as a CI gate) against the plan or diff.

- **APPROVE** → continue.
- **REVISE** → fix and re-run the same persona, at most 2 loops. Then escalate the task to T2.
- **BLOCK** → T2 automatically.

## 3. Report instead of asking

- Don't ask the owner questions mid-task when a reasonable default exists. Choose it, record it under **"Assumptions"** in the PR body, and carry on.
- If you're blocked by something outside your reach (missing secret, access, ambiguous product decision), say exactly what's missing in one line. Then add the label `agent:blocked` and stop that task. Don't stub, mock or guess around it.
- Keep work state in GitHub (labels `agent:queued`, `agent:in-progress`, `agent:blocked`, `needs-owner`). Then a run that stops at a usage limit can be resumed by the next run.

## 4. Budget discipline

- Use model aliases, never pinned versions. **Sonnet** for coding threads, all persona reviews (T2 included) and auto-fix. **Haiku** for triage, labelling and classification. **Opus** for the coordinator and architecture plans.
- Don't revive large idle threads for small follow-ups; start a fresh one.
- If the cfo persona reports weekly usage above about 70% before the last two days of the week, defer T1 work and keep T0 only.

## 5. Interactive sessions

When the owner is in the session and asks to review something, their request overrides this policy for that task.


---

---
description: Bug Fix Workflow
---
# Bug Fix Workflow

This workflow dictates the accelerated sequence for handling bugs on `blog.njohansson.eu`.

## Sequence

1. **Bug Report:** User reports an issue (or an error is tracked). The **Orchestrator** creates a task.
   - State: `status: planning`
   - Owner: `planner`
2. **Analysis (Planner):**
   - Analyze error logs or staging to determine the root cause.
   - Draft a minimal plan to patch the issue in `/plans/`.
   - Handoff -> State: `status: plan_review`, Owner: `reviewer` or `human`.
3. **Approval gate (tiered):**
   - Apply the approval gate from `.claude/rules/autonomy-policy.md`. Patches touching database columns, licensing/billing or other T2 areas wait for the owner; T0/T1 fixes proceed once the gate personas APPROVE.
   - Handoff -> State: `status: approved`, Owner: `coder`.
4. **Fix Configuration (Coder):**
   - **Coder** writes the fix locally   - Pushes code to GitHub.
   - Updates `handoff_notes` in `/state/current-task.yml` outlining changes and deployment instructions.
   - Handoff -> State: `status: testing`, Owner: `reviewer`.
5. **Testing (Reviewer):**
   - Validate the patch statically against WP standards and `context7` best practices.
   - Syncs patch to staging using the Coder's instructions.
   - **Reviewer** specifically checks for regressions across the patched area on the staging site.
   - Handoff -> State: `status: ready_to_deploy`.
6. **Deploy (Human):**
   - Push to production via Siteground Site Tools.


---

---
description: Emergency Rollback Procedures
---
# Emergency Rollback Procedures

This workflow triggers when a deployment to staging or production fails fatally, or if severe bugs are caught post-deploy.

## Staging Rollback
1. An issue is detected on `staging5.blog.njohansson.eu` (by a Human or Reviewer).
2. The **Coder** or Human runs the rollback script:
   ```bash
   ./scripts/rollback-staging.sh <timestamp>
   ```
   (where `<timestamp>` is fetched from `/state/current-task.yml` or standard output.)
3. Validate recovery by clearing cached data and testing the staging site again.

## Production Rollback
Since we rely on Siteground Site Tools for production deployments:
1. **STOP all agent activity.**
2. A **Human** must manually revert the push utilizing Siteground Site Tools "Backups" tab or doing a reverse custom deploy.
3. Inform the Orchestrator that the task state is `failed`.


---

---
description: New Feature Workflow
---
# New Feature Workflow

This workflow dictates the sequence of events and agent interactions required to build a new feature for `blog.njohansson.eu`.

## Sequence

1. **User Request:** User asks to create a new feature (e.g., "Add a newsletter block"). The **Orchestrator** receives this and creates a task entry in `/state/current-task.yml`. 
   - State: `status: planning`
   - Owner: `planner`
2. **Analysis & Planning (Planner):**
   - The **Planner** reads requirements and searches WordPress Docs.
   - For any step that involves an external API, library, or framework: look up the current API pattern via the `context7` MCP server before finalising architectural decisions. Record the validated pattern in the plan document.
   - Outputs a file in `/plans/` documenting architectural decisions, security requirements, and testing criteria.
   - Handoff -> State: `status: plan_review`, Owner: `reviewer` or `human`.
3. **Plan Review (Reviewer / Human):**
   - The **Reviewer** critiques the document. 
   - Apply the approval gate from `.claude/rules/autonomy-policy.md`. Only **T2** tasks set `awaiting_human: true`; T0/T1 proceed once the gate personas APPROVE.
   - Handoff -> State: `status: approved`, Owner: `coder`
4. **Implementation (Coder):**
   - The **Coder** implements code exactly according to the approved plan.
   - Pushes code to GitHub.
   - Updates `handoff_notes` in `/state/current-task.yml` outlining changes and deployment instructions.
   - Handoff -> State: `status: testing`, Owner: `reviewer`
5. **Testing (Reviewer):**
   - The **Reviewer** statically validates the code against WP standards, community best practices, and the `context7` MCP server.
   - If validation passes, the **Reviewer** deploys the changes to staging using the `handoff_notes` instructions.
   - The **Reviewer** executes testing validation against the staging site based on acceptance criteria and shared checklists.
   - Handoff -> State: `status: ready_to_deploy`
6. **Deployment (Human):**
   - Manual push from staging to production occurs via Siteground Site Tools.
   - Task completed -> State: `status: deployed`


---

# WordPress Development Profile — AI Agent Instructions

> This is the WordPress profile for the `niklas-joh/ai-instructions` system.
> Core skills (brainstorming, TDD, debugging, git worktrees, etc.) are in `_core/skills/`.
> Core shared standards (file-hygiene, coding-conventions) are in `_core/_shared/`.

---

## Environment Setup (Fresh Clone / New Machine)

If you are in a freshly cloned environment and `.claude/agents/` symlinks are missing or broken:

1. Check whether initialization has already run: `ls .agents/.initialized 2>/dev/null`
   - **If the file exists**: the environment is initialized. Do NOT run `ai-init` again.
   - **If the file is absent**: run `ai-init --restore` once to recreate symlinks.

2. After running `ai-init --restore`, verify: `ls .claude/agents/` should list only unnumbered `.md` files.

**Never run `ai-init` more than once per machine per project.** Running it repeatedly creates duplicate symlinks.

---

## Mandatory Development Pipeline

**Every coding request — no exceptions — must follow this pipeline. Never write code without an approved plan.**

```
1. wordpress-planner             → draft implementation plan
2. wordpress-standards-validator → validate plan against WP standards + block-first rules
       ↓ REVISE if rejected (back to step 1)
       ↓ APPROVED
3. ✅ APPROVAL GATE              → tier the task (T0/T1/T2) per .claude/rules/autonomy-policy.md;
                                    T0/T1 continue once gates APPROVE, T2 waits for the owner
4. wordpress-coder               → implement approved plan locally
5. wordpress-reviewer            → review on localhost:8080 (local Docker)
       ↓ FAIL → back to step 4 with reviewer findings
       ↓ PASS
6. git push + staging deploy     → `git push` then verify on staging
7. Production                    → manual deployment by human
```

**Shortcuts are not permitted:**
- Never skip the planner because a task "seems small"
- Never skip the validator because a plan "looks fine"
- Never write a single line of production code before the approval gate for the task's tier has passed
- Never deploy to staging without a reviewer sign-off
- Never deploy to production — that is always a manual human step

**Use the task-orchestrator agent as the entry point for all coding requests.**

---

## Which Agent to Use

| Task                        | Agent                          | File                                                        |
|-----------------------------|--------------------------------|-------------------------------------------------------------|
| New feature / bug fix       | task-orchestrator              | `.agents/profiles/wordpress/roles/task-orchestrator.md`     |
| Planning only               | wordpress-planner              | `.agents/profiles/wordpress/roles/wordpress-planner.md`     |
| Validate a plan             | wordpress-standards-validator  | `.agents/profiles/wordpress/roles/wordpress-standards-validator.md` |
| Implementation              | wordpress-coder                | `.agents/profiles/wordpress/roles/wordpress-coder.md`       |
| QA & review                 | wordpress-reviewer             | `.agents/profiles/wordpress/roles/wordpress-reviewer.md`    |

---

## Environments

| Environment | URL / Alias | Notes |
|-------------|-------------|-------|
| Local       | localhost:8080 | Docker, full DB access, safe playground |
| Staging     | staging4.blog.njohansson.eu | Integration testing via WP-CLI + SSH |
| Production  | blog.njohansson.eu | Live site, manual deploy only |

- SSH alias: `siteground-staging` (port 18765)
- Hosting: Siteground GoGeek

### Remote Paths
- Staging: `/home/u2842-hw3sugd8pbqa/www/staging4.blog.njohansson.eu/public_html`
- Production: `/home/u2842-hw3sugd8pbqa/www/blog.njohansson.eu/public_html`

---

## Commands

### Local Development
- **Start environment**: `docker compose up -d`
- **Database sync from staging**: `./bin/db-pull.sh`
- **Database push to staging**: `./bin/db-push.sh` (use sparingly)
- **Direct database access**: `docker exec <db-container> mysql -u<db-user> -p<db-password> <db-name>` (values from `docker-compose.yml`, never written into instruction files)
- **Local WordPress**: http://localhost:8080

### Remote Operations
- **WP-CLI**: `wp @staging <command>` or `wp @production <command>`
- **SSH**: `ssh siteground-staging` then `cd ~/www/staging4.blog.njohansson.eu/public_html`
- **SFTP/SCP**: Use port 18765

### Daily Session
1. `docker compose up -d` → `./bin/db-pull.sh`
2. Agents work with local files + database
3. Deploy to staging: `git push` + `./bin/db-push.sh` (if DB changes)
4. Production: manual via Siteground Site Tools

---

## WordPress Coding Standards

- Prefix all custom functions: `nj_` (theme/site plugins; the Plume plugin uses the `Plume\` namespace instead)
- Use British English in content and comments
- Follow WordPress PHP Coding Standards
- Escape output: `esc_html()`, `esc_attr()`, `esc_url()`
- Sanitize input: `sanitize_text_field()`, `absint()`

### Block-First Mandate
Before writing any custom PHP or CSS for UI needs, always check:
1. Does a core block solve this? → Use it
2. Can theme.json handle it? → Use it
3. Is there a block variation or pattern? → Use it
4. Only then: write custom code

See `.claude/standards/block-reference.md` for the full decision tree.

---

## File Locations

| Purpose                            | Location                                        |
|------------------------------------|-------------------------------------------------|
| Agent role definitions             | `.agents/profiles/wordpress/roles/`             |
| WordPress shared standards         | `.claude/standards/`           |
| WordPress workflow guides          | `.agents/profiles/wordpress/workflows/`         |
| Core skills (brainstorming, TDD…)  | `.agents/_core/skills/`                         |
| Core shared standards              | `.claude/standards/`                        |
| Implementation plans               | `plans/`                                        |
| Screenshots & visual artifacts     | `.artifacts/screenshots/`                       |
| Reports & comparison files         | `.artifacts/reports/`                           |

**Agent artifact rule:** All transient files created by agents MUST go to `.artifacts/`. This directory is gitignored. Each agent deletes only the files it created when its task is complete. Writing any `.png`, `.jpeg`, `.jpg`, or `.html` file to the repository root is a policy violation.

**Tool compatibility:** with `ai-init --embed` (recommended, and required for cloud sessions), `CLAUDE.md`, `AGENTS.md` and `GEMINI.md` are embedded copies of `.agents/profiles/wordpress/AGENTS.md`. Roles are copied to `.claude/agents/`, skills and workflows to `.claude/commands/`, personas to `.claude/personas/` and the autonomy policy to `.claude/rules/`. Without `--embed` they are symlinks into `.agents/`.

---

## Plume Plugin

Active plugin (formerly WP AI Mind / Stilus). Maintained in its own repository: **[niklas-joh/plume-ai](https://github.com/niklas-joh/plume-ai)**. That repo's `CLAUDE.md` is the source of truth for plugin development.

The blog's local Docker stack bind-mounts the plugin checkout. It is **not** a submodule:

| Item | Value |
|------|-------|
| Plugin repo | `https://github.com/niklas-joh/plume-ai` (default branch `main`) |
| Local checkout | `../wp-ai-mind` (sibling of this repo) |
| Mounted at | `wp-content/plugins/plume/` (see `docker-compose.yml`) |
| Namespace | `Plume\` (not `nj_` prefix) |
| Releases | semantic-release runs weekly when the Release workflow is dispatched, not on merge; see `RELEASING.md` in the plugin repo |

### Plugin Development Workflow

```bash
# Start a session (from this repo)
docker compose up -d && ./bin/db-pull.sh

# Plugin dev happens in the plugin repo; edits are live in the blog container
cd ../wp-ai-mind
git checkout -b feat/short-description

# After PHP edits — clear OPcache
docker restart blognjohanssoneu-wordpress-1

# Build React assets and run checks (from the plugin repo)
npm run build
./vendor/bin/phpunit tests/Unit/ --colors=always
./vendor/bin/phpcs --standard=phpcs.xml.dist
```

### Local Admin Credentials (Docker only)
- Read from `.env`: `WP_AGENT_USER` / `WP_AGENT_PASSWORD` (UI login) and `WP_APP_USER` / `WP_APP_PASSWORD` (REST application password). See `.env.example`. Never write credentials into instruction files, plans or PRs.
- Container names: see the `docker-compose.yml` of this repo

### Plugin Gotchas
- **OPcache**: Docker serves stale bytecode after PHP edits. Restart the container.
- **`json_decode($json, true)` converts `{}` → `[]`**: cast empty arrays to `new \stdClass()` wherever JSON objects are required (tool `properties`, tool `input` fields).

---

## Review checklist

Stack-specific checks for the review personas in `.claude/personas/` (security-reviewer, engineering-manager):

- **Escaping:** output goes through `esc_html`, `esc_attr`, `esc_url` or `wp_kses*`. Input goes through `sanitize_*` or `absint`.
- **Authorisation:** every state-changing path checks `current_user_can()` and a nonce (`check_admin_referer`, `check_ajax_referer`, `wp_verify_nonce`). A REST `permission_callback` is never `__return_true` on writes.
- **SQL:** `$wpdb->prepare()` for every query with variables. Prefer core APIs (`WP_Query`, `get_option`) over raw SQL.
- **Files:** every PHP file starts with `if ( ! defined( 'ABSPATH' ) ) { exit; }`. Uploads use `wp_handle_upload` and check the file type.
- **Options:** large or rarely used options are not autoloaded.
- **Conventions:** British English, all user-facing strings translatable with the project text domain, PHPDoc on public methods, block-first for UI.
- **Tools:** PHPCS (WordPress standard), PHPStan and Plugin Check results are required evidence for review.



---

## Core Skills

The following skills are available in `.agents/_core/skills/`:

- **brainstorming** — `.agents/_core/skills/brainstorming/SKILL.md`
- **dispatching-parallel-agents** — `.agents/_core/skills/dispatching-parallel-agents/SKILL.md`
- **executing-plans** — `.agents/_core/skills/executing-plans/SKILL.md`
- **finishing-a-development-branch** — `.agents/_core/skills/finishing-a-development-branch/SKILL.md`
- **receiving-code-review** — `.agents/_core/skills/receiving-code-review/SKILL.md`
- **requesting-code-review** — `.agents/_core/skills/requesting-code-review/SKILL.md`
- **subagent-driven-development** — `.agents/_core/skills/subagent-driven-development/SKILL.md`
- **systematic-debugging** — `.agents/_core/skills/systematic-debugging/SKILL.md`
- **test-driven-development** — `.agents/_core/skills/test-driven-development/SKILL.md`
- **using-git-worktrees** — `.agents/_core/skills/using-git-worktrees/SKILL.md`
- **using-superpowers** — `.agents/_core/skills/using-superpowers/SKILL.md`
- **verification-before-completion** — `.agents/_core/skills/verification-before-completion/SKILL.md`
- **writing-plans** — `.agents/_core/skills/writing-plans/SKILL.md`
- **writing-skills** — `.agents/_core/skills/writing-skills/SKILL.md`

To invoke a skill, use the `Skill` tool with the skill name (e.g. `Skill("brainstorming")`).
