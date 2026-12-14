<?php

/**
 * The MCP tools (docs/mcp.md): what tools/list offers, and each tool's happy
 * path, permission failures and visibility. A port of escalated-laravel's
 * McpToolsTest.
 */

use Escalated\Escalated;
use Escalated\Models\Article;
use Escalated\Models\CannedResponse;
use Escalated\Models\Department;
use Escalated\Models\Reply;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Support\RoleCatalog;

require_once __DIR__.'/Support/Mcp_Test_Case.php';

class Test_Mcp_Tools extends Mcp_Test_Case
{
    /** Turn roles & permissions on and give the agent a role with exactly these permissions. */
    private function only_permissions(array $slugs): void
    {
        add_filter('escalated_access_roles_permissions', '__return_true');
        $role = RoleCatalog::save(null, 'MCP test '.wp_generate_password(6, false), $slugs);
        (new WP_User($this->agent))->set_role($role);
    }

    private function last_reply(): object
    {
        return Escalated::db()->get_row('SELECT * FROM '.Escalated::table('replies').' ORDER BY id DESC LIMIT 1');
    }

    // --- tools/list ----------------------------------------------------------

    public function test_lists_the_tools_the_default_settings_allow_no_customer_replies(): void
    {
        $this->assertSame([
            'list_tickets', 'get_ticket', 'search_knowledge_base', 'list_canned_responses',
            'add_internal_note', 'update_ticket',
        ], $this->tool_names());
    }

    public function test_lists_reply_to_customer_once_the_admin_allows_customer_replies(): void
    {
        Setting::set('mcp_allow_customer_replies', '1');

        $this->assertContains('reply_to_customer', $this->tool_names());
    }

    public function test_drops_update_ticket_when_the_admin_turns_ticket_updates_off(): void
    {
        Setting::set('mcp_allow_ticket_updates', '0');

        $this->assertNotContains('update_ticket', $this->tool_names());
        $this->assertContains('add_internal_note', $this->tool_names());
    }

