# Usage analytics

AIquila records the tokens every model call spends in `aiquila_usage_stats` (see
[Token usage](monitoring.md#token-usage)). From those rows and a model pricing table it
estimates what the usage cost. The estimate appears in the `aiquila_usage` dashboard
widget and in the cost API below.

## Usage cost

It is an estimate, not an invoice. The provider's bill is authoritative; see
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

The cost endpoints take `from` and `to` with the same format as the
[usage export](monitoring.md#exporting-usage): a half-open UTC range, where a bare date is
a whole day. They answer with `costs`, one `{currency, amount}` per currency (empty when
no token had a price), `priced_tokens`, `unpriced_tokens`, `unpriced_models`, and
`groups`, one per model × service tier × speed, each with its own `cost` and `currency`. The cost endpoints allow 30 requests per
minute per user.

The [usage export](monitoring.md#exporting-usage) carries `service_tier` and `speed` on
per-request rows, so a spreadsheet can apply the same rates.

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
