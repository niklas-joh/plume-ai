# plume-proxy

Minimal Cloudflare Worker that protects the Anthropic API key for Free/Trial/Pro Managed users.
WordPress signs requests with HMAC-SHA256; the Worker validates the signature, enforces per-tier
monthly credit limits with a Durable Object counter, and forwards to Anthropic.

## wp-config.php constants

```php
// URL of the deployed Worker (or set via WP Admin → Plume Settings)
define( 'PLUME_PROXY_URL', 'https://plume-proxy.plumewp.workers.dev' );
```

## First-time setup

```bash
# 1. Install dependencies
npm install

# 2. Login to Cloudflare
npx wrangler login

# 3. Create KV namespaces and update wrangler.toml
npx wrangler kv namespace create USAGE_KV
npx wrangler kv namespace create USAGE_KV --preview

# 4. Set secrets (never commit these values)
npx wrangler secret put ANTHROPIC_API_KEY
# Signs registration challenges; see "Registration limits" below.
openssl rand -hex 32   # paste the output at the prompt
npx wrangler secret put REGISTRATION_CHALLENGE_SECRET
# Note: no PLUME_PROXY_SECRET wrangler secret is needed — HMAC signing uses a
# per-site secret that is generated on first registration and stored in KV.

# 5. Type-check
npm run typecheck

# 6. Local development. Wrangler reads secrets and vars from plume-proxy/.dev.vars
#    (gitignored), for example:
#      REGISTRATION_CHALLENGE_SECRET=<64 hex characters>
#      REGISTRATION_ALLOW_PRIVATE_HOSTS=1
npm run dev

# 7. Deploy
npm run deploy
```

## Smoke tests

```bash
# Missing signature → 401
curl -s -X POST http://localhost:8787/v1/chat \
  -H "Content-Type: application/json" \
  -d '{"user_id":1,"tier":"free","messages":[]}' | jq .
# {"error":"Invalid signature"}

# Wrong method → 405
curl -s http://localhost:8787/v1/chat | jq .
# {"error":"Method not allowed"}
```

## Tier limits (mirrors UsageTracker::FREE_CREDITS / PRO_MANAGED_CREDITS)

| Tier | Credits/month | Models |
|------|-------------|--------|
| free | 100 | Claude Sonnet 5.5 / Haiku 5.5, GPT-6 Luna, Gemini 3.1 Flash-Lite |
| pro_managed | 500 | Claude Haiku 5.5 / Sonnet 5.5 / Sonnet 4.6 / Opus 4.6 / Haiku 4.5, GPT-6 Sol, Gemini 3.6 Flash |
| pro_byok | — | bypasses proxy entirely |

Source of truth is `DEFAULT_TIER_MODELS` / `MONTHLY_CREDIT_LIMITS` in
`plume-proxy/src/index.ts` (overridable at runtime via the `config:models`
KV key) — this table is a snapshot, not authoritative.

