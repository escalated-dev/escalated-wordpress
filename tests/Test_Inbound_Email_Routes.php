<?php

/**
 * Inbound email, end to end.
 *
 * A correctly authenticated webhook from each provider, POSTed through the
 * public REST route, has to create a ticket, or add a reply when the email
 * belongs to an existing ticket.
 *
 * Replies are matched to tickets as described in
 * escalated-developer-context/domain-model/email-threading.md. With an
 * inbound secret set, only the signed reply+{id}.{hmac8}@domain address
 * identifies a ticket. Without one, the first match wins:
 *
 *   1. In-Reply-To holds a Message-ID we issued (<ticket-{id}@domain>).
 *   2. References holds one.
 *   4. The subject holds a [PREFIX-00001] ticket reference.
 *   5. In-Reply-To or References matches an earlier inbound email.
 *
 * A matched email is a reply only when it comes from the ticket's
 * requester, and it is posted as that requester. Anything else opens a
 * new ticket.
 */

use Escalated\Escalated;
use Escalated\Mail\Message_Id_Util;
use Escalated\Models\Reply;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Services\TicketService;

class Test_Inbound_Email_Routes extends WP_UnitTestCase
{
    private const MAILGUN_KEY = 'mailgun-test-signing-key';

    private const POSTMARK_TOKEN = 'postmark-test-inbound-token';

    private const TOPIC_ARN = 'arn:aws:sns:us-east-1:123456789012:escalated-inbound';

    private const CERT_URL = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-0123456789abcdef.pem';

    private const REPLY_SECRET = 'inbound-reply-test-secret';

    private const DOMAIN = 'support.example.org';

    private const SENDER = 'jane@customer.example';

    private static string $cert_pem = '';

    /** @var \OpenSSLAsymmetricKey|null */
    private static $private_key = null;

    private WP_REST_Server $server;

