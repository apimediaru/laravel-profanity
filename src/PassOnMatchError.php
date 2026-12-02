<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\LaravelProfanity\Internal\ProfanityReporter;
use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Exceptions\ProfanityException;

/** @internal */
final class PassOnMatchError implements ProfanityContract
{
    public function __construct(
        private readonly ProfanityContract $filter,
        private readonly ProfanityReporter $reporter,
        private readonly ?string $model,
    ) {}

    public function filter(string $text): string
    {
        try {
            return $this->filter->filter($text);
        } catch (ProfanityException $error) {
            $this->reporter->reportMatchError($error, $this->model);

            return $text;
        }
    }

    public function contains(string $text): bool
    {
        try {
            return $this->filter->contains($text);
        } catch (ProfanityException $error) {
            $this->reporter->reportMatchError($error, $this->model);

            return false;
        }
    }
}
