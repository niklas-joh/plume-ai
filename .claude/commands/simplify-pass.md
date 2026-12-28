---
name: simplify-pass
description: Use on your own diff while the PR is still a draft, to remove code that is not needed without weakening validation, escaping or security
---

# Simplify pass

A short self-review of your own diff that looks for code to delete. Run it before you open the
PR, so its changes land before the checks start. Run it a second time only if the first pass changed something non-trivial, because
a second look sometimes finds what the first missed. Never run it more than twice. If a pass
changes anything after the PR is open, that is a push, so let every check finish again before the
next step of the PR flow.

This is a coder's check, not a persona gate. It adds no extra review and does not replace the
security-reviewer or engineering-manager passes. If the built-in `/simplify` command is available
in your session, you can use it for the mechanical part, then check its changes against the
"What never to remove" list below and put back anything it weakened.

## The ladder

Before adding code, stop at the first step that holds:

1. Is this needed at all? Remove it if the change works without it.
2. Does the plugin already do this? Reuse the existing helper or class instead of a second one.
3. Does WordPress core already do this? Prefer the core function, hook or block support.
4. Does a core block or `theme.json` cover it? The block-first rule in `CLAUDE.md` applies.
5. Only then keep the new code, in the smallest form that works.

## What to look for in the diff

- New branches, flags or special cases added to an existing flow, where the existing logic could
  absorb the case.
- Thin wrappers and pass-through helpers that add a name but no meaning.
- Copies of a helper that already exists elsewhere.
- Casts, optional parameters and silent fallbacks that hide a rule nobody wrote down. Keep casts
  or sanitising on request, REST, option or model input, and fallbacks that fail closed.
- A file that has grown past about 1,000 lines because of this change. Split it or explain why not.
- Independent steps run one after another where they could be separate calls.
- Settings, options or abstractions with a single user.

## What never to remove

Simplifying must not weaken:

- Input validation, sanitising and output escaping.
- Capability checks, nonces and permission callbacks on REST routes and admin pages.
- Error handling that reports a failure to the person using the screen.
- Accessibility: labels, focus handling and keyboard use.
- Request signing, licence checks, credit and quota enforcement, and rate limits.
- Allow-lists for outbound URLs, fail-closed handling of a missing secret, and redaction in logs.
- Escaping of model output before it is shown or stored.
- Anything the tests or the validation scenarios rely on.

If you do not understand why a check is there, leave it in place and note it under Assumptions in
the PR's verification comment (`.claude/CLAUDE.md`, "What goes where on a PR").

When you keep a deliberate shortcut, say so in a short comment that gives the reason, and add it
to the verification comment under Assumptions.

## Output

Make the deletions, run the tests that cover the touched code, and add one line to the
verification comment under Assumptions (never the PR description), for example:
"Simplify pass: removed one duplicate helper and one unused option."
If nothing was found, write "Simplify pass: nothing to remove."
