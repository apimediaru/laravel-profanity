<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\LaravelProfanity\Exceptions\InvalidDatabaseProfanityRule;
use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Dictionaries\ArrayDictionary;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityNormalizer;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/** @internal */
final class ProfanityFactory
{
    public function __construct(
        private readonly Repository $config,
        private readonly Container $container,
        private readonly ProfanityRegistry $registry,
    ) {}

    public function build(): Profanity
    {
        $builder = Profanity::builder();

        foreach ($this->config->array('profanity.dictionaries') as $key => $dictionary) {
            if (! is_string($dictionary) && ! is_array($dictionary)) {
                throw new InvalidArgumentException("Invalid configured profanity dictionary '$key': expected a dictionary class, file or array.");
            }

            $builder->dictionary($key, $this->resolveDictionary((string) $key, $dictionary));
        }

        $registrations = $this->registry->dictionaries();
        foreach ($registrations as $key => $dictionary) {
            if ($dictionary === null) {
                $builder->withoutDictionary($key);
            } else {
                $builder->dictionary($key, $this->resolveDictionary($key, $dictionary));
            }
        }

        $model = ProfanityFilter::ruleModel();
        $databaseRemoved = array_key_exists('database', $registrations) && $registrations['database'] === null;
        if ($model !== null && ! $databaseRemoved) {
            $rows = $model::activeProfanityRules()->toBase()->get()->map(
                static fn (object $row): array => $model::toProfanityRule((array) $row) + ['effect' => 'block'],
            );

            $builder->rules('database', $rows, onInvalid: static function (array $row, string $reason, string $key): void {
                report(new InvalidDatabaseProfanityRule($row, $reason, $key));
            });
        }

        $builder
            ->except($this->config->array('profanity.except'))
            ->allow($this->config->array('profanity.allow'))
            ->mask($this->resolveMask())
            ->normalizer(new ProfanityNormalizer(extraCharMap: $this->config->array('profanity.extra_char_map')));

        if ($this->passesOnMatchError()) {
            $builder->onMatchError(static function (ProfanityMatchFailed $error): void {
                report($error);
            });
        }

        $this->registry->configure($builder);

        return $builder->build();
    }

    public function passesOnMatchError(): bool
    {
        return match ($this->config->get('profanity.on_match_error')) {
            'pass' => true,
            'throw' => false,
            default => throw new InvalidArgumentException("profanity.on_match_error must be 'pass' or 'throw'."),
        };
    }

    private function resolveMask(): string|Closure
    {
        $mask = $this->config->string('profanity.mask');

        if (! class_exists($mask)) {
            return $mask;
        }

        $instance = $this->container->make($mask);

        if (! is_callable($instance)) {
            throw new InvalidArgumentException("Profanity mask class '$mask' must be invokable.");
        }

        return Closure::fromCallable($instance);
    }

    /** @param ProfanityDictionaryContract|string|array<mixed> $dictionary */
    private function resolveDictionary(string $key, ProfanityDictionaryContract|string|array $dictionary): ProfanityDictionaryContract
    {
        if (is_array($dictionary)) {
            return ArrayDictionary::fromArray($dictionary);
        }

        if (is_string($dictionary)) {
            if (! class_exists($dictionary)) {
                return ArrayDictionary::fromFile($dictionary);
            }

            $dictionary = $this->container->make($dictionary);
        }

        if (! $dictionary instanceof ProfanityDictionaryContract) {
            throw new InvalidArgumentException("Invalid profanity dictionary '$key': expected a dictionary class, file or array.");
        }

        return $dictionary;
    }
}
