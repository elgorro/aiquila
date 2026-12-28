# Provider settings schema

Every LLM provider describes its own configuration. The admin and personal
settings pages render those descriptions generically, so adding a provider
requires no frontend work and no new endpoint.

Before 0.4.0 each provider meant hand-editing `templates/admin.php`,
`js/admin.js` and a Declarative Settings form whose model list was hardcoded to
Anthropic's — wrong for four of the five providers.

## The pieces

| Where | What it does |
|-------|--------------|
| `LLMProviderInterface::getSettingsSchema()` | The provider's fields, as descriptors |
| `LLMProviderInterface::getCapabilities()` | What it supports; drives capability chips and provider-aware validation |
| `ProviderSettingsSchema` | Field factories and the scope/type constants |
| `ProviderSettingsService` | Reads and writes fields from their descriptors; caches model lists |
| `AppSettings` | App and user settings on `IAppConfig` / `IUserConfig`; every value is read and written as a string |
| `ProviderSettingsController` | `GET|POST /api/providers[/{id}]` and the `/api/admin/…` twins |
| `src/components/settings/SchemaField.vue` | One renderer for every field type |
| `src/components/settings/ProviderCard.vue` | One card per provider, in either scope |

Any save, **Refresh models** or change of the default provider reloads the whole
list. A card then takes over the stored values but keeps its unsaved edits.

## A field descriptor

```php
ProviderSettingsSchema::model(
    'model_hetzner',        // app config key
    'user_model_hetzner',   // user config key
    HetznerModels::DEFAULT_MODEL,
    'Used for every request unless a conversation pins a different one.',
);
```

The descriptor carries its own config keys, so key naming stays with the
provider that owns it — `ProviderSettingsService` reads and writes purely from
the descriptor and never names a provider.

