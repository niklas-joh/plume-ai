---
description: Theme Modification Workflow
---
# Theme Modification Workflow

When editing the site's theme, strict adherence to WP standards is required.

## Checklist Sequence

1. **Orchestrate Task:** Task initialized by **Orchestrator**.
2. **Design Plan (Planner):**
   - Evaluate whether it is a `theme.json` update or CSS (`style.css`).
   - Will this break existing custom blocks? Planners must check.
   - Draft plan to `/plans/`. Apply the approval gate (`.claude/rules/autonomy-policy.md`); changes that alter the live site's look site-wide are T1, deploys to production are T2.
3. **Code & Build (Coder):**
   - If a block theme, implement React/JSX code and run `@wordpress/scripts` via `npm run build`.
   - Updates `handoff_notes` in `/state/current-task.yml` outlining changes and deployment instructions.
4. **Verify Theme (Reviewer):**
   - Code Validation: Statically validate the code against WP standards and context7 MCP insights prior to deployment.
   - Execute deployment: Back up staging, then deploy the theme files to it as the repo's `CLAUDE.md` describes.
   - Complete `accessibility-checklist.md` verification thoroughly. Contrast and ARIA elements are critical for themes.
5. **Ship (Human):**
   - Final human review on staging.
   - Manually deploy.
