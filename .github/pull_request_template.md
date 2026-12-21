## Summary

<!--
What changes and why. This repository is public, so write only what a stranger may read:
no quotes from chat, no project, thread, message or card ids, no internal paths or thread links,
no persona verdicts, no account of how a decision was made, no personal data and no
financial figures.
Assumptions state the technical assumption only. Do not mention owner approval, even to
say that it exists. Rules: .claude/CLAUDE.md, "This repository is public".
-->

## Changelog

<!--
Notes for the WordPress.org plugin page (readme.txt), written for site owners:
plain English, no jargon, one change per line, each line starting "Changelog:".
Say what the person can now do and the benefit, start with a verb, and never name
a class, file or internal concept. Describe what works, not what was broken.
Use British English and no en or em dashes. Full rules: .claude/CLAUDE.md,
"Writing the Changelog line".
Write "Changelog: none" if site owners will not notice the change.
Which plugin page: the "Plan:" line decides (free is Plume AI, pro is Plume Pro, both is both, internal is neither).
Optionally start one line with "Changelog (free):", "Changelog (pro):" or "Changelog (both):" to override the Plan for that line.
With no Plan line, a line goes to Plume AI unless the PR changes only Plume Pro files (then it goes to Plume Pro).
A PR with no Plan that changes files from both plugins needs a Plan or a tag; the "Changelog target" check fails without one.
A `feat`, `fix` or `perf` PR with the line left empty is flagged in the release summary, so fill it in or write "none".
Example: "Changelog: See when your monthly credits reset, and get a warning before you run out."
-->
Changelog:

## Plan and social

<!--
Plan: write exactly one of free, pro, both or internal.
  free:     a capability in the free plugin, available to everyone on WordPress.org.
  pro:      code or a capability that lives in plume-pro/ and is sold as Plume Pro.
  both:     a free change that also adds or changes a Pro capability (for example a
            free hook plus a Pro feature that uses it).
  internal: nothing a site owner would notice (refactor, tests, CI, docs).
When the plan was a feature plan, the answer must follow the Free or Pro verdict from
the monetisation strategist (step 2b). For any other PR, use the changed files: anything
under plume-pro/ is pro. An upsell screen in the free plugin that only describes Pro is free.
-->
Plan:

<!--
Social: write "none", or one plain sentence giving the angle for a social post: what a
site owner can now do and why they would care.
Only for changes that ship to site owners, never for roadmap or work that is not merged.
Use British English, no en or em dashes, no jargon, and no class, file or setting names.
The tone rules are the same as for the Changelog line. If the Changelog line is "none",
write "none" here too. Do not hype: describe what works.
Example: "Schedule a generated post for later, straight from the editor."
-->
Social:

## Test plan

<!--
List each validation scenario from the plan with its result, one per line:
"Scenario: what is done and what is seen. Result: passed, <command or CI check>".
Write "pending CI" for a scenario only CI can run, and replace it once the checks finish.
Say "not run" and why for anything you did not run. Never write "verified" for something you
only read. Rules: .claude/CLAUDE.md, "Thread briefs and verification evidence".
-->

## Assumptions

<!--
Technical assumptions only, as in the Summary note above. Include the line
"Simplify pass: ..." (what was removed, or "nothing to remove").
-->
