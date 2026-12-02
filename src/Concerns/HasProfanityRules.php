<?php

namespace ApiMedia\LaravelProfanity\Concerns;

use ApiMedia\LaravelProfanity\ProfanityRuleSchema;
use Illuminate\Database\Eloquent\Builder;

/** Implement ProfanityRuleModel on the model using this trait. */
trait HasProfanityRules
{
    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema;
    }

    /** @return Builder<static> */
    public static function activeProfanityRules(): Builder
    {
        $schema = static::profanityRuleSchema();
        $query = static::query();
        $model = $query->getModel();
        $columns = [$model->getKeyName(), $schema->patternTypeColumn, $schema->patternColumn];

        if ($schema->effectColumn !== null) {
            $columns[] = $schema->effectColumn;
        }

        $query->select($model->qualifyColumns($columns));

        if ($schema->activeColumn !== null) {
            $query->where($model->qualifyColumn($schema->activeColumn), true);
        }

        return $model->constrainProfanityRules($query);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function constrainProfanityRules(Builder $query): Builder
    {
        return $query;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: mixed, pattern_type: mixed, pattern: mixed, effect: mixed}
     */
    public static function toProfanityRule(array $row): array
    {
        $schema = static::profanityRuleSchema();

        return [
            'id' => $row[(new static)->getKeyName()] ?? null,
            'pattern_type' => $row[$schema->patternTypeColumn] ?? null,
            'pattern' => $row[$schema->patternColumn] ?? null,
            'effect' => $schema->effectColumn === null ? null : ($row[$schema->effectColumn] ?? null),
        ];
    }
}
