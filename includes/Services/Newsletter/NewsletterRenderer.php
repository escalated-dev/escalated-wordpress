<?php

namespace Escalated\Services\Newsletter;

use Escalated\Models\Contact;
use Escalated\Models\Newsletter\Newsletter;
use Escalated\Models\Newsletter\NewsletterDelivery;
use Escalated\Models\Newsletter\NewsletterTemplate;

/**
 * Renders a newsletter delivery row to themed HTML. Mirrors the cross-backend
 * pattern: Markdown -> theme wrap -> click rewrite -> pixel injection.
 *
 * Markdown is host-pluggable via the `escalated_newsletter_markdown_renderer`
 * WordPress filter. The default fallback is a minimal escape+paragraph wrap.
 */
class NewsletterRenderer
{
    private const ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** The query parameter with a link's signature. Not `s`, which is WordPress's search. */
    public const SIGNATURE_PARAM = 'escalated_sig';

    /** A link: what comes before the address, its quote, the address. */
    private const LINK = '#(<a\s[^>]*\bhref=)("|\')(.*?)\2#i';

    /**
     * The HTML for a delivery. Its links are signed for click tracking when it
     * is a stored delivery; previews, test mails and (with $track_links off)
     * the "view in browser" page get direct links, so that only links that
     * were mailed are signed.
     */
    public function render(object $delivery, object $newsletter, object $contact, ?object $template = null, bool $track_links = true): string
    {
        $themed = $this->render_untracked($delivery, $newsletter, $contact, $template);

        if (! NewsletterConfig::tracking_enabled()) {
            return $themed;
        }

        return $this->inject_pixel($this->rewrite_links($themed, $delivery, $track_links && ! empty($delivery->id)), $delivery);
    }

    private function render_untracked(object $delivery, object $newsletter, object $contact, ?object $template): string
    {
        $body_md = $newsletter->body_markdown ?? ($template->body_markdown ?? '');
        $theme_slug = $newsletter->theme ?? ($template->theme ?? get_option('escalated_newsletter_default_theme', 'default'));

        $body = $this->markdown_to_html($body_md);
        $body = $this->resolve_merge_fields($body, $contact, $delivery);

        return $this->render_theme($theme_slug, [
            'subject' => $newsletter->subject ?? '',
            'body' => $body,
            'unsubscribe_url' => $this->unsubscribe_url($delivery),
            'view_in_browser_url' => $this->view_in_browser_url($delivery),
            'brand' => $this->brand(),
        ]);
    }

    /**
     * Whether a click may be sent on to $target: the link is signed for this
     * delivery, or (mail sent before links were signed, or before the site's
     * salts were changed) the newsletter that went out with this token
     * contains it and its template has not changed since.
     */
    public function is_tracked_link(string $token, string $target, string $signature): bool
    {
        if (hash_equals($this->click_signature($token, $target), $signature)) {
            return true;
        }

        $delivery = NewsletterDelivery::find_by_token($token);
        $newsletter = $delivery ? Newsletter::find((int) $delivery->newsletter_id) : null;
        $contact = $newsletter ? Contact::find((int) $delivery->contact_id) : null;
        if (! $contact) {
            return false;
        }
        $template = ! empty($newsletter->template_id) ? NewsletterTemplate::find((int) $newsletter->template_id) : null;
        if ($newsletter->body_markdown === null && $template
            && (string) ($template->updated_at ?? '') > (string) ($delivery->sent_at ?? $delivery->created_at)) {
            return false;
        }

        preg_match_all(self::LINK, $this->render_untracked($delivery, $newsletter, $contact, $template), $links);

        return in_array($target, array_map([self::class, 'link_target'], $links[3]), true);
    }