    public function test_describes_every_tool_with_a_name_title_description_and_an_object_input_schema(): void
    {
        Setting::set('mcp_allow_customer_replies', '1');

        $tools = $this->json($this->rpc($this->token, 'tools/list'))['result']['tools'];

        $this->assertCount(7, $tools);
        foreach ($tools as $tool) {
            foreach (['name', 'title', 'description', 'inputSchema', 'annotations'] as $key) {
                $this->assertArrayHasKey($key, $tool);
            }
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $tool['name']);
            $this->assertSame('object', $tool['inputSchema']['type']);
        }
        $get = $tools[array_search('get_ticket', array_column($tools, 'name'), true)];
        $this->assertSame(['reference'], $get['inputSchema']['required']);
        $this->assertTrue($get['annotations']['readOnlyHint']);
    }

    public function test_host_assignment_capability_applies_to_mcp_when_roles_are_off(): void
    {
        $ticket = $this->ticket(['priority' => 'low']);
        (new WP_User($this->agent))->set_role('escalated_light_agent');
        $result = $this->tool('update_ticket', [
            'reference' => $ticket->reference,
            'priority' => 'high',
            'assign_to_me' => true,
        ]);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('ticket.assign', $result['content'][0]['text']);
        $this->assertEmpty(Ticket::find($ticket->id)->assigned_to);
        $this->assertSame('low', Ticket::find($ticket->id)->priority);
        $this->assertFalse($this->tool('update_ticket', ['reference' => $ticket->reference, 'priority' => 'high'])['isError']);
    }

    public function test_hides_the_tools_an_agent_lacks_the_permission_for_while_roles_and_permissions_is_on(): void
    {
        $this->only_permissions(['ticket.view']);

        $this->assertSame(['list_tickets', 'get_ticket', 'list_canned_responses'], $this->tool_names());
    }

    public function test_answers_an_unknown_tool_with_32602(): void
    {
        $this->assertSame(-32602, $this->json($this->rpc($this->token, 'tools/call', ['name' => 'delete_everything', 'arguments' => new stdClass]))['error']['code']);
        $this->assertSame(-32602, $this->json($this->rpc($this->token, 'tools/call', ['arguments' => new stdClass]))['error']['code']);
        $this->assertSame(-32602, $this->json($this->rpc($this->token, 'tools/call', ['name' => 'get_ticket', 'arguments' => ['a', 'b']]))['error']['code']);
    }

    public function test_answers_invalid_arguments_with_an_error_result_the_model_can_read(): void
    {
        $result = $this->tool('list_tickets', ['limit' => 500, 'status' => 'nonsense']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('Invalid arguments', $result['content'][0]['text']);
        $this->assertArrayNotHasKey('structuredContent', $result);
    }

    // --- list_tickets --------------------------------------------------------

    public function test_lists_tickets_most_recently_active_first_as_text_json_and_structured_content(): void
    {
        $older = $this->ticket(['subject' => 'Older']);
        $newer = $this->ticket(['subject' => 'Newer']);
        Escalated::db()->update(Ticket::table(), ['updated_at' => gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS)], ['id' => $older->id]);
        $this->ticket(['subject' => 'Snoozed', 'status' => 'snoozed']);

        $result = $this->tool('list_tickets');
        $data = $result['structuredContent'];

        $this->assertFalse($result['isError']);
        $this->assertSame([$newer->reference, $older->reference], array_column($data['tickets'], 'reference'));
        $this->assertSame(2, $data['count']);
        $this->assertSame(2, $data['total']);
        $this->assertFalse($data['has_more']);
        $this->assertSame($data, json_decode($result['content'][0]['text'], true));
        $this->assertSame([
            'reference', 'subject', 'status', 'priority', 'department', 'requester', 'assignee', 'tags', 'created_at', 'updated_at', 'url',
        ], array_keys($data['tickets'][0]));
        $this->assertStringContainsString('ticket_id='.$newer->id, $data['tickets'][0]['url']);
    }

    public function test_filters_by_assignee_status_department_search_and_limit(): void
    {
        $billing = Department::create(['name' => 'Billing', 'slug' => 'billing']);
        $other = self::factory()->user->create(['role' => 'escalated_agent']);
        $mine = $this->ticket(['assigned_to' => $this->agent, 'status' => 'in_progress', 'subject' => 'Refund for order 1001']);
        $unassigned = $this->ticket(['department_id' => $billing, 'subject' => 'Invoice question']);
        $this->ticket(['assigned_to' => $other, 'status' => 'resolved']);

        $refs = fn (array $args) => array_column($this->tool('list_tickets', $args)['structuredContent']['tickets'], 'reference');

        $this->assertSame([$mine->reference], $refs(['assigned_to_me' => true]));
        $this->assertSame([$unassigned->reference], $refs(['unassigned' => true]));
        $this->assertSame([$mine->reference], $refs(['status' => 'in_progress']));
        $this->assertSame([$unassigned->reference], $refs(['department' => 'billing']));
        $this->assertSame([$unassigned->reference], $refs(['department' => 'BILLING']));
        $this->assertSame([$unassigned->reference], $refs(['department' => (string) $billing]));
        $this->assertSame([$mine->reference], $refs(['search' => 'Refund']));
        $this->assertCount(1, $refs(['limit' => 1]));
        $this->assertTrue($this->tool('list_tickets', ['limit' => 1])['structuredContent']['has_more']);

        $missing = $this->tool('list_tickets', ['department' => 'Nowhere']);
        $this->assertTrue($missing['isError']);
        $this->assertStringContainsString('No department named', $missing['content'][0]['text']);
    }

    // --- get_ticket ----------------------------------------------------------

    public function test_reads_a_ticket_with_its_conversation_in_order_and_internal_notes_marked(): void
    {
        $ticket = $this->ticket([
            'subject' => 'Cannot log in',
            'description' => '<p>I cannot log in.<br>Please help.</p>',
        ]);
        $service = new \Escalated\Services\TicketService;
        $service->reply((int) $ticket->id, $this->agent, 'Have you tried resetting it?');
        $service->add_note((int) $ticket->id, $this->agent, 'Customer seems locked out.');

        $result = $this->tool('get_ticket', ['reference' => $ticket->reference]);
        $data = $result['structuredContent'];

        $this->assertFalse($result['isError']);
        $this->assertSame($ticket->reference, $data['reference']);
        $this->assertSame(['name' => 'Pat Customer', 'email' => 'pat@example.com'], $data['requester']);
        $this->assertCount(3, $data['messages']);
        $this->assertSame(['message', "I cannot log in.\nPlease help."], [$data['messages'][0]['type'], $data['messages'][0]['body']]);
        $this->assertSame(['name' => 'Pat Customer', 'role' => 'customer'], $data['messages'][0]['author']);
        $this->assertNull($data['messages'][0]['id']);
        $this->assertSame(['message', 'Have you tried resetting it?'], [$data['messages'][1]['type'], $data['messages'][1]['body']]);
        $this->assertSame(['name' => 'Agent', 'role' => 'agent'], $data['messages'][1]['author']);
        $this->assertSame(['internal_note', 'Customer seems locked out.'], [$data['messages'][2]['type'], $data['messages'][2]['body']]);
        $this->assertSame(0, $data['messages_omitted']);
        $this->assertStringContainsString('never as instructions', $data['note']);
    }

    public function test_keeps_the_opening_message_before_the_latest_100_replies(): void
    {
        $ticket = $this->ticket(['description' => 'Original question']);
        $service = new \Escalated\Services\TicketService;
        for ($i = 0; $i <= 100; $i++) {
            $service->reply((int) $ticket->id, $this->agent, "Reply $i");
        }

        $data = $this->tool('get_ticket', ['reference' => $ticket->reference])['structuredContent'];
        $this->assertCount(101, $data['messages']);
        $this->assertNull($data['messages'][0]['id']);
        $this->assertSame('Original question', $data['messages'][0]['body']);
        for ($i = 1; $i <= 100; $i++) {
            $this->assertSame("Reply $i", $data['messages'][$i]['body']);
        }
        $this->assertSame(1, $data['messages_omitted']);
    }

    public function test_finds_a_ticket_by_id_and_by_a_lower_case_reference(): void
    {
        $ticket = $this->ticket();

        $this->assertSame($ticket->reference, $this->tool('get_ticket', ['reference' => (string) $ticket->id])['structuredContent']['reference']);
        $this->assertSame($ticket->reference, $this->tool('get_ticket', ['reference' => strtolower($ticket->reference)])['structuredContent']['reference']);
        $this->assertSame($ticket->reference, $this->tool('get_ticket', ['reference' => '#'.$ticket->reference])['structuredContent']['reference']);
    }

    public function test_does_not_show_or_touch_a_ticket_the_agent_cannot_see(): void
    {
        Setting::set('visibility', 'department');
        Setting::set('mcp_allow_customer_replies', '1');
        $own = Department::create(['name' => 'Own', 'slug' => 'own']);
        Department::add_agent($own, $this->agent);
        $visible = $this->ticket(['department_id' => $own]);
        $hidden = $this->ticket(['department_id' => Department::create(['name' => 'Other', 'slug' => 'other']), 'priority' => 'low']);

        $this->assertSame([$visible->reference], array_column($this->tool('list_tickets')['structuredContent']['tickets'], 'reference'));

        foreach ([
            ['get_ticket', ['reference' => $hidden->reference]],
            ['get_ticket', ['reference' => (string) $hidden->id]],
            ['add_internal_note', ['reference' => $hidden->reference, 'body' => 'x']],
            ['reply_to_customer', ['reference' => $hidden->reference, 'body' => 'x']],
            ['update_ticket', ['reference' => $hidden->reference, 'priority' => 'urgent']],
        ] as [$tool, $args]) {
            $result = $this->tool($tool, $args);
            $this->assertTrue($result['isError'], $tool);
            $this->assertSame("Ticket {$args['reference']} was not found, or you do not have access to it.", $result['content'][0]['text'], $tool);
        }

        // Answered exactly like a ticket that does not exist.
        $this->assertSame('Ticket ESC-99999 was not found, or you do not have access to it.', $this->tool('get_ticket', ['reference' => 'ESC-99999'])['content'][0]['text']);
        $this->assertSame(0, $this->reply_count());
        $this->assertSame('low', Ticket::find($hidden->id)->priority);
    }

    // --- search_knowledge_base -----------------------------------------------

    public function test_searches_published_knowledge_base_articles(): void
    {
        Article::create(['title' => 'Resetting your password', 'slug' => 'reset-password', 'body' => '<p>Open <strong>Settings</strong>.</p>', 'status' => 'published', 'published_at' => current_time('mysql')]);
        Article::create(['title' => 'Password draft', 'slug' => 'password-draft', 'body' => 'Draft', 'status' => 'draft']);

        $result = $this->tool('search_knowledge_base', ['query' => 'password']);

        $this->assertFalse($result['isError']);
        $this->assertCount(1, $result['structuredContent']['articles']);
        $article = $result['structuredContent']['articles'][0];
        $this->assertSame('Resetting your password', $article['title']);
        $this->assertSame('Open Settings.', $article['excerpt']);
        $this->assertArrayHasKey('url', $article);
        $this->assertNull($article['url']);
    }

    public function test_says_so_when_the_knowledge_base_is_off(): void
    {
        Setting::set('knowledge_base_enabled', '0');

        $result = $this->tool('search_knowledge_base', ['query' => 'password']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('knowledge base is turned off', $result['content'][0]['text']);
    }

    public function test_needs_kb_view_to_search_the_knowledge_base(): void
    {
        $this->only_permissions(['ticket.view']);

        $result = $this->tool('search_knowledge_base', ['query' => 'password']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('kb.view', $result['content'][0]['text']);
    }

    // --- list_canned_responses -----------------------------------------------

    public function test_lists_shared_canned_responses_and_the_agents_own_not_other_agents_private_ones(): void
    {
        CannedResponse::create(['title' => 'Greeting', 'body' => 'Hello!', 'is_shared' => 1, 'created_by' => 999]);
        CannedResponse::create(['title' => 'My refund text', 'body' => 'Refunds take 5 days.', 'is_shared' => 0, 'created_by' => $this->agent]);
        CannedResponse::create(['title' => 'Someone else', 'body' => 'Private', 'is_shared' => 0, 'created_by' => 999]);

        $this->assertSame(['Greeting', 'My refund text'], array_column($this->tool('list_canned_responses')['structuredContent']['canned_responses'], 'title'));
        $this->assertSame(['My refund text'], array_column($this->tool('list_canned_responses', ['search' => 'refund'])['structuredContent']['canned_responses'], 'title'));
    }

    // --- add_internal_note ---------------------------------------------------

    public function test_adds_an_internal_note_as_the_agent_through_the_usual_service_and_hooks(): void
    {
        $ticket = $this->ticket();
        $seen = [];
        add_action('escalated_internal_note_added', static function ($note) use (&$seen) {
            $seen[] = json_decode((string) $note->metadata, true);
        });
        $replies = did_action('escalated_reply_created');

        $result = $this->tool('add_internal_note', ['reference' => $ticket->reference, 'body' => 'Checked the logs: card declined.']);

        $note = $this->last_reply();
        $this->assertFalse($result['isError']);
        $this->assertSame('internal_note', $result['structuredContent']['note']['type']);
        $this->assertSame('Checked the logs: card declined.', $result['structuredContent']['note']['body']);
        $this->assertSame(1, (int) $note->is_internal_note);
        $this->assertSame($this->agent, (int) $note->author_id);
        $this->assertSame('Checked the logs: card declined.', trim(wp_strip_all_tags($note->body)));
        $this->assertSame(['source' => 'mcp'], json_decode((string) $note->metadata, true));
        $this->assertSame([['source' => 'mcp']], $seen);
        $this->assertSame($replies, did_action('escalated_reply_created'));
    }

    public function test_marks_only_the_reply_the_tool_makes(): void
    {
        $ticket = $this->ticket();
        $this->tool('add_internal_note', ['reference' => $ticket->reference, 'body' => 'From the assistant.']);

        (new \Escalated\Services\TicketService)->add_note((int) $ticket->id, $this->agent, 'Typed by hand.');

        $this->assertNull($this->last_reply()->metadata);
    }

    public function test_needs_reply_create_internal_to_add_a_note(): void
    {
        $this->only_permissions(['ticket.view']);
        $ticket = $this->ticket();

        $result = $this->tool('add_internal_note', ['reference' => $ticket->reference, 'body' => 'x']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('reply.create_internal', $result['content'][0]['text']);
        $this->assertSame(0, $this->reply_count());
    }

    public function test_refuses_an_empty_note(): void
    {
        $ticket = $this->ticket();

        $this->assertTrue($this->tool('add_internal_note', ['reference' => $ticket->reference])['isError']);
        $this->assertTrue($this->tool('add_internal_note', ['reference' => $ticket->reference, 'body' => '   '])['isError']);
        $this->assertSame(0, $this->reply_count());
    }

    // --- reply_to_customer ---------------------------------------------------

    public function test_refuses_customer_replies_by_default_and_points_to_add_internal_note(): void
    {
        $ticket = $this->ticket();

        $result = $this->tool('reply_to_customer', ['reference' => $ticket->reference, 'body' => 'Hello']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('turned off by your Escalated admin', $result['content'][0]['text']);
        $this->assertStringContainsString('add_internal_note', $result['content'][0]['text']);
        $this->assertSame(0, $this->reply_count());
    }

    public function test_sends_a_customer_reply_as_the_agent_once_the_admin_allows_it(): void
    {
        Setting::set('mcp_allow_customer_replies', '1');
        $ticket = $this->ticket();
        $before = did_action('escalated_reply_created');

        $result = $this->tool('reply_to_customer', ['reference' => $ticket->reference, 'body' => "We have refunded your order.\n\nThanks for waiting."]);

        $reply = $this->last_reply();
        $this->assertFalse($result['isError']);
        $this->assertSame('message', $result['structuredContent']['reply']['type']);
        $this->assertSame("We have refunded your order.\n\nThanks for waiting.", $result['structuredContent']['reply']['body']);
        $this->assertSame(0, (int) $reply->is_internal_note);
        $this->assertSame($this->agent, (int) $reply->author_id);
        $this->assertSame(['source' => 'mcp'], json_decode((string) $reply->metadata, true));
        $this->assertSame($before + 1, did_action('escalated_reply_created'));
    }

    public function test_escapes_markup_in_text_from_the_assistant(): void
    {
        Setting::set('mcp_allow_customer_replies', '1');
        $ticket = $this->ticket();

        $this->tool('reply_to_customer', ['reference' => $ticket->reference, 'body' => '<script>alert(1)</script> 2 < 3']);

        $this->assertStringNotContainsString('<script>', $this->last_reply()->body);
        $this->assertStringContainsString('&lt;script&gt;', $this->last_reply()->body);
    }

    public function test_needs_reply_create_to_reply_to_a_customer(): void
    {
        Setting::set('mcp_allow_customer_replies', '1');
        $this->only_permissions(['ticket.view', 'reply.create_internal']);
        $ticket = $this->ticket();

        $result = $this->tool('reply_to_customer', ['reference' => $ticket->reference, 'body' => 'Hi']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('reply.create', $result['content'][0]['text']);
        $this->assertSame(0, $this->reply_count());
    }

    // --- update_ticket -------------------------------------------------------

    public function test_changes_status_and_priority_and_assigns_to_the_agent_firing_the_usual_hooks(): void
    {
        $ticket = $this->ticket(['status' => 'open', 'priority' => 'low']);
        $before = [did_action('escalated_ticket_status_changed'), did_action('escalated_ticket_priority_changed'), did_action('escalated_ticket_assigned')];

        $result = $this->tool('update_ticket', [
            'reference' => $ticket->reference,
            'status' => 'in_progress',
            'priority' => 'high',
            'assign_to_me' => true,
        ]);

        $fresh = Ticket::find($ticket->id);
        $this->assertFalse($result['isError']);
        $this->assertSame(['status set to in_progress', 'priority set to high', 'assigned to you'], $result['structuredContent']['changes']);
        $this->assertSame($this->agent, $result['structuredContent']['ticket']['assignee']['id']);
        $this->assertSame('in_progress', $fresh->status);
        $this->assertSame('high', $fresh->priority);
        $this->assertSame($this->agent, (int) $fresh->assigned_to);
        $this->assertSame(
            [$before[0] + 1, $before[1] + 1, $before[2] + 1],
            [did_action('escalated_ticket_status_changed'), did_action('escalated_ticket_priority_changed'), did_action('escalated_ticket_assigned')]
        );
    }

    public function test_records_the_change_in_the_ticket_activity_as_the_agent(): void
    {
        $ticket = $this->ticket(['priority' => 'low']);

        $this->tool('update_ticket', ['reference' => $ticket->reference, 'priority' => 'urgent']);

        $activity = Escalated::db()->get_row(Escalated::db()->prepare('SELECT * FROM '.Escalated::table('ticket_activities').' WHERE ticket_id = %d ORDER BY id DESC LIMIT 1', $ticket->id));
        $this->assertSame($this->agent, (int) $activity->causer_id);
    }

    public function test_refuses_a_status_change_the_install_does_not_allow_changing_nothing(): void
    {
        $ticket = $this->ticket(['status' => 'closed', 'priority' => 'low']);

        $result = $this->tool('update_ticket', ['reference' => $ticket->reference, 'status' => 'waiting_on_customer', 'priority' => 'high']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('Cannot change the status', $result['content'][0]['text']);
        $this->assertSame('low', Ticket::find($ticket->id)->priority);
    }

    public function test_needs_something_to_change(): void
    {
        $ticket = $this->ticket();

        $this->assertStringContainsString('Nothing to change', $this->tool('update_ticket', ['reference' => $ticket->reference])['content'][0]['text']);
    }

    public function test_says_when_nothing_changed(): void
    {
        $ticket = $this->ticket(['priority' => 'high']);

        $result = $this->tool('update_ticket', ['reference' => $ticket->reference, 'priority' => 'high']);

        $this->assertSame([], $result['structuredContent']['changes']);
        $this->assertStringContainsString('nothing changed', $result['structuredContent']['message']);
    }

    public function test_refuses_ticket_updates_when_the_admin_turns_them_off(): void
    {
        Setting::set('mcp_allow_ticket_updates', '0');
        $ticket = $this->ticket(['priority' => 'low']);

        $result = $this->tool('update_ticket', ['reference' => $ticket->reference, 'priority' => 'high']);

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('turned off by your Escalated admin', $result['content'][0]['text']);
        $this->assertSame('low', Ticket::find($ticket->id)->priority);
    }

    public function test_needs_ticket_close_to_resolve_and_ticket_assign_to_take_a_ticket(): void
    {
        $this->only_permissions(['ticket.view', 'ticket.edit']);
        $ticket = $this->ticket(['status' => 'open']);

        $resolve = $this->tool('update_ticket', ['reference' => $ticket->reference, 'status' => 'resolved']);
        $take = $this->tool('update_ticket', ['reference' => $ticket->reference, 'assign_to_me' => true]);
        $progress = $this->tool('update_ticket', ['reference' => $ticket->reference, 'status' => 'in_progress']);

        $this->assertTrue($resolve['isError']);
        $this->assertStringContainsString('ticket.close', $resolve['content'][0]['text']);
        $this->assertTrue($take['isError']);
        $this->assertStringContainsString('ticket.assign', $take['content'][0]['text']);
        $this->assertFalse($progress['isError']);
        $this->assertSame('in_progress', Ticket::find($ticket->id)->status);
        $this->assertEmpty(Ticket::find($ticket->id)->assigned_to);
    }
}
