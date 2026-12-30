# Inbound email

## IMAP polling

Use a dedicated support mailbox. Install the PHP IMAP extension, then enable
inbound email and IMAP polling in Escalated settings. Enter the hostname,
port, username and password. Choose SSL for implicit TLS (usually port 993)
or TLS for STARTTLS (usually port 143). The certificate must be valid.
Enter the password again when changing hosts. Polling defaults to off.

WP-Cron checks up to 20 unread messages in INBOX each minute, including
existing unread mail. Set up a regular cron runner on low-traffic sites.
The same ticket routing and [agent checks](agent-email-replies.md) apply
as for webhooks. Only trust a mail server that adds its own authentication
results and strips untrusted results claiming its identity.

Processed, rejected and ignored messages are marked read and never deleted.
Messages over 10 MiB, malformed mail and failed deliveries stay unread.
Inspect failed inbound records before intervening. A saved failure prevents
automatic replay. The escalated_imap_error action reports the stage and,
for delivery errors, the mailbox UID.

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
- **One sender**: a `From` header that names several addresses, or none, counts as no sender. Such mail opens a ticket without a requester and never replies to one.
- **Anything else** (no match, or a sender who is not the requester) creates a new ticket, so mail is never dropped.
- **Reopen**: an accepted requester reply reopens a resolved or closed ticket. The `reopen_on_requester_reply` setting can narrow that to resolved tickets or turn it off.
- **Quoted history**: kept as sent, unless `strip_quoted_requester_replies` is on.

Set a secret in production; Message-IDs and ticket references can be guessed.

## SES mail stored in S3

For an SES receipt rule that stores raw MIME in S3, send its notifications to the
configured SNS topic. Restrict who can publish to that topic. Grant the reader
`s3:GetObject` only on the mail prefix. Use a dedicated bucket with no unrelated
files. The reader expects raw MIME and cannot decrypt SES client-side encryption.

Set `ESCALATED_SES_S3_BUCKET` to that exact bucket and `ESCALATED_SES_S3_REGION`
to its region. Use `ESCALATED_SES_S3_KEY`, `ESCALATED_SES_S3_SECRET` and optionally
`ESCALATED_SES_S3_SESSION_TOKEN`, or the standard `AWS_ACCESS_KEY_ID`,
`AWS_SECRET_ACCESS_KEY` and `AWS_SESSION_TOKEN`. Keep credentials outside source control.

Inline content takes precedence. With no bucket or a different bucket, the
adapter makes no S3 request and retains its previous behavior. For the configured
bucket, a failed, incomplete, empty or oversized read (over 40 MiB) returns HTTP
500 so SNS can retry before a ticket is created.
