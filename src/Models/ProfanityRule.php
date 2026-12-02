<?php

namespace ApiMedia\LaravelProfanity\Models;

use ApiMedia\LaravelProfanity\Casts\ProfanityPatternTypeCast;
use ApiMedia\LaravelProfanity\Casts\ProfanityRuleEffectCast;
use ApiMedia\LaravelProfanity\Concerns\HasProfanityRules;
use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\LaravelProfanity\ProfanityRuleInspector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @phpstan-consistent-constructor */
class ProfanityRule extends Model implements ProfanityRuleModel
{
    use HasProfanityRules, SoftDeletes;

    protected $fillable = [
        'pattern', 'pattern_type', 'effect', 'is_active', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'pattern_type' => ProfanityPatternTypeCast::class,
            'is_active' => 'boolean',
            'effect' => ProfanityRuleEffectCast::class,
        ];
    }

    public function setPatternAttribute(?string $pattern): void
    {
        $this->attributes['pattern'] = $pattern === null ? null : ProfanityRuleInspector::normalizePattern($pattern);
    }
}
