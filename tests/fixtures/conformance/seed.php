<?php

use Escalated\Models\ApiToken;
use Escalated\Models\CannedResponse;
use Escalated\Models\Department;
use Escalated\Models\Macro;
use Escalated\Models\Setting;
use Escalated\Models\Ticket;
use Escalated\Support\BrowserExtensions;
use Escalated\Support\McpSettings;

if (! defined('WP_CLI') || ! WP_CLI || wp_parse_url(home_url(), PHP_URL_HOST) !== '127.0.0.1') {
    exit(1);
}

$agent = wp_insert_user(['user_login' => 'desk_agent', 'role' => 'escalated_agent', 'user_email' => 'agent@example.test',
    'display_name' => 'Desk Agent', 'user_pass' => wp_generate_password(48)]);
$admin = get_user_by('login', 'staff_admin')->ID;
if (is_wp_error($agent) || ! $admin) {
    WP_CLI::error('Use an empty local test site.');
}
$other = wp_insert_user(['user_login' => 'other_agent', 'role' => 'escalated_agent', 'user_email' => 'other@example.test',
    'display_name' => 'Second Agent', 'user_pass' => wp_generate_password(48)]);
if (is_wp_error($other)) {
    WP_CLI::error('Could not create the second agent.');
}

$inbound = bin2hex(random_bytes(32));
Setting::set(McpSettings::ENABLED, '1');
Setting::set('inbound_email_enabled', '1');
Setting::set('postmark_inbound_token', $inbound);
$department = Department::create(['name' => 'Support', 'slug' => 'support']);
Macro::create(['name' => 'Raise priority', 'actions' => [['type' => 'change_priority', 'value' => 'high']], 'is_shared' => 1, 'created_by' => $agent]);
$invalid = Macro::create(['name' => 'Invalid assignee', 'actions' => [
    ['type' => 'priority', 'value' => 'urgent'],
    ['type' => 'assign_to', 'value' => 2147483000],
], 'is_shared' => 1, 'created_by' => $agent]);
CannedResponse::create(['title' => 'Greeting', 'body' => 'Hello!', 'is_shared' => 1, 'created_by' => $agent]);
foreach (range(1, 4) as $i) {
    Ticket::create(['reference' => Ticket::generate_reference(), 'subject' => 'Parcel '.$i, 'description' => 'Where is my parcel?',
        'status' => 'open', 'priority' => 'medium', 'guest_name' => 'Pat', 'guest_email' => 'pat@example.test',
        'department_id' => $department, 'assigned_to' => $i === 1 ? $agent : null]);
}
wp_set_current_user($agent);
$callback = 'https://'.str_repeat('a', 32).'.chromiumapp.org/';
$approve = static function () use ($callback): string {
    $result = BrowserExtensions::decision([
        'redirect_uri' => $callback, 'state' => 'test', 'code_challenge_method' => 'S256',
        'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'client_name' => 'Contract',
        'decision' => 'approve', '_wpnonce' => wp_create_nonce('escalated_extension'),
    ]);
    parse_str(wp_parse_url($result['redirect'], PHP_URL_QUERY), $params);

    return $params['code'];
};
$expires = time() + HOUR_IN_SECONDS;
$session = WP_Session_Tokens::get_instance($admin)->create($expires);
$limited = ApiToken::create_token($agent, 'At limit', ['agent'])['token'];
set_transient('escalated_rate_'.substr(hash('sha256', $limited), 0, 16), (int) Setting::get('api_rate_limit', 60), MINUTE_IN_SECONDS);
$vars = [
    'LIMITED_TOKEN' => $limited,
    'WEB_SESSION' => AUTH_COOKIE.'='.rawurlencode(wp_generate_auth_cookie($admin, $expires, 'auth', $session)).'; '.
        LOGGED_IN_COOKIE.'='.rawurlencode(wp_generate_auth_cookie($admin, $expires, 'logged_in', $session)),
    'INVALID_MACRO' => (string) $invalid,
    'URL' => rest_url('escalated/v1'),
    'NATIVE_TOKEN' => ApiToken::create_token($agent, 'Native checks', ['agent'])['token'],
    'TOKEN' => ApiToken::create_token($agent, 'Contract', ['agent'])['token'],
    'MAIL_TOKEN' => ApiToken::create_token($agent, 'Mail checks', ['agent'])['token'],
    'REVOCABLE_TOKEN' => ApiToken::create_token($agent, 'Disposable', ['agent'])['token'],
    'ADMIN_TOKEN' => ApiToken::create_token($admin, 'Admin', ['admin', 'agent'])['token'],
    'MCP_TOKEN' => ApiToken::create_token($agent, 'MCP: Contract', ['agent'], McpSettings::TOKEN_KIND)['token'],
    'POSTMARK_PATH' => '/wp-json/escalated/v1/inbound/postmark',
    'POSTMARK_TOKEN' => $inbound,
    'FORBIDDEN_TRANSITION' => 'open:live',
    'CONNECT_REDIRECT_URI' => $callback,
    'CONNECT_VERIFIER' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk',
    'CONNECT_CODE' => $approve(),
    'CONNECT_CODE_2' => $approve(),
];
WP_CLI::line(wp_json_encode($vars));