Types: `text`, `number`, `password`, `textarea`, `select`, `checkbox`, `url`,
`multiselect`.
Groups: `basic` renders inline on the card, `advanced` behind a disclosure.
A select whose `options` is the sentinel `@models` is expanded to the provider's
live model list (cached per credential, with the static registry as fallback —
see [Model list caching](#model-list-caching)); a `multiselect`
whose `options` is `@principals` is a user/group picker that queries
`/api/admin/principals` as the admin types.

A `format` adds a validation rule on top of the type, applied by
`ProviderSettingsService::encode()` so the rule lives in one place rather than in
each provider: `header_name` (a single HTTP header name), `headers` (a
`Name: value` block, parsed by `HeaderSpec`), `file_path` (an absolute path that
must exist and be readable by the web-server user), `json_object` (a pasted JSON
key file), `model_id` (a cloud model ID or ARN), and the cloud endpoint parts
`aws_region`, `gcp_location`, `gcp_project`, `azure_resource` and
`workspace_id`, which `Cloud\CloudEndpoints` checks — see
[Endpoint validation](cloud-providers.md#endpoint-validation). A failure raises
`InvalidArgumentException`, which the controller turns into a 400 carrying the
message.

A `visible_if` — `['field' => 'local_auth_mode', 'in' => ['basic']]` — hides a
field until a sibling holds one of the listed values. Presentation only: scope is
what decides who may *write* a field, and a hidden field's stored value stays
put, so flipping between auth modes does not discard what was typed for the other
one.

## Secrets

`sensitive => true` keeps a value out of every response — `describe()` reports
only `hasValue`, and the client submits an empty string to mean "leave it alone".
Where it is stored depends on one more key:

- No `secret` key: the field is *the* provider API key, held in
  `CredentialService` under the provider id. Writable in user scope, which is how
  a personal key overrides the instance one.
- `secret => '<name>'`: a named instance-scope slot
  (`aiquila/secret/<name>`), for the second credential a provider needs — the
  local provider's extra request headers and client-key passphrase. Namespaced
  away from the API keys so a secret name cannot collide with a provider id, and
  `SCOPE_ADMIN` by construction. Submitting an empty value clears it.

Either way the value never reaches the app or user config. The plaintext
`api_key` settings early releases stored are moved into `CredentialService` by
the `RepairMovePlaintextApiKeys` repair step on upgrade.

## Fields no provider declares

The four access lists — allowed/blocked users and groups — are not part of any
provider's `getSettingsSchema()`. Access control is a property of the app, not of
a provider, so `ProviderSettingsService::schemaFor()` appends
`ProviderSettingsSchema::accessLists()` to every provider's schema. A new
provider gets them automatically and cannot forget them.

They carry `storage => 'access'` instead of a config key: `describe()` fills
their value from `ProviderAccessService::getLists()` and `writeAdmin()` routes
them to `setLists()` rather than to the app config. Being `SCOPE_ADMIN`, they are
filtered off the personal page by the ordinary scope rules.

## Buttons instead of values

`ProviderSettingsSchema::action()` declares a field that runs something rather
than storing something — the Anthropic card's *Reveal* / *Rotate* metadata-salt
buttons are the only ones today. An action descriptor carries no `key`, so
`writeAdmin()` rejects it like any other unwritable field; the client instead
POSTs the field id to
`/api/admin/providers/{providerId}/action/{actionId}`, which dispatches to
`ProviderActionsInterface::runAction()` on the provider. The endpoint is
admin-only, because an action's answer can be a secret. Providers that declare
no actions need not implement the interface.

See [Request metadata](request-metadata.md).

## Per-model thinking profiles

A provider whose models treat thinking and effort differently implements the
optional `ThinkingProfileInterface` (Anthropic and DeepSeek do). It answers two questions:

- `getThinkingProfile($model)` — static facts: whether the model always thinks,
  thinks unless told not to, or only when asked; whether "off" is possible and
  the highest effort allowed with it; the accepted efforts and the default.
- `describeThinking($userId, $options)` — what a request with these options
  would actually send, after conversation, user, instance and model defaults
  and the model's rules are applied. The chat header badge reads it through
  `GET /api/conversations/{id}/thinking`.

A conversation's thinking override is only read through this interface. On a provider
without it, `PUT /api/conversations/{id}` refuses `thinking: on|off` with a 400 (as it
refuses `speedFast: on`), switching to such a provider clears the override, and
`/thinking` reports any stored `mode` with `state: "none"`.

`describe()` attaches the profile of the card's current model as
`modelProfile`, and adds a `warning` to a thinking or effort field whose value
that model cannot honour — for instance thinking `off` on a model that always
thinks. The card shows both; the stored value is left alone, since a different
model may accept it.

## Scope is a security boundary

`scope` decides which endpoint may write a field:

- `SCOPE_ADMIN` — instance only (the default)
- `SCOPE_USER` — personal only
- `SCOPE_BOTH` — either; the user value overrides the instance value

`ProviderSettingsService::writeUser()` drops anything that is not
`SCOPE_USER`/`SCOPE_BOTH` and reports it back in `rejected`. This is what keeps
`local_base_url` and `hetzner_base_url` out of reach of the personal page: the
server makes outbound requests to whatever is stored there, so a user-settable
endpoint would be a server-side request forgery vector.

**Endpoint URLs must stay `SCOPE_ADMIN`.** The default scope is admin, so a
provider that forgets to declare one fails closed rather than open. The same
goes for anything a URL is built from — a cloud region, project or resource name
is an endpoint in all but spelling.

API keys are marked `sensitive`. They live in `CredentialService`, never in the
app or user config, and their values are never returned to the client — the API reports
only whether a key exists in the requested scope, which is how the personal page
distinguishes your own key from an inherited instance one.

## Capability flags

`getCapabilities()` returns a fixed-shape array of booleans, built through
`ProviderSettingsSchema::capabilities()` so every provider carries every key
whether or not it declares one. Two things read it: the chips on the provider
card, and the guards that refuse work a provider cannot do.

| Flag | Chip | Means | Declared by |
|---|---|---|---|
| `vision` | vision | Accepts image input | Claude, Mistral; Hetzner and DeepSeek per model; Local per admin flag |
| `tools` | tools | Runs an agentic tool loop | all but a bare local backend |
| `streaming` | — | Streams tokens (no chip; everything streams) | all |
| `thinking` | thinking | Extended thinking blocks, with a thinking budget. DeepSeek's on/off switch comes from its thinking profile instead | Claude, on every platform |
| `effort` | effort | Has a reasoning-effort knob | Claude, on every platform; Mistral; Hetzner; DeepSeek |
| `native_mcp` | native MCP | Server-side MCP connector | Claude API, Claude Platform on AWS and Google Cloud; Mistral |
| `documents` | documents | Accepts PDFs as a document block | Claude, on every platform |
| `audio_in` | transcription | Transcribes audio | Mistral; Local per admin flag |
| `audio_out` | speech | Generates speech | Mistral; Local per admin flag |
| `image_out` | image generation | Generates images | Mistral; Local per admin flag |
| `fast_mode` | — | Has a premium fast-inference mode (no chip; it depends on the model, not the provider) | Claude API, Claude on Google Cloud (Anthropic managed) |

Adding a key means four edits that have to land together: the defaults in
`ProviderSettingsSchema::capabilities()`, the `@return array{…}` docblock on both
that method and `LLMProviderInterface::getCapabilities()` — psalm compares them —
and `CAPABILITY_LABELS` in `ProviderCard.vue`. A flag left out of that last map
is simply never chipped, which is how `streaming` stays quiet.

`AbstractOpenAiCompatibleProvider` derives its flags from overridable hooks
(`supportsVisionInput()`, `supportsAudioInput()`, `supportsAudioOutput()`,
`supportsImageOutput()`), so an OpenAI-compatible subclass opts in by overriding
a hook rather than by rewriting the array.

## Platform features

The Claude providers share one implementation, `ClaudeSDKService`, and differ in
which parts of the Claude API besides the Messages endpoint their platform
serves. `platformFeatures()` lists them — `files_api`, `batches`, `models_api`,
`native_mcp`, `fast_mode`, `extended_batch_output`, `service_tier`, `metadata`,
`auto_cache`, `mid_conversation_system`, `server_fallback`, `task_budget`,
`mid_conversation_tool_changes`, `inline_tools`, `mcp_client_2026_09_15` — and every
code path that touches one asks `hasFeature()` first:

- `supportsBatch()` decides whether summaries and coworkers take the Batch API;
- `supportsFilesApi()` decides whether attachments are uploaded
  (`FilesService::acceptsFileIds()`) or sent inline;
- without `models_api`, `listModels()` returns null, the probe sends a one-token
  request instead of listing models, and capabilities come from `ClaudeModels`;
- `service_tier`, `metadata`, `fast_mode`, `auto_cache`, `server_fallback` and
  `task_budget` decide whether those request fields are sent at all. A cloud
  card without `task_budget` does not inherit that field from the Claude API card;
- `mid_conversation_system` decides, together with the model, whether `system`
  messages inside the conversation are sent as such or folded into the user turn
  (see [Prompt caching](prompt-caching.md#context-the-model-learns-mid-conversation)).
- `mid_conversation_tool_changes`, `inline_tools` and `mcp_client_2026_09_15`
  decide how a conversation's tools change between turns
  (see [Prompt caching](prompt-caching.md#tools-that-change-between-turns)), and
  `mcp_client_2026_09_15` also which header the
  [native MCP connector](native-mcp-connector.md) sends.

The Claude API card has every feature. The cloud cards switch off what their
platform lacks; see [Claude on cloud platforms](cloud-providers.md). The same
class reads its settings through `configKey()`: the Claude API card keeps its
historical unsuffixed keys (`model`, `effort`), and a cloud card suffixes its
provider id (`model_bedrock`, `effort_bedrock`).

## Capabilities that gate work

A flag is not decoration: `ProviderResolver` turns it into a precondition for
TaskProcessing runs, through `resolveVisionCapable()`, `resolveAudioCapable()`,
`resolveSpeechCapable()`, `resolveImageGenCapable()` and
`resolveVoiceChatCapable()` (which needs both audio halves on one provider).
A provider missing the flag is an error naming the alternatives, never a quiet
hand-off to another provider — the data is supposed to go where the user chose
it would.

The flags are asked per run rather than at registration time, because two of
them are not static: Hetzner derives `vision` from the selected model, and the
local provider derives `vision`, `audio_in` and `audio_out` from admin flags.

Providers with no endpoint for a modality use the `UnsupportedModalities` trait,
which answers `transcribeAudio()`, `synthesizeSpeech()` and `generateImages()`
with the ordinary `{error: string}` shape naming the provider. A concrete class
method overrides the trait, so implementing one is just declaring it.

## Adding a provider

1. Implement `LLMProviderInterface`, or extend
   `AbstractOpenAiCompatibleProvider` for an OpenAI-compatible vendor — that
   base class supplies the usual key / model / max-tokens / timeout schema and
   derives capabilities from its own hooks, leaving you `defaultModel()` and
   `defaultMaxTokens()`. Merge in anything extra:

   ```php
   public function getSettingsSchema(): array {
       return array_merge(parent::getSettingsSchema(), [
           ProviderSettingsSchema::baseUrl('acme_base_url', 'API endpoint', '…'),
       ]);
   }
   ```

   Claude on another platform is a subclass of `AbstractCloudClaudeProvider`
   instead — see [Claude on cloud platforms](cloud-providers.md#implementation).

2. Add a model registry (mirror `MistralModels`) for the static fallback.
3. Register it in `LLMProviderFactory` and add a `staticModels()` arm in
   `ProviderSettingsService`.
4. Done — both settings pages render a card for it, with its fields, capability
   chips, live model list and a Test connection button.

## Model compatibility

A provider whose listing says what each model can do implements
`ModelCatalogInterface` (`lib/Service/Provider/`). Its `fetchModelCatalog()`
returns a `ModelCatalog`: one `ModelCompatibility` verdict per model, or the
reason the listing failed. It never throws, because the card needs the reason.

A catalog also holds **hidden** models: ones the provider knows but the picker
does not offer. Retired models are hidden, so a saved or conversation-pinned id
still gets its retirement sentence, and so are the aliases of a listed model, so
a saved alias still resolves.

`fetchModelCatalog()` returns `null` when the platform, as configured, has no
listing to ask. That is not a failure: the card shows no listing error, the
model field stays free text, and `assessUnlistedModel()` gives the configured id
the one check it can get, from the provider's static registry.

"Compatible" means text chat in and text out through the provider's chat API.
Tool calling is needed for MCP tools and Cowork, image input for vision tasks.
The verdict comes from the provider's own metadata, never from the model id.

| Status | Picker | Meaning |
|---|---|---|
| `ok` | selectable | Chats and calls tools |
| `no_tools` | selectable, warns | Chats, but tool calling is missing or unreliable |
| `incompatible` | disabled | Cannot chat (embeddings, rerankers, …) |
| `unverified` | selectable, notice | Listed, but the provider reports no capabilities |
| `deprecated` | selectable, warns | Still served, retirement announced |
| `retired` | disabled | No longer served |
| `missing` | selectable, warns | Not in the list: typed in, not pulled, or removed |
| `unavailable` | disabled | Served, but not under this id (a Bedrock model reachable only through an inference profile); the message names the ids to use |

Free-typed ids stay allowed: a model often ships before the list knows it, so a
missing id is marked, not refused.

**One wording everywhere.** Every sentence is built in `ModelCompatibility`, and
each names the model, gives the reason and says what to do. The picker tooltip,
the card, the chat header and a provider's runtime `errorMessage()` all use the
same text, so a request that fails because of the model shows the sentence the
picker would have shown. The provider's raw error goes to the log. Providers add
only what is specific to them: a not-loaded note, the command that pulls a model.

**What `describe()` adds.** With a catalog, the model field also carries:

- `option_details`: `{id → {status, message, selectable, label, tools, vision, loaded}}`.
  Hidden models and the model in use are included even when they are not
  options, so the chat header can explain a pinned retired or missing model.
- `taggable: true`, so the picker accepts a typed id. It is also set when the
  listing failed, because the built-in list can be as short as the configured
  model.
- `warning`: the problem with the model in use, or images sent to a model that
  takes none.
- `notice`: a remark, such as unverified, not loaded yet, or a vision model with
  images turned off.
- `listing_error`: *"Couldn't load the model list from <provider>: <reason>.
  Showing the built-in list."* in place of the details when the listing failed.

The provider object gets `modelStatus`, the verdict for `currentModel`. The chat
header reads it for a conversation that follows the user's default.

### What the picker shows per provider

| Provider | Source | Why |
|---|---|---|
| Local model | Ollama `/api/tags` and `/api/show`; LM Studio `/api/v1/models` (`/api/v0/models` on older servers); otherwise `/v1/models` | `/v1/models` has ids only. The backends' native APIs report chat, tool and vision support, and LM Studio also reports whether a model is loaded. llama.cpp, vLLM and the rest offer nothing more, so their models are `unverified`. See [Local model provider](local-provider.md#model-list-and-compatibility). |
| Claude API, Claude Platform on AWS, Claude on Google Cloud (Anthropic managed) | Models API `GET /v1/models`, paged by `has_more` / `last_id`, plus a second call with `lifecycle=retired` | `display_name` labels each model and `capabilities.image_input` says vision. `deprecated` models show `retires_at`; retired ones are hidden and explain a saved id. The replacement offered is the newest active model of the same `line`. There is no tool-use flag, and every Claude chat model has tools. A 404 on a Messages request asks the Models API about the id, then shows the retired or missing sentence. |
| Claude in Amazon Bedrock, Claude on Amazon Bedrock (InvokeModel) | Control plane `ListFoundationModels` (`byProvider=Anthropic`, `byOutputModality=TEXT`) and `ListInferenceProfiles` (system-defined and application, paged by `nextToken`) | The control plane does not say which endpoint serves a model, so the Claude in Amazon Bedrock card also reads Mantle's `GET /v1/models` and disables what it leaves out; `bedrock-runtime` has no listing. `inputModalities` says vision, and `LEGACY` or a past `endOfLifeTime` gives the lifecycle. A model without `ON_DEMAND` is `unavailable` and names its inference profiles, which are listed as their own entries; application profiles are called by ARN. A credential that cannot list (`bedrock:ListFoundationModels`, `bedrock:ListInferenceProfiles`) gets a card message saying so. See [Claude on cloud platforms](cloud-providers.md). |
| Claude on Vertex AI | None (free-text model) | Model Garden's `publishers.models.list` is the global catalogue, not what the project enabled in its location. An id `ClaudeModels` does not know is `unverified`; a 404 names the project and location. |
| Claude in Microsoft Foundry | None (free-text deployment name) | Deployments are only listable through the Azure management plane, which the resource key cannot reach. A deployment name that is not a model id, with no base model set, is `unverified`; a 404 names the missing deployment. |
| Mistral | `GET /v1/models` model cards | `capabilities.completion_chat` decides chat, `function_calling` tools and `vision` images. A model that cannot chat is named for what it does (OCR, moderation, classification, FIM, audio). `deprecation` and `deprecation_replacement_model` give the lifecycle, and aliases fold into one entry. See [Mistral provider](mistral-provider.md). |
| DeepSeek | `GET /models` | `name`, `input_modalities` and `output_modalities`. Every field but `id` may be omitted, so an entry without them falls back to `DeepSeekModels` or is `unverified`. The discontinued `deepseek-chat` / `deepseek-reasoner` are hidden as retired. `effort.supported_levels` and `effort.default_level` become the card's effort choices and the model's thinking profile. They are cached for an hour beside the list, and `DeepSeekModels` supplies them when the listing does not. |
| Hetzner Inference | `GET /models` | Ids only. `HetznerModels` supplies labels, chat or embedding, and vision for the models it knows, folds the lower-case aliases into one entry, and hides the experiment's retired ids; every other id is `unverified`. See [Hetzner provider](hetzner-provider.md). |

## Model list caching

`listModels()` is a live HTTP call. Rendering a settings page used to make one
per registered provider on every load, which matters more than it sounds: hosted
providers budget requests per token (Hetzner: 100 per minute per model), and an
uncached settings page spends that budget on model lists that then show up as
429s in chat.
`ProviderSettingsService::listModels()` therefore caches, and both the personal
(`SettingsController`) and provider (`ProviderSettingsController`) endpoints go
through it. The pages pass `?refresh=1` behind the card's **Refresh models**
button to bypass the cache entirely.

| | TTL | Notes |
|---|---|---|
| Successful listing | 3600s | The line-up changes rarely |
| Failed listing (marker) | 60s | Serves the static fallback without a request |
| Model catalog | 3600s / 60s | Same terms as the list; a failure keeps its reason for the card |
| Status probe | 30s | The per-card status light |

**Keyed per credential, not per provider.** The cache key is the *credential
scope*: `user-<uid>` for a user with a personal key, `instance` for everyone
inheriting the instance key. A personal key talks to the provider as that user
and can see a different line-up — or a working endpoint where the instance key is
revoked — so serving their list to other users would both leak what they have
access to and show everyone else models they cannot reach.

**Failures are cached, the fallback is not.** The static registry is static
anyway, so there is nothing to cache; but re-asking an endpoint that just refused
us on every page load keeps a rate-limited key pinned at its ceiling and turns
one transient 429 into a permanent fallback. A short failure marker breaks that
loop while still recovering on its own within a minute.

**The status light is throttled, not cached.** `status()` stays live per call —
a stale green after a key was revoked would be worse than no light at all — but
each card costs its own `/models` probe on top of the model lists, so a result is
reused for 30s. Short enough that a revoked key goes red almost immediately, long
enough that a reload loop cannot exhaust the request budget on status lights.

Each provider owns its own cache namespace (`aiquila-models-<id>`), because
`ISimpleCache` cannot enumerate or glob keys and `forgetModels()` has to drop
*every* scope of a provider at once. Saving a key or an endpoint calls it, since
either can change what the provider serves.

## Where this is used

- **Admin page** (`src/views/AdminSettings.vue`) — tabs, with a card grid on
  Providers.
- **Personal page** (`src/views/PersonalSettings.vue`) — the same cards limited
  to user-writable fields.
- **Chat header** (`src/components/ConversationModelPicker.vue`) — reads
  `GET /api/providers` for the provider list and each provider's model options,
  and lists only providers the user actually has credentials for. With a
  catalog, it disables models that cannot chat and shows the sentence for the
  conversation's model.

## See also

- [Local model provider](local-provider.md)
- [Hetzner Inference provider](hetzner-provider.md)
- [Mistral provider](mistral-provider.md)
- [Request metadata](request-metadata.md)
