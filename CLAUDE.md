# WordPress Development Profile — AI Agent Instructions (Plume)

> This is the WordPress development profile for the `plume-ai` plugin repo.
> Core skills (brainstorming, TDD, debugging, git worktrees, etc.) are embedded as slash commands in `.claude/commands/` (source: `.agents/_core/skills/`).
> Repo-specific git/PR/release rules are in `.claude/CLAUDE.md` — this file covers the
> development pipeline and environment topology.
>
> Plume has no standalone WordPress site of its own. Its real-world test surface is a
> **companion repo**, `blog.njohansson.eu` (`~/Documents/Homepages/blog.njohansson.eu`),
> which runs this plugin locally via a direct Docker bind-mount. That repo has its own
> CLAUDE.md/AGENTS.md for its own site-level concerns (theme, content, Siteground
> deploys) — don't conflate the two; this file only covers what's relevant to
> *developing the plugin*.

---

## Mandatory Development Pipeline

**Every coding request — no exceptions — must follow this pipeline. Never write code without a plan that passed its approval gate.**

```
1. wordpress-planner             → draft implementation plan
2. wordpress-standards-validator → validate plan against WP standards + block-first rules
       ↓ REVISE if rejected (back to step 1)
       ↓ APPROVED
2b. monetisation-strategist     → REQUIRED on every feature plan (new or changed feature):
                                    free or Pro verdict, on Opus. Not needed on other plans
                                    (if run anyway, it applies the test itself).
                                    The plan's first lines say "Feature plan: yes|no, because ...";
                                    the test is in .claude/CLAUDE.md, "Which plans are feature plans"
       ↓ REVISE if the Free or Pro line is missing, unclear or fails a rule (back to step 1)
       ↓ BLOCK → the task becomes T2
3. ✅ APPROVAL GATE              → tier the task (T0/T1/T2) per .claude/rules/autonomy-policy.md;
                                    T0/T1 continue once the gate personas APPROVE, T2 waits for the owner
4. wordpress-coder               → implement approved plan locally
5. wordpress-reviewer            → review against wp-env / the companion blog install;
                                    visible changes are tried as the plume-verify skill, section 5, says
       ↓ FAIL → back to step 4 with reviewer findings
       ↓ PASS
6. git push + PR                 → per .claude/CLAUDE.md's branch/PR rules
7. Merge                         → released by the Release workflow, not by the merge;
                                    see .claude/CLAUDE.md "Release Process"
```

Role definitions: `.claude/agents/{task-orchestrator,wordpress-planner,wordpress-standards-validator,wordpress-coder,wordpress-reviewer}.md`.
Approval tiers: `.claude/rules/autonomy-policy.md`. Gate personas: `.claude/personas/` (engineering-manager, security-reviewer, cfo, executive, plus the repo-local monetisation-strategist at step 2b).
Which personas run at each tier, and on which models, is set by that policy; this repo keeps no copy of it. PRs follow the draft, checks, ready, checks flow in `.claude/CLAUDE.md` ("PR flow"). Do not read from `.agents/`: it is an empty submodule in cloud sessions, so use the embedded copies in `.claude/`.
Stack-specific review rules for the personas: "Coding Conventions" below, plus `phpcs`, `phpstan` and Plugin Check results as evidence.

