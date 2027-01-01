=== Escalated - Helpdesk & Ticketing System ===
Contributors: escalated
Tags: helpdesk, support, tickets, customer support, SLA, ticketing system
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 1.6.20
License: MIT
License URI: https://opensource.org/licenses/MIT

A full-featured helpdesk and ticketing system for WordPress with multi-role support, SLA tracking, escalation rules, inbound email, macros, and REST API.

== Description ==

Escalated is a comprehensive helpdesk and support ticket system that runs entirely within WordPress. It provides everything you need to manage customer support requests from a single dashboard.

**Key Features:**

* **Ticket Management** - Create, assign, track, and resolve support tickets with full conversation threading.
* **Multi-Role Support** - Built-in Escalated Admin and Escalated Agent roles with granular capabilities. Integrates with WordPress administrators.
* **Departments** - Organize tickets by department and assign agents to specific departments for round-robin or manual assignment.
* **SLA Policies** - Define service level agreements with first-response and resolution targets per priority. Supports both calendar and business hours.
* **Escalation Rules** - Automatically escalate tickets based on conditions like SLA breach, time without response, or priority level.
* **Customer Portal** - Frontend shortcode-based portal where customers can create tickets, view conversations, and rate support.
* **Guest Tickets** - Allow unauthenticated users to submit and track tickets via secure guest tokens.
* **Inbound Email** - Receive and process emails into tickets and replies via Mailgun, Postmark, or Amazon SES webhooks.
* **Macros** - Define reusable actions (status changes, assignments, replies) and apply them to tickets in one click.
* **Canned Responses** - Save common reply templates for quick insertion by agents.
* **Tags** - Categorize tickets with color-coded tags for easy filtering.
* **Activity Timeline** - Full audit log of every action taken on a ticket.
* **Satisfaction Ratings** - Collect star ratings and feedback from customers after ticket resolution.
* **REST API** - Full-featured REST API with Bearer token authentication, rate limiting, and granular ability scoping.
* **Attachments** - Secure file uploads on tickets and replies with blocked extension validation.
* **Automated Cleanup** - Auto-close stale resolved tickets and purge old activity logs on configurable schedules.

**Shortcodes:**

* `[escalated_tickets]` - The signed-in customer's ticket list.
* `[escalated_create_ticket]` - The new ticket form for signed-in customers.
* `[escalated_view_ticket]` - One ticket and its conversation, chosen by the `?ticket=` reference in the URL (guests open it with their `?guest_token=` link).
* `[escalated_guest_create]` - The ticket form for guests without an account.

== Installation ==

1. Upload the `escalated` folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Navigate to **Escalated** in the admin sidebar to configure departments, SLA policies, and settings.
4. Create customer pages with the `[escalated_tickets]`, `[escalated_create_ticket]` and `[escalated_view_ticket]` shortcodes.
5. Optionally create a page with `[escalated_guest_create]` for guest ticket submission.

== Frequently Asked Questions ==

= What PHP version is required? =

Escalated requires PHP 8.1 or later.

= What WordPress version is required? =

Escalated requires WordPress 6.0 or later.

= Can guests submit tickets without an account? =

Yes. Enable guest tickets in the Escalated settings and use the `[escalated_guest_create]` shortcode. Guests receive a unique link to track and reply to their tickets.

= How does SLA tracking work? =

Create SLA policies with first-response and resolution targets per priority level. When a policy is attached to a ticket, due dates are calculated automatically. The plugin checks for breaches every minute via WP-Cron and fires actions you can hook into for notifications.

= Can I use the REST API? =

Yes. Generate API tokens from the Escalated admin panel. Authenticate requests using a Bearer token in the Authorization header. The API supports ticket CRUD, replies, notes, status/priority changes, tag management, macros, and more.

= How do I set up inbound email? =

Configure your email provider (Mailgun, Postmark, or Amazon SES) in the Escalated settings. Point the provider's webhook URL to your site's webhook endpoint. Incoming emails will automatically create new tickets or be appended as replies to existing ones. A reply is accepted only from the ticket's requester and is posted as that requester; mail from anyone else opens a new ticket. Set an inbound secret so replies are matched by the signed Reply-To address rather than guessable Message-IDs or subject references.

