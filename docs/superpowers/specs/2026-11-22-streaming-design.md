# Spec: stream Chat replies and Generator drafts (#1044)

Status: approved by the owner on 2026-11-22 (decisions in section 11). Docs only. Written against `main` @ 549f38e.

## 0. Decisions at a glance

| # | Question | Recommendation |
|---|---|---|
| 1 | Transport | **SSE through WordPress** for every route (managed, own key, Ollama). Do not stream browser → Worker in this wave. Host buffering is handled by passive detection plus the existing JSON path (section 7). |
| 2 | Tool loop | The loop stays in PHP. Tool steps send `step.*` status events. Only user-visible reply text streams, taken from plain text **or** from the `message`/`analysis` argument of the display tools, as it is generated. |
| 3 | Provider layer | **Replace** the placeholder `stream()`: keep the method name, give it a typed event callback and an abort control, and delete the word-splitting `do_stream()` bodies. The streamer rebuilds the same raw body `complete()` would have parsed, so parsing stays shared. HTTP stays inside `wp_remote_post()` through core hooks, with no `curl_*` calls. |
| 4 | Billing | The Worker bills once, when the stream ends, using the same formula and the same usage numbers as the non-streaming path. **Stop** stores what was received and bills what was produced. A **dropped connection** carries on to completion, as today. |
| 5 | Fallback | Never time out and retry, because that duplicates cost and messages. A buffered SSE response still arrives whole, so it behaves like today. The client records the result and, after two buffered results in a row, the site goes back to the JSON path. It probes again after 7 days. |
| 6 | UX | Chat gets a Stop button and step labels in the existing polite status region. The streaming bubble itself is `aria-busy`, not a live region. The Generator shows a live Markdown preview, a throttled word count and Stop. |
| 7 | Phasing | 4 PRs: provider streaming (PHP) → Worker streaming → Chat → Generator. |

## 1. Current state (findings)

- `ProviderInterface::stream( CompletionRequest, callable $on_chunk )` is a placeholder. `AbstractProvider::stream()` (`includes/Providers/AbstractProvider.php`) wraps `do_stream()` in `with_retry()`. Every `do_stream()` (Claude L216, OpenAI L235, Gemini L223, Ollama L141) calls `do_complete()` and then `explode( ' ' )`. The only caller is `tests/Unit/Providers/AbstractProviderTest.php:240`. `ProviderFactory` has no filter for third-party providers, so changing the signature is safe.
- `ChatRestController::send_message()` (L362–705) runs up to `MAX_TOOL_ITERATIONS = 5` calls to `complete()`. On each call it sets `force_tool_use: true` and `max_tokens: 8192`. The user-visible reply is usually **an argument of a tool call**, not text: `chat_response.message`, or `plan_post.analysis` / `plan_update.analysis` (stored in `$pending_plan_message`). It is only plain text when tools are unsupported (Ollama). This shapes the whole design.
- The managed path does not forward `tool_choice`. `callClaude()` in `plume-proxy/src/index.ts` never sets it, so on the managed route Claude may answer in plain text. The stream handler must accept both shapes.
- Worker auth (`plume-proxy/src/auth.ts`) checks a long-lived Bearer `site_token` against KV `site:{token}`. Sites on `pro_byok` get a 403 from `/v1/chat`. Own-key sites call providers directly from PHP (`ClaudeProvider::post()` etc.), and Ollama is often only reachable from the WP host.
- Billing is in `handleChatProxyInner()`. Per call, it takes `rawChatCreditUnits()` (`credits.ts`) on the provider's usage, or the flat `FLAT_FEATURE_CREDITS[feature]` (generator = 10). It then bills `ceil(prev + raw) − ceil(prev)` and writes back with `updateUsage()`, a non-atomic read-modify-write (#312). PHP adds up `credits_charged` across iterations and logs the total once to `UsageTracker` (a cosmetic mirror).
- Generator: `GeneratorModule::handle_generate()` makes one `complete()` call (`MAX_OUTPUT_TOKENS` 4096, `REQUEST_TIMEOUT` 120 s), then `ContentNormaliser::normalise()` and `wp_insert_post()` as a draft. `GeneratorWizard.jsx` step 2 is a spinner.
- Front end: `ChatApp.jsx::sendChatMessage()` uses `apiFetch`. `MessageList.jsx` already has an always-mounted `role="status" aria-live="polite"` region driven by timed `WAITING_STAGES`. `marked` and `dompurify` are already dependencies.

