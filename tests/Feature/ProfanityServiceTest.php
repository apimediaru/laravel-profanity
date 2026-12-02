<?php

use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Contracts\ProfanityDictionaryContract;
use ApiMedia\Profanity\Exceptions\InvalidProfanityRule;
use ApiMedia\Profanity\Profanity;
use ApiMedia\Profanity\ProfanityBuilder;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Facades\DB;

it('injects the built-in filter without issuing SQL or publishing configuration', function (): void {
    DB::enableQueryLog();

    $filter = app()->call(fn (ProfanityContract $filter): ProfanityContract => $filter);

    expect($filter->filter('хуй.'))->toBe('***.')
        ->and($filter->contains('хуй.'))->toBeTrue()
        ->and($filter->contains('чай.'))->toBeFalse()
        ->and(DB::getQueryLog())->toBe([]);
});

it('uses an empty list in place of the Russian dictionary', function (): void {
    config(['profanity.dictionaries' => []]);

    expect(app(ProfanityContract::class)->contains('хуй.'))->toBeFalse();
});

it('loads configured dictionaries', function (mixed $dictionary): void {
    app()->bind(LotusDictionary::class, fn () => new LotusDictionary('лотос'));
    config(['profanity.dictionaries.custom' => $dictionary]);

    expect(app(ProfanityContract::class)->filter('лотос. хуй.'))->toBe('*****. ***.');
})->with([
    'class' => [LotusDictionary::class],
    'file' => [__DIR__.'/../Fixtures/dictionary.php'],
    'stream' => ['file://'.(__DIR__.'/../Fixtures/dictionary.php')],
    'array' => [['words' => ['лотос']]],
]);

it('rejects invalid configured dictionaries during assembly', function (mixed $dictionary, string $exception): void {
    config(['profanity.dictionaries.invalid' => $dictionary]);

    expect(fn () => app(ProfanityContract::class))->toThrow($exception);
})->with([
    'input type' => [42, InvalidArgumentException::class],
    'wrong class' => [stdClass::class, InvalidArgumentException::class],
    'invalid entry' => [['patterns' => ['лот(']], InvalidProfanityRule::class],
]);

it('requires cacheable dictionary definitions in configuration', function (): void {
    config(['profanity.dictionaries.invalid' => new LotusDictionary('лотос')]);

    expect(fn () => app(ProfanityContract::class))->toThrow(InvalidArgumentException::class);
});

final class LotusDictionary implements ProfanityDictionaryContract
{
    public function __construct(private readonly string $word) {}

    public function getWords(): array
    {
        return [$this->word];
    }

    public function getRoots(): array
    {
        return [];
    }

    public function getPatterns(): array
    {
        return [];
    }

    public function getPhrases(): array
    {
        return [];
    }

    public function getExceptions(): array
    {
        return [];
    }
}

it('applies exclusions and token allowances', function (string $option, array $value, string $input): void {
    expect(app(ProfanityContract::class)->contains($input))->toBeTrue();
    app()->forgetScopedInstances();

    config(["profanity.$option" => $value]);

    expect(app(ProfanityContract::class)->filter($input))->toBe($input);
})->with([
    'except' => ['except', ['roots' => ['ебал']], 'ебалка.'],
    'allow' => ['allow', ['ебалка'], 'ебалка.'],
]);

it('uses a configured mask', function (string $mask, string $expected): void {
    app()->bind(LotusMask::class, fn () => new LotusMask('скрыто'));
    config(['profanity.mask' => $mask, 'profanity.dictionaries' => ['x' => ['words' => ['лотос']]]]);

    expect(app(ProfanityContract::class)->filter('Лотос.'))->toBe($expected);
})->with([
    'character' => ['•', '•••••.'],
    'class' => [LotusMask::class, '[скрыто:Лотос].'],
]);

it('feeds the extra character map to the normalizer', function (): void {
    config([
        'profanity.dictionaries' => ['x' => ['words' => ['лотос']]],
        'profanity.extra_char_map' => ['о' => ['8']],
    ]);

    expect(app(ProfanityContract::class)->filter('л8тос.'))->toBe('*****.');
});