Only the providers in `enabled_providers` are served natively. The compiled
default is Claude only (#1020): a managed chat for OpenAI or Gemini is answered
by Claude with the tier's default Claude model. See
[Managed providers](#managed-providers-enabled_providers).

### Per-feature default model

`FEATURE_DEFAULT_MODELS` in `plume-proxy/src/index.ts` gives a feature its own
default model. Two entries: SEO uses Claude Haiku 5.5 and the Generator uses
Claude Sonnet 5.5, both on every managed plan. Images has no entry and follows
the tier default. All three are billed a flat credit whatever model answers, so
no credit amount changes. Chat answers on Sonnet 5.5 by default too, and bills by
token (below).

SEO, Images and the Generator have no model picker, so `WORKER_CHOOSES_MODEL`
makes the Worker's choice win over a model named in the request. Every plugin
release asks for Sonnet 4.6 for the Generator, so this also gives sites the new
model without updating the plugin.

Both models think unless a request says otherwise, which the models they
replace never did, so the Worker turns thinking down on every request, chat
included: `disabled` for Haiku 5.5, and `between_tools` for Sonnet 5.5, which
answers `disabled` with a 400 (`MODEL_THINKING` in `providers.ts`). Without
that, a token cap could be spent on thinking that is billed as output. Their
safeguards can also decline a request (HTTP 200, `stop_reason: "refusal"`),
which the older models never did. A refusal is retried once on the older model
(`REFUSAL_FALLBACK_MODELS` in `providers.ts`: Haiku 5.5 to Haiku 4.5, Sonnet 5.5
to Sonnet 4.6) and only the category is logged. On a stream the retry happens
only when the refusal arrives before the first text or tool call
(`peekForRefusal` in `streaming.ts`), because after that the client has already
seen part of the reply. Add a model to that map only together with its fallback.

Sonnet 5.5 expects its thinking blocks back, complete and unchanged, between tool
calls. The Worker keeps them: a reply that has tool calls and thinking blocks
carries `assistant_content` (the assistant turn in order: `thinking`,
`redacted_thinking`, non-empty `text`, `tool_use`), and the plugin sends it back as
the assistant message of its next request, which passes through to Claude as it
is. A reply without thinking has no such field. For chat on this model the Worker
sends `thinking: {"type": "between_tools"}` and `output_config: {"effort": "medium"}`
(`CHAT_EFFORT` in `providers.ts`); the effort is the same on every request,
because Anthropic answers a differing effort mid conversation with a 400. Chat is
served by it by default: it is on both chat allow-lists and is the default model
on both managed plans, and Pro keeps Sonnet 4.6 on its list so a saved choice
works. Haiku 5.5 is the other free chat choice: chat sends it `thinking: {"type": "disabled"}`
(`MODEL_THINKING`), so it has no thinking blocks to give back. Weights are per model:
Sonnet 5.5 is 2.1 and Haiku 5.5 is 0.1, so a chat turn uses fewer credits than on Sonnet 4.6 (Sonnet 4.6 stays 3, Haiku 4.5
stays 1; a flat fee feature never reads the weight). A test pins the
allow-lists.

A request picks its model like this. For a feature whose model the Worker
chooses: the feature default for the provider that serves the request, else the
tier default. For chat: a requested model that is on the tier allow-list, else
the tier default. The feature default bypasses the chat allow-list on
purpose, and `GET /v1/config` is resolved without a feature, so `default_models`
and `models` keep describing chat. The table is compiled and not overridable
through the `config:models` KV key, so changing it needs a deploy.

### Limits on fixed price features

SEO, Images and the Generator have a fixed credit price, so the Worker serves the
request the plugin sends and no more (`src/flatFeatures.ts`), on every lane:

| Feature | User text | System text | `max_tokens` | Image |
|---|---|---|---|---|
| `seo` | 32,768 bytes | 4,096 bytes | 512 | one, inline |
| `images` | 32,768 bytes | 4,096 bytes | 512 | none |
| `generator` | 32,768 bytes | 32,768 bytes | 4,096 | none |

Only the last user message and the system text are sent on. Tools and earlier
turns are left out. Text over a limit is shortened at the end, on a whole
character, and `flat_request_clipped` is logged with the feature and part, never
the text. Bytes are counted after the JSON is decoded. Chat is not affected.

A limit must stay at or above what a released plugin version sends. Raise it and
deploy the Worker before the plugin asks for more. A PHPUnit test
(`tests/Unit/Proxy/FlatFeatureCapsDriftTest.php`) checks `max_tokens`.

**Replies with no text.** An SEO or Generator reply with no text is not charged.
Each one adds the fee it would have cost to a monthly count in the site's usage
counter, shared by both features and by the background lane. At
`UNCHARGED_LIMIT` (100: 10 drafts or 100 SEO replies) both features pause until
the next month: `403 empty_answer_limit`, or `429 background_unbilled_limit` on
the background lane. Nothing is sent to the provider or charged. Images and chat
carry on. If the count cannot be read, the request goes ahead. Batch jobs have
their own limit (below).

Each call sets its fee aside before it starts and gives it back when it ends, so
requests sent at the same time cannot all pass the limit together. While those
already running fill what is left, a further one is refused with
`403 requests_busy` (`429 background_busy` on the background lane) and can be
tried again. A fee nobody gives back lapses after ten minutes.

### Weekly check of drafted posts

A post drafted from chat is a `generator` call with surface `admin_chat`; the
Generator screen's calls carry `admin_generator` and are the baseline. Run this
against `plume_metrics` once a week (interactive lane only). `error_code`
`cancelled` marks a stopped draft and outcome `empty_answer` a reply with no text.
Refused and failed calls are left out. The Worker cannot see a Stop on a reply that
was not streamed, so that one counts as a draft.
Sites that do not share usage statistics are not counted.

```sql
SELECT
  blob5 AS tier,
  blob4 AS model,
  blob10 AS surface,
  sumIf(_sample_interval, blob6 = 'ok' AND blob7 != 'cancelled') AS drafts,
  SUM(_sample_interval * double4) AS credits,
  SUM(_sample_interval * double7) AS input_tokens,
  SUM(_sample_interval * double8) AS output_tokens,
  SUM(_sample_interval * double9) AS cache_read_tokens,
  SUM(_sample_interval * double10) AS cache_write_tokens,
  quantileExactWeighted(0.95)(double8, _sample_interval) AS output_tokens_p95,
  sumIf(_sample_interval, blob6 = 'empty_answer' OR blob7 = 'cancelled')
    / SUM(_sample_interval) AS share_empty_or_stopped
FROM plume_metrics
WHERE blob1 = 'chat'
  AND blob2 = 'generator'
  AND blob6 IN ('ok', 'empty_answer')
  AND blob13 = ''
  AND blob10 IN ('admin_chat', 'admin_generator')
  AND timestamp > NOW() - INTERVAL '7' DAY
GROUP BY tier, model, surface
ORDER BY tier, model, surface
```

## KV hotfix procedure (model weights)

Model token weights can be overridden via KV without a code deployment.
This allows emergency pricing corrections without a wrangler deploy cycle.

```bash
# Override a single model's weight (binding is USAGE_KV; shape: model_token_weight key)
# --remote targets the deployed Worker's KV; Wrangler 4 defaults to local storage.
# On the production Worker also add --preview false (see "Blocking a site"), because its
# USAGE_KV binding has both an id and a preview_id. Use --env dev, without it, for the dev Worker.
npx wrangler kv key put --binding=USAGE_KV "config:models" '{"model_token_weight":{"claude-opus-4-6":5}}' --preview false --remote
```

`getModelConfig()` in `index.ts` reads `config:models` from `USAGE_KV` and deep-merges
`parsed.model_token_weight` into `DEFAULT_MODEL_TOKEN_WEIGHT`, so a partial override
(only the Opus entry) does not discard other model weights.

Remove the key to revert to the code default:

```bash
# On production add --preview false (same reason as above); use --env dev without it for the dev Worker.
npx wrangler kv key delete --binding=USAGE_KV "config:models" --preview false --remote
```

> **`put` replaces the whole JSON value.** `config:models` is a single JSON
> document holding `tier_models`, `model_token_weight`, `enabled_providers`
> and `strict_tools`.
> Read the current value first (`npx wrangler kv key get --binding=USAGE_KV
> "config:models" --preview false --remote`) and repeat every field you want to keep in the new
> value, otherwise the put silently drops them.

## Tool calls are never forced

The Worker never asks a model to call a tool. Newer Claude models (Sonnet 5.5, Opus 5.5 and the
Fable and Mythos 5.x models) answer a forced tool choice with a 400, and nothing in Plume depends on
one: the plugin checks for itself that a turn ended properly, and a plain text reply simply ends the
chat. An older plugin that still sends `tool_choice: "any"` is ignored, because the request builders
for Claude, OpenAI and Gemini build the upstream body field by field and read no such field. A
leftover `force_tool_choice` or `tool_choice_models` entry in `config:models` is ignored in the same
way, so there is nothing to clean up.

## Strict tool definitions

Claude chat requests send each tool with `strict: true` and a closed schema (`additionalProperties: false`),
so Anthropic guarantees the model's arguments match the schema (`src/strictSchema.ts`, a mirror of the
plugin's `StrictSchema` class, both tested against `tests/fixtures/strict-tools.json`). A tool that uses
anything outside the supported subset, or that would pass Anthropic's limits (20 strict tools, 24 optional
parameters), is sent as a plain tool. **It is on by default, so there is nothing to set.** The `strict_tools`
field in `config:models` is only the kill switch: set it to `false` and the Worker sends plain tool
definitions within about a minute, with no deploy. Any value that is not exactly `true` also turns it off,
and so does a `config:models` value that is not valid JSON. A `strict` flag in the request body is never
read as "on".

```bash
npx wrangler kv key put --binding=USAGE_KV "config:models" '{"strict_tools":false}' --preview false --remote
```

The dev Worker has its own KV namespace, so repeat either command with `--env dev` to try it there first.

## Blocking a site (`config:blocklist`)

The owner can refuse a site without a deploy. The list is one KV key, `config:blocklist`, in
the same `USAGE_KV` namespace as `config:models`:

```json
{ "domains": [ "secret-archive.ru", "another-bad.example" ] }
```

How it works:

- **At registration** (`POST /register`) a listed site is refused with HTTP **403**
  `{ "error": "Registration refused", "reason": "site_blocked" }`. The check runs right after
  the signed challenge is checked (which needs no KV), and before the Worker fetches the site,
  before the "already registered" shortcut and before any KV write. A request with a junk
  challenge is refused first, with `Invalid or expired challenge` and no KV read. The plugin
  relies on the 403 status and the `site_blocked` reason.
- **On every authenticated request** a listed site gets the normal `401 Unauthorised`, so the
  plugin drops its token and tries to register again, which is then refused as above.
- **Nothing is deleted.** The site record, its `site_url:` key and its usage stay. Remove the
  entry (or the key) and the site works again within about a minute.
- **Matching.** An entry blocks the host and **every subdomain** (`bad.ru` covers `www.bad.ru`
  and `shop.bad.ru`, but not `notbad.ru`). Scheme, port, path, case and trailing dots are
  ignored, and a Unicode name matches its punycode form. An IPv4 entry matches that address
  only. Blocking a host blocks every path-based site on it.
- **Entries with no dot are ignored** (`ru`, `com`, `localhost`), so a typo cannot become a
  country or TLD block.
- **Fails open.** A missing key is normal. A read error, invalid JSON, a value that is not
  `{ "domains": [ ... ] }` or an ignored entry lets the request through and logs one warning with
  no content: `blocklist: read failed`, `blocklist: parse failed`, `blocklist: unexpected shape`
  or `blocklist: N entries ignored`. A wrong shape does **not** fail the `put`, so check it.
- **Privacy.** The Worker logs `site_blocked` with `{ via: 'register' | 'auth' }` only: never the
  host, URL, token, IP or the matched entry. A refused registration records one metric,
  `site_blocked`, with only the short hashed `site_ref` (the first 12 characters of the SHA-256
  of the site URL), and none when the site sent `X-Plume-No-Stats: 1`.

Run these from `plume-proxy/`. `--remote` is needed because Wrangler 4 defaults to local
storage. The **production** namespace needs `--preview false` as well: the production
`USAGE_KV` binding in `wrangler.toml` has both an `id` and a `preview_id`, so without the flag
Wrangler refuses the command because it cannot tell which one you mean. The dev binding has only
an `id`, so the dev commands use `--env dev` and no `--preview` flag.

```bash
# 1. Read the current list (empty on first use).
npx wrangler kv key get "config:blocklist" --binding USAGE_KV --preview false --remote > /tmp/blocklist.json

# 2a. Start a list.
npx wrangler kv key put "config:blocklist" '{"domains":["secret-archive.ru"]}' --binding USAGE_KV --preview false --remote

# 2b. Edit an existing list: change /tmp/blocklist.json, validate it, then put the whole file.
jq -e '.domains | type == "array" and all(type == "string")' /tmp/blocklist.json   # must print true
npx wrangler kv key put "config:blocklist" --path /tmp/blocklist.json --binding USAGE_KV --preview false --remote

# 3. Unblock everything (to unblock one domain, put the list without it).
npx wrangler kv key delete "config:blocklist" --binding USAGE_KV --preview false --remote
```

For the dev Worker, use the same commands with `--env dev` in place of `--preview false`, for
example `npx wrangler kv key get "config:blocklist" --binding USAGE_KV --env dev --remote`.

> **`put` replaces the whole value.** Read the current list first and repeat every entry you want
> to keep. Never paste a site record or a site token into the list. Keep the list short: it is parsed on every authenticated request.

**Smoke test after every edit**, in each environment you changed. The Worker checks the signed
challenge before it reads the list, so a made-up challenge only ever answers
`Invalid or expired challenge` and proves nothing about the list. Ask for a real challenge first
(fetching one costs no KV), then register a blocked site with it:

```bash
WORKER=https://plume-proxy-dev.plumewp.workers.dev   # production: https://plume-proxy.plumewp.workers.dev
TOKEN=$(curl -s "$WORKER/activation-challenge" | jq -r .challenge)
curl -s -i -X POST "$WORKER/register" \
  -H 'Content-Type: application/json' \
  -d "{\"site_url\":\"https://secret-archive.ru\",\"challenge_token\":\"$TOKEN\"}"
# expect HTTP 403 {"error":"Registration refused","reason":"site_blocked"}
```

The same token can be used again for 5 minutes, so to check that a subdomain is also refused,
repeat only the `curl` with a different `site_url` such as `https://www.secret-archive.ru`. Do not
smoke test with a site that is not on the list: an unblocked site goes on to the real site check,
and the Worker fetches it and may register it.

Takes effect in about 60 seconds (the KV edge cache), and the key is harmless until a Worker with
this code is deployed. Watch for `site_blocked` and `blocklist:` lines with
`npx wrangler tail --env dev`.

**Block, do not delete.** Deleting a site record frees the host to register again with a fresh
free allowance. Add it to the list instead.

**Cost of a blocked site on an older plugin.** An older plugin does not know `site_blocked`, so
it treats the refusal as a failed registration and retries about every 5 minutes while someone
keeps using an AI feature. Each attempt costs **0 KV writes and 1 read** (the list itself):
challenges are signed, not stored. That is up to roughly 288 reads a day per blocked site, against
100,000.

## Registration limits

Registering a site is anonymous, so every step that costs KV comes after a check that costs
nothing. A challenge is **signed, not stored**: `GET /activation-challenge` returns a 64-hex token
(version byte, issue time, random nonce, HMAC tag) signed with `REGISTRATION_CHALLENGE_SECRET`,
and `POST /register` checks the signature and the 5-minute expiry without touching KV. A token
can be reused within its 5 minutes; that buys outbound callback fetches only, which the limits
below bound.

A site keeps one registration however its address is written (letter case in the host, `www.`,
`http` or `https`, trailing or repeated slashes, `/index.php`). The `site_url:` key uses that one
form, and older records stored under another common form are still found. A registration made
over `https` is only returned when the callback was answered over `https`. Path letter case still
counts. In the limits below, an IPv4 client counts by its address and an IPv6 client by its /48.

| Limit | Value | Where |
|---|---|---|
| Challenges per client IP | 10 per 60 s | `REGISTRATION_IP_LIMITER` (binding) |
| Register attempts per client IP | 10 per 60 s | `REGISTRATION_IP_LIMITER` (binding) |
| Per network (ASN), each endpoint | 300 per 60 s | `REGISTRATION_ASN_LIMITER` (binding) |
| New sites per client IP | 2 per 60 s **and** 5 per UTC hour | `REGISTRATION_NEW_SITE_LIMITER` (binding) and the `RegistrationQuota` Durable Object |
| New sites overall | 200 per UTC day | `RegistrationQuota`, set by `REGISTRATION_DAILY_NEW_SITE_LIMIT` |

- **Bindings are burst brakes, not quotas.** Cloudflare only offers 10 or 60 second periods,
  counts are per location and eventually consistent, and a missing or failing binding (or a
  request with no network data, such as a local run) lets the request through. Change `limit` in
  `wrangler.toml` (production and `[[env.dev.ratelimits]]`) and deploy. Namespace IDs (1103-1105
  for production, 1203-1205 for dev) must be unique across the Cloudflare account.
- **The new-site caps are exact.** `RegistrationQuota` is one global SQLite Durable Object
  (migration `v2`). It is asked only after a **new** site has verified, increments the hourly and
  daily counts together, and prunes old rows on write. The hourly count is keyed by an HMAC of
  the client IP (an IPv6 address counts by its /48), so no raw IP is stored or logged. Raise the
  daily cap by editing `REGISTRATION_DAILY_NEW_SITE_LIMIT` (both var blocks) and deploying; a
  value that is not a positive integer means 200.
- **Over a limit:** HTTP **429** `Too many registration attempts. Try again later.` (or `Too
  many challenge requests.` on the challenge endpoint). The plugin retries after its normal
  5 minute backoff. Existing sites always get their token back; the caps only apply to new ones.
  The Worker logs `registration_new_site_refused` with `{ reason }` (`new_site_burst`,
  `ip_hourly`, `daily_cap` or `quota_unavailable`) and records the same reason as the
  `reg_rate_limited` metric's error code. A sustained `daily_cap` means someone is filling the
  day; real sites register the next day.
- **Fails closed.** A missing or failing `RegistrationQuota` refuses new sites with **503**
  `Registration temporarily unavailable`; existing sites are unaffected. A missing
  `REGISTRATION_CHALLENGE_SECRET`, or one shorter than 32 characters, makes both endpoints answer
  503 and log `registration_secret_missing` (never the value). Chat and other authenticated
  requests do not use the secret.
- **Site URLs.** Malformed input (not http or https, userinfo, a query, a fragment or a control character) gets
  **400** `Invalid site_url`. A well-formed URL whose host can never be reached from the edge
  (an IP address, `localhost` or `*.localhost`, `*.local`, `*.internal`, or a non-default port)
  gets **403** `{ "error": "Site verification failed", "reason": "network_error" }` without a
  fetch or any KV operation: the permanent "not reachable" diagnostic, which plugins from 1.13.3
  show and back off from for 6 hours. Paths (subdirectory installs) are fine.
- **Verification callback.** Redirects are not followed, except one same-host upgrade from
  `http:` to `https:` with the same path and query; anything else fails with `redirect_refused`.
  The callback must answer 2xx with a body saying `"verified": true` (read up to 8 KB; a BOM,
  whitespace or PHP notices in front are tolerated, as are `text/html` and `text/plain`), or it
  fails with `bad_response`. Both reasons are transient for the plugin.
- **Local development.** `REGISTRATION_ALLOW_PRIVATE_HOSTS=1` in `.dev.vars` lets localhost, IP
  and custom-port sites register against a local `wrangler dev`. It is honoured only when the
  request itself is addressed to `localhost`, `127.0.0.1` or `[::1]`; on any other host it is
  ignored and `private_hosts_flag_ignored` is logged once per isolate. Never put it in
  `wrangler.toml`.

### Secret setup and rotation

Generate a separate value for each Worker with `openssl rand -hex 32` and set it before deploying
code that needs it (older code ignores it). Run from `plume-proxy/`:

```bash
npx wrangler secret put REGISTRATION_CHALLENGE_SECRET --env dev   # dev Worker
npx wrangler secret put REGISTRATION_CHALLENGE_SECRET             # production Worker
```

Then watch `npx wrangler tail --env dev` for `registration_secret_missing` and
`registration_new_site_refused` lines after the deploy. Rotating the value invalidates challenges
issued in the last 5 minutes (the plugin retries after 5 minutes) and resets the hourly per-IP
counts. Nothing else depends on it.

### KV operations for registration

| Path | KV operations |
|---|---|
| `GET /activation-challenge` | 0 reads, 0 writes |
| `POST /register`: invalid input, bad or expired challenge, private host, missing secret, or IP/ASN limiter | 0 reads, 0 writes |
| `POST /register`: blocked site, or verification failed | 1 read, 0 writes |
| `POST /register`: registered over `https`, callback answered over `http` (403) | 3 to 7 reads, 0 writes |
| `POST /register`: already registered | 3 reads (up to 7 when stored under another form of the address), 0 writes |
| `POST /register`: new site refused by the new-site limiter or quota (429/503) | 5 or 6 reads, 0 writes |
| `POST /register`: new site | 5 or 6 reads, 2 writes (plus one Durable Object request, not KV) |
| `POST /register`: stale `site_url:` record whose `site:` record is gone | 6 or 7 reads, 2 writes (the stale key is overwritten) |

No path deletes a key. Keys written by the previous code (`challenge:*`, `challenge_ip:*`,
`reg_ip:*`) expire on their own within an hour.

## Managed providers (`enabled_providers`)

`config:models` may carry `enabled_providers`, the managed providers the Worker
serves for `/v1/chat`:

```json
{ "enabled_providers": [ "claude", "gemini" ] }
```

- Absent, or not an array → compiled default `DEFAULT_ENABLED_PROVIDERS`
  (`[ "claude" ]` while #1020 is in force).
- Unknown slugs and duplicates are dropped; `claude` is always added.
- A provider is **served** when it is enabled *and* its allow-list for the
  caller's tier is a non-empty array. A request for a provider that is not
  served is answered by Claude with the tier's default Claude model
  (`TEMPORARY(#1020)`); the response reports that real `model`, credits use its
  weight, and `wrangler tail` shows a `provider_substituted` log line (no content).
- KV reads may be cached at the edge for up to about 60 s.

The plugin mirrors the default as `ManagedCatalogue::FALLBACK_ENABLED`; both
sides pin the same literal in their tests.

### Re-enabling a provider

```bash
# Gemini (after its API credit is topped up). On production add --preview false (see "Blocking a site"); use --env dev without it for the dev Worker.
npx wrangler kv key put "config:models" '{"enabled_providers":["claude","gemini"]}' --binding USAGE_KV --preview false --remote
```

- Chats route natively within about 60 s. Plugins that read `/v1/config` pick up
  the change when their transient expires (up to 1 h).
- **OpenAI** additionally needs the #1006 Worker code (replacement model ids and
  weights) to be deployed first.
- Merge with any existing `tier_models` / `model_token_weight` overrides (see the
  caveat above).
- Back to Claude-only: delete the key (or put a value without `enabled_providers`
  if it holds other overrides):

  ```bash
  npx wrangler kv key delete "config:models" --binding USAGE_KV --preview false --remote
  npx wrangler kv key delete "config:models" --binding USAGE_KV --env dev --remote  # dev Worker
  ```

## Background lane (`POST /v1/chat/background`)

Unattended work (Plume Pro's Plan my week, scheduled agents) uses the managed service from its own
monthly pool, kept apart from the credits a site spends by hand. **The address is the
flag.** `/v1/chat` never reads a `background` field, so nothing a plugin forgets or fakes can
move a call between pools. An older Worker has no such route and answers 404, which spends
nothing.

Same body as `/v1/chat` plus `run_id` (a string of 1 to 40 characters from `A-Z a-z 0-9 _ -`).
The reply is today's reply with `credits_charged`, and **without** `credits_used` and
`credits_month`, because the plugin stores those as the site-wide interactive figure.

Defaults, in `src/credits.ts`. Only `pro_managed` has a background pool; every other plan has none, so the lane answers it `503 background_unavailable` before anything is spent and `GET /v1/config` reports the lane as off (changing one is a deploy):

| Limit | Value |
|---|---|
| Monthly pool per site | 240 credits on `pro_managed`, none on any other plan |
| One run | 60 credits on `pro_managed`, none on any other plan |
| Distinct run ids a month | 30 (a run is counted when a call in it is charged, so a call that fails uses up no run) |
| Request body | 32 KB (checked on `Content-Length` and while reading, so a chunked body is cut off at the limit) |
| Output tokens | 4,096 |
| Features | `chat` and `generator` only |
| Model | The plan's default, never a dearer one, and Claude only |
| Calls in flight | One per site, expiring after 180 seconds |

The Pro figures are sized for "Plan my week" at its cap of 4 posts a week (10 credits a post plus about 3 for the ideas) across a month with five Sundays: 43 credits a week, 215 in the month, with 25 to spare. Change the pool and that cap together. The tier is read from the Worker's own record at each call, so a site lowered to free (refund, expiry) is refused at once, and its month's total waits for it to be Pro again. The free plan has no pool because no free feature runs in the background; give it one only when one does.

`stream: true` is ignored. A pool that is used up refuses the call and never falls back to the
interactive allowance, and an empty interactive allowance never stops background calls.

Refusals are `{ "error": "...", "code": "..." }`; the plugin maps on `code`: `400
background_run_required`, `400 background_feature_unsupported`, `400 background_bad_request`,
`503 background_unavailable`, and `429 background_budget_exhausted`, `background_run_limit`,
`background_runs_limit`, `background_busy`. Size and sign-in refusals are the interactive
`413` and `401`.

Where it lives: three tables in each site's `UsageCounter` Durable Object (`background`,
`background_runs`, `background_inflight`), apart from the interactive `usage` table, so every
check and charge is atomic. A call is charged to the month the gate read, even if it ends after
midnight.
Rows older than three months are deleted on write. `/dev/reset-usage` and `/dev/set-usage` do
not touch these tables, and the dev Worker has no pool reset, so a dev site that spends its
pool waits for the next month.

Usage events carry `blob13` (`lane`, `background`, or `background_batch` for batch jobs) on every lane row, refusals included. On
those rows `credits_charged`, `credits_used_after` and `credit_limit` are the pool's figures.
The two BigQuery views that sum credits leave lane rows out. Sites that send `X-Plume-No-Stats`
leave no event, so for them the Durable Object is the only record of background spend and the
figures in a cost view are a lower bound.

### Switching it off

One KV key, `config:background`, in `USAGE_KV`. It **fails closed**: an absent key, or an object
whose `enabled` is absent or `true`, leaves the lane on; unparseable JSON, a value that is not an
object, `enabled` set to anything but `true`, or a KV read error switches it off. Off means the
address answers 503 `background_unavailable` and `/v1/config` says `lane: false`. KV is
eventually consistent, so allow about a minute. A plugin with a cached "lane on" keeps trying
for up to an hour and gets a plain 503, which spends nothing.

```bash
# Production also needs --preview false (see "Blocking a site"); use --env dev, without it, for the dev Worker.
npx wrangler kv key put config:background '{"enabled":false}' --binding USAGE_KV --remote --preview false
npx wrangler kv key delete config:background --binding USAGE_KV --remote --preview false   # back on
```

The lane costs Plume money on every site that uses it, and the cost is per site, so total exposure
is the number of sites times the cost of one site's pool. The cost figures are kept outside this
repository on purpose, so they are not repeated here. Keep a spend alert on the Anthropic account next
to this switch. If the default model moves to a cheaper one, the cost falls while a call still costs
the same credits. `config:models` can change the lane's model and weights without a deploy, which
moves the cost ceiling. One extra KV read happens per background call and per `/v1/config` call.

### Batch jobs (`POST /v1/chat/background/jobs`, `GET /v1/chat/background/jobs/{id}`)

Work that can wait (a weekly briefing, a draft for a post due days later) can run on Anthropic's
Message Batches API at half the price. Anthropic charges the batch price whatever a batch's
size, so each job is sent as a batch of one: no collector, no cron, no stored prompt. Claude only.

`POST` takes the same body as the synchronous lane (same checks, same 32 KB, same 4,096 output
tokens, `stream` ignored) and answers `202 { "job_id", "state": "pending", "retry_after": 180 }`.
`GET` collects it. States: `pending` (with `retry_after`), `succeeded` (the lane's usual reply
fields: `content`, `usage`, `credits_charged`, `model`, `tool_calls`), `refused`, `failed` or
`expired` (with `code` and `credits_charged: 0`). A batch finishes in under an hour as a rule and
Anthropic promises 24 hours; a batch past that expires and costs nothing.

* **Credits.** A job is charged once, when its batch has succeeded, with the function the
  synchronous route uses (`rawCreditsFor`) times `BATCH_CREDIT_FACTOR` (0.5, in `src/credits.ts`),
  so a batch call costs a site half of what the same call costs directly, the generator's flat fee
  included (5 instead of 10). Anthropic's batch price is exactly half the normal price for every
  Claude model, so the whole saving goes to the site (owner decision, 19 Dec 2026, replacing the
  same-credits choice of 18 Dec). If the batch discount ever changes, that one number changes. A
  refused, errored, cancelled, expired or empty answer charges nothing.
* **Reservations.** A pending job holds credits against the pool and its run: the flat fee for a generator
  job times the factor (5), and for a chat job half the worst call at the job model's own weight (14
  credits on Sonnet 4.6, 23 at weight 5). Both gates count them, so a
  synchronous call and a job cannot spend the same credits, and the pool can end past its limit
  by one call, as before. A synchronous call in flight holds no reservation, so the worst
  overshoot is a little more than one call. At most three jobs are pending per site.