## 2. Transport

**Option A, SSE through WordPress** (browser → WP REST → Worker/provider):
- Covers all three routes with one code path.
- Keeps the tool loop, tool permissions, persistence and keys where they are.
- Once bytes flow, it also stops the 60–100 s cuts on non-buffering hosts: nginx `fastcgi_read_timeout` and Cloudflare's 100 s origin timeout are idle or first-byte timers, and heartbeats reset them.
- Cost: on hosts that buffer, the stream gives no progress (section 7).

**Option B, browser → Worker with a short-lived signed token.** WP would sign `{site, user_id, feature, exp ≤ 60 s, jti}` with the per-site `tier_sync_secret`, and the Worker would check it with `verifyHmac()` plus CORS for `record.site_url`. Rejected for this wave, for these reasons:
- (a) Chat tools run in PHP, so either the browser runs the loop or only some calls go direct. Either way, persistence would depend on content the client reports.
- (b) It does nothing for own-key or Ollama sites. Keys must not leave WP, and the Worker refuses `pro_byok`.
- (c) It is a new spend-capable credential in the browser, and KV-based single-use `jti` checks are only eventually consistent.

**Hybrid kept for later:** Option B for the **Generator only, managed only, on buffered sites**. The Generator has no tools, and it is the feature that buffered hosts still cut at 60–100 s. This is open question Q3, and it depends on how many sites turn out to be buffered (section 7 telemetry).

## 3. Server design (WordPress)

### 3.1 Endpoints and negotiation
- The same routes are used: `POST /plume/v1/conversations/{id}/messages` and `POST /plume/v1/generate`. Streaming is chosen with `Accept: text/event-stream`. Without that header the routes behave exactly as today.
- **Every check before work starts keeps today's JSON error and status code.** That covers 403 ownership, 422 `provider_key_missing`, 422 `site_unreachable` and 503 `not_registered`, so `REGISTRATION_RETRY_CODES` in `ChatApp.jsx` works unchanged. The response switches to SSE only after the user message is stored.
- New: `POST /plume/v1/runs/{run_id}/stop` (owner-only) and `POST /plume/v1/streaming-capability` (`edit_posts`, body `{verdict: 'streaming'|'buffered'}`).

### 3.2 `Plume\Rest\SseEmitter` (new)
`begin()` does the following, in order:
- calls `ignore_user_abort( true )`, and `set_time_limit( 0 )` when that is allowed;
- sets `ini_set( 'zlib.output_compression', '0' )`, and `apache_setenv( 'no-gzip', '1' )` if it exists;
- discards existing output buffers (`ob_end_clean` loop);
- sends the headers `Content-Type: text/event-stream; charset=utf-8`, `Cache-Control: no-cache, no-transform`, `X-Accel-Buffering: no` and `X-Content-Type-Options: nosniff`;
- writes a 2 KB `:` padding comment, then `run.open`, then `flush()`.

Other methods:
- `event( type, payload )` writes `id/event/data` frames and flushes.
- `ping()` writes `: ping`. It runs at most every 10 s, from the HTTP progress tick (3.4) and between tool steps.
- `end()` calls `exit`, so shutdown hooks still run. `rest_post_dispatch` does not run for streamed responses, and that is accepted and documented.

### 3.3 Turn refactor (`ChatRestController`)
`send_message()` is split into three parts:
- `prepare_turn()`: today's L362–~470, covering checks, storing the user message, history and the system prompt.
- `run_turn( TurnContext, TurnObserver )`: the loop at L494–640, unchanged in logic.
- `finish_turn()`: L642–668, which persists, logs usage, stores the pending-plan pointer and builds the response array.