= Can agents answer a ticket by replying to the notification email? =

Yes, if an admin turns on **Agent replies by email** (off by default) under **Escalated > Settings > Replies by email**. It needs inbound email and an inbound secret. Staff notifications then carry a Reply-To address signed for that agent, and the reply posts on the ticket as them, or as an internal note when it starts with `#note`. The reply is checked against the agent's account email, their access to the ticket and sender authentication before it posts; otherwise the agent gets a short notice saying why. See docs/agent-email-replies.md.

= Can agents use an AI assistant with Escalated? =

Yes, if an admin turns on the MCP server (off by default) under **Escalated > MCP server**. Each agent then makes a token under **Escalated > AI assistants** and adds it to an MCP client such as Claude Code, Claude Desktop, Cursor or VS Code. The assistant sees only the tickets the agent can see, and by default can leave internal notes but not reply to customers. Escalated sends nothing anywhere: the assistant calls your site.

= Can I customize the frontend portal styles? =

Yes. The frontend styles use CSS custom properties (variables). Override the `--escalated-primary`, `--escalated-success`, and other variables in your theme's CSS to match your branding.

= How do escalation rules work? =

Escalation rules run on a schedule and evaluate conditions against open tickets. When conditions are met (e.g., SLA breached, no response in X hours), the configured actions are applied (e.g., change priority, reassign, notify).

= Can agents have private discussions on a ticket? =

Yes. Internal notes are visible only to agents and admins. They are never shown on the customer portal or to guest users.

= Does Escalated use AI? =

Only if you turn it on. AI assist (off by default) lets agents draft a reply, summarize a ticket and rewrite their own text with an AI provider you connect under **Escalated > AI assist**. Agents see the text before anything is sent. See the External services section below.

== External services ==

Escalated sends nothing to an AI provider unless an administrator turns on AI assist (off by default) and adds a connection under **Escalated > AI assist**. Then, when an agent clicks Suggest reply, Summarize or Rewrite, the ticket's subject, status, priority, department, requester name and conversation (or, for Rewrite, only the agent's draft) are sent to the provider the administrator chose, with the administrator's API key. Internal notes and the requester's email address are sent only if the administrator allows it. The administrator picks the provider, so its own terms of use and privacy policy apply: OpenAI, Anthropic, OpenRouter, Google Gemini, Mistral, Groq, DeepSeek, xAI, or any other OpenAI-compatible server the administrator enters, including servers on your own network (Ollama, LM Studio). Nothing is sent to Escalated.

== Screenshots ==

1. Admin dashboard with ticket stats overview.
2. Ticket list with filtering and bulk actions.
3. Ticket detail view with conversation thread and sidebar.
4. SLA policy configuration.
5. Customer portal ticket list.
6. Customer portal ticket view with reply form.

== Changelog ==

= 1.6.20 =
* Security: the Amazon SES webhook accepts only the three message types Amazon SNS sends.

= 1.6.19 =
* Security: changing the email address in the mobile API needs the current password.
* Security: mobile sign-in asks staff for their two-factor code and is limited to five tries a minute.
* Security: tickets and chats go only to staff who can see them, and API tokens only to staff.
* Security: a SAML sign-in finishes only in the browser that started it.
* Security: closing a ticket through the API needs the permission for it, however the status is written.
* Security: links in newsletters are signed.
* Fixed: two agents can no longer accept the same chat, and overlapping newsletter runs no longer mail the same person twice.
* Upgrading: mobile apps must send the current password and two-factor codes. See CHANGELOG.md.

= 1.6.18 =
* Security: the chat widget keeps only known-safe HTML in replies and articles.
* Security: turning two-factor off and replacing recovery codes need a code. Two-factor attempts are limited to five a minute.
* Security: updated the bundled phpseclib and Guzzle.
* Fixed: end live chats that no agent answers and compare chat idle times in the site timezone.
* Fixed: complete tables that an update could not create, and use the right database for snoozing and saved views when the plugin has its own.
* Changed: uninstall removes all tables that belong to deleted tickets, tags and departments. Contacts and newsletters stay.

