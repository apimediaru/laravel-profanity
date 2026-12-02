<?php

namespace ApiMedia\LaravelProfanity\Contracts;

use ApiMedia\Profanity\ProfanityPatternType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Implement on an Eloquent model. */
interface ProfanityRuleModel
{
    /** @return Builder<static&Model> A query selecting the columns needed by toProfanityRule(). */
    public static function activeProfanityRules(): Builder;

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: mixed, pattern_type: ProfanityPatternType|string, pattern: string, effect?: string}
     */
    public static function toProfanityRule(array $row): array;
}