`TurnObserver` is a new interface with `on_step_start/end`, `on_text_delta`, `on_text_reset` and `should_stop()`:
- The JSON path uses `NullTurnObserver` and `complete()`. This is what guarantees identical behaviour on the fallback path.
- The SSE path uses `SseTurnObserver`, and calls `stream()` when `supports_streaming()` is true, otherwise `complete()` with status events only.
- `finish_turn()`'s array becomes the `done` payload, so the client renders a finished turn from the same shape in both modes.

`Plume\Modules\Chat\ToolArgumentTextExtractor` (new):
- An incremental extractor for one top-level JSON string field. It handles `\"`, `\\`, `\n` and `\uXXXX`, including surrogate pairs and escapes split across chunks.
- Map: `chat_response → message`, `plan_post → analysis`, `plan_update → analysis`.
- The tool name arrives before its arguments (Claude `content_block_start`, OpenAI's first `tool_calls` delta), so the field is selected before the first fragment.
- If a display tool's text turns out not to be final, for example when `plan_update` returns an error and the loop continues, the observer sends `text.reset`.

Step labels are translatable, in a PHP map keyed by tool name:
- `get_post_content` → "Reading your post…"
- `get_recent_posts` → "Looking through your posts…"
- `search_posts` → "Searching your posts…"
- `get_pages` → "Looking through your pages…"
- `get_site_info` → "Checking your site settings…"
- `plan_post` → "Drafting a new post…"
- `plan_update` → "Planning the changes…"
- `submit_post_content` → "Writing the revised post…" (with `step.progress` word counts)
- `generate_seo_meta` → "Writing SEO details…"
- Unknown tools → "Working…"

**Generator:** `handle_generate()` is split into `build_request()` and `finalise( $markdown, $title, $wanted, $credits, $partial )`, which does the normalise and `wp_insert_post()` and builds the response body. The SSE variant streams `text.delta`, then calls `finalise()`. The Generator's `done` payload is today's JSON body plus `run_status` (`complete` or `stopped`), because the body's own `status` already holds the post status (`draft` or `future`). A stopped run is always saved as a draft, never scheduled, and a stop before any text makes no post (`post_id` is null).

### 3.4 HTTP streaming inside the WP HTTP API (`Plume\Providers\Streaming\StreamingHttp`, new)
- **Chunks:** a `requests-request.progress` action. `WP_HTTP_Requests_Hooks` re-fires every Requests hook as `requests-{hook}`, and the cURL transport fires `request.progress` from its write callback with each body chunk. The listener is added just before the call and removed in `finally`.
- **Abort and idle control:** the `http_api_curl` action sets `CURLOPT_NOPROGRESS = false` and a `CURLOPT_XFERINFOFUNCTION`, which libcurl calls about once a second even when the link is idle. Returning non-zero aborts the transfer (Stop, or idle time over `PLUME_HTTP_TIMEOUT`). The same tick sends heartbeats and polls for Stop.
- `timeout` becomes a hard ceiling of 300 s per call, and the idle timeout replaces today's total timeout.
- **Requires the cURL transport.** `supports_streaming()` returns false when `curl_init` is missing. The fsockopen transport delivers chunked or gzip framing raw, and is not worth supporting.
- **Spike in PR1:** confirm on WP 6.x that chunks arrive incrementally and that the abort maps to a clean `WP_Error`. This approach avoids raw `curl_*`, which WP.org review rejects.

Parsers (new):
- `SseParser`: incremental; handles CRLF and multi-line `data`; ignores lines that do not match.
- `NdjsonParser`: for Ollama.

## 4. Event protocol (WP → browser)

Each frame is `id: <seq>` (monotonic from 1 per run), `event: <type>`, `data: <JSON>`. Every payload carries `run_id` (`wp_generate_uuid4()`). Comments (`: ping`, padding) are ignored.

| Event | Payload | When |
|---|---|---|
| `run.open` | `run_id, feature ('chat'\|'generator'), conversation_id?, user_message_id?, heartbeat_s` | First frame, sent before any provider work. |
| `step.start` | `step` (iteration), `tool`, `call`, `label` | A tool call starts (its name is known). `call` counts calls of that tool within the iteration, from 1, so two calls of one tool are two steps; `label` is the general wording, as the arguments may still be arriving. |
| `step.progress` | `step, tool, words` | Long tool arguments (`submit_post_content`), at most every 2 s. |
| `step.end` | `step, tool, call, ok, label` | The tool has run in PHP (or was refused, `ok: false`). `label` names what the call was about, for example "Reading “Spring sale”" (ChatSteps::label()). |
| `text.delta` | `delta, part ('reply'\|'draft')` | Reply text (Chat) or draft Markdown (Generator). |
| `text.reset` | `{}` | Discard the streamed reply text, because more steps follow. |
| `done` | `status ('complete'\|'stopped'\|'step_limit'\|'credit_limit'\|'interrupted')` plus **today's JSON body**: Chat `content, model, model_label, credits, prompt_tokens, completion_tokens, pending_plan, tools_called, message_id`; Generator `post_id, edit_url, content, credits_used` | Terminal. `content` is authoritative and replaces the streamed text. |
| `error` | `code, message, http_status` (the status the JSON path would have returned), `retry_after?` | Terminal. The client maps it exactly like a JSON error. |

Chat's `done` also carries `post_actions` (#1119): the posts the turn changed, in the shape `GET …/messages` returns for a reloaded reply, which rebuilds them from the stored `{action, post_id}`. The client builds the finished message with `toAssistantMessage( done )` (`src/admin/components/Chat/turnResult.js`), so next steps never render mid-stream.

The client treats a stream that ends without `done` or `error` as **connection lost** (section 6).

## 5. Provider streaming

### 5.1 Interface (replaces the placeholder)
```php
public function stream( CompletionRequest $request, callable $on_event, ?StreamControl $control = null ): CompletionResponse;
public function supports_streaming(): bool;
```
- `$on_event( StreamEvent $e )` has these kinds: `text_delta(text)`, `tool_start(index, id, name)`, `tool_args_delta(index, fragment)`, `usage(array)` and `credits(running)` (proxy only).
- `StreamControl::should_stop()` is polled from the progress tick.
- The return value is the **same `CompletionResponse` that `complete()` would return** for the same output, plus a new `partial: bool` (default false).
- **Parity by construction:** each streamer rebuilds the provider's native final body and passes it to the existing `parse_response()`. The proxy streamer rebuilds the Worker's normalised `{content, usage, model, tool_calls, credits_charged}` and passes it to `build_proxy_response()`. As a result, `extract_tool_calls()` and `append_tool_exchange()` do not change.
- `AbstractProvider::stream()` retries **only until the first event has been sent**. After that, a failure ends the stream. The `ai_request` telemetry event gains `streamed` and `partial` flags.

### 5.2 Per provider
| Provider | Request | Events used | Notes |
|---|---|---|---|
| Claude (own key) | `stream: true`; `eager_input_streaming: true` on `chat_response`, `plan_post`, `plan_update`, `submit_post_content` (streaming requests only) | `message_start.message.usage` (input and cache), `content_block_start` (text / tool_use id+name), `content_block_delta` (`text_delta`, `input_json_delta.partial_json`), `message_delta` (stop_reason, cumulative `output_tokens`), mid-stream `error` | Without `eager_input_streaming`, the API buffers each tool parameter, and `chat_response.message` arrives in one burst. With it, the API no longer validates the input, so the arguments are parsed strictly and invalid JSON is handled like a tool error. |
| OpenAI (own key) | `/chat/completions`, `stream: true`, `stream_options.include_usage: true` | `choices[0].delta.content`, `delta.tool_calls[{index,id,function.name,arguments}]`, final usage chunk | Rebuild `choices[0].message`. |
| Gemini (own key) | `:streamGenerateContent?alt=sse` | `candidates[0].content.parts` text; `functionCall` parts arrive whole; cumulative `usageMetadata` | Chat replies arrive in one burst after the status events. Generator text streams normally. |
| Ollama | `/api/chat`, `stream: true` (NDJSON) | `message.content`, final `done: true` with `prompt_eval_count`/`eval_count` | No tools, so plain text. No billing. |
| Managed (proxy) | `ProxyClient::chat_stream()` → `/v1/chat` with `stream: true` | Worker wire format (5.3) | Used only when `/v1/config` reports `streaming: true`, so an older Worker never gets the field. |

### 5.3 Worker (`plume-proxy/src`)
- `ProxyRequest.stream?: boolean`. All checks before the stream (401, 413, 400 feature/provider/model, 403 byok, 429 credits) stay JSON with today's codes.
- The Worker commits to `200 text/event-stream` only after the upstream provider returns 2xx headers. An upstream non-2xx at that point becomes today's 503 `provider_unavailable`, so the `ProxyClient` error mapping is reused.
- **Wire format** (provider-independent):
  - `start` `{model, usage?}`
  - `text` `{delta}`
  - `tool_start` `{index,id,name}`
  - `tool_delta` `{index, partial_json}`
  - `credits` `{so_far}`: a running estimate, at most once per second
  - `done`: exactly today's JSON body `{content, usage, credits_charged, model, tool_calls?}`
  - `error` `{code, error}`
- New `callClaudeStream()` / `callOpenAIStream()` / `callGeminiStream()` return `{ events: ReadableStream, final: Promise<NormalizedResponse & { partial }> }` and set the upstream flags from 5.2. `toClaudeRequest()` substitution (#1020) is unchanged.
- `handleChatProxy` gets `ctx`. Billing and `recordMetric()` move into the stream's flush and cancel handlers, under `ctx.waitUntil()`. `rawChatCreditUnits()` and delta-of-cumulative-ceiling are applied to **the same usage numbers the non-streaming path reads**, so credits for a completed request match exactly. A vitest contract test drives both paths from the same fixture.
- **Cancel** (WP aborted the call on Stop): abort the upstream fetch, then bill in `waitUntil`:
  - Claude: input and cache counts exactly from `message_start`. Output is `max( last cumulative output_tokens, ceil( streamed_chars / 4 ) )`, capped at `clampedMaxTokens`.
  - Gemini: the last cumulative `usageMetadata`.
  - OpenAI (off on managed by default): drain upstream in `waitUntil` for up to 30 s to read the usage chunk, otherwise estimate.
- The wider KV race window (rate-limit read at start, write at end) is a known #312 issue. It is not fixed here and is noted in the PR.

## 6. Billing and persistence

| Outcome | User message | Assistant message / draft | Charged (Worker ledger is authoritative) | `done.status` |
|---|---|---|---|---|
| Complete | kept | final text / draft saved | sum of iterations, identical to JSON path | `complete` |
| Step or credit limit | kept | today's limit message | as today | `step_limit` / `credit_limit` |
| **Stop** during reply text | kept | the text the browser was sent, unedited | finished iterations plus the partial bill for the aborted one | `stopped` |
| Stop during a tool step | kept | "Stopped before replying." (translatable) | as above | `stopped` |
| Stop during `plan_update`/`submit_post_content` | kept | analysis text, if any; **no** pending plan; staged draft transient deleted | as above | `stopped` |
| Generator Stop | — | partial Markdown saved as a draft; UI offers Open / Delete (core `DELETE /wp/v2/posts/{id}`) | **Q1** | `stopped` |
| **Dropped connection** (tab closed, network, proxy cut) | kept | the run **continues to completion** (`ignore_user_abort`) and is stored | full, the same as today's JSON path, where PHP always ran to the end | n/a |
| Provider/Worker error | deleted (as today) | none; the client removes the partial text and shows Retry | iterations already billed (as today) | `error` event |

- The `UsageTracker` mirror logs the finished iterations plus the last `credits.so_far` of an aborted call. The mirror may differ from the ledger by at most 1 credit on stopped turns, which is acceptable because the mirror is cosmetic.
- Own-key and Ollama runs have nothing to bill. Stop simply aborts the provider call.
- **Stop mechanics:**
  - The client calls `POST /runs/{run_id}/stop`, which sets the transient `plume_run_stop_{run_id}` (TTL 10 min). The owner is checked against `plume_run_{run_id}` = `{user_id, feature}`.
  - The server checks for Stop at most every 500 ms. It must read past the in-request options cache (`wp_cache_delete( '_transient_…', 'options' )` before `get_transient()`), otherwise the long request never sees the flag on sites without a persistent object cache.
  - The client keeps reading until `done` (at most 5 s), then aborts the fetch.
  - A client abort **without** the stop call counts as a dropped connection.
- No schema change: there is no `status` column on `plume_messages`, and the "Stopped" label is shown only live. A persisted marker is a possible follow-up.

## 7. Fallback and remembered capability

- **No timeout-and-retry.** With `ignore_user_abort` the first run keeps going, so a retry would double the cost and duplicate the message.
- **Passive detection.** A buffered SSE response still arrives as one complete, parseable body, so even an undetected buffering host behaves like today: spinner, then the full answer, stored and charged the same way. No host is worse off from the first request.
- **Verdict** (client side, per run):
  - `buffered` if `run.open` arrives more than 1.5 s after the request **and** `done` arrives within 250 ms of it **and** the run took more than 3 s;
  - `streaming` if `run.open` arrives within 1.5 s and later events are spread out;
  - otherwise inconclusive.
- **Remember:**
  - Results are posted to `/streaming-capability` and stored in the site option `plume_streaming_capability` `{mode: 'auto'|'buffered', streak, checked_at}`.
  - The mode becomes `buffered` after 2 buffered results in a row, and any `streaming` result resets it. While `buffered`, the client sends no `Accept: text/event-stream` (today's JSON path, exact status codes), and it sends one probe after 7 days.
  - The mode is exposed through `plumeData.streaming` in both the Chat and Generator localisations.
  - Override: the filter `plume_streaming_enabled` and the constant `PLUME_DISABLE_STREAMING`.
  - It is a per-site option because buffering is mostly a host matter. A corporate proxy on one user's network can flip it, and the 7-day re-probe limits the damage.
- **Non-SSE replies:** a response that is not `text/event-stream` (a JSON error, or a security plugin rewriting it) is handled as JSON, exactly as today.
- **Verify on:** staging4 (SiteGround nginx), a Cloudflare-proxied test site, and the companion Docker install with nginx `fastcgi_buffering` left on as a buffered control.

## 8. UX and accessibility

Shared client:
- `src/shared/stream/readEventStream.js` uses `apiFetch( { parse: false, signal } )` to keep the nonce and root middleware, then `response.body.getReader()`, `TextDecoder` and an SSE parser, and returns an async iterator.
- `useStreamingRun()` holds `run_id`, status text, text and stop.
- JSON fallback: when the server returns JSON, `readEventStream` turns it into the same terminal `done`/`error` event, so the components handle one event flow in both modes.

Chat:
- `Composer.jsx`: while a run is active, Send becomes **Stop**. It uses the lucide `Square` icon and is labelled "Stop generating", with a target of at least 44×44 px. It stays focusable, and focus returns to the textarea when the run ends.
- `MessageList.jsx`: the existing polite status region shows the `step.start` labels. The timed `WAITING_STAGES` stay for fallback mode.
- Steps (added later): `useStreamingRun` keeps every step of the run in `run.steps` (keyed `step:tool:call`), MessageList lists them live above the draft, and the `done` body (and the JSON body, and GET messages) carries `steps: [{tool, label, ok}]`, stored in the reply's meta under `steps`. The finished reply shows them folded as "Finished N steps".
- Streaming bubble: `aria-busy="true"` and **not** a live region, because reading out every token is noise. Markdown is rendered with `marked` + `DOMPurify`, throttled to `requestAnimationFrame` / 100 ms. When it finishes, the status region says "Reply ready" once, and the bubble content is replaced with `done.content`.
- Auto-scroll happens only if the user is already at the bottom. With `prefers-reduced-motion` there is no smooth scrolling and no caret blink.
- Stopped: a small "Stopped" note under the bubble.
- Connection lost: an inline notice ("Connection lost. The reply will appear here when it finishes."), then 3 polls of `GET …/messages` 5 s apart to show what was stored.

Generator:
- Step 2 becomes a live preview card: single column on mobile, `max-height` with internal scroll, buttons full-width below 600 px (`min-width` breakpoints).
- The status region shows "312 words so far", updated at most every 5 s, plus Stop.
- `done` leads to step 3 as today. `stopped` leads to step 3 with "Stopped: partial draft saved" and Open draft / Delete draft.

## 9. Phasing (each PR shippable on its own)

**PR1 `feat(providers): real streaming for provider calls`.** PHP only, no callers yet.
- Includes `StreamEvent`, `StreamControl`, `StreamingHttp`, `SseParser`, `NdjsonParser`, the four own-key `do_stream()` implementations, `supports_streaming()`, retry-before-first-event, removal of word splitting, and the spike from 3.4.
- AC: for recorded fixtures, `stream()` returns a `CompletionResponse` equal to `complete()`'s, with the same content, tool calls and token counts. `StreamControl` aborts within 1 s and the result is `partial: true`. phpcs and phpstan are clean.

**PR2 `feat(proxy): stream /v1/chat`.** Worker, plus `ProxyClient::chat_stream()` and the proxy `do_stream()` path.
- Deploy the dev Worker first (shared with staging4). `/v1/config` advertises `streaming: true`.
- AC: the non-streaming responses do not change. The vitest contract test gives `credits_charged` stream = non-stream for the same usage, on every provider and on cache-hit fixtures. Cancel bills the partial amount per 5.3. Metrics are recorded once per request.

**PR3 `feat(chat): stream replies with Stop`.** Turn refactor, `SseEmitter`, run and stop routes, the capability option and route, the shared stream client, and the Chat UI.

**PR4 `feat(generator): live draft preview`.** `/generate` SSE, `finalise()`, the wizard preview, Stop and partial draft. Needs Q1.

Acceptance criteria for PR3 and PR4, from the issue:
1. On a non-buffering host (staging4, Claude managed), `run.open` arrives within 300 ms. The first visible feedback (a step label or reply text) arrives within about 2 s at p50, and for a reply with no tools the first reply text arrives within about 2 s.
2. On a buffering host (a Playwright e2e run against a buffered control), the UI, stored messages and credits are identical to today. After 2 runs the capability is `buffered` and the JSON path is used.
3. Stop stores the partial reply or draft and charges only what was produced. The ledger and the mirror differ by at most 1 credit.
4. For the same request completed in both modes, credits match exactly.
5. The JSON path (no `Accept` header) passes the existing `ChatRestController` and `GeneratorModule` tests unchanged.

## 10. Risks

- Stray output (PHP notices, plugins echoing) can corrupt the stream. Mitigations: buffer cleanup in `begin()`; the parser ignores lines that do not match; `done.content` is authoritative.
- Long streams hold a PHP-FPM worker, as today. Stop frees it sooner, and nothing is held longer than today.
- `apiFetch( { parse: false } )` error handling for non-2xx needs a check in PR3. If it throws the raw `Response`, it is mapped to the JSON error path.
- Separate from this work (unverified): Plume relies on forced `tool_choice` on the own-key Claude path. Check that newer Claude models still accept it before adding them; if they do not, the `chat_response`-as-reply design needs revisiting. Streaming does not make this worse.

## 11. Owner decisions (2026-11-22)

- **Q1: Generator Stop pricing.** Decided: option (b). On Stop, charge token-weighted credits for what was produced, capped at the flat 10.
- **Q2: Dropped connection.** Decided: carry on to completion and charge in full, as today.
- **Q3: Direct-to-Worker for buffered managed hosts.** Decided: add the buffered/streaming verdict to the opt-in `/v1/events` telemetry first. Whether to build a signed-token browser → Worker path for the Generator is decided later, from that data.
