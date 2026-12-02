<?php

namespace ApiMedia\LaravelProfanity\Casts;

use ApiMedia\LaravelProfanity\Enums\ProfanityRuleEffect;
use ApiMedia\LaravelProfanity\Internal\RuleEffect;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Database\Eloquent\SerializesCastableAttributes;
use Illuminate\Database\Eloquent\Model;
use ValueError;

/** @implements CastsAttributes<ProfanityRuleEffect, ProfanityRuleEffect|string> */
final class ProfanityRuleEffectCast implements CastsAttributes, SerializesCastableAttributes
{
    // Reading a legacy value must not rewrite it when another attribute is saved.
    public bool $withoutObjectCaching = true;

    public function get(Model $model, string $key, mixed $value, array $attributes): ?ProfanityRuleEffect
    {
        if ($value === null) {
            return null;
        }

        $value = RuleEffect::normalize($value);

        return is_string($value) ? ProfanityRuleEffect::tryFrom($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): string
    {
        $value = RuleEffect::normalize($value);

        if (! is_string($value)) {
            throw new ValueError('effect must be block or allow.');
        }

        return ProfanityRuleEffect::from($value)->value;
    }

    public function serialize(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof ProfanityRuleEffect ? $value->value : null;
    }
}
