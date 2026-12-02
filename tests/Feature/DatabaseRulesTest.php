<?php

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\LaravelProfanity\ProfanityServiceProvider;
use ApiMedia\LaravelProfanity\Rules\ProfanityPattern;
use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Exceptions\InvalidProfanityRule;
use ApiMedia\Profanity\ProfanityPatternType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;

it('offers a migration for the opt-in rule model', function (): void {
    expect(ProfanityFilter::ruleModel())->toBeNull();

    $paths = ServiceProvider::pathsToPublish(ProfanityServiceProvider::class, 'profanity-migrations');
    expect($paths)->toHaveCount(1);

    (require array_key_first($paths))->up();

    expect(Schema::hasColumns('profanity_rules', [
        'id', 'pattern', 'pattern_type', 'effect', 'is_active', 'note',
        'created_by', 'created_at', 'updated_at', 'deleted_at',
    ]))->toBeTrue();

    config(['profanity.model' => ProfanityRule::class]);
    expect(ProfanityFilter::ruleModel())->toBe(ProfanityRule::class);

    $rule = ProfanityRule::create(['pattern' => ' лотос ', 'pattern_type' => 'exact'])->refresh();
    expect($rule->pattern)->toBe('лотос')
        ->and($rule->pattern_type)->toBe(ProfanityPatternType::Exact)
        ->and($rule->effect)->toBe('block')
        ->and($rule->is_active)->toBeTrue();

    $rule->delete();

    expect(fn () => ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']))
        ->toThrow(QueryException::class);
});

it('generates a case-sensitive unique pair on MySQL even with a case-insensitive connection', function (): void {
    $mysql = new MySqlConnection(
        static fn (): never => throw new LogicException('A schema compilation test must not connect to MySQL.'),
        config: ['driver' => 'mysql', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'],
    );
    $sqlite = Schema::getFacadeRoot();
    Schema::swap($mysql->getSchemaBuilder());

    try {
        $migration = require array_key_first(ServiceProvider::pathsToPublish(ProfanityServiceProvider::class, 'profanity-migrations'));
        $queries = $mysql->pretend(fn () => $migration->up());
    } finally {
        Schema::swap($sqlite);
    }

    expect($queries[0]['query'])->toContain("default character set utf8mb4 collate 'utf8mb4_bin'")
        ->and($queries[1]['query'])->toContain('unique `profanity_rules_pattern_type_pattern_unique`(`pattern_type`, `pattern`)');
});

it('combines dictionary rules with active database rules without hydrating models', function (): void {
    useDefaultProfanityRules();
    config(['profanity.dictionaries.site' => ['words' => ['камыш']]]);

    ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    ProfanityRule::create(['pattern' => 'камыш', 'pattern_type' => 'exact', 'is_active' => false]);
    ProfanityRule::create(['pattern' => 'чабрец', 'pattern_type' => 'exact', 'is_active' => false]);
    ProfanityRule::create(['pattern' => 'вереск', 'pattern_type' => 'exact'])->delete();
    ProfanityRule::create(['pattern' => 'ебалка', 'pattern_type' => 'exact', 'effect' => 'allow']);

    ProfanityRule::retrieved(fn () => throw new LogicException('A filter should not hydrate rules.'));
    DB::enableQueryLog();

    expect(app(ProfanityContract::class)->filter('лотос. камыш. чабрец. вереск. ебалка. хуй.'))
        ->toBe('*****. *****. чабрец. вереск. ебалка. ***.');
    expect(app(ProfanityContract::class)->contains('лотос'))->toBeTrue();

    $queries = DB::getQueryLog();
    expect($queries)->toHaveCount(1)
        ->and($queries[0]['query'])->toStartWith('select "id", "pattern_type", "pattern", "effect" from "profanity_rules"');
});

it('reports a bad row with its id and pattern once per assembly and keeps other rules', function (): void {
    useDefaultProfanityRules();
    Exceptions::fake();
    $badRule = ProfanityRule::create(['pattern' => 'лот(', 'pattern_type' => 'regex']);
    ProfanityRule::create(['pattern' => 'лот[о0]с', 'pattern_type' => 'regex']);

    $filter = app(ProfanityContract::class);
    expect($filter->filter('лот0с. хуй.'))->toBe('*****. ***.')
        ->and($filter->contains('лот0с'))->toBeTrue();

    Exceptions::assertReportedCount(1);
    $error = Exceptions::reported()[0];
    expect($error)->toBeInstanceOf(InvalidProfanityRule::class)
        ->and($error->entry['id'])->toBe($badRule->getKey())
        ->and($error->entry['pattern'])->toBe('лот(')
        ->and($error->dictionaryKey)->toBe('database')
        ->and($error->context())->toBe(['id' => $badRule->getKey(), 'pattern' => 'лот(']);

    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('лот0с'))->toBeTrue();
    Exceptions::assertReportedCount(2);
});

it('reads new and changed rules, deactivation, soft deletion and restoration in the next scope', function (): void {
    useDefaultProfanityRules();

    $filter = app(ProfanityContract::class);
    $rule = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);

    expect($filter->contains('лотос'))->toBeFalse();
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('лотос'))->toBeTrue();

    $rule->update(['pattern' => 'чабрец']);
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->filter('лотос. чабрец.'))->toBe('лотос. ******.');

    $rule->update(['is_active' => false]);
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('чабрец'))->toBeFalse();

    $rule->update(['is_active' => true]);
    $rule->delete();
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('чабрец'))->toBeFalse();

    $rule->restore();
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('чабрец'))->toBeTrue();
});

