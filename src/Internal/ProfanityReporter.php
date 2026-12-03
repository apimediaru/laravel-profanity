<?php

namespace ApiMedia\LaravelProfanity\Internal;

use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\Profanity\Exceptions\ProfanityException;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use BackedEnum;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Throwable;
use WeakMap;

/** @internal */
final class ProfanityReporter
{
    private const int REPORT_LIMIT = 1000;

    /** @var WeakMap<ExceptionHandler, array<string, true>> */
    private WeakMap $reported;

    public function __construct()
    {
        $this->reported = new WeakMap;
    }

    public function reportMatchError(ProfanityException $error, ?string $model = null): void
    {
        if ($error instanceof ProfanityMatchFailed) {
            $source = $error->dictionaryKey === ProfanityFilter::DATABASE_DICTIONARY ? $model : null;
            $this->reportOnce($error, $source, $error->dictionaryKey, $error->rule, $error->reason);

            return;
        }

        $this->reportOnce($error, null, null, null, $error->getMessage());
    }

    /** @param array<mixed>|string|null $rule */
    public function reportOnce(Throwable $error, ?string $source, ?string $dictionary, array|string|null $rule, string $reason): void
    {
        $handler = app(ExceptionHandler::class);
        $fields = is_array($rule) ? [
            $rule['id'] ?? null,
            $rule['pattern_type'] ?? null,
            $rule['pattern'] ?? null,
            $rule['effect'] ?? null,
        ] : [null, null, $rule, null];
        $identity = array_map(static function (mixed $value): mixed {
            $value = $value instanceof BackedEnum ? $value->value : $value;

            return is_scalar($value) || $value === null ? $value : get_debug_type($value);
        }, $fields);
        $key = hash('sha256', serialize([$error::class, $source, $dictionary, $identity, $reason]));

        $this->reported[$handler] ??= [];
        if (isset($this->reported[$handler][$key])) {
            return;
        }

        if (count($this->reported[$handler]) >= self::REPORT_LIMIT) {
            $this->reported[$handler] = [];
        }

        $this->reported[$handler][$key] = true;
        $handler->report($error);
    }
}
