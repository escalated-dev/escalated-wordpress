<?php

namespace Escalated\Mcp\Tools;

use Escalated\Escalated;
use Escalated\Mcp\McpTool;
use Escalated\Mcp\TicketPresenter;

class ListCannedResponses extends McpTool
{
    public const LIMIT = 50;

    public function name(): string
    {
        return 'list_canned_responses';
    }

    public function title(): string
    {
        return 'List canned responses';
    }

    public function description(): string
    {
        return 'List the saved replies (canned responses) you can use, optionally matching a search term in the title or text. At most '.self::LIMIT.' are returned.';
    }

    protected function properties(): array
    {
        return [
            'search' => ['type' => 'string', 'description' => 'Words to match in the title or text.'],
        ];
    }

    protected function max_lengths(): array
    {
        return ['search' => 200];
    }

    public function handle(array $arguments, int $user): array
    {
        $db = Escalated::db();
        $table = Escalated::table('canned_responses');
        $search = trim((string) ($arguments['search'] ?? ''));

        $sql = "SELECT * FROM {$table} WHERE (is_shared = 1 OR created_by = %d)";
        $values = [$user];
        if ($search !== '') {
            $like = '%'.$db->esc_like($search).'%';
            $sql .= ' AND (title LIKE %s OR body LIKE %s)';
            $values[] = $like;
            $values[] = $like;
        }
        $sql .= ' ORDER BY title ASC, id ASC LIMIT %d';
        $values[] = self::LIMIT;

        $results = array_map(static fn ($response) => [
            'id' => (int) $response->id,
            'title' => (string) $response->title,
            'body' => TicketPresenter::text((string) $response->body),
        ], $db->get_results($db->prepare($sql, $values)) ?: []);

        return ['canned_responses' => array_values($results), 'count' => count($results)];
    }
}