it('uses a custom model to map selected columns and defaults a missing effect to block', function (): void {
    createLegacyProfanityRules();
    DB::table('legacy_rules')->insert([
        ['term' => 'лотос', 'kind' => 'exact', 'enabled' => true],
        ['term' => 'чабрец', 'kind' => 'exact', 'enabled' => false],
    ]);

    expect(ProfanityFilter::ruleModel())->toBe(LegacyProfanityRule::class)
        ->and(app(ProfanityContract::class)->filter('лотос. чабрец.'))->toBe('*****. чабрец.');
});

function useDefaultProfanityRules(): void
{
    $paths = ServiceProvider::pathsToPublish(ProfanityServiceProvider::class, 'profanity-migrations');
    (require array_key_first($paths))->up();

    config(['profanity.model' => ProfanityRule::class]);
}

function createLegacyProfanityRules(): void
{
    Schema::create('legacy_rules', function (Blueprint $table): void {
        $table->id('rule_id');
        $table->string('term');
        $table->string('kind');
        $table->boolean('enabled');
    });

    config(['profanity.model' => LegacyProfanityRule::class]);
}

final class LegacyProfanityRule extends Model implements ProfanityRuleModel
{
    protected $table = 'legacy_rules';

    protected $primaryKey = 'rule_id';

    public static function activeProfanityRules(): Builder
    {
        return self::query()->where('enabled', true)->select('rule_id', 'term', 'kind');
    }

    public static function toProfanityRule(array $row): array
    {
        return ['id' => $row['rule_id'], 'pattern' => $row['term'], 'pattern_type' => $row['kind']];
    }
}

it('validates trimmed patterns and rejects invalid regex and regex exceptions', function (string $pattern, string $effect, bool $valid): void {
    $validator = Validator::make(
        ['rule' => ['pattern_type' => ProfanityPatternType::Regex, 'effect' => $effect, 'pattern' => $pattern]],
        ['rule.pattern' => [new ProfanityPattern]],
    );

    expect($validator->passes())->toBe($valid);

    if (! $valid) {
        expect($validator->errors()->first('rule.pattern'))->toStartWith('Invalid profanity pattern.');
    }
})->with([
    'broken regex' => ['лот(', 'block', false],
    'allow regex' => ['лот[о0]с', 'allow', false],
    'trimmed regex' => [' ^лот[о0]с$ ', 'block', true],
]);

it('checks trimmed pairs across active, inactive and deleted records and ignores an edited record', function (): void {
    useDefaultProfanityRules();
    app()->setLocale('ru');

    $existing = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact', 'is_active' => false]);
    $trashed = ProfanityRule::create(['pattern' => 'чабрец', 'pattern_type' => 'exact']);
    $trashed->delete();

    $validate = fn (ProfanityPattern $rule, string $pattern, string $type = 'exact') => Validator::make(
        ['pattern' => $pattern, 'pattern_type' => $type],
        ['pattern' => [$rule]],
    );

    $rule = new ProfanityPattern;
    expect($validate($rule, ' лотос ')->errors()->first('pattern'))
        ->toBe('Такое правило уже существует.')
        ->and($rule->trashedRuleId())->toBeNull();

    expect($validate($rule, 'чабрец')->errors()->first('pattern'))
        ->toBe('Такое правило есть в корзине — восстановите его.')
        ->and($rule->trashedRuleId())->toBe($trashed->getKey());

    expect($validate($rule, 'Лотос')->passes())->toBeTrue()
        ->and($rule->trashedRuleId())->toBeNull()
        ->and($validate($rule, 'лотос', 'regex')->passes())->toBeTrue()
        ->and($validate(new ProfanityPattern(ignoreId: $existing->getKey()), 'лотос')->passes())->toBeTrue();
});

it('can validate uniqueness against renamed columns of the configured model', function (): void {
    createLegacyProfanityRules();
    DB::table('legacy_rules')->insert(['term' => 'лотос', 'kind' => 'exact', 'enabled' => false]);

    $validator = Validator::make(
        ['pattern' => 'лотос', 'pattern_type' => 'exact'],
        ['pattern' => [new ProfanityPattern(patternColumn: 'term', patternTypeColumn: 'kind')]],
    );

    expect($validator->errors()->first('pattern'))->toBe('This profanity rule already exists.');
});
