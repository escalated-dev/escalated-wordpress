<?php

namespace Escalated\Models;

use Escalated\Escalated;

class ChatSession
{
    /**
     * Get the table name.
     */
    public static function table(): string
    {
        return Escalated::table('chat_sessions');
    }

    /**
     * Find a chat session by ID.
     */
    public static function find(int $id): ?object
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id)
        );
    }

    /**
     * Find a chat session by the SHA-256 of its visitor token.
     */
    public static function find_by_visitor_token_hash(string $hash): ?object
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE visitor_token_hash = %s", $hash)
        );
    }

    /**
     * Find a chat session by ticket ID.
     */
    public static function find_by_ticket_id(int $ticket_id): ?object
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE ticket_id = %d", $ticket_id)
        );
    }

    /**
     * Create a new chat session.
     *
     * @return int|false Inserted ID or false on failure.
     */
    public static function create(array $data)
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');

        $data['created_at'] = $now;
        $data['updated_at'] = $now;
        $data['last_activity_at'] = $now;

        $wpdb->insert($table, $data);

        return $wpdb->insert_id ?: false;
    }

    /**
     * Update a chat session.
     */
    public static function update(int $id, array $data): bool
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $data['updated_at'] = current_time('mysql');

        return (bool) $wpdb->update($table, $data, ['id' => $id]);
    }

    /**
     * Get all waiting sessions ordered by creation time.
     */
    public static function get_waiting(): array
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_results(
            "SELECT * FROM {$table} WHERE status = 'waiting' ORDER BY created_at ASC"
        );
    }

    /**
     * Get active sessions for a specific agent.
     */
    public static function get_active_for_agent(int $agent_id): array
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE agent_id = %d AND status = 'active' ORDER BY last_activity_at DESC",
                $agent_id
            )
        );
    }

    /**
     * Waiting sessions no agent has taken, started at or before the cutoff
     * (site time, as stored).
     */
    public static function get_unanswered(string $cutoff): array
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status = 'waiting' AND agent_id IS NULL AND created_at <= %s",
                $cutoff
            )
        );
    }

    /**
     * End a session only if it is still waiting with no agent. True when this
     * call ended it, so overlapping cron runs act on a session once.
     */
    public static function end_if_unanswered(int $id): bool
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');

        return (int) $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET status = 'ended', ended_at = %s, updated_at = %s WHERE id = %d AND status = 'waiting' AND agent_id IS NULL",
                $now,
                $now,
                $id
            )
        ) === 1;
    }

    /**
     * Give a session to an agent only if it is still waiting. True when this
     * call took it, so two agents cannot accept the same chat.
     *
     * @throws \RuntimeException when the database refuses
     */
    public static function accept_if_waiting(int $id, int $agent_id): bool
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();
        $now = current_time('mysql');

        $taken = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table} SET status = 'active', agent_id = %d, accepted_at = %s, updated_at = %s WHERE id = %d AND status = 'waiting'",
                $agent_id,
                $now,
                $now,
                $id
            )
        );
        if ($taken === false) {
            throw new \RuntimeException('The chat session could not be saved.');
        }

        return $taken === 1;
    }

    /**
     * Put a session back to waiting only while this agent still has it, as it
     * may have been ended or transferred since. Also when the user can no
     * longer see its ticket, which may be why the claim failed.
     */
    public static function release(int $id, int $agent_id): void
    {
        \Escalated\Services\TicketAccess::without_restriction(static fn () => \Escalated\Escalated::db()->update(
            static::table(),
            ['status' => 'waiting', 'agent_id' => null, 'accepted_at' => null, 'updated_at' => current_time('mysql')],
            ['id' => $id, 'status' => 'active', 'agent_id' => $agent_id]
        ));
    }

    /**
     * Get idle sessions (no activity within cutoff).
     */
    public static function get_idle(string $cutoff): array
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE status IN ('waiting', 'active') AND last_activity_at <= %s",
                $cutoff
            )
        );
    }

    /**
     * Count waiting sessions, optionally filtered by department.
     */
    public static function count_waiting(?int $department_id = null): int
    {
        $wpdb = \Escalated\Escalated::db();
        $table = static::table();

        if ($department_id) {
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$table} WHERE status = 'waiting' AND department_id = %d",
                    $department_id
                )
            );
        }

        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status = 'waiting'");
    }
}
