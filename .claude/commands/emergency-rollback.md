---
description: Emergency Rollback Procedures
---
# Emergency Rollback Procedures

This workflow triggers when a deployment to staging or production fails fatally, or if severe bugs are caught post-deploy.

The repo's `CLAUDE.md` names the staging site, the rollback command and how production is restored. If it names none, stop and ask a human rather than improvising.

## Staging Rollback
1. An issue is detected on staging (by a Human or Reviewer).
2. The **Coder** or Human runs the repo's rollback command.
3. Validate recovery by clearing cached data and testing the staging site again.

## Production Rollback
1. **STOP all agent activity.**
2. A **Human** restores production (from a host backup or by redeploying the last good version).
3. Inform the Orchestrator that the task state is `failed`.
