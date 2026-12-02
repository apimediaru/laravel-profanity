<?php

namespace ApiMedia\LaravelProfanity\Internal;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use Illuminate\Database\Eloquent\Model;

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

        $schema = $model::profanityRuleSchema();
        $key = $model->getKeyName();
        $query = $model->newModelQuery()->toBase()
            ->where($schema->patternColumn, $row[$schema->patternColumn] ?? null);

        if (! $schema->uniqueByPattern) {
            $query->where($schema->patternTypeColumn, $row[$schema->patternTypeColumn] ?? null);
        }

        if ($ignoreId !== null) {
            $query->where($key, '!=', $ignoreId);
        }

        if ($deletedAt !== null) {
            $trashed ? $query->whereNotNull($deletedAt) : $query->whereNull($deletedAt);
        }

        return $query->value($key);
    }
}
