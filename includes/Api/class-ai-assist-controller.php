<?php

/**
 * AI assist routes (docs/ai-assist.md): the agent's Suggest reply, Summarize
 * and Rewrite, and the admin's settings, connections, test, model list and
 * usage log.
 *
 * These are wp-admin screen routes: they use the WordPress login cookie with
 * the `wp_rest` nonce, like the knowledge base and newsletter screens, not
 * API tokens.
 */

namespace Escalated\Api;

use Escalated\Models\AiConnection;
use Escalated\Models\Ticket;
use Escalated\Services\Ai\AiAssist;
use Escalated\Services\Ai\AiAssistAdmin;
use Escalated\Services\Ai\AiProviderException;
use Escalated\Services\Ai\AiSettings;
use Escalated\Services\TicketAccess;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

class Ai_Assist_Controller extends Base_Controller
{
    public function register_routes(): void
    {
        $agent = [$this, 'agent_check'];

        foreach (['suggest-reply' => 'suggest_reply', 'summarize' => 'summarize'] as $path => $callback) {
            register_rest_route($this->namespace, '/agent/tickets/(?P<id>\d+)/ai/'.$path, [[
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, $callback],
                'permission_callback' => $agent,
            ]]);
        }

        register_rest_route($this->namespace, '/agent/ai/rewrite', [[
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'rewrite'],
            'permission_callback' => $agent,
        ]]);

        $view = [$this, 'settings_view_check'];
        $manage = [$this, 'settings_manage_check'];

        register_rest_route($this->namespace, '/admin/settings/ai', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'index'], 'permission_callback' => $view],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'update'], 'permission_callback' => $manage],
        ]);
        register_rest_route($this->namespace, '/admin/settings/ai/usage', [[
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'usage'],
            'permission_callback' => $view,
        ]]);
        register_rest_route($this->namespace, '/admin/settings/ai/test', [[
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'test'],
            'permission_callback' => $manage,
        ]]);
        register_rest_route($this->namespace, '/admin/settings/ai/models', [[
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'models'],
            'permission_callback' => $manage,
        ]]);
        register_rest_route($this->namespace, '/admin/settings/ai/connections', [[
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'store_connection'],
            'permission_callback' => $manage,
        ]]);
        register_rest_route($this->namespace, '/admin/settings/ai/connections/(?P<id>\d+)', [
            ['methods' => 'PUT', 'callback' => [$this, 'update_connection'], 'permission_callback' => $manage],
            ['methods' => WP_REST_Server::DELETABLE, 'callback' => [$this, 'destroy_connection'], 'permission_callback' => $manage],
        ]);
    }

    // ---- Permission callbacks ------------------------------------------------

    /** Any signed-in agent; the ticket's own visibility is checked in the handler. */
    public function agent_check()
    {
        if (! is_user_logged_in()) {
            return $this->error('escalated_unauthorized', __('You must be logged in.', 'escalated'), 401);
        }
        if (! TicketAccess::is_staff(get_current_user_id())) {
            return $this->error('escalated_forbidden', __('Only agents can use AI assist.', 'escalated'), 403);
        }

        return true;
    }

    public function settings_view_check()
    {
        return $this->require_cap('escalated_settings_view');
    }

    public function settings_manage_check()
    {
        return $this->require_cap('escalated_settings_manage');
    }

    // ---- Agent ---------------------------------------------------------------

    public function suggest_reply(WP_REST_Request $request)
    {
        return $this->answer('suggest_reply', (int) $request['id'],
            static fn (AiAssist $assist, object $ticket, int $agent) => ['draft' => $assist->suggest_reply($ticket, $agent)]);
    }

    public function summarize(WP_REST_Request $request)
    {
        return $this->answer('summarize', (int) $request['id'],
            static fn (AiAssist $assist, object $ticket, int $agent) => ['summary' => $assist->summarize($ticket, $agent)]);
    }

    public function rewrite(WP_REST_Request $request)
    {
        if (! (new AiSettings)->feature_enabled('rewrite')) {
            return $this->not_found();
        }

        $text = $request->get_param('text');
        $action = $request->get_param('action');
        $language = $request->get_param('language');
        $errors = [];

        if (! is_string($text) || trim($text) === '') {
            $errors['text'] = __('Enter some text to rewrite.', 'escalated');
        } elseif (mb_strlen($text) > AiAssist::MAX_REWRITE_CHARACTERS) {
            $errors['text'] = __('The text is too long to rewrite.', 'escalated');
        }
        if (! is_string($action) || ! in_array($action, AiAssist::REWRITE_ACTIONS, true)) {
            $errors['action'] = __('Choose how to rewrite the text.', 'escalated');
        }
        if ($language !== null && $language !== '' && (! is_string($language) || mb_strlen($language) > 60)) {
            $errors['language'] = __('Name the language in 60 characters or fewer.', 'escalated');
        } elseif ($action === 'translate' && (! is_string($language) || trim($language) === '')) {
            $errors['language'] = __('Name the language to translate into.', 'escalated');
        }
        if ($errors !== []) {
            return new WP_REST_Response(['message' => reset($errors), 'errors' => $errors], 422);
        }

        return $this->answer('rewrite', null, static fn (AiAssist $assist, ?object $ticket, int $agent) => [
            'text' => $assist->rewrite((string) $text, (string) $action, is_string($language) && $language !== '' ? $language : null, $agent),
        ]);
    }

    /**
     * Feature off 404 (nothing sent) -> ticket not visible 404 -> no view
     * permission 403 -> over the per-agent rate limit 429 -> the provider
     * (422 with a readable message when it fails). escalated-laravel's order.
     *
     * @param  callable(AiAssist, ?object, int): array<string, string>  $call
     */
    private function answer(string $feature, ?int $ticket_id, callable $call)
    {
        $settings = new AiSettings;
        if (! $settings->feature_enabled($feature)) {
            return $this->not_found();
        }

        $agent = get_current_user_id();
        $ticket = null;

        if ($ticket_id !== null) {
            // Ticket::find applies the visibility scope for the signed-in
            // agent; allows() repeats it so this never relies on that alone.
            $ticket = Ticket::find($ticket_id);
            if (! $ticket || ! TicketAccess::allows((array) $ticket, $agent)) {
                return $this->error('escalated_not_found', __('Ticket not found.', 'escalated'), 404);
            }
            if (! current_user_can('escalated_ticket_view')) {
                return $this->error('escalated_forbidden', __('You cannot view this ticket.', 'escalated'), 403);
            }
        }

        $assist = new AiAssist($settings);
        if (! $assist->attempt($agent)) {
            $response = new WP_REST_Response(['message' => __('Too many AI requests. Try again in a minute.', 'escalated')], 429);
            $response->header('Retry-After', (string) $assist->retry_after($agent));

            return $response;
        }

        try {
            return new WP_REST_Response($call($assist, $ticket, $agent), 200);
        } catch (AiProviderException $e) {
            return new WP_REST_Response(['message' => $e->getMessage()], 422);
        }
    }

    // ---- Admin ---------------------------------------------------------------

    public function index()
    {
        return new WP_REST_Response((new AiAssistAdmin)->page_data(), 200);
    }

    public function update(WP_REST_Request $request)
    {
        $admin = new AiAssistAdmin;
        $errors = $admin->update_settings($this->input($request));
        if ($errors !== []) {
            return new WP_REST_Response(['message' => reset($errors), 'errors' => $errors], 422);
        }

        return new WP_REST_Response(['message' => 'AI assist settings updated.', 'settings' => (new AiSettings)->all()], 200);
    }

    public function store_connection(WP_REST_Request $request)
    {
        [$connection, $errors] = (new AiAssistAdmin)->store_connection($this->input($request));
        if ($connection === null) {
            return new WP_REST_Response(['message' => reset($errors), 'errors' => $errors], 422);
        }

        return new WP_REST_Response(['message' => 'Connection added.', 'connection' => $connection->to_admin_array()], 201);
    }

    public function update_connection(WP_REST_Request $request)
    {
        $connection = AiConnection::find((int) $request['id']);
        if ($connection === null) {
            return $this->error('escalated_not_found', __('Connection not found.', 'escalated'), 404);
        }

        $errors = (new AiAssistAdmin)->update_connection($connection, $this->input($request));
        if ($errors !== []) {
            return new WP_REST_Response(['message' => reset($errors), 'errors' => $errors], 422);
        }

        return new WP_REST_Response(['message' => 'Connection updated.', 'connection' => $connection->to_admin_array()], 200);
    }

    public function destroy_connection(WP_REST_Request $request)
    {
        $connection = AiConnection::find((int) $request['id']);
        if ($connection === null) {
            return $this->error('escalated_not_found', __('Connection not found.', 'escalated'), 404);
        }

        (new AiAssistAdmin)->destroy_connection($connection);

        return new WP_REST_Response(['message' => 'Connection deleted.'], 200);
    }

    public function test(WP_REST_Request $request)
    {
        [$status, $body] = (new AiAssistAdmin)->test($this->input($request));

        return new WP_REST_Response($body, $status);
    }

    public function models(WP_REST_Request $request)
    {
        [$status, $body] = (new AiAssistAdmin)->models($this->input($request));

        return new WP_REST_Response($body, $status);
    }

    public function usage()
    {
        return new WP_REST_Response(['data' => (new AiAssistAdmin)->usage_rows()], 200);
    }

    // ---- Helpers -------------------------------------------------------------

    /** @return array<string, mixed> the JSON or form body, without the route's own parameters */
    private function input(WP_REST_Request $request): array
    {
        $params = $request->get_json_params();
        if (! is_array($params) || $params === []) {
            $params = $request->get_body_params();
        }
        unset($params['id'], $params['_wpnonce']);

        return is_array($params) ? $params : [];
    }

    private function not_found(): WP_Error
    {
        return $this->error('rest_no_route', __('No route was found matching the URL and request method.', 'escalated'), 404);
    }

    /** @return true|WP_Error */
    private function require_cap(string $cap)
    {
        if (! is_user_logged_in()) {
            return $this->error('escalated_unauthorized', __('You must be logged in.', 'escalated'), 401);
        }
        if (! current_user_can($cap)) {
            return $this->error('escalated_forbidden', __('You do not have permission to manage AI assist.', 'escalated'), 403);
        }

        return true;
    }
}
