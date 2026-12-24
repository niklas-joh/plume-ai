---
name: plume-verify
description: Use before marking a Plume PR ready or saying work is done, to choose and record the evidence that proves the change works, by change type
---

# Plume verify

Proof comes from running the thing, not from reading the diff. This skill says which proof fits
which change, what a cloud session can and cannot run, and how to write the evidence in the PR.
It adds to `verification-before-completion`, which still applies.

## 1. Write the finish line first

Before touching code, write the validation scenarios: the checks that must pass for the work to
count as done. Use the Goal / Context / Validation layout in `.claude/CLAUDE.md`
("Thread briefs and verification evidence"). A scenario names what is done and what is seen,
for example "Save the settings with an empty key, and the screen shows the inline error".
If the request gives you nothing to write one from, write the most likely scenario and record
that reading under Assumptions. Stop only when the autonomy policy's `agent:blocked` conditions
apply.

## 2. Pick the evidence by change type

| Change | Evidence to run | Where it runs |
|---|---|---|
| PHP logic, REST routes, providers | `vendor/bin/phpunit`, `composer run phpcs`, `composer run phpstan` | Cloud session and CI |
| Admin screen or editor UI (`src/`) | `npm run lint:js`, `npm run test:unit-js`, then the PR screenshots and end-to-end results from CI | Cloud session, then CI |
| Provider or chat behaviour that calls a live API | The Real Integration run on the PR | CI only, it spends real credits |
| Worker (`plume-proxy/`) | The proxy tests (`npm test` in that folder) | Cloud session and CI |
| Scripts and workflows | `npm run test:scripts`, `node --test .github/scripts/*.test.mjs`, `bash -n` and ShellCheck | Cloud session and CI |
| Docs, wording, Markdown only | Read it back against the rules. No PHP checks are needed. | Cloud session |

A change can need more than one row. A change to a provider and its settings screen needs both.

## 3. What a cloud session cannot do

Checked on 20 December 2026, so confirm again if a run behaves differently:

- The PHP suite works if `vendor/` is already present — check `ls vendor/bin` first.
  If it is not, `composer install` may fail (see `.claude/CLAUDE.md`, "Cloud sessions: PHP tools").
- The Docker daemon is not running. Do not start it: `npm run env:start` still fails, because
  the image build stops at `apk update` with no outbound access. Do not spend time retrying it.

So in a cloud session, screen-level checks come from CI. If a scenario needs a hands-on look
(a new screen, a flow with several steps) that CI screenshots do not cover, mark it "not run"
under `## Test plan` with the reason "needs a hands-on check". Add `needs-owner` only when the
autonomy policy requires the owner to act.

## 4. Record the evidence in two steps

CI-only evidence (end-to-end, screenshots, Real Integration) does not exist while the PR is a
draft, so the record is written twice.

1. **Before marking ready.** Under `## Test plan`, list each scenario. Fill in the results you
   have run yourself (PHP checks, lint, unit and script tests, proxy tests). Write
   "pending CI" for the scenarios that only CI can run.
2. **As soon as the CI-only checks on the ready PR finish** (step 5 of the PR flow): edit the
   PR body and replace each "pending CI" with the result. A body edit re-runs only the title
   check. A T0 or T1 PR can merge straight after its last check turns green, so
   if it has already merged, post the results as a PR comment instead. A scenario that CI never
   covers stays "not run".

Format for each line:

```
- Scenario: <what is done and what is seen>
  Result: passed, <command or CI check name>
```

Rules for the text:

- Name the check and its outcome, with the counts the tool prints.
- A scenario that was not run says "not run" and why. Never write "verified" for something you
  only read.
- The PR is public. No quotes from chat, no ids, no internal paths, no financial figures, no
  credentials, licence keys, site addresses or personal data. Do not paste raw logs or Real
  Integration output, only the outcome.
- Screenshots come from the CI comment on the PR. Do not commit images to the repo.

## 5. Hands-on check

For any change a site owner can see or do, also run the `verify` skill (`.claude/skills/verify/SKILL.md`)
and record its scenarios in the same Test plan.

## 6. Stop conditions

- A scenario fails: fix it and run it again. Do not reword it to pass.
- Do not turn the PR back into a draft and mark it ready again to get a fresh CI run. Follow
  the PR flow in `.claude/CLAUDE.md`, which limits how often the metered checks run.
- The same check fails three times in a row: stop and describe what you tried in one line, then
  label the PR `agent:blocked` if the cause is outside your reach.
