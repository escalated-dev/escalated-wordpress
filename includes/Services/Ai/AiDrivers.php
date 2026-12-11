<?php

namespace Escalated\Services\Ai;

use Escalated\Models\AiConnection;

/** Resolves a connection's driver name to its implementation. */
class AiDrivers
{
    public function for(AiConnection $connection): AiDriver
    {
        switch ($connection->driver) {
            case AiConnection::DRIVER_OPENAI_COMPATIBLE:
                return new OpenAiCompatibleDriver;
            case AiConnection::DRIVER_ANTHROPIC:
                return new AnthropicDriver;
        }

        throw new \InvalidArgumentException("Unknown AI driver [{$connection->driver}].");
    }
}
