<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\ProfanityBuilder;
use Closure;

/** @internal */
final class ProfanityRegistry
{
    /** @var array<string, ProfanityDictionaryContract|string|array<mixed>|null> */
    private array $dictionaries = [];

    /** @var list<Closure(ProfanityBuilder): mixed> */
    private array $callbacks = [];

    /** @param ProfanityDictionaryContract|string|array<mixed> $dictionary */
    public function dictionary(string $key, ProfanityDictionaryContract|string|array $dictionary): void
    {
        $this->dictionaries[$key] = $dictionary;
    }

    public function withoutDictionary(string $key): void
    {
        $this->dictionaries[$key] = null;
    }

    /** @param Closure(ProfanityBuilder): mixed $callback */
    public function configureUsing(Closure $callback): void
    {
        $this->callbacks[] = $callback;
    }

    /** @return array<string, ProfanityDictionaryContract|string|array<mixed>|null> */
    public function dictionaries(): array
    {
        return $this->dictionaries;
    }

    public function configure(ProfanityBuilder $builder): void
    {
        foreach ($this->callbacks as $callback) {
            $callback($builder);
        }
    }
}
