---
name: plume-verify
description: Use before marking a Plume PR ready or saying work is done, to choose and record the evidence that proves the change works, by change type. For anything a site owner can see or do, includes a hands-on run on the owner's computer that tries to break the change.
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
| PHP logic, REST routes, providers | `vendor/bin/phpunit`, `vendor/bin/phpcs --standard=phpcs.xml.dist`, `composer run phpstan` | Cloud session and CI |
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

Run the real plugin, use it like a site owner and try to break it. Reading the diff is not verification.

### When it applies

Run it for any change that alters what a site owner sees or does, including a refactor of
shipped code, because a refactor is where screens quietly break:

- admin screens, the editor, settings, notices, chat and the Plume Pro screens (`src/`,
  `includes/`, `plume-pro/`, and the hand-written admin stylesheet in `assets/admin/`)
- REST routes and saved data that a screen reads or writes
- anything that changes what a button, tool or skill does

Skip it, and say "no visible change, hands-on check skipped" under `## Test plan`, for:

- docs and Markdown, CI and `.github/`, tests only, repo tooling under `.claude/`
- dependency bumps with no code change
- Worker-only changes (`plume-proxy/`), which the proxy tests cover
- comments and renames that change no behaviour

If unsure, run it. A small change takes a few minutes.

### Where it runs

A cloud session cannot start WordPress (no Docker, see `.claude/CLAUDE.md`). Start a Remote
Control session on the owner's computer, in the repo folder, and give it these steps. If that is
not possible, mark each hands-on scenario "not run, needs a hands-on check" and say why. Never
write "verified" for something that was not run.

On the computer: run `npm run build`, then `npm run env:start`, and sign in with the test user
from `CLAUDE.md`. Use the repo's own test site, or the companion blog site only if the owner says so.

### What to do

1. Open the changed screen or flow and do the happy path first. Note what you see.
2. Then try to break it. Pick the ones that fit the change:
   - empty, very long and odd input (quotes, tags, emoji)
   - saving twice, going back, reloading half way
   - no key set, wrong key, no credits, a slow or failed reply
   - a free site and a site with Plume Pro
   - a narrow window, and the keyboard only
3. Watch the browser console and the network panel for errors, and read the PHP error log.
4. Check that nearby screens still work (the ones that share the changed code).
5. Fix what you find and run the scenario again. Do not reword a scenario to make it pass.

### Paid calls

Never trigger a live provider or Real Integration call. Do not press anything that sends a real
chat, image or generate request to a paid service. Use stubbed or saved replies where the test
site has them. If a scenario can only be proven with a paid call, mark it
"not run, needs a paid live call".

### What to record

Add each hands-on scenario to `## Test plan` in the format above:

```
- Scenario: <what is done and what is seen>
  Result: passed, hands-on check
```

If something broke, write what broke and how it was fixed in the Result line. Attach nothing private: no site
addresses, keys or personal data. Screenshots come from the CI comment, not from the repo.

## 6. Stop conditions

- A scenario fails: fix it and run it again. Do not reword it to pass.
- Do not turn the PR back into a draft and mark it ready again to get a fresh CI run. Follow
  the PR flow in `.claude/CLAUDE.md`, which limits how often the metered checks run.
- The same check fails three times in a row: stop and describe what you tried in one line, then
  label the PR `agent:blocked` if the cause is outside your reach.
