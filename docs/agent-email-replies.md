# Agent reply by email

Staff can answer a ticket notification from their own mailbox. The reply
posts on the ticket as them, and the customer is emailed as for a reply
typed in wp-admin. Off by default.

This is the WordPress port of escalated-laravel's agent reply by email: same
setting keys, defaults, address format, checks, rejection reasons and rules.

## Turning it on

1. Set up inbound email (see [Inbound email](inbound-email.md)): turn on
   **Enable Inbound Email** and point Mailgun, Postmark or SES at the webhook.
2. Set an inbound secret and, if the domain your provider receives mail for is
   not the site's host, the email domain. Either as options:

   ```bash
   wp option update escalated_email_inbound_secret "a-long-random-string"
   wp option update escalated_email_domain support.example.com
   ```

   or as constants in `wp-config.php`:

   ```php
   define('ESCALATED_EMAIL_INBOUND_SECRET', 'a-long-random-string');
   define('ESCALATED_EMAIL_DOMAIN', 'support.example.com');
   ```

3. Under **Escalated > Settings > Replies by email**, tick **Agent replies by
   email** and finish the sender checks (see [Setting up sender
   checks](#setting-up-sender-checks)).

The inbound secret signs the reply addresses, so without it no agent address
is issued, the option has no effect and the Settings page says so.

The options are stored in the Escalated settings table. Until an admin saves
the Settings page, configuration is the fallback: the constant
`ESCALATED_<KEY>` in `wp-config.php` (for example
`ESCALATED_AGENT_REPLIES_ENABLED`), else the environment variable of the same
name, then the `escalated_inbound_email_config` filter (`$value, $key`). Once
the page has been saved, the saved values win.

| Setting key | Constant | Default |
|---|---|---|
| `agent_replies_enabled` | `ESCALATED_AGENT_REPLIES_ENABLED` | `false` |
| `agent_replies_require_authentication` | `ESCALATED_AGENT_REPLIES_REQUIRE_AUTHENTICATION` | `true` |
| `agent_replies_allowed_domains` | `ESCALATED_AGENT_REPLIES_ALLOWED_DOMAINS` | empty (any domain) |
| `agent_replies_notify_on_rejection` | `ESCALATED_AGENT_REPLIES_NOTIFY_ON_REJECTION` | `true` |
| `agent_replies_trusted_authserv_ids` | `ESCALATED_AGENT_REPLIES_TRUSTED_AUTHSERV_IDS` | empty (no header trusted) |
| `reopen_on_requester_reply` | `ESCALATED_REOPEN_ON_REQUESTER_REPLY` | `always` |
| `reopen_on_agent_reply` | `ESCALATED_REOPEN_ON_AGENT_REPLY` | `never` |
| `strip_quoted_requester_replies` | `ESCALATED_STRIP_QUOTED_REQUESTER_REPLIES` | `false` |

Lists (domains, authserv-ids) are stored lower-cased and separated by `, `;
the page and the constants accept commas, semicolons, spaces or new lines.
The reopen settings take `always` (reopen resolved and closed tickets),
`resolved_only` or `never`.

With the defaults, existing installs behave exactly as before: requester
replies reopen resolved and closed tickets, nothing is cut from them, and
every notification keeps the Reply-To it had.

## What changes in outgoing mail

While the option is on (and a secret is set), every ticket notification sent
to a staff member who is not the ticket's requester carries a Reply-To bound
to that person:

```
reply+{ticketId}.a{userId}.{mac}@{domain}
mac = first 16 hex characters of HMAC-SHA256("{ticketId}|{userId}|agent", inbound_secret)
```

Customers, other non-staff recipients and staff who are the requester keep
the ticket's Reply-To (`reply+{ticketId}.{hmac8}@{domain}`), unchanged.
"Staff" is a user with `escalated_ticket_view` or an admin. The notifications
address each email to one recipient, and the recipient is matched to a
WordPress user by email address. With the option off, every notification
keeps exactly the Reply-To it had before.

Notifications also start with a marker line, `##- Reply above this line -##`
(translatable), and staff copies add: "Reply to this email to answer the
customer, or start with #note for an internal note." The marker is added only
while agent replies or requester stripping are on. The new-ticket and reply
notifications already include the customer's message.

### Threading headers for every recipient

Before this change the threading headers (`Message-ID`, `In-Reply-To`,
`References`, `Reply-To`) were added only to the first email a notification
sent, and the context could stay set and land on an unrelated email sent
later in the same request. The context now lasts exactly as long as the
`escalated_ticket_created` / `escalated_reply_created` hook that set it, so
every recipient's copy is threaded and mail sent afterwards is not.

## What happens to an incoming reply

A message whose provider recipient, `To`, `Delivered-To` or `X-Original-To`
has the agent address shape is handled here and never opens a ticket. An
out-of-office or other automatic reply (`Auto-Submitted` other than `no`,
`Precedence: bulk/junk/auto_reply`, `X-Autoreply`, `X-Autorespond`) is
ignored first: it is kept with status `ignored` and no notice is sent. Then,
in order:

| Check | Rejection reason | Notice |
|---|---|---|
| The address MAC verifies | `invalid_address` | no |
| The user it names exists | `unknown_user` | no |
| The ticket it names exists | `ticket_not_found` | yes |
| `From` equals the user's stored email (case-insensitive) | `sender_mismatch` | yes |
| The user is staff, has `escalated_reply_create` and may see the ticket (department visibility and account scoping apply) | `no_access` | yes |
| The `From` domain is in `agent_replies_allowed_domains`, when the list is set | `domain_not_allowed` | yes |
| Sender authentication passes, when `agent_replies_require_authentication` is on | `not_authenticated`, or `authentication_not_configured` for header results with no trusted authserv-id set | yes |
| Text is left after the quoted history is cut | `empty_body` | yes |

Identity comes from the signed address. `From` and sender authentication only
confirm it.

A rejected message is kept in `{prefix}escalated_inbound_emails` with status
`rejected` and the reason in `error_message`, and the
`escalated_agent_email_reply_rejected` action fires
(`$inbound_id, $reason, $user_id, $ticket_id`). The notice goes to the
address stored on the user's account, never to the `From` address, at most
three per person per hour, and only while `agent_replies_notify_on_rejection`
is on. It is marked `Auto-Submitted: auto-generated` and has no threading
headers or signed Reply-To, so answering it cannot post anything.

An accepted reply is posted with `TicketService::reply()`, so
`escalated_reply_created` fires and the requester is emailed as usual.
Attachments are stored on the reply with the usual limits. The ticket's
status then follows `reopen_on_agent_reply` (default `never`).

### Internal notes

If the first non-empty line of the reply is `#note` (on its own, any case),
that line is removed and the rest is saved as an internal note with
`TicketService::add_note()`. That needs `escalated_reply_create_internal`
(`no_access` otherwise). Notes notify no customer and never reopen the
ticket.

### An agent writing to the ticket's address

A staff member who replies to the ticket's own Reply-To (for example a copy
they received before the option was on) gets the behaviour from before: the
message opens a new ticket. Only the agent address posts.

## Sender authentication

The rule: DMARC passes for the `From` domain, or SPF and DKIM both pass for
domains aligned with it. "Aligned" is taken as the `From` domain itself or a
subdomain of it (DMARC's relaxed mode without the public suffix list).

Which results count:

- **SES receipt verdicts** always count. They come in the SNS notification,
  which AWS signs and the plugin verifies.
- **An `Authentication-Results` header** (Postmark, Mailgun, IMAP) counts only when
  its authserv-id, the name at the start of the header, is listed in
  `agent_replies_trusted_authserv_ids`. Only the first such header on the
  message is read. With the list empty no header counts: while
  `agent_replies_require_authentication` is on, those replies are rejected as
  `authentication_not_configured` and the agent is told an administrator has
  to finish the setup.

This fails closed on purpose. A provider that does not add an
`Authentication-Results` header of its own passes on the headers that came
with the message, so the first one can be one the sender wrote, saying
`dmarc=pass`.

Where each adapter gets the results:

| Adapter | Source |
|---|---|
| SES | The receipt verdicts in the SNS notification (`receipt.spfVerdict`, `dkimVerdict`, `dmarcVerdict`). The SPF domain is the envelope sender (`mail.source`); a DKIM domain is known only when the message has exactly one `DKIM-Signature`, so in practice SES replies pass on DMARC. |
| Postmark | The first `Authentication-Results` in the payload's `Headers` list. |
| Mailgun | The first `Authentication-Results` in `message-headers`. |
| [IMAP](inbound-email.md#imap-polling) | The first Authentication-Results header in the original message. |

### Setting up sender checks

- **SES:** works as it is, using the verdicts in the receipt. If a
  notification arrives with no SPF, DKIM or DMARC verdict at all, the reply
  is rejected as `authentication_not_configured`.
- **Postmark and Mailgun:** they may not add an `Authentication-Results`
  header that can be trusted. Postmark's documented inbound payload has
  `Received-SPF` and SpamAssassin headers but no `Authentication-Results`;
  Mailgun documents `X-Mailgun-Spf` and `X-Mailgun-Dkim-Check-Result` only
  when spam marking is on, and Escalated does not read those. Either put a
  receiving mail server of your own in front that writes
  `Authentication-Results` and enter its authserv-id under **Trusted mail
  servers**, or keep the check on and take agent replies through SES.
  List only an authserv-id that your own server writes, at the top, on every
  message it accepts. If a message can reach the provider without passing
  through that server, a sender can put a header with that authserv-id first
  and it is trusted.
  Turning **Require sender authentication** off leaves the signed address and
  the `From` check as the only protection.

## Quoted history

An agent's emailed reply is always cut at the quoted message. A requester's
is cut when `strip_quoted_requester_replies` is on; new tickets are never cut,
so a forwarded message keeps its history.

The cut is made at the first of:

1. the marker line (any line between `##-` and `-##`, so every language works);
2. `-----Original Message-----`;
3. `On <date>, <name> wrote:`, also wrapped over two or three lines or quoted with `>`;
4. Outlook's `From:` line followed within four lines by `Sent:` or `Date:`, with the `____` rule above it.

Items 2 to 4 are also recognised in German, French, Spanish, Dutch and
Italian. HTML-only replies are cut at Gmail's `gmail_quote`, Apple Mail's
`blockquote type="cite"`, Outlook's `divRplyFwdMsg` / `appendonsend` or
border-top header block, or text matching the lines above; markup above the
cut is kept. If nothing is left above the cut, a requester's reply is kept
whole and an agent's is rejected (`empty_body`).

## Where the pieces are

- `Escalated\Mail\Message_Id_Util::build_agent_reply_to` / `verify_agent_reply_to` / `is_agent_reply_to`: the address format and MAC.
- `Escalated\Mail\Sender_Authentication`: RFC 8601 parsing, the SES mapping and `evaluate()`.
- `Escalated\Mail\Quoted_Reply`: the cut rules. Tests use the fixtures in `tests/fixtures/email-replies`.
- `Escalated\Support\InboundEmailSettings`: setting key, fallback and default for every option.
- `Escalated\Services\InboundEmailService::process_agent_reply`: the checks in the order above, the rejection codes and the notice limit.
- `Escalated\Mail\Email_Threading`: the per-recipient Reply-To.
