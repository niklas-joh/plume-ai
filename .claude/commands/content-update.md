---
description: Content Update Workflow
---
# Content Update Workflow

Use this workflow to generate, modify, and manage posts or page content using WP-CLI.

## Sequence

1. **Content Request:** Orchestrator tracks user request.
2. **Drafting (Planner/Coder):**
   - Content is drafted visually or programmatically.
   - **Coder** uses the repo's WP-CLI command for staging (`<wp> post create` or `update`) to insert the draft text. Alternatively, it might just assist the user via the local AI environment.
3. **Review (Reviewer):**
   - **Reviewer** validates spelling, formatting, i18n considerations, and SEO metadata on staging.
4. **Approval & Publish (Human):**
   - Publish the way the repo's `CLAUDE.md` describes, as moving content from staging to production differs between sites. Human supervision is strictly required.
