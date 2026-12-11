<?php

namespace Escalated\Admin;

use Escalated\Models\AiConnection;
use Escalated\Services\Ai\AiAssistAdmin;

/**
 * Escalated > AI assist (docs/ai-assist.md): settings, provider connections,
 * "Test connection", "Fetch models" and the usage log. The page stays
 * reachable while AI assist is off so an admin can set it up and turn it on.
 *
 * The forms post back to this screen (admin_init) and run through
 * AiAssistAdmin, the same code the REST routes use. Test connection and Fetch
 * models call the REST routes from assets/js/ai-assist-admin.js.
 */
class Admin_Ai_Assist
{
    public const PAGE = 'escalated-ai-assist';

    /**
     * Provider presets: label => [driver, base URL]. Custom keeps whatever
     * the admin types. Same list as escalated-laravel's docs/ai-assist.md.
     */
    public const PRESETS = [
        'openai' => ['OpenAI (ChatGPT)', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://api.openai.com/v1'],
        'anthropic' => ['Anthropic (Claude)', AiConnection::DRIVER_ANTHROPIC, 'https://api.anthropic.com'],
        'openrouter' => ['OpenRouter', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://openrouter.ai/api/v1'],
        'gemini' => ['Google Gemini', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://generativelanguage.googleapis.com/v1beta/openai'],
        'mistral' => ['Mistral', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://api.mistral.ai/v1'],
        'groq' => ['Groq', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://api.groq.com/openai/v1'],
        'deepseek' => ['DeepSeek', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://api.deepseek.com/v1'],
        'xai' => ['xAI', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'https://api.x.ai/v1'],
        'ollama' => ['Ollama (local)', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'http://localhost:11434/v1'],
        'lmstudio' => ['LM Studio (local)', AiConnection::DRIVER_OPENAI_COMPATIBLE, 'http://localhost:1234/v1'],
        'custom' => ['Custom', '', ''],
    ];

    private const FLASH = 'escalated_ai_admin_flash_';

    public function __construct()
    {
        add_action('admin_init', [$this, 'handle_post']);
    }

    public function render(): void
    {
        if (! current_user_can('escalated_settings_view')) {
            wp_die(esc_html__('Permission denied.', 'escalated'));
        }

        $data = (new AiAssistAdmin)->page_data();
        $settings = $data['settings'];
        $connections = $data['connections'];
        $usage = $data['usage'];
        $presets = self::PRESETS;
        $can_manage = current_user_can('escalated_settings_manage');
        $flash = get_transient(self::FLASH.get_current_user_id());
        delete_transient(self::FLASH.get_current_user_id());
        $flash = is_array($flash) ? $flash : ['message' => '', 'errors' => []];

        wp_enqueue_script('escalated-ai-assist-admin', ESCALATED_PLUGIN_URL.'assets/js/ai-assist-admin.js', [], ESCALATED_VERSION, true);
        wp_localize_script('escalated-ai-assist-admin', 'escalatedAiAdmin', [
            'restUrl' => esc_url_raw(rest_url('escalated/v1/admin/settings/ai/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'presets' => array_map(static fn ($p) => ['driver' => $p[1], 'base_url' => $p[2]], self::PRESETS),
            'i18n' => [
                'testing' => __('Testing...', 'escalated'),
                'fetching' => __('Fetching models...', 'escalated'),
                'failed' => __('The request failed.', 'escalated'),
                'noModels' => __('The provider listed no models.', 'escalated'),
                'chooseModel' => __('Choose a model', 'escalated'),
            ],
        ]);

        include ESCALATED_PLUGIN_DIR.'templates/admin/ai-assist.php';
    }

    /**
     * The screen's form posts: save settings, add, update or delete a
     * connection. Redirects back with a flash message.
     */
    public function handle_post(): void
    {
        if (! isset($_POST['escalated_ai_action'])) {
            return;
        }

        if (! current_user_can('escalated_settings_manage')) {
            wp_die(esc_html__('Permission denied.', 'escalated'), 403);
        }

        if (! wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_escalated_nonce'] ?? '')), 'escalated_ai_assist')) {
            wp_die(esc_html__('Security check failed.', 'escalated'));
        }

        $result = $this->process(sanitize_key(wp_unslash($_POST['escalated_ai_action'])), wp_unslash($_POST));
        set_transient(self::FLASH.get_current_user_id(), $result, MINUTE_IN_SECONDS);

        wp_safe_redirect(admin_url('admin.php?page='.self::PAGE));
        exit;
    }

    /**
     * Run one form action. Split from handle_post() so tests can call it
     * without the redirect.
     *
     * @param  array<string, mixed>  $input  unslashed $_POST
     * @return array{message: string, errors: array<string, string>}
     */
    public function process(string $action, array $input): array
    {
        $admin = new AiAssistAdmin;

        switch ($action) {
            case 'save_settings':
                $values = [];
                foreach (array_keys(\Escalated\Services\Ai\AiSettings::KEYS) as $key) {
                    if (array_key_exists($key, $input)) {
                        $values[$key] = is_string($input[$key]) ? $input[$key] : '';
                    }
                }
                $errors = $admin->update_settings($values);

                return ['message' => $errors === [] ? __('AI assist settings updated.', 'escalated') : '', 'errors' => $errors];

            case 'store_connection':
                [$connection, $errors] = $admin->store_connection($this->connection_input($input));

                return ['message' => $connection ? __('Connection added.', 'escalated') : '', 'errors' => $errors];

            case 'update_connection':
                $connection = AiConnection::find(absint($input['connection_id'] ?? 0));
                if (! $connection) {
                    return ['message' => '', 'errors' => ['connection_id' => __('Connection not found.', 'escalated')]];
                }
                $errors = $admin->update_connection($connection, $this->connection_input($input));

                return ['message' => $errors === [] ? __('Connection updated.', 'escalated') : '', 'errors' => $errors];

            case 'delete_connection':
                $connection = AiConnection::find(absint($input['connection_id'] ?? 0));
                if ($connection) {
                    $admin->destroy_connection($connection);
                }

                return ['message' => __('Connection deleted.', 'escalated'), 'errors' => []];
        }

        return ['message' => '', 'errors' => []];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function connection_input(array $input): array
    {
        $fields = [];
        foreach (['name', 'driver', 'base_url', 'api_key', 'model', 'is_active', 'clear_api_key'] as $key) {
            if (array_key_exists($key, $input) && is_string($input[$key])) {
                $fields[$key] = $input[$key];
            }
        }
        if (! array_key_exists('is_active', $fields)) {
            $fields['is_active'] = '0';
        }

        return $fields;
    }
}