* **Jobs that cost Plume and not the site.** Anthropic bills the tokens of a refused or empty
  answer and the site is charged nothing, so a site may have at most `BATCH_UNCHARGED_LIMIT` (10)
  of them a month; the next submit answers `429 background_unbilled_limit`. Expired, errored and
  cancelled batches are not billed by Anthropic and do not count.
* **Polling.** At most one status call to Anthropic per job every 180 seconds, enforced in the
  site's Durable Object. A poll sooner answers the stored state with `retry_after` and makes no
  upstream call. A trouble reaching Anthropic (429, 5xx, timeout, each call limited to 20 to 30
  seconds) answers `pending` and never fails or expires a job on its own; only an answer from
  Anthropic does, or three days of nothing but trouble past the 24 hours. A settled job can be collected again until Anthropic drops the
  result (29 days) and is not charged again.
* **Abandoned jobs.** A job still pending after 24 hours gets one last check on the same site's
  next submit (at most one check per 180 seconds, like any poll) and is charged if its batch
  succeeded, otherwise released. A job Anthropic still reports as running an hour after its 24 hour
  limit is released as expired. There is no cron: a site that never submits or polls again leaves
  at most three finished batches uncharged.
* **Content.** The Durable Object row (table `background_jobs`) holds ids, feature, model, month,
  run and credit figures only. The reply is fetched from Anthropic when collected and never
  stored. A job id is a random UUID and is looked up only in the caller's own counter, so another
  site's id answers 404 `background_job_not_found`.