it('applies registrations by key and runs configuration hooks last in every scope', function (): void {
    $assemblies = 0;
    config(['profanity.mask' => '?', 'profanity.dictionaries.ru' => ['words' => ['нетронутый']]]);

    ProfanityFilter::dictionary('ru', new LotusDictionary('лотос'));
    ProfanityFilter::dictionary('removed', ['words' => ['камыш']]);
    ProfanityFilter::withoutDictionary('removed');
    ProfanityFilter::configureUsing(function (ProfanityBuilder $builder) use (&$assemblies): void {
        $assemblies++;
        $builder->mask('•');
    });

    $filter = app(ProfanityContract::class);
    $core = app(Profanity::class);
    expect($filter->filter('лотос. камыш. нетронутый.'))->toBe('•••••. камыш. нетронутый.')
        ->and(app(ProfanityContract::class))->toBe($filter)
        ->and(app(Profanity::class))->toBe($core)
        ->and($core->filter('лотос.'))->toBe('•••••.')
        ->and($assemblies)->toBe(1);

    ProfanityFilter::withoutDictionary('ru');
    expect($filter->contains('лотос'))->toBeTrue();
    app()->forgetScopedInstances();

    expect(app(ProfanityContract::class))->not->toBe($filter)
        ->and(app(Profanity::class))->not->toBe($core)
        ->and(app(ProfanityContract::class)->contains('лотос'))->toBeFalse()
        ->and($assemblies)->toBe(2);
});

it('does not carry code registrations across application instances', function (): void {
    expect(app(ProfanityContract::class)->filter('хуй. лотос.'))->toBe('***. лотос.');
});

final class LotusMask
{
    public function __construct(private readonly string $label) {}

    public function __invoke(string $original): string
    {
        return "[$this->label:$original]";
    }
}

it('resolves the filter when Laravel boots from cached configuration', function (): void {
    $cache = tempnam(sys_get_temp_dir(), 'profanity-config-');
    $previous = getenv('APP_CONFIG_CACHE');

    config([
        'profanity.dictionaries.cached' => ['words' => ['лотос']],
        'profanity.mask' => '•',
    ]);
    file_put_contents($cache, '<?php return '.var_export(config()->all(), true).';');
    config(['profanity.mask' => '*']);
    putenv('APP_CONFIG_CACHE='.$cache);

    try {
        (new LoadConfiguration)->bootstrap($this->app);

        expect(app()->configurationIsCached())->toBeTrue()
            ->and(app(ProfanityContract::class)->filter('лотос. хуй.'))->toBe('•••••. •••.');
    } finally {
        putenv($previous === false ? 'APP_CONFIG_CACHE' : 'APP_CONFIG_CACHE='.$previous);
        unlink($cache);
    }
});

it('resolves a relative dictionary file from the application base path regardless of cwd', function (): void {
    $base = app()->basePath();
    $cwd = getcwd();

    try {
        app()->setBasePath(__DIR__.'/..');
        chdir(sys_get_temp_dir());
        config(['profanity.dictionaries.custom' => 'Fixtures/dictionary.php']);

        expect(app(ProfanityContract::class)->contains('лотос'))->toBeTrue();
    } finally {
        app()->setBasePath($base);
        chdir($cwd);
    }
});

it('reports a missing dictionary class separately from a missing file', function (): void {
    config(['profanity.dictionaries.custom' => 'App\\Profanity\\BrandDictionry']);

    expect(fn () => app(ProfanityContract::class))
        ->toThrow(InvalidArgumentException::class, "Dictionary class 'App\\Profanity\\BrandDictionry' not found");
});

it('resolves the application binding for ProfanityContract', function (): void {
    app()->scoped(ProfanityContract::class, fn (): ProfanityContract => new class implements ProfanityContract
    {
        public function filter(string $text): string
        {
            return $text;
        }

        public function contains(string $text): bool
        {
            return false;
        }
    });
    DB::enableQueryLog();
    config(['profanity.model' => ProfanityRule::class]);

    $filter = app()->call(fn (ProfanityContract $filter): ProfanityContract => $filter);
    expect($filter->filter('хуй.'))->toBe('хуй.')
        ->and($filter->contains('хуй.'))->toBeFalse()
        ->and(app(ProfanityContract::class))->toBe($filter)
        ->and(DB::getQueryLog())->toBe([]);

    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class))->not->toBe($filter);
});
