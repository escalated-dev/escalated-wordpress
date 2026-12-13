<?php

namespace Escalated\Services\Ai;

use Escalated\Models\AiConnection;

/**
 * The parts both drivers share: the HTTP call, timeouts and error text.
 *
 * Requests go through wp_remote_request() (not wp_safe_remote_request()), so
 * local servers such as Ollama and LM Studio work; only an admin can add a
 * connection. Redirects are never followed.
 */
abstract class HttpDriver implements AiDriver
{
    private const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /** Headers the driver sends on every request, including authentication. */
    abstract protected function headers(AiConnection $connection): array;

    /**
     * @param  array<string, mixed>  $body
     *
     * @throws AiProviderException on a connection failure or timeout
     */
    protected function send(AiConnection $connection, string $method, string $url, array $body = []): ProviderResponse
    {
        $timeout = AiSettings::timeout();
        $args = [
            'method' => $method,
            'timeout' => $timeout,
            'redirection' => 0,
            'limit_response_size' => self::MAX_RESPONSE_BYTES + 1,
            'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'] + $this->headers($connection),
        ];
        if ($method !== 'GET') {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            $error = $response->get_error_message();
            $message = str_contains(strtolower($error), 'timed out')
                ? 'The provider did not answer within '.$timeout.' seconds.'
                : 'Could not connect to the provider: '.$error;

            throw new AiProviderException($this->clean($connection, $message));
        }

        $text = (string) wp_remote_retrieve_body($response);
        if (strlen($text) > self::MAX_RESPONSE_BYTES) {
            throw new AiProviderException('The provider response exceeded the size limit.');
        }

        return new ProviderResponse((int) wp_remote_retrieve_response_code($response), $text);
    }

    /** The provider's own error text, or a plain description of the status. */
    protected function error_message(AiConnection $connection, ProviderResponse $response): string
    {
        $json = $response->json();
        $candidates = [];

        if (is_array($json)) {
            $first = array_is_list($json) && isset($json[0]) && is_array($json[0]) ? $json[0] : $json;
            $candidates = [
                self::dig($first, 'error.message'),
                self::dig($first, 'error'),
                self::dig($first, 'message'),
                self::dig($first, 'detail'),
                self::dig($first, 'detail.0.msg'),
            ];
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $this->clean($connection, 'The provider answered '.$response->status.': '.trim($candidate));
            }
        }

        switch ($response->status) {
            case 401:
            case 403:
                return 'The provider refused the API key ('.$response->status.').';
            case 404:
                return 'The provider answered 404. Check the base URL and the model name.';
            case 429:
                return 'The provider is rate limiting this key (429). Try again shortly.';
            default:
                return 'The provider answered '.$response->status.'.';
        }
    }

    /** Shorten provider text and make sure the key can never be echoed back. */
    protected function clean(AiConnection $connection, string $message): string
    {
        $key = (string) $connection->api_key;
        if ($key !== '') {
            $message = str_replace($key, '[api key]', $message);
        }
        $message = preg_replace('/\s+/u', ' ', $message) ?? $message;

        return mb_strlen($message) > 300 ? rtrim(mb_substr($message, 0, 300)).'...' : $message;
    }

    protected function failure(AiConnection $connection, ProviderResponse $response): AiProviderException
    {
        return new AiProviderException($this->error_message($connection, $response), $response->status);
    }

    /**
     * Some models refuse a `temperature` (reasoning models, the newest Claude
     * models). After one refusal the connection's model is remembered for a
     * day, so later requests skip the parameter instead of failing first.
     */
    protected function temperature_unsupported(AiConnection $connection): bool
    {
        return (bool) get_transient($this->temperature_cache_key($connection));
    }

    protected function remember_temperature_unsupported(AiConnection $connection): void
    {
        set_transient($this->temperature_cache_key($connection), 1, DAY_IN_SECONDS);
    }

    protected function refuses_temperature(ProviderResponse $response): bool
    {
        return $response->status === 400 && str_contains(strtolower($response->body), 'temperature');
    }

    private function temperature_cache_key(AiConnection $connection): string
    {
        return 'escalated_ai_notemp_'.sha1($connection->driver.'|'.$connection->base_url.'|'.$connection->model);
    }

    /**
     * @param  mixed  $data
     * @return list<string>
     */
    protected function model_ids($data): array
    {
        $ids = [];
        foreach (is_array($data) ? $data : [] as $model) {
            $id = is_array($model) ? ($model['id'] ?? null) : null;
            if (is_string($id) && $id !== '') {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        natcasesort($ids);

        return array_values($ids);
    }

    /**
     * A value from nested arrays by dotted path (Laravel's data_get).
     *
     * @param  mixed  $data
     * @return mixed
     */
    public static function dig($data, string $path)
    {
        foreach (explode('.', $path) as $segment) {
            if (! is_array($data) || ! array_key_exists($segment, $data)) {
                return null;
            }
            $data = $data[$segment];
        }

        return $data;
    }

    /** @param mixed $value */
    protected static function int_or_null($value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
