<?php

namespace Escalated\Models;

use Escalated\Escalated;
use Escalated\Support\SecretBox;

/**
 * An AI assist provider connection (docs/ai-assist.md).
 *
 * `api_key` is sealed with SecretBox in the database and held in plain text
 * only on this object while a request is being made. The admin screen and the
 * REST answers see `api_key_set`, never the key.
 */
class AiConnection
{
    public const DRIVER_OPENAI_COMPATIBLE = 'openai_compatible';

    public const DRIVER_ANTHROPIC = 'anthropic';

    public const DRIVERS = [self::DRIVER_OPENAI_COMPATIBLE, self::DRIVER_ANTHROPIC];

    /** SecretBox context for the stored key. */
    public const KEY_CONTEXT = 'ai-connection-api-key';

    public ?int $id = null;

    public string $name = '';

    public string $driver = self::DRIVER_OPENAI_COMPATIBLE;

    public string $base_url = '';

    /** The plain key, or null when none is saved. */
    public ?string $api_key = null;

    public string $model = '';

    public bool $is_active = true;

    public ?string $created_at = null;

    public static function table(): string
    {
        return Escalated::table('ai_connections');
    }

    public static function find(int $id): ?self
    {
        $db = Escalated::db();
        $row = $db->get_row($db->prepare('SELECT * FROM '.static::table().' WHERE id = %d', $id));

        return $row ? self::from_row($row) : null;
    }

    /** @return list<self> oldest first */
    public static function all(): array
    {
        $db = Escalated::db();

        return array_map([self::class, 'from_row'], $db->get_results('SELECT * FROM '.static::table().' ORDER BY id ASC') ?: []);
    }

    public static function first_active(): ?self
    {
        $db = Escalated::db();
        $row = $db->get_row('SELECT * FROM '.static::table().' WHERE is_active = 1 ORDER BY id ASC LIMIT 1');

        return $row ? self::from_row($row) : null;
    }

    public static function any_active(): bool
    {
        return self::first_active() !== null;
    }

    public static function from_row(object $row): self
    {
        $connection = new self;
        $connection->id = (int) $row->id;
        $connection->name = (string) $row->name;
        $connection->driver = (string) $row->driver;
        $connection->base_url = (string) $row->base_url;
        $connection->api_key = SecretBox::open($row->api_key ?? null, self::KEY_CONTEXT);
        $connection->model = (string) $row->model;
        $connection->is_active = (bool) (int) $row->is_active;
        $connection->created_at = $row->created_at ?? null;

        return $connection;
    }

    public function has_api_key(): bool
    {
        return $this->api_key !== null && $this->api_key !== '';
    }

    /** Insert or update. Returns false when the database refused. */
    public function save(): bool
    {
        $db = Escalated::db();
        $now = current_time('mysql');
        $data = [
            'name' => $this->name,
            'driver' => $this->driver,
            'base_url' => $this->base_url,
            'api_key' => $this->has_api_key() ? SecretBox::seal((string) $this->api_key, self::KEY_CONTEXT) : null,
            'model' => $this->model,
            'is_active' => $this->is_active ? 1 : 0,
            'updated_at' => $now,
        ];

        if ($this->id === null) {
            $data['created_at'] = $now;
            if ($db->insert(static::table(), $data) === false) {
                return false;
            }
            $this->id = (int) $db->insert_id;

            return true;
        }

        return $db->update(static::table(), $data, ['id' => $this->id]) !== false;
    }

    public function delete(): bool
    {
        return $this->id !== null && Escalated::db()->delete(static::table(), ['id' => $this->id]) !== false;
    }

    /**
     * The shape the admin screen receives. Never includes the key.
     *
     * @return array{id: int, name: string, driver: string, base_url: string, model: string, is_active: bool, api_key_set: bool}
     */
    public function to_admin_array(): array
    {
        return [
            'id' => (int) $this->id,
            'name' => $this->name,
            'driver' => $this->driver,
            'base_url' => $this->base_url,
            'model' => $this->model,
            'is_active' => $this->is_active,
            'api_key_set' => $this->has_api_key(),
        ];
    }
}
