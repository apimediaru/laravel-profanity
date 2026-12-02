<?php

namespace ApiMedia\LaravelProfanity\Models;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\Profanity\ProfanityPatternType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProfanityRule extends Model implements ProfanityRuleModel
{
    use SoftDeletes;

    protected $fillable = [
        'pattern', 'pattern_type', 'effect', 'is_active', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'pattern_type' => ProfanityPatternType::class,
            'is_active' => 'boolean',
            'effect' => 'string',
        ];
    }

    public function setPatternAttribute(string $pattern): void
    {
        $this->attributes['pattern'] = trim($pattern);
    }

    public static function activeProfanityRules(): Builder
    {
        return static::query()->where('is_active', true)->select('id', 'pattern_type', 'pattern', 'effect');
    }

    public static function toProfanityRule(array $row): array
    {
        return [
            'id' => $row['id'],
            'pattern_type' => $row['pattern_type'],
            'pattern' => $row['pattern'],
            'effect' => $row['effect'],
        ];
    }
}
