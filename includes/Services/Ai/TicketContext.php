<?php

namespace Escalated\Services\Ai;

use Escalated\Models\Article;
use Escalated\Models\Department;
use Escalated\Models\Reply;
use Escalated\Services\KnowledgeBaseService;
use Escalated\Services\TicketAccess;

/**
 * The ticket text an AI assist prompt carries (docs/ai-assist.md).
 *
 * Subject, status, priority, department, requester name (email only when the
 * admin allows it), the public conversation oldest first, internal notes only
 * when the admin allows them, and for suggest-reply up to three matching
 * published knowledge-base articles. The oldest messages are dropped first to
 * stay under the `max_context_characters` configuration value.
 */
class TicketContext
{
    public const MAX_ARTICLES = 3;

    public const ARTICLE_CHARACTERS = 1500;

    protected AiSettings $settings;

    public function __construct(AiSettings $settings)
    {
        $this->settings = $settings;
    }

    public function build(object $ticket, bool $with_knowledge_base = false): string
    {
        $limit = AiSettings::max_context_characters();

        $header = $this->header($ticket);
        $articles = $with_knowledge_base ? $this->articles($ticket) : '';
        $budget = $limit - mb_strlen($header) - mb_strlen($articles);

        $messages = $this->messages($ticket);
        $dropped = 0;

        // Drop the oldest messages until the rest fit; the newest one always
        // stays, cut down if it alone is too long.
        while (count($messages) > 1 && $this->length($messages) > $budget) {
            array_shift($messages);
            $dropped++;
        }
        if ($messages !== [] && $this->length($messages) > $budget) {
            $messages[0] = self::limit($messages[0], max(500, $budget), ' [cut]');
        }

        $conversation = "Conversation, oldest first:\n";
        if ($dropped > 0) {
            $conversation .= "({$dropped} earlier message(s) left out for length.)\n";
        }
        $conversation .= $messages === [] ? "(no messages)\n" : implode("\n", $messages);

        return trim($header."\n".$conversation.($articles !== '' ? "\n".$articles : ''));
    }

    /** The requester's display name, as the ticket screens show it. */
    public static function requester_name(object $ticket): string
    {
        if (! empty($ticket->requester_id)) {
            $user = get_userdata((int) $ticket->requester_id);
            if ($user) {
                return (string) $user->display_name;
            }
        }

        return (string) ($ticket->guest_name ?? '') !== '' ? (string) $ticket->guest_name : (string) ($ticket->guest_email ?? '');
    }

    public static function requester_email(object $ticket): string
    {
        if (! empty($ticket->requester_id)) {
            $user = get_userdata((int) $ticket->requester_id);
            if ($user) {
                return (string) $user->user_email;
            }
        }

        return (string) ($ticket->guest_email ?? '');
    }

    protected function header(object $ticket): string
    {
        $department = ! empty($ticket->department_id) ? Department::find((int) $ticket->department_id) : null;
        $lines = [
            'Subject: '.self::plain((string) ($ticket->subject ?? '')),
            'Status: '.self::value($ticket->status ?? null),
            'Priority: '.self::value($ticket->priority ?? null),
            'Department: '.($department ? (string) $department->name : 'none'),
            'Customer: '.self::plain(self::requester_name($ticket)),
        ];
        $email = self::requester_email($ticket);
        if ($this->settings->get('ai_include_customer_email') && $email !== '') {
            $lines[] = 'Customer email: '.$email;
        }

        return implode("\n", $lines)."\n";
    }

    /** @return list<string> */
    protected function messages(object $ticket): array
    {
        $entries = [];
        $requester = self::requester_name($ticket);

        if (trim((string) ($ticket->description ?? '')) !== '') {
            $entries[] = [$ticket->created_at ?? null, 'Customer ('.self::plain($requester).')', (string) $ticket->description];
        }

        $notes = (bool) $this->settings->get('ai_include_internal_notes');
        $replies = Reply::for_ticket((int) $ticket->id, $notes);
        usort($replies, static fn ($a, $b) => [(string) $a->created_at, (int) $a->id] <=> [(string) $b->created_at, (int) $b->id]);

        foreach ($replies as $reply) {
            $entries[] = [$reply->created_at ?? null, $this->author($ticket, $reply), (string) $reply->body];
        }

        $messages = [];
        foreach ($entries as [$at, $who, $body]) {
            $text = self::plain($body);
            if ($text === '') {
                continue;
            }
            $when = $at ? gmdate('Y-m-d H:i', (int) strtotime((string) $at)) : '';
            $messages[] = "[{$when}] {$who}:\n{$text}\n";
        }

        return $messages;
    }

