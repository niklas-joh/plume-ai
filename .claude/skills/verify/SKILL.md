---
name: verify
description: Use before marking a Plume PR ready when the change alters anything a site owner can see or do. Run the real plugin on the owner's computer, click through it and try to break it.
---

# Verify by using it

`plume-verify` says which evidence to record. This skill is the hands-on part: run the real
plugin, use it like a site owner and try to break it. Reading the diff is not verification.

## When it applies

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

## Where it runs

A cloud session cannot start WordPress (no Docker, see `.claude/CLAUDE.md`). Start a Remote
Control session on the owner's computer, in the repo folder, and give it these steps. If that is
not possible, mark each hands-on scenario "not run, needs a hands-on check" and say why. Never
write "verified" for something that was not run.

On the computer: run `npm run build`, then `npm run env:start`, and sign in with the test user
from `CLAUDE.md`. Use the repo's own test site, or the companion blog site only if the owner says so.

## What to do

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

## Paid calls

Never trigger a live provider or Real Integration call. Do not press anything that sends a real
chat, image or generate request to a paid service. Use stubbed or saved replies where the test
site has them. If a scenario can only be proven with a paid call, mark it
"not run, needs a paid live call", as `plume-verify` does.

## What to record

Add each hands-on scenario to `## Test plan` in the `plume-verify` format:

```
- Scenario: <what is done and what is seen>
  Result: passed, hands-on check
```

If something broke, write what broke and how it was fixed in the Result line. Attach nothing private: no site
addresses, keys or personal data. Screenshots come from the CI comment, not from the repo.
