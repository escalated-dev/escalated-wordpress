<?php

/**
 * The agent's "Connect an AI assistant" screen and its token actions, and
 * Escalated > MCP server (docs/mcp.md). A port of escalated-laravel's
 * McpConnectPageTest for the wp-admin screens.
 */

use Escalated\Admin\Admin_Mcp;
use Escalated\Models\ApiToken;
use Escalated\Models\Setting;
use Escalated\Support\McpSettings;

require_once __DIR__.'/Support/Mcp_Test_Case.php';

class Test_Mcp_Connect extends Mcp_Test_Case
{
    private Admin_Mcp $screen;

    public function set_up(): void
    {
        parent::set_up();
        Setting::delete(McpSettings::ENABLED);
        $this->screen = new Admin_Mcp;
        ApiToken::delete(ApiToken::find_by_token($this->token)->id);
    }

    private function mcp_tokens(): array
    {
        return array_values(array_filter(ApiToken::all(), [ApiToken::class, 'is_mcp']));
    }

    private function render(string $method, int $user): string
    {
        wp_set_current_user($user);
        ob_start();
        $this->screen->{$method}();

        return (string) ob_get_clean();
    }

    /** @return list<string> slugs of the Escalated submenu for this user */
    private function menu_for(int $user): array
    {
        global $submenu, $menu, $_wp_submenu_nopriv, $_registered_pages;
        $submenu = $menu = $_wp_submenu_nopriv = $_registered_pages = [];
        wp_set_current_user($user);
        set_current_screen('dashboard');
        (new \Escalated\Admin\Admin_Menu)->add_menus();

        return array_column($submenu['escalated'] ?? [], 2);
    }

    // --- Off (the default) ---------------------------------------------------

    public function test_refuses_every_token_action_while_mcp_is_off(): void
    {
        $old = ApiToken::create_token($this->agent, 'MCP: Old', ['agent'], McpSettings::TOKEN_KIND)['record'];

        $this->assertSame(404, $this->screen->process('create_token', ['name' => 'Laptop'], $this->agent)['status']);
        $this->assertSame(404, $this->screen->process('revoke_token', ['id' => $old->id], $this->agent)['status']);
        $this->assertCount(1, $this->mcp_tokens());
    }

    public function test_shows_the_agent_page_in_the_menu_only_while_mcp_is_on(): void
    {
        $this->assertNotContains(McpSettings::CONNECT_PAGE, $this->menu_for($this->agent));

        Setting::set(McpSettings::ENABLED, '1');
        $this->assertContains(McpSettings::CONNECT_PAGE, $this->menu_for($this->agent));
        $this->assertNotContains(McpSettings::SETTINGS_PAGE, $this->menu_for($this->agent));

        $customer = self::factory()->user->create(['role' => 'subscriber']);
        $this->assertNotContains(McpSettings::CONNECT_PAGE, $this->menu_for($customer));
    }

    // --- On ------------------------------------------------------------------

    public function test_renders_the_connect_page_with_the_endpoint_the_agents_mcp_tokens_and_what_assistants_may_do(): void
    {
        Setting::set(McpSettings::ENABLED, '1');
        ApiToken::create_token($this->agent, 'MCP: Laptop', ['agent'], McpSettings::TOKEN_KIND);
        ApiToken::create_token($this->agent, 'Admin-made', ['agent']);
        $other = self::factory()->user->create(['role' => 'escalated_agent']);
        ApiToken::create_token($other, 'MCP: Theirs', ['agent'], McpSettings::TOKEN_KIND);

        $tokens = Admin_Mcp::tokens_for($this->agent);
        $this->assertCount(1, $tokens);
        $this->assertSame('Laptop', $tokens[0]['name']);
        $this->assertNull($tokens[0]['last_used_at']);
        $this->assertSame(['id', 'name', 'created_at', 'last_used_at', 'expires_at'], array_keys($tokens[0]));

        $html = $this->render('render_connect', $this->agent);
        $this->assertStringContainsString(esc_html(rest_url('escalated/v1/mcp')), $html);
        $this->assertStringContainsString('Laptop', $html);
        $this->assertStringNotContainsString('Theirs', $html);
        $this->assertStringNotContainsString('Admin-made', $html);
        $this->assertStringContainsString('It cannot reply to customers', $html);
        $this->assertStringContainsString('claude mcp add --transport http escalated', $html);
        $this->assertStringContainsString('YOUR_TOKEN', $html);
    }

    public function test_creates_a_token_once_an_agent_mcp_token_shown_on_the_next_page_and_never_again(): void
    {
        Setting::set(McpSettings::ENABLED, '1');

        $result = $this->screen->process('create_token', ['name' => '  Claude Code on my laptop '], $this->agent);
        $this->assertSame(201, $result['status']);
        $plain = $result['token'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plain);

        [$token] = $this->mcp_tokens();
        $this->assertSame('MCP: Claude Code on my laptop', $token->name);
        $this->assertSame(McpSettings::TOKEN_KIND, $token->kind);
        $this->assertSame(['agent'], json_decode($token->abilities, true));
        $this->assertNull($token->expires_at);
        $this->assertSame(hash('sha256', $plain), $token->token);
        $this->assertSame($this->agent, (int) $token->user_id);

        // It works on the MCP endpoint as this agent.
        $this->assertSame(200, $this->rpc($plain, 'ping')->get_status());

        // The page shows it once, filled into the instructions.
        set_transient('escalated_mcp_new_token_'.$this->agent, $plain, MINUTE_IN_SECONDS);
        $first = $this->render('render_connect', $this->agent);
        $this->assertStringContainsString($plain, $first);
        $this->assertStringContainsString('Bearer '.$plain, $first);
        $this->assertStringNotContainsString($plain, $this->render('render_connect', $this->agent));
    }

