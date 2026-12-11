<?php

namespace Escalated\Services\Ai;

use Escalated\Models\AiConnection;

/**
 * Anthropic's native Messages API (https://api.anthropic.com, version
 * 2023-06-01). A base URL with or without the trailing /v1 both work.
 */
class AnthropicDriver extends HttpDriver
{
    public const VERSION = '2023-06-01';

    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';

    public function complete(AiConnection $connection, string $system, string $user, int $max_tokens, float $temperature): AiResult
    {
        $url = $this->url($connection, 'messages');
        $with_temperature = ! $this->temperature_unsupported($connection);
        $response = null;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $body = [
                'model' => $connection->model,
                'max_tokens' => $max_tokens,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ];
            if ($with_temperature) {
                $body['temperature'] = $temperature;
            }

            $response = $this->send($connection, 'POST', $url, $body);

            if ($response->successful()) {
                return $this->result($response->json());
            }

            if ($with_temperature && $this->refuses_temperature($response)) {
                $with_temperature = false;
                $this->remember_temperature_unsupported($connection);

                continue;
            }

            throw $this->failure($connection, $response);
        }

        throw $this->failure($connection, $response);
    }

    public function models(AiConnection $connection): array
    {
        $response = $this->send($connection, 'GET', $this->url($connection, 'models').'?limit=1000');

        if (! $response->successful()) {
            throw $this->failure($connection, $response);
        }

        return $this->model_ids(self::dig($response->json(), 'data'));
    }

    protected function headers(AiConnection $connection): array
    {
        $headers = ['anthropic-version' => self::VERSION];
        $key = (string) $connection->api_key;

        if ($key !== '') {
            $headers['x-api-key'] = $key;
        }

        return $headers;
    }

    /** @param mixed $json */
    private function result($json): AiResult
    {
        // Thinking blocks and any other non-text blocks are skipped.
        $text = '';
        $blocks = self::dig($json, 'content');
        foreach (is_array($blocks) ? $blocks : [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        $text = trim($text);

        if ($text === '') {
            $stop = self::dig($json, 'stop_reason');
            if ($stop === 'refusal') {
                throw new AiProviderException('The model declined to answer this request.');
            }
            if ($stop === 'max_tokens') {
                throw new AiProviderException('The model used up the output token limit before answering. Raise "Max output tokens" in AI assist settings.');
            }

            throw new AiProviderException('The provider returned an empty answer.');
        }

        return new AiResult(
            $text,
            self::int_or_null(self::dig($json, 'usage.input_tokens')),
            self::int_or_null(self::dig($json, 'usage.output_tokens')),
            is_string(self::dig($json, 'model')) ? self::dig($json, 'model') : null,
        );
    }

    private function url(AiConnection $connection, string $path): string
    {
        $base = rtrim($connection->base_url !== '' ? $connection->base_url : self::DEFAULT_BASE_URL, '/');

        return (str_ends_with($base, '/v1') ? $base : $base.'/v1').'/'.$path;
    }
}
