<?php

namespace Escalated\Mcp\Tools;

use Escalated\Mcp\McpTool;
use Escalated\Mcp\TicketPresenter;
use Escalated\Mcp\ToolException;
use Escalated\Models\Article;
use Escalated\Services\KnowledgeBaseService;

class SearchKnowledgeBase extends McpTool
{
    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 10;

    public function name(): string
    {
        return 'search_knowledge_base';
    }

    public function title(): string
    {
        return 'Search the knowledge base';
    }

    public function description(): string
    {
        return 'Search published knowledge base articles. Returns each match\'s title, public URL (when the help center is public) and a short excerpt.';
    }

    protected function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'minLength' => 2, 'description' => 'Words to search for.'],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_LIMIT,
                'description' => 'How many articles to return (default '.self::DEFAULT_LIMIT.', at most '.self::MAX_LIMIT.').',
            ],
        ];
    }

    protected function required(): array
    {
        return ['query'];
    }

    protected function max_lengths(): array
    {
        return ['query' => 200];
    }

    public function permissions_for(array $arguments): array
    {
        return ['kb.view'];
    }

    public function handle(array $arguments, int $user): array
    {
        if (! KnowledgeBaseService::is_enabled()) {
            throw new ToolException('The knowledge base is turned off on this help desk.');
        }

        $query = trim($arguments['query']);
        $limit = (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT);

        // Title matches first, then the newest.
        $articles = Article::published(['search' => $query]);
        usort($articles, static function ($a, $b) use ($query) {
            $title = (int) (mb_stripos((string) $b->title, $query) !== false) <=> (int) (mb_stripos((string) $a->title, $query) !== false);

            return $title !== 0 ? $title : [(string) $b->updated_at, (int) $b->id] <=> [(string) $a->updated_at, (int) $a->id];
        });

        $results = [];
        foreach (array_slice($articles, 0, $limit) as $article) {
            $excerpt = preg_replace('/\s+/u', ' ', TicketPresenter::text((string) $article->body)) ?? '';
            $results[] = [
                'id' => (int) $article->id,
                'title' => (string) $article->title,
                // This plugin has no public article page to link to.
                'url' => null,
                'excerpt' => mb_strlen($excerpt) > 300 ? rtrim(mb_substr($excerpt, 0, 300)).'...' : $excerpt,
            ];
        }

        return ['articles' => $results, 'count' => count($results)];
    }
}
