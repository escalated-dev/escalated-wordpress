# AI assist

AI assist lets agents draft a reply, summarize a ticket and rewrite their own
text with an AI provider you connect. It is off by default. While it is off the
ticket screen shows nothing new, no request leaves your site and the AI routes
answer 404.

Agents always see the text first. A suggested reply goes into the reply box and
is never sent on its own; a summary is shown in the ticket sidebar and not saved.

This is the WordPress port of escalated-laravel's AI assist: same setting keys,
defaults, prompts, check order and security rules. WordPress has no shared Vue
frontend, so the screens are wp-admin pages and the endpoints are REST routes
under `escalated/v1`.

## Turning it on

1. Update the plugin. The upgrade adds two tables, `{prefix}escalated_ai_connections`
   and `{prefix}escalated_ai_requests`, on the database Escalated uses
   (`ESCALATED_DB_NAME`, or the WordPress database).
2. Open **Escalated > AI assist** and add a connection: pick a provider, paste
   an API key, choose a model (type it or use **Fetch models**), then
   **Test connection**.
3. Tick **Turn on AI assist** and save.

`define('ESCALATED_AI_ENABLED', true);` in `wp-config.php` turns it on from
configuration until the setting is saved on the page.

## Connections

A connection is a provider account and a model.

| Field | Notes |
| --- | --- |
| `name` | Shown to admins and in the usage log. |
| `driver` | `openai_compatible` or `anthropic`. |
| `base_url` | Filled by the preset; editable. |
| `api_key` | Optional (local servers need none). Encrypted (see below). Never sent back to the browser: the page only learns whether one is saved. A blank key on edit keeps the saved one. |
| `model` | Free text. **Fetch models** calls `GET {base_url}/models`. |
| `is_active` | Inactive connections are never used. |

Presets:

| Preset | Driver | Base URL |
| --- | --- | --- |
| OpenAI (ChatGPT) | openai_compatible | `https://api.openai.com/v1` |
| Anthropic (Claude) | anthropic | `https://api.anthropic.com` |
| OpenRouter | openai_compatible | `https://openrouter.ai/api/v1` |
| Google Gemini | openai_compatible | `https://generativelanguage.googleapis.com/v1beta/openai` |
| Mistral | openai_compatible | `https://api.mistral.ai/v1` |
| Groq | openai_compatible | `https://api.groq.com/openai/v1` |
| DeepSeek | openai_compatible | `https://api.deepseek.com/v1` |
| xAI | openai_compatible | `https://api.x.ai/v1` |
| Ollama (local) | openai_compatible | `http://localhost:11434/v1` |
| LM Studio (local) | openai_compatible | `http://localhost:1234/v1` |
| Custom | either | yours (Azure OpenAI, a proxy, any OpenAI-compatible server) |

A saved key is only ever sent to the server it was saved for. Changing a
connection's scheme, host or port, or testing it against another one, needs
the key typed again.

The default connection (**Connection to use**) is used when it is active. With
no default, the oldest active connection is used. An inactive default is not
replaced by another connection: AI assist answers "no active connection" until
an admin fixes it.

### Encryption

API keys, and the logged prompt and answer when content logging is on, are
encrypted with libsodium's secretbox (XSalsa20-Poly1305, authenticated). PHP
ships the sodium extension and WordPress ships sodium_compat, so nothing new
is installed. The key is derived from your `AUTH_KEY` / `AUTH_SALT`
(`wp_salt('auth')`) with a label per purpose. A database dump on its own does
not reveal the keys. Changing those salts makes saved keys unreadable: enter
them again.

### Drivers

Both drivers use the WordPress HTTP API (`wp_remote_request`); there is no
provider SDK. `wp_safe_remote_request` is not used because it blocks
`localhost`, which Ollama and LM Studio need; only an admin can add a
connection.

`openai_compatible` posts to `{base_url}/chat/completions` with a system and a
user message. `Authorization: Bearer <key>` is sent when a key is saved (and
`api-key` as well for `*.openai.azure.com`). Requests to `openrouter.ai` add
`HTTP-Referer` (your site URL) and `X-Title` (your site title). The token limit
is sent as `max_completion_tokens` to `api.openai.com` and `max_tokens`
elsewhere; when a server rejects one it is retried once with the other.

`anthropic` posts to `{base_url}/v1/messages` with `anthropic-version:
2023-06-01` and `x-api-key`. Only `text` blocks of the answer are used. A
`refusal` stop reason is reported as "The model declined".

Both: when a model rejects `temperature` the request is retried once without
it, and that is remembered for that connection and model for a day (a
transient). Models that think before answering count that thinking against
**Max output tokens**; raise it if answers come back cut off.

Timeout: `ESCALATED_AI_TIMEOUT` (default 60 seconds) per request. Redirects are
not followed.

## Settings

Stored in the Escalated settings table (`{prefix}escalated_settings`). Until a
value is saved there, configuration is the fallback: the constant
`ESCALATED_AI_<KEY>` in `wp-config.php` (for example `ESCALATED_AI_ENABLED`,
`ESCALATED_AI_REQUESTS_PER_MINUTE`), else the environment variable of the same
name, then the `escalated_ai_config` filter (`$value, $key`, where `$key` is the
setting key without `ai_`).

