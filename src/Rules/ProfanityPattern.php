<?php

namespace ApiMedia\LaravelProfanity\Rules;

use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\Profanity\ProfanityPatternType;
use ApiMedia\Profanity\RuleValidator;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

final class ProfanityPattern implements DataAwareRule, ValidationRule
{
    /** @var array<string, mixed> */
    private array $data = [];

    private int|string|null $trashedRuleId = null;

    public function __construct(
        private readonly int|string|null $ignoreId = null,
        private readonly string $patternColumn = 'pattern',
        private readonly string $patternTypeColumn = 'pattern_type',
    ) {}

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function trashedRuleId(): int|string|null
    {
        return $this->trashedRuleId;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $this->trashedRuleId = null;
        $fields = str_contains($attribute, '.') ? data_get($this->data, Str::beforeLast($attribute, '.')) : $this->data;
        $type = $fields['pattern_type'] ?? null;
        $pattern = is_string($value) ? trim($value) : $value;

        $entry = ['pattern_type' => $type, 'pattern' => $pattern];
        if (is_array($fields) && array_key_exists('effect', $fields)) {
            $entry['effect'] = $fields['effect'];
        }

        $error = RuleValidator::validate($entry);
        if ($error !== null) {
            $fail('profanity::validation.invalid')->translate(['reason' => $error]);

            return;
        }

        $modelClass = ProfanityFilter::ruleModel();
        if ($modelClass === null) {
            return;
        }

        $model = new $modelClass;
        $key = $model->getKeyName();
        $query = $model->newModelQuery()->toBase()
            ->where($this->patternTypeColumn, $type instanceof ProfanityPatternType ? $type->value : $type)
            ->where($this->patternColumn, $pattern);

        if ($this->ignoreId !== null) {
            $query->where($key, '!=', $this->ignoreId);
        }

        $deletedAt = method_exists($model, 'getDeletedAtColumn') ? $model->getDeletedAtColumn() : null;
        $live = $deletedAt === null ? $query : (clone $query)->whereNull($deletedAt);

        if ($live->exists()) {
            $fail('profanity::validation.duplicate')->translate();
        } elseif ($deletedAt !== null) {
            $this->trashedRuleId = $query->whereNotNull($deletedAt)->value($key);

            if ($this->trashedRuleId !== null) {
                $fail('profanity::validation.trashed')->translate();
            }
        }
    }
}
