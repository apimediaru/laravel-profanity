<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\ProfanityBuilder;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use InvalidArgumentException;

/**
 * @method static void dictionary(string $key, ProfanityDictionaryContract|string|array<mixed> $dictionary)
 * @method static void withoutDictionary(string $key)
 * @method static void configureUsing(Closure(ProfanityBuilder): mixed $callback)
 *
 * @see ProfanityRegistry
 */
final class ProfanityFilter extends Facade
{
    public const string DATABASE_DICTIONARY = 'database';

    protected static $cached = false;

    /** @return class-string<Model&ProfanityRuleModel>|null */
    public static function ruleModel(): ?string
    {
        $model = config('profanity.model');

        if ($model === null || $model === '') {
            return null;
        }

        if (! is_string($model) || ! is_subclass_of($model, Model::class) || ! is_subclass_of($model, ProfanityRuleModel::class)) {
            throw new InvalidArgumentException('profanity.model must be an Eloquent model implementing ProfanityRuleModel.');
        }

        return $model;
    }

    protected static function getFacadeAccessor(): string
    {
        return ProfanityRegistry::class;
    }
}
