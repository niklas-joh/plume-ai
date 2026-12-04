# plume-proxy

Minimal Cloudflare Worker that protects the Anthropic API key for Free/Trial/Pro Managed users.
WordPress signs requests with HMAC-SHA256; the Worker validates the signature, enforces per-tier
token limits via KV, and forwards to Anthropic.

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
# Note: no PLUME_PROXY_SECRET wrangler secret is needed — HMAC signing uses a
# per-site rotating secret that is generated on first registration and stored in KV.

# 5. Type-check
npm run typecheck

# 6. Local development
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
| free | 100 | Claude Sonnet 4.6, GPT-6 Luna, Gemini 3.1 Flash-Lite |
| pro_managed | 500 | Claude Haiku 4.5 / Sonnet 4.6 / Opus 4.6, GPT-6 Sol, Gemini 3.6 Flash |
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
default model. Today it holds one entry: SEO uses Claude Haiku 4.5 on both
managed plans, so free chat can be Sonnet only while SEO stays on the cheaper
model. SEO is billed a flat credit whatever model answers, so no credit amount
changes.

A request picks its model in this order: a requested model that is on the
tier allow-list, then the feature default for the provider that serves the
request, then the tier default. The feature default bypasses the chat
allow-list on purpose, and `GET /v1/config` is resolved without a feature, so
`default_models` and `models` keep describing chat. The table is compiled and
not overridable through the `config:models` KV key, so changing it needs a
deploy.

## KV hotfix procedure (model weights)

Model token weights can be overridden via KV without a code deployment.
This allows emergency pricing corrections without a wrangler deploy cycle.

```bash
# Override a single model's weight (binding is USAGE_KV; shape: model_token_weight key)
# --remote targets the deployed Worker's KV; Wrangler 4 defaults to local storage.
npx wrangler kv key put --binding=USAGE_KV "config:models" '{"model_token_weight":{"claude-opus-4-6":5}}' --remote
```

`getModelConfig()` in `index.ts` reads `config:models` from `USAGE_KV` and deep-merges
`parsed.model_token_weight` into `DEFAULT_MODEL_TOKEN_WEIGHT`, so a partial override
(only the Opus entry) does not discard other model weights.

Remove the key to revert to the code default:

```bash
npx wrangler kv key delete --binding=USAGE_KV "config:models" --remote
```

> **`put` replaces the whole JSON value.** `config:models` is a single JSON
> document holding `tier_models`, `model_token_weight` and `enabled_providers`.
> Read the current value first (`npx wrangler kv key get --binding=USAGE_KV
> "config:models" --remote`) and repeat every field you want to keep in the new
> value, otherwise the put silently drops them.

## Blocking a site (`config:blocklist`)

The owner can refuse a site without a deploy. The list is one KV key, `config:blocklist`, in
the same `USAGE_KV` namespace as `config:models`:

```json
{ "domains": [ "secret-archive.ru", "another-bad.example" ] }
```

How it works:

- **At registration** (`POST /register`) a listed site is refused with HTTP **403**
  `{ "error": "Registration refused", "reason": "site_blocked" }`. The check runs before the
  challenge lookup, before the Worker fetches the site, before the "already registered" shortcut
  and before any KV write. The plugin relies on the 403 status and the `site_blocked` reason.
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
storage. The dev Worker has its own KV namespace, so repeat each command with `--env dev`.

```bash
# 1. Read the current list (empty on first use).
npx wrangler kv key get "config:blocklist" --binding USAGE_KV --remote > /tmp/blocklist.json

# 2a. Start a list.
npx wrangler kv key put "config:blocklist" '{"domains":["secret-archive.ru"]}' --binding USAGE_KV --remote

# 2b. Edit an existing list: change /tmp/blocklist.json, validate it, then put the whole file.
jq -e '.domains | type == "array" and all(type == "string")' /tmp/blocklist.json   # must print true
npx wrangler kv key put "config:blocklist" --path /tmp/blocklist.json --binding USAGE_KV --remote

# 3. Unblock everything (to unblock one domain, put the list without it).
npx wrangler kv key delete "config:blocklist" --binding USAGE_KV --remote
```

> **`put` replaces the whole value.** Read the current list first and repeat every entry you want
> to keep. Never paste a site record or a site token into the list. Keep the list short: it is parsed on every authenticated request.

