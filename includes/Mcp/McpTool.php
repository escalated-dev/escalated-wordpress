<?php

namespace Escalated\Mcp;

use Escalated\Models\Ticket;
use Escalated\Services\TicketAccess;

/**
 * One MCP tool. Tools run as the agent who owns the token: the MCP endpoint
 * runs inside TicketAccess::run_as() for that agent, so ticket lookups go
 * through the same visibility rules as the agent screens, and writes go
 * through the same services (TicketService, AssignmentService).
 */
abstract class McpTool
{
    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /**
     * JSON Schema properties of the arguments object. They are also the
     * validation rules (see validate()), plus maxLength where a property
     * has one only for validation.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function properties(): array;

    /** @return list<string> */
    protected function required(): array
    {
        return [];
    }

    /**
     * Longest value, in characters, of each string argument.
     *
     * @return array<string, int>
     */
    protected function max_lengths(): array
    {
        return [];
    }

    /**
     * Run the tool. Returns the structured result (a JSON object).
     *
     * @param  array<string, mixed>  $arguments  validated
     * @return array<string, mixed>
     *
     * @throws ToolException
     */
    abstract public function handle(array $arguments, int $user): array;

    /**
     * MCP tool annotations (readOnlyHint, destructiveHint, idempotentHint,
     * openWorldHint). Hints only: clients must not rely on them.
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /** Whether the admin settings offer this tool. Off: not listed, and a call fails with disabled_message(). */
    public function enabled(): bool
    {
        return true;
    }

    public function disabled_message(): string
    {
        return "The {$this->name()} tool is turned off by your Escalated admin.";
    }

    /**
     * The permission slugs a call with these arguments needs while roles &
     * permissions is on.
     *
     * @param  array<string, mixed>  $arguments
     * @return list<string>
     */
    public function permissions_for(array $arguments): array
    {
        return ['ticket.view'];
    }

    /**
     * Whether tools/list shows the tool to an agent with these permissions.
     *
     * @param  list<string>  $granted
     */
    public function visible_with(array $granted): bool
    {
        return array_diff($this->permissions_for([]), $granted) === [];
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $properties = $this->properties();
        $schema = [
            'type' => 'object',
            'properties' => $properties === [] ? new \stdClass : $properties,
            'additionalProperties' => false,
        ];

        if ($this->required() !== []) {
            $schema['required'] = $this->required();
        }

        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schema,
            'annotations' => array_merge(['title' => $this->title()], $this->annotations()),
        ];
    }

    /**
     * Check the arguments against the schema. Returns the arguments the
     * schema knows, cast to their types, and the problems found. Unknown
     * arguments are dropped.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function validate(array $arguments): array
    {
        $valid = [];
        $errors = [];
        $max = $this->max_lengths();

        foreach ($this->properties() as $name => $rule) {
            $present = array_key_exists($name, $arguments) && $arguments[$name] !== null;
            $value = $present ? $arguments[$name] : null;

            if (in_array($name, $this->required(), true) && (! $present || (is_string($value) && trim($value) === ''))) {
                $errors[] = "The {$name} field is required.";

                continue;
            }
            if (! $present) {
                continue;
            }

            switch ($rule['type'] ?? 'string') {
                case 'boolean':
                    if (! in_array($value, [true, false, 0, 1, '0', '1'], true)) {
                        $errors[] = "The {$name} field must be true or false.";

                        continue 2;
                    }
                    $value = (bool) $value;
                    break;
                case 'integer':
                    if (! is_int($value) && ! (is_string($value) && preg_match('/^-?\d+$/', $value))) {
                        $errors[] = "The {$name} field must be an integer.";

                        continue 2;
                    }
                    $value = (int) $value;
                    if (isset($rule['minimum']) && $value < $rule['minimum']) {
                        $errors[] = "The {$name} field must be at least {$rule['minimum']}.";

                        continue 2;
                    }
                    if (isset($rule['maximum']) && $value > $rule['maximum']) {
                        $errors[] = "The {$name} field must not be greater than {$rule['maximum']}.";

                        continue 2;
                    }
                    break;
                default:
                    if (! is_string($value)) {
                        $errors[] = "The {$name} field must be a string.";

                        continue 2;
                    }
                    $length = mb_strlen($value);
                    if (isset($rule['minLength']) && $length < $rule['minLength']) {
                        $errors[] = "The {$name} field must be at least {$rule['minLength']} characters.";

                        continue 2;
                    }
                    if (isset($max[$name]) && $length > $max[$name]) {
                        $errors[] = "The {$name} field must not be greater than {$max[$name]} characters.";

                        continue 2;
                    }
                    if (isset($rule['enum']) && ! in_array($value, $rule['enum'], true)) {
                        $errors[] = "The selected {$name} is invalid.";

                        continue 2;
                    }
            }

            $valid[$name] = $value;
        }

        return [$valid, $errors];
    }

    /**
     * The ticket with this reference (ESC-1042) or id, if the agent may see
     * it. A ticket that does not exist and one the agent may not see get the
     * same answer, so a call cannot tell them apart.
     *
     * @throws ToolException
     */
    protected function find_ticket(string $reference, int $user): object
    {
        $reference = ltrim(trim($reference), '#');
        $ticket = null;

        if ($reference !== '') {
            $ticket = Ticket::find_by_reference($reference)
                ?? (strtoupper($reference) !== $reference ? Ticket::find_by_reference(strtoupper($reference)) : null)
                ?? (ctype_digit($reference) ? Ticket::find((int) $reference) : null);
        }

        if (! $ticket || ! TicketAccess::allows((array) $ticket, $user)) {
            throw new ToolException("Ticket {$reference} was not found, or you do not have access to it.");
        }

        return $ticket;
    }
}
