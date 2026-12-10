<?php

namespace Escalated\Mcp\Tools;

use Escalated\Mcp\McpTool;
use Escalated\Mcp\TicketPresenter;
use Escalated\Services\TicketService;
use Escalated\Support\McpSettings;
use Escalated\Support\ReplySource;

class ReplyToCustomer extends McpTool
{
    public function name(): string
    {
        return 'reply_to_customer';
    }

    public function title(): string
    {
        return 'Reply to the customer';
    }

    public function description(): string
    {
        return 'Send a public reply on a ticket, as you. The customer receives it (usually by email), so only send text you have confirmed with the person you are helping.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'body' => ['type' => 'string', 'description' => 'The reply text the customer will receive (plain text).'],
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
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true];
    }

    public function enabled(): bool
    {
        return McpSettings::allow_customer_replies();
    }

    public function disabled_message(): string
    {
        return 'Replying to customers from an AI assistant is turned off by your Escalated admin. Use add_internal_note to leave the reply as an internal note, and a person can send it from the ticket page.';
    }

    public function permissions_for(array $arguments): array
    {
        return ['reply.create'];
    }

    public function handle(array $arguments, int $user): array
    {
        $ticket = $this->find_ticket($arguments['reference'], $user);

        $reply = ReplySource::tag('mcp', fn () => (new TicketService)->reply((int) $ticket->id, $user, self::html($arguments['body'])));

        return [
            'reference' => (string) $ticket->reference,
            'reply' => TicketPresenter::message($ticket, $reply),
            'message' => "Reply sent on {$ticket->reference}.",
        ];
    }

    /**
     * Plain text from the assistant as the HTML the ticket screen and the
     * notification mail show: escaped, with its line breaks kept.
     */
    public static function html(string $text): string
    {
        return wpautop(esc_html(trim($text)));
    }
}
