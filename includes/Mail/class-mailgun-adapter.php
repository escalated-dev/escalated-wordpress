<?php

namespace Escalated\Mail;

class Mailgun_Adapter
{
    /**
     * Verify the Mailgun webhook request using HMAC-SHA256 signature.
     *
     * Validates the signature and enforces a 5-minute replay protection window.
     *
     * @param  \WP_REST_Request  $request  The incoming webhook request.
     * @return bool True if the request signature is valid, false otherwise.
     */
    public function verify_request(\WP_REST_Request $request): bool
    {
        $api_key = \Escalated\Models\Setting::get('mailgun_webhook_signing_key', '');
        if (empty($api_key)) {
            return false;
        }

        $timestamp = $request->get_param('timestamp');
        $token = $request->get_param('token');
        $signature = $request->get_param('signature');

        if (empty($timestamp) || empty($token) || empty($signature)) {
            return false;
        }

        // Replay protection: reject requests older than 5 minutes.
        if (abs(time() - (int) $timestamp) > 300) {
            return false;
        }

        $computed = hash_hmac('sha256', $timestamp.$token, $api_key);

        return hash_equals($computed, $signature);
    }

    /**
     * Parse a Mailgun webhook request into an Inbound_Message.
     *
     * @param  \WP_REST_Request  $request  The incoming webhook request.
     * @return Inbound_Message The parsed inbound message.
     */
    public function parse_request(\WP_REST_Request $request): Inbound_Message
    {
        $recipient = $request->get_param('recipient') ?? '';
        $subject = $request->get_param('subject') ?? '';
        $body_text = $request->get_param('body-plain');
        $body_html = $request->get_param('body-html');
        $message_id = $request->get_param('Message-Id');
        $in_reply_to = $request->get_param('In-Reply-To');
        $references = $request->get_param('References');

        // Parse headers from the message-headers JSON parameter.
        $headers = [];
        $ordered_headers = [];
        $raw_headers = $request->get_param('message-headers');
        if (! empty($raw_headers)) {
            $decoded = is_string($raw_headers) ? json_decode($raw_headers, true) : $raw_headers;
            if (is_array($decoded)) {
                foreach ($decoded as $header) {
                    if (is_array($header) && count($header) >= 2) {
                        $headers[$header[0]] = $header[1];
                        if (is_scalar($header[0]) && is_scalar($header[1])) {
                            $ordered_headers[] = [(string) $header[0], (string) $header[1]];
                        }
                    }
                }
            }
        }

        // `from` holds one header. When the message had several, or one that
        // names someone else, nobody is taken for the sender.
        $from = (string) ($request->get_param('from') ?? '');
        $sender = Address_Parser::sender($from);
        $received = array_values(array_filter($ordered_headers, static fn ($header) => strcasecmp(trim($header[0]), 'From') === 0));
        if ($received !== [] && (count($received) > 1 || strcasecmp(Address_Parser::sender($received[0][1])['email'], $sender['email']) !== 0)) {
            $sender = Address_Parser::unknown($from);
        }

        // Sender authentication from the first Authentication-Results
        // header in message-headers, which Mailgun sends in message order,
        // top first. Only that one is read: it is the one the receiving
        // server added, and later ones arrived with the message.
        $authentication = Sender_Authentication::from_ordered_headers($ordered_headers);

        // Parse attachments from file params.
        $attachments = $this->parse_attachments($request);

        return new Inbound_Message(
            fromEmail: $sender['email'],
            fromName: $sender['name'] !== '' ? $sender['name'] : null,
            toEmail: $recipient,
            subject: $subject,
            bodyText: $body_text,
            bodyHtml: $body_html,
            messageId: $message_id,
            inReplyTo: $in_reply_to,
            references: $references,
            headers: $headers,
            attachments: $attachments,
            authentication: $authentication,
        );
    }

    /**
     * Parse file attachments from the webhook request.
     *
     * @param  \WP_REST_Request  $request  The incoming webhook request.
     * @return array Array of attachment data arrays.
     */
    private function parse_attachments(\WP_REST_Request $request): array
    {
        $file_params = $request->get_file_params();
        $attachments = [];

        if (empty($file_params)) {
            return $attachments;
        }

        // Mailgun sends attachments as attachment-1, attachment-2, etc.
        foreach ($file_params as $key => $file) {
            if (strpos($key, 'attachment') !== 0) {
                continue;
            }
            if (! empty($file['tmp_name']) && is_uploaded_file($file['tmp_name'])) {
                // Read the upload now, so every adapter hands the service
                // attachment bytes in the same shape.
                $content = file_get_contents($file['tmp_name']);
                if ($content === false) {
                    continue;
                }

                $attachments[] = [
                    'name' => $file['name'] ?? 'attachment',
                    'type' => $file['type'] ?? 'application/octet-stream',
                    'content' => $content,
                    'size' => strlen($content),
                ];
            }
        }

        return $attachments;
    }
}
