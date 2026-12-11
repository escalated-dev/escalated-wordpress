<?php

namespace Escalated\Services\Ai;

/**
 * A provider call failed. The message is safe to show an agent or admin: it
 * is the provider's own error text (trimmed), or a plain description of a
 * timeout or unreadable answer. It never contains the API key.
 */
class AiProviderException extends \RuntimeException
{
    public ?int $status;

    public function __construct(string $message, ?int $status = null)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
