<?php

namespace ApiMedia\LaravelProfanity\Internal;

use BackedEnum;

/** @internal */
final class RuleEffect
{
    public static function normalize(mixed $effect): mixed
    {
        $effect = $effect instanceof BackedEnum ? $effect->value : $effect;

        return is_string($effect) ? strtolower($effect) : ($effect ?? 'block');
    }
}
