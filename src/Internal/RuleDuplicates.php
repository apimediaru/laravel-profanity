<?php

namespace ApiMedia\LaravelProfanity\Internal;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/** @internal */
final class RuleDuplicates
{
    /** @param array<string, mixed> $row */
    public static function find(Model&ProfanityRuleModel $model, array $row, int|string|null $ignoreId, bool $trashed = false): int|string|null
    {
        $deletedAt = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;
        if ($trashed && $deletedAt === null) {
            return null;
        }

        $key = $model->getKeyName();
        $query = self::matchingQuery($model, $row);

        if ($ignoreId !== null) {
            $query->where($key, '!=', $ignoreId);
        }

        if ($deletedAt !== null) {
            $trashed ? $query->whereNotNull($deletedAt) : $query->whereNull($deletedAt);
        }

        return $query->value($key);
    }

    /** @param array<string, mixed> $row */
    public static function matches(Model&ProfanityRuleModel $model, array $row, int|string $id): bool
    {
        return self::matchingQuery($model, $row)->where($model->getKeyName(), $id)->exists();
    }

    /** @param array<string, mixed> $row */
    private static function matchingQuery(Model&ProfanityRuleModel $model, array $row): Builder
    {
        $schema = $model::profanityRuleSchema();
        $query = $model->newModelQuery()->toBase()
            ->where($schema->patternColumn, $row[$schema->patternColumn] ?? null);

        if (! $schema->uniqueByPattern) {
            $query->where($schema->patternTypeColumn, $row[$schema->patternTypeColumn] ?? null);
        }

        return $query;
    }
}
