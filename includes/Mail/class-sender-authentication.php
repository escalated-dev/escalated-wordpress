<?php

namespace Escalated\Mail;

/**
 * Sender-authentication results for an inbound message, and the rule an
 * agent's emailed reply must pass.
 *
 * Adapters fill Inbound_Message::$authentication with the array
 * these helpers build:
 *
 *     [
 *         'source' => 'ses' | 'authentication-results',
 *         'authserv_id' => 'mx.example.com' | null,  // header source only
 *         'spf' => 'pass' | 'fail' | 'softfail' | 'neutral' | 'none' | ... | null,
 *         'spf_domain' => 'bounce.example.com' | null,  // smtp.mailfrom domain
 *         'dkim' => 'pass' | 'fail' | ... | null,
 *         'dkim_domains' => ['example.com'],             // d= of passing signatures
 *         'dmarc' => 'pass' | 'fail' | ... | null,
 *         'dmarc_domain' => 'example.com' | null,        // header.from
 *     ]
 *
 * Which results count ({@see evaluate()}): SES verdicts always; an
 * Authentication-Results header only when its authserv-id is on the
 * configured trusted list, so with no list set, header results never pass.
 *
 * The rule: DMARC passes, or SPF and DKIM both pass for domains aligned
 * with the From domain. "Aligned" here is the From domain itself or a
 * subdomain of it, which is how DMARC's relaxed mode treats the common
 * case without needing the public suffix list.
 */
final class Sender_Authentication
{
    public const SOURCE_SES = 'ses';

    public const SOURCE_HEADER = 'authentication-results';

    /**
     * Parse one Authentication-Results header value (RFC 8601).
     *
     * Only pass the first such header on the message: the receiving MTA
     * adds its own at the top, and anything below it came with the message
     * and could have been written by the sender. Even the first one is only
     * trusted once its authserv-id is configured (see evaluate()), because
     * not every provider adds a header of its own.
     */
    public static function from_authentication_results(?string $header): ?array
    {
        if ($header === null || trim($header) === '') {
            return null;
        }

        $header = self::strip_comments($header);
        $parts = array_map('trim', explode(';', $header));
        $authserv_id = strtolower((string) preg_split('/\s+/', array_shift($parts) ?? '')[0]);

        $result = [
            'source' => self::SOURCE_HEADER,
            'authserv_id' => $authserv_id !== '' ? $authserv_id : null,
            'spf' => null,
            'spf_domain' => null,
            'dkim' => null,
            'dkim_domains' => [],
            'dmarc' => null,
            'dmarc_domain' => null,
        ];

        foreach ($parts as $part) {
            if (! preg_match('/^([a-z0-9_-]+)\s*=\s*([a-z0-9_-]+)(.*)$/is', $part, $m)) {
                continue;
            }
            $method = strtolower($m[1]);
            $value = strtolower($m[2]);
            $properties = self::properties($m[3]);

            if ($method === 'spf' && $result['spf'] === null) {
                $result['spf'] = $value;
                $result['spf_domain'] = self::domain_of($properties['smtp.mailfrom'] ?? $properties['smtp.helo'] ?? null);
            } elseif ($method === 'dkim') {
                // A message can carry several signatures; any one that
                // passes counts, and its domain is what alignment checks.
                if ($value === 'pass') {
                    $domain = self::domain_of($properties['header.d'] ?? $properties['header.i'] ?? null);
                    if ($domain !== null) {
                        $result['dkim_domains'][] = $domain;
                    }
                    $result['dkim'] = 'pass';
                } elseif ($result['dkim'] === null) {
                    $result['dkim'] = $value;
                }
            } elseif ($method === 'dmarc' && $result['dmarc'] === null) {
                $result['dmarc'] = $value;
                $result['dmarc_domain'] = self::domain_of($properties['header.from'] ?? null);
            }
        }

        $result['dkim_domains'] = array_values(array_unique($result['dkim_domains']));

        return $result;
    }

    /**
     * Build results from an SES receipt (receipt.spfVerdict.status and so
     * on). SES signs the SNS notification, so these verdicts are trusted.
     *
     * SES reports verdicts without domains. The SPF domain is taken from
     * the envelope sender (mail.source). A DKIM domain is recorded only
     * when the message carries exactly one DKIM-Signature, so the passing
     * signature is known to be that one.
     *
     * @param  array<string, mixed>  $receipt  The SES `receipt` object.
     * @param  string|null  $envelope_from  mail.source.
     * @param  list<string>  $dkim_signatures  Every DKIM-Signature header value.
     */
    public static function from_ses_receipt(array $receipt, ?string $envelope_from, array $dkim_signatures = []): ?array
    {
        $status = fn (string $key): ?string => isset($receipt[$key]['status']) && is_string($receipt[$key]['status'])
            ? strtolower($receipt[$key]['status'])
            : null;

        $spf = $status('spfVerdict');
        $dkim = $status('dkimVerdict');
        $dmarc = $status('dmarcVerdict');

        if ($spf === null && $dkim === null && $dmarc === null) {
            return null;
        }

        $dkim_domains = [];
        if ($dkim === 'pass' && count($dkim_signatures) === 1
            && preg_match('/(?:^|;)\s*d\s*=\s*([^;\s]+)/i', (string) $dkim_signatures[0], $m)) {
            $dkim_domains[] = strtolower(rtrim($m[1], '.'));
        }

        return [
            'source' => self::SOURCE_SES,
            'authserv_id' => null,
            'spf' => $spf,
            'spf_domain' => self::domain_of($envelope_from),
            'dkim' => $dkim,
            'dkim_domains' => $dkim_domains,
            'dmarc' => $dmarc,
            'dmarc_domain' => null,
        ];
    }

