<?php

namespace ApiMedia\LaravelProfanity\Rules;

use ApiMedia\LaravelProfanity\Internal\RuleDuplicates;
use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\LaravelProfanity\ProfanityRuleInspector;
use BackedEnum;
use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

final class ProfanityPattern implements DataAwareRule, ValidationRule
{
    public bool $implicit = true;

    /** @var array<string, mixed> */
    private array $data = [];

    private int|string|null $trashedRuleId = null;

    private int|string|null $duplicateRuleId = null;

    public function __construct(
        private readonly int|string|null $ignoreId = null,
        private readonly int $maxLength = 255,
        private readonly ?string $patternTypeField = null,
        private readonly ?string $effectField = null,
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

    public function duplicateRuleId(): int|string|null
    {
        return $this->duplicateRuleId;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $this->trashedRuleId = null;
        $this->duplicateRuleId = null;
        $pattern = is_string($value) ? ProfanityRuleInspector::normalizePattern($value) : $value;

        if ($pattern === null || $pattern === '') {
            $fail('profanity::validation.required')->translate();

            return;
        }

        if (is_string($pattern) && mb_strlen($pattern, 'UTF-8') > $this->maxLength) {
            $fail('profanity::validation.max')->translate(['max' => $this->maxLength]);

            return;
        }

        $modelClass = ProfanityFilter::ruleModel();
        $schema = ($modelClass ?? ProfanityRule::class)::profanityRuleSchema();
        $fields = str_contains($attribute, '.') ? data_get($this->data, Str::beforeLast($attribute, '.')) : $this->data;
        $fields = is_array($fields) ? $fields : [];
        $type = $fields[$this->patternTypeField ?? $schema->patternTypeColumn] ?? null;
        $type = $type instanceof BackedEnum ? $type->value : $type;

        $row = $fields;
        $row[$schema->patternColumn] = $pattern;
        $row[$schema->patternTypeColumn] = $type;
        if ($schema->effectColumn !== null) {
            $effect = $fields[$this->effectField ?? $schema->effectColumn] ?? null;
            $effect = $effect instanceof BackedEnum ? $effect->value : $effect;
            $row[$schema->effectColumn] = $effect === '' ? null : $effect;
        }

        $error = ProfanityRuleInspector::inspect($row, $modelClass)['reason'];
        if ($error !== null) {
            $fail('profanity::validation.invalid')->translate(['reason' => $error]);

            return;
        }

        if ($modelClass === null) {
            return;
        }

        $model = new $modelClass;
        $this->duplicateRuleId = RuleDuplicates::find($model, $row, $this->ignoreId);
        if ($this->duplicateRuleId !== null) {
            $fail('profanity::validation.duplicate')->translate();

            return;
        }

        $trashedRuleId = RuleDuplicates::find($model, $row, $this->ignoreId, trashed: true);
        if ($trashedRuleId === null || ($this->ignoreId !== null && RuleDuplicates::matches($model, $row, $this->ignoreId))) {
            return;
        }

        $this->trashedRuleId = $trashedRuleId;
        $fail('profanity::validation.trashed')->translate();
    }
}
