<?php

namespace ApiMedia\LaravelProfanity\Exceptions;

use ApiMedia\Profanity\Exceptions\InvalidProfanityRule;

/** @internal */
final class InvalidDatabaseProfanityRule extends InvalidProfanityRule
{
    /** @return array{id: mixed, pattern: mixed} */
    public function context(): array
    {
        return ['id' => $this->entry['id'] ?? null, 'pattern' => $this->entry['pattern'] ?? null];
    }
}
