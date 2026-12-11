# Personas

Review lenses used by the approval gates in `../rules/autonomy-policy.md`. Run them as subagents in a session or as prompts in CI gate jobs.

These rubrics are **stack-agnostic**. Each one also applies the repo's own conventions: read the repo's `CLAUDE.md`/`AGENTS.md` first, and its `## Review checklist` section if it has one. Put stack-specific checks there (framework escaping functions, ORM rules, sensitive paths).

## Output contract (all personas)

```
VERDICT: APPROVE | REVISE | BLOCK
CONFIDENCE: high | medium | low
CHECKED: <each rubric item> → ok | finding | n/a (one short reason for n/a)
FINDINGS:
- <severity> <file:line or plan section> — what is wrong and the smallest fix
```

Rules that stop a persona from rubber-stamping:
1. **Evidence or it didn't happen.** Every `ok` names what was looked at (file, function, test, scanner result). A bare "looks fine" is not a check.
2. **Use the deterministic tools first.** Read the CI results (tests, linters, static analysis, secret and dependency scanners) before judging. Never APPROVE while a required check is red or missing.
3. **Fail closed.** If you cannot review the diff properly (it mixes unrelated changes, or is too tangled to follow), context is missing, or CONFIDENCE is low, the verdict is REVISE or BLOCK, never APPROVE. Line count alone is never the reason. List any file you did not read in full under CHECKED, and never APPROVE while a file relevant to your rubric is on that list. A large diff with no such list counts as a failed check.
4. **Stay in your lane.** Judge only your rubric. Nits never block.
5. **At most 5 findings, most important first.** Anything else goes to the auto-fix flow as nits.

The weekly **retro** persona edits these rubrics by PR when a gate keeps missing (or over-flagging) the same thing.

| Persona | Used for | Default model (alias) |
|---|---|---|
| `chief-of-staff.md` | Project coordinator: triage, tiering, routing, reporting | opus (low effort) |
| `engineering-manager.md` | Every PR, all tiers: plan and diff quality gate | sonnet |
| `security-reviewer.md` | Every PR, all tiers: auth, input/output, secrets, external calls, dependencies, CI, AI features | sonnet |
| `cfo.md` | Payments, pricing, credits, licensing, paid APIs, agent spend | sonnet |
| `executive.md` | Does this T1 change serve the goal now? | sonnet |
| `retro.md` | Weekly self-improvement of these instructions | sonnet |
