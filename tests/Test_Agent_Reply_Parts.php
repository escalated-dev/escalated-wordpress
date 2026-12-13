<?php

/**
 * The pure parts of agent reply by email (docs/agent-email-replies.md):
 * the signed agent Reply-To, sender authentication and quoted-history
 * stripping. Ported from escalated-laravel's AgentReplyToTest,
 * SenderAuthenticationTest and QuotedReplyTest.
 */

use Escalated\Mail\Mailgun_Adapter;
use Escalated\Mail\Message_Id_Util;
use Escalated\Mail\Postmark_Adapter;
use Escalated\Mail\Quoted_Reply;
use Escalated\Mail\Sender_Authentication;
use Escalated\Mail\Ses_Adapter;

class Test_Agent_Reply_Parts extends WP_UnitTestCase
{
    private const GOOGLE_RESULTS = 'mx.google.com; dkim=pass header.i=@example.com header.s=s1 header.b=abc; '
        .'spf=pass (google.com: domain of dana@example.com designates 192.0.2.1 as permitted sender) smtp.mailfrom=dana@example.com; '
        .'dmarc=pass (p=REJECT sp=REJECT dis=NONE) header.from=example.com';

    // =========================================================================
    // Agent Reply-To
    // =========================================================================

    public function test_builds_an_agent_reply_to_bound_to_the_ticket_and_the_user(): void
    {
        $address = Message_Id_Util::build_agent_reply_to(42, 7, 'secret', 'support.example.com');
        $expected_mac = substr(hash_hmac('sha256', '42|7|agent', 'secret'), 0, 16);

        $this->assertSame("reply+42.a7.{$expected_mac}@support.example.com", $address);
        $this->assertSame([42, '7'], Message_Id_Util::verify_agent_reply_to($address, 'secret'));
        $this->assertTrue(Message_Id_Util::is_agent_reply_to($address));
    }

    /**
     * @dataProvider other_user_ids
     */
    public function test_accepts_uuid_and_ulid_user_ids_and_keeps_their_spelling(string $user_id): void
    {
        $address = Message_Id_Util::build_agent_reply_to(5, $user_id, 'secret', 'd.test');

        $this->assertSame([5, $user_id], Message_Id_Util::verify_agent_reply_to($address, 'secret'));
    }

    public function other_user_ids(): array
    {
        return [
            'uuid' => ['9b2f3c1e-2d4a-4b8e-9f00-1a2b3c4d5e6f'],
            'ulid' => ['01HZX3M4N5P6Q7R8S9T0VWXYZA'],
        ];
    }

    public function test_refuses_a_user_id_that_cannot_be_written_into_an_address(): void
    {
        $this->assertNull(Message_Id_Util::build_agent_reply_to(5, 'a.b@c', 'secret', 'd.test'));
    }

    public function test_rejects_a_tampered_or_re_pointed_agent_reply_to(): void
    {
        $address = Message_Id_Util::build_agent_reply_to(42, 7, 'secret', 'd.test');
        $mac = substr(explode('@', $address)[0], -16);

        $this->assertNull(Message_Id_Util::verify_agent_reply_to("reply+42.a8.{$mac}@d.test", 'secret'));
        $this->assertNull(Message_Id_Util::verify_agent_reply_to("reply+43.a7.{$mac}@d.test", 'secret'));
        $this->assertNull(Message_Id_Util::verify_agent_reply_to('reply+42.a7.0000000000000000@d.test', 'secret'));
        $this->assertNull(Message_Id_Util::verify_agent_reply_to($address, 'other-secret'));
        $this->assertNull(Message_Id_Util::verify_agent_reply_to($address, ''));
        // Shortened MACs are not accepted.
        $this->assertNull(Message_Id_Util::verify_agent_reply_to('reply+42.a7.'.substr($mac, 0, 8).'@d.test', 'secret'));
    }

    public function test_accepts_an_upper_cased_mac_as_some_servers_change_case(): void
    {
        $address = Message_Id_Util::build_agent_reply_to(42, 7, 'secret', 'd.test');

        $this->assertSame([42, '7'], Message_Id_Util::verify_agent_reply_to(strtoupper($address), 'secret'));
    }

