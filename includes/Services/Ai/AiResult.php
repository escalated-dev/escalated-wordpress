<?php

namespace Escalated\Services\Ai;

/** What a provider returned for one completion. */
final class AiResult
{
    public string $text;

    public ?int $input_tokens;

    public ?int $output_tokens;

    public ?string $model;

    public function __construct(string $text, ?int $input_tokens = null, ?int $output_tokens = null, ?string $model = null)
    {
        $this->text = $text;
        $this->input_tokens = $input_tokens;
        $this->output_tokens = $output_tokens;
        $this->model = $model;
    }
}
