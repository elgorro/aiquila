# Usage analytics

AIquila keeps account of the tokens its model calls spend, so users can see their own
usage and admins can report on it and estimate what it cost. All of it is stored in the
Nextcloud database and read only by the Nextcloud instance. This page covers what is
recorded, who can see it, how long it is kept, and what AIquila deliberately does not
collect.

## What is recorded

### Usage rows

Every model call AIquila makes writes one row to `aiquila_usage_stats`:

| Column | What it holds |
|---|---|
| `user_id` | The user the tokens were spent for. Empty for Talk replies to guests |
| `model` | The model id the provider reported, or the configured one when it reported none |
| `provider` | The provider that served the call (`anthropic`, `bedrock`, `mistral`, …): one model id can be billed by several providers. Empty on rows written before it was recorded |
| `request_type` | The path that spent the tokens; see below |
| `conversation_id` | The chat conversation, for `chat` rows |
| `input_tokens`, `output_tokens` | Uncached input, and output with thinking included |
| `cache_creation_tokens`, `cache_read_tokens` | Prompt-cache writes and reads. Empty when the provider does not report them (only Anthropic does) |
| `service_tier`, `speed` | The tier (`standard`, `priority`, `batch`) and speed (`standard`, `fast`) that served the call, when the provider reports them. Both change the [price](#usage-cost) |
| `created_at` | When the call finished |

`request_type` is one of:

| `request_type` | Source |
|---|---|
| `chat` | The AIquila chat, streamed or not |
| `api` | The `/api/ask`-style HTTP endpoints and the `IAIquila` PHP API for other apps |
| `task` | Assistant tasks through TaskProcessing (summary, proofread, translate, …), including the Anthropic Batch summary path |
| `coworker` | Coworker runs, synchronous and batched |
| `talk` | The Talk bot |
| `flow` | The "Process with AIquila" Flow action |

A call that fails or reports no tokens writes nothing. Recording is best-effort: a
database error is logged as a warning and never fails the request. Admin diagnostics
(`occ aiquila:benchmark-*`, `occ aiquila:test`) are not counted.

On upgrade, a migration backfills `chat` rows from the per-message token counts already
in the chat history, once and only while the table is empty. Other request types were
never stored before, so their history cannot be recovered.

### Per-message token counts

Each assistant message in the chat history (`aiquila_messages`) also keeps the tokens its
answer spent: `input_tokens`, `output_tokens`, `cache_creation_tokens`,
`cache_read_tokens`, and `latency_ms`, how long the answer took. The chat shows them under
each reply. They belong to the conversation and are deleted with it.

### What is not in the usage rows

A usage row holds counts, the model and the fields above. It holds no prompt or answer
text, no file names or contents, no tool calls or arguments, and no IP address or user
agent. Conversation text lives only in the chat history, which only its owner can read
through AIquila.

## Who can see what

| Who | Sees | Where |
|---|---|---|
| Every user | Their own usage and estimated cost | The `aiquila_usage` dashboard widget, **Personal settings → AIquila → Usage**, the [usage export](#exporting-usage) and the [cost API](#where-the-estimate-appears) |
| Every user | Token counts and latency of their own chat replies | Under each reply in the chat |
| Every user | Tokens, cache hits, models, timings and estimated cost of one of their conversations | `/stats` in the chat; see [Conversation statistics](#conversation-statistics) |
| Admins | Every user's usage rows and estimated cost | **Administration settings → AIquila → Usage**, `occ aiquila:usage:export` and the admin [cost API](#where-the-estimate-appears) |
| Prometheus, from an allowlisted address | Totals across all users, by model and request type. No series is labelled by user | Nextcloud's `/metrics`; see [Monitoring](monitoring.md) |

AIquila has no admin view of another user's conversations or of their per-message
counts. Anyone with access to the database can of course read both.

A user's own usage rows are also part of Nextcloud's user data export; see
[Moving to another instance](#moving-to-another-instance).

## Retention

AIquila never expires or rolls up usage rows. They stay, one per model call, until the
user's account is deleted:

- **Deleting a conversation** removes its messages and their token counts. Its usage
  rows stay, so totals and cost estimates do not change; their `conversation_id` then
  points to nothing.
- **Deleting a user** deletes their usage rows with the rest of their AIquila data. Rows
  for Talk guests are stored without a user and are not removed this way.

The Prometheus token counters are sums over the table, so deleting a user lowers them,
and Prometheus treats that as a counter reset.

AIquila has no command to prune old rows. To keep a summary of past usage, export it
with `--granularity=month` (see [Exporting usage](#exporting-usage)) before removing
rows from the database yourself.

## No telemetry

AIquila collects no product or usage telemetry. The Nextcloud app and the MCP server
contain no event tracking, no crash reporting, no update check or other phone-home, and
no third-party analytics scripts. Usage data never leaves the instance unless an admin
exports or scrapes it.

The only outbound connections are the ones an admin configures: the model providers
AIquila calls (which receive the prompts and report the token counts recorded above,
under that provider's own terms), the MCP servers added in the AIquila settings, and for
the MCP server, the Nextcloud it acts on.

## Exporting usage

The [metrics](monitoring.md) are aggregates. For accounting, chargeback or audit, the rows
themselves can be downloaded as CSV or JSON:

| Who | Where | Covers |
|---|---|---|
| Any user | **Personal settings → AIquila → Usage**, also linked from the `aiquila_usage` widget | Their own usage |
| Admins | **Administration settings → AIquila → Usage** | Every user, one user or one group |
| Admins, scripts | `occ aiquila:usage:export` | Same as the admin page |

Over HTTP, the same exports are `GET /apps/aiquila/api/usage/export` (the caller's own; it
takes no user parameter) and `GET /apps/aiquila/api/admin/usage/export` (admins only, `403`
for anyone else). An API client that authenticates with an app password sends
`OCS-APIRequest: true` to pass Nextcloud's CSRF check. Both endpoints are in the
[OpenAPI spec](dev/openapi.md). They allow 10 exports per minute per user.

**Parameters** (query string over HTTP, `--option` for occ):

| Parameter | occ | Values |
|---|---|---|
| `format` | `--format` | `csv` (default) or `json` |
| `granularity` | `--granularity` | `request` (default): one row per model call. `day`, `week`, `month`: sums per period |
| `from` | `--from` | Start, inclusive. `YYYY-MM-DD` (a UTC day) or an ISO 8601 date-time with an offset (`2026-01-01T09:00:00+01:00`) |
| `to` | `--to` | End, exclusive. A bare date includes that whole day, so `from=2026-01-01&to=2026-01-31` is January |
| `model` | `--model` | One model id |
| `provider` | `--provider` | One provider id |
| `requestType` | `--type` | One of the [`request_type`](#usage-rows) values |
| `user` | `--user` | Admin only: one user id |
| `group` | `--group` | Admin only: the members of one group. Not combined with `user` |

`occ aiquila:usage:export` writes to stdout, or to a file with `--output <file>`:

```bash
occ aiquila:usage:export --granularity=month --from=2026-01-01 --to=2026-12-31 --output=/tmp/usage-2026.csv
occ aiquila:usage:export --group=finance --format=json --from=2026-11-01
```

**Columns.** Per request: `timestamp` (ISO 8601, UTC), `user`, `provider`, `model`,
`request_type`, `conversation_id`, `input_tokens`, `output_tokens`,
`cache_creation_tokens`, `cache_read_tokens`, `service_tier` (`standard`, `priority`,
`batch`) and `speed` (`standard`, `fast`). The last two change the price of a request;
see [Usage cost](#usage-cost). Aggregated rows replace `timestamp` with
`period_start` (the period's first day, `YYYY-MM-DD`), drop `conversation_id`,
`service_tier` and `speed`, and add `requests`, the number of model calls summed. One
aggregated row covers one period × user × provider × model × request type.

- `user` appears only in admin exports. Talk replies to guests are recorded with an
  empty user.
- Periods are UTC. Weeks start on Monday (ISO 8601). A `from` or `to` inside a period
  sums only the part of the period it covers.
- An empty field (CSV) or `null` (JSON) means the provider did not report that value: no
  cache tokens, no service tier or speed, or no provider on an older row. In aggregated rows the cache sums are
  empty only when no row in the period reported them.
- Rows are grouped by user (sorted by user id), oldest first within each user.

**CSV** follows RFC 4180: a header row, CRLF line endings, and quoting for fields with
commas, quotes or line breaks. A text field that starts with `=`, `+`, `-`, `@`, a tab or a
carriage return gets a leading `'`, so a spreadsheet does not read it as a formula. The
content type is `text/csv; charset=utf-8; header=present`.

**JSON** is one object: the export's parameters (`granularity`, `from`, `to`, `model`,
`provider`, `request_type`, `generated_at`), then `rows`, an array of objects with the
CSV column names as keys and integers as numbers.

Exports stream, so a year of per-request rows does not have to fit in PHP's memory. The
settings pages collect the file in the browser before saving it; for very large or
scheduled exports, use occ.

### Moving to another instance

A user's own usage is also part of Nextcloud's user data export when the
[user_migration](https://apps.nextcloud.com/apps/user_migration) app is installed, as
`aiquila/usage.json` (the per-request JSON export). Importing it on another instance
restores the rows under the new account, without their conversation ids, which belong
to the old instance.

## Usage cost

From the usage rows and a model pricing table, AIquila estimates what the usage
cost. It is an estimate, not an invoice. The provider's bill is authoritative; see
[What the estimate leaves out](#what-the-estimate-leaves-out).

### How cost is computed

Each usage row carries four token counts, and each is billed at its own rate:

| Column | Rate | What it is |
|---|---|---|
| `input_tokens` | `input` | Uncached input |
| `cache_creation_tokens` | `cache_write` | Input written to the prompt cache |
| `cache_read_tokens` | `cache_read` | Input read back from the prompt cache |
| `output_tokens` | `output` | Output, thinking included |

Anthropic reports cache writes and cache reads separately from `input_tokens`, so no
token is counted twice. A cache read costs 0.025× to 0.1× the input rate, depending on
the model. Billing cache reads at the input rate would overstate spend many times over
on a conversation that reuses a long prefix (see [Prompt caching](dev/prompt-caching.md)).
The OpenAI-compatible providers (Mistral, Hetzner, DeepSeek, local) report no cache
tokens, so all their input bills at the `input` rate.

Two more fields on the row change the price:

- **`service_tier`**: a request served by the Message Batches API (`batch`) costs the
  table's `batch_multiplier` (`0.5`) times the standard rates, cache tokens included.
  Coworker document runs and the batch summary path use it. `priority` and `standard`
  are priced at the standard rates.
- **`speed`**: a request served in fast mode (`fast`) costs the model's
  `fast_multiplier` times the standard rates. Only models with fast-mode pricing have
  one.

Both are stored as the provider reported them. Rows written before these columns
existed, and rows from providers that report neither, are priced at the standard rates.

**Unpriced models.** A model with no entry in the table contributes its tokens and no
cost. The estimate says how many tokens went unpriced and which models they came from,
and never guesses a price.

**Currencies.** Every price is stored in the currency it was entered in, and nothing is
ever converted: exchange rates move, and the rate the bank charged can differ a lot from
any rate the app would pick. Totals are kept per currency. If Claude runs through
Anthropic in USD and Mistral is priced in EUR, the estimate shows both amounts
(`≈ 2,35 € + 0,80 $`). To see one figure, enter every price in the same currency and
convert at the rate you are actually billed.

### The pricing table

The app ships Anthropic's first-party API prices in
`nextcloud-app/lib/Resources/model-pricing.json`, in USD per million tokens, the currency
Anthropic bills in. Its `source` and `verified` fields say where the rates come from and
when they were last checked.

A model is looked up by the exact id on the usage row first, then by its first-party id.
Bedrock and Vertex spellings (`anthropic.claude-opus-5-5`, `claude-haiku-4-5@20251001`)
therefore get the first-party rates. Those platforms set their own prices: if yours
differ, add an override for the exact platform id.

No other provider is priced out of the box. Add overrides for the Mistral, DeepSeek,
Hetzner or local models you use. Setting a local model's rates to `0` shows it as free
rather than unpriced.

#### Overriding prices

Overrides are stored in the app config key `model_pricing` and take precedence over the
shipped table, so a price change does not need a release. An override either replaces a
model's rates, in any currency, or marks the model unpriced. Admins who are billed in
EUR (or by a reseller) can override the Claude models with the prices on their invoice.

```bash
occ aiquila:pricing                       # the effective table; --json for JSON
occ aiquila:pricing set mistral-large-latest --input-rate=2 --output-rate=6 --currency=EUR
occ aiquila:pricing set claude-opus-5-5 --input-rate=3.7 --output-rate=18.5 \
    --cache-write-rate=4.63 --cache-read-rate=0.19 --fast-multiplier=2 --currency=EUR
occ aiquila:pricing set anthropic.claude-opus-5-5 \
    --input-rate=4.4 --output-rate=22 --cache-write-rate=5.5 --cache-read-rate=0.22
occ aiquila:pricing unpriced claude-opus-5-5   # show tokens without a cost
occ aiquila:pricing unset claude-opus-5-5      # back to the shipped rates
occ aiquila:pricing reset                      # drop every override
```

`set` takes `--input-rate` and `--output-rate` (required), and `--cache-write-rate`,
`--cache-read-rate`, `--fast-multiplier` and `--currency` (an ISO 4217 code, default
`USD`). Rates are per million tokens. Cache rates you leave out default to the input
rate, which matches a provider that offers no cache discount.

The same operations are available over HTTP (see below). An override that does not parse
is skipped with a warning in the Nextcloud log; it never breaks the widget.

### Where the estimate appears

**Dashboard.** The `aiquila_usage` widget shows the signed-in user's tokens and estimated
cost for today, the last 7 days and all time. The token figure is input plus output; the
cost includes cache tokens. Amounts are formatted in the user's Nextcloud locale
(`2,35 €`, `$2.35`). Without PHP's `intl` extension they read `2.35 EUR`. When some tokens came from unpriced models, the item adds
*(some models unpriced)*. When none had a price, it shows tokens only.

**HTTP API.** All the endpoints below are in the [OpenAPI spec](dev/openapi.md). An API
client that authenticates with an app password sends `OCS-APIRequest: true`.

| Endpoint | Who | What |
|---|---|---|
| `GET /apps/aiquila/api/usage/cost` | Any user | Their own usage |
| `GET /apps/aiquila/api/admin/usage/cost` | Admins | Every user, or one with `user=` |
| `GET /apps/aiquila/api/admin/pricing` | Admins | The effective pricing table |
| `PUT /apps/aiquila/api/admin/pricing` | Admins | Set an override: `model`, the rates and `currency`, or `priced: false` |
| `DELETE /apps/aiquila/api/admin/pricing?model=` | Admins | Remove an override |
| `GET /apps/aiquila/api/conversations/{id}/stats` | The conversation's owner | One conversation; see [Conversation statistics](#conversation-statistics) |

The cost endpoints take `from` and `to` with the same format as the
[usage export](#exporting-usage): a half-open UTC range, where a bare date is
a whole day. They answer with `costs`, one `{currency, amount}` per currency (empty when
no token had a price), `priced_tokens`, `unpriced_tokens`, `unpriced_models`, and
`groups`, one per model × service tier × speed, each with its own `cost` and `currency`. The cost endpoints allow 30 requests per
minute per user.

The [usage export](#exporting-usage) carries `service_tier` and `speed` on
per-request rows, so a spreadsheet can apply the same rates.

### Conversation statistics

Type `/stats` in the chat to open a panel for the current conversation. It is read-only
and stores nothing.

| Figure | Source |
|---|---|
| Turns, model calls, tool calls | The conversation's answers. A turn is one answer; each round of a tool loop is one more model call. Tools the provider runs itself (the native MCP connector, server tools) are not counted |
| Tokens by kind, per model and provider, estimated cost | The `chat` [usage rows](#usage-rows) of the conversation, summed per provider × model × service tier × speed and priced as in [How cost is computed](#how-cost-is-computed) |
| Cache hit rate | Cache reads ÷ (input + cache writes + cache reads) |
| Batch and fast-mode share | The share of the conversation's tokens with `service_tier` `batch` or `speed` `fast` |
| Total turn time | The sum of the answers' `latency_ms`: from sending the request to the end of the answer, tool calls included. Time to first token is not recorded |
| Context of the last turn | The last answer's prompt (input + cache writes + cache reads) against the model's context window, for the Claude models AIquila knows. A turn's tokens are summed over its tool loop, so after a loop this is the average per call, a lower bound shown as *at least* |
| Without prompt caching | The same tokens with every cache write and cache read billed at the input rate |

The charts show tokens per turn stacked by kind, the cumulative cost (one chart per
currency), and the cache hit rate per turn, where a drop marks a cache that was
invalidated. A table under them lists the same figures per turn.

Each answer is matched to its usage row by its token counts, to show the model and cost
per turn. A duplicated conversation keeps the token counts of its
answers but not their usage rows, since the original conversation spent them: its turns
show tokens without a model or cost, and its totals are zero. Unpriced models show their
tokens without a cost, as in the dashboard widget.

`GET /apps/aiquila/api/conversations/{id}/stats` returns the same data. It answers `404`
for a conversation the caller does not own and allows 60 requests per minute per user.

### What the estimate leaves out

- **Long-context prices.** Claude Haiku 5.5 charges more per token for a prompt over
  100,000 tokens. The table holds its base prices. A usage row can also sum several
  requests of one tool loop, so the length of each prompt is not known.
- **1-hour cache writes.** These cost 2× the input rate instead of 1.25×. AIquila only
  writes 5-minute cache entries, so the table prices those.
- **US-only inference** (`inference_geo: "us"`, 1.1×), and negotiated or volume
  discounts.
- **Server tools** billed per use, such as web search.
- **Mixed tiers in one tool loop.** When a tool loop's requests were served at different
  speeds or tiers (a fast-mode request that falls back to standard), the row records the
  last one.
