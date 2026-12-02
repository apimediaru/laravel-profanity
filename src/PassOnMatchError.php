<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Exceptions\ProfanityException;

/** @internal */
final class PassOnMatchError implements ProfanityContract
{
    public function __construct(private readonly ProfanityContract $filter) {}

    public function filter(string $text): string
    {
        try {
            return $this->filter->filter($text);
        } catch (ProfanityException $error) {
            report($error);

            return $text;
        }
    }

    public function contains(string $text): bool
    {
        try {
            return $this->filter->contains($text);
        } catch (ProfanityException $error) {
            report($error);

            return false;
        }
    }
}
