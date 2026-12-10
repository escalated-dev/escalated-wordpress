<?php

namespace Escalated\Services\Ai;

/** A provider's HTTP answer, as the drivers read it. */
final class ProviderResponse
{
    public int $status;

    public string $body;

    public function __construct(int $status, string $body)
    {
        $this->status = $status;
        $this->body = $body;
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /** @return mixed the decoded JSON body, or null */
    public function json()
    {
        return json_decode($this->body, true);
    }
}
