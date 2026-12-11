# Inbound email

## Inbound Email Webhooks

Inbound route pattern:

- `POST /wp-json/escalated/v1/inbound/{adapter}`

Supported adapters:

- `mailgun`
- `postmark`
- `ses`

How an inbound email is matched to a ticket:

- **Thread matching**: when an inbound secret is set (the `escalated_email_inbound_secret` option or the `ESCALATED_EMAIL_INBOUND_SECRET` constant), outbound mail carries a signed Reply-To (`reply+{id}.{hmac8}@domain`) and only that address links an inbound email to a ticket. Without a secret, the `In-Reply-To` / `References` Message-IDs and the subject reference (e.g. `[ESC-00001]`) are used instead.
- **Sender check**: a matched email becomes a reply only when the `From` address is the ticket's requester (the guest email, or the requester's WordPress email, case-insensitive). It is posted as that requester. Staff identity is never taken from the `From` header.
- **Agent replies**: while [agent reply by email](agent-email-replies.md) is on, staff get their own signed address (`reply+{id}.a{userId}.{mac16}@domain`), and mail to it posts as them after the checks described there, or is rejected. It never opens a ticket. Off (the default), agents reply in wp-admin.
- **Anything else** (no match, or a sender who is not the requester) creates a new ticket, so mail is never dropped.
- **Reopen**: an accepted requester reply reopens a resolved or closed ticket. The `reopen_on_requester_reply` setting can narrow that to resolved tickets or turn it off.
- **Quoted history**: kept as sent, unless `strip_quoted_requester_replies` is on.

Set a secret in production; Message-IDs and ticket references can be guessed.
