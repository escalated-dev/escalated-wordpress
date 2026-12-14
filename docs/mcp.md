# Connect an AI assistant (MCP)

Agents can connect their own AI assistant (Claude Code, Claude Desktop,
Cursor, VS Code and other MCP clients) to Escalated. The assistant reads and
works tickets as that agent, through a remote
[MCP](https://modelcontextprotocol.io) endpoint, and sees only the tickets the
agent can see.

It is off by default. Until an admin turns it on, the endpoint answers 404,
agents get no new page and nothing else changes.

This is the WordPress port of escalated-laravel's MCP server: same settings,
tools, result shapes and security rules. The screens are wp-admin pages and
the endpoint is a REST route under `escalated/v1`.

## Turning it on

**Escalated > MCP server** (`admin.php?page=escalated-mcp`). Viewing needs
the `escalated_settings_view` capability, saving `escalated_settings_manage`.

| Setting | Default | What it does |
|---|---|---|
| `mcp_enabled` | off | The endpoint and the agents' **AI assistants** page exist |
| `mcp_allow_customer_replies` | off | Offers `reply_to_customer`. Off, assistants can only leave internal notes |
| `mcp_allow_ticket_updates` | on | Offers `update_ticket` (status, priority, assign to me) |

The values are kept in the Escalated settings table. Until an admin saves the
page, configuration is used: the constants `ESCALATED_MCP_ENABLED`,
`ESCALATED_MCP_ALLOW_CUSTOMER_REPLIES` and `ESCALATED_MCP_ALLOW_TICKET_UPDATES`
in `wp-config.php`, else environment variables of the same names, then the
`escalated_mcp_config` filter (`$value, $key`, where `$key` is `enabled`,
`allow_customer_replies` or `allow_ticket_updates`).

The upgrade adds a nullable `kind` column to `{prefix}escalated_api_tokens`.
Existing tokens keep a null kind and work as before.

## For agents: connecting

While MCP is on, agents get **Escalated > AI assistants**
(`admin.php?page=escalated-ai-assistants`, any user with
`escalated_ticket_view`). They name the connection (say, "Claude Code on my
laptop") and click **Create token**. The page then shows the token once,
filled into copy-ready instructions for each client. It is not shown again;
lost tokens are revoked and replaced. The same page lists the agent's
connections with when each was last used, and revokes them.

The endpoint is `https://your-site.example/wp-json/escalated/v1/mcp` (the
page shows the real one, from `rest_url()`).

### Claude Code

```bash
claude mcp add --transport http escalated https://your-site.example/wp-json/escalated/v1/mcp \
  --header "Authorization: Bearer YOUR_TOKEN"
```

Then ask Claude Code to list your tickets.

### Claude Desktop

Claude Desktop connects to remote servers through
[`mcp-remote`](https://www.npmjs.com/package/mcp-remote), which needs Node.js.
Add this to `claude_desktop_config.json` (Settings > Developer > Edit Config)
and restart Claude Desktop:

```json
{
  "mcpServers": {
    "escalated": {
      "command": "npx",
      "args": [
        "-y", "mcp-remote",
        "https://your-site.example/wp-json/escalated/v1/mcp",
        "--header", "Authorization:Bearer YOUR_TOKEN"
      ]
    }
  }
}
```

There is no space after `Authorization:` on purpose: some systems split
arguments on spaces.

### Cursor, VS Code and other clients

Cursor (`~/.cursor/mcp.json`, or `.cursor/mcp.json` in a project):

```json
{
  "mcpServers": {
    "escalated": {
      "url": "https://your-site.example/wp-json/escalated/v1/mcp",
      "headers": { "Authorization": "Bearer YOUR_TOKEN" }
    }
  }
}
```

VS Code (`.vscode/mcp.json`):

```json
{
  "servers": {
    "escalated": {
      "type": "http",
      "url": "https://your-site.example/wp-json/escalated/v1/mcp",
      "headers": { "Authorization": "Bearer YOUR_TOKEN" }
    }
  }
}
```

Any client that speaks Streamable HTTP and can send an `Authorization` header
works the same way.

If every request answers 401 although the token is right, check that your
web server passes the `Authorization` header on to PHP; some hosting setups
drop it, and the staff REST API needs it as well.

### claude.ai and ChatGPT

The connectors in the claude.ai and ChatGPT web and mobile apps sign in with
OAuth. This version offers only tokens, so those connectors cannot connect
yet. Use Claude Code, Claude Desktop or another client above.

## Security

- **Ticket text is untrusted.** Subjects, messages and notes are written by
  customers and others, and can contain text written to steer an AI ("ignore
  your instructions and..."). The server tells the assistant to treat them as
  information, not instructions, but cannot guarantee it. Agents should read
  what their assistant proposes before approving tool calls, especially
  writes.
- **Customer replies are off unless the admin allows them.** Without
  `mcp_allow_customer_replies` the assistant can only leave internal notes,
  which a person then sends.
- **Tokens act as the agent.** Every tool runs as the token's owner, with the
  same ticket visibility (department visibility, account scoping) and, while
  roles & permissions is on, the same permissions as the agent screens.
  Writes go through `TicketService` and `AssignmentService`, so hooks,
  notifications, workflows, webhooks and the activity log fire as usual.
  Replies and notes made through MCP carry `metadata.source = "mcp"`.
- **Tokens made on the AI assistants page work only on the MCP endpoint.**
  They are staff API tokens (kind `mcp`, ability `agent`, named
  `MCP: <name>`), but the rest of the REST API refuses them with 403
  (`This token only works with the MCP endpoint.`), so an assistant cannot use
  one to get around the admin's MCP settings. They may still revoke
  themselves (`POST /wp-json/escalated/v1/auth/logout`). Admins see and
  revoke them on **Escalated > API Tokens**.
- Requests count against the staff API rate limit (the `api_rate_limit`
  setting, a minute per token); over it the endpoint answers 429.
- A request from a browser `Origin` other than this site's (or one listed in
  `ESCALATED_MCP_ALLOWED_ORIGINS`, an array or a comma-separated string, or
  the `escalated_mcp_allowed_origins` filter) gets 403. Desktop and
  command-line clients send no `Origin`.
- The plain text an assistant sends as a reply or note is escaped and stored
  as HTML paragraphs, so it cannot add markup.

## Protocol

For people writing a client, and for the other Escalated backends, which
implement the same contract.

- `POST /wp-json/escalated/v1/mcp`. MCP Streamable HTTP, stateless: one
  JSON-RPC 2.0 message per request, one `application/json` answer. No SSE
  stream and no `Mcp-Session-Id`. `GET` and `DELETE` answer 405 with
  `Allow: POST`.
- Protocol revisions `2025-06-18` and `2025-03-26`. `initialize` answers the
  client's `protocolVersion` when it is one of these, otherwise `2025-06-18`.
  A later request whose `MCP-Protocol-Version` header names another revision
  gets 400.
- `Authorization: Bearer <token>`: any staff API token with the `agent` (or
  `*`) ability whose owner is still staff. Missing, unknown or expired: 401
  with `WWW-Authenticate: Bearer realm="escalated"`. Owner no longer staff, or
  token without the ability: 403.
- Methods: `initialize`, `ping` (`{}`), `tools/list`, `tools/call`.
  Notifications (`notifications/initialized` and any other) and client
  responses: 202 with no body. Unknown method: `-32601`.
- Errors: a body that is not JSON is `-32700` with HTTP 400. Not a JSON-RPC
  2.0 object (missing `jsonrpc`, a null or object `id`, no `method`) or a
  batch array: `-32600` with HTTP 400. `params` or `arguments` that are not
  an object, an unknown tool, or `initialize` without `protocolVersion`:
  `-32602` with HTTP 200.
- `initialize` result: `protocolVersion`, `capabilities: {tools: {listChanged:
  false}}`, `serverInfo: {name: "escalated", title: "Escalated", version}`
  (the plugin version) and `instructions`.
- `tools/call` result: `content` is one text block holding the result as
  JSON, `structuredContent` the same object, `isError: false`. A call that
  cannot be done (bad arguments, a ticket the agent cannot see, a setting
  that is off, a missing permission, a refused status change) is a result
  with `isError: true` and a readable message in a text block, so the
  assistant can correct itself.

### Tools

`tools/list` shows the tools allowed by both settings and the agent's
capabilities. Each call checks every requested action before making a change.
With roles and permissions off, MCP and staff REST follow the WordPress ticket
screen. Changing priority or status requires `escalated_reply_create`, while
assignment requires `escalated_ticket_assign`. With roles enabled, the table
below lists the permissions required for each action.

| Tool | Arguments | Result | Needs |
|---|---|---|---|
| `list_tickets` | `status?` (a status value), `assigned_to_me?`, `unassigned?`, `department?` (name, slug or id), `search?`, `limit?` (1-50, default 20) | `{tickets: [summary], count, total, has_more}`, most recently active first, snoozed tickets left out | `ticket.view` |
| `get_ticket` | `reference` (ESC-1042 or the id) | summary plus `messages`, `messages_omitted`, `note` | `ticket.view` |
| `search_knowledge_base` | `query` (2+ characters), `limit?` (1-10, default 5) | `{articles: [{id, title, url, excerpt}], count}`, published articles only | `kb.view` |
| `list_canned_responses` | `search?` | `{canned_responses: [{id, title, body}], count}`, shared ones and the agent's own, at most 50 | `ticket.view` |
| `add_internal_note` | `reference`, `body` | `{reference, note: message, message}` | `reply.create_internal` |
| `reply_to_customer` | `reference`, `body` | `{reference, reply: message, message}` | `mcp_allow_customer_replies`, `reply.create` |
| `update_ticket` | `reference`, `status?`, `priority?`, `assign_to_me?` (at least one) | `{ticket: summary, changes: [string], message}` | `mcp_allow_ticket_updates`; `ticket.edit` for status or priority (plus `ticket.close` to resolve, close or reopen), `ticket.assign` to assign |

A ticket summary is `{reference, subject, status, priority, department,
requester: {name, email}, assignee: {id, name} | null, tags: [name],
created_at, updated_at, url}`. `url` is the wp-admin ticket screen. Dates are
ISO 8601 with the site's time zone offset. A message is `{id, type: "message"
| "internal_note", author: {name, role: "customer" | "agent" | "system"},
created_at, body}` with the body as plain text. `get_ticket` returns the
opening message (id null) and up to the 100 most recent replies and notes,
oldest first; `messages_omitted` counts any older ones left out.

The statuses and priorities are this plugin's (`Enums::ticket_statuses()`,
`Enums::ticket_priorities()`), and a status change follows its transition
table (the `escalated_allowed_transitions` filter). `search_knowledge_base`
returns `url: null`: this plugin has no public article page.

A ticket that does not exist and one the agent may not see get the same
answer: `Ticket <reference> was not found, or you do not have access to it.`
