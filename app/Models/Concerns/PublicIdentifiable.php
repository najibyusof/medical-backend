<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

trait PublicIdentifiable
{
    protected static function bootPublicIdentifiable(): void
    {
        static::creating(function ($model) {
            if (empty($model->ulid)) {
                $model->ulid = (string) Str::ulid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * Map of foreign key column => related model class whose public ULID is exposed.
     *
     * @return array<string, class-string>
     */
    public function publicForeignKeys(): array
    {
        return property_exists($this, 'publicForeignKeys') ? $this->publicForeignKeys : [];
    }

    /**
     * Convert ULID values supplied in input data to internal numeric ids.
     */
    public function resolvePublicForeignKeys(array $data): array
    {
        foreach ($this->publicForeignKeys() as $fk => $related) {
            if (array_key_exists($fk, $data)) {
                $data[$fk] = PublicId::toId($related, $data[$fk], $fk);
            }
        }

        return $data;
    }

    public function toArray(): array
    {
        $array = parent::toArray();

        if (! empty($this->ulid)) {
            $array['id'] = $this->ulid;
            unset($array['ulid']);
        }

        unset($array['deleted_at']);

        foreach ($this->publicForeignKeys() as $fk => $related) {
            if (array_key_exists($fk, $array)) {
                $array[$fk] = $array[$fk] === null ? null : PublicId::toUlid($related, $array[$fk]);
            }
        }

        return $array;
    }
}
