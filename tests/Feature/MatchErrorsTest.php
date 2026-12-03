<?php

use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Contracts\ProfanityPipelineContract;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\Profanity;
use Illuminate\Support\Facades\Exceptions;

it('continues past one failed fragment and reports it once across scopes in pass mode', function (): void {
    Exceptions::fake();

    withFailedFragment('pass', function (ProfanityContract $filter, string $pattern): void {
        expect($filter->filter('лотос. чай.'))->toBe('лотос. ***.')
            ->and($filter->contains('лотос.'))->toBeFalse()
            ->and($filter->contains('чай.'))->toBeTrue();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (ProfanityMatchFailed $error): bool => $error->rule === $pattern && $error->dictionaryKey === 'sample' && $error->token === 'лотос');
        app()->forgetScopedInstances();
        expect(app(ProfanityContract::class)->filter('лотос. чай.'))->toBe('лотос. ***.');
        Exceptions::assertReportedCount(1);
    });
});

it('propagates a failed fragment in throw mode', function (): void {
    Exceptions::fake();

    withFailedFragment('throw', function (ProfanityContract $filter): void {
        expect(fn () => $filter->contains('лотос.'))->toThrow(ProfanityMatchFailed::class);
        Exceptions::assertNothingReported();
    });
});

it('applies the error policy to failures outside dictionary expressions', function (string $mode): void {
    Exceptions::fake();
    config(['profanity.on_match_error' => $mode]);
    $failure = new class implements ProfanityPipelineContract
    {
        public function process(string $text): string
        {
            throw new ProfanityMatchFailed('Tokenizing text', 'Test failure', PREG_INTERNAL_ERROR);
        }
    };
    $core = new Profanity($failure, $failure);
    app()->instance(Profanity::class, $core);

    $filter = app(ProfanityContract::class);

    if ($mode === 'pass') {
        expect($filter->explain('Не менять текст.')->masked)->toBe('Не менять текст.')
            ->and($filter->explain('Не менять текст.')->pcreEvents[0]->disabled)->toBeFalse()
            ->and($filter->filter('Не менять текст.'))->toBe('Не менять текст.')
            ->and($filter->contains('Не менять текст.'))->toBeFalse();
        app()->forgetScopedInstances();
        app()->instance(Profanity::class, $core);
        expect(app(ProfanityContract::class)->contains('Другой текст.'))->toBeFalse();
        Exceptions::assertReportedCount(1);

        Exceptions::fake();
        expect($filter->contains('Не менять текст.'))->toBeFalse();
        Exceptions::assertReportedCount(1);
    } else {
        expect(fn () => $filter->explain('Текст.'))->toThrow(ProfanityMatchFailed::class)
            ->and(fn () => $filter->filter('Текст.'))->toThrow(ProfanityMatchFailed::class)
            ->and(fn () => $filter->contains('Текст.'))->toThrow(ProfanityMatchFailed::class);
        Exceptions::assertNothingReported();
    }
})->with(['pass', 'throw']);

it('rejects an unknown match error policy', function (): void {
    config(['profanity.on_match_error' => 'typo']);

    expect(fn () => app(ProfanityContract::class))->toThrow(InvalidArgumentException::class, 'profanity.on_match_error');
});

it('uses the core token length limit for regex patterns', function (): void {
    config(['profanity.dictionaries' => ['sample' => ['patterns' => ['лотос']]]]);
    $filter = app(ProfanityContract::class);

    expect($filter->contains(str_repeat('а', 251).'лотос'))->toBeTrue()
        ->and($filter->contains(str_repeat('а', 252).'лотос'))->toBeFalse();
});

function withFailedFragment(string $mode, Closure $assert): void
{
    // Fixed lookaheads keep computation bounded and still exceed an artificially low limit.
    $pattern = str_repeat('(?=л)', 32).'лотос';
    config([
        'profanity.on_match_error' => $mode,
        'profanity.dictionaries' => ['sample' => ['patterns' => [$pattern], 'words' => ['чай']]],
    ]);

    $jit = ini_set('pcre.jit', '0');
    $limit = ini_get('pcre.backtrack_limit');

    try {
        $filter = app(ProfanityContract::class);
        ini_set('pcre.backtrack_limit', '24');
        $assert($filter, $pattern);
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
        ini_set('pcre.jit', $jit);
    }
}