**Smoke test after every edit**, in each environment you changed. It needs no real challenge,
because the blocklist check comes first:

```bash
curl -s -i -X POST https://plume-proxy-dev.plumewp.workers.dev/register \
  -H 'Content-Type: application/json' \
  -d '{"site_url":"https://secret-archive.ru","challenge_token":"x"}'
# expect HTTP 403 {"error":"Registration refused","reason":"site_blocked"}
```

Takes effect in about 60 seconds (the KV edge cache), and the key is harmless until a Worker with
this code is deployed. Watch for `site_blocked` and `blocklist:` lines with
`npx wrangler tail --env dev`.

**Block, do not delete.** Deleting a site record frees the host to register again with a fresh
free allowance. Add it to the list instead.

**Cost of a blocked site on an older plugin.** An older plugin does not know `site_blocked`, so
it treats the refusal as a failed registration and retries about every 5 minutes while someone
keeps using an AI feature, up to roughly 288 attempts a day. With `REGISTRATION_CHALLENGE_SECRET` set
(see "Registration limits") an attempt costs **no KV writes**, because the challenge is signed
rather than stored and the blocklist answers before any write. Without the secret each attempt
costs 2 KV writes (the challenge counter and the challenge itself), about 576 writes a day
against the account's 1,000, so set the secret before adding the first entries.

## Registration limits

Site registration has three layers of limits:

- **Burst limits** (Cloudflare rate limiting bindings, in memory at the edge, no KV writes) on
  `GET /activation-challenge` and `POST /register`, checked before anything is read or fetched.
  `REGISTRATION_IP_LIMITER` allows 10 requests per client IP and `REGISTRATION_ASN_LIMITER` allows
  150 per network (ASN), each per 60 seconds and counted separately for the two endpoints. Over
  the limit the Worker answers **429** and the plugin tries again after its normal 5 minute
  backoff. A missing or failing binding, or a request with no network data (local runs),
  lets the request through. The network limit is higher than the IP limit because one web host
  can legitimately send many sites' first registrations together.
- **Signed challenges, no KV.** `GET /activation-challenge` returns 64 hex characters: an expiry
  (5 minutes), a random nonce and a truncated HMAC-SHA256 of both, keyed with the Worker secret
  `REGISTRATION_CHALLENGE_SECRET`. `POST /register` checks the signature and expiry without reading
  or writing KV. Nothing is stored, so there is no hourly challenge counter and no delete
  after a successful registration. A token is not single-use: for 5 minutes it can be sent
  with several site addresses, but each one still has to answer the verification callback and
  count against the 5 new registrations per IP an hour below.
- **Hourly cap in KV**, unchanged: 5 new registrations per IP an hour.

Set the secret on each Worker (a different random value for each, at least 32 characters):

```bash
openssl rand -hex 32   # copy the output
npx wrangler secret put REGISTRATION_CHALLENGE_SECRET --env dev
npx wrangler secret put REGISTRATION_CHALLENGE_SECRET          # production
```

Without a secret (or one shorter than 32 characters) the Worker falls back to the old behaviour:
single-use challenges stored in KV, 2 KV writes per challenge request and a hard cap of 20
challenge requests per IP an hour. It logs `challenge_signing_secret_missing` once per Worker
instance. Changing the secret makes challenges issued in the last 5 minutes fail once with
"Invalid or expired challenge"; the plugin asks for a new one on its next attempt. Once both
Workers have the secret, the KV branch can be removed.

