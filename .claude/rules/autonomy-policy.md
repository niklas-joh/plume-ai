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
