<?php

namespace Escalated\Models;

use Escalated\Escalated;
use Escalated\Support\SecretBox;

/**
 * One AI assist request, for the admin usage table (docs/ai-assist.md).
 * `prompt` and `response` are written only while `ai_log_content` is on, and
 * are sealed with SecretBox.
 */
class AiRequest
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_ERROR = 'error';

    /** SecretBox context for logged prompts and answers. */
    public const CONTENT_CONTEXT = 'ai-request-content';

    public static function table(): string
    {
        return Escalated::table('ai_requests');
    }

    /**
     * @param  array<string, mixed>  $data  prompt and response in plain text; they are sealed here
     * @return int|false
     */
    public static function create(array $data)
    {
        $db = Escalated::db();
        foreach (['prompt', 'response'] as $field) {
            if (isset($data[$field]) && $data[$field] !== null) {
                $data[$field] = SecretBox::seal((string) $data[$field], self::CONTENT_CONTEXT);
            }
        }
        $now = current_time('mysql');
        $data['created_at'] = $now;
        $data['updated_at'] = $now;

        return $db->insert(static::table(), $data) !== false ? (int) $db->insert_id : false;
    }

    public static function find(int $id): ?object
    {
        $db = Escalated::db();

        return $db->get_row($db->prepare('SELECT * FROM '.static::table().' WHERE id = %d', $id)) ?: null;
    }

    /** @return list<object> newest first, without the prompt and response columns */
    public static function latest(int $limit): array
    {
        $db = Escalated::db();

        return $db->get_results($db->prepare(
            'SELECT id, user_id, ticket_id, ai_connection_id, feature, model, input_tokens, output_tokens, duration_ms, status, error, created_at FROM '
            .static::table().' ORDER BY id DESC LIMIT %d',
            $limit
        )) ?: [];
    }

    public static function open_content(?string $sealed): ?string
    {
        return SecretBox::open($sealed, self::CONTENT_CONTEXT);
    }
}