    /**
     * Find the first Authentication-Results header in an ordered list of
     * [name, value] pairs (top of the message first) and parse it.
     *
     * @param  iterable<array{0: string, 1: string}>  $ordered_headers
     */
    public static function from_ordered_headers(iterable $ordered_headers): ?array
    {
        foreach ($ordered_headers as [$name, $value]) {
            if (strcasecmp(trim((string) $name), 'Authentication-Results') === 0) {
                return self::from_authentication_results((string) $value);
            }
        }

        return null;
    }

    /** The sender is proven for the From domain. */
    public const RESULT_PASS = 'pass';

    /** The results are trusted but do not prove the sender, or are missing. */
    public const RESULT_FAIL = 'fail';

    /**
     * Header results (Postmark, Mailgun, IMAP) with no trusted authserv-id
     * configured: nothing says which Authentication-Results header our own
     * side wrote, so none is trusted.
     */
    public const RESULT_NOT_CONFIGURED = 'not_configured';

    /**
     * Judge the sender of a message.
     *
     * SES receipt verdicts come from Amazon in a signed notification and
     * are always used. An Authentication-Results header is only trusted
     * when $trusted_authserv_ids is set and names the header's authserv-id:
     * a provider that adds no header of its own would otherwise pass on a
     * header the sender wrote. With the list empty, header results (and
     * missing results) give RESULT_NOT_CONFIGURED.
     *
     * Passing means DMARC passed (for the From domain, when the result
     * names one), or SPF and DKIM both passed with domains aligned to the
     * From domain (equal, or a subdomain of it).
     *
     * @param  list<string>  $trusted_authserv_ids  Lower-cased.
     * @return self::RESULT_*
     */
    public static function evaluate(?array $authentication, string $from_domain, array $trusted_authserv_ids = []): string
    {
        if (($authentication['source'] ?? null) === self::SOURCE_SES
            && ! isset($authentication['spf']) && ! isset($authentication['dkim']) && ! isset($authentication['dmarc'])) {
            return self::RESULT_NOT_CONFIGURED;
        }

        if (($authentication['source'] ?? null) !== self::SOURCE_SES) {
            if ($trusted_authserv_ids === []) {
                return self::RESULT_NOT_CONFIGURED;
            }
            if ($authentication === null
                || ! in_array(strtolower((string) ($authentication['authserv_id'] ?? '')), $trusted_authserv_ids, true)) {
                return self::RESULT_FAIL;
            }
        }

        return self::results_pass($authentication, $from_domain) ? self::RESULT_PASS : self::RESULT_FAIL;
    }

    /** Shorthand for evaluate() === RESULT_PASS. */
    public static function passes(?array $authentication, string $from_domain, array $trusted_authserv_ids = []): bool
    {
        return self::evaluate($authentication, $from_domain, $trusted_authserv_ids) === self::RESULT_PASS;
    }

    private static function results_pass(array $authentication, string $from_domain): bool
    {
        $from_domain = strtolower(trim($from_domain));
        if ($from_domain === '') {
            return false;
        }

        if (($authentication['dmarc'] ?? null) === 'pass') {
            $dmarc_domain = $authentication['dmarc_domain'] ?? null;

            return $dmarc_domain === null || self::aligned($dmarc_domain, $from_domain);
        }

        if (($authentication['spf'] ?? null) !== 'pass' || ($authentication['dkim'] ?? null) !== 'pass') {
            return false;
        }

        $spf_domain = $authentication['spf_domain'] ?? null;
        if ($spf_domain === null || ! self::aligned($spf_domain, $from_domain)) {
            return false;
        }

        foreach ((array) ($authentication['dkim_domains'] ?? []) as $dkim_domain) {
            if (self::aligned((string) $dkim_domain, $from_domain)) {
                return true;
            }
        }

        return false;
    }

    /** The authenticated domain is the From domain or a subdomain of it. */
    public static function aligned(string $authenticated_domain, string $from_domain): bool
    {
        $authenticated_domain = strtolower(rtrim(trim($authenticated_domain), '.'));
        $from_domain = strtolower(rtrim(trim($from_domain), '.'));

        return $authenticated_domain !== '' && $from_domain !== ''
            && ($authenticated_domain === $from_domain || str_ends_with($authenticated_domain, '.'.$from_domain));
    }

    /** The domain part of an address, `@domain`, or a bare domain. */
    public static function domain_of(?string $value): ?string
    {
        $value = trim((string) $value, " \t\"<>");
        if ($value === '') {
            return null;
        }
        $at = strrpos($value, '@');
        $domain = strtolower(rtrim($at !== false ? substr($value, $at + 1) : $value, '.'));

        return $domain !== '' ? $domain : null;
    }

    /** @return array<string, string> property => value, e.g. header.d => example.com */
    private static function properties(string $text): array
    {
        $properties = [];
        if (preg_match_all('/([a-z]+\.[a-z0-9_-]+)\s*=\s*("[^"]*"|[^\s;]+)/i', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $properties[strtolower($match[1])] ??= trim($match[2], '"');
            }
        }

        return $properties;
    }

    /** Remove RFC 5322 comments, e.g. "(sender IP is 192.0.2.1)". */
    private static function strip_comments(string $value): string
    {
        $out = '';
        $depth = 0;
        $quoted = false;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '\\' && $i + 1 < $length) {
                if ($depth === 0) {
                    $out .= $char.$value[$i + 1];
                }
                $i++;

                continue;
            }
            if ($char === '"' && $depth === 0) {
                $quoted = ! $quoted;
            } elseif (! $quoted && $char === '(') {
                $depth++;

                continue;
            } elseif (! $quoted && $char === ')' && $depth > 0) {
                $depth--;

                continue;
            }
            if ($depth === 0) {
                $out .= $char;
            }
        }

        return $out;
    }
}
