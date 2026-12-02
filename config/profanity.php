<?php

use ApiMedia\Profanity\Dictionaries\RussianDictionary;

return [
    'dictionaries' => [
        'ru' => RussianDictionary::class,
    ],
    'except' => [],
    'allow' => [],
    'mask' => '*',
    'extra_char_map' => [],
    'model' => null,
    'on_match_error' => 'pass',
];