* **Refusals.** As the lane, plus `429 background_jobs_limit`, `429 background_unbilled_limit` and
  `503 background_batch_unavailable`.
  Anthropic's refusal fallback does not exist in a batch, so a `refused` job is simply not charged.
* **Usage events.** `blob13` (`lane`) is `background_batch` on batch rows: one at submit (202,
  no credits), one when the job settles or is released, none for a pending poll. The credit views
  keep only `lane = ''`, so these rows are left out of them like the lane's.

Switching only batch off: `config:background` takes `{"batch":false}` (it fails closed like
`enabled`: any other value of `batch`, unparseable JSON or a KV error switches batch off).
Submitting then answers 503 `background_batch_unavailable` and `/v1/config` says
`background.batch: false`; the synchronous lane keeps working, and jobs already submitted are
still collected and charged.

```bash
npx wrangler kv key put config:background '{"batch":false}' --binding USAGE_KV --remote --preview false
npx wrangler kv key delete config:background --binding USAGE_KV --remote --preview false   # back on
```

At batch prices a pool spent at the worst rate costs the same as on the synchronous lane, because a
batch credit buys twice the work. Refused or empty jobs, which Anthropic bills and the site does not
pay for, are capped at ten a month (plus the three that may be pending). Typical use stays far under the
pool, so the saving is the customers' headroom and not a lower bill. The cost ceilings are kept outside
this repository. Anthropic keeps batch requests and results
for 29 days and the Batch API is not eligible for zero data retention (the account is on standard
retention, the owner confirmed on 18 Dec 2026). The batch rate limit (1,000 requests a minute on
the Start tier, shared by all batch calls) allows about 1,000 pending jobs polled at the minimum
rate; the minimum gap is `BATCH_POLL_SECONDS` in `src/background.ts`.

