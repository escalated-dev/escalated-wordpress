<?php

namespace Escalated\Mcp\Tools;

use Escalated\Escalated;
use Escalated\Helpers\Enums;
use Escalated\Mcp\McpTool;
use Escalated\Mcp\TicketPresenter;
use Escalated\Mcp\ToolException;
use Escalated\Models\Ticket;

class ListTickets extends McpTool
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    public function name(): string
    {
        return 'list_tickets';
    }

    public function title(): string
    {
        return 'List tickets';
    }

    public function description(): string
    {
        return 'List support tickets you can see, most recently active first. Filter by status, by tickets assigned to you, unassigned tickets, department or a search term. Snoozed tickets are left out. Returns summaries; call get_ticket for the conversation.';
    }

    protected function properties(): array
    {
        return [
            'status' => [
                'type' => 'string',
                'enum' => array_keys(Enums::ticket_statuses()),
                'description' => 'Only tickets with this status.',
            ],
            'assigned_to_me' => ['type' => 'boolean', 'description' => 'Only tickets assigned to you.'],
            'unassigned' => ['type' => 'boolean', 'description' => 'Only tickets with no assignee.'],
            'department' => ['type' => 'string', 'description' => 'Department name, slug or id.'],
            'search' => ['type' => 'string', 'description' => 'Words to match in the subject, reference or description.'],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_LIMIT,
                'description' => 'How many tickets to return (default '.self::DEFAULT_LIMIT.', at most '.self::MAX_LIMIT.').',
            ],
        ];
    }

    protected function max_lengths(): array
    {
        return ['department' => 255, 'search' => 255];
    }

    public function handle(array $arguments, int $user): array
    {
        $limit = (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $filters = [
            'sort_by' => 'updated_at',
            'sort_dir' => 'desc',
            'per_page' => $limit,
            'exclude_snoozed' => true,
        ];

        if (! empty($arguments['status'])) {
            $filters['status'] = $arguments['status'];
        }
        if (! empty($arguments['assigned_to_me'])) {
            $filters['assigned_to'] = $user;
        }
        if (! empty($arguments['unassigned'])) {
            $filters['unassigned'] = true;
        }
        if (isset($arguments['department']) && trim($arguments['department']) !== '') {
            $filters['department_id'] = $this->department_id(trim($arguments['department']));
        }
        if (isset($arguments['search']) && trim($arguments['search']) !== '') {
            $filters['search'] = trim($arguments['search']);
        }

        $page = Ticket::all($filters);
        $tickets = array_values(array_map([TicketPresenter::class, 'summary'], $page['items']));

        return [
            'tickets' => $tickets,
            'count' => count($tickets),
            'total' => (int) $page['total'],
            'has_more' => $page['total'] > count($tickets),
        ];
    }

    /** @throws ToolException */
    protected function department_id(string $department): int
    {
        $db = Escalated::db();
        $table = Escalated::table('departments');
        $id = $db->get_var($db->prepare(
            "SELECT id FROM {$table} WHERE name = %s OR slug = %s OR (id = %d AND %s REGEXP '^[0-9]+$') ORDER BY id LIMIT 1",
            $department,
            $department,
            ctype_digit($department) ? (int) $department : 0,
            $department
        )) ?? $db->get_var($db->prepare("SELECT id FROM {$table} WHERE LOWER(name) = %s ORDER BY id LIMIT 1", mb_strtolower($department)));

        if ($id === null) {
            throw new ToolException("No department named \"{$department}\".");
        }

        return (int) $id;
    }
}
