<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\LaravelProfanity\Internal\RuleDuplicates;
use ApiMedia\LaravelProfanity\Internal\RuleMapper;
use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\Profanity\RuleValidator;
use Illuminate\Database\Eloquent\Model;

final class ProfanityRuleInspector
{
    /**
     * An array is a raw row of the given or configured model (the package model by default).
     * For a model instance, inspect its current raw attributes to preserve unknown cast values.
     *
     * @param  (Model&ProfanityRuleModel)|array<string, mixed>  $record
     * @param  class-string<Model&ProfanityRuleModel>|null  $model
     * @return array{rule: array{id?: mixed, pattern_type: mixed, pattern: mixed, effect: mixed}, reason: ?string}
     */
    public static function inspect((Model&ProfanityRuleModel)|array $record, ?string $model = null): array
    {
        if ($record instanceof Model) {
            $model = $record::class;
            $record = $record->getAttributes();
        }

        $model ??= ProfanityFilter::ruleModel() ?? ProfanityRule::class;
        $rule = RuleMapper::map($record, $model);

        return ['rule' => $rule, 'reason' => RuleValidator::validate($rule)];
    }

    public static function liveDuplicateOf(Model&ProfanityRuleModel $record): int|string|null
    {
        return RuleDuplicates::find($record, $record->getAttributes(), $record->getKey());
    }

    public static function normalizePattern(string $pattern): string
    {
        if (! mb_check_encoding($pattern, 'UTF-8')) {
            return trim($pattern);
        }

        return mb_trim($pattern, encoding: 'UTF-8');
    }
}
