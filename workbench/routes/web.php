<?php

use ApiMedia\Profanity\Contracts\ProfanityContract;
use Illuminate\Support\Facades\Route;

Route::get('/', static fn (ProfanityContract $filter) => view()->file(
    __DIR__.'/../resources/views/welcome.blade.php',
    ['filtered' => $filter->filter('Пример: блядь.')],
));
