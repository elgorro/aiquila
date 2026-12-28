# AIquila Nextcloud App Setup

Complete guide to installing and configuring the AIquila Nextcloud app.

## Upgrade notes

### 0.4.0 — conversations pin their provider, and the settings pages changed

**Nothing to do on upgrade.** Existing conversations, keys and model choices
are preserved; the migration runs on `occ upgrade`.

What changes:

- **A conversation now remembers its provider.** Previously, switching provider
  in personal settings flipped *every* existing conversation on its next
  message and replayed its history to a different model. Conversations created
  from 0.4.0 onwards are pinned to the provider they started on. Conversations
  that predate the upgrade are unpinned, so they keep following your setting
  exactly as before — pin one from the picker in the chat header if you want it
  fixed.
- **Both settings pages were rebuilt.** Providers are now cards under tabs
  instead of one long page, and each provider describes its own fields, so
  Mistral, DeepSeek, Hetzner and the local endpoint finally get their own model
  lists rather than Anthropic's. All config keys are unchanged.
- **The chat's settings panel moved.** Provider, model, key and defaults now
  live in **Settings → Personal → AIquila**. The gear in the chat navigation
  links there. The chat keeps a per-conversation provider/model picker in its
  header.
- **Effort validation is provider-aware.** Setting `/effort` on a conversation
  served by a provider without the concept now says so, instead of listing
  Anthropic's levels.
- **Two admin endpoints were replaced.** `POST /api/admin/local`,
  `GET /api/admin/local/status` and `POST /api/admin/test` are gone; the
  schema-driven `GET|POST /api/admin/providers[/{id}]` and
  `POST /api/admin/providers/{id}/test` cover all providers uniformly. This
  only matters if you scripted against them.
- **MCP server:** `create_coworker` / `update_coworker` gain a `provider`
  argument. Their `model` argument used to hold a provider id and now holds an
  actual model id; existing coworkers are migrated automatically.

### 0.3.32 — the default model changed

The built-in default moved from `claude-sonnet-4-6` to **`claude-sonnet-5`**.

This only affects installs that never picked a model explicitly. If an
administrator or user has selected a model in the settings UI or via
`occ aiquila:configure --model`, that choice is preserved.

If you are on the default, two things change after upgrading:

- **Token counts rise for identical work.** Sonnet 5 uses a newer tokenizer;
  the same text produces roughly 30% more tokens than on Sonnet 4.6. Usage
  figures in the admin dashboard and the `aiquila_usage` widget will step up
  accordingly. This is a measurement change, not a fault.
- **The output ceiling rises** from 64,000 to 128,000 tokens.

AIquila never sends the `temperature`, `top_p`, and `top_k` sampling
parameters to Claude, so no configuration change is needed.

To stay on the previous model:

```bash
php occ aiquila:configure --model claude-sonnet-4-6
```

## Prerequisites