    protected function author(object $ticket, object $reply): string
    {
        $customer = self::is_customer_side($ticket, $reply);
        $author = ! empty($reply->author_id) ? get_userdata((int) $reply->author_id) : null;
        $requester = self::requester_name($ticket);
        if ($author) {
            $name = (string) $author->display_name;
        } else {
            $name = $customer ? $requester : 'System';
        }

        if ((int) $reply->is_internal_note === 1) {
            return 'Internal note by agent ('.self::plain($name).'), not visible to the customer';
        }

        return ($customer ? 'Customer' : 'Agent').' ('.self::plain($name).')';
    }

    /**
     * Whether a reply came from the customer's side: the requester, a guest
     * (no author), or any non-staff user. Notes and system rows never are.
     */
    public static function is_customer_side(object $ticket, object $reply): bool
    {
        if ((int) ($reply->is_internal_note ?? 0) === 1) {
            return false;
        }
        if (in_array((string) ($reply->type ?? 'reply'), ['system', 'activity'], true)) {
            return false;
        }
        $author = (int) ($reply->author_id ?? 0);
        if ($author === 0) {
            return true;
        }
        if (! empty($ticket->requester_id) && $author === (int) $ticket->requester_id) {
            return true;
        }

        return ! TicketAccess::is_staff($author);
    }

    protected function articles(object $ticket): string
    {
        if (! $this->settings->get('ai_knowledge_base') || ! KnowledgeBaseService::is_enabled()) {
            return '';
        }

        $words = preg_split('/[^\pL\pN]+/u', mb_strtolower((string) ($ticket->subject ?? ''))) ?: [];
        $words = array_values(array_unique(array_filter($words, static fn ($word) => mb_strlen($word) >= 4)));
        usort($words, static fn ($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        $words = array_slice($words, 0, 5);

        if ($words === []) {
            return '';
        }

        // Any article whose title or body has one of the words; those whose
        // title has the longest word first, then the most recently updated.
        $found = [];
        foreach ($words as $word) {
            foreach (Article::published(['search' => $word]) as $article) {
                $found[(int) $article->id] = $article;
            }
        }
        if ($found === []) {
            return '';
        }
        $first = $words[0];
        usort($found, static function ($a, $b) use ($first) {
            $a_title = mb_stripos((string) $a->title, $first) !== false ? 0 : 1;
            $b_title = mb_stripos((string) $b->title, $first) !== false ? 0 : 1;

            return [$a_title, (string) ($b->updated_at ?? ''), (int) $b->id] <=> [$b_title, (string) ($a->updated_at ?? ''), (int) $a->id];
        });
        $articles = array_slice($found, 0, self::MAX_ARTICLES);

        $text = "Knowledge base articles that may help:\n";
        foreach ($articles as $article) {
            // No link line: this plugin has no public article page to point at
            // (escalated-laravel adds one only when that route exists).
            $text .= "\nTitle: ".self::plain((string) $article->title)."\n";
            $text .= self::limit(self::plain((string) $article->body), self::ARTICLE_CHARACTERS, ' [cut]')."\n";
        }

        return $text;
    }

    /** @param list<string> $messages */
    private function length(array $messages): int
    {
        return array_sum(array_map('mb_strlen', $messages)) + count($messages);
    }

    /** Laravel's Str::limit: cut to $limit characters and append $end. */
    public static function limit(string $value, int $limit, string $end = '...'): string
    {
        if (mb_strwidth($value, 'UTF-8') <= $limit) {
            return $value;
        }

        return rtrim(mb_strimwidth($value, 0, $limit, '', 'UTF-8')).$end;
    }

    /**
     * HTML to plain text: block ends become line breaks, tags go, entities
     * are decoded, runs of blank lines collapse.
     */
    public static function plain(string $html): string
    {
        $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/\s*(p|div|li|h[1-6]|blockquote|tr)\s*>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */u", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /** @param mixed $value */
    private static function value($value): string
    {
        return str_replace('_', ' ', (string) ($value ?? 'none'));
    }
}
