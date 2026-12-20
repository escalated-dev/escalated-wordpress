<?php

namespace Escalated\Cron;

class Chat_Cleanup
{
    public function register(): void
    {
        add_action('escalated_chat_cleanup', [$this, 'run']);
    }

    public function run(): void
    {
        $service = new \Escalated\Services\ChatSessionService;

        // A chat nobody answered within chat_abandon_timeout minutes (10, as in
        // the other Escalated backends) ends, and its ticket continues by email.
        $abandon_minutes = max(1, (int) \Escalated\Models\Setting::get('chat_abandon_timeout', 10));

        foreach (\Escalated\Models\ChatSession::get_unanswered(self::cutoff($abandon_minutes)) as $session) {
            try {
                $service->abandon((int) $session->id);
            } catch (\Throwable $e) {
                // Skip sessions that can't be ended.
            }
        }

        $timeout_minutes = (int) \Escalated\Models\Setting::get('chat_idle_timeout', 30);

        $idle_sessions = \Escalated\Models\ChatSession::get_idle(self::cutoff($timeout_minutes));

        foreach ($idle_sessions as $session) {
            try {
                $service->end((int) $session->id);
            } catch (\Throwable $e) {
                // Skip sessions that can't be ended.
            }
        }
    }

    /**
     * The time $minutes ago in the site's timezone: chat times are stored with
     * current_time('mysql'), so a UTC cutoff would end chats early on sites
     * behind UTC and late on sites ahead of it.
     */
    private static function cutoff(int $minutes): string
    {
        return wp_date('Y-m-d H:i:s', time() - $minutes * MINUTE_IN_SECONDS);
    }
}