    public function test_keeps_the_requester_format_and_the_agent_format_apart(): void
    {
        $requester = Message_Id_Util::build_reply_to(42, 'secret', 'd.test');
        $agent = Message_Id_Util::build_agent_reply_to(42, 7, 'secret', 'd.test');

        $this->assertFalse(Message_Id_Util::is_agent_reply_to($requester));
        $this->assertNull(Message_Id_Util::verify_agent_reply_to($requester, 'secret'));
        $this->assertNull(Message_Id_Util::verify_reply_to($agent, 'secret'));
        $this->assertSame(42, Message_Id_Util::verify_reply_to($requester, 'secret'));
    }

    // =========================================================================
    // Sender authentication
    // =========================================================================

    public function test_parses_an_authentication_results_header(): void
    {
        $result = Sender_Authentication::from_authentication_results(self::GOOGLE_RESULTS);

        $this->assertSame([
            'source' => 'authentication-results',
            'authserv_id' => 'mx.google.com',
            'spf' => 'pass',
            'spf_domain' => 'example.com',
            'dkim' => 'pass',
            'dkim_domains' => ['example.com'],
            'dmarc' => 'pass',
            'dmarc_domain' => 'example.com',
        ], $result);
    }

    public function test_passes_when_dmarc_passes_for_the_from_domain(): void
    {
        $result = Sender_Authentication::from_authentication_results(self::GOOGLE_RESULTS);

        $this->assertTrue(Sender_Authentication::passes($result, 'example.com', ['mx.google.com']));
        $this->assertFalse(Sender_Authentication::passes($result, 'other.test', ['mx.google.com']));
    }

    /**
     * @dataProvider spf_and_dkim_cases
     */
    public function test_passes_without_dmarc_only_when_spf_and_dkim_both_pass_aligned(string $header, bool $passes): void
    {
        $this->assertSame($passes, Sender_Authentication::passes(Sender_Authentication::from_authentication_results($header), 'example.com', ['mx.test']));
    }

    public function spf_and_dkim_cases(): array
    {
        return [
            'both aligned' => ['mx.test; spf=pass smtp.mailfrom=bounce.example.com; dkim=pass header.d=example.com; dmarc=none', true],
            'dkim for another domain' => ['mx.test; spf=pass smtp.mailfrom=example.com; dkim=pass header.d=esp.test; dmarc=none', false],
            'spf for another domain' => ['mx.test; spf=pass smtp.mailfrom=esp.test; dkim=pass header.d=example.com', false],
            'spf softfail' => ['mx.test; spf=softfail smtp.mailfrom=example.com; dkim=pass header.d=example.com', false],
            'no dkim' => ['mx.test; spf=pass smtp.mailfrom=example.com', false],
            'dmarc fail' => ['mx.test; spf=fail smtp.mailfrom=example.com; dkim=fail header.d=example.com; dmarc=fail header.from=example.com', false],
            'one of two signatures passes' => ['mx.test; dkim=fail header.d=esp.test; dkim=pass header.d=example.com; spf=pass smtp.mailfrom=example.com', true],
            'look-alike domain' => ['mx.test; spf=pass smtp.mailfrom=notexample.com; dkim=pass header.d=notexample.com', false],
        ];
    }

    public function test_fails_closed_without_results(): void
    {
        $this->assertSame(Sender_Authentication::RESULT_FAIL, Sender_Authentication::evaluate(null, 'example.com', ['mx.google.com']));
        $this->assertSame(Sender_Authentication::RESULT_NOT_CONFIGURED, Sender_Authentication::evaluate(null, 'example.com'));
        $this->assertNull(Sender_Authentication::from_authentication_results(''));
    }

    public function test_trusts_an_authentication_results_header_only_from_a_configured_authserv_id(): void
    {
        $result = Sender_Authentication::from_authentication_results(self::GOOGLE_RESULTS);

        // No list: nothing says the header is our own server's, so it never passes.
        $this->assertSame(Sender_Authentication::RESULT_NOT_CONFIGURED, Sender_Authentication::evaluate($result, 'example.com'));
        $this->assertFalse(Sender_Authentication::passes($result, 'example.com'));
        // Listed, but this header names another server.
        $this->assertSame(Sender_Authentication::RESULT_FAIL, Sender_Authentication::evaluate($result, 'example.com', ['mx.example.net']));
        $this->assertSame(Sender_Authentication::RESULT_PASS, Sender_Authentication::evaluate($result, 'example.com', ['mx.example.net', 'mx.google.com']));
    }

