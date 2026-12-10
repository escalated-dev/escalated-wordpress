<?php

namespace Escalated\Support;

/**
 * Records where a reply or note came from (metadata.source) without changing
 * TicketService's signatures, as escalated-laravel's ReplySource does.
 *
 * ReplySource::tag('mcp', fn () => $service->add_note(...)) stamps the first
 * reply created inside the callback before it is inserted, so the
 * escalated_reply_created / escalated_internal_note_added listeners already
 * see it. Replies a listener creates in reaction (a workflow's note, say)
 * are not stamped.
 */
final class ReplySource
{
    private static ?string $next = null;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function tag(string $source, callable $callback)
    {
        $previous = self::$next;
        self::$next = $source;

        try {
            return $callback();
        } finally {
            self::$next = $previous;
        }
    }

    /** The pending source, once: the next reply created takes it. */
    public static function take(): ?string
    {
        $source = self::$next;
        self::$next = null;

        return $source;
    }
}
