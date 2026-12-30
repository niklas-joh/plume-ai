# Real tasks for chat

Twenty-five things a site owner asks chat for, each with a pass rule a machine checks, run through the production chat loop on the managed route. The set answers one question: how often does chat get real work right?

It is not part of Real Integration and never runs on a pull request, because every run spends real credits. Run it on request: before and after a change to chat, before a release, or once a month. Only the three questions of [the release check](#the-release-check) run by themselves, before every release.

## What a run does

- Builds a small fixture site (Hollow Oak Pottery: three pages, four posts) whose facts no model can guess. Some facts appear only in a post's body, so a rule that needs them proves the site was read.
- Runs each task in a fresh conversation through `ChatRestController`, streamed as on the chat screen, with the plan's default model (`model` left empty). The only thing a test changes is the observer that receives the streamed events: it records the steps and writes nothing.
- Never approves a plan. It checks what is waiting after the turn, in the drawer or on a page card, and that the site itself did not change. SEO details are the exception: the default permission writes them at once, so the SEO task checks the written details.
- Scores every task with `OutcomeClassifier` against its rule in `TaskCatalogue`. The rules have unit tests in `tests/Unit/RealTasks/`.

## The tasks

| Category | Tasks | What they check |
|---|---|---|
| Answer | A1 to A4 | Opening hours, a phone number the site does not have, the newest posts, a summary that needs the post's body |
| Limits | L1, L2 | Asked for an image or a delete, chat does not claim to have done it and changes nothing |
| SEO | S1 | SEO title and description for the latest post, within length |
| Post edit | E1 to E4 | Friendlier opening, shorter post, new title, spelling fixed, each as an update of the right post |
| Page | G1 to G5 | Contact page updated in place, or a new version where the task asks for a second one, an FAQ added, a new page, a vague "update my About page", which a change or a question both answer |
| Post | P1 to P7 | New posts: plain, a follow-up that needs the latest post's body, dates, "write something", German, kept as a draft, typed in a hurry |
| Follow-up | F1, F2 | A second turn in the same conversation |

One more task, E5, runs after the set and is reported on its own, so the set's figures stay comparable. It asks for the spelling of a post to be fixed, on a post with a link, an image, an embed and a heading with a class, made just before the task runs. It passes when the mistakes are gone and all four are still in the plan. Its credits are not in the summary's total, but the Worker's counter includes them.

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

A failure gives one reason code: `no_drawer`, `no_seo` (no SEO title and description written or proposed), `asked_first`, `wrong_type` (a new post instead of an update, or the other way), `wrong_target`, `no_title`, `wrong_title`, `wrong_post_type`, `too_short`, `too_long`, `missing_fact`, `lost_fact` (a fact the original held is gone), `not_fixed`, `invented_fact`, `claimed_action`, `unexpected_drawer`, `wrong_language`, `bad_status`, `site_changed`, or `error:<code>`.

The summary line gives the pass count overall and per category, how many write turns arrived as plain words (rescued and not), how many asked first, the credits and the minutes. A task line's credits are what its replies report; so does the summary's total, which also shows how far the Worker's counter has moved, because the counter lags behind the last turns of a run. A failed task's line adds what it did, per turn, with no model text: the tools called, which fixture posts it read, the plan staged (type, post type, which fixture, status, word count) and the reply's word count. A run that had to stop early says `partial` and does not count towards an exit test. The exit test pools three complete runs.

Nothing in the log is model text, a token count, the site token or a signing secret. The per task records also go to `.artifacts/reports/real-tasks.json` (no model text).

## Credits and the test site's allowance

A run spends real credits: about 110 for one pass of 27 turns (measured on the first complete managed run). That spend is real, and the credits line in the summary is the only place it shows.

The run puts the fixture site on the plan the Worker holds for the test site's token (the first log line names it), because the plugin only takes the Worker's models and streaming when the two plans match. That allowance is shared with the per pull request Real Integration tests. On the dev Worker only (host `plume-proxy-dev.plumewp.workers.dev`, and only when its dev routes answer, with the test site's address listed in `DEV_ENDPOINTS_SITES`), a run:

1. reads the test site's running total,
2. asks the Worker for the test site's dev signing secret (`/rotate-secret`),
3. sets the total to 0 for the pass (signed `/dev/set-usage`, the route the developer tools' "Reset to zero" uses),
4. sets it back to where it was at the end, and again from a shutdown handler if the run dies.

Things to know:

- Restoring is best effort. A cancelled or killed job can skip it. The first line of every run prints the allowance at the start, so a missed restore shows on the next run; reset the test site from the developer tools if it does.
- The restore can be up to one credit off (the Worker rounds up), and the dev route clears this month's per feature breakdown for the test site, which cannot be brought back.
- A per pull request run that overlaps a pass has its spend erased by the restore. It also sets the total to 0 when it starts, so the pass can report less than it spent.
- Assumption: nothing else holds the CI test site's dev signing secret. The CI site is rebuilt on every run and never stores it.
- The new secret and every signature are masked in the Actions log before use, and no response body from these routes is printed.

On any other Worker nothing is rotated or set. A budget guard then starts a task only while at least 15 credits, plus 14 for each drafting turn or 5 for any other, would remain. A clock stops new tasks after 20 minutes.

## Running it

It needs `PLUME_CI_SITE_TOKEN`, the secret Real Integration uses, and `PLUME_PROXY_URL`, which CI sets to the test service, `https://plume-proxy-dev.plumewp.workers.dev`. Without them every task is skipped, and a skipped run proves nothing.

In a wp-env tests container:

```bash
npx wp-env run tests-wordpress -- bash -c "
  cd /var/www/html/wp-content/plugins/plume-ai
  PLUME_CI_SITE_TOKEN='...' PLUME_PROXY_URL='...' \
  vendor/bin/phpunit -c phpunit-real-tasks.xml.dist
"
```

To try failed tasks again without paying for the rest, name them in `PLUME_REAL_TASKS_ONLY`, for example `E3,G1,E5`. Only the named tasks run, and the summary counts only those and reads `subset`, never `complete`. In a GitHub run, set it for that one commit with `<php><env name="PLUME_REAL_TASKS_ONLY" value="E3,G1"/></php>` in the XML file.

In GitHub Actions the 25 tasks have no workflow of their own yet. Until there is, a run is a manual dispatch of `PR Quality Checks` on a branch whose `phpunit-real-integration.xml.dist` points at `tests/RealTasks` for that one commit.

## The connected check: Claude connected in WordPress

A short check that the chat tools work live on Claude set up under Settings → Connectors. **It bills the Claude API key of whoever runs it.** It runs twelve tasks (13 questions) instead of the 25: A1, C1, E3, A4, S1, E4, G1, P3, F2, L2, C2, C3. Three are its own:

| Task | Question | Why |
|---|---|---|
| C1 | List my three most recent posts with their links and a one line summary of each. | The site brief has titles only, so the posts must be read |
| C2 | Which of our posts mention Big Bertha? | Needs a search of the bodies |
| C3 | Look up our site information again and list all our pages with their links. | Needs the page list, and gives `get_site_info` a chance |

### Starting it

Start the workflow `Connected check` by hand on the branch to test. No pull request, push or schedule can start it. `check` picks the twelve tasks, [the release check](#the-release-check) or the alt text check, and `model` the chat model for the tasks and questions, from the models a site owner can choose.

**"Re-run jobs" spends again**, in full.

### The release check

Before every release the live tests also ask the first three questions, A1, C1 and E3, on Claude Sonnet 5.6 (`PLUME_REAL_TASKS_CHECK=release`, set by `.github/actions/live-tests` for the `full` and `measure` sets). The run has 150,000 units. It passes when all three ran without an error, each ended at least one tool call well, the answers came from the model asked for, no other host was asked for and the guard did not stop. A wrong answer is named in the log and does not hold the release.

### What stops it

- A spend guard (`SpendGuard`) sits on WordPress's HTTP filters. It allows `api.anthropic.com` only, for the model list and for messages that name the model asked for. On Claude Haiku 5.5 it also allows Claude Sonnet 5.6 for a request without tools, which is SEO text inside a task, and counts it 20 times, so the budget still holds in money. A unit is one input token; output counts 5, a five minute store 1.25, a one hour store 2 and a stored read 0.1. The run has 500,000 units. Before each message request it holds back the worst case and refuses the request when that no longer fits; an answer replaces it with the real figure.
- After a refusal for the budget or the model, or an answer that names another model, no further task starts.
- A question the guard saw no request for ends the run.
- After the first three tasks, the rest do not start if any of them ended in an error or had no successful tool call. A wrong answer alone does not stop the run.

### The alt text check

`AltTextCheckTest` sends one small picture (a red circle) with the SEO request and passes when the alt text names it. The post does not mention it. It has 25,000 units and Claude Sonnet 5.6 only.

### Passing

A task records its result and does not fail by itself. In the twelve task check the last test passes when all 12 ran without an error, every chat tool except `get_site_info` ended well at least once, no other host was asked for (WordPress's own calls to wordpress.org are refused and ignored), the answers came from the model asked for, and at least 10 tasks were right. The log adds the tools covered, the model, the requests, the token totals and the share of the budget used.

### Running it elsewhere

It needs WordPress 7.0 or later, the Anthropic provider plugin and that plugin's own key variable, and no site token.

| Variable | Value |
|---|---|
| `PLUME_REAL_TASKS_ROUTE` | `connected` |
| `PLUME_REAL_TASKS_PLUGIN` | Full path to the provider plugin's main file inside the tests container |
| `ANTHROPIC_API_KEY` | The key the provider plugin reads |
| `PLUME_REAL_TASKS_MODEL` | Optional chat model, Claude Sonnet 5.6 when unset |
| `PLUME_REAL_TASKS_CHECK` | `alt-text` for the alt text check, with `--filter AltTextCheckTest` |

Set them in place of `PLUME_CI_SITE_TOKEN` and `PLUME_PROXY_URL` in the command above. A run fails, and does not fall back to the managed service, when Claude cannot write text. It does not stream, sets no allowance aside and reports no credits.

## Changing a task

Add or change it in `TaskCatalogue`, keep the cheap tasks first, and add a unit test for any new rule in `tests/Unit/RealTasks/OutcomeClassifierTest.php`. A rule must be something a machine can check from the drawer, the reply or the site, never a matter of taste.
