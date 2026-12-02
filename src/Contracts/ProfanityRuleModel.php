<?php

namespace ApiMedia\LaravelProfanity\Contracts;

use ApiMedia\LaravelProfanity\ProfanityRuleSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Implement on an Eloquent model. */
interface ProfanityRuleModel
{
    public static function profanityRuleSchema(): ProfanityRuleSchema;

    /** @return Builder<static&Model> A query selecting the columns needed by toProfanityRule(). */
    public static function activeProfanityRules(): Builder;

    /**
     * @param  array<string, mixed>  $row
     * @return array{id?: mixed, pattern_type: mixed, pattern: mixed, effect?: mixed}
     */
    public static function toProfanityRule(array $row): array;
}
