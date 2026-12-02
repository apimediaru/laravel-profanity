<?php

declare(strict_types=1);

namespace ApiMedia\LaravelProfanity\Casts;

use ApiMedia\Profanity\ProfanityPatternType;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;

/** @implements CastsAttributes<ProfanityPatternType, ProfanityPatternType|string> */
final class ProfanityPatternTypeCast implements CastsAttributes, SerializesCastableAttributes
{
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?ProfanityPatternType
    {
        return is_string($value) ? ProfanityPatternType::tryFrom($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return match (true) {
            $value === null => null,
            $value instanceof ProfanityPatternType => $value->value,
            default => ProfanityPatternType::from($value)->value,
        };
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof ProfanityPatternType ? $value->value : null;
    }
}