    /** The address in an href attribute, or in the `u` of a link mailed before links were signed. */
    public static function link_target(string $href): string
    {
        return html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function click_signature(string $token, string $target): string
    {
        return substr(hash_hmac('sha256', "newsletter-click|{$token}|{$target}", wp_salt('auth')), 0, 32);
    }

    public function unsubscribe_url(object $delivery): string
    {
        return untrailingslashit(home_url()).'/escalated/n/u/'.$delivery->tracking_token;
    }

    public function view_in_browser_url(object $delivery): string
    {
        return untrailingslashit(home_url()).'/escalated/n/v/'.$delivery->tracking_token;
    }

    private function brand(): array
    {
        return [
            'name' => get_option('escalated_brand_name', get_bloginfo('name')),
            'accent' => get_option('escalated_brand_accent', '#2563eb'),
            'logo_url' => get_option('escalated_brand_logo_url', ''),
            'physical_address' => get_option('escalated_brand_physical_address', ''),
        ];
    }

    private function markdown_to_html(string $md): string
    {
        $rendered = apply_filters('escalated_newsletter_markdown_renderer', null, $md);
        if (is_string($rendered)) {
            return $rendered;
        }
        $escaped = esc_html($md);

        return '<p>'.implode('</p><p>', preg_split('/\n{2,}/', $escaped)).'</p>';
    }

    private function resolve_merge_fields(string $html, object $contact, object $delivery): string
    {
        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/', function ($m) use ($contact, $delivery) {
            return esc_html($this->resolve_path(trim($m[1]), $contact, $delivery));
        }, $html);
    }

    private function resolve_path(string $path, object $contact, object $delivery): string
    {
        $name = (string) ($contact->name ?? '');
        switch ($path) {
            case 'contact.name': return $name;
            case 'contact.first_name': return explode(' ', $name)[0] ?? '';
            case 'contact.email': return (string) ($contact->email ?? '');
            case 'unsubscribe_url': return $this->unsubscribe_url($delivery);
            case 'view_in_browser_url': return $this->view_in_browser_url($delivery);
        }
        if (strpos($path, 'contact.metadata.') === 0) {
            $key = substr($path, strlen('contact.metadata.'));
            $meta = json_decode($contact->metadata ?? '{}', true) ?: [];

            return isset($meta[$key]) ? (string) $meta[$key] : '';
        }

        return '';
    }

    private function render_theme(string $slug, array $ctx): string
    {
        // Theme slugs are file names, not paths — strip anything that could
        // traverse out of the themes directory (e.g. "../../wp-config").
        $slug = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $slug);
        if ($slug === '') {
            $slug = 'default';
        }
        $themes_dir = apply_filters(
            'escalated_newsletter_themes_dir',
            ESCALATED_PLUGIN_DIR.'templates/newsletter_themes'
        );
        $path = $themes_dir.'/'.$slug.'.php';
        if (! file_exists($path)) {
            $path = $themes_dir.'/default.php';
        }
        extract($ctx, EXTR_OVERWRITE);
        ob_start();
        include $path;

        return (string) ob_get_clean();
    }

    private function rewrite_links(string $html, object $delivery, bool $signed): string
    {
        $unsub = $this->unsubscribe_url($delivery);
        $view = $this->view_in_browser_url($delivery);

        return preg_replace_callback(self::LINK, function ($m) use ($delivery, $unsub, $view, $signed) {
            $prefix = $m[1];
            $quote = $m[2];
            $href = $m[3];
            if ($href === '' || strpos($href, '#') === 0) {
                return $m[0];
            }
            $scheme = strtolower(parse_url($href, PHP_URL_SCHEME) ?: '');
            if (! in_array($scheme, self::ALLOWED_SCHEMES, true)) {
                return "{$prefix}{$quote}#{$quote}";
            }
            if (in_array($scheme, ['mailto', 'tel'], true)) {
                return $m[0];
            }
            if (strpos($href, $unsub) === 0 || strpos($href, $view) === 0) {
                return $m[0];
            }
            if (! $signed) {
                return $m[0];
            }
            $target = self::link_target($href);
            $encoded = rtrim(strtr(base64_encode($target), '+/', '-_'), '=');
            $tracked = untrailingslashit(home_url()).'/escalated/n/c/'.$delivery->tracking_token.'?u='.$encoded
                .'&amp;'.self::SIGNATURE_PARAM.'='.$this->click_signature((string) $delivery->tracking_token, $target);

            return "{$prefix}{$quote}{$tracked}{$quote}";
        }, $html);
    }

    private function inject_pixel(string $html, object $delivery): string
    {
        $url = untrailingslashit(home_url()).'/escalated/n/o/'.$delivery->tracking_token.'.gif';
        $pixel = '<img src="'.esc_attr($url).'" width="1" height="1" alt="" />';
        if (strpos($html, '</body>') !== false) {
            return str_replace('</body>', $pixel.'</body>', $html);
        }

        return $html.$pixel;
    }
}
