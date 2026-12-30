<?php

namespace Escalated\Services;

use Escalated\Support\SecretBox;
use Escalated\Support\SsoException;

/**
 * Finishes a SAML sign-in only in the browser that started it, as
 * escalated-laravel's SsoHandoff.
 *
 * The identity provider answers with a cross-site POST, which carries no
 * SameSite=Lax cookie. So the ACS checks the answer and seals the identity
 * into a link, and the page behind that link, a GET with the cookies, signs in
 * only if this browser started the request the answer is for. Each started
 * sign-in has a cookie of its own, so tabs do not get in each other's way.
 */
class SsoHandoff
{
    /** Seconds the sealed link works. */
    public const LINK_TTL = 120;

    public const COOKIE_PREFIX = 'escalated_sso_saml_';

    private const CONTEXT = 'sso-handoff';

    /** How long the cookie of a started sign-in is kept, in seconds. */
    public const COOKIE_TTL = SsoService::SAML_REQUEST_TTL + self::LINK_TTL;

    /** The cookie that says this browser started the request with this ID. */
    public static function cookie(string $request_id): string
    {
        return self::COOKIE_PREFIX.substr(hash('sha256', $request_id), 0, 32);
    }

    /** @param  array{email: string, name: string, role: string}  $identity */
    public static function seal(string $request_id, array $identity): string
    {
        // The link has to fit in a URL. A role this long names none of ours.
        $identity['name'] = mb_substr($identity['name'], 0, 255);
        $identity['role'] = strlen($identity['role']) <= 255 ? $identity['role'] : '';

        return SecretBox::seal((string) wp_json_encode([
            'id' => $request_id,
            'expires' => time() + self::LINK_TTL,
            'identity' => $identity,
        ]), self::CONTEXT);
    }

    /**
     * The identity in a sealed link, once, in the browser that started the
     * sign-in. The cookie is left to expire: its request is used up.
     *
     * @param  array<string, mixed>  $cookies  The request's cookies.
     * @return array{email: string, name: string, role: string}
     *
     * @throws SsoException
     */
    public static function open(string $sealed, array $cookies): array
    {
        $data = json_decode((string) SecretBox::open($sealed, self::CONTEXT), true);
        if (! is_array($data) || (int) ($data['expires'] ?? 0) < time()) {
            throw new SsoException('SSO refused: the sign-in link is not valid or has expired.');
        }
        if (! isset($cookies[self::cookie((string) $data['id'])])) {
            throw new SsoException('SSO refused: this browser did not start the sign-in.');
        }
        if (! (new SsoMessageIds)->claim('handoff', hash('sha256', (string) $data['id']), (int) $data['expires'] + 1)) {
            throw new SsoException('SSO refused: the sign-in link was already used.');
        }

        return $data['identity'];
    }
}
