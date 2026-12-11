<?php

namespace Escalated\Mcp\Tools;

use Escalated\Helpers\Enums;
use Escalated\Mcp\McpTool;
use Escalated\Mcp\TicketPresenter;
use Escalated\Mcp\ToolException;
use Escalated\Models\Ticket;
use Escalated\Services\AssignmentService;
use Escalated\Services\TicketService;
use Escalated\Support\McpSettings;
use Escalated\Support\RoutePermissions;

class UpdateTicket extends McpTool
{
    public function name(): string
    {
        return 'update_ticket';
    }

    public function title(): string
    {
        return 'Update a ticket';
    }

    public function description(): string
    {
        return 'Change a ticket\'s status or priority, or assign it to yourself. Give at least one of status, priority or assign_to_me.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'status' => [
                'type' => 'string',
                'enum' => array_keys(Enums::ticket_statuses()),
                'description' => 'The new status.',
            ],
            'priority' => [
                'type' => 'string',
                'enum' => array_keys(Enums::ticket_priorities()),
                'description' => 'The new priority.',
            ],
            'assign_to_me' => ['type' => 'boolean', 'description' => 'true assigns the ticket to you.'],
        ];
    }

    protected function required(): array
    {
        return ['reference'];
    }

    protected function max_lengths(): array
    {
        return ['reference' => 255];
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    public function enabled(): bool
    {
        return McpSettings::allow_ticket_updates();
    }

    public function disabled_message(): string
    {
        return 'Changing tickets from an AI assistant is turned off by your Escalated admin. Use add_internal_note to suggest the change, and a person can make it from the ticket page.';
    }

    public function permissions_for(array $arguments): array
    {
        $required = [];
        if (isset($arguments['status']) || isset($arguments['priority'])) {
            $required[] = 'ticket.edit';
        }
        if (isset($arguments['status']) && in_array($arguments['status'], RoutePermissions::CLOSING_STATUSES, true)) {
            $required[] = 'ticket.close';
        }
        if (! empty($arguments['assign_to_me'])) {
            $required[] = 'ticket.assign';
        }

        return $required;
    }

    /** Listed to an agent who may change tickets or take them. */
    public function visible_with(array $granted): bool
    {
        return in_array('ticket.edit', $granted, true) || in_array('ticket.assign', $granted, true);
    }

    public function handle(array $arguments, int $user): array
    {
        $status = $arguments['status'] ?? null;
        $priority = $arguments['priority'] ?? null;
        $assign = ! empty($arguments['assign_to_me']);

        if (! $status && ! $priority && ! $assign) {
            throw new ToolException('Nothing to change: give status, priority or assign_to_me.');
        }

        $ticket = $this->find_ticket($arguments['reference'], $user);
        $id = (int) $ticket->id;

        // Checked up front, as the staff API does, so nothing changes when
        // the status move is refused.
        if ($status && $ticket->status !== $status && ! Enums::can_transition((string) $ticket->status, $status)) {
            throw new ToolException("Cannot change the status of {$ticket->reference} from {$ticket->status} to {$status}.");
        }

        $changes = [];
        $tickets = new TicketService;

        if ($status && $ticket->status !== $status) {
            $tickets->change_status($id, $status, $user);
            $changes[] = "status set to {$status}";
        }

        if ($priority && $ticket->priority !== $priority) {
            $tickets->change_priority($id, $priority, $user);
            $changes[] = "priority set to {$priority}";
        }

        if ($assign && (int) $ticket->assigned_to !== $user) {
            (new AssignmentService)->assign($id, $user, $user);
            $changes[] = 'assigned to you';
        }

        $ticket = Ticket::find($id) ?? $ticket;

        return [
            'ticket' => TicketPresenter::summary($ticket),
            'changes' => $changes,
            'message' => $changes === []
                ? "{$ticket->reference} already had those values; nothing changed."
                : "{$ticket->reference}: ".implode(', ', $changes).'.',
        ];
    }
}
