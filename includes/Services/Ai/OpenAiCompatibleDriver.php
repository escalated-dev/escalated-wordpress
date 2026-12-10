<?php

namespace Escalated\Services\Ai;

use Escalated\Models\AiConnection;

/**
 * The OpenAI Chat Completions wire format at any base URL: OpenAI, OpenRouter,
 * Gemini's OpenAI endpoint, Mistral, Groq, DeepSeek, xAI, Azure OpenAI, and
 * local servers (Ollama, LM Studio) that need no key.
 */
class OpenAiCompatibleDriver extends HttpDriver
{
    public function complete(AiConnection $connection, string $system, string $user, int $max_tokens, float $temperature): AiResult
    {
        $url = $this->url($connection, 'chat/completions');
        $tokens_parameter = $this->is_openai($connection) ? 'max_completion_tokens' : 'max_tokens';
        $with_temperature = ! $this->temperature_unsupported($connection);
        $swapped_tokens = false;
        $response = null;

        // At most one retry for each parameter a model may refuse.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $body = [
                'model' => $connection->model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                $tokens_parameter => $max_tokens,
            ];
            if ($with_temperature) {
                $body['temperature'] = $temperature;
            }

            $response = $this->send($connection, 'POST', $url, $body);

            if ($response->successful()) {
                return $this->result($connection, $response->json());
            }

            if ($with_temperature && $this->refuses_temperature($response)) {
                $with_temperature = false;
                $this->remember_temperature_unsupported($connection);

                continue;
            }

            if (! $swapped_tokens && $response->status === 400 && str_contains($response->body, 'max_completion_tokens')) {
                $tokens_parameter = $tokens_parameter === 'max_tokens' ? 'max_completion_tokens' : 'max_tokens';
                $swapped_tokens = true;

                continue;
            }

            throw $this->failure($connection, $response);
        }

        throw $this->failure($connection, $response);
    }

    public function models(AiConnection $connection): array
    {
        $response = $this->send($connection, 'GET', $this->url($connection, 'models'));

        if (! $response->successful()) {
            throw $this->failure($connection, $response);
        }

        $json = $response->json();

        return $this->model_ids(self::dig($json, 'data') ?? self::dig($json, 'models'));
    }

    protected function headers(AiConnection $connection): array
    {
        $headers = [];
        $key = (string) $connection->api_key;

        if ($key !== '') {
            $headers['Authorization'] = 'Bearer '.$key;
            // Azure OpenAI authenticates with api-key instead.
            if (str_contains($this->host($connection), '.openai.azure.com')) {
                $headers['api-key'] = $key;
            }
        }

        // OpenRouter attributes requests to the app that sends them.
        if ($this->host($connection) === 'openrouter.ai') {
            $url = (string) home_url();
            if ($url !== '') {
                $headers['HTTP-Referer'] = $url;
            }
            $name = trim(wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES));
            $headers['X-Title'] = $name !== '' ? $name : 'Escalated';
        }

        return $headers;
    }

    /** @param mixed $json */
    private function result(AiConnection $connection, $json): AiResult
    {
        $message = self::dig($json, 'choices.0.message');
        $content = self::dig($message, 'content');

        if (is_array($content)) {
            $content = implode('', array_map(
                static fn ($part) => is_array($part) ? (string) ($part['text'] ?? '') : (is_string($part) ? $part : ''),
                $content
            ));
        }

        $text = trim((string) $content);

        if ($text === '') {
            $refusal = self::dig($message, 'refusal');

            if (is_string($refusal) && $refusal !== '') {
                throw new AiProviderException($this->clean($connection, 'The model declined: '.$refusal));
            }
            if (self::dig($json, 'choices.0.finish_reason') === 'length') {
                throw new AiProviderException('The model used up the output token limit before answering. Raise "Max output tokens" in AI assist settings.');
            }

            throw new AiProviderException('The provider returned an empty answer.');
        }

        return new AiResult(
            $text,
            self::int_or_null(self::dig($json, 'usage.prompt_tokens')),
            self::int_or_null(self::dig($json, 'usage.completion_tokens')),
            is_string(self::dig($json, 'model')) ? self::dig($json, 'model') : null,
        );
    }

    private function url(AiConnection $connection, string $path): string
    {
        return rtrim($connection->base_url, '/').'/'.$path;
    }

    private function host(AiConnection $connection): string
    {
        return strtolower((string) wp_parse_url($connection->base_url, PHP_URL_HOST));
    }

    private function is_openai(AiConnection $connection): bool
    {
        return $this->host($connection) === 'api.openai.com';
    }
}
