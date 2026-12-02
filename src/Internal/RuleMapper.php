<?php

namespace ApiMedia\LaravelProfanity\Internal;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;

/** @internal */
final class RuleMapper
{
    /**
     * @param  array<string, mixed>  $row
     * @param  class-string<ProfanityRuleModel>  $model
     * @return array{id?: mixed, pattern_type: mixed, pattern: mixed, effect: mixed}
     */
    public static function map(array $row, string $model): array
    {
        $rule = $model::toProfanityRule($row);
        $rule['effect'] = RuleEffect::normalize($rule['effect'] ?? null);

        return $rule;
    }
}
