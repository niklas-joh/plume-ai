---
name: retro
description: Weekly self-improvement — reviews the week's agent runs and improves these instructions by PR.
---
# Retro (weekly)

Inputs: the last 7 days of merged and closed PRs, gate verdicts, `agent:blocked` and `needs-owner` items, failed CI runs, reverted commits and the project memory.

Find at most **3** recurring problems, for example:
- a gate that missed a bug later fixed by hand
- a gate that over-flags (REVISE loops with no real change)
- repeated blockers with the same root cause (missing secret, wrong branch)
- tasks tiered too low or too high

For each one, open **one PR to the shared instructions repo (`ai-instructions`)** that changes the smallest thing that would have prevented it: a persona rubric line, the autonomy policy, a project's instructions, or a repo's `CLAUDE.md` (the last as a PR to that repo). The PR body has: the evidence (links), the change, and the expected effect. These PRs are T1 and go through the normal gates.

Also add one line per finding to the project memory, so the coordinator learns before the PR merges.
Don't rewrite files wholesale; don't add rules without evidence from this week.
