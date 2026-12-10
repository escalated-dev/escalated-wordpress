<?php

namespace Escalated\Mcp\Tools;

use Escalated\Mcp\McpTool;
use Escalated\Mcp\TicketPresenter;
use Escalated\Services\TicketService;
use Escalated\Support\ReplySource;

class AddInternalNote extends McpTool
{
    public function name(): string
    {
        return 'add_internal_note';
    }

    public function title(): string
    {
        return 'Add an internal note';
    }

    public function description(): string
    {
        return 'Add an internal note to a ticket, as you. Internal notes are seen by agents only, never by the customer. Use this for summaries, findings and draft replies for a person to review.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'body' => ['type' => 'string', 'description' => 'The note text (plain text).'],
        ];
    }

    protected function required(): array
    {
        return ['reference', 'body'];
    }

    protected function max_lengths(): array
    {
        return ['reference' => 255, 'body' => 65535];
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    public function permissions_for(array $arguments): array
    {
        return ['reply.create_internal'];
    }

    public function handle(array $arguments, int $user): array
    {
        $ticket = $this->find_ticket($arguments['reference'], $user);

        $note = ReplySource::tag('mcp', fn () => (new TicketService)->add_note((int) $ticket->id, $user, ReplyToCustomer::html($arguments['body'])));

        return [
            'reference' => (string) $ticket->reference,
            'note' => TicketPresenter::message($ticket, $note),
            'message' => "Internal note added to {$ticket->reference}.",
        ];
    }
}