= 1.6.17 =
* Suppress ticket emails during live chat and resume them for follow-up replies.
* Read raw SES mail from a configured S3 bucket and decode Base64 notifications.

= 1.6.16 =
* Connect browser extensions through staff approval and a revocable token.
* Poll a dedicated IMAP mailbox when enabled. Install the PHP IMAP extension first.
* Align staff API responses and enforce permissions before changing tickets.
* Keep the original ticket message in long MCP conversations and reserve staff email reply addresses.

= 1.6.15 =
* Added: agent reply by email, off by default. Staff answer a ticket by replying to its notification; `#note` makes the reply an internal note. Settings under Escalated > Settings > Replies by email.
* Added: settings for whether an emailed reply reopens a resolved or closed ticket, and for cutting the quoted history from a requester's emailed reply. The defaults keep today's behaviour.
* Added: an MCP server, off by default. Agents connect their own AI assistant (Claude Code, Claude Desktop, Cursor, VS Code) under Escalated > AI assistants and it works tickets as them, with the same visibility and permissions. Admins turn it on and choose whether assistants may reply to customers or update tickets under Escalated > MCP server.
* Added: AI assist for agents, off by default. Suggest reply, Summarize and Rewrite on the ticket screen with a provider you connect (OpenAI, Anthropic, OpenRouter, Gemini, Mistral, Groq, DeepSeek, xAI, Ollama, LM Studio or any OpenAI-compatible server). Settings, connections and a usage log under Escalated > AI assist. API keys are encrypted.
* Fixed: every recipient of a ticket notification now gets the threading headers, not only the first.
* Fixed: internal notes are never emailed by the reply notification, so a follower who is not staff can no longer receive a note body. Public reply emails are unchanged.

= 1.2.0 =
* Added: public-ticket Contact model with email-based dedupe (Pattern B).
* Added: public-ticket guest policy admin page (unassigned / guest_user / prompt_signup).
* Added: WorkflowExecutorService dispatches change_priority, change_status, assign_agent, set_department, add_tag, remove_tag, add_note, insert_canned_reply.
* Added: WorkflowRunnerService fires matched workflows on ticket.created / .updated / .status_changed / .assigned / .reopened / reply.created hooks.
* Added: Workflow delay action with deferred-job queue.
* Added: WorkflowListener bridging WP hooks → runner.
* Added: Message-ID utility for RFC 5322 threading + signed Reply-To verification, wired into Email_Threading for outbound headers.
* Added: Activator::maybe_upgrade() runs idempotent steps on version bump (skips role re-creation to preserve admin customizations).
* Added: Brand chevron icon in wp-admin sidebar (replaces generic dashicons).
* Fixed: honor guest_policy_mode on widget + guest ticket submissions.
* Fixed: ticket list no longer renders twice on the wp-admin page (duplicate add_submenu_page registration with parent slug).

= 1.0.0 =
* Initial release.
* Ticket management with full CRUD and status transitions.
* Multi-role support (Escalated Admin, Escalated Agent).
* Departments with agent assignment.
* SLA policies with calendar and business hours support.
* Escalation rules with condition-based triggers.
* Customer portal via shortcodes.
* Guest ticket support with token-based access.
* Inbound email via Mailgun, Postmark, and Amazon SES.
* Macros and canned responses.
* Tag management with color coding.
* Activity timeline and audit log.
* Satisfaction ratings.
* REST API with Bearer token auth and rate limiting.
* File attachment support with security validation.
* Auto-close and activity purge cron jobs.

== Upgrade Notice ==

= 1.2.0 =
Adds Pattern B contact dedupe, workflow runner/executor/listener, RFC 5322 email threading, public-ticket guest policy, and an Activator::maybe_upgrade path so existing installs pick up new tables on plugin upgrade. Schema changes are additive; existing tickets remain readable.

= 1.0.0 =
Initial release of Escalated.