    public static function set_up_before_class(): void
    {
        parent::set_up_before_class();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key, ['digest_alg' => 'sha256']);
        $cert = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $pem);

        self::$cert_pem = $pem;
        self::$private_key = $key;
    }

    public function set_up(): void
    {
        parent::set_up();

        \Escalated\Activator::activate();

        Setting::set('inbound_email_enabled', '1');
        Setting::set('mailgun_webhook_signing_key', self::MAILGUN_KEY);
        Setting::set('postmark_inbound_token', self::POSTMARK_TOKEN);
        Setting::set('ses_topic_arn', self::TOPIC_ARN);
        update_option('escalated_email_domain', self::DOMAIN);
        update_option('escalated_email_inbound_secret', self::REPLY_SECRET);

        add_filter('pre_http_request', [$this, 'serve_signing_certificate'], 10, 3);

        global $wp_rest_server;
        $this->server = $wp_rest_server = new WP_REST_Server;
        do_action('rest_api_init');
    }

    public function tear_down(): void
    {
        remove_filter('pre_http_request', [$this, 'serve_signing_certificate'], 10);
        Setting::delete('agent_replies_enabled');
        Setting::delete('agent_replies_trusted_authserv_ids');

        global $wp_rest_server;
        $wp_rest_server = null;

        parent::tear_down();
    }

    public function serve_signing_certificate($preempt, $args, $url)
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);

        return [
            'headers' => [],
            'body' => str_ends_with($path, '.pem') ? self::$cert_pem : '<ConfirmSubscriptionResponse/>',
            'response' => ['code' => 200, 'message' => 'OK'],
            'cookies' => [],
            'filename' => null,
        ];
    }

    // =========================================================================
    // Each provider opens a ticket
    // =========================================================================

    public function test_mailgun_email_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->mailgun();

        $this->assert_ticket_opened_by_sender($response, $before);
    }

    public function test_postmark_email_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->postmark();

        $this->assert_ticket_opened_by_sender($response, $before);
    }

    public function test_ses_email_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->ses();

        $this->assert_ticket_opened_by_sender($response, $before);
    }

    // =========================================================================
    // A sender with no display name
    // =========================================================================

    public function test_mailgun_email_from_a_bare_address_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->mailgun(['from' => self::SENDER]);

        $this->assert_ticket_opened_by_sender($response, $before);
        $this->assert_requester_named_by_email();
    }

    public function test_mailgun_email_from_a_bracketed_address_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->mailgun(['from' => '<'.self::SENDER.'>']);

        $this->assert_ticket_opened_by_sender($response, $before);
        $this->assert_requester_named_by_email();
    }

    public function test_postmark_email_with_an_empty_sender_name_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->postmark(['FromName' => '', 'FromFull' => ['Email' => self::SENDER, 'Name' => '']]);

        $this->assert_ticket_opened_by_sender($response, $before);
        $this->assert_requester_named_by_email();
    }

    public function test_ses_email_from_a_bare_address_creates_a_ticket(): void
    {
        $before = $this->ticket_count();

        $response = $this->ses(self::SENDER);

        $this->assert_ticket_opened_by_sender($response, $before);
        $this->assert_requester_named_by_email();
    }

    public function test_ses_subscription_confirmation_creates_no_ticket(): void
    {
        $before = $this->ticket_count();
        $payload = $this->sns_sign([
            'Type' => 'SubscriptionConfirmation',
            'MessageId' => '165545c9-2a5c-472c-8df2-7ff2be2b3b1b',
            'Token' => '2336412f37fb687f5d51e6e241d09c805a5a57b30d712f794cc5f6a988666d92',
            'TopicArn' => self::TOPIC_ARN,
            'Message' => 'You have chosen to subscribe to the topic.',
            'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn='.rawurlencode(self::TOPIC_ARN).'&Token=2336412f',
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'SignatureVersion' => '1',
            'SigningCertURL' => self::CERT_URL,
        ]);

        $response = $this->sns_post($payload);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($before, $this->ticket_count());
    }

    public function test_email_from_a_registered_user_opens_a_ticket_as_that_user(): void
    {
        $user_id = $this->factory->user->create(['user_email' => 'member@customer.example']);

        $response = $this->mailgun(['from' => 'Member <member@customer.example>']);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($user_id, (int) $this->latest_ticket()->requester_id);
    }

    public function test_postmark_attachment_is_stored_under_its_file_name(): void
    {
        $response = $this->postmark([
            'Attachments' => [[
                'Name' => 'error-log.txt',
                'ContentType' => 'text/plain',
                'Content' => base64_encode("paper jam\n"),
                'ContentLength' => 10,
            ]],
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));

        global $wpdb;
        $table = Escalated::table('attachments');
        $attachment = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE attachable_type = 'ticket' AND attachable_id = %d",
            $this->latest_ticket()->id
        ));

        $this->assertNotNull($attachment, 'No attachment was stored.');
        $this->assertSame('error-log.txt', $attachment->original_filename);
        $this->assertSame('text/plain', $attachment->mime_type);
        $this->assertSame("paper jam\n", file_get_contents($attachment->path));
    }

    // =========================================================================
    // Replies find their ticket
    // =========================================================================

    public function test_reply_is_threaded_by_in_reply_to(): void
    {
        $this->without_reply_secret();
        $ticket = $this->existing_ticket();

        $response = $this->mailgun([
            'subject' => 'Re: Printer is on fire',
            'In-Reply-To' => Message_Id_Util::build_message_id((int) $ticket->id, 7, self::DOMAIN),
        ]);

        $this->assert_reply_added($response, $ticket);
    }

    public function test_reply_is_threaded_by_references(): void
    {
        $this->without_reply_secret();
        $ticket = $this->existing_ticket();

        $response = $this->mailgun([
            'subject' => 'Re: Printer is on fire',
            'References' => '<unrelated@elsewhere.example> '.Message_Id_Util::build_message_id((int) $ticket->id, null, self::DOMAIN),
        ]);

        $this->assert_reply_added($response, $ticket);
    }

    public function test_reply_is_threaded_by_signed_reply_to_address(): void
    {
        $ticket = $this->existing_ticket();

        $response = $this->mailgun([
            'subject' => 'Re: Printer is on fire',
            'recipient' => Message_Id_Util::build_reply_to((int) $ticket->id, self::REPLY_SECRET, self::DOMAIN),
        ]);

        $this->assert_reply_added($response, $ticket);
    }

    public function test_reply_to_address_with_a_bad_signature_opens_a_new_ticket(): void
    {
        $ticket = $this->existing_ticket();
        $before = $this->ticket_count();

        $response = $this->mailgun([
            'recipient' => 'reply+'.$ticket->id.'.deadbeef@'.self::DOMAIN,
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($before + 1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count($ticket));
    }

    public function test_reply_is_threaded_by_subject_reference(): void
    {
        $this->without_reply_secret();
        $ticket = $this->existing_ticket();

        $response = $this->mailgun([
            'subject' => 'Re: ['.$ticket->reference.'] Printer is on fire',
        ]);

        $this->assert_reply_added($response, $ticket);
    }

    public function test_reply_is_threaded_by_an_earlier_inbound_message_id(): void
    {
        $this->without_reply_secret();
        $first = $this->mailgun(['Message-Id' => '<first-message@mail.customer.example>']);
        $this->assertSame(200, $first->get_status(), wp_json_encode($first->get_data()));
        $ticket = $this->latest_ticket();

        $response = $this->mailgun([
            'subject' => 'Re: Printer is on fire',
            'Message-Id' => '<second-message@mail.customer.example>',
            'In-Reply-To' => '<first-message@mail.customer.example>',
        ]);

        $this->assert_reply_added($response, $ticket);
    }

    public function test_in_reply_to_outranks_a_subject_reference(): void
    {
        $this->without_reply_secret();
        $replied_to = $this->existing_ticket();
        $mentioned = $this->existing_ticket();

        $response = $this->mailgun([
            'subject' => 'Re: ['.$mentioned->reference.'] Printer is on fire',
            'In-Reply-To' => Message_Id_Util::build_message_id((int) $replied_to->id, null, self::DOMAIN),
        ]);

        $this->assert_reply_added($response, $replied_to);
        $this->assertSame(0, $this->reply_count($mentioned));
    }

    // =========================================================================
    // Only the requester may reply
    // =========================================================================

    public function test_stranger_quoting_a_subject_reference_opens_their_own_ticket(): void
    {
        $this->without_reply_secret();
        $ticket = $this->existing_ticket();
        $before = $this->ticket_count();

        $response = $this->mailgun([
            'from' => 'Stranger <stranger@elsewhere.example>',
            'subject' => 'Re: ['.$ticket->reference.'] Printer is on fire',
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($before + 1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count($ticket));
        $this->assertSame('stranger@elsewhere.example', $this->latest_ticket()->guest_email);
    }

    public function test_stranger_threading_onto_a_closed_ticket_does_not_reopen_it(): void
    {
        $this->without_reply_secret();
        $ticket = $this->existing_ticket();
        $this->set_status($ticket, 'closed');

        $response = $this->mailgun([
            'from' => 'Stranger <stranger@elsewhere.example>',
            'subject' => 'Re: ['.$ticket->reference.'] Printer is on fire',
            'In-Reply-To' => Message_Id_Util::build_message_id((int) $ticket->id, null, self::DOMAIN),
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame(0, $this->reply_count($ticket));
        $this->assertSame('closed', Ticket::find((int) $ticket->id)->status);
        $this->assertNotSame((int) $ticket->id, (int) $response->get_data()['ticket_id']);
    }

    public function test_email_naming_an_agent_is_not_posted_as_that_agent(): void
    {
        $agent_id = $this->factory->user->create(['user_email' => 'agent@support.example.org', 'role' => 'administrator']);
        $ticket = $this->existing_ticket();
        $before = $this->ticket_count();

        $response = $this->mailgun([
            'from' => 'Agent <agent@support.example.org>',
            'recipient' => Message_Id_Util::build_reply_to((int) $ticket->id, self::REPLY_SECRET, self::DOMAIN),
            'subject' => 'Re: ['.$ticket->reference.'] Printer is on fire',
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($before + 1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count($ticket));
        $this->assertSame(0, (int) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT COUNT(*) FROM '.Reply::table().' WHERE author_id = %d',
            $agent_id
        )));
    }

    public function test_with_a_reply_secret_only_the_signed_address_threads(): void
    {
        $ticket = $this->existing_ticket();
        $before = $this->ticket_count();

        $response = $this->mailgun([
            'subject' => 'Re: ['.$ticket->reference.'] Printer is on fire',
            'In-Reply-To' => Message_Id_Util::build_message_id((int) $ticket->id, null, self::DOMAIN),
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($before + 1, $this->ticket_count());
        $this->assertSame(0, $this->reply_count($ticket));
    }

    public function test_requester_reply_is_posted_as_the_requester_and_reopens_the_ticket(): void
    {
        $requester_id = $this->factory->user->create(['user_email' => 'member@customer.example']);
        $ticket = (new TicketService)->create($requester_id, [
            'subject' => 'Printer is on fire',
            'description' => 'Smoke everywhere.',
            'channel' => 'web',
        ]);
        $this->set_status($ticket, 'resolved');

        $response = $this->mailgun([
            'from' => 'Member <Member@Customer.Example>',
            'recipient' => Message_Id_Util::build_reply_to((int) $ticket->id, self::REPLY_SECRET, self::DOMAIN),
            'subject' => 'Re: Printer is on fire',
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame((int) $ticket->id, (int) $response->get_data()['ticket_id']);
        $this->assertSame(1, $this->reply_count($ticket));
        $reply = Escalated::db()->get_row(Escalated::db()->prepare(
            'SELECT * FROM '.Reply::table().' WHERE ticket_id = %d',
            $ticket->id
        ));
        $this->assertSame($requester_id, (int) $reply->author_id);
        $this->assertSame('reopened', Ticket::find((int) $ticket->id)->status);
    }

    // =========================================================================
    // Agent reply by email, end to end (docs/agent-email-replies.md)
    // =========================================================================

    public function test_agent_reply_through_mailgun_posts_as_the_agent_when_the_receiving_server_is_trusted(): void
    {
        [$ticket, $agent_id] = $this->agent_reply_setup();
        Setting::set('agent_replies_trusted_authserv_ids', 'mx.support.example.org');

        $response = $this->mailgun([
            'from' => 'Dana Agent <dana@agents.example>',
            'recipient' => Message_Id_Util::build_agent_reply_to((int) $ticket->id, $agent_id, self::REPLY_SECRET, self::DOMAIN),
            'subject' => 'Re: Printer is on fire',
            'body-plain' => "A new one ships Monday.\n\nOn Tue, Dec 9, 2026 at 10:15 AM Support <help@support.example.org> wrote:\n> ##- Reply above this line -##\n> old",
            'message-headers' => wp_json_encode([
                ['Authentication-Results', 'mx.support.example.org; dmarc=pass header.from=agents.example'],
                ['Authentication-Results', 'attacker.test; dmarc=fail'],
            ]),
        ]);

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame((int) $ticket->id, (int) $response->get_data()['ticket_id']);
        $reply = Escalated::db()->get_row(Escalated::db()->prepare('SELECT * FROM '.Reply::table().' WHERE ticket_id = %d', $ticket->id));
        $this->assertSame($agent_id, (int) $reply->author_id);
        $this->assertStringContainsString('A new one ships Monday.', $reply->body);
        $this->assertStringNotContainsString('old', $reply->body);
    }

    public function test_agent_reply_through_mailgun_is_rejected_until_a_receiving_server_is_trusted(): void
    {
        [$ticket, $agent_id] = $this->agent_reply_setup();
        $tickets = $this->ticket_count();

        $response = $this->mailgun([
            'from' => 'dana@agents.example',
            'recipient' => Message_Id_Util::build_agent_reply_to((int) $ticket->id, $agent_id, self::REPLY_SECRET, self::DOMAIN),
            'message-headers' => wp_json_encode([['Authentication-Results', 'mx.support.example.org; dmarc=pass header.from=agents.example']]),
        ]);

        $this->assertSame(200, $response->get_status());
        $this->assertNull($response->get_data()['ticket_id']);
        $this->assertSame(0, $this->reply_count($ticket));
        $this->assertSame($tickets, $this->ticket_count());
        $this->assertSame('authentication_not_configured', Escalated::db()->get_var(
            'SELECT error_message FROM '.Escalated::table('inbound_emails')." WHERE status = 'rejected' ORDER BY id DESC LIMIT 1"
        ));
    }

    public function test_agent_reply_through_ses_uses_the_signed_receipt_verdicts(): void
    {
        [$ticket, $agent_id] = $this->agent_reply_setup();
        $address = Message_Id_Util::build_agent_reply_to((int) $ticket->id, $agent_id, self::REPLY_SECRET, self::DOMAIN);
        $mime = implode("\r\n", [
            'From: Dana Agent <dana@agents.example>',
            'To: '.$address,
            'Subject: Re: Printer is on fire',
            'Message-ID: <ses-agent-1@agents.example>',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Replaced the toner.',
            '',
        ]);
        $message = [
            'notificationType' => 'Received',
            'mail' => [
                'source' => 'dana@agents.example',
                'destination' => [$address],
                'messageId' => 'ses-agent-1',
                'commonHeaders' => ['from' => ['Dana Agent <dana@agents.example>'], 'to' => [$address], 'subject' => 'Re: Printer is on fire', 'messageId' => '<ses-agent-1@agents.example>'],
            ],
            'receipt' => [
                'spfVerdict' => ['status' => 'PASS'],
                'dkimVerdict' => ['status' => 'PASS'],
                'dmarcVerdict' => ['status' => 'PASS'],
                'action' => ['type' => 'SNS', 'encoding' => 'UTF8', 'topicArn' => self::TOPIC_ARN],
            ],
            'content' => $mime,
        ];

        $response = $this->sns_post($this->sns_sign([
            'Type' => 'Notification',
            'MessageId' => wp_generate_uuid4(),
            'TopicArn' => self::TOPIC_ARN,
            'Subject' => 'Amazon SES Email Receipt Notification',
            'Message' => wp_json_encode($message),
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'SignatureVersion' => '1',
            'SigningCertURL' => self::CERT_URL,
        ]));

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame((int) $ticket->id, (int) $response->get_data()['ticket_id']);
        $this->assertSame(1, $this->reply_count($ticket));
    }

    public function test_an_address_inside_a_display_name_is_not_the_sender(): void
    {
        $victim = $this->factory->user->create(['user_email' => 'victim@corp.example']);
        foreach (['"x <victim@corp.example>" <'.self::SENDER.'>', '(<victim@corp.example>) '.self::SENDER] as $from) {
            foreach ([
                $this->mailgun(['from' => $from]),
                $this->ses($from),
                $this->postmark(['From' => $from, 'MessageID' => wp_generate_uuid4(), 'Headers' => []]),
            ] as $response) {
                $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
                $ticket = Ticket::find((int) $response->get_data()['ticket_id']);
                $this->assertSame(self::SENDER, $ticket->guest_email);
                $this->assertNotSame($victim, (int) $ticket->requester_id);
            }
            Escalated::db()->query('DELETE FROM '.Escalated::table('inbound_emails'));
        }
    }

    public function test_mail_with_several_senders_comes_from_nobody(): void
    {
        $member = $this->factory->user->create(['user_email' => 'member@customer.example']);
        $shared = $this->factory->user->create(['user_email' => 'shared@customer.example']);
        Setting::set('guest_policy_mode', 'guest_user');
        Setting::set('guest_policy_user_id', (string) $shared);
        $from = 'member@customer.example, '.self::SENDER;

        foreach ([
            $this->mailgun(['from' => $from]),
            $this->ses($from),
            $this->postmark(['From' => $from, 'FromFull' => ['Email' => 'member@customer.example', 'Name' => 'Member']]),
        ] as $response) {
            $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
            $ticket = Ticket::find((int) $response->get_data()['ticket_id']);
            $this->assertSame('', (string) $ticket->guest_email);
            $this->assertSame(0, (int) $ticket->requester_id);
        }
    }

    public function test_mailgun_message_headers_must_name_the_same_single_sender(): void
    {
        $from = ['From', 'Jane <'.self::SENDER.'>'];
        $other = ['from', 'member@customer.example'];
        foreach ([[[$from], self::SENDER], [[$from, $other], ''], [[$other], '']] as [$headers, $email]) {
            $response = $this->mailgun(['message-headers' => wp_json_encode($headers)]);
            $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
            $this->assertSame($email, (string) Ticket::find((int) $response->get_data()['ticket_id'])->guest_email);
        }
    }

    public function test_two_from_headers_name_no_sender(): void
    {
        $response = $this->ses(self::SENDER."\r\nFROM: member@customer.example");

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame('', (string) Ticket::find((int) $response->get_data()['ticket_id'])->guest_email);

        // Also when only one of them holds an address.
        foreach (['', 'Someone'] as $second) {
            $mime = 'From: '.self::SENDER."\r\nFrom: {$second}\r\nTo: help@".self::DOMAIN."\r\n\r\nHi";
            $request = new WP_REST_Request('POST', '/escalated/v1/inbound/ses');
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode(['Type' => 'Notification', 'Message' => $mime]));
            $this->assertSame('', (new \Escalated\Mail\Ses_Adapter)->parse_request($request)->fromEmail);
        }
    }

    public function test_ses_without_common_headers_reads_the_from_header_and_never_the_envelope(): void
    {
        $email = static function (array $headers) {
            $request = new WP_REST_Request('POST', '/escalated/v1/inbound/ses');
            $request->set_header('Content-Type', 'application/json');
            $request->set_body(wp_json_encode(['Type' => 'Notification', 'Message' => wp_json_encode([
                'notificationType' => 'Received',
                'mail' => ['source' => 'bounce@customer.example', 'headers' => $headers],
                'receipt' => [],
            ])]));

            return (new \Escalated\Mail\Ses_Adapter)->parse_request($request)->fromEmail;
        };
        $from = ['name' => 'From', 'value' => 'Jane <'.self::SENDER.'>'];

        $this->assertSame(self::SENDER, $email([$from]));
        $this->assertSame('', $email([]));
        $this->assertSame('', $email([$from, ['name' => 'from', 'value' => 'member@customer.example']]));
    }

    /** @dataProvider from_headers */
    public function test_reads_the_one_sender_of_a_from_header(string $header, string $email, ?string $name = null): void
    {
        $this->assertSame(['email' => $email, 'name' => $name ?? $header], \Escalated\Mail\Address_Parser::sender($header));
    }

    public function from_headers(): array
    {
        return [
            'bare address' => ['jane@example.com', 'jane@example.com', ''],
            'name' => ['Jane Doe <jane@example.com>', 'jane@example.com', 'Jane Doe'],
            'quoted name' => ['"Doe, Jane" <jane@example.com>', 'jane@example.com', 'Doe, Jane'],
            'unquoted comma in name' => ['Doe, Jane <jane@example.com>', 'jane@example.com', 'Doe, Jane'],
            'address as the name' => ['jane@example.com <jane@example.com>', 'jane@example.com', 'jane@example.com'],
            'unclosed quote' => ['Jane "JD <jane@example.com>', 'jane@example.com', 'Jane "JD'],
            'comment in the brackets' => ['Jane <jane@example.com (work)>', 'jane@example.com', 'Jane'],
            'address in a comment in the brackets' => ['Jane <(bob@example.org) jane@example.com>', 'jane@example.com', 'Jane'],
            'bracket in a comment in the brackets' => ['Jane <jane@example.com (orders > 50)>', 'jane@example.com', 'Jane'],
            'quote in a comment in the brackets' => ['Jane <jane@example.com (6" pipe)>', 'jane@example.com', 'Jane'],
            'address split by a comment' => ['<jane(x)doe@example.com>', ''],
            'bare address split by a comment' => ['jane(x)doe@example.com', ''],
            'bare address and a comment' => ['jane@example.com (work)', 'jane@example.com', ''],
            'two addresses around a comment' => ['<a@example.com (x) b@example.org>', ''],
            'two bracketed addresses' => ['<a@example.com> <b@example.org>', ''],
            'an address after the brackets' => ['<a@example.com> b@example.org', ''],
            'spaces around the at sign' => ['a@example.com, b @ example.org', ''],
            'group' => ['Team: a@example.com, b@example.org;', ''],
            'no address' => ['Jane Doe', ''],
        ];
    }

    public function test_redelivered_email_opens_only_one_ticket(): void
    {
        $before = $this->ticket_count();
        $fields = ['Message-Id' => '<redelivered@mail.customer.example>'];

        $first = $this->mailgun($fields);
        $second = $this->mailgun($fields);

        $this->assertSame(200, $first->get_status(), wp_json_encode($first->get_data()));
        $this->assertSame(200, $second->get_status(), wp_json_encode($second->get_data()));
        $this->assertSame($before + 1, $this->ticket_count());
    }

    // =========================================================================
    // Assertions
    // =========================================================================

    private function assert_ticket_opened_by_sender(WP_REST_Response $response, int $tickets_before): void
    {
        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame($tickets_before + 1, $this->ticket_count(), 'No ticket was created.');

        $ticket = $this->latest_ticket();
        $this->assertSame('Printer is on fire', $ticket->subject);
        $this->assertSame('email', $ticket->channel);
        $this->assertSame(self::SENDER, $ticket->guest_email);
        $this->assertStringContainsString('It is still on fire.', $ticket->description);
        $this->assertSame((int) $ticket->id, (int) $response->get_data()['ticket_id']);
    }

    /**
     * A sender with no display name is shown to agents by email address.
     */
    private function assert_requester_named_by_email(): void
    {
        $ticket = Ticket::enrich($this->latest_ticket());

        $this->assertSame(self::SENDER, $ticket->requester_name);
        $this->assertSame(self::SENDER, $ticket->requester_email);
    }

    private function assert_reply_added(WP_REST_Response $response, object $ticket): void
    {
        $tickets = $this->ticket_count();

        $this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
        $this->assertSame(1, $this->reply_count($ticket), 'The email was not added to the ticket as a reply.');
        $this->assertSame($tickets, $this->ticket_count());
        $this->assertSame((int) $ticket->id, (int) $response->get_data()['ticket_id']);

        $reply = Escalated::db()->get_row(Escalated::db()->prepare(
            'SELECT * FROM '.Reply::table().' WHERE ticket_id = %d',
            $ticket->id
        ));
        $this->assertStringContainsString('It is still on fire.', $reply->body);
        $this->assertSame(self::SENDER, json_decode($reply->metadata, true)['guest_email'] ?? null);
    }

    // =========================================================================
    // Providers
    // =========================================================================

    private function mailgun(array $fields = []): WP_REST_Response
    {
        $timestamp = (string) time();
        $token = wp_generate_password(50, false);

        $request = new WP_REST_Request('POST', '/escalated/v1/inbound/mailgun');
        $request->set_body_params(array_merge([
            'from' => 'Jane Customer <'.self::SENDER.'>',
            'recipient' => 'help@'.self::DOMAIN,
            'subject' => 'Printer is on fire',
            'body-plain' => 'It is still on fire.',
            'Message-Id' => '<'.wp_generate_password(24, false).'@mail.customer.example>',
            'timestamp' => $timestamp,
            'token' => $token,
            'signature' => hash_hmac('sha256', $timestamp.$token, self::MAILGUN_KEY),
        ], $fields));

        return $this->server->dispatch($request);
    }

    private function postmark(array $fields = []): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', '/escalated/v1/inbound/postmark');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('X-Postmark-Token', self::POSTMARK_TOKEN);
        $request->set_body(wp_json_encode(array_merge([
            'From' => self::SENDER,
            'FromFull' => ['Email' => self::SENDER, 'Name' => 'Jane Customer'],
            'To' => 'help@'.self::DOMAIN,
            'ToFull' => [['Email' => 'help@'.self::DOMAIN, 'Name' => '']],
            'Subject' => 'Printer is on fire',
            'TextBody' => 'It is still on fire.',
            'HtmlBody' => '<p>It is still on fire.</p>',
            'MessageID' => wp_generate_uuid4(),
            'Headers' => [['Name' => 'Message-ID', 'Value' => '<postmark-1@mail.customer.example>']],
            'Attachments' => [],
        ], $fields)));

        return $this->server->dispatch($request);
    }

    private function ses(string $from = 'Jane Customer <'.self::SENDER.'>'): WP_REST_Response
    {
        $mime = implode("\r\n", [
            'From: '.$from,
            'To: help@'.self::DOMAIN,
            'Subject: Printer is on fire',
            'Message-ID: <ses-1@mail.customer.example>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'It is still on fire.',
            '',
        ]);

        $message = [
            'notificationType' => 'Received',
            'mail' => [
                'source' => self::SENDER,
                'destination' => ['help@'.self::DOMAIN],
                'messageId' => 'o3vrnil0e2ic28trm7dfhrc2v0clambfsvlkqo81',
                'commonHeaders' => [
                    'from' => [$from],
                    'to' => ['help@'.self::DOMAIN],
                    'subject' => 'Printer is on fire',
                    'messageId' => '<ses-1@mail.customer.example>',
                ],
            ],
            'receipt' => ['action' => ['type' => 'SNS', 'encoding' => 'UTF8', 'topicArn' => self::TOPIC_ARN]],
            'content' => $mime,
        ];

        return $this->sns_post($this->sns_sign([
            'Type' => 'Notification',
            'MessageId' => wp_generate_uuid4(),
            'TopicArn' => self::TOPIC_ARN,
            'Subject' => 'Amazon SES Email Receipt Notification',
            'Message' => wp_json_encode($message),
            'Timestamp' => gmdate('Y-m-d\TH:i:s.000\Z'),
            'SignatureVersion' => '1',
            'SigningCertURL' => self::CERT_URL,
        ]));
    }

    /**
     * Sign an SNS message (SignatureVersion 1) with the test key.
     */
    private function sns_sign(array $message): array
    {
        $fields = $message['Type'] === 'Notification'
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

        $string_to_sign = '';
        foreach ($fields as $field) {
            if (isset($message[$field])) {
                $string_to_sign .= $field."\n".$message[$field]."\n";
            }
        }

        openssl_sign($string_to_sign, $signature, self::$private_key, OPENSSL_ALGO_SHA1);
        $message['Signature'] = base64_encode($signature);

        return $message;
    }

    private function sns_post(array $payload): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', '/escalated/v1/inbound/ses');
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('x-amz-sns-message-type', $payload['Type']);
        $request->set_body(wp_json_encode($payload));

        return $this->server->dispatch($request);
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A guest ticket opened by the sender, so the sender's replies are accepted.
     */
    private function existing_ticket(): object
    {
        return (new TicketService)->create_guest([
            'subject' => 'Printer is on fire',
            'description' => 'Smoke everywhere.',
            'channel' => 'web',
            'guest_name' => 'Jane Customer',
            'guest_email' => self::SENDER,
        ]);
    }

    /**
     * Agent replies on, an agent and a guest ticket.
     *
     * @return array{0: object, 1: int}
     */
    private function agent_reply_setup(): array
    {
        Setting::set('agent_replies_enabled', '1');
        $agent_id = $this->factory->user->create(['role' => 'escalated_agent', 'user_email' => 'dana@agents.example']);

        return [$this->existing_ticket(), $agent_id];
    }

    /**
     * Without a secret, the unsigned Message-ID and subject paths are used.
     */
    private function without_reply_secret(): void
    {
        delete_option('escalated_email_inbound_secret');
    }

    private function set_status(object $ticket, string $status): void
    {
        Escalated::db()->update(Ticket::table(), ['status' => $status], ['id' => (int) $ticket->id]);
    }

    private function ticket_count(): int
    {
        return (int) Escalated::db()->get_var('SELECT COUNT(*) FROM '.Ticket::table());
    }

    private function latest_ticket(): object
    {
        return Escalated::db()->get_row('SELECT * FROM '.Ticket::table().' ORDER BY id DESC LIMIT 1');
    }

    private function reply_count(object $ticket): int
    {
        return (int) Escalated::db()->get_var(Escalated::db()->prepare(
            'SELECT COUNT(*) FROM '.Reply::table().' WHERE ticket_id = %d',
            $ticket->id
        ));
    }
}
