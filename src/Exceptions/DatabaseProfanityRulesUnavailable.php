<?php

namespace ApiMedia\LaravelProfanity\Exceptions;

use Illuminate\Database\QueryException;
use RuntimeException;

final class DatabaseProfanityRulesUnavailable extends RuntimeException
{
    public function __construct(string $model, QueryException $previous)
    {
        parent::__construct(
            "Could not load profanity rules for $model. If the table is missing, publish the package migration with `php artisan vendor:publish --tag=profanity-migrations` and run `php artisan migrate`, or run your application's migration for a custom model.",
            previous: $previous,
        );
    }
}