## `GET /v1/config`

Bearer-authenticated and read-only. Response for the metered tiers:

```json
{
  "credit_limit": 500,
  "tier": "pro_managed",
  "default_models": {
    "claude": "claude-sonnet-4-6",
    "openai": "claude-sonnet-4-6",
    "gemini": "claude-sonnet-4-6"
  },
  "enabled_providers": [ "claude" ],
  "models": { "claude": [ "claude-sonnet-4-6" ] },
  "streaming": true,
  "background": { "lane": true, "batch": true, "monthly_credits": 240, "run_credits": 60 }
}
```

| Field | Meaning |
|---|---|
| `credit_limit` | Monthly credits for the tier. |
| `tier` | The site's tier. |
| `default_models` | Model a chat for each provider uses when it names none. For a provider that is not served this is the Claude model that answers it. A provider is omitted only if no route can be resolved (Claude's own allow-list empty). |
| `enabled_providers` | Providers served natively for this tier, in canonical order. |
| `models` | Allow-list per served provider for this tier. |
| `background` | The background lane (see "Background lane"). `lane` is `true` exactly when `POST /v1/chat/background` would not answer 503. The amounts are reported so a later screen can read them from here, but no plugin screen may print a credit figure. `batch` is `true` exactly when `POST /v1/chat/background/jobs` would not answer 503 `background_batch_unavailable` (see "Batch jobs"); it is never `true` while `lane` is `false`. `null` for `pro_byok`. |
| `streaming` | Always `true`: this Worker accepts `stream: true` on `/v1/chat`. The plugin sends the flag only when it sees this, so an older Worker never receives it. Present on every tier, `pro_byok` included. |

For `pro_byok`, `credit_limit`, `default_models`, `enabled_providers` and
`models` are all `null` (BYOK sites never use the proxy).

## Streaming `POST /v1/chat`

Send `"stream": true` in the body to get a `text/event-stream` reply. Only exactly
`true` streams, and only for the `chat` and `generator` features; `seo`, `images`
and every other value get the usual JSON reply. Every check before the upstream
call (401, 413, 400, 403, 429) and an upstream non-2xx answer (503
`provider_unavailable`) still answer JSON. The Worker commits to `200` only once the
upstream provider has answered 2xx headers.

Wire format (one SSE message per event, `data` is JSON):

| Event | Data | Notes |
|---|---|---|
| `start` | `{ model, usage? }` | Exactly one, first. `usage` (input and cache counts) on Claude only. |
| `text` | `{ delta }` | Reply text. For Claude only the first non-empty text block, matching the JSON `content`. |
| `tool_start` | `{ index, id, name }` | `index` is the call's position in the final `tool_calls`. |
| `tool_delta` | `{ index, partial_json }` | Joined fragments are the call's JSON arguments. |
| `credits` | `{ so_far }` | Running estimate of the charge, at most once per second. |
| `done` | the JSON reply body | Exactly what the same request without `stream` returns. |
| `error` | `{ code, error }` | `provider_unavailable` or `internal_error`. Terminal: no `done` follows. |

`done` is authoritative. The streamed `text` is a live preview only: for a Gemini reply that
holds both text and a function call, `done.content` is `''` (exactly as the JSON reply drops the
text) although the text was streamed. The plugin (S2b) must store and render the reply from
`done`, never from the concatenated `text` deltas.

Billing:

- A completed stream is billed by the same code on the same usage numbers as the
  JSON reply, so `credits_charged` is identical (pinned by
  `test/chat-stream-contract.test.ts`).
- A cancelled stream (the plugin aborts on Stop) is billed for the partial call
  from `waitUntil()`: Claude uses the `message_start` input and cache counts and
  `max(output_tokens, ceil(streamed_chars / 4))`, capped at the request's max
  tokens; Gemini uses the last cumulative `usageMetadata`; OpenAI keeps reading for
  up to 20 s for its usage chunk, else estimates. With no usage reported yet, the
  input is estimated from the request size.
- A stopped `generator` is billed by its tokens, never more than its flat 10
  credits (owner decision Q1). A completed one costs the flat 10.
- An upstream failure after the stream started is not billed, like a failed JSON
  call. The metric records `upstream_stream` (status 503). This includes a body that
  ends before the provider's end marker (Claude `message_stop`, OpenAI `[DONE]`,
  Gemini `finishReason`): it gets an `error` event and never `done`.
- A cancel is recorded as status 200 with error code `cancelled` (or
  `usage_write_failed` when the charge could not be saved).
- The rate-limit read happens before the stream and the charge after it. The charge is one
  atomic step, however long the stream ran (see "Usage counter").

## `GET /v1/usage-breakdown`

