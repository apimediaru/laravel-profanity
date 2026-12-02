<?php

namespace ApiMedia\LaravelProfanity;

final readonly class ProfanityRuleSchema
{
    public function __construct(
        public string $patternColumn = 'pattern',
        public string $patternTypeColumn = 'pattern_type',
        public ?string $effectColumn = 'effect',
        public ?string $activeColumn = 'is_active',
        public bool $uniqueByPattern = false,
        public ?string $authorColumn = 'created_by',
        public ?string $noteColumn = 'note',
    ) {}
}