    public function test_needs_a_name_for_a_new_token(): void
    {
        Setting::set(McpSettings::ENABLED, '1');

        foreach (['', '   ', str_repeat('x', 65), null, ['x']] as $name) {
            $result = $this->screen->process('create_token', ['name' => $name], $this->agent);
            $this->assertSame(422, $result['status']);
            $this->assertArrayHasKey('name', $result['errors']);
        }

        $this->assertSame([], ApiToken::all());
    }

    public function test_revokes_the_agents_own_mcp_token_and_no_other(): void
    {
        Setting::set(McpSettings::ENABLED, '1');
        $mine = ApiToken::create_token($this->agent, 'MCP: Laptop', ['agent'], McpSettings::TOKEN_KIND)['record'];
        $other = self::factory()->user->create(['role' => 'escalated_agent']);
        $theirs = ApiToken::create_token($other, 'MCP: Theirs', ['agent'], McpSettings::TOKEN_KIND)['record'];
        $not_mcp = ApiToken::create_token($this->agent, 'Admin-made', ['agent'])['record'];

        $this->assertSame(404, $this->screen->process('revoke_token', ['id' => $theirs->id], $this->agent)['status']);
        $this->assertSame(404, $this->screen->process('revoke_token', ['id' => $not_mcp->id], $this->agent)['status']);
        $result = $this->screen->process('revoke_token', ['id' => $mine->id], $this->agent);
        $this->assertSame(200, $result['status']);
        $this->assertSame('Token revoked.', $result['message']);

        $this->assertNull(ApiToken::find($mine->id));
        $this->assertNotNull(ApiToken::find($theirs->id));
        $this->assertNotNull(ApiToken::find($not_mcp->id));
    }

    public function test_refuses_token_actions_to_a_user_without_agent_access(): void
    {
        Setting::set(McpSettings::ENABLED, '1');
        $customer = self::factory()->user->create(['role' => 'subscriber']);

        $this->assertSame(403, $this->screen->process('create_token', ['name' => 'Laptop'], $customer)['status']);
        $this->assertSame([], ApiToken::all());
    }

    // --- Escalated > MCP server ----------------------------------------------

    public function test_shows_the_mcp_settings_with_their_defaults(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);

        $this->assertSame([
            'mcp_enabled' => false,
            'mcp_allow_customer_replies' => false,
            'mcp_allow_ticket_updates' => true,
        ], McpSettings::all());
        $this->assertSame(rest_url('escalated/v1/mcp'), McpSettings::endpoint_url());
        $this->assertContains(McpSettings::SETTINGS_PAGE, $this->menu_for($admin));

        $html = $this->render('render_settings', $admin);
        $this->assertStringContainsString('Turn on the MCP server', $html);
        $this->assertStringContainsString(esc_html(rest_url('escalated/v1/mcp')), $html);
        $this->assertMatchesRegularExpression('/name="mcp_allow_ticket_updates" value="1"\s+checked/', $html);
    }

    public function test_reads_configuration_until_the_settings_are_saved(): void
    {
        add_filter('escalated_mcp_config', static fn ($value, $key) => $key === 'allow_ticket_updates' ? false : $value, 10, 2);

        $this->assertFalse(McpSettings::allow_ticket_updates());

        McpSettings::save(['mcp_allow_ticket_updates' => true]);
        $this->assertTrue(McpSettings::allow_ticket_updates());
    }

    public function test_saves_the_mcp_settings_to_the_settings_table(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);

        $result = $this->screen->process('save_settings', [
            'mcp_enabled' => '1',
            'mcp_allow_customer_replies' => '1',
            'mcp_allow_ticket_updates' => '0',
        ], $admin);

        $this->assertSame(200, $result['status']);
        $this->assertSame('1', Setting::get('mcp_enabled'));
        $this->assertSame('1', Setting::get('mcp_allow_customer_replies'));
        $this->assertSame('0', Setting::get('mcp_allow_ticket_updates'));
    }

    public function test_validates_the_mcp_settings(): void
    {
        $admin = self::factory()->user->create(['role' => 'administrator']);

        $result = $this->screen->process('save_settings', ['mcp_enabled' => 'maybe'], $admin);

        $this->assertSame(422, $result['status']);
        $this->assertSame(['mcp_enabled', 'mcp_allow_customer_replies', 'mcp_allow_ticket_updates'], array_keys($result['errors']));
        $this->assertNull(Setting::get('mcp_enabled'));
    }

    public function test_keeps_the_mcp_settings_from_agents(): void
    {
        $this->assertSame(403, $this->screen->process('save_settings', [
            'mcp_enabled' => '1', 'mcp_allow_customer_replies' => '1', 'mcp_allow_ticket_updates' => '1',
        ], $this->agent)['status']);
        $this->assertNull(Setting::get('mcp_enabled'));
        $this->assertNotContains(McpSettings::SETTINGS_PAGE, $this->menu_for($this->agent));
    }
}
