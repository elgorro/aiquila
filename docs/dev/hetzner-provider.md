# Hetzner Inference provider

AIquila can send chat, vision and tool-calling traffic to
[Hetzner Inference](https://docs.hetzner.com/ai/inference-api/), an
OpenAI-compatible API that serves open-weight models from Hetzner's own
datacenters in the EU. For an instance that already runs on Hetzner Cloud it is
the shortest path to an EU-hosted LLM with no GPU of your own.

- **Data protection.** Requests are processed only on Hetzner servers in the EU,
  are not retained after the response, and are not used for training. A data
  processing agreement is concluded with Hetzner.
- **Billing.** Usage-based, per million tokens (input, cached input, and output
  including reasoning), on the monthly Hetzner invoice. Prices are on
  [hetzner.com/ai/inference-api](https://www.hetzner.com/ai/inference-api).
- **No SLA.** Outages show on [status.hetzner.com](https://status.hetzner.com).

## Inference Tokens

Create a token in [Hetzner Console](https://console.hetzner.com/projects): open
the project → **Inference** → **Create Inference Token**
([Hetzner docs](https://docs.hetzner.com/ai/inference-api/getting-started/creating-an-inference-token/)),
or through the Hetzner API with a project API token that has **Read & Write**
permission ([integrations](https://docs.hetzner.com/ai/inference-api/integrations/)):
`hcloud inference token create --name … --type usgb --cost-cap 5.00`, or
`aiquila-hetzner create --hetzner-inference-create-token` (below). The two tokens
are not interchangeable: the API token manages Inference Tokens, the Inference
Token authenticates requests to the Inference API.

- Hetzner shows the token only once. To rotate, create a new one and delete the
  old one; both work until then.
- Each token has a **consumption cap** per calendar month, €1 to €20,000,
  €10 by default. Requests already running when the cap is reached still finish.
- An account can hold 20 tokens across all projects.

## Endpoint and limits

| | |
|---|---|
| Base URL | `https://inference.hetzner.com/v1` |
| Auth | `Authorization: Bearer <Inference Token>` |
| Endpoints used | `POST /chat/completions` (incl. SSE streaming and `tools` / `tool_calls`), `GET /models` |
| Rate limit | 100 requests per minute, per model and token |
| Request size | 32 MiB |
| Request duration | 300 s, streaming included |

Hetzner also serves `/v1/responses`, `/v1/embeddings` and an Anthropic-compatible
`/v1/messages`; AIquila uses none of them. See
[Limits](https://docs.hetzner.com/ai/inference-api/api-usage/limits/).

The model list and the provider status light are cached so settings pages do not
spend the request budget — see [Provider settings](provider-settings.md).

## Models

| Model | API id | Developer | Model card and licence | Tasks | Context |
|---|---|---|---|---|---|
| Kolibri 1 (**default**) | `Aleph-Alpha/Kolibri-1` | [Aleph Alpha](https://aleph-alpha.com/), Germany | [Hugging Face](https://huggingface.co/Aleph-Alpha/Kolibri-1), [Apache 2.0](https://huggingface.co/Aleph-Alpha/Kolibri-1/resolve/main/LICENSE) | Chat, code; German and English | 262,144 |
| GLM 5.3 | `zai-org/GLM-5.3` | [Z.ai](https://z.ai/), China | [Hugging Face](https://huggingface.co/zai-org/GLM-5.3), [GLM-5.3 License](https://huggingface.co/zai-org/GLM-5.3/blob/main/LICENSE) | Chat, code | 1,048,576 |
| GLM 5.3 Flash | `zai-org/GLM-5.3-Flash` | [Z.ai](https://z.ai/), China | [Hugging Face](https://huggingface.co/zai-org/GLM-5.3-Flash), [MIT](https://huggingface.co/zai-org/GLM-5.3-Flash/resolve/main/LICENSE) | Chat, code, **images** | 1,048,576 |
| BGE M3 | `BAAI/bge-m3` | [BAAI](https://www.baai.ac.cn/), China | [Hugging Face](https://huggingface.co/BAAI/bge-m3), MIT | Embeddings only | 8,192 |

The developer's country says who built the model. Every request is processed in
Hetzner's EU datacenters regardless. Hetzner's own list is
[Models and licences](https://docs.hetzner.com/ai/inference-api/models/models-and-licences/).

**Kolibri 1 is the default.** It is developed in Germany, focused on German and
English, and Apache-licensed. It does not take images: for vision tasks, pick
GLM 5.3 Flash, the only model Hetzner serves with image input. Images are sent
inline as base64 `data:` URLs; Hetzner rejects external image URLs.

The picker labels each model with its developer and country
("Kolibri 1 · Aleph Alpha, Germany"). BGE M3 is listed but cannot be picked: chat
requests to an embedding model return 404.

`GET /models` answers with ids only, so the picker cannot read capabilities from
it. Everything beyond the id comes from
`nextcloud-app/lib/Service/HetznerModels.php`: chat or embedding, vision, allowed
reasoning efforts, output ceilings and labels. Keep it in step with the table
above. A model Hetzner adds that the registry does not know is listed as
*not verified* but stays selectable. `GET /models` also lists some models under a
second, lower-case id (`z-ai/glm-5.3`); the picker shows each model once, and a
saved alias still works.

### Model shutdowns

Hetzner keeps a model as long as there is demand, and usually announces a
shutdown about two months ahead. After that the API answers the model id with
**401**, the same status as a bad token, with no redirect. AIquila handles this
in three places:

- The **Hetzner Inference model** setup check (Administration → Overview) warns
  when the instance token is rejected or the instance model is not in the live
  model list.
- On a 401, the provider asks `GET /models` whether the token works. If it does,
  the error names the model instead of blaming the token.
- The models the Inference experiment served (the Qwen line-up) are known to be
  gone. The `RepairHetznerModels` repair step removes them from the instance and
  user settings on upgrade, and a request that still names one, for example
  from a conversation pinned to it, uses the default model instead.

## Reasoning

All three chat models reason before they answer. The reasoning counts against
`max_tokens` and is billed as output. At Hetzner's defaults (GLM: `max`,
Kolibri: `high`) the reasoning can use the whole budget, and the API then returns
an empty answer with `finish_reason: "length"`.

AIquila therefore always sends `reasoning_effort`:

| Model | Accepted values | Hetzner default | AIquila default |
|---|---|---|---|
| Kolibri 1 | `none`, `minimal`, `low`, `medium`, `high`, `xhigh`, `max` (`none` turns reasoning off) | `high` | `low` |
| GLM 5.3, GLM 5.3 Flash | `low`, `high`, `max` (anything else becomes `max`) | `max` | `low` |

The effort is resolved per request: conversation (`/effort`) → user setting →
admin setting → `low`. A value the model does not accept falls through to the
next level, so a GLM conversation never sends a value Hetzner would turn into
`max`. If a reply is still cut off before any answer, the user gets an error that
says to lower the effort or raise max tokens instead of an empty message.

The reasoning trace (`reasoning` / `delta.reasoning`) is not shown or stored.

## Errors and retries

Errors are mapped by HTTP status, as
[Hetzner recommends](https://docs.hetzner.com/ai/inference-api/troubleshooting/error-codes/):

| Status | Meaning | AIquila |
|---|---|---|
| 401, 403 | Bad token, or unknown / retired model | Checks `GET /models` to tell the two apart |
| 404 | `route not found`: wrong endpoint, or an embedding model on the chat route | Points at the endpoint override and at BGE M3 |
| 413 | Request over 32 MiB | Asks for fewer or smaller images or attachments |
| 429 `rate limit exceeded` | 100 requests per minute reached | Retried after `Retry-After` (up to 10 s), then reported |
| 429 `token limit exceeded` | Monthly consumption cap reached | Not retried; tells the admin to raise the cap in Hetzner Console |
| 500, 502, 503 | Server side | Retried with exponential backoff and jitter |
| 504 | Request ran over 300 s | Not retried; suggests a shorter request or lower effort |

A request is tried at most three times. The two 429s share a status, so only
there is the body text consulted.

## Implementation

`HetznerProvider` (`nextcloud-app/lib/Service/Provider/HetznerProvider.php`)
extends `AbstractOpenAiCompatibleProvider`, the same base class `DeepSeekProvider`
and `LocalProvider` use, so all wire-format handling is shared. It supplies:

- identity (`hetzner`, "Hetzner Inference (EU)") and the base URL,
- `supportsVisionInput()`, decided per model via `HetznerModels::supportsVision()`.
  An id the registry does not know is assumed vision-capable, so a model added
  later is not crippled by a stale list; the API rejects an unsupported modality
  on its own,
- the reasoning effort, the error mapping and the retries described above,
- the model catalog: labels, aliases, the embedding model and the retired ids.

Native MCP is not supported; tools are executed client-side by the shared base
class, exactly as for DeepSeek. AIquila calls no transcription, speech or
image-generation route on Hetzner: `audio_in`, `audio_out` and `image_out` stay
false, and those Assistant actions refuse with a message naming Mistral instead.

## Configuration keys

App config (`oc_appconfig`, app `aiquila`):

| Key | Default | Meaning |
|---|---|---|
| `model_hetzner` | `Aleph-Alpha/Kolibri-1` | Admin default model |
| `effort_hetzner` | *(unset → `low`)* | Admin default reasoning effort |
| `max_tokens_hetzner` | `16384` | Output token limit, reasoning included; clamped to the per-model ceiling below |
| `hetzner_base_url` | *(unset → default endpoint)* | Endpoint override; admin-scope only (SSRF), validated by `HetznerProvider::normalizeBaseUrl()`. The `RepairHetznerBaseUrl` repair step removes a value still set to the retired `/api/v1` endpoint on upgrade |

Per-model output ceilings applied by `HetznerModels::getMaxTokenCeiling()`. Input
and output share the context window, and Hetzner returns 400 for a `max_tokens`
above it, so the ceilings leave most of the window for the input. An unknown id
falls back to the 16384 default.

| Model | Ceiling |
|---|---|
| `Aleph-Alpha/Kolibri-1` | 65536 |
| `zai-org/GLM-5.3` | 131072 |
| `zai-org/GLM-5.3-Flash` | 131072 |

User config: `user_model_hetzner` (per-user model), `user_effort_hetzner`
(per-user reasoning effort), `user_provider` (per-user provider).

The token is stored encrypted in Nextcloud's credential manager under
`aiquila/api_key/hetzner`, per user or app-wide — never in `oc_appconfig`.

## Configuring it

**Web UI** — Admin settings → AIquila → **Providers** → open the
"Hetzner Inference (EU)" card, paste the Inference Token, **Save**, then
**Test connection**. Select its radio to make it the instance default. Users can
override the provider, the model, the reasoning effort and their own token in
personal settings; the endpoint override stays admin-only.

**OCC** — useful for headless installs:

```bash
php occ aiquila:configure --provider hetzner --provider-key <token>
php occ aiquila:configure --provider hetzner --provider-model zai-org/GLM-5.3-Flash
php occ aiquila:configure --show
```

`--provider-key` / `--provider-model` apply to the provider named by
`--provider` (anthropic when omitted), and `--provider` also makes it the
instance default. To configure Hetzner without switching anyone to it, use
`--target-provider hetzner` instead.

**Provisioning** — `aiquila-hetzner create` can configure it while installing the
app, for `--stack nextcloud` and `--stack full`:

```bash
aiquila-hetzner create --stack nextcloud --nc-domain cloud.example.com \
  --nc-admin-password '…' \
  --hetzner-inference-token "$HETZNER_INFERENCE_TOKEN" \
  --hetzner-inference-model Aleph-Alpha/Kolibri-1
```

The token may also come from `$HETZNER_INFERENCE_TOKEN` or from the deployment
config file (`hetzner_inference_token` / `hetzner_inference_model`). It is passed
to `occ aiquila:configure` over SSH and redacted from all printed output. On
`--stack mcp` the flag is ignored with a warning — there is no local Nextcloud to
configure.

Instead of passing a token, `--hetzner-inference-create-token` has the CLI create
one with the Hetzner API token it already uses:

```bash
aiquila-hetzner create --stack nextcloud --nc-domain cloud.example.com \
  --nc-admin-password '…' \
  --hetzner-inference-create-token --hetzner-inference-cost-cap 5.00
```

The token is named `<name>-inference`, has type `usgb` (usage-based, the only
type Hetzner offers), carries the `--label` labels plus `aiquila-server=<name>`,
and its key goes straight to `occ aiquila:configure` without being printed.
Without `--hetzner-inference-cost-cap` Hetzner's default cap applies. `destroy`
deletes the tokens labelled `aiquila-server=<name>`, so a token created by hand is
never touched. The create and delete calls use the hcloud-go Inference client,
which hcloud-go still marks experimental.

## Troubleshooting

**Only the built-in models in the dropdown.** The live listing failed and the
static registry rendered instead. `listModels()` swallows the failure to keep
its contract, but it always logs the reason first:

```bash
grep 'Could not list models' data/nextcloud.log   # the provider's own error
grep 'no live model list'    data/nextcloud.log   # the fallback that followed
```

Check the token against the API directly:

```bash
curl -si https://inference.hetzner.com/v1/models \
  -H "Authorization: Bearer $HETZNER_INFERENCE_TOKEN" | head -30
```

`401` with a plain `unauthorized` body means the token is missing, mistyped or
deleted. If `curl` lists the models but the UI does not, the cached failure
marker is still live — click **Refresh models** on the provider card (it sends
`?refresh=1`, which bypasses both the marker and the cached list), or wait out
the 60s TTL.

**Empty or cut-off answers.** Lower the reasoning effort, or raise max tokens.

## Tests

`nextcloud-app/tests/Unit/HetznerProviderTest.php` covers endpoint targeting, the
bearer header, base-URL override and its validation, model/max-token resolution,
the catalog (labels, aliases, embedding model, retired ids), per-model vision
support, the reasoning effort, empty replies cut off by reasoning, image input,
the tool round-trip, streaming, and the status mapping and retries.
`tests/Unit/Migration/RepairHetznerModelsTest.php` and
`tests/Unit/SetupCheck/HetznerModelServedTest.php` cover the repair step and the
setup check.