    public function test_uses_ses_verdicts_without_a_trusted_authserv_id(): void
    {
        $pass = Sender_Authentication::from_ses_receipt(['dmarcVerdict' => ['status' => 'PASS']], 'dana@example.com');
        $fail = Sender_Authentication::from_ses_receipt(['dmarcVerdict' => ['status' => 'FAIL']], 'dana@example.com');

        $this->assertSame(Sender_Authentication::RESULT_PASS, Sender_Authentication::evaluate($pass, 'example.com'));
        $this->assertSame(Sender_Authentication::RESULT_FAIL, Sender_Authentication::evaluate($fail, 'example.com'));
    }

    public function test_reads_ses_receipt_verdicts(): void
    {
        $result = Sender_Authentication::from_ses_receipt(
            ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'FAIL']],
            'bounce@example.com',
            ['v=1; a=rsa-sha256; d=example.com; s=s1; b=abc'],
        );

        $this->assertSame('ses', $result['source']);
        $this->assertSame(['pass', 'pass', 'fail'], [$result['spf'], $result['dkim'], $result['dmarc']]);
        $this->assertSame('example.com', $result['spf_domain']);
        $this->assertSame(['example.com'], $result['dkim_domains']);
        $this->assertTrue(Sender_Authentication::passes($result, 'example.com'));
    }

    public function test_does_not_guess_the_ses_dkim_domain_when_several_signatures_are_present(): void
    {
        $result = Sender_Authentication::from_ses_receipt(
            ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'GRAY']],
            'bounce@example.com',
            ['v=1; d=example.com; b=a', 'v=1; d=esp.test; b=b'],
        );

        $this->assertSame([], $result['dkim_domains']);
        $this->assertFalse(Sender_Authentication::passes($result, 'example.com'));
    }

    public function test_trusts_only_the_first_authentication_results_header_in_each_adapter(): void
    {
        $forged = 'attacker.test; dmarc=pass header.from=example.com';
        $real = 'mx.receiver.test; dmarc=fail header.from=example.com';

        $postmark_request = new WP_REST_Request('POST', '/escalated/v1/inbound/postmark');
        $postmark_request->set_header('Content-Type', 'application/json');
        $postmark_request->set_body(wp_json_encode([
            'FromFull' => ['Email' => 'dana@example.com'], 'ToFull' => [['Email' => 'support@d.test']], 'Subject' => 'x', 'TextBody' => 'x',
            'Headers' => [['Name' => 'Authentication-Results', 'Value' => $real], ['Name' => 'Authentication-Results', 'Value' => $forged]],
        ]));
        $postmark = (new Postmark_Adapter)->parse_request($postmark_request);

        $mailgun_request = new WP_REST_Request('POST', '/escalated/v1/inbound/mailgun');
        $mailgun_request->set_body_params([
            'from' => 'dana@example.com', 'recipient' => 'support@d.test', 'subject' => 'x', 'body-plain' => 'x',
            'message-headers' => wp_json_encode([['Authentication-Results', $real], ['Authentication-Results', $forged]]),
        ]);
        $mailgun = (new Mailgun_Adapter)->parse_request($mailgun_request);

        foreach ([$postmark->authentication, $mailgun->authentication] as $result) {
            $this->assertSame('fail', $result['dmarc']);
            $this->assertSame('mx.receiver.test', $result['authserv_id']);
        }
    }

    public function test_missing_ses_verdicts_ignore_the_header_trust_list(): void
    {
        $message = ['mail' => ['source' => 'dana@example.com'], 'receipt' => []];
        $request = new WP_REST_Request('POST', '/escalated/v1/inbound/ses');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['Type' => 'Notification', 'Message' => wp_json_encode($message)]));
        $parsed = (new Ses_Adapter)->parse_request($request);

        $this->assertSame(Sender_Authentication::RESULT_NOT_CONFIGURED, Sender_Authentication::evaluate($parsed->authentication, 'example.com', ['mx.example.com']));
    }

    public function test_reads_ses_verdicts_from_a_notification_and_ignores_headers_inside_the_message(): void
    {
        $message = wp_json_encode([
            'mail' => [
                'source' => 'dana@example.com',
                'destination' => ['support@d.test'],
                'headers' => [['name' => 'Authentication-Results', 'value' => 'attacker.test; dmarc=pass header.from=example.com']],
                'commonHeaders' => ['from' => ['dana@example.com'], 'to' => ['support@d.test'], 'subject' => 'x'],
            ],
            'receipt' => ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'FAIL'], 'dmarcVerdict' => ['status' => 'FAIL']],
        ]);

        $request = new WP_REST_Request('POST', '/escalated/v1/inbound/ses');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode(['Type' => 'Notification', 'Message' => $message]));
        $parsed = (new Ses_Adapter)->parse_request($request);

        $this->assertSame('ses', $parsed->authentication['source']);
        $this->assertSame(['fail', 'fail', 'pass'], [$parsed->authentication['dmarc'], $parsed->authentication['dkim'], $parsed->authentication['spf']]);
    }

    // =========================================================================
    // Quoted history
    // =========================================================================

    /**
     * @dataProvider plain_text_replies
     */
    public function test_keeps_only_the_new_text_of_a_plain_text_reply(string $fixture, string $expected): void
    {
        $this->assertSame($expected, Quoted_Reply::strip_text($this->fixture($fixture)));
    }

    public function plain_text_replies(): array
    {
        return [
            'Gmail, attribution wrapped over two lines' => ['gmail.txt', "I've reset the printer queue. Can you try again and let me know?\n\nDana"],
            'Apple Mail on iOS, quoted attribution' => ['apple-ios.txt', "Thanks, that fixed it.\n\nSent from my iPhone"],
            'Apple Mail on macOS' => ['apple-macos.txt', "Will do, I'll send the label today."],
            'Outlook, From/Sent block under a rule' => ['outlook.txt', "Hi Sam,\n\nThe replacement ships Monday.\n\nRegards,\nDana Agent"],
            'Outlook, Original Message line' => ['outlook-original-message.txt', 'Approved, go ahead with the refund.'],
        ];
    }

    public function test_the_crlf_fixtures_keep_their_line_endings(): void
    {
        $this->assertStringContainsString("\r\n", $this->fixture('gmail.txt'));
        $this->assertStringContainsString("\r\n", $this->fixture('outlook.txt'));
    }

    public function test_cuts_at_the_marker_line_alone(): void
    {
        $this->assertSame('Sounds good.', Quoted_Reply::strip_text("Sounds good.\n\n##- Reply above this line -##\nOld text"));
        $this->assertSame('Ja.', Quoted_Reply::strip_text("Ja.\n> ##- Oberhalb dieser Zeile antworten -##\n> Alt"));
        $this->assertSame('##- Reply above this line -##', Quoted_Reply::marker_line());
    }

    public function test_leaves_a_body_without_quoted_history_unchanged(): void
    {
        $body = "Line one\n\nOn second thought, keep it open.\nThanks";

        $this->assertSame($body, Quoted_Reply::strip_text($body));
    }

    public function test_keeps_the_whole_body_when_nothing_is_above_the_quote_unless_told_not_to(): void
    {
        $body = "On Tue, Dec 9, 2026 at 10:15 AM Acme <a@b.c> wrote:\n> old\n\nMy answer below the quote.";

        $this->assertSame($body, Quoted_Reply::strip_text($body));
        $this->assertSame('', Quoted_Reply::strip_text($body, false));
    }

    /**
     * @dataProvider html_replies
     */
    public function test_keeps_the_formatting_above_the_cut_in_an_html_reply(string $fixture, array $kept, array $removed): void
    {
        $html = Quoted_Reply::strip_html($this->fixture($fixture));

        foreach ($kept as $fragment) {
            $this->assertStringContainsString($fragment, $html);
        }
        foreach ($removed as $fragment) {
            $this->assertStringNotContainsString($fragment, $html);
        }
    }

    public function html_replies(): array
    {
        return [
            'Gmail' => ['gmail.html', ['<b>Can you try again</b>', 'Dana'], ['gmail_quote', 'wrote:', 'Reply above this line', 'still smoking']],
            'Outlook' => ['outlook.html', ['<i>Monday</i>', 'Dana'], ['From:', 'divRplyFwdMsg', 'Reply above this line', 'ESC-00042']],
            'Apple Mail' => ['apple.html', ['<u>fixed</u>', 'Sent from my iPhone'], ['wrote:', 'blockquote', 'Reply above this line']],
        ];
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/fixtures/email-replies/'.$name);
    }
}
