# Streaming parity fixtures

Each success case is a pair: `<case>.stream` (raw SSE or NDJSON bytes, as the provider
sends them) and `<case>.json` (the equivalent non-streaming response body).
`StreamParityTest` asserts that `stream()` over the `.stream` file gives the same
`CompletionResponse` as `complete()` over the `.json` file, including a full `raw`
`assertEquals` (except `gemini-tool-noid`, which is checked by shape because the call ID
is generated). Error cases have no `.json`.

Every `.stream` file starts from the provider's documented example transcript; the edits
below are the only changes. Sources checked on 2026-11-30 (all returned HTTP 200).
`claude-text` and `openai-text` use CRLF line endings, the rest LF.

## Claude

Sources:
- Streaming: https://docs.claude.com/en/docs/build-with-claude/streaming
  (sections "Basic streaming request", "Streaming request with tool use", "Error events")
- Fine-grained tool streaming (`eager_input_streaming`): https://docs.claude.com/en/docs/agents-and-tools/tool-use/fine-grained-tool-streaming
- Non-streaming Message body: https://docs.claude.com/en/api/messages

| Fixture | Based on | Edits |
|---|---|---|
| `claude-text` | "Basic streaming request" response | `message_start` usage gains `cache_creation_input_tokens: 12` and `cache_read_input_tokens: 2048`; the two text deltas `Hello`, `!` become three: `Hello`, ` café`, ` 😀!` (multi-byte); CRLF. |
| `claude-tool-eager` | "Streaming request with tool use" response | Tool `get_weather` renamed `chat_response`; its input fragments replaced by an empty fragment plus 4 fragments of `{"message":"It is 15°C and sunny in San Francisco."}` (eager style, mid-word splits). |
| `claude-two-tools` | Same | A second `tool_use` block (index 2, `get_weather`, `{"location":"New York, NY"}`) added after the first; `output_tokens` 89 → 121. |
| `claude-error-midstream` | "Basic streaming request" + "Error events" | The basic transcript cut after its first text delta, followed by the documented `overloaded_error` event. Tests also swap the type for `api_error` and `rate_limit_error`. |

`.json` bodies: the Message object (`id`, `type`, `role`, `model`, `content`, `stop_reason`,
`stop_sequence`, `usage`) carrying the same values the stream ends with. `usage` holds only
the fields the stream reported (the streaming `message_delta` merges `output_tokens` into the
`message_start` usage), which is the shape the non-streaming reference documents for those keys.

## OpenAI

Sources:
- Chunk object: https://platform.openai.com/docs/api-reference/chat/streaming
- Create (streaming, function calling, `stream_options.include_usage`, non-streaming response): https://platform.openai.com/docs/api-reference/chat/create

The reference pages render the chunk schema; the example values (`chatcmpl-123`,
`created: 1694268190`, `system_fingerprint: fp_44709d6fcb`) are those of the reference's
streaming example.

| Fixture | Edits |
|---|---|
| `openai-text` | Model set to `gpt-6-sol`; content deltas `Hello`, ` café`, ` 😀!`; `usage: null` on every chunk and a final `choices: []` usage chunk, as documented for `include_usage`; `[DONE]`; CRLF. |
| `openai-tool` | First delta carries `tool_calls[0]` (`id`, `type`, `function.name` `chat_response`, empty arguments), then 5 argument fragments, `finish_reason: tool_calls`, usage chunk, `[DONE]`. |
| `openai-role-then-500` | The role-only first chunk, then the documented error object (`type: server_error`). Proves that the stream commits without emitting an event. |

`.json` bodies: the `chat.completion` object. Adjustment: `message.annotations` is left out
because chunks never carry it; `message.refusal: null` and `logprobs: null` are kept as
documented. `message.content` is `null` for the tool call, as the API returns it.

## Gemini

Sources:
- `models.streamGenerateContent` / `GenerateContentResponse`: https://ai.google.dev/api/generate-content
- Function calling (`functionCall` parts, thought signatures): https://ai.google.dev/gemini-api/docs/function-calling

The reference documents the response schema field by field (no verbatim transcript), so
the chunks are built from those fields only (`candidates[].content.parts`, `role`,
`finishReason`, `index`, `usageMetadata`, `modelVersion`, `responseId`, `thoughtSignature`).

| Fixture | Content |
|---|---|
| `gemini-text` | 3 chunks: a signature-only part then `Hello`; ` café`; ` 😀!` with `finishReason: STOP`. `usageMetadata` is cumulative; the last one adds `promptTokensDetails`. |
| `gemini-tool` | One chunk with a `functionCall` part that has an `id` and a `thoughtSignature`. |
| `gemini-tool-noid` | The same part without `id` (shape-only test). |

`.json` bodies: one candidate whose `parts` are the streamed parts **in order, not merged**
(the non-streaming API would merge adjacent text parts). `parse_response()` concatenates
text parts, so `content` is identical; keeping parts verbatim is what preserves thought
signatures for the next turn. `usageMetadata` is the last (cumulative) value.

## Ollama

Source: https://github.com/ollama/ollama/blob/main/docs/api.md ("Generate a chat completion":
"Chat request (Streaming)" and "Chat request (No streaming)"); fetched through
raw.githubusercontent.com.

| Fixture | Edits |
|---|---|
| `ollama-text` | The documented stream line repeated 4 times with contents `The`, ` sky`, ` is`, ` blue.`, then the documented final `done: true` line unchanged. |
| `ollama-error` | A single `{"error":"model 'x' not found"}` line, served with HTTP 404. |

`.json` body: the documented final object with `message.content` set to the concatenated text
(the non-streaming example has the same keys).