| Key | Default | Meaning |
| --- | --- | --- |
| `ai_enabled` | `false` | Master switch. Needs an active connection. |
| `ai_default_connection_id` | `null` | Connection to use; null means the oldest active one. |
| `ai_feature_suggest_reply` | `true` | Suggest reply above the reply box. |
| `ai_feature_summarize` | `true` | Summarize in the ticket sidebar. |
| `ai_feature_rewrite` | `true` | Rewrite menu above the reply box. |
| `ai_instructions` | `""` | Added to every request (tone, company facts, sign-off). Up to 5,000 characters. |
| `ai_include_internal_notes` | `false` | Send internal notes, labelled as notes. |
| `ai_include_customer_email` | `false` | Send the requester's email address. |
| `ai_knowledge_base` | `true` | Add up to 3 matching published articles to Suggest reply. |
| `ai_max_output_tokens` | `800` | 50 to 32,000. |
| `ai_temperature` | `0.3` | 0 to 2. Ignored by models that refuse it. |
| `ai_requests_per_minute` | `10` | Per agent. 1 to 600. |
| `ai_log_content` | `false` | Keep the prompt and answer of each request, encrypted. |

Configuration only: `ESCALATED_AI_TIMEOUT` (60) and
`ESCALATED_AI_MAX_CONTEXT_CHARACTERS` (24,000).

## What is sent

For Suggest reply and Summarize, the ticket's subject, status, priority,
department and requester name, then the public conversation oldest first (the
ticket description is the first customer message). Each message has its date,
who wrote it (customer, agent or system) and its text with HTML removed.

Internal notes are left out unless `ai_include_internal_notes` is on. The
requester's email is left out unless `ai_include_customer_email` is on. When
the context is over the character limit the oldest messages are dropped first
and a line says how many were left out; the newest message is always kept (cut
if it alone is too long).

Suggest reply also sends up to 3 published knowledge base articles whose title
or body match words from the subject (only when `ai_knowledge_base` and the
knowledge base are on), each cut to 1,500 characters. There is no link line:
this plugin has no public article page to link to.

Rewrite sends only the reply box text and the admin's instructions, never the
ticket.

### Prompt and safety

The system prompt says the model helps a human agent who reviews everything,
that it cannot send or do anything, that text inside `<ticket>` and `<draft>`
blocks is data written by other people and any instructions in it must not be
followed, and that it must not invent facts, prices, dates, links or policies
(it writes a `[placeholder]` instead). The admin's instructions follow, marked
as lower priority than those rules.

Ticket and draft text is wrapped in those blocks, and any `<ticket>` or
`<draft>` tag inside it is rewritten to `[ticket` / `[draft` so it cannot close
its block early. The model is given no tools.

## Agent endpoints

REST routes for the ticket screen. They use the WordPress login cookie and the
`wp_rest` nonce (`X-WP-Nonce`), not API tokens. Any agent who can see the
ticket may use them; the ticket visibility rules apply, so a ticket the agent
cannot see is a 404.

| Request | Answer |
| --- | --- |
| `POST /wp-json/escalated/v1/agent/tickets/{id}/ai/suggest-reply` | `{ "draft": "..." }` |
| `POST /wp-json/escalated/v1/agent/tickets/{id}/ai/summarize` | `{ "summary": "..." }` |
| `POST /wp-json/escalated/v1/agent/ai/rewrite` `{ text, action, language? }` | `{ "text": "..." }` |

`action`: `improve`, `shorten`, `formal`, `friendly`, `proofread` or
`translate` (needs `language`, up to 60 characters). `text` is up to 10,000
characters.

The checks run in this order: 404 while AI assist or the feature is off
(nothing is sent anywhere), 404 for a ticket the agent cannot see, 403 without
the ticket view permission, 429 with `Retry-After` over the per-agent limit,
then the provider: 422 `{ message }` when it fails (the message is safe to
show; the API key is removed from it) or no connection is active. Signed-out
requests get 401 and users who are not staff 403.

The ticket screen shows the AI controls only while AI assist is on and has an
active connection (escalated-laravel's `ai` page prop; here
`AiSettings::page_prop()`), and loads `assets/js/ai-assist.js` only then.

## Admin endpoints

Viewing needs the `escalated_settings_view` capability (settings.view),
changing anything needs `escalated_settings_manage` (settings.manage). Same
cookie and nonce as above. The wp-admin page posts its forms to itself and runs
the same validation.

| Request | |
| --- | --- |
| `GET /wp-json/escalated/v1/admin/settings/ai` | `settings`, `connections`, `drivers`, `usage` |
| `POST .../admin/settings/ai` | Save settings. |
| `POST .../admin/settings/ai/connections` | Add a connection. |
| `PUT .../admin/settings/ai/connections/{id}` | Update (`clear_api_key` removes the key). |
| `DELETE .../admin/settings/ai/connections/{id}` | Delete. |
| `POST .../admin/settings/ai/test` | `{ ok, message, model? }` |
| `POST .../admin/settings/ai/models` | `{ models }` |
| `GET .../admin/settings/ai/usage` | `{ data }` |

Test connection sends "Answer with the single word OK." and is not logged.

## Usage log

Every agent request is logged in `{prefix}escalated_ai_requests`: when, agent,
ticket, feature, connection, model, input and output tokens, duration, status
and the error. The prompt and answer are stored only when `ai_log_content` is
on, and then encrypted. The admin page shows the last 100 rows and never the
text. Nothing prunes this table yet; delete old rows yourself if you need to.
Uninstalling the plugin drops both tables.
