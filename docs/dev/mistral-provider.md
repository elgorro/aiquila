# Mistral provider & multi-provider support

AIquila supports more than one LLM backend for its chat experience. Users (and
admins) can choose between **Claude (Anthropic)** and **Mistral**. This document
covers how the provider abstraction works (issue #138 / #139) and how to verify
that the AIquila MCP server still works when Mistral drives the tools (issue #136).

## Provider abstraction (Nextcloud app)

All chat paths go through `LLMProviderInterface`
(`nextcloud-app/lib/Service/Provider/LLMProviderInterface.php`), resolved at
runtime by `LLMProviderFactory`:

- **`ClaudeSDKService`** implements the interface (provider id `anthropic`),
  using the official Anthropic PHP SDK. Supports the native MCP connector.
- **`MistralProvider`** (provider id `mistral`) talks to
  `https://api.mistral.ai/v1` via Nextcloud's `IClientService`. It translates the
  app's canonical Anthropic-style message/tool blocks to Mistral's
  OpenAI-compatible wire format internally, so controllers and `McpClientService`
  stay provider-agnostic. By default it drives tools with the **local agentic
  loop** (`/v1/chat/completions` + function calling). It also supports a
  **native MCP connector** path (see below).
- **`DeepSeekProvider`** (`deepseek`) and **`LocalProvider`** (`local`) extend
  `AbstractOpenAiCompatibleProvider`, which carries the shared OpenAI wire-format
  handling. `LocalProvider` points at a self-hosted Ollama / LM Studio /
  llama.cpp endpoint — see [Local model provider](local-provider.md).
  `MistralProvider` deliberately does *not* extend that base class: its native
  MCP path runs against the Conversations API, which diverges too far to share.

### Native MCP connector (Mistral Connectors + Conversations API)

When the native-MCP flag is on, `MistralProvider::chatWithNativeMcp()` hands the
conversation to Mistral's **Conversations API** (`POST /v1/conversations`) with
pre-registered MCP **connectors** attached as tools
(`{type:'connector', connector_id}`). Mistral calls each connector directly and
streams `tool.execution.*` / `message.output.delta` events back, which the
provider maps to AIquila's canonical event shape — the same shape the Anthropic
native path and the local loop emit.

Two differences from Anthropic's native MCP matter:

- **Connectors are pre-registered, not inline.** Unlike Anthropic (which accepts
  an inline `mcp_servers` URL + per-request `authorization_token`), Mistral
  connectors are persistent workspace objects. The **admin registers** the
  AIquila MCP server as a connector in the [Mistral console](https://console.mistral.ai/)
  (its auth goes in the connector's `headers`) and pastes the connector ID(s)
  into AIquila admin settings (`mistral_connector_ids`, surfaced by
  `NativeMcpService::buildMistralConnectorTools()`). AIquila never creates or
  mutates connectors.
- **Admin workspace key.** Connectors are scoped to the Mistral API key that
  registered them, so this path always authenticates with the **app-level (admin)
  Mistral key** (`getApiKey(null)`), regardless of any per-user key. The local
  loop still honours per-user keys.

If no connector ID is configured (or the admin key is missing), the native path
yields an error and `ChatController`/`ConversationController` transparently fall
back to the local agentic loop.

`LLMProviderFactory::getActiveProviderId()` precedence: per-user override
(`user_provider`) → admin default (`provider`) → `anthropic`.

### Configuration & credentials

- API keys are stored per provider in the credential manager. The Anthropic key
  keeps the legacy `aiquila/api_key` slot; others use `aiquila/api_key/<provider>`.
- Preferred model is stored per provider: `user_model` (anthropic) /
  `user_model_<provider>`; admin defaults `model` / `model_<provider>`.
- Settings UI: both pages (`src/views/AdminSettings.vue`, `src/views/PersonalSettings.vue`)
  render one `ProviderCard` per provider from the schema the provider itself
  declares via `getSettingsSchema()` — there is no per-provider frontend code.

### Adding another provider

1. Implement `LLMProviderInterface` (mirror `MistralProvider`), including
   `getSettingsSchema()` and `getCapabilities()`. Extending
   `AbstractOpenAiCompatibleProvider` gives you the usual key/model/tokens/timeout
   schema for free; merge in anything extra. Endpoint URLs must stay
   `SCOPE_ADMIN` — see the note in `ProviderSettingsSchema`.
2. Add a model registry (mirror `MistralModels`).
3. Register it in `LLMProviderFactory` (and add a `staticModels()` arm in
   `ProviderSettingsService`, the fallback used when the live model listing is
   unavailable).
4. Both settings pages pick it up automatically — a card is rendered from the
   schema, with capability chips from `getCapabilities()`, a live model list and
   a Test connection button. No frontend change is needed.

For an OpenAI-compatible vendor, extend `AbstractOpenAiCompatibleProvider`
instead of implementing the interface from scratch — see `DeepSeekProvider` and
[`HetznerProvider`](hetzner-provider.md). A vendor whose `/models` entries say
what each model can do should also implement `ModelCatalogInterface`; see
[Model compatibility](provider-settings.md#model-compatibility).

## Models & reasoning

`nextcloud-app/lib/Service/MistralModels.php` is the static registry. It is only
a **fallback**: `MistralProvider::listModels()` prefers the live `/v1/models`
listing and the settings UI renders that when it is reachable.

The live listing's model cards say what each model does, and the picker marks
models from them (see [Model compatibility](provider-settings.md#what-the-picker-shows-per-provider)):

- `capabilities.completion_chat` decides whether the model can chat. One that
  cannot is disabled and named for what it does instead: OCR, moderation,
  classification, code completion (FIM) or audio. No capability flag marks
  embedding models, so `mistral-embed` is described only as unable to chat.
- `function_calling` decides tool support, and `vision` image input.
- `deprecation` and `deprecation_replacement_model` give the retirement date and
  the replacement. After that date the model is retired. Mistral answers retired
  ids with a 404, and a 404 on chat names the model.
- Each alias is its own card in the listing. The aliases of one model fold into a
  single picker entry, and a saved alias still resolves to its verdict.
- An archived fine-tuned model is disabled until it is unarchived.

### Dated IDs, not `-latest` aliases

The registry pins dated model IDs (`mistral-small-2603`, `mistral-large-2512`, …)
on purpose. It used to pin `-latest` aliases on the assumption that they stay
current by themselves, which does not survive a family being retired:
`pixtral-large-2411` was retired on 2026-05-31 and `ministral-8b-2410` on
2025-12-31, and the app went on pointing its **vision fallback** at Pixtral long
after the API stopped serving it (#487). Dated IDs can be checked against
Mistral's published deprecation table; aliases cannot.

Current entries: Mistral Large 3, Medium 3.5, Small 4 and Ministral 3
(14B/8B/3B). All are natively multimodal, so `supportsVision()` is a lookup over
the registry plus a family-prefix check — not the old `str_contains(…, 'pixtral')`
heuristic. `MistralModels::VISION_MODEL` is the model
`MistralProvider::visionOptions()` swaps in when the configured model cannot take
image input; since the default (Small 4) is multimodal, it rarely fires.

**When Mistral ships a new generation**, add the dated IDs to the constants,
`MAX_TOKENS_CEILING`, `VISION_MODELS` and `getAllModels()`, and check the
deprecation table for anything the app still names.

### Reasoning (`reasoning_effort`)

Mistral Small 4 and Medium 3.5 are hybrid reasoning models. They take a
`reasoning_effort` request parameter — `high` (think before answering) or `none`
— which the app exposes through its existing **`effort`** capability, not
`thinking`/`thinkingBudget`: there is no token budget to set. Resolution order in
`MistralProvider::resolveEffort()` is conversation override (`/effort`) → user
setting (`user_effort_mistral`) → admin setting (`effort_mistral`); a value the
model does not accept falls through rather than 400ing the API, and when nothing
resolves the parameter is omitted entirely.

Effort vocabularies differ per provider (Anthropic's `low…max` vs Mistral's
`none`/`high`), so `LLMProviderInterface::getAllowedEfforts()` lets each provider
own its own table. `ConversationController::update()` validates through it;
providers without an effort knob return `[]`.

With `reasoning_effort: high` the response shape changes: `message.content`
becomes a list of chunks (`{type: thinking, thinking: [TextChunk…]}` then
`{type: text}`) instead of a plain string, and the streaming `delta.content` is a
chunk list while the model thinks and a string afterwards.
`extractMessageText()` / `extractThinkingText()` split the two. The reasoning
trace is **replayed** on assistant turns inside a tool loop —
`assistantMessageFromToolCalls()` keeps it as a `thinking` block and
`toMistralMessages()` sends it back — because Mistral's docs are explicit that
stripping it costs coherence across turns.

> **Known limitation.** Persisted conversation history stores assistant messages
> as plain text, so a reasoning trace does not survive a page reload; it is only
> replayed within a single request's agentic loop. The native-MCP Conversations
> path drops it too (`toConversationInputs()` keeps text/image/document blocks
> only).

## Audio and image generation

Mistral is the only hosted provider here with endpoints beyond text and vision,
so it is the one that backs the Assistant's transcription, speech and
image-generation actions. Each runs on its own model, configured separately from
the chat model:

| Setting | Default | Used for |
|---|---|---|
| `mistral_transcribe_model` | `voxtral-mini-transcribe-3` | `core:audio2text`, subtitles, and the listening half of voice chat and audio translation |
| `mistral_tts_model` | `voxtral-mini-tts-2603` | `core:text2speech`, and the speaking half of voice chat and audio translation |
| `mistral_tts_voice` | `gb_jane_neutral` (British English) | The voice: a preset, or the id of a voice saved in the Mistral workspace. The Assistant task's `voice` input overrides it |
| `mistral_image_model` | `mistral-medium-latest` | The conversation model that drives image generation |

All four are admin-scope. Audio calls do not use the shared `api_timeout`, because
transcribing an hour of speech routinely outlasts 30 seconds. Speech gets 300s for the
whole call. Transcription has no fixed cap and is ended only by a stall instead. See below.

The transcription default is Voxtral Mini Transcribe 3 by its major-version alias,
`voxtral-mini-transcribe-3`. It follows updates within Voxtral 3 but not a move to
a new major version, which can change what a request may ask for: Voxtral 3 dropped
word timestamps, for example. `voxtral-mini-transcribe-latest` would follow such a
move, and `voxtral-mini-latest` still names Voxtral Mini Transcribe 2, which Mistral
has deprecated (see the
[migration guide](https://docs.mistral.ai/studio/audio/migrate-from-voxtral-2)).
Saving the admin form stores the model even when it was left at its default, so
the `RepairMistralTranscribeModel` repair step removes a stored id listed in
`MistralProvider::DEPRECATED_TRANSCRIBE_MODELS` on upgrade, which puts the
instance back on the default. Any other stored id is kept.

### Transcription

`POST /v1/audio/transcriptions`, multipart rather than JSON. The recording
travels as a file part, and the endpoint reads the container format from the
part's **filename** rather than from a declared MIME type — so
`AudioLimits::filenameFor()` gives a recording stored without a usable extension
one derived from its type before upload. `AudioLimits` also refuses an
unsupported container or an oversized file before the upload starts, so the
failure names the problem instead of arriving as a bare 4xx.

The recording is never held in memory. `AudioService` opens the file and hands
the provider a stream sized from Nextcloud's file cache, because a storage
wrapper such as server-side encryption reports a different size through
`fstat()`. cURL reads the part from that stream while it sends. Mistral also
accepts `file_url` and a `file_id` from `/v1/files`, but neither is used: a
streamed inline part already keeps memory flat, and an uploaded file would
need its own upload, a purpose and a cleanup.

The answer is requested with `stream=true` and arrives as Server-Sent Events,
each named in both the `event:` field and the payload's `type`:

| Event | Carries |
|---|---|
| `transcription.text.delta` | `text`. Without timestamps the transcript arrives here. With them, a single empty delta is sent |
| `transcription.segment` | `text`, `start`, `end`, `speaker_id`, one event per segment, only when timestamps were asked for |
| `transcription.language` | `audio_language`. Ignored |
| `transcription.done` | the same fields as an unstreamed response: `text`, `segments` (filled when timestamps were asked for), `language`, `usage` |

The code prefers the segments on `transcription.done` and falls back to the
streamed segment events. It also accepts `transcription.segment.delta`, the name
Mistral's guide uses, though the API sends `transcription.segment`.

Mistral splits a recording into pieces of about 90 seconds and transcribes them
in parallel (`usage.request_count` is the number of pieces). The streamed events
come only after every piece is done, close together. So between the end of the
upload and the first event the connection is silent for a while: about 20s for an
hour of audio, about 90s for four hours.

- **Timeout.** The request has a three-hour backstop, and what actually ends it
  is cURL's low-speed limit: less than one byte in 300s. A long recording is not
  cut off for taking long, only for going quiet.
- **Progress.** The upload counts for the first half of the task's progress,
  measured in bytes sent. The second half moves with the transcript as it
  arrives, counted from the text deltas and the segment events together. No
  event says how long the recording is, so that half approaches its end without
  reaching it; the task reports completion itself. While Mistral works and sends
  nothing, the bar holds at the halfway mark.

**Recordings over an hour can fail on capacity.** When Mistral is short of
capacity for some pieces of a recording, an unstreamed request fails with `429`
`backend_out_of_capacity`. A streamed one instead ends with `200` after the
pieces that finished, and sends no `transcription.done`. Such a stream is treated
as an error, not returned as a transcript, because the text covers only part of
the recording. The user is told the input is too large and to split it. How much
fits depends on Mistral's load at the time, not on a fixed duration. Recordings
of about an hour have come back whole, and longer ones sometimes do too.

Guzzle's usual way of streaming a response (`stream => true`, see
`SseStreaming`) goes through its StreamHandler. That handler reads the whole
request body into a string, so it is not used here. The request stays on
Nextcloud's cURL handler, which writes the response into a `sink`. A PHP stream
filter on that sink (`StreamTap`) passes each piece to `SseDecoder` as cURL
writes it. A response that is plain JSON, from an endpoint that ignores
`stream`, is still read from the sink.

`AudioLimits::MAX_BYTES` is 512 MB. Mistral documents no size limit for an
inline part and accepts one of 300 MB. The figure is sized from the three hours
Mistral's legacy page names as the longest recording: about 430 MB as 320 kbit/s
MP3 and about 350 MB as 16 kHz mono WAV. In practice capacity, described above,
limits a long recording before size does.

Subtitles ask for `timestamp_granularities=segment` and read the timed
`segments[]` back. `segment` is the only granularity Voxtral 3 offers; `word`
gets a `400`. `language` is sent alongside it when the task gives one;
Mistral accepts the two together, and with `diarize` as well.

Speaker labels (`diarize`) send `diarize=true` and always add
`timestamp_granularities=segment`, which Mistral requires with it. Each segment
then carries a `speaker_id` such as `speaker_1`, read back as `speaker`.
Segments of different speakers can overlap when two people talk at once. Both
are kept, ordered by start time, because a WebVTT file must list its cues in
that order.
Vocabulary (`context_bias`) goes out as one repeated `context_bias` form field
per term, and a term may be a phrase with spaces. Voxtral 2 refused more than
100 terms, so the app sends at most 100. Voxtral 3 sets no count: it counts the
terms against the context window together with the audio and answers `400`
when they overflow it. Mistral tunes biasing for English.

### Speech

`POST /v1/audio/speech`, asking for `mp3`. Mistral requires a voice: a request with
neither `voice_id` nor `ref_audio` gets a `400`. The app offers no reference
recordings, so it always sends `voice_id`, falling back to the default when the
setting is blank.

A preset voice speaks the language it was made for; there is no language
parameter. An instance that is not English should therefore set one of the
[presets](https://docs.mistral.ai/studio/audio/text-to-speech/voices) for its
language. The setting is free text because saved voices are allowed as well.

Voice and model have to match:

| Presets | Voxtral 2 (`voxtral-mini-tts-2603`) | Voxtral 3 (`voxtral-mini-tts-3-0`) |
|---|---|---|
| Voxtral 2: `gb_jane_neutral`, `en_paul_neutral`, `fr_marie_neutral`, … (English and French) | ✓ | ✓ |
| Voxtral 3: `voice_447`, `voice_481`, … (more languages) | `400`, `voice is not supported` | ✓ |

That is why the default voice is a Voxtral 2 preset. A `429` with code `1300` and
`x-ratelimit-limit-req-minute: 0` means the workspace's plan does not include the
model.

Mistral documents a JSON body
carrying base64 under `audio_data`, while the OpenAI-shaped route it mirrors
answers with the bytes directly; `decodeSpeechBody()` accepts either. The result
is raw bytes, which is what TaskProcessing wants — file outputs are returned as
strings and the framework does the storing.

### Image generation

Mistral has no plain images endpoint. Generation is a server-side tool the model
calls, reached through the same Conversations API the native MCP connector
already uses — `buildConversationBody()` posts `model` + `inputs` + `tools`
inline, so **no agent has to be created**; `[{"type": "image_generation"}]` is
just another tool entry. The response carries `tool_file` chunks naming files,
which are then fetched one by one from `GET /v1/files/{id}/content`.

Because the model, not the caller, decides how many files the tool emits, the
requested count is phrased into the prompt and the result is whatever came back,
trimmed to the request. Callers handle a shorter list.

## Verifying MCP works with Mistral (#136)

The AIquila MCP server is provider-agnostic — it just exposes Nextcloud tools
over the MCP protocol. To prove Mistral can drive those tools end-to-end, run the
verification script, which performs OAuth PKCE → MCP `tools/list` → Mistral
function-calling → MCP `tools/call` → final answer:

```bash
cd docker/standalone
# .env needs MCP_AUTH_ENABLED=true, MISTRAL_API_KEY, TEST_NC_USER, TEST_NC_PASSWORD
make up
make test-mistral
```

The script lives at `mcp-server/scripts/test-mistral-mcp.ts` and uses the
official `@mistralai/mistralai` TypeScript SDK (a dev-only dependency of the
scripts package; the production MCP server has no Mistral code). It is the Mistral
analogue of `make test-mcp-connector` (Anthropic).
