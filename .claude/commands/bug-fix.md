---
description: Bug Fix Workflow
---
# Bug Fix Workflow

This workflow dictates the accelerated sequence for handling bugs. Site addresses, commands and the deploy method come from the repo's `CLAUDE.md`. If the repo has no staging site, run the staging checks in the local environment its `CLAUDE.md` names, and keep the task notes in the plan if it has no state file.

## Sequence

1. **Bug Report:** User reports an issue (or an error is tracked). The **Orchestrator** creates a task.
   - State: `status: planning`
   - Owner: `planner`
2. **Analysis (Planner):**
   - Analyze error logs or staging to determine the root cause.
   - Draft a minimal plan to patch the issue in `/plans/`.
   - Handoff -> State: `status: plan_review`, Owner: `reviewer` or `human`.
3. **Approval gate (tiered):**
   - Apply the approval gate from `.claude/rules/autonomy-policy.md`. Patches that change what customers pay, take something away from users, change what is free or paid, or cannot be undone are T2 and need the owner's yes (chat approval counts); T0/T1 fixes proceed once the gate personas APPROVE.
   - Handoff -> State: `status: approved`, Owner: `coder`.
4. **Fix Configuration (Coder):**
   - **Coder** writes the fix locally.
   - Pushes code to GitHub.
   - Updates `handoff_notes` in `/state/current-task.yml` outlining changes and deployment instructions.
   - Handoff -> State: `status: testing`, Owner: `reviewer`.
5. **Testing (Reviewer):**
   - Validate the patch statically against WP standards and `context7` best practices.
   - Syncs patch to staging using the Coder's instructions.
   - **Reviewer** specifically checks for regressions across the patched area on the staging site.
   - Handoff -> State: `status: ready_to_deploy`.
6. **Deploy (Human):**
   - A human pushes to production, unless the repo's `CLAUDE.md` describes an automated release. Agents never start a production deploy or release, except as the autonomy policy allows.
