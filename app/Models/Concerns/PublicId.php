<?php

namespace App\Models\Concerns;

use Illuminate\Validation\ValidationException;

class PublicId
{
    /** @var array<string, string|null> */
    protected static array $toUlidCache = [];

    /**
     * Resolve a public ULID (or internal numeric id) to an internal id.
     */
    public static function toId(string $modelClass, mixed $value, string $field = 'id'): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || ctype_digit((string) $value)) {
            return (int) $value;
        }

        $id = $modelClass::query()->where('ulid', (string) $value)->value('id');

        if (! $id) {
            throw ValidationException::withMessages([
                $field => [__('api.messages.invalid_reference')],
            ]);
        }

        return (int) $id;
    }

    /**
     * Resolve an internal numeric id to a public ULID.
     */
    public static function toUlid(string $modelClass, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Reference tables such as lab_test_catalog have no ULID column; keep their numeric id.
        if (! in_array(PublicIdentifiable::class, class_uses_recursive($modelClass), true)) {
            return (string) $value;
        }

        $key = $modelClass.'|'.$value;

        if (array_key_exists($key, self::$toUlidCache)) {
            return self::$toUlidCache[$key];
        }

        $ulid = $modelClass::query()->where('id', $value)->value('ulid');

        return self::$toUlidCache[$key] = $ulid ? (string) $ulid : null;
    }

    public static function flushCache(): void
    {
        self::$toUlidCache = [];
    }
}