Bearer-authenticated and read-only (#860). Returns the site's credits and actions per
feature for the current month and the two before it, newest first:

```json
{
  "months": [
    {
      "month": "2026-11",
      "recorded": true,
      "features": {
        "chat":      { "credits": 42, "actions": 17 },
        "generator": { "credits": 30, "actions": 3 },
        "seo":       { "credits": 4,  "actions": 4 },
        "images":    { "credits": 0,  "actions": 0 }
      }
    },
    { "month": "2026-10", "recorded": true,  "features": { "…": "all four features" } },
    { "month": "2026-09", "recorded": false, "features": { "…": "all four at 0" } }
  ]
}
```

| Field | Meaning |
|---|---|
| `month` | `YYYY-MM` (UTC). |
| `recorded` | `false` when the month has no stored breakdown: no billed calls, a total set by a `/dev/*` route, a total copied from a KV key without a readable breakdown, or a failed read. |
| `features` | Always all four features, zero-filled. |
| `credits` | Sum of each call's whole `credits_charged`. Across features this equals the rounded-up primary total, except in a month whose total was partly counted in KV (see "Usage counter"). |
| `actions` | User-visible actions. Every billed generator, SEO or image call is one; a chat call counts only when it is a fresh user turn, not a tool-result continuation of the agentic loop. |

There is no `total`: the plugin computes it from the features. Every key is built only
from the authenticated token; the query string and body are ignored. Any tier may call
it (a `pro_byok` site simply has no data). `405` for anything but `GET`, `401` for a
missing or unknown token. One call to the site's counter serves all three months, so if it
fails every month is reported as `recorded: false` and `used` is left out, instead of failing
the request.

### Usage counter

Monthly credit totals and breakdowns live in `UsageCounter`, a SQLite-backed Durable Object,
one per site, one row per month (#665, #1121). It is the only store: the Worker writes no usage
to KV.

- **Atomic charges.** Each charge is one step that adds the raw units, works out the whole
  credits charged and adds them to the breakdown, so concurrent calls never lose an increment
  or share a stale starting total. The total is a float; only the charge is rounded.
- **In-flight calls are still charged.** The limit is checked before the provider call and
  charged after it, so calls already running when a site reaches its limit finish and are
  charged. The total stays exact; a burst can overshoot the limit by what was already in
  flight. Holding credits back before the call is a possible follow-up.
- **The breakdown is display-only.** Nothing enforces or bills against it.
- **A failed charge** still delivers the reply and logs `usage_write_failed`. It is not
  retried, because a retry could charge twice.
- **Rows expire on write.** Months older than the breakdown window are deleted when the site
  is next charged, so each object holds a few rows.
- `/v1/usage-breakdown`, `/dev/set-usage` and `/dev/reset-usage` use the same counter. The two
  dev routes also clear the month's breakdown, which cannot match an arbitrary total.
- A new migration tag is needed to change the class later; `v1` creates `UsageCounter`.

#### Totals copied in from KV

Older Workers counted in the KV key `usage:{siteToken}:{YYYY-MM}`: the value is the running
total as a float string and the metadata is the breakdown,
`{ "v": 1, "features": { "chat": { "credits": n, "actions": n }, … } }`.

- **Nobody is reset.** The first time a site's month is touched, the object copies that
  month's KV total and breakdown in, before the limit check. This is one KV read per site and
  month, and the key is never written. If the read fails or the value is not a number, the call
  fails before the provider is reached, rather than counting from zero.
- **The copy can miss a little, in the site's favour.** A KV read can be about a minute old,
  and a call still running on an older Worker version charges KV when it ends. Neither is read
  again, so no call is charged twice.
- **The copy is temporary.** A key for month M expires at 00:00 UTC on the 1st of M+3, when M
  also leaves the history. From the 1st of (last month written to KV) + 3 the copy can be
  removed. Not before, or a site would start a month with a fresh allowance.

#### Rolling back to a Worker that counts in KV

Usage counted in the object is not written back to KV. A rollback returns each site to its old
KV total for the month, or to 0 for a month that has no key, so sites get credits back and
never lose them. Deploying the counter again ignores what was counted in KV meanwhile, for any
month that already has a row in the object. A Cloudflare version rollback lasts only until the
next deploy of `main`, so the change has to be reverted there too. Background pools are not
affected.

#### Workers Free limits

A billed chat call makes 3 KV reads and 2 Durable Object requests (the pre-call read and the
charge). KV reads run out first: 100,000 a day is about 33,000 billed calls. The Durable
Object limits are 100,000 requests, 5 million rows read and 100,000 rows written a day, shared
by every object class and by the dev Worker. Check Cloudflare's current limits.

- If an object request limit is exceeded, the check before the call fails, so chat answers a
  5xx and no provider call is made until 00:00 UTC.
- If only the rows-written limit is used up, reads still work and charges fail: calls are
  served, not counted, and logged as `usage_write_failed`.

#### KV operations (Workers Free plan)

Both Workers run on Workers Free: 100,000 KV reads a day, and 1,000 writes a day for the
whole account (deletes and lists have their own separate limits of 1,000 a day each). Chat,
the history view and the dev usage routes write **nothing** to KV. Every authenticated
request also reads `config:blocklist` once (see "Blocking a site"), which is one extra read,
edge-cached for about 60 seconds, and never a write. Unknown tokens never reach that read.
Registration has its own table under "Registration limits". The other paths:

| Path | KV operations |
|---|---|
| Billed `/v1/chat` call (including a zero-credit tool continuation) | 3 reads, 0 writes: `site:`, `config:blocklist`, `config:models`. A site's first call of a month reads `usage:` once more, to copy it into the counter. |
| Rejected `/v1/chat` (429) | 2 reads, 0 writes |
| 401 for an unknown token | 1 read, 0 writes |
| 400 / 403 / 413 after authentication | 2 reads, 0 writes |
| `GET /v1/usage-breakdown` | 2 reads (`site:`, `config:blocklist`), 0 writes. Plus one `getWithMetadata()` for each of the three months not yet copied into the counter. |
| Usage-screen load in the plugin | 0 while its transients are warm. On a 5-minute breakdown transient miss, 2 reads (5 before the months are copied); when the daily `/v1/config` credit-limit transient also misses, up to **5 reads** (3 + 2), or 8. Never a write. |
| `/dev/reset-usage`, `/dev/set-usage` (dev only) | 2 reads, 0 writes each. |
| `POST /rotate-secret` | 2 reads, 0 writes (3 reads when the secret has its own key). The first call for a site with no secret: 3 reads, 1 write. Over its limit: 2 reads, 0 writes. |

The signed `/dev/*` routes make one more read when the secret has its own key.

**Tier sync secret.** The Worker signs tier updates to a site with a secret the site also
holds. It is made at registration and kept in the site record. A site registered before that
gets one from `POST /rotate-secret`, stored under `tier_secret:{token}`; the record is not
rewritten. Readers look in the record first, then in that key. The route returns the stored
secret and creates one only when there is none. It allows 5 calls a minute per site and
location (`ROTATE_SECRET_LIMITER`); a missing or failing limiter allows the call.

## Freemius webhooks

`POST /webhooks/freemius` receives Freemius events for the Plume Pro product. In
**shadow mode** (the default) it proves that signatures, payloads and the Freemius API
work, and changes nothing: it writes nothing to KV, so no site tier changes. In `link` mode
it also lowers and raises sites that linked a licence, see "Webhook in `link` mode" below.

What the route does, in order:

1. `405` unless `POST`.
2. `503` when `FREEMIUS_MODE` is set to anything but `shadow` or `link` (absent means `shadow`), or
   when `FREEMIUS_PRODUCT_ID` or `FREEMIUS_SECRET_KEY` is missing. A `503` makes Freemius
   retry, so nothing is lost while the Worker is being configured.
3. `413` above 512 KB.
4. `401` when `X-Signature` is missing or is not the hex HMAC-SHA256 of the raw body bytes
   keyed with the product secret key. The body is not parsed before this check passes.
5. `400` when the body is not a JSON object with a `type`.
6. `403` when `String( plugin_id )` is not `FREEMIUS_PRODUCT_ID`.
7. Sandbox events are answered `200` and ignored unless `FREEMIUS_ACCEPT_SANDBOX = "1"`
   (dev Worker only). Freemius documents `environment` (0 production, 1 sandbox) on
   License, Payment, Subscription, Cart, Trial and Plugin objects, but not on Install or
   on the event itself, so an event whose only object is an install cannot be recognised
   as sandbox from its payload.
8. Unknown event types: `200`, logged, nothing else.
9. Handled event types (plan section 3.4): one `getInstall()` and one `getLicense()` read
   against `https://api.freemius.com/v1/products/{product_id}/...` with the API Bearer
   token, then one `freemius_webhook` log line and `200`. API failures are logged and still
   answered `200`, because shadow mode decides nothing.

The log line holds the event type and id, the plugin, install, licence and plan ids, where
the licence id was found (`license_id_source`), sandbox fields (the documented
`environment`, plus the guessed `is_live`, `is_sandbox` and `sandbox`, kept only as
evidence; boolean or numeric values only), and the
**key names** of the event, its `data`, each entry of `objects` and each API result. It
never holds values from those objects: no emails, names, IP addresses, site URLs, titles,
user ids, secrets or tokens.

### Owner setup

Do this on the dev Worker first, then on production.

1. In the Freemius Developer Dashboard, open the Plume Pro product, then **Settings > API &
   Keys**, and note the product id, the secret key and the "API Bearer Authorization
   Token". Regenerating the secret key also regenerates the API token, so after any
   regeneration update both `FREEMIUS_SECRET_KEY` and `FREEMIUS_API_TOKEN` together on
   every Worker that uses them.
2. Set the secrets (run from `plume-proxy/`; values are prompted for, never committed):

   ```bash
   npx wrangler secret put FREEMIUS_SECRET_KEY --env dev
   npx wrangler secret put FREEMIUS_API_TOKEN --env dev
   # production, once dev works:
   npx wrangler secret put FREEMIUS_SECRET_KEY
   npx wrangler secret put FREEMIUS_API_TOKEN
   ```

3. Put the product id in `wrangler.toml` (`FREEMIUS_PRODUCT_ID`, under `[vars]` and under
   `[env.dev.vars]`) and deploy (`npm run deploy:dev`; production deploys with the release
   run). It is not a secret, and a value set only in the Cloudflare dashboard is
   overwritten by the next `wrangler deploy`.
4. In Freemius, add a webhook listener for the product:
   - dev: `https://plume-proxy-dev.plumewp.workers.dev/webhooks/freemius`
   - production: `https://plume-proxy.plumewp.workers.dev/webhooks/freemius`
   - events: `license.created`, `license.activated`, `license.updated`,
     `install.plan.changed`, `install.plan.downgraded`, `license.quota.changed`,
     `license.extended`,
     `license.shortened`, `license.deactivated`, `license.expired`, `license.cancelled`,
     `license.deleted`, `payment.created`, `payment.refund`, `payment.dispute.created`,
     `payment.dispute.lost`, `subscription.cancelled`, `subscription.renewal.failed.last`,
     `install.url.updated`, `install.uninstalled`, `install.deactivated`.
5. Watch the dev log with `npx wrangler tail --env dev` and send sandbox test events (a
   sandbox checkout with a test card, then activate, deactivate and cancel the licence).
   Check, for each event, that:
   - the response is `200` and the log shows `outcome: "shadow_logged"`;
   - `api.install.ok` and `api.license.ok` are `true` (the Bearer token works);
   - `license_id_source` and the key lists match what the reconciliation code expects;
   - `sandbox_markers` shows `objects.license.environment: 1` (or another object's
     `environment`) for sandbox events. If sandbox events reach the Worker without it,
     use a separate "Plume Pro (dev)" product whose webhook targets only the dev Worker.
6. The Worker logs key names only, so take the payloads from the Freemius dashboard's
   event log. Copy one payload per event type, with every personal value replaced, into
   `test/fixtures/` for the reconciliation PR. Never commit a real email, name, IP address
   or site URL.

## `POST /v1/licence/link` (Pro licence to managed credits)

Lets a site that holds a valid Plume Pro licence on Freemius use the Pro credit
allowance (`pro_managed`). **Off by default:** the route answers `503 not_enabled` until
`FREEMIUS_LINK_ENABLED = "1"` and both `FREEMIUS_PRODUCT_ID` and `FREEMIUS_API_TOKEN` are
set. Nothing in the plugin calls it yet.

The site sends its Bearer token and `{ "install_id": "...", "license_id": "..." }` (the
second is optional). The Worker trusts neither id:

1. It reads the install from Freemius, asking for named fields only so the install's
   secret key never reaches the Worker, and requires the product to be ours.
2. The install's URL must be the site's registered URL, comparing host and path and
   ignoring scheme, `www.`, port, case and a trailing slash. Registration proved the site
   controls that URL. Without this, any registered site could name another buyer's
   install id. The path counts because subdirectory sites on one host can have different
   owners. An install Freemius does not have gets the same `403` as one on another site,
   so install ids cannot be probed.
3. It reads the install's licence and requires it to be ours, not cancelled, not past its
   expiry (`expiration` null is lifetime) and marked production (`environment` 0). A
   licence that does not say so is refused, and a sandbox licence counts only when
   `FREEMIUS_ACCEPT_SANDBOX = "1"` (dev Worker). An expiry the Worker cannot read is a
   `502`, never a downgrade, so a change in Freemius's date format cannot lower paying sites.
4. A free site then becomes `pro_managed`. A `pro_byok` site keeps its tier.

Answers: `200 { linked, tier, reason? }` (`reason` says why a site was not linked:
`install_inactive`, `no_licence`, `licence_expired`, `licence_cancelled`, `licence_sandbox`,
`licence_environment_unknown`, `licence_not_found`, `licence_other_product`),
`400 invalid_install_id`, `401`, `403 site_mismatch`, `409 licence_mismatch` (the plugin's
licence id differs from Freemius's), `409 install_held`, `429 too_soon`, `502
freemius_unavailable` or `licence_unreadable`, `503 not_enabled`.

**Throttle.** About one check a minute per site, however it ends and whatever install id
it names (`429` with `Retry-After`). It is the `LICENCE_LINK_LIMITER` rate limit binding,
in memory at the edge with no KV writes (the account has few KV writes a day), so it is per
location and slows a burst rather than capping it exactly. Unbound or failing means allow.

**One install, one registration.** Credits are counted per site token, so an install
should fund one registration. `freemius:install:{id}` holds the token. A second
registration at the same address (http and https, with and without `www`) is refused with
`409 install_held` while the first has checked in the current UTC month. A registration at
a different address (the site moved domain), or one whose holder has not checked this
month, takes the install over and the old holder falls back to free. Known limit: in the
worst case two registrations at one address can each hold the install in alternate
months, so an install can use up to two allowances a month. To release an install by hand,
delete `freemius:install:{id}` and lower the old `site:` record. Two requests in the same
instant can both pass. Only a free site, or one this route raised, takes an install.

**Lowering.** A later check that finds the licence no longer valid lowers a site this
check raised from free (`freemius.raised`), never a site that was already Pro or is `pro_byok`. The site record is read again after the Freemius
calls, but KV has no compare-and-set and a read can come from the edge cache for up to a
minute, so a tier change written from another location at the same moment can
still be overwritten. A lifetime licence (no expiry) is never lowered by the passing of time, though a cancel or refund
still lowers it; owner decision, 7 Dec: lifetime licences are not on the immediate roadmap, so a
no-expiry licence keeps a site raised until it is cancelled or refunded. Between checks the
Freemius webhook lowers and raises sites, see below.
**Turning the flag off stops new links and checks; it does not lower sites that are
already Pro.** Tiers freeze where they are.

**Before turning the flag on** in an environment: `FREEMIUS_PRODUCT_ID` is 47394 on that
Worker, `FREEMIUS_MODE = "link"` so the webhook lowers sites, a deliberate decision on whether lifetime licences get managed credits,
and a plan for an `install_held` answer (the plugin should show it as "pending, contact
support", not as an error).

KV: a successful link is one site-record read, up to two reads and writes in
`claimInstall`, a re-read and one write. A check that changes nothing is written at most
once a month. Up to two Freemius API reads per check.

### Webhook in `link` mode (lowering and raising between checks)

Set `FREEMIUS_MODE = "link"` as well as `FREEMIUS_LINK_ENABLED = "1"` and the Freemius webhook stops
being a log and starts reconciling. It still verifies the signature, the product and the sandbox rule
first. Then, for each handled event, it works out which sites to look at and re-checks each one:

- An install event names an install. A licence event names a licence, and the Worker finds that
  licence's installs in `freemius:license:{id}`, a JSON list of install ids written when a site
  links (a new install is one extra KV write; daily checks write nothing). The list keeps the
  newest 50 installs. The first `MAX_INSTALLS_PER_EVENT`, newest first, are re-checked within the event itself. The rest
  go to that licence's queue (the `LICENCE_RECONCILE` Durable Object, see below).
- Nothing in the event decides anything. Each install and licence is read again from Freemius (one
  licence read per event) and judged by the same code as the link route, so the two cannot disagree.
- Only an install a site has already linked through the route is touched
  (`freemius:install:{id}` holds a site whose record names that install). A webhook can lower such a
  site (licence expired, cancelled, refunded, install uninstalled, deleted or moved to another
  address) and raise it again (a renewal), but never gives the allowance to a site that has not
  asked for it. The same limits apply: only a free site is raised, only a site Freemius raised is
  lowered, never one that was already Pro or is `pro_byok`.
- A change is written once, and the site is told at once with the usual signed tier push. An answer
  that has not changed writes nothing.
- A Freemius read or a storage write that fails answers `502` after the other installs are checked,
  so Freemius retries the event; nothing is lowered on a failed read. A licence expiry the Worker
  cannot read is counted (`unreadable`) and answered `200`, since a retry would fail the same way;
  nothing is lowered. (No plugin calls the link route yet, so there is no daily check behind this; a
  later check from the plugin will be the backstop once it ships.)
- Known limits: the licence list is a read-modify-write, so two sites of one licence linking in the
  same instant can lose an entry (a later check from the plugin would still reach that site), and a site record write
  can overwrite a tier change landing in the same minute, as the route can. Refunds lower a
  site only if Freemius marks the licence cancelled or the install inactive: prove that with a
  sandbox refund on the dev Worker before production.
- Link mode without `FREEMIUS_LINK_ENABLED` and the API token behaves as shadow and logs
  `link_not_enabled`. Sites linked before the webhook was switched on are not in the licence list,
  so a licence event does not reach them. Installs that have gone (reinstalls, moves) stay in the list
  until it holds 50. If the `LICENCE_RECONCILE` binding is missing, installs past the first 3 are
  cut and a warning (`installs_truncated`) is logged. Sites past the newest 50 installs of one
  licence are only re-checked by their own daily link check. An unparseable site record is
  skipped and logged, not retried, so one bad record cannot make Freemius back off.

**Licence queue.** A Workers Free invocation may make 50 subrequests (KV calls count) and one
install can cost 12, so a licence of 20 sites cannot be re-checked in one event. The event checks
the first 3 installs and hands the rest to `LicenceReconcileQueue`, one Durable Object per licence
id, before it starts. An alarm then re-checks `ALARM_BATCH` rows at a time, about two seconds apart. Each row is read from Freemius fresh, so repeats and overlap are safe.
A failing row backs off on its own (1, 2, 4, 8 minutes, then every 6 hours) and is never dropped
because a check failed; only after 7 days is it removed, with a `gave_up` error log. Install ids and
counts are all it stores or logs. The binding and the `v3` migration are in `wrangler.toml`
(top level and `[env.dev]`) and apply with the normal deploy. To roll back, stop `reconcileEvent`
calling the queue and restore `MAX_INSTALLS_PER_EVENT` to its previous value; keep the class export and never edit
an applied migration tag (removing the class needs a new migration with `deleted_classes`). A new
event for a licence makes its parked rows due at once. A tier push that fails all its attempts is
not retried, as on the inline path; the site's own daily link check picks the change up.
- Install 404 and address changes lower a site here, where the route only refuses (403). The dev
  Worker run must confirm that a deleted install answers 404 and a healthy one never does.

**Before switching on in production:** `FREEMIUS_SECRET_KEY` and `FREEMIUS_API_TOKEN` set with
`wrangler secret put`, the webhook URL registered in Freemius, and a sandbox run on the dev Worker
(purchase, link, cancel, refund and reactivation, see the site fall back to free and come back). This
is a hard precondition: until a sandbox refund has been seen to lower a site, the switch is safe for
expiry and cancellation but not proven for refunds.

## `POST /v1/events`

Opt-in product usage events from the plugin. A site only sends them after its owner
chooses "Share usage statistics" during setup or turns on "Share usage statistics with
Plume" in Settings > Features. The plugin queues events and sends them from an hourly WP-Cron job, in
batches of at most 25 events; web requests never call this endpoint.

- **No auth, no CORS.** The body must be `Content-Type: application/json` (anything
  else gets `415`), which also stops web pages from posting events through visitors'
  browsers.
- **Envelope:** `{ "schema": 2, "install_id": "<v4 UUID>", "plugin_version": "x.y.z", "events": [ ... ] }`,
  1 to 50 events, at most 16 384 bytes (`413` above that, checked on the header and on
  the streamed body). Each event is `{ "name": "...", "ts": <unix seconds>, ...fields }`.
  Only schema 2 is accepted (`400` otherwise): `ts` is the exact event time. Events
  carry a random install ID and no site address: blob19 (the former heartbeat
  `site_key`) is retired and always `''`, and a `site_key` sent by older plugins is
  dropped like any unknown key. Deploy this Worker before or together with a plugin release that sends
  schema 2, otherwise that release's events are rejected until the Worker catches up.
- **Allowlist:** `src/event-schema.json`, shared with the plugin's `EventSchema::SPEC`
  (a PHPUnit contract test keeps them identical). Unknown events and events with a `ts`
  outside the last 30 days or more than 1 hour ahead are dropped and counted; unknown
  keys are dropped; invalid values become `''` or the field default. A batch with no
  valid events is `400 invalid_batch`.
- **Rate limits:** Workers Rate Limiting bindings, 120 requests per minute per IP
  (`EVENTS_IP_LIMITER`) and 30 per minute per install ID (`EVENTS_INSTALL_LIMITER`),
  `429` above that. A missing or failing limiter lets the request through.
- **Response:** `202 { "accepted": n, "dropped": n }`. The input is never echoed, and
  neither the body nor the IP is logged.
- **Storage:** Analytics Engine dataset `plume_events` (`plume_events_dev` on the dev
  Worker), binding `PLUME_EVENTS`, one datapoint per event, indexed by install ID. The
  slot layout is documented in `src/events.ts` and locked by `test/events.test.ts`.
  Without the binding the endpoint still answers `202` and writes nothing.

Plugin events carry no site address and are not linked to `plume_metrics` per site.
Analytics Engine stamps each datapoint with the
send time (the cron run), so use `double1` (`client_ts`, the exact event time since
schema 2) for the time of the event:

```sql
SELECT
  blob4 AS provider,
  blob8 AS error_code,
  SUM(_sample_interval) AS requests
FROM plume_events
WHERE blob1 = 'ai_request'
  AND blob7 = 'error'
  AND double1 >= toUnixTimestamp(NOW() - INTERVAL '7' DAY)
GROUP BY provider, error_code
ORDER BY requests DESC
```

`ai_request` also records the plugin screen the request came from (`surface`:
`admin_chat`, `editor_block`, ..., `''` for older plugins). It is stored in blob11,
which other events use for `origin` (`consent_given.source`, `onboarding_step.step`,
`upgrade_click.placement`, `next_step_click.surface`), so a blob11 read must always filter
on `blob1`. The same holds for blob6 (`route`: `ai_request.route`, `onboarding_done.route`,
`next_step_click.trigger`) and blob12 (`detail`: `onboarding_step.action`,
`upgrade_click.screen`, `next_step_click.step`). The managed
service records the same value in `plume_metrics` blob10. Editor use per screen and
feature over the last 28 days:

```sql
SELECT
  blob11 AS surface,
  blob3 AS feature,
  SUM(_sample_interval) AS requests
FROM plume_events
WHERE blob1 = 'ai_request'
  AND startsWith(blob11, 'editor_')
  AND double1 >= toUnixTimestamp(NOW() - INTERVAL '28' DAY)
GROUP BY surface, feature
ORDER BY requests DESC
```

`next_step_click` records a click on a suggested next step (Chat, the Generator success
screen, the dashboard content summary, the onboarding first result, or a Plume command in
the command palette). Clicks per screen, step and trigger over the last 28 days:

```sql
SELECT
  blob11 AS surface,
  blob12 AS step,
  blob6 AS trigger,
  SUM(_sample_interval) AS clicks
FROM plume_events
WHERE blob1 = 'next_step_click'
  AND double1 >= toUnixTimestamp(NOW() - INTERVAL '28' DAY)
GROUP BY surface, step, trigger
ORDER BY clicks DESC
```

The rate-limit `namespace_id`s in `wrangler.toml` (1101, 1102, 1201, 1202) must be
unused elsewhere in the Cloudflare account.

## Analytics export

A scheduled GitHub Actions workflow (`.github/workflows/analytics-export.yml`) copies the
production datasets `plume_metrics` and `plume_events` once a day into BigQuery
(`plume_product`, EU), where partitions are kept for 730 days, and maintains the reporting
views. The dev datasets (`plume_metrics_dev`, `plume_events_dev`) are never copied. The
tooling lives in [`analytics/`](analytics/README.md) and is not part of the Worker bundle;
changing it does not trigger a Worker deploy.

When you add a slot to `src/metrics.ts` or `src/events.ts`, add the matching column at the
end of its table in `analytics/columns.mjs` (the contract test fails otherwise); the next
run adds the column in BigQuery. Owner setup and runbook:
[`docs/analytics-setup.md`](../docs/analytics-setup.md).

## Reverting Claude-only

The Claude-only behaviour from #1020 is temporary. It can be undone in two levels.

### Level 1: switch it off (KV only, no deploy)

```bash
# On production add --preview false (see "Blocking a site"); use --env dev without it for the dev Worker. Merge any existing overrides into the same value.
npx wrangler kv key put "config:models" '{"enabled_providers":["claude","openai","gemini"]}' --binding USAGE_KV --preview false --remote
```

Native routing resumes within about 60 s; the substitution code stays in place
but dormant. Remember that a `put` replaces the whole `config:models` value. For
OpenAI, deploy the #1006 model changes first. To make the switch permanent, set
`DEFAULT_ENABLED_PROVIDERS` in `src/index.ts` to all providers (and its PHP
mirror `ManagedCatalogue::FALLBACK_ENABLED`, with both parity tests).

To undo Level 1 and return to Claude-only, delete the key (or put the previous
value back if it held other overrides):

```bash
npx wrangler kv key delete "config:models" --binding USAGE_KV --preview false --remote
npx wrangler kv key delete "config:models" --binding USAGE_KV --env dev --remote  # dev Worker
```

### Level 2: delete the temporary code

1. Delete `src/substitution.ts` and `test/substitution.test.ts`.
2. Run `grep -rn "TEMPORARY(#1020)" plume-proxy` and follow the
   "On removal:" note at each hit:
   - `resolveChatRoute`: throw a tagged 400 `provider_unavailable` for a
     provider that is not served, instead of calling `substituteRoute()`.
   - `handleChatProxy`: remove the translation branch and the
     `provider_substituted` log line.
   - `getDefaultModels`: no edit; a disabled provider is then omitted.
   - `DEFAULT_ENABLED_PROVIDERS`: back to all providers.
   - `ChatRoute.substituted` in `src/types.ts`: delete the field, and the
     `substituted: false` line in `resolveChatRoute`.
   - Tests: delete every `describe( 'TEMPORARY(#1020) substitution' )` block;
     re-pin the `DEFAULT_ENABLED_PROVIDERS` parity test to the new default;
     drop the `enableAllProviders()` calls if the default is all providers again.
     Untagged tests do not depend on substitution or on the Claude-only default.
3. `npm test && npm run typecheck`.

**Permanent (keep):** `enabled_providers` in `config:models` and
`sanitiseEnabledProviders()`, `isProviderServed()`, `resolveChatRoute()` (without
the substitution branch), the `/v1/config` `enabled_providers` and `models`
fields, and `ChatRoute` without `substituted`. The plugin relies on these to
build its provider and model lists from the Worker (#1006).
