<?php

namespace Escalated\Mail;

class Inbound_Message
{
    /**
     * @param  array|null  $authentication  Sender-authentication results from the receiving server, shaped as
     *                                      Sender_Authentication describes (spf, dkim, dmarc, ...), or null when
     *                                      the adapter has none.
     */
    public function __construct(
        public string $fromEmail,
        public ?string $fromName,
        public string $toEmail,
        public string $subject,
        public ?string $bodyText,
        public ?string $bodyHtml,
        public ?string $messageId = null,
        public ?string $inReplyTo = null,
        public ?string $references = null,
        public array $headers = [],
        public array $attachments = [],
        public ?array $authentication = null,
    ) {}

    /**
     * Every address this message was delivered to, as far as we can tell:
     * the adapter's recipient, then the To, Delivered-To and X-Original-To
     * headers, in that order, without duplicates (compared ignoring case;
     * the first spelling is kept).
     *
     * @return list<string>
     */
    public function recipient_addresses(): array
    {
        $values = [$this->toEmail];
        foreach ($this->headers as $name => $value) {
            if (in_array(strtolower((string) $name), ['to', 'delivered-to', 'x-original-to'], true)) {
                $values = array_merge($values, is_array($value) ? $value : [$value]);
            }
        }

        $addresses = [];
        foreach ($values as $value) {
            if (is_scalar($value) && preg_match_all('/[^\s<>,;:"\'()]+@[^\s<>,;:"\'()]+/', (string) $value, $matches)) {
                foreach ($matches[0] as $address) {
                    $addresses[strtolower($address)] ??= $address;
                }
            }
        }

        return array_values($addresses);
    }

    /** The domain of the From address, lower-cased. */
    public function from_domain(): string
    {
        $at = strrpos($this->fromEmail, '@');

        return $at === false ? '' : strtolower(trim(substr($this->fromEmail, $at + 1)));
    }

    public function get_body(): string
    {
        if (! empty($this->bodyText)) {
            return $this->bodyText;
        }
        if (! empty($this->bodyHtml)) {
            return wp_strip_all_tags($this->bodyHtml);
        }

        return '';
    }

    public function get_raw_headers_string(): ?string
    {
        if (empty($this->headers)) {
            return null;
        }
        $lines = [];
        foreach ($this->headers as $key => $value) {
            $lines[] = "{$key}: {$value}";
        }

        return implode("\r\n", $lines);
    }
}