**Shortcuts are not permitted:**
- Never skip the planner because a task "seems small"
- Never skip the validator because a plan "looks fine"
- Never skip step 2b on a feature plan, at any tier, and never start a plan without its "Feature plan: yes|no" line
- Never write a single line of production code before the approval gate for the task's tier has passed
- Never merge without a reviewer sign-off (the gate personas' `VERDICT: APPROVE` lines for T0/T1)

---

## Local development environments (two — don't confuse them)

| Environment | Location | Proxy target | Use |
|---|---|---|---|
| `wp-env` (this repo) | `localhost:8888` | Production Worker by default; override via `.wp-env.override.json` (gitignored) — see `CONTRIBUTING.md` | Plugin unit/integration tests, quick manual checks, isolated from the blog |
| `blog.njohansson.eu` Docker (companion repo) | `localhost:8080` | `https://plume-proxy-dev.plumewp.workers.dev` (deployed dev Worker, hardcoded in that repo's `docker-compose.yml`) | Full-site testing as actually installed. That repo bind-mounts this one directly (`../wp-ai-mind:/var/www/html/wp-content/plugins/wp-ai-mind` in its `docker-compose.yml`) — edits here are live there immediately, no git/submodule step needed for local iteration. How it reaches `staging4.blog.njohansson.eu` / `blog.njohansson.eu` production is owned by that repo, not documented here. |

See `CONTRIBUTING.md` → "Local WordPress Environment (wp-env)" for full `wp-env` setup steps.

### Test set-up for reviewers and agents

Use these values for local checks of this repo. They come from `.wp-env.json` and `CONTRIBUTING.md`, so
check those files if a value ever looks wrong.

| Item | Value |
|---|---|
| Start and stop | `npm run env:start`, `npm run env:stop` |
| Site URL | `http://localhost:8888` (the tests site is `http://localhost:8889`) |
| WP-CLI | `npx wp-env run cli wp <command>`, for example `npx wp-env run cli wp plugin list` |
| Test user | `admin`, password `password` (the wp-env default, for local use only) |
| Table prefix | `wp_` (the wp-env default, which `.wp-env.json` does not override) |
| Plugin | The free plugin loads under the checkout folder name. It only appears as `plume`, with `plume-pro` beside it, after the `.wp-env.override.json` mapping in `CONTRIBUTING.md` is applied |
| Database | `npx wp-env run cli wp db query "<sql>"` |
| Database reset | `npm run env:clean` resets the local databases |
| CSS class prefix | `plume-` |
| Theme | None. This is a plugin, so skip theme file and Site Editor template checks |
| REST checks | There is no application password, so cover REST behaviour in the integration tests |
| Unit tests | `./vendor/bin/phpunit tests/Unit/`, and for Pro `./vendor/bin/phpunit -c plume-pro/phpunit.xml.dist` |
| Integration tests | Need `wp-env` and the `.wp-env.override.json` mapping. After a start, run `npx wp-env run tests-wordpress -- php /var/www/html/wp-content/plugins/plume/tests/phpunit10-compat.php` once, then `npx wp-env run tests-wordpress -- bash -c "cd /var/www/html/wp-content/plugins/plume && vendor/bin/phpunit -c phpunit-integration.xml.dist"`. For Pro, use `-c plume-pro/phpunit-integration.xml.dist` |
| JS and script tests | `npm run test:unit-js`, `npm run test:scripts`, `node --test bin/*.test.mjs .github/scripts/*.test.mjs` |
| Coding standards | `composer run phpcs` (free and Pro), `npm run lint:js`, `npm run lint:css` |
| Static analysis | `composer run phpstan` |
| Build | `npm run build` |
| Staging and production | The plugin has no staging site of its own. Production is the release described in `.claude/CLAUDE.md`, "Release Process" |
| Rollback | There is no rollback command. A bad release is fixed with a new one (`RELEASING.md`, "Out-of-band (hotfix) release"), and a person starts it |

This repo has no agent user or application password (ignore the `nj_agent` entry in `.env.example`), so do not
look for one or create one. Some shared lesson examples in `.claude/standards/` use another site's `nj-` names.
In this repo the `Plume\` namespace, the `plume` text domain, the `wp_` prefix and the values above win.

### Gotchas (discovered debugging PR #943's billing)

- **The compiled admin bundles in `assets/` are not committed.** A fresh clone, a pull that changes
  `src/`, or the companion `blog.njohansson.eu` bind-mount shows admin screens with no scripts or
  styles until you run `npm run build` here (or `npm start` to rebuild as you edit). Run
  `npm install` once so the post-merge hook is installed; it then rebuilds after pulls that change `src/`.

- **`wrangler dev --remote` (or a real deploy) can never pass WP site-registration
  against `wp-env`.** Registration requires the Worker to call back to
  `http://localhost:8888/wp-json/plume/v1/activation-verify` — Cloudflare's edge (or
  `--remote` execution mode) cannot reach a laptop's `localhost`. Use plain
  `wrangler dev --env dev` (fully local execution) from `plume-proxy/` when you need
  registration to succeed.
- **Testing against the companion `blog.njohansson.eu` install (`localhost:8080`)
  requires a real deploy**, not a local `wrangler dev` instance — its `PLUME_PROXY_URL`
  points at the deployed `plume-proxy-dev` Worker. Use `npm run deploy:dev` (in
  `plume-proxy/`) to push Worker changes there, and `npx wrangler tail --env dev` to
  watch live logs. That Worker is shared with `staging4.blog.njohansson.eu` too — a
  debug deploy there affects both.

---

## Coding Conventions

- **Namespace**: `Plume\` (not a function-prefix convention — this is namespaced PHP)
- **Text domain**: `plume`
- Use British English in content and comments
- All user-facing strings translatable (`__()`, `_e()`, `esc_html__()`, etc.)
- Prevent direct file access: `if ( ! defined( 'ABSPATH' ) ) { exit; }`
- Escape output (`esc_html()`, `esc_attr()`, `esc_url()`), sanitise input (`sanitize_text_field()`, `absint()`)
- Follow WordPress PHP Coding Standards (`composer run phpcs` / `phpstan`)

### Block-First Mandate (for any admin UI work)
1. Does a core block solve this? → Use it
2. Can `theme.json`/block styles handle it? → Use it
3. Only then: write custom PHP/CSS

### Code Documentation
- PHP: PHPDoc on all public methods/classes, `@since NEXT_VERSION` for new code (see `.claude/CLAUDE.md`)
- JS/React: JSDoc on exported components, `@param {Object} props` per prop, `@example` on shared components
- Inline comments: "why", never "what" — only when the reason is non-obvious

### Writing Tests
These apply to new tests. Do not delete an existing test for these reasons alone.
- Test what the caller sees (the return value, what is saved, the request sent), not private structure.
- Do not add tests that search source code as text, compare two copies of a value (remove the copy instead), or check that a removed method or constant stays removed. Two exceptions: a security, CI or packaging guard that no behaviour test can reach, and one check that a value still held in both the plugin and the Worker agrees, until the copy goes.
- Name a test after the rule it protects. Issue numbers go in the PR, not the test name.
- A unit test that needs more than about three faked WordPress functions belongs in `tests/Integration` (`plume-pro/tests/Integration` for Pro).
- In Jest, mount with `tests/js/helpers/mountRoot.js` (unless the test remounts), and do not mock `lucide-react` or DOMPurify.

---

## Agent Artifacts

All transient files (screenshots, reports, handoff docs) go in `.artifacts/` (gitignored).
See `.claude/CLAUDE.md` → "Agent Artifacts & Handoff Documents" for sub-directories and naming.
Never write these to the repo root.

---

## Core Skills

Available as slash commands in `.claude/commands/`: brainstorming, dispatching-parallel-agents,
executing-plans, finishing-a-development-branch, receiving-code-review,
requesting-code-review, subagent-driven-development, systematic-debugging,
test-driven-development, using-git-worktrees, using-superpowers,
verification-before-completion, writing-plans, writing-skills.

Repo-specific commands (not synced from `.agents/_core/skills/`, kept on re-sync): `simplify-pass`. The repo-specific skill `plume-verify` lives in `.claude/skills/plume-verify/`.

Invoke via the `Skill` tool.
