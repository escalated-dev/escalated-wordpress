<?php

namespace Escalated\Mail;

use Escalated\Models\Setting;
use RuntimeException;

class ImapMailbox
{
    private const MAX_BYTES = 10485760;

    public static function configured(): bool
    {
        $host = (string) Setting::get('inbound_email_server');
        $port = Setting::get_int('inbound_email_port', 993);

        return filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && $port > 0 && $port <= 65535
            && in_array(Setting::get('inbound_email_encryption', 'ssl'), ['ssl', 'tls'], true)
            && (string) Setting::get('inbound_email_username') !== ''
            && (string) Setting::get('inbound_email_password') !== '';
    }

    public function poll(callable $deliver): void
    {
        if (! function_exists('imap_open') || ! self::configured()) {
            return;
        }

        $folder = sprintf('{%s:%d/imap/%s/validate-cert}INBOX',
            Setting::get('inbound_email_server'), Setting::get_int('inbound_email_port', 993),
            Setting::get('inbound_email_encryption', 'ssl'));
        $user = Setting::get('inbound_email_username');
        $connection = @imap_open($folder, $user, Setting::get('inbound_email_password'), 0, 1);
        try {
            if (! $connection) {
                do_action('escalated_imap_error', 'connection', null);

                return;
            }
            $status = imap_status($connection, $folder, SA_UIDVALIDITY);
            if (empty($status->uidvalidity)) {
                do_action('escalated_imap_error', 'mailbox', null);

                return;
            }

            $uids = imap_search($connection, 'UNSEEN UNDELETED', SE_UID) ?: [];
            // Rotate the window so a backlog of failed messages cannot block new mail.
            $offset = (int) get_option('escalated_imap_offset', 0);
            if ($offset >= count($uids)) {
                $offset = 0;
            }
            $remaining = 0;
            foreach (array_slice($uids, $offset, 20) as $uid) {
                try {
                    $summary = imap_fetch_overview($connection, (string) $uid, FT_UID);
                    if (empty($summary[0]->size) || $summary[0]->size > self::MAX_BYTES) {
                        throw new RuntimeException;
                    }
                    $structure = imap_fetchstructure($connection, $uid, FT_UID);
                    $fetch = static fn ($part) => imap_fetchbody($connection, $uid, $part, FT_UID | FT_PEEK);
                    $headers = $fetch('0');
                    if (! $structure || ! $headers) {
                        throw new RuntimeException;
                    }
                    $key = hash('sha256', implode("\0", [$folder, $user, $status->uidvalidity, $uid]));
                    $message = self::parse($headers, $structure, $fetch, "<imap-$key@escalated.local>");
                    if ($deliver($message) && imap_setflag_full($connection, (string) $uid, '\\Seen', ST_UID)) {
                        continue;
                    }
                } catch (RuntimeException $e) {
                    // A malformed or unavailable message must not stop the rest of the batch.
                }
                do_action('escalated_imap_error', 'delivery', $uid);
                $remaining++;
            }
            update_option('escalated_imap_offset', $offset + $remaining, false);
        } finally {
            if ($connection) {
                imap_close($connection);
            }
            imap_errors();
            imap_alerts();
        }
    }

    /** Read the first authentication result and keep every delivery address. */
    public static function parse(string $raw, object $structure, callable $fetch, string $fallback): Inbound_Message
    {
        $ordered = $headers = [];
        foreach (preg_split('/\r?\n/', preg_replace('/\r?\n[ \t]+/', ' ', $raw)) as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            $value = trim($value);
            $ordered[] = [$name, $value];
            if (isset($headers[$name]) && in_array($name, ['to', 'delivered-to', 'x-original-to'], true)) {
                $headers[$name] .= ', '.$value;
            } elseif ($name === 'from' && isset($headers[$name])) {
                throw new RuntimeException;
            } else {
                $headers[$name] ??= $value;
            }
        }
        $parsed = imap_rfc822_parse_headers($raw);
        $sender = $parsed->from[0] ?? null;
        $email = ($sender->mailbox ?? '').'@'.($sender->host ?? '');
        if (count($parsed->from ?? []) !== 1 || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException;
        }
        $id = $headers['message-id'] ?? '';
        $message = new Inbound_Message(
            fromEmail: $email,
            fromName: isset($sender->personal) ? self::decode($sender->personal) : null,
            toEmail: isset($parsed->to[0]->host) ? $parsed->to[0]->mailbox.'@'.$parsed->to[0]->host : '',
            subject: self::decode($headers['subject'] ?? ''),
            bodyText: null,
            bodyHtml: null,
            messageId: strlen($id) <= 255 && preg_match('/^<?[^\s<>]+@[^<>\s]+>?$/D', $id) ? $id : $fallback,
            inReplyTo: $headers['in-reply-to'] ?? null,
            references: $headers['references'] ?? null,
            headers: $headers,
            authentication: Sender_Authentication::from_ordered_headers($ordered),
        );
        self::read_part($message, $structure, $fetch, '');

        return $message;
    }

    private static function decode(string $value): string
    {
        return str_contains($value, '=?') && function_exists('iconv_mime_decode')
            ? (iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') ?: $value)
            : $value;
    }

    private static function read_part(Inbound_Message $message, object $part, callable $fetch, string $path): void
    {
        if ($part->type === 1) {
            foreach ($part->parts as $i => $child) {
                self::read_part($message, $child, $fetch, ($path === '' ? '' : $path.'.').($i + 1));
            }

            return;
        }

        $body = $fetch($path ?: '1');
        if ($body === false) {
            throw new RuntimeException;
        }
        $body = match ($part->encoding) {
            3 => base64_decode($body, true),
            4 => quoted_printable_decode($body),
            default => $body,
        };
        if ($body === false) {
            throw new RuntimeException;
        }
        $params = [];
        foreach (array_merge($part->parameters ?? [], $part->dparameters ?? []) as $param) {
            $params[strtolower($param->attribute)] = $param->value;
        }
        $name = $params['filename'] ?? $params['name'] ?? null;
        $subtype = strtolower($part->subtype ?? '');
        if ($name || strcasecmp($part->disposition ?? '', 'attachment') === 0) {
            $type = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video'][$part->type] ?? 'application';
            $message->attachments[] = ['name' => self::decode($name ?: 'attachment'), 'type' => $type.'/'.$subtype, 'content' => $body, 'size' => strlen($body)];
        } elseif ($part->type === 0) {
            if (function_exists('iconv') && isset($params['charset']) && strcasecmp($params['charset'], 'utf-8') !== 0) {
                $body = @iconv($params['charset'], 'UTF-8', $body) ?: $body;
            }
            if ($subtype === 'plain') {
                $message->bodyText ??= $body;
            } elseif ($subtype === 'html') {
                $message->bodyHtml ??= $body;
            }
        }
    }
}