- Nextcloud 35 — see [Nextcloud compatibility](../nextcloud-compatibility.md) for the supported version window
- PHP 8.4 or higher with Composer
- Node.js 26.13.1 or higher (for building frontend)
- npm 10 or higher
- An API key for one of the supported providers — e.g. Claude from [console.anthropic.com](https://console.anthropic.com), or Mistral. Hetzner Inference issues no new tokens while it moves to an [official product](../dev/hetzner-provider.md). A local model (Ollama, LM Studio, llama.cpp) needs no key.

## What You Get

AIquila provides six main features:

1. **Chat Interface**: Interactive chat with your AI provider at `/apps/aiquila`
2. **TaskProcessing Provider**: Native integration with the Nextcloud Assistant
3. **Flow operation**: Process files automatically when a Flow rule matches
4. **Cowork**: Scheduled, repeating AI jobs over your files
5. **Talk bot**: Answers in Nextcloud Talk conversations when addressed
6. **Public API**: RESTful endpoints for other apps to use AIquila

## Installation

### 1. Install Dependencies

```bash
cd nextcloud-app

# Install PHP dependencies (Anthropic SDK)
composer install

# Install Node.js dependencies
npm install

# Build frontend
npm run build
```

### 2. Deploy the App

Choose one of these deployment methods:

**Option A: Copy to Nextcloud (Production)**
```bash
cp -r nextcloud-app /path/to/nextcloud/custom_apps/aiquila
```

**Option B: Symlink (Development)**
```bash
ln -s /path/to/aiquila/nextcloud-app /path/to/nextcloud/custom_apps/aiquila
```

**Option C: Docker Development**
```bash
# See docs/docker-setup.md for complete Docker development environment
```

### 3. Set Correct Permissions

The web server needs to read all app files:

```bash
cd /path/to/nextcloud/custom_apps/aiquila

# Quick fix: set all permissions recursively
find . -type f -exec chmod 644 {} \;
find . -type d -exec chmod 755 {} \;
```

**Important files that need 644 permissions:**
- `lib/**/*.php` - PHP classes
- `templates/*.php` - Templates
- `css/*.css` - Stylesheets
- `js/*.js` - JavaScript files
- `img/*.svg` - Icons

### 4. Enable the App

**Via command line (recommended):**
```bash
cd /path/to/nextcloud
sudo -u www-data php occ app:enable aiquila
```

**Via web interface:**
1. Go to **Settings → Apps**
2. Find "AIquila" in the disabled apps list
3. Click **Enable**

### 5. Configure a provider

**Admin configuration** (applies to every user):

1. Navigate to **Settings → Administration → AIquila**
2. The **Providers** tab shows one card per available provider — Claude
   (Anthropic), Claude through a cloud platform (Claude Platform on AWS, Claude
   on Google Cloud, Amazon Bedrock, Vertex AI and Microsoft Foundry — see
   [Claude on cloud platforms](../dev/cloud-providers.md)), Mistral, DeepSeek,
   Hetzner Inference (EU) and Local model.
   Each card shows whether it is configured, which model it will use, and what
   it can do (vision, tools, thinking, effort, native MCP, documents).
3. Pick the instance default with the radio on the card, then click
   **Configure** to open it:
   - **API key** — from the provider's console. Stored encrypted in Nextcloud's
     credential manager. The Local model card takes an endpoint URL instead; its
     key is optional (Ollama needs none). The cloud cards take a region, project
     or resource name and offer the platform's own authentication modes.
   - **Default model** — the live model list from the provider, with
     **Refresh models** to re-query it.
   - **Effort** and **thinking** — the defaults for chat. The Claude and
     DeepSeek cards have both, the Mistral and Hetzner cards effort only. See
     [Thinking and effort](#thinking-and-effort); the Claude and DeepSeek cards
     state how the selected model treats both and flag a value it cannot honour.
   - **Advanced** — max output tokens, request timeout, and any
     provider-specific options. On the Claude card this is also where the
     **background task** effort and thinking, **service tier** and **fast mode**
     live; they are Anthropic concepts and do not apply to the other
     providers. See [Latency and capacity](#latency-and-capacity) for the last
     two, both of which do nothing on the default model.
4. Click **Save**, then **Test connection** to send a live request and confirm
   the key reaches the provider. The test uses the saved settings, so the button
   is disabled while the card has unsaved changes. A newly typed API key is the
   exception: you can test it before you save it.

The other tabs cover instance defaults (unified search, which lists users'
AIquila conversations in the Nextcloud search bar and is on by default,
[automatic prompt caching](../dev/prompt-caching.md)), **Prompts** (instance
instructions, organization prompts and project templates, see
[Prompts, project templates and instructions](#6-prompts-project-templates-and-instructions)),
**MCP servers**, and
**Advanced** (the native MCP connector). Each tab is linkable by its anchor,
e.g. `Settings → Administration → AIquila#mcp`.

**Personal configuration** (optional):

1. Go to **Settings → Personal → AIquila**
2. The **Providers** tab shows the same cards, limited to what you may change:
   your own API key and preferred model per provider, plus which provider is
   your default. Cloud platform credentials are instance-only. Where a card has effort or thinking, you can also set
   your own default for them. Leave a field blank to inherit the instance setting.
   Endpoint URLs are administrator-only.
3. **Defaults** sets verbose mode for new conversations and holds the
   notification toggles. For AI tasks other apps start, completed ones are
   silent unless you switch them on and failed ones are reported by default. A
   run you start from Files has its own toggle, on by default, that covers both
   outcomes (see
   [Summarizing or translating files and folders](#summarizing-or-translating-files-and-folders-from-the-files-app)).
   **Prompts** holds your default instructions, your prompt library and your
   project templates; see
   [Prompts, project templates and instructions](#6-prompts-project-templates-and-instructions).
   **Connectors** overrides the native MCP connector for your account.

Endpoint URLs stay admin-only deliberately: Nextcloud makes outbound requests to
whatever is stored there, so a user-settable endpoint would be a server-side
request forgery vector.

#### Ollama on another machine

The Local model card works with any server Nextcloud can reach, not only one on
the same machine:

1. On the Ollama machine, set `OLLAMA_HOST=0.0.0.0` and restart Ollama. By default
   it only accepts connections from its own machine.
2. Ollama has no login of its own. Restrict port 11434 to the Nextcloud server with
   a firewall, and don't expose it to the internet.
3. On the **Local model** card, set **Endpoint URL** to the machine's address, e.g.
   `http://192.168.1.50:11434`, and click **Save**.
4. Pick a model, save, and click **Test connection**.

The Nextcloud server makes the request, not your browser. If Nextcloud runs in a
container, `localhost` means that container.

Plain `http://` sends prompts and files unencrypted. On a network you don't fully
trust, put an HTTPS reverse proxy with authentication in front, or use a VPN. See
[Local model provider](../dev/local-provider.md#security) for that, and for LM Studio
and llama.cpp, which work the same way.

#### Claude models

The Claude card lists the models the key can use. AIquila knows the limits of
these:

- `claude-fable-5-2` - Most capable; thinking always on, xhigh effort, fast mode
- `claude-fable-5-1` - Previous Fable; thinking always on, xhigh effort
- `claude-fable-5` - Older Fable; thinking always on, xhigh effort
- `claude-opus-5-6` - Newest Opus; thinking always on, medium effort. Requires 30-day data retention at Anthropic (see below)
- `claude-opus-5-5` - Previous Opus; thinking always on, xhigh effort
- `claude-opus-5` - Complex agentic coding and enterprise work; adaptive thinking (can be turned off up to effort high), xhigh effort
- `claude-sonnet-5-6` - Newest Sonnet; thinking always on, medium effort
- `claude-sonnet-5-5` - Previous Sonnet; thinking always on, medium effort
- `claude-sonnet-5` - Best speed/intelligence balance; adaptive thinking, medium effort (**default**)
- `claude-haiku-5-5` - Newest Haiku; adaptive thinking (can be turned off up to effort high), medium effort
- `claude-opus-4-8` - Previous-generation Opus; adaptive thinking, xhigh effort
- `claude-opus-4-7` - Adaptive thinking, xhigh effort
- `claude-opus-4-6` - Adaptive thinking, high effort
- `claude-sonnet-4-6` - Adaptive thinking, medium effort
- `claude-haiku-4-5-20251001` - Fastest, most economical

The retired `claude-sonnet-4-20250514`, `claude-opus-4-20250514` and
`claude-sonnet-4-5-20250929` are mapped to `claude-sonnet-4-6`, `claude-opus-4-8` and
`claude-sonnet-5-6`. Amazon Bedrock still serves Sonnet 4.5, so its Bedrock model IDs are
left alone. Deprecated models, such as `claude-opus-4-5-20251101`, are not suggested; the
live list marks them with their retirement date.

Anthropic keeps the requests and answers of Claude Opus 5.6 for 30 days, except for
eligible organisations. An organisation with zero data retention that isn't eligible gets
an error from it: use Opus 5.5 or Sonnet 5.6 instead, which don't have this requirement. See
[model-specific data retention](https://platform.claude.com/docs/en/manage-claude/api-and-data-retention#model-specific-data-retention-requirements).

`claude-mythos-5-2`, `claude-mythos-5-1` and `claude-mythos-5` have the limits of the
matching Fable but are open only to organisations verified through Anthropic's
verification programs, so they are not suggested in the built-in list. The live list
shows them when your key has access, or enter one by hand.

The Claude API rejects the `temperature` / `top_p` / `top_k` sampling parameters on every
model, so AIquila never sends them to Claude, on any provider. The OpenAI-compatible providers
(Mistral, DeepSeek, Local) still receive them where the backend accepts them. DeepSeek gets
them only with thinking off, since thinking mode ignores them.

#### Thinking and effort

**Effort** sets how much work Claude puts into a response; lower is faster and
cheaper. **Thinking** is whether Claude reasons before answering. It takes
three values:

| Value | Meaning |
|---|---|
| *blank* (auto) | Follow the model. The Fable models, Opus 5.x, Sonnet 5.x and Haiku 5.5 think adaptively on their own; Opus 4.x and Sonnet 4.6 do not. |
| `on` | Adaptive thinking on every model that supports it. |
| `off` | No thinking, where the model allows it. |

"Off" does not mean the same thing on every model:

| Model | Thinking off |
|---|---|
| Fable and Mythos models, Opus 5.6 and 5.5, Sonnet 5.6 and 5.5 | Not possible — these models always think. Lower the effort to make them cheaper. |
| Opus 5, Haiku 5.5 | Possible up to effort `high`; a higher effort is lowered to `high` while thinking is off. |
| Sonnet 5 | Possible at any effort. |
| Opus 4.x, Sonnet 4.6 | Possible; it is also their default. |

Each request takes the first value set, in this order: the conversation
(`/effort`, `/thinking`) → your personal setting → the instance default → the
model's default. A value the model does not accept is skipped.

`/thinking:on` and `/thinking:off` need a provider with thinking controls: Anthropic
or DeepSeek. On the other providers they are refused with an error rather than stored,
and switching a conversation to one of those providers clears its thinking override.

**DeepSeek.** Its models think unless told not to. Blank thinking leaves that to
DeepSeek, `on` asks for it explicitly, and `off` answers without thinking, which is
faster and cheaper. The effort choices are the levels DeepSeek's model list reports
(`low`, `high` and `max` on the current models). Blank effort uses the model's
default, and effort is ignored while thinking is off. DeepSeek's thinking output is
not shown in the chat.

With MCP tools, DeepSeek can think only when every earlier answer in the conversation
kept its reasoning. If an earlier answer came from another provider, was given with
thinking off, or was stored without its reasoning, the turn is answered with thinking
off. The same happens in the Assistant's chat with tools. See
[Tool calls in the history](../dev/prompt-caching.md#tool-calls-in-the-history).

Assistant tasks (proofread, headline, summary, …), coworkers and other apps
using AIquila have their own admin defaults, **Effort for background tasks** and
**Thinking for background tasks**, which apply before the chat defaults. Routine
work rarely needs more than `low` or `medium`. A coworker can override both in
its own settings.

```bash
occ aiquila:configure --effort=high --thinking=auto
occ aiquila:configure --task-effort=low --task-thinking=off
```

In the chat, the header shows what the next message will actually do — for
example *Thinking: always on · effort xhigh* — and a reply that involved
thinking carries a collapsible summary of it.

#### Task budget for tool use

An answer that uses tools (MCP tools in the chat, tool calls from the Assistant)
can take many requests. **Task budget for tool use** on the Claude card gives
Claude a token budget for that whole answer: thinking, tool calls, tool results
and text together. Claude sees the budget count down and wraps up as it runs
low, instead of being cut off mid-sentence by the output token limit.

It is a target Claude paces itself against, not a hard cap. **Max output
tokens** still cuts off a single response. The budget must be at least 20,000
tokens. Too small a budget makes Claude scope the work down or decline it, so
measure first: leave it blank (the default, off), look at what tool-using answers
spend in the usage widget or `nextcloud_aiquila_tokens_used_total`, and start
around the high end of that.

```bash
occ aiquila:configure --task-budget=64000
occ aiquila:configure --task-budget=      # off
```

It applies on Opus 4.7 and later, the Fable models, Sonnet 5.6 and 5.5, and Haiku 5.5,
not on Sonnet 5. It works through the Claude API, Claude Platform on AWS,
Vertex AI and Microsoft Foundry. Elsewhere the setting does nothing.

#### Latency and capacity

Two Claude-only settings under **Advanced** trade money for speed. Both are off
by default, and **neither has any effect on the default model**, so check the
model before concluding a setting is broken.

| Setting | What it does | Where it applies | Cost |
|---|---|---|---|
| **Service tier** | `auto` lets a request use priority capacity; `standard_only` never does. Blank leaves your Anthropic account's own default in charge. | Only if your organisation has purchased Priority Tier. Priority Tier is not offered on Opus 5, Sonnet 5 or the Fable models. | None |
| **Fast mode** | Generates output roughly 2.5x faster. | Claude API: Fable 5.2, Mythos 5.2, Opus 5.5 and Opus 5. Google Cloud (Anthropic managed): the same without Opus 5, plus Opus 5.6. Silently ignored elsewhere. Not available for batched work. | Roughly double the price per token |

Fast mode has its own rate limit, separate from the model's standard one.

Both are also settable from the command line:

```bash
occ aiquila:configure --service-tier=standard_only --fast=on
occ aiquila:configure --show
```

Users can pin fast mode for a single conversation with `/fast:on` and
`/fast:off`; `/fast` with no value returns the conversation to the instance
default. The service tier is instance-wide and has no per-conversation form.

Since the real numbers depend on your account and your traffic, measure rather
than guess:

```bash
occ aiquila:benchmark-tier --model claude-opus-5 --runs 5
```

#### Refused requests

Some Claude models, Opus 5 and Fable 5 among them, have safety classifiers that
can decline a request. Benign security or life-sciences work trips them now and
then. AIquila shows a declined request as an error, never as a half-finished
answer.

On the Claude API and on Claude on Google Cloud (Anthropic managed), AIquila
asks Anthropic to retry a declined request on the model it recommends for that
kind of refusal, within the same call. The retry model can be less capable than
the one you picked, and the declined attempt is billed when it produced output
or falls in a billed category. To turn it off, use **Defaults** → *Retry refused
requests on a fallback model*, or:

```bash
occ aiquila:configure --server-fallback=off
```

See [Refusals and fallback](../dev/refusals.md) for the details.

#### Attachments and the Files API

On the Claude API, images and PDFs attached in a chat are uploaded once to
Anthropic's [Files API](https://platform.claude.com/docs/en/build-with-claude/files)
and referred to by ID on later turns, instead of being sent again with every
message. Each upload is deduplicated per user and expires on Anthropic's side after
30 days. AIquila uploads the file again shortly before that, and a daily job drops
the expired references.

Uploaded files are kept by Anthropic until they expire, so the Files API is **not
eligible for zero data retention**. If your Anthropic agreement requires ZDR, switch
it off under **Defaults** → *Upload attachments to the Files API*, or with:

```bash
occ aiquila:configure --files-api=off
```

Attachments are then sent inline on every turn, and the daily job deletes whatever
was uploaded before, using each user's key. The cloud-platform providers always
send attachments inline (see [Cloud providers](../dev/cloud-providers.md)).

It reports p50/p95 latency and output tokens per second for each variant the
model can run, plus the tier the API says it actually served. The requests are
real and are billed to your account, so it asks before starting.

### 6. Pick a provider per conversation

Provider and model are snapshotted when a conversation is created, so changing
your default afterwards leaves existing conversations answering from where they
started.

The picker in the chat header changes both for the open conversation only. It
lists just the providers you have credentials for. Choosing **Follow my
default** unpins the conversation so it tracks your personal setting again.

### 7. Connect MCP servers

**Settings → Administration → AIquila → MCP servers** lists the remote MCP servers
(streamable HTTP) whose tools the model may use. They are configured for the whole
instance, so connect a server only with credentials every user may act under.

> **An OAuth 2.0 server has one shared sign-in.** The account that clicks
> **Authenticate** is the account every user's tool calls act as, in chats, Assistant
> tasks and background jobs alike. Do not connect a server that holds personal data
> (mail, calendars, contacts, files) this way. Every user could then read and change the
> data of whoever signed in.

AIquila speaks MCP revision
[`2026-07-28`](https://modelcontextprotocol.io/specification/2026-07-28) and the older
handshake revisions `2025-06-18` and `2025-03-26`. The first request to a server is
`server/discover`:

- **The server lists `2026-07-28`.** AIquila uses that revision. There is no handshake
  and no session: each request carries the version, client capabilities and client info
  in `_meta`, plus the `MCP-Protocol-Version`, `Mcp-Method` and (for `tools/call`)
  `Mcp-Name` headers. Tool parameters marked `x-mcp-header` are also sent as
  `Mcp-Param-*` headers. A tool whose `x-mcp-header` marks break the spec's rules is
  left out of the tool list, and a warning naming it is logged.
- **Any other answer.** AIquila falls back to `initialize`. It offers `2025-06-18`, and
  the server picks one of the two older revisions. A server that answers with any other
  revision is reported as an error. So is one that rejects `server/discover` as an
  unsupported version and names none that AIquila speaks.

The answer is kept for the rest of the PHP request. A server that later rejects the
revision as unsupported is probed again on its next request.

On `2026-07-28` a tool call can come back asking for user input. AIquila declares no
elicitation, sampling or roots support, so it cannot answer and reports the call as a
tool error. A call that only asks to be sent again with the server's `requestState` is
resent, up to three times. A `HeaderMismatch` error makes AIquila fetch the tool list
again and retry the call once with the tool's current schema.

When a stateful server on an older revision ends a session (it answers the session's ID
with `404`), AIquila opens a new session and sends the request once more. A `404` to a
request without a session, or a second one right after the new session opened, is
reported as an error.

Each entry takes one of three authentication types:

| Type | Use it for |
|---|---|
| None | A server that needs no credentials |
| Bearer token | A server that takes a static token. It is stored encrypted |
| OAuth 2.0 | A server protected by OAuth. Save the entry, then click **Authenticate** to sign in |

A server can also be added on the command line, with `--auth` set to `none` (the default),
`bearer` (needs `--token`) or `oauth2`:

```bash
occ aiquila:mcp:add --name="My server" --url=https://mcp.example.com/mcp --auth=oauth2
```

The command cannot sign in to an OAuth 2.0 server. Do that in the settings afterwards, as
described next.

#### Signing in

Edit the saved entry and click **Authenticate**. The button is disabled while the dialog has
unsaved changes: signing in uses the saved values and leaves the page. The tab goes to the
server's sign-in page and comes back to **MCP servers**, where a message shows the result and
the entry reads "OAuth: OK". If signing in failed, the message has a reference; search the
Nextcloud log for it to find the cause.

#### Finding the authorization server

When you click **Authenticate**, AIquila looks up the server's authorization server the way
the [MCP authorization spec](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization/authorization-server-discovery)
describes. The authorization server need not be the MCP host. It can, for example, be a
Nextcloud app on another domain.

1. It sends an unauthenticated request to the MCP URL. If the `401` answer's
   `WWW-Authenticate` header has a `resource_metadata` URL, AIquila reads the server's
   Protected Resource Metadata (RFC 9728) from there. Otherwise it tries
   `/.well-known/oauth-protected-resource/<path of the MCP URL>`, then
   `/.well-known/oauth-protected-resource` at the root. A document whose `resource` is a
   different server is ignored.
2. It takes the first entry of `authorization_servers` whose metadata it can fetch. It
   tries the RFC 8414 and OpenID Connect well-known URIs in the order the spec gives. It
   uses a document only if the document's `issuer` is exactly that entry.
3. It asks for the `scope` from the `401` challenge. Without one, it asks for every scope
   in the metadata's `scopes_supported`. With neither, it sends no `scope`.

A server that publishes no Protected Resource Metadata is treated as its own
authorization server, at the origin of its URL.

If no authorization server is found and the MCP server gave another address for itself, the
error under **Authenticate** names it: the target of a `301`, `302` or `303`, or else the
`resource` of an ignored document. This is typical for a server that has moved. If you trust
the address, enter it as the server URL. AIquila never does that by itself.

The URLs in these documents come from the MCP server, so Nextcloud checks each one before
requesting it: the `resource_metadata` URL, each authorization server, and its token,
registration and revocation endpoints. A URL must use `http` or `https` and carry no
user name or password. If its host is not the host of the MCP URL you entered, that host must
resolve only to public addresses. Loopback, private, link-local (such as a cloud metadata
service at `169.254.169.254`) and other reserved ranges are refused. So is a host name
with percent-encoding, Unicode characters, a trailing dot or a number as its last part: an
internationalised name must be in its `xn--` form. The request is then pinned to the address
that was checked. A redirect is followed only to a URL that passes the same check. A refused URL is logged as a warning, and discovery moves on to the next
candidate.

The same check applies when the MCP server answers an ordinary request with a redirect. A
`307` or `308` is followed if its target passes; your credentials are sent on only within the
origin (scheme, host and port) you entered. A `301`, `302` or `303` ends the request with an
error that names the new address. If you trust it, enter it as the server URL.

If your authorization server is on an internal network but the MCP host is not, set
`'allow_local_remote_servers' => true` in Nextcloud's `config.php`. This is the setting
Nextcloud uses for the same question everywhere else. It lifts the address check, but not
the `http`/`https` rule.

Every authorization and token request, refreshes included, names the MCP server in a
`resource` parameter (RFC 8707), so tokens are issued for that server only. The value is
the `resource` from the Protected Resource Metadata. Without metadata it is the MCP URL
with the scheme and host in lowercase, the fragment removed and no trailing slash. An
authorization server that serves several resources may reject a value it does not know
with `invalid_target`. Enter the MCP URL exactly as the server publishes it.

When the browser returns, AIquila checks that the response came from the authorization
server it sent you to (RFC 9207), as the
[MCP authorization spec](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)
requires. Any `iss` parameter must equal that server's `issuer` character for character.
A server that advertises `authorization_response_iss_parameter_supported` must send `iss`.
A response that fails the check is rejected before the code goes to a token endpoint,
and any error it carries is ignored. The sign-in also fails if the MCP server moved to
another authorization server in the meantime. Click **Authenticate** again.

#### Staying signed in

One sign-in serves every user and background job. AIquila renews the access token with
the refresh token shortly before it expires. It also renews it when the MCP server answers
`401`, then sends the request once more. Refreshes for one server run one at a time, and
the others wait for the result. Refresh tokens are single-use, so a second refresh would
make the authorization server end the grant.

The entry shows **Sign-in required** when nobody has signed in yet, or when the grant is gone: the token endpoint answers
`invalid_grant`, `invalid_client` or `unauthorized_client` (RFC 6749 §5.2), or the server
also rejects the renewed token. Click **Authenticate** to sign in again. A timeout or a
server error during a refresh fails only that request and keeps the stored tokens.

The [native MCP connector](../dev/native-mcp-connector.md) renews an expired token the same
way before it hands the token to the provider. If the renewal fails, it leaves that server
out of the request and logs a warning. An OAuth server nobody has signed in to is left out
too.

#### Status

Each entry shows the state of its server, checked every five minutes and on every use. What
the states mean and what to do about each is under
[MCP server status](../connectivity.md#mcp-server-status).

#### Editing or removing a server

A token is issued for one MCP server (RFC 8707 §2), so the sign-in ends when its target
changes. Each of these discards the client and its tokens, and the entry shows
`not_authenticated` until you click **Authenticate** again:

- changing the **URL**
- switching **Authentication** away from OAuth 2.0
- changing the **Registration token**, or the pre-registered **Client ID** or **Client
  secret**

Deleting the entry ends the sign-in too. In each case AIquila first revokes the refresh
and access tokens at the authorization server's `revocation_endpoint` (RFC 7009), with the
same client authentication as at the token endpoint. Revocation is best effort: if the
server has no `revocation_endpoint` or the request fails, a warning is logged, the tokens
are still dropped in Nextcloud, and they stay valid at the authorization server until they
expire.

#### OAuth client registration

Before signing in, AIquila needs a client ID at the server's authorization server. It
uses the first of these that works, in the order the
[MCP authorization spec](https://modelcontextprotocol.io/specification/2026-07-28/basic/authorization)
recommends:

1. **Pre-registered client.** If the entry has a **Client ID**, AIquila uses it. Register
   the client at the authorization server yourself, with the **Redirect URI** the form
   shows (`https://<nextcloud>/apps/aiquila/api/admin/mcp-servers/oauth/callback`; the
   same for every entry). Add the **Client secret** only for a confidential client.
   AIquila then authenticates with HTTP Basic, or with `client_secret_post` when the
   server's metadata lists only that (RFC 6749 §2.3.1).
2. **Client ID Metadata Document.** If the authorization server advertises
   `client_id_metadata_document_supported`, AIquila's client ID is the URL of a document
   it publishes, `https://<nextcloud>/apps/aiquila/oauth/mcp-client`. The authorization
   server fetches it, so it must be able to reach Nextcloud over HTTPS. Nothing needs
   configuring. Nextcloud served over plain `http` skips this step.
3. **Dynamic client registration** (RFC 7591), when the server has a
   `registration_endpoint`. A server that gates registration needs its token in the
   **Registration token** field; see
   [Connecting the Nextcloud app to a gated server](../mcp/oauth.md#connecting-the-nextcloud-app-to-a-gated-server).

If none applies, **Authenticate** fails with a message asking for a client ID. The server
list shows which kind of client an entry uses.

A pre-registered or dynamically registered client belongs to the authorization server
that issued it (its `issuer`). AIquila discovers the authorization server again on every
**Authenticate**. If the issuer has changed, it drops the old access tokens and does not
reuse a registration from the old issuer. A pre-registered client is refused until you
enter one registered there. Changing the client ID or secret ends the sign-in; see
[Editing or removing a server](#editing-or-removing-a-server).

## Features

### 1. Chat Interface

Access at **`/apps/aiquila`**

Features:
- Interactive conversation with Claude
- Conversation history with search
- File and image attachments (see below)
- Slash commands (`/add-file`, `/add-directory`, `/verbose`, `/stats`, `/search`, and more)
- Markdown rendering in responses
- Clean, responsive design
- Per-conversation provider and model picker in the header
- `/stats`: token usage, cache hit rate, timings and estimated cost of the conversation (see [Usage analytics](../analytics.md#conversation-statistics))
- Settings gear linking to your personal AIquila settings

Usage:
1. Navigate to `/apps/aiquila`
2. Type your question in the text area
3. Press **Enter** or click **Send**
4. See Claude's response appear in the chat history

#### Attaching Files

You can attach files to your message so Claude can read or analyze them:

| Method | How |
|--------|-----|
| **Attachment button** | Click the 📎 button next to Send to open the Nextcloud file picker |
| **Slash command** | Type `/add-file` and press Enter to open the file picker (multi-select) |
| **Folder** | Type `/add-directory` to attach a folder: Claude gets a listing of what is in it and reads the files at its top level (see below) |
| **Drag & drop** | Drag files from your desktop or browser into the chat input area |
| **Clipboard paste** | Press `Ctrl+V` to paste an image from your clipboard |

Attached files appear as chips above the text input (with thumbnails for images). Pasted and dropped images are automatically uploaded to the `/AIquila Uploads` folder in your Nextcloud files.

An attached folder is listed in full: its files with type and size, and its subfolders. Claude also reads the files directly in the folder, as if you had attached each one, up to 20 files and 10 MB per folder. Subfolders are listed but not opened. Files past the limit are marked as not read; attach them separately or pick a smaller folder.

An attached file stays in context for the rest of the conversation, so you can ask follow-up questions without attaching it again. Each turn reads the file's current version from Nextcloud. If you delete the file, Claude is told it can no longer be read.

#### Asking about a file from the Files app

In the Files app, open a file's **⋯** menu and choose **Ask AIquila**. This starts a conversation with the file attached, and you can keep asking follow-ups in the dialog. **Open in AIquila** continues the same conversation in the chat.

#### Summarizing or translating files and folders from the Files app

To process several documents at once, select files, folders or both in the Files
app and choose **Process with AIquila…** from the selection's actions, or from one
file's or folder's **⋯** menu. In the dialog, choose:

- **Summarize** (brief, detailed or bullet points), **Translate** (into the
  language you name), **Ask a question** of every document, with a short name
  for the answers (`deadlines` saves `report.deadlines.md`), or **Extract fields
  into a table**: name the fields and their types (text, number, whole number,
  date, yes/no), and each folder gets one CSV table with a row per document;
- **When**: *Batch* costs half and delivers within 24 hours, *Now* costs the normal
  price and is done within minutes. The choice appears only on the Claude API.
  Every other provider processes the files right away;
- for folders, whether to **include subfolders**, and whether to **redo documents
  whose output is already up to date**;
- where to **save results**: beside each document (the default), or in a folder you
  pick. Choose a folder when the documents are in a share you can only read.

Results are Markdown files named like the coworker outputs, `<file>.summary.md`,
`<file>.<language>.md` or `<file>.<name for the answers>.md`, where `<file>` is the
document's full name (`report.pdf.summary.md`), and each processed
document gets the `aiquila:summarized`, `aiquila:translated` or
`aiquila:asked-<code>` tag (one code per question). Text documents (`text/*` and JSON), PDFs and Office
documents (Word, Excel, PowerPoint, OpenDocument) are read. PDFs need the Claude
API provider, and Office documents additionally need
[Nextcloud Office](https://apps.nextcloud.com/apps/richdocuments), which converts
them to PDF first. The translation of either is Markdown. Every file the run passes
over is counted as *skipped* and listed with its reason in the run's summary and
log: not a text, PDF or Office document, too large (over 1 MB for text, 32 MB for a
PDF or Office document), not UTF-8 text, empty, a PDF or Office document on another
provider, an Office document with no converter installed, a file of your own that has the
result's name (it is never replaced; rename it or choose another folder), or no longer
available. A document the model declines to
process is reported as *refused*. Results from an earlier run are never processed
again, so summarizing a folder and then translating it translates only the
documents; those, and documents whose result is already up to date, are not
reported.

The run starts with the next background job, so cron must be running (see
[How it runs](#4-cowork-scheduled-jobs)). The confirmation links to the run, and
**Cowork → Runs from Files** in AIquila lists your runs with their progress, log
and results. **Cancel** stops a run that is still going.

When a run ends you get a Nextcloud notification with its counts. **Show results**
opens the folder the results were written to, or the result itself when there is
one, and **View run** opens the run. Finished and failed runs are both announced
unless you turn off *Notify me when a run I started from Files ends* under
**Settings → Personal → AIquila → Defaults**. A cancelled run is not announced.

A run takes up to 200 files. A larger folder is processed in part, and running it
again picks up the rest, because finished documents are skipped. You can start 12
runs per hour.

### 2. Nextcloud Assistant Integration

AIquila registers itself against Nextcloud's TaskProcessing framework, so it shows up
wherever the server offers an AI action — the Assistant, the Files and Photos context
menus, Text, Talk and anything else built on the same API. No extra configuration is
needed.

#### In the Text editor

The Text editor shows a **Nextcloud Assistant** menu (free prompt, summarize, headline,
topics, formalize, simplify, reformulate, translate) as soon as AIquila serves the
matching task types. Select some text, pick an action, and the result can be inserted
in place of the selection or copied.

Text only provides the menu; each entry opens a dialog that normally comes from the
**Assistant** app. When Assistant is installed, its dialog is used. When it is not,
AIquila supplies its own: the same actions, run through the same task queue, with the
editor's **Insert** buttons. Closing the dialog does not cancel a running action — the
result is listed under **Show assistant results** in the editor's menu. Assistant adds
a fuller task history and notifications on top. The admin overview
(**Settings → Administration → Overview**) and `occ aiquila:doctor` show which of the
two serves the editor (see [Setup checks](#setup-checks)).

| Task type | What it does |
|---|---|
| `core:text2text` | Free-form prompt |
| `core:text2text:chat` | Multi-turn chat, with history and a system prompt |
| `core:text2text:chatwithtools` | Multi-turn chat where the caller supplies the tools and runs them |
| `core:text2text:multimodal-chatwithtools` | The same, with images, PDFs and text files attached to the message; returns no files (Nextcloud 35+) |
| `core:text2text:summary` | Summarize |
| `core:text2text:headline` | Suggest a headline |
| `core:text2text:topics` | Extract topics |
| `core:text2text:translate` | Translate between the server's languages; the source language can be auto-detected |
| `core:text2text:proofread` | Proofread |
| `core:text2text:changetone` | Change tone (formal, friendly, casual, polite, humorous, confident or urgent) |
| `core:text2text:simplification` | Simplify |
| `core:text2text:reformulation` | Reformulate |
| `core:text2text:formalization` | Make formal |
| `core:text2text:reformatparagraphs` | Split into topic-separated paragraphs (Nextcloud 34+) |
| `core:text2text:improve` | Improve a text following free-form instructions; backs the Assistant's **Improve** button (Nextcloud 35+) |
| `core:contextwrite` | Write about a subject in the voice of a sample |
| `core:generateemoji` | Suggest an emoji for a text |
| `core:analyze-images` | Ask a question about one or more images |
| `core:image2text:ocr` | Extract the text visible in images |
| `core:audio2text` | Transcribe a recording; optionally as timed segments, with speaker labels and a vocabulary of names to spell as given |
| `core:audio2text:subtitles` | Subtitles for a recording or video, as SubRip (default) or WebVTT, optionally naming the speaker of each cue (Nextcloud 35+) |
| `core:text2speech` | Read a text out as audio |
| `core:text2image` | Generate images from a description |
| `core:audio2audio:chat` | Voice chat: a spoken question answered with spoken audio |
| `core:audio2audio:translate` | A recording spoken again in another language; the source language can be auto-detected (Nextcloud 35+) |

Assistant actions run on whichever AI provider the user has selected — the same
choice that drives chat — within what the admin allows. A task may also pin a
provider explicitly through the optional `provider` input.

**Assistant memories.** In the Assistant chat, a user can mark a conversation to be
remembered, and the Assistant hands summaries of those conversations to the chat
provider with each new message. It does so only for a provider that declares the
optional `memories` input, and AIquila declares it on `core:text2text:chat` and
`core:audio2audio:chat`. The memories are added to the end of the system prompt, each
cut at 4,000 characters and 16,000 in all. The Assistant stores them; AIquila keeps
no copy.

Not every provider can serve every action. Anything beyond plain text needs the
matching capability, shown as a chip on the provider's card in the AIquila settings:

| Action | Needs | Providers that offer it |
|---|---|---|
| Image questions and OCR, images attached to a tool chat | `vision` | Claude, Mistral, Hetzner (model-dependent), Local (admin flag) |
| Transcription, subtitles, voice chat, audio translation | `transcription` | Mistral, Local (admin flag) |
| Generated speech, voice chat, audio translation | `speech` | Mistral, Local (admin flag) |
| Generated images | `image generation` | Mistral, Local (admin flag) |
| PDFs attached to a tool chat | `documents` | Claude |

**Transcription options.** Beyond the optional `language`, `core:audio2text` takes
optional `timestamps` and `diarize` toggles (`yes` / `no`, default `no`) and a free-text
`context_bias`. When `timestamps` or `diarize` is on, the task returns a second
output, `segments`. It is a JSON array of `{start, end, text, speaker?}`, with
`start` and `end` in seconds. `diarize` labels each segment with an opaque `speaker`
string, such as `speaker_1` from Mistral or `0` from LocalAI, and turns timestamps on.
A backend that cannot tell speakers apart returns the segments without `speaker`.
`context_bias` lists names and terms the transcript should spell as given, one per line
or comma-separated. It is a hint, not a guarantee.

**Subtitle options.** `core:audio2text:subtitles` takes an optional `format` (`srt`, the
default, or `vtt`) and a `diarize` toggle (`yes` / `no`, default `no`). With `diarize`
on, each cue names its speaker. The backend's labels are opaque, so speakers are
numbered in order of first appearance and named "Speaker 1", "Speaker 2" and so on, in
the user's language. WebVTT puts the name in a voice span (`<v Speaker 1>Hello`).
SubRip has no voice markup, so the name prefixes the cue text (`[Speaker 1] Hello`).
Cues the backend did not attribute to a speaker, and every cue from a backend that
cannot tell speakers apart, stay unlabelled.

Recordings for transcription, subtitles, voice chat and audio translation can be MP3,
M4A, WAV, WebM, OGG or FLAC, or MP4 and WebM video, up to 512 MB. With Mistral, a
recording of more than about an hour can fail when Mistral is short of capacity: the
task then fails and asks for a shorter recording rather than returning part of the
transcript. Split long recordings to be safe ([details](../dev/mistral-provider.md#transcription)).

Picking a provider without the capability an action needs is an error rather than a
silent hand-off to a different one — the point of choosing a provider is that the data
goes where you chose. The action fails with a message naming the providers you could
switch to. Voice chat needs one provider holding both audio capabilities, so that a
spoken message and its reply do not travel to two different vendors.

AIquila does not serve these Nextcloud task types:

| Task type | Why not |
|---|---|
| `core:contextagent:interaction`, `core:contextagent:audio-interaction`, `core:contextagent:multimodal-interaction` | The Context Agent runs its own agent loop over Nextcloud tools; install the `context_agent` app, which drives its model through `core:text2text:chatwithtools` and `core:text2text:multimodal-chatwithtools` — so AIquila can still be the model behind it ([why](../dev/context-agent.md)) |

Some features in Nextcloud's AI overview are built on top of these task types rather
than being task types themselves. **Document generation** in Nextcloud Office runs
on `core:text2text`, so AIquila serves it once Office is installed. **Live
transcription** in Talk calls comes from the `live_transcription` ExApp and does not
go through TaskProcessing at all.

AIquila answers these tasks but never starts them, and the app that did — the
Assistant, Files, Mail — normally puts the result in front of you already. So a
successful task notifies nobody unless the user turns it on under
**Settings → Personal → AIquila → Defaults**. A failed one does notify by default:
it usually means AIquila itself needs attention, such as a rejected API key, an
exhausted quota or an unreachable endpoint.

A failed task also carries a reason for whoever reads it — the Assistant, and the MCP
`get_task_result` and `translate_text` tools — in the task's `userFacingErrorMessage`.
AIquila's own refusals (missing input, a provider without the needed capability) appear
as written. A provider's error is reduced to a fixed sentence for its kind of failure:
provider unreachable, credentials rejected, rate limit or quota reached, model not
offered, input too large, or provider not set up. Provider errors often quote the
upstream response, so the full text is not shown there. It stays in the task's
`errorMessage`, the Nextcloud log and the failure notification. An error that fits
none of these kinds gets no user-facing reason.

### 3. Flow: process files automatically

With Nextcloud's **Flow** app (`workflowengine`, shipped with the server), AIquila
adds the operation **Process with AIquila** under **Settings → Personal → Flow**
(your own files) and **Settings → Administration → Flow** (everyone's). Combine it
with any file trigger and conditions, for example *File created* with
*File name matches* `/\.pdf$/` and *File is in folder* `Invoices`, or with
*Tag assigned*.

| Action | What it does |
|---|---|
| **Summarize text and PDFs, describe images** (default) | Picks summarize or describe by file type |
| **Summarize** | A one-sentence overview, then the key points |
| **Describe** | What the file shows, including any visible text |
| **Ask a question** | Runs your own prompt (up to 4000 characters) against the file |

The answer is saved as `<file name>.aiquila.md` in the same folder, replacing the
previous one, with the prompt quoted for **Ask a question**. These result files never
trigger the operation themselves, and batch runs and coworkers do not read them. A
file of that name that AIquila did not write is left alone: the rule is skipped for
that file before anything is sent, and the reason is logged. Rename the file to let
the rule write its answer.

The work runs in a background job, so cron has to be running, and results arrive
on the next cron run rather than during the upload. The file is processed as its
owner, on the provider that owner has selected and within the admin's access rules.
Text files (`text/*`, JSON, XML, YAML) work everywhere. Images need a `vision`
provider and PDFs a `documents` provider (see the capability table above). For
other types, an incapable provider, or a folder the owner cannot write to, nothing
is written and the reason is logged.

### 4. Cowork: scheduled jobs

A **coworker** is an AI job that runs on a schedule, for example "every night at
03:00, summarize the new documents in `Reports`". Open AIquila and choose **Cowork**
in the sidebar. Start from a template under **Add a coworker** (built in, or
published by your administrator, see
[Prompts, project templates and instructions](#6-prompts-project-templates-and-instructions)),
or build a **Custom coworker**. Each coworker has:

- a **task**: what it does (see below);
- a **source folder** it works on, and optionally an output folder;
- a **schedule** in five-field cron syntax (`minute hour day-of-month month
  day-of-week`): `0 3 * * *` is every day at 03:00, `0 8 * * 1` every Monday at
  08:00, `*/30 * * * *` every half hour. Schedules are evaluated in **UTC**;
- a **provider and model**, and optionally effort and thinking. Otherwise the
  background-task defaults apply (see [Thinking and effort](#thinking-and-effort)).

| Task | What it does | Options |
|---|---|---|
| `vision:classify` | Labels each image and stores the labels as collaborative tags, so they can be searched and filtered in Files | `maxTags` (1–30, default 8), `recursive` |
| `docs:summarize` | Writes `<file>.summary.md` beside each document, for example `report.pdf.summary.md` (`text/*`, JSON, PDF and Office by default; PDFs and Office documents need the Claude API provider, Office documents also Nextcloud Office) | `style` (`brief` (default), `detailed`, `bullets`), `recursive`, `force`, `outputFolder`, `mimeTypes`, `maxBytesPerFile` (text files, default 1 MiB; PDFs up to 32 MB) |
| `docs:translate` | Writes `<file>.<language>.md` beside each document | `targetLanguage`, plus the options of `docs:summarize` except `style` |
| `docs:extract` | Extracts the fields you list into one table, `<tableName>.csv` (default `extracted.csv`), with a row per document, in the output folder or in each document's folder. A rerun updates the rows of documents that changed; changing the fields extracts every document again. A document whose answer does not fit the fields is reported as invalid and gets a row with no values and the reason in an `_error` column; it is tried again once the document or the fields change | `fields` (1–30 of `{name, type, description}`; type `string`, `number`, `integer`, `boolean` or `date`), `tableName`, plus the options of `docs:summarize` except `style` |
| `docs:ask` | Asks your question of each document and writes the answer to `<file>.<outputSuffix>.md`. Changing the question answers every document again | `prompt` (up to 4,000 characters), `outputSuffix` (lowercase letters, digits and hyphens, e.g. `deadlines`), plus the options of `docs:summarize` except `style` |
| `agent:run` | Runs a prompt, optionally with MCP tools, and keeps the answer as the run summary or writes it to one file | `tools` (allowlist of MCP tool names), `taskBudget` (tokens, at least 20,000) |

An `agent:run` coworker has a **prompt** instead of a source folder: its own text,
or one of the owner's saved prompts. It runs as the owner, and may call only the MCP
tools ticked in its allowlist. These are tools of the instance's MCP servers, the same
ones the chat uses. The executor refuses any other tool, even if the model asks for
it. With no tools ticked, the prompt runs without tools. Because nobody watches these
runs, allow only what the job needs, and prefer read-only tools. The run log lists
each tool call. With **Save the answer to** set, the answer replaces that file on
every run.

If your Anthropic organisation uses customer-managed encryption keys (CMEK), turn off
**Structured outputs for data extraction** on the Claude card before using
`docs:extract` with a Fable or Mythos model: Anthropic refuses structured outputs on
them there. Extraction then asks for JSON instead, and checks every answer as before.

The document tasks only redo a file when it changed since its result was written,
unless `force` is set, and never process a result that a document task wrote. A run handles up to 200
documents; the rest wait for the next run. `vision:classify` needs a `vision` provider.
On one that cannot see images, the run stops at the first image with one error,
instead of failing every image.

Each coworker can be paused, run immediately with **Run now**, and keeps a run
history with a summary of what it did. Open a run in the history to see its full
summary and its log: one entry per file or step, with its time, its level (info,
warning, error) and the file it is about. For your own runs, the file links to it
in Files. The log keeps a run's newest 500 entries. **Stop** in the run history cancels a run
that is still going. A running run ends at its next file, and a run waiting for a
batch has its batch cancelled. The run keeps what it already processed, and the
schedule is unchanged: pause or disable the coworker to skip future runs. The
**Coworkers** and **Coworker output**
Dashboard widgets show the latest results, and the [MCP cowork tools](../mcp/tools/apps/cowork.md)
manage coworkers from Claude.

How it runs:

- Coworkers run from Nextcloud's background jobs, so **cron must be running**
  (Settings → Administration → Basic settings → Background jobs → Cron). A due
  coworker starts on the first cron run after its scheduled time, so with the usual
  5-minute cron interval it can start up to five minutes late.
- On the Claude API, the document tasks submit their work through Anthropic's
  [Message Batches API](../dev/batch-processing.md) at half the price. The run then
  stays *pending* until the batch finishes, which is usually minutes and at most 24
  hours. Other providers process the files one by one within the run, at the normal
  price.
- Other apps can register coworkers and their own task types through the
  [Cowork management API](../cowork-api.md).

#### Triggers

Besides its schedule, a coworker can start when files in its source folder change,
or when another system calls its **trigger URL**. An administrator turns this on
under **Settings → Administration → AIquila → Prompts → Coworker triggers**. It is
off by default. Once on, it is open to everyone while both lists are empty, and
otherwise to the users listed and the members of the groups listed. Taking someone
off the list stops their triggers from firing; their coworkers stay as they are.

With triggers allowed, the coworker form offers:

- **Run on a schedule**: untick it for a coworker that should only run on triggers
  or by hand.
- **Run when files in the input folder are added or changed**: a file uploaded,
  changed, moved or copied into the source folder starts a run about a minute
  later, so an upload of many files is one run. Hidden files and upload chunks are
  ignored. The files the coworker writes itself never start it, and neither do
  files in its output folder. For a shared folder, the coworker's source folder has
  to be the shared folder or a folder inside it.
- **Trigger URL**: **Create trigger URL** shows a URL and a secret, once; only a
  hash of the secret is kept. Another system starts the coworker with
  `POST <url>` and the header `Authorization: Bearer <secret>`. The secret is never
  accepted in the URL itself. The answer is `202` with the time the run is due,
  `401` for a wrong secret (failed attempts are throttled), `409` while the
  coworker is paused or triggers are not allowed for it, and `429` over the limit.
  The request body is ignored: the run works on the coworker's own folder, so a
  caller cannot hand the model text or point it at other files. **Replace secret**
  invalidates the old one; **Remove trigger URL** turns it off.

A trigger never runs the coworker inside the upload or the call. It marks a run as
due, and the background job starts it, so cron has to be running. Triggers that
come in before the run starts are one run, a run already in progress is not
doubled, and a coworker starts at most 12 triggered runs an hour. The run history
shows what started each run: the schedule, a run by hand, a file change or the
trigger URL.

Every run that ends is announced as the Nextcloud event
`OCA\AIquila\Event\CoworkerRunFinishedEvent`. With the
[Webhook listeners](https://docs.nextcloud.com/server/latest/admin_manual/webhook_listeners/index.html)
app (`webhook_listeners`), an administrator can forward it to another system, such
as an orchestrator, with the coworker, the run's status, counts (`itemsTotal`,
`itemsProcessed` for the items that succeeded, `itemsFailed`, `itemsSkipped`), summary and error, and
what started it. A run in which every item failed ends as `error`, and one in which
some failed is a `success` whose error says how many. Runs end in a background job without a signed-in user, so
filter on `userId` in the event data rather than with the webhook's user filter.

A coworker trigger and a [Flow](#3-flow-process-files-automatically) rule do
different things. A Flow rule processes the one file that matched and writes its
answer next to it. A trigger starts a whole coworker, which works through its folder
with its own task, options and run history.

### 5. Talk bot

AIquila can take part in Nextcloud Talk conversations. Write `@AIquila` in a message,
or reply to one of its messages, and it answers in the conversation. The last 30
messages serve as context, so "@AIquila summarize what we decided" works. It works in
group conversations and one-to-one chats alike.

Talk only accepts bots set up by an administrator:

```bash
occ aiquila:talk-bot install      # register the bot with Talk
occ aiquila:talk-bot status
occ aiquila:talk-bot uninstall    # remove it and delete the stored messages
```

After installing, a moderator adds **AIquila** to a conversation under
**Conversation settings → Bots**. An administrator can also do it with
`occ talk:bot:list` and `occ talk:bot:setup <bot-id> <conversation-token>`.

How it works:

- It is a Talk *app bot*: Talk hands AIquila every message of the conversations the
  bot is enabled in, inside Nextcloud, with no webhook. AIquila keeps the last 30
  messages of each such conversation in its database, because Talk gives a bot no way
  to read history. Messages sent before the bot was added are not known to it.
- An addressed message gets a 👀 reaction straight away. The answer comes from a
  background job, so it arrives with the next cron run. For prompt answers, run a
  dedicated worker such as
  `occ background-job:worker 'OCA\AIquila\BackgroundJob\TalkBotReplyJob'`.
- The answer is generated on the asking user's AIquila provider, within the admin's
  access rules. Guests and federated users get the instance default.
- The model is told today's date in the asking user's time zone, so questions such as
  "what's due this week?" are answered against the server's clock. Guests and
  federated users get the server's default time zone.
- Replies are posted through Talk's bot API on this server, at its `overwrite.cli.url`.
  If the server cannot reach itself there (a reverse proxy only reachable from
  outside, a container port mapping), give the internal address:
  `occ aiquila:talk-bot install --base-url=http://localhost`. An empty `--base-url=`
  goes back to `overwrite.cli.url`.

Requires Talk on Nextcloud 33 or later.

### 6. Prompts, project templates and instructions

**How the system prompt is built.** Every AIquila chat turn sends a system prompt
assembled from up to four layers, in this order:

1. **Instance instructions**: set by an administrator for everyone
2. **Your default instructions**: from your personal settings
3. **The project's system prompt**: when the conversation belongs to a project
4. **The project's paths**: the files and folders attached to the project

Empty layers are left out. The order runs from the text shared by the most
requests to the most specific, so the shared start of the prompt can be served
from the provider's prompt cache (see [Prompt caching](../dev/prompt-caching.md)).
Layers are read on every turn, so a change applies to existing conversations
from their next message on.

**Instance instructions** (Settings → Administration → AIquila → Prompts) hold
what is true for everyone: organization, language, tone, policy. Users see them
read-only on their personal **Prompts** tab and cannot switch them off. The
administrator chooses where they apply:

| Surface | Default | What gets the instructions |
|---|---|---|
| AIquila chat | on | Every chat turn, as layer 1 |
| Talk bot | on | Put in front of the bot's own prompt, which stays |
| Coworkers | off | Sent as the system prompt of every coworker request |
| Assistant chat and Context Agent | off | Put in front of the `system_prompt` of the chat task types (`core:text2text:chat`, chat with tools, multimodal chat, audio chat) |

Coworkers and the Assistant expect a fixed output format, which is why they
start off. The one-shot Assistant tasks (proofread, summary, headline,
translate, …) never get the instructions.

Two placeholders are replaced in instance instructions, your default
instructions and project prompts: `{user}` with the user's display name and
`{locale}` with their locale (or language). For a Talk guest both are empty.
Today's date and time zone are already sent with every chat, so there is no
placeholder for them. Text that another app passes in, such as the Assistant's
own system prompt, is left as it is.

**Prompt library.** Reusable prompts are inserted with the **Insert a prompt**
button, next to the attachment button in the chat and next to **System prompt**
in the project editor. You manage your own under **Prompts**
in your personal settings. Administrators publish **organization prompts**
under the admin **Prompts** tab, which every user can insert but not change.

**Project templates.** Under **Projects**, **New from template…** creates a
project from a template: its title, description, system prompt and suggested
paths are copied. The new project is a copy, so later changes to the template
never reach it. **Save as template** in a project's menu turns one of your
projects into a personal template; administrators publish organization
templates from the admin **Prompts** tab.

**Coworker templates.** An administrator can offer a coworker's setup (task,
schedule, folders, provider, model and options) to everyone: **Publish as
template** on the coworker's row in **Cowork**. Users then find it under **Add a
coworker**, marked *Organization*, next to the built-in templates. Coworkers
made from it are copies. The admin **Prompts** tab lists these templates and
deletes them.

Every stored prompt, instruction and template system prompt is limited to
20,000 characters.

**Moving the library between instances.** `occ aiquila:library` exports and
imports everything above that belongs to the instance: instructions and where
they apply, organization prompts, project templates and coworker templates.
Users' own prompts and templates are not included.

```bash
occ aiquila:library export library.json
occ aiquila:library import library.json            # update by title, add the rest
occ aiquila:library import library.json --replace  # delete the instance entries first
occ aiquila:library import library.json --author=alice
```

Without a file name, `export` writes to stdout and `import` reads stdin. Import
updates prompts and project templates with the same title, coworker templates
with the same id, and adds the rest. `--author` sets the user recorded as
author of new entries (default `admin`). A file with an invalid entry is
rejected before anything is changed.

### 7. Public API

Other Nextcloud apps can programmatically use AIquila:

**Ask Claude:**
```http
POST /apps/aiquila/api/ask
Content-Type: application/json

{
  "prompt": "Your question here",
  "context": "Optional context to provide"
}
```

**Response:**
```json
{
  "response": "Claude's answer...",
  "model": "claude-sonnet-5",
  "usage": {
    "input_tokens": 15,
    "output_tokens": 120
  }
}
```

**Summarize Text:**
```http
POST /apps/aiquila/api/summarize
Content-Type: application/json

{
  "content": "Long text to summarize..."
}
```

**Response:**
```json
{
  "summary": "Concise summary...",
  "original_length": 5000,
  "summary_length": 150
}
```

See [internal-api.md](../internal-api.md) for complete API documentation.

### 8. When an account is deleted

Deleting a user removes what they owned in AIquila:

- their personal coworkers, with their run history. A run in progress is stopped
  first, and a pending batch is cancelled with the provider while the account's
  key still exists;
- their conversations, with messages and attachments, and their entries in Context
  Chat;
- their personal projects, prompts and project templates;
- their usage statistics and any provider access rule that names them.

What belongs to a team stays with it: team coworkers move to another member on their
next run (see [Team coworkers](../mcp/tools/apps/cowork.md#team-coworkers)), and team
projects keep working for the other members. Instance prompts and templates an admin
published stay too. Files sent to Anthropic's Files API expire through the daily
cleanup job.

## Verification

### Quick Tests

Start with **Settings → Administration → Overview**: AIquila's lines there should be
green or blue. If one isn't, [Setup checks](#setup-checks) says what it means.

1. **Chat Interface**:
   - Go to `/apps/aiquila`
   - Ask "What is Nextcloud?"
   - Verify you get a response

2. **Admin Test**:
   - Go to **Settings → Administration → AIquila**
   - Open the default provider's card and click **Test connection**
   - Should see the provider's reply inline

3. **Assistant Integration**:
   - Use Nextcloud Assistant anywhere in the UI
   - Select "AIquila" as the provider
   - Verify it responds to prompts

## Troubleshooting

### Setup checks

AIquila adds seven checks to **Settings → Administration → Overview**, the page to look at
first after installing or changing a provider. `occ setupchecks` runs the same checks
from the command line, together with Nextcloud's own. `occ aiquila:doctor` prints the
provider, Text editor and MCP server checks among its steps. To watch them from outside, use the JSON
endpoint or the metric on [Monitoring](../monitoring.md#health-checks).

The checks run without a user, so they see the instance settings, not anyone's personal
key. The two provider checks look only at the instance's default provider. A key left
over for a provider nobody uses doesn't turn them red.

| Check | What it tests | When it isn't green |
|---|---|---|
| **AIquila provider** | The default provider has what it needs to run: an API key, credentials or an endpoint. | **Red:** the default provider isn't configured. Fill in its card under **Settings → Administration → AIquila**, or choose another default provider there. `occ aiquila:configure --show --target-provider=<id>` lists the provider's fields. |
| **AIquila provider connectivity** | The default provider answers and offers the configured model. It's the same probe as the health light on the provider's card, cached for 30 seconds, so the two always agree. | **Info:** skipped because the provider isn't configured yet; fix **AIquila provider** first. **Orange:** the provider answers but doesn't offer the configured model (pick another on its card), or it's rate limiting. **Red:** the key is rejected, the server can't be reached, or the TLS handshake fails. The message says which; see [API Key Not Working](#api-key-not-working) and [Network/Connection Errors](#networkconnection-errors). |
| **AIquila PHP extensions** | `curl`, `json`, `mbstring` and `openssl` are loaded. | **Red:** names the missing extensions. Install them and restart the web server or PHP-FPM. |
| **AIquila streaming responses** | Nextcloud requests a short test stream from itself and times when the parts arrive. | **Orange:** a reverse proxy or a compression filter holds the response until it's complete, so chat replies appear all at once after a pause. Turn off response buffering in the proxy and exclude `text/event-stream` from compression; see [the downstream leg](../dev/streaming.md#the-downstream-leg--php-to-the-browser). **Info "Could not test streaming":** the instance can't reach its own URL (check `overwrite.cli.url`). That says nothing about buffering. |
| **AIquila in the Text editor** | Whether the Assistant app or AIquila's fallback serves the Text editor's Assistant menu ([In the Text editor](#in-the-text-editor)). | **Info:** Assistant isn't enabled, so AIquila serves the menu itself. Nothing is broken; install Assistant if you want its task history and notifications. |
| **AIquila MCP servers** | The state of the enabled [MCP servers](#7-connect-mcp-servers), as last recorded. | **Info:** no MCP server is set up or enabled, so the assistant works without tools. **Orange:** a server needs a sign-in or a new token, or answers with an error or without tools. **Red:** a server isn't running or can't be reached. See [MCP server status](../connectivity.md#mcp-server-status). |
| **Hetzner Inference model** | The instance's Hetzner Inference token works and Hetzner still serves the configured model. Green when no Hetzner token is set. Unlike the provider checks, this runs whether or not Hetzner is the default provider. | **Orange:** the token is rejected, Hetzner can't be reached, or the model has been retired. Enter a new token or pick another model on the Hetzner card; see [Model shutdowns](../dev/hetzner-provider.md#model-shutdowns). |

### Common Issues

#### "Class does not exist" Errors

**Problem:** PHP can't find AIquila classes

**Solutions:**
```bash
# 1. Install Composer dependencies
cd /path/to/nextcloud/custom_apps/aiquila
composer install

# 2. Check vendor directory exists
ls -la vendor/

# 3. Verify autoloader was created
ls -la vendor/autoload.php

# 4. Fix file permissions
chmod 644 lib/**/*.php
find lib -type f -exec chmod 644 {} \;
```

#### JavaScript Not Loading

**Problem:** Page loads but interface doesn't appear

**Solutions:**
```bash
# 1. Build the frontend
cd /path/to/nextcloud/custom_apps/aiquila
npm run build

# 2. Verify build output
ls -la js/aiquila-main.js

# 3. Check browser console for errors
# Open developer tools (F12) and check Console tab

# 4. Fix JS file permissions
chmod 644 js/*.js
```

#### API Key Not Working

**Problem:** "Invalid API key" or authentication errors. The provider's health light is
red and the log line gives the reason `unauthorized`.

These steps work for every provider. Start with the provider the error came from: the
instance default, a user's own choice, or the provider a conversation is pinned to.

1. Open the provider's card in **Settings → Administration → AIquila** and click
   **Test connection**. The reply, or the provider's error, appears inline.
2. Find the log line behind the light. It carries the provider id and a `reason` field.
   A red light logs at warning level; an orange one logs at info, which is only written
   with `loglevel` 1 or lower in `config/config.php`:
   ```bash
   grep 'AIquila: provider status' /path/to/nextcloud/data/nextcloud.log
   ```
3. Check the key in the provider's own console. Copy it again in full, without spaces or
   a trailing newline, and save the card.
4. If the error only reaches some users, check their personal key under
   **Settings → Personal → AIquila**. It replaces the instance key for that provider.
   `occ aiquila:test --user <uid>` sends a test prompt with exactly what that user's chat
   would use.

The cloud cards (Bedrock, Vertex AI, Foundry, Claude Platform on AWS and Claude on
Google Cloud) authenticate with the platform's own credentials, not one key; see
[Authentication](../dev/cloud-providers.md#authentication). For Hetzner Inference, see
[Inference Tokens](../dev/hetzner-provider.md#inference-tokens).

#### Network/Connection Errors

**Problem:** "Failed to connect" or timeout errors. The provider's health light is red
and the log line gives the reason `unreachable` or `tls`.

1. Click **Test connection** on the provider's card and read the log line, as in
   [API Key Not Working](#api-key-not-working).
2. Check that the Nextcloud server can reach the provider's host over HTTPS:

   | Provider | Host |
   |---|---|
   | Claude (Anthropic) | `api.anthropic.com` |
   | Mistral | `api.mistral.ai` |
   | DeepSeek | `api.deepseek.com` |
   | Hetzner Inference | `inference.hetzner.com` |
   | Local model | the endpoint URL on its card |
   | Cloud platforms | the platform's regional endpoint; see [Endpoint validation](../dev/cloud-providers.md#endpoint-validation) |

   ```bash
   curl -I https://api.mistral.ai     # use your provider's host
   ```
   Run it on the server, as the web server user, not on your own machine. Any HTTP
   status means the host is reachable. A cURL error means the request never got there.
3. Check that firewall rules allow outbound HTTPS.
4. Behind an outbound proxy: the Mistral, DeepSeek, Hetzner and Local model cards use
   Nextcloud's HTTP client, which follows the `proxy` and `noproxy` settings in
   `config/config.php`. The Claude cards use the Anthropic SDK's own HTTP client, which
   doesn't read those settings.
5. A `tls` reason means the server was reached but its certificate was refused. For a
   local endpoint with a private CA, see [TLS and mTLS](../dev/local-provider.md#tls-and-mtls);
   otherwise `occ security:certificates:import` adds a CA for every outbound request.
6. For timeouts, raise **Request timeout** under **Advanced** on the provider's card
   (default: 600s on the Claude cards, 300s on the local endpoint, 30s on the others). Each
   Claude card has its own value; the other hosted providers share one. On a Claude card a
   request that reaches the limit is not sent again. A streamed answer may take longer than
   the limit, which then covers only the wait until the stream opens; the app gives up on a
   stream that sends nothing for five minutes. Requests with more than 16384 max output
   tokens are always streamed.

#### Permission Errors

**Problem:** "Permission denied" when reading files

**Solution:**
```bash
# Fix all permissions at once
cd /path/to/nextcloud/custom_apps/aiquila
find . -type f -exec chmod 644 {} \;
find . -type d -exec chmod 755 {} \;

# Verify web server can read files
sudo -u www-data cat lib/AppInfo/Application.php
```

### Advanced Debugging

**Enable debug mode in Nextcloud:**

Edit `config/config.php`:
```php
'debug' => true,
'loglevel' => 0,
```

**Check Nextcloud logs:**
```bash
tail -f /path/to/nextcloud/data/nextcloud.log | grep -i aiquila
```

**Send a test prompt from the command line:**
```bash
occ aiquila:test                       # the instance default provider
occ aiquila:test --provider mistral    # a specific provider
occ aiquila:test --user <uid>          # what that user's chat would use
```
It goes through the same provider code as a chat, with the configured key and model, and
prints each step. More options are in the [Internal API Guide](../internal-api.md).

## Resources

Need help? Check out these resources:

- 📦 [GitHub Repository](https://github.com/elgorro/aiquila)
- 📖 [Documentation](https://github.com/elgorro/aiquila/tree/main/docs)
- 🐛 [Report Issues](https://github.com/elgorro/aiquila/issues)
- 💬 [Discussions](https://github.com/elgorro/aiquila/discussions)

## Next Steps

- [MCP Server Setup](../mcp/setup.md) - Connect MCP clients to your Nextcloud
- [Internal API Guide](../internal-api.md) - Integrate AIquila into your own apps
- [Docker Development](../dev/docker-setup.md) - Set up complete development environment

## Getting Help

If you're still having issues:

1. Search existing [issues](https://github.com/elgorro/aiquila/issues)
2. Ask in [discussions](https://github.com/elgorro/aiquila/discussions)
3. Open a new issue with:
   - Nextcloud version (`Settings → Administration → Overview`)
   - PHP version (`php -v`)
   - Node.js version (`node -v`)
   - Complete error messages from logs
   - Steps to reproduce the problem
