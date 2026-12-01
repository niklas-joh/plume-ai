# Suggested next steps: cost harness (#1135)

Measures what an optional `suggestions` field (at most 3 short next steps) on the chat
reply tools would cost per message, before anything ships. Dev tooling only: nothing
here is deployed or included in the plugin zip, and it is to be deleted in a follow-up
`chore` PR once #1135 is decided. Results are private: they go to the owner only and are
never posted on the issue, the PR or any other public channel. Raw run data stays in the
gitignored `.artifacts/reports/1135/`.

## What is compared

- **Variant A**: the tools as `ToolRegistry::get_for_provider( 'claude' )` builds them today.
- **Variant B**: the same tools with `suggestions` added to `chat_response`, `plan_post`
  and `plan_update`, straight after `message` / `analysis` (see `variant.mjs`).
  `required` is unchanged, `submit_post_content` is unchanged and the system prompt is
  unchanged.

Three configurations, all sent straight to Anthropic with the exact bodies production
builds (`body.mjs`):

| Config | Body | Model |
|---|---|---|
| `managed-haiku` | What the Worker's `callClaude()` sends (no `tool_choice`) | Claude Haiku 4.5 |
| `managed-sonnet` | Same | Claude Sonnet 4.6 |
| `ownkey-sonnet` | `ClaudeProvider::build_body()` (`tool_choice: any`) | Claude Sonnet 4.6 |

`loop.mjs` replays `ChatRestController::send_message()` at c046f9b for one message:
up to 5 calls, single-use tools stripped once called, `submit_post_content` forced after
`awaiting_content`, and the same exits. Tool calls are answered from a fake gardening
blog (`site-fixture.json`) with `ToolExecutor`-shaped results. Suggestions are taken
from `chat_response`, otherwise from the `plan_update` / `plan_post` call, as the shown
message is. `generate_seo_meta`'s own SEO request is not replayed (it is the same in A
and B).

Credits use the Worker's formula, pinned to `src/credits.ts` by the tests:
`(input + output + 1.25·cache write + 0.1·cache read) × weight / 2000`, with Haiku 4.5
weight 1 and Sonnet 4.6 weight 3. A KV `config:models` override on a deployed Worker
could change the weights.

## How the cost is measured

1. **Input overhead (exact, free).** For every tool set a turn sends, the difference
   between `count_tokens` for variant B and variant A. A turn's overhead is the sum over
   its calls.
2. **Output overhead.** The `count_tokens` difference with and without the emitted
   `suggestions` value.
3. **Live A/B pass.** 20 prompts × A/B × 3 configurations = 120 turns. Used for the
   side effects only (fill rate, schema violations, tool-flow changes, reply length,
   latency, observed deltas), because single samples are noisy.
4. Extra schema tokens are billed at the cache rate of the call they rode on (0.1× on
   a cache read, 1.25× on a cache write), because the tools are the cached prefix.

`summary.md` reports median and p90 across prompts per configuration and category, a
monthly table for 30 / 100 / 300 messages (with the share of the free 100 and pro 500
allowances and the messages lost to quota), the side effects, every suggestion emitted
and a check against the agreed thresholds.

## Running it

From `plume-proxy/`:

```bash
# 1. Export the request fixture (system prompt + tools) from the plugin. Needs composer install.
php ../bin/bench/export-chat-request.php --out=../.artifacts/reports/1135/request-fixture.json

# 2. Mock mode: no network, no key, synthetic token counts. Checks the harness end to end.
npm run bench:suggestions

# 3. Count mode: mock turns, exact schema overhead from the free count_tokens endpoint.
CLAUDE_API_KEY=… npm run bench:suggestions -- --mode=count

# 4. Live mode, only after the owner approves the run and budget.
PLUME_BENCH_ALLOW_SPEND=1 CLAUDE_API_KEY=… npm run bench:suggestions -- --mode=live

# Rebuild the summary of a run directory.
node bench/chat-suggestions/report.mjs ../.artifacts/reports/1135/<run-id>
```

| Flag | Default | |
|---|---|---|
| `--mode` | `mock` | `mock`, `count` or `live` |
| `--configs` | `managed-haiku,managed-sonnet,ownkey-sonnet` | comma-separated |
| `--prompts` | `all` | comma-separated ids from `prompts.json` |
| `--fixture` | `.artifacts/reports/1135/request-fixture.json` | mock mode falls back to `test/bench/fixtures/request-fixture.json` |
| `--out` | `.artifacts/reports/1135/<run-id>/` | relative paths resolve from the repository root |
| `--budget-usd` | `8` | live mode stops before spend plus the next turn's estimate passes it |
| `--yes` | off | skip the live confirmation |

Each run writes `run.json` (git sha, fixture sha-256, flags, timestamps, per-tool-set
deltas), `results.jsonl` (one row per turn with a `calls[]` array), `summary.json` and
`summary.md` into the gitignored `.artifacts/`.

### Optional dev-Worker cross-check

```bash
PLUME_BENCH_ALLOW_SPEND=1 CLAUDE_API_KEY=… PLUME_BENCH_SITE_TOKEN=… \
  node bench/chat-suggestions/worker-check.mjs --spend
```

Sends the first call of at most 3 prompts (variant A) to
`https://plume-proxy-dev.plumewp.workers.dev/v1/chat`, and the same body straight to
Anthropic, then compares the served model, usage, and `credits_charged` against the
harness's credit maths. Any other host is refused. `PLUME_BENCH_SITE_TOKEN` must be a
dedicated dev-Worker site, never the CI or staging4 site, because the calls are charged
to it (a few credits). The result is a note, not a gate. The Worker does not read the
`X-Plume-No-Stats` header at c046f9b; it is sent so a later Worker can skip statistics.

## Safety

- Mock mode makes no network calls; the tests stub `fetch` to throw.
- `count` and `live` need `CLAUDE_API_KEY`. `live` also needs `PLUME_BENCH_ALLOW_SPEND=1`
  and a typed confirmation (or `--yes`), and prints the estimate first. The cross-check
  needs the same env flag, `--spend` and a confirmation.
- The key is only sent in the `x-api-key` header. It is never logged or written, and
  error bodies are redacted and cut to 300 characters.
- `pricing.json` holds list prices (Haiku 4.5 $1 / $5, Sonnet 4.6 $3 / $15 per million
  tokens). Confirm them before a live run.

## Expected cost

Mock and count: $0. Live: about $4.20 at list price for 120 turns (about $5.50 with
retries), billed to `CLAUDE_API_KEY`, with no Plume credits used. The `--budget-usd` check
runs before each turn against that turn's mock-based estimate, so a run may exceed the cap
by at most one turn. The cross-check uses a
few dev-site credits.

## Files

| File | Purpose |
|---|---|
| `../../../bin/bench/export-chat-request.php` | Writes the request fixture from the plugin's own code |
| `prompts.json` | The 20 prompts, each with a `mock_flow` for mock and count modes |
| `site-fixture.json` | Fake blog: 6 posts and 2 pages |
| `variant.mjs` | Variant B schema change |
| `body.mjs` | Managed and own-key request bodies |
| `loop.mjs` | `send_message()` replay and canned tool executor |
| `anthropic.mjs` | Real and mock clients |
| `credits.mjs` | Credit and USD maths |
| `stats.mjs` | Median, type 7 quantiles, overhead sums |
| `run.mjs` | CLI |
| `report.mjs` | `summary.json` and `summary.md` |
| `worker-check.mjs` | Optional dev-Worker cross-check |
