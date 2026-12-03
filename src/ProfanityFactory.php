<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\LaravelProfanity\Exceptions\DatabaseProfanityRulesUnavailable;
use ApiMedia\LaravelProfanity\Exceptions\InvalidDatabaseProfanityRule;
use ApiMedia\LaravelProfanity\Internal\ProfanityReporter;
use ApiMedia\LaravelProfanity\Internal\RuleMapper;
use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Dictionaries\ArrayDictionary;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityNormalizer;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/** @internal */
final class ProfanityFactory
{
    public function __construct(
        private readonly Repository $config,
        private readonly Container $container,
        private readonly ProfanityRegistry $registry,
        private readonly ProfanityReporter $reporter,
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
        $reporter = $this->reporter;
        $databaseRemoved = array_key_exists(ProfanityFilter::DATABASE_DICTIONARY, $registrations) && $registrations[ProfanityFilter::DATABASE_DICTIONARY] === null;
        if ($model !== null && ! $databaseRemoved) {
            try {
                $rows = $model::activeProfanityRules()->toBase()->get();
            } catch (QueryException $error) {
                if ($this->isMissingTable($error)) {
                    throw new DatabaseProfanityRulesUnavailable($model, $error);
                }

                throw $error;
            }

            $onInvalid = static function (array $row, string $reason, string $key) use ($model, $reporter): void {
                $reporter->reportOnce(new InvalidDatabaseProfanityRule($row, $reason, $key), $model, $key, $row, $reason);
            };
            $rules = $rows->map(static fn (object $row): array => RuleMapper::map((array) $row, $model));

            $builder->rules(ProfanityFilter::DATABASE_DICTIONARY, $rules, onInvalid: $onInvalid);
        }

        $builder
            ->except($this->config->array('profanity.except'))
            ->allow($this->config->array('profanity.allow'))
            ->mask($this->resolveMask())
            ->normalizer(new ProfanityNormalizer(extraCharMap: $this->config->array('profanity.extra_char_map')));

        if ($this->passesOnMatchError()) {
            $builder->onMatchError(static function (ProfanityMatchFailed $error) use ($model, $reporter): void {
                $reporter->reportMatchError($error, $model);
            });
        }

        $this->registry->configure($builder);

        return $builder->build();
    }

    private function isMissingTable(QueryException $error): bool
    {
        $state = $error->errorInfo[0] ?? $error->getCode();
        $message = $error->getPrevious()?->getMessage() ?? '';

        return in_array($state, ['42P01', '42S02'], true)
            || preg_match('/\A(?:SQLSTATE\[HY000\]: General error: 1 )?no such table: /i', $message) === 1;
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
            if (preg_match('~\A[A-Za-z][A-Za-z0-9+.-]*://~', $dictionary) === 1) {
                // The core file loader uses realpath(), which cannot resolve stream URLs.
                $entries = (static fn () => require $dictionary)();

                if (! is_array($entries)) {
                    throw new InvalidArgumentException("Dictionary file '$dictionary' must return an array.");
                }

                return ArrayDictionary::fromArray($entries);
            }

            if (! class_exists($dictionary)) {
                $absolute = str_starts_with($dictionary, '/') || (DIRECTORY_SEPARATOR === '\\' && (
                    str_starts_with($dictionary, '\\') || preg_match('~\A[A-Za-z]:[/\\\\]~', $dictionary) === 1
                ));
                $path = $absolute ? $dictionary : base_path($dictionary);

                if (! is_file($path) && preg_match('~\A[\p{L}_][\p{L}\p{N}_]*(?:\\\\[\p{L}_][\p{L}\p{N}_]*)*\z~u', ltrim($dictionary, '\\')) === 1) {
                    throw new InvalidArgumentException("Dictionary class '$dictionary' not found.");
                }

                return ArrayDictionary::fromFile($path);
            }

            $dictionary = $this->container->make($dictionary);
        }

        if (! $dictionary instanceof ProfanityDictionaryContract) {
            throw new InvalidArgumentException("Invalid profanity dictionary '$key': expected a dictionary class, file or array.");
        }

        return $dictionary;
    }
}