The burst limits are brakes, not quotas. Cloudflare only offers 10 or 60 second periods, counts
are kept per location and are eventually consistent, so they do not stop a slow, spread-out
caller. The starting values are an assumption: change `limit` in `wrangler.toml` (production and
`[[env.dev.ratelimits]]`) and deploy. Namespace IDs (1103, 1104 for production, 1203, 1204 for
dev) must be unique across the Cloudflare account.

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
# Gemini (after its API credit is topped up). Add --env dev for the dev Worker.
npx wrangler kv key put "config:models" '{"enabled_providers":["claude","gemini"]}' --binding USAGE_KV --remote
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
  npx wrangler kv key delete "config:models" --binding USAGE_KV --remote
  npx wrangler kv key delete "config:models" --binding USAGE_KV --env dev --remote  # dev Worker
  ```

## `GET /v1/config`

Bearer-authenticated and read-only. Response for the metered tiers:

```json
{
  "credit_limit": 100,
  "tier": "free",
  "default_models": {
    "claude": "claude-sonnet-4-6",
    "openai": "claude-sonnet-4-6",
    "gemini": "claude-sonnet-4-6"
  },
  "enabled_providers": [ "claude" ],
  "models": { "claude": [ "claude-sonnet-4-6" ] },
  "streaming": true
}
```

| Field | Meaning |
|---|---|
| `credit_limit` | Monthly credits for the tier. |
| `tier` | The site's tier. |
| `default_models` | Model a chat for each provider uses when it names none. For a provider that is not served this is the Claude model that answers it. A provider is omitted only if no route can be resolved (Claude's own allow-list empty). |
| `enabled_providers` | Providers served natively for this tier, in canonical order. |
| `models` | Allow-list per served provider for this tier. |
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
- The rate-limit read happens before the stream and the usage write after it. On the
  KV backend a long stream widens the read-modify-write race (#665); on the Durable
  Object backend the write is atomic (see "Usage counter backend").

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
| `month` | `YYYY-MM` (UTC), the same month as the `usage:` key. |
| `recorded` | `false` when the month has no stored breakdown: no billed calls since this was deployed, a value last written by an older Worker version, or expired or malformed metadata. |
| `features` | Always all four features, zero-filled. |
| `credits` | Sum of each call's whole `credits_charged`. Across features this equals the rounded-up primary total, apart from lost concurrent increments (see below). |
| `actions` | User-visible actions. Every billed generator, SEO or image call is one; a chat call counts only when it is a fresh user turn, not a tool-result continuation of the agentic loop. |

There is no `total`: the plugin computes it from the features. Every key is built only
from the authenticated token; the query string and body are ignored. Any tier may call
it (a `pro_byok` site simply has no data). `405` for anything but `GET`, `401` for a
missing or unknown token. A failed KV read for one month reports that month as
`recorded: false` instead of failing the request.

### Storage: metadata on the `usage:` key

| | |
|---|---|
| Key | `usage:{siteToken}:{YYYY-MM}`, the existing monthly usage key. There is no separate breakdown key. |
| Value | Unchanged: the bare float running total (for example `"42.5"`). `checkRateLimit()` reads it with a plain `get()`, which never returns metadata, so rate limiting is identical by construction, and older Worker versions (during a deploy, or after a rollback) read it as before. |
| Metadata | `{ "v": 1, "features": { "chat": { "credits": n, "actions": n }, … } }`, only the features used. At most about 280 bytes as JSON (all eight counts at `Number.MAX_SAFE_INTEGER`), under KV's 1,024-byte metadata limit; a test pins this. |
| Expiry | Absolute: 00:00 UTC on the 1st of the month three months later (`2026-11` expires on `2027-02-01`), so the two previous months stay readable. Before this change the key expired at the end of its month. The rate check only reads the current month's key, so enforcement is unaffected. |
| Written by | `updateUsage()`, in the same single `put` that already stores the total after each billed `/v1/chat` call. No write on any rejected or failed call. Any new path that charges credits must go through `updateUsage()` with a `charge`. |

The breakdown is **display-only**. It shares the total's existing non-atomic read-modify-write
(#665, #1121), so concurrent calls for one site can lose an increment of both, and the breakdown
can only under-count. A write by an older Worker version keeps the total and drops the
metadata, so that month then reads `recorded: false`. Keys written before the deploy keep no
breakdown, so the deploy month is partial: its breakdown covers only calls made after it.

#### Usage counter backend

Monthly credit totals live in one of two places, chosen by the `USAGE_BACKEND` var in
`wrangler.toml` (#665, #1121):

| `USAGE_BACKEND` | Where totals live | Notes |
|---|---|---|
| `kv` (production today) | The `usage:{siteToken}:{YYYY-MM}` KV key, as described below. | KV has no atomic increment, so calls that finish together can lose increments. |
| `durable_object` (dev Worker) | `UsageCounter`, a SQLite-backed Durable Object, one per site, one row per month. | Each charge is one atomic step that also works out the whole credits charged, so concurrent calls never lose an increment or share a stale starting total. No usage writes to KV. |

How the Durable Object backend behaves:

- **Switching on resets nobody.** The first time a site's month is touched, the object copies
  that month's KV total and breakdown in. KV is read for this once per site and month and is
  never written by the counter. If that KV read fails, the call fails rather than counting
  from zero.
- **Switching is one-way in practice.** Usage counted in the object is not written back to KV,
  so going back to `kv` returns each site to its old, lower KV total and hands back credits
  for that month. Switching forward a second time also ignores usage counted in KV in the
  meantime, because the object's row already exists.
- **Runbook for the production switch.** Flip it once, preferably in the first days of a month
  so little usage is at stake, and only when no older Worker version is still serving, so
  usage is not split across the two stores. Do not flip it in a Friday release week. Let the
  dev Worker run for a few days first with no rise in `usage_write_failed`; it is shared with
  staging.
- **In-flight calls are still charged.** The limit is checked before the provider call and
  charged after it, so calls already running when a site reaches its limit finish and are
  charged. The total stays exact; a burst can overshoot the limit by what was already in
  flight. Holding credits back before the call is a possible follow-up.
- **Free plan limits.** Each billed chat call makes two Durable Object requests (the
  pre-call read and the charge), so the Workers Free daily Durable Object request limit
  allows roughly half that many chat calls a day. Check Cloudflare's current limits and
  pricing before switching production.
- **Rows expire on write.** Months older than the breakdown window are deleted when the site
  is next charged, so each object holds a few rows.
- `/v1/usage-breakdown`, `/dev/set-usage` and `/dev/reset-usage` use the same backend.
- A new migration tag is needed to change the class later; `v1` creates `UsageCounter`.

#### KV operations (Workers Free plan)

Both Workers run on Workers Free: 100,000 KV reads a day, and 1,000 writes a day for the
whole account (deletes and lists have their own separate limits of 1,000 a day each). The
breakdown adds **no** KV writes and **no** reads to the request path. Every authenticated
request also reads `config:blocklist` once (see "Blocking a site"), which is one extra read,
edge-cached for about 60 seconds, and never a write. Unknown tokens never reach that read:

| Path | KV operations |
|---|---|
| Billed `/v1/chat` call (including a zero-credit tool continuation) | 5 reads, 1 write: `site:`, `config:blocklist`, `usage:` (rate check), `config:models`, then `updateUsage()`'s re-read (now `getWithMetadata()`, still one read) and its one `put`. |
| Rejected `/v1/chat` (429) | 3 reads, 0 writes |
| 401 for an unknown token | 1 read, 0 writes |
| 400 / 403 / 413 after authentication | 2 reads, 0 writes |
| `GET /v1/usage-breakdown` | 5 reads (`site:`, `config:blocklist` plus one `getWithMetadata()` per month), 0 writes |
| Usage-screen load in the plugin | 0 while its transients are warm. On a 5-minute breakdown transient miss, 5 reads; when the daily `/v1/config` credit-limit transient also misses, up to **8 reads** (3 + 5). Never a write. |
| `/dev/reset-usage`, `/dev/set-usage` (dev only) | 2 reads, 1 write each. No delete and no `list()`. |

`/dev/reset-usage` and `/dev/set-usage` both clear the current month's breakdown in their
single write (the `put` carries no metadata), because a breakdown cannot match an arbitrary
total.

## Freemius webhooks (shadow mode)

`POST /webhooks/freemius` receives Freemius events for the Plume Pro product. For now it
runs in **shadow mode** only: it proves that signatures, payloads and the Freemius API
work, and changes nothing. It writes nothing to KV, so no site tier changes.

What the route does, in order:

1. `405` unless `POST`.
2. `503` when `FREEMIUS_MODE` is set to anything but `shadow` (absent means `shadow`), or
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
# Add --env dev for the dev Worker. Merge any existing overrides into the same value.
npx wrangler kv key put "config:models" '{"enabled_providers":["claude","openai","gemini"]}' --binding USAGE_KV --remote
```

Native routing resumes within about 60 s; the substitution code stays in place
but dormant. Remember that a `put` replaces the whole `config:models` value. For
OpenAI, deploy the #1006 model changes first. To make the switch permanent, set
`DEFAULT_ENABLED_PROVIDERS` in `src/index.ts` to all providers (and its PHP
mirror `ManagedCatalogue::FALLBACK_ENABLED`, with both parity tests).

To undo Level 1 and return to Claude-only, delete the key (or put the previous
value back if it held other overrides):

```bash
npx wrangler kv key delete "config:models" --binding USAGE_KV --remote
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
