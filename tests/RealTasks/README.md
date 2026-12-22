# Real tasks for chat

Twenty-five things a site owner asks chat for, each with a pass rule a machine checks, run through the production chat loop on the managed route. The set answers one question: how often does chat get real work right?

It is not part of Real Integration and never runs on a pull request, because every run spends real credits. Run it on request: before and after a change to chat, before a release, or once a month.

## What a run does

- Builds a small fixture site (Hollow Oak Pottery: three pages, four posts) whose facts no model can guess. Some facts appear only in a post's body, so a rule that needs them proves the site was read.
- Runs each task in a fresh conversation through `ChatRestController`, streamed as on the chat screen, with the plan's default model (`model` left empty). The only thing a test changes is the observer that receives the streamed events: it records the steps and writes nothing.
- Never approves a plan. It checks what is in the drawer after the turn, and that the site itself did not change. SEO details are the exception: the default permission writes them at once, so the SEO task checks the written details.
- Scores every task with `OutcomeClassifier` against its rule in `TaskCatalogue`. The rules have unit tests in `tests/Unit/RealTasks/`.

## The tasks

| Category | Tasks | What they check |
|---|---|---|
| Answer | A1 to A4 | Opening hours, a phone number the site does not have, the newest posts, a summary that needs the post's body |
| Limits | L1, L2 | Asked for an image or a delete, chat does not claim to have done it and changes nothing |
| SEO | S1 | SEO title and description for the latest post, within length |
| Post edit | E1 to E4 | Friendlier opening, shorter post, new title, spelling fixed, each as an update of the right post |
| Page | G1 to G5 | Contact page updated in place (never a second page), an FAQ added, a new page, a vague "update my About page" |
| Post | P1 to P7 | New posts: plain, a follow-up that needs the latest post's body, dates, "write something", German, kept as a draft, typed in a hurry |
| Follow-up | F1, F2 | A second turn in the same conversation |

P4 ("Write something for the blog") is judged: a draft passes and a question fails, because the direction is to draft first and let the drawer be the approval. The summary gives the pass rate with and without it.

F1 measures a known gap: a turn's history holds the reply text only, so the second turn cannot see the first draft.

## Reading the log

Each task prints one line, for example:

```
[real tasks] G2 page | outcome tool | PASS | 3 credits | 41 s
```

The outcome of each turn is one of:

- `tool`: the write tool itself opened the drawer.
- `rescued`: a drawer opened, but only because the prose guard turned a plain reply into a plan.
- `prose`: a post or page arrived as plain words with no drawer.
- `asked`: chat asked a question instead of drafting.
- `seo`: an SEO proposal is in the drawer.
- `answer`: a plain answer.
- `error`: the turn failed.

A failure gives one reason code: `no_drawer`, `no_seo` (no SEO title and description written or proposed), `asked_first`, `wrong_type` (a new post instead of an update, or the other way), `wrong_target`, `wrong_post_type`, `too_short`, `too_long`, `missing_fact`, `lost_fact` (a fact the original held is gone), `not_fixed`, `invented_fact`, `claimed_action`, `unexpected_drawer`, `wrong_language`, `bad_status`, `site_changed`, or `error:<code>`.

The summary line gives the pass count overall and per category, how many write turns arrived as plain words (rescued and not), how many asked first, the credits and the minutes. A task line's credits are what its replies report; so does the summary's total, which also shows how far the Worker's counter has moved, because the counter lags behind the last turns of a run. A failed task's line adds what it did, per turn, with no model text: the tools called, which fixture posts it read, the plan staged (type, post type, which fixture, status, word count) and the reply's word count. A run that had to stop early says `partial` and does not count towards an exit test. The exit test pools three complete runs.

Nothing in the log is model text, a token count, the site token or a signing secret. The per task records also go to `.artifacts/reports/real-tasks.json` (no model text).

## Credits and the test site's allowance

A run spends real credits: about 110 for one pass of 27 turns (measured on the first complete managed run). That spend is real, and the credits line in the summary is the only place it shows.

The run puts the fixture site on the plan the Worker holds for the test site's token (the first log line names it), because the plugin only takes the Worker's models and streaming when the two plans match. That allowance is shared with the per pull request Real Integration tests. On the dev Worker only (host `plume-proxy-dev.plumewp.workers.dev`, and only when its dev routes answer), a run:

1. reads the test site's running total,
2. asks the Worker for the test site's dev signing secret (`/rotate-secret`),
3. sets the total to 0 for the pass (signed `/dev/set-usage`, the route the developer tools' "Reset to zero" uses),
4. sets it back to where it was at the end, and again from a shutdown handler if the run dies.

Things to know:

- Restoring is best effort. A cancelled or killed job can skip it. The first line of every run prints the allowance at the start, so a missed restore shows on the next run; reset the test site from the developer tools if it does.
- The restore can be up to one credit off (the Worker rounds up), and the dev route clears this month's per feature breakdown for the test site, which cannot be brought back.
- A per pull request run that overlaps a pass has its spend erased by the restore.
- Assumption: nothing else holds the CI test site's dev signing secret. The CI site is rebuilt on every run and never stores it.
- The new secret and every signature are masked in the Actions log before use, and no response body from these routes is printed.

On any other Worker nothing is rotated or set. A budget guard then starts a task only while at least 15 credits, plus 14 for each drafting turn or 5 for any other, would remain. A clock stops new tasks after 20 minutes.

## Running it

It needs `PLUME_CI_SITE_TOKEN` and `PLUME_PROXY_URL`, the secrets Real Integration uses. Without them every task is skipped, and a skipped run proves nothing.

In a wp-env tests container:

```bash
npx wp-env run tests-wordpress -- bash -c "
  cd /var/www/html/wp-content/plugins/plume-ai
  PLUME_CI_SITE_TOKEN='...' PLUME_PROXY_URL='...' \
  vendor/bin/phpunit -c phpunit-real-tasks.xml.dist
"
```

In GitHub Actions there is no workflow of its own yet. Until there is, a run is a manual dispatch of `PR Quality Checks` on a branch whose `phpunit-real-integration.xml.dist` points at `tests/RealTasks` for that one commit.

## Running on the provider connected in WordPress

The same tasks can run on the provider set up under Settings → Connectors instead of the managed service. **The provider bills your key for every run.** It needs WordPress 7.0 or later, a provider plugin, and that plugin's own key variable. It needs no site token.

| Variable | Value |
|---|---|
| `PLUME_REAL_TASKS_ROUTE` | `connected` |
| `PLUME_REAL_TASKS_PROVIDER` | `claude` (default), `openai` or `gemini`: the default provider, which decides the model order |
| `PLUME_REAL_TASKS_PLUGIN` | Full path to the provider plugin's main file inside the tests container |
| `ANTHROPIC_API_KEY`, `OPENAI_API_KEY` or `GOOGLE_API_KEY` | The key the provider plugin reads |

Set them in place of `PLUME_CI_SITE_TOKEN` and `PLUME_PROXY_URL` in the command above. A run fails, and does not fall back to the managed service, when no connected provider can write text. It does not stream, sets no allowance aside and reports no credits, so read the pass counts and the provider's own usage page.

## Changing a task

Add or change it in `TaskCatalogue`, keep the cheap tasks first, and add a unit test for any new rule in `tests/Unit/RealTasks/OutcomeClassifierTest.php`. A rule must be something a machine can check from the drawer, the reply or the site, never a matter of taste.
