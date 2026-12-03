<?php

use ApiMedia\LaravelProfanity\Concerns\HasProfanityRules;
use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\LaravelProfanity\Enums\ProfanityRuleEffect;
use ApiMedia\LaravelProfanity\Exceptions\DatabaseProfanityRulesUnavailable;
use ApiMedia\LaravelProfanity\Exceptions\InvalidDatabaseProfanityRule;
use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\LaravelProfanity\ProfanityRuleInspector;
use ApiMedia\LaravelProfanity\ProfanityRuleSchema;
use ApiMedia\LaravelProfanity\ProfanityServiceProvider;
use ApiMedia\LaravelProfanity\Rules\ProfanityPattern;
use ApiMedia\Profanity\Contracts\ExplainsProfanity;
use ApiMedia\Profanity\Contracts\ProfanityContract;
use ApiMedia\Profanity\Exceptions\InvalidProfanityRule;
use ApiMedia\Profanity\ProfanityPatternType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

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
        ->and($rule->effect)->toBe(ProfanityRuleEffect::Block)
        ->and($rule->is_active)->toBeTrue();

    $rule->delete();

    expect(fn () => ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']))
        ->toThrow(QueryException::class);
});

it('describes the optional author and note columns of rule models', function (): void {
    $packageSchema = ProfanityRule::profanityRuleSchema();
    $customSchema = new ProfanityRuleSchema(authorColumn: null, noteColumn: 'comment');

    expect($packageSchema->authorColumn)->toBe('created_by')
        ->and($packageSchema->noteColumn)->toBe('note')
        ->and($customSchema->authorColumn)->toBeNull()
        ->and($customSchema->noteColumn)->toBe('comment');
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
        ->and($queries[0]['query'])->toStartWith('select "profanity_rules"."id", "profanity_rules"."pattern_type", "profanity_rules"."pattern", "profanity_rules"."effect" from "profanity_rules"');
});

it('reports a bad row with its id and pattern once across scopes and keeps other rules', function (): void {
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
    Exceptions::assertReportedCount(1);

    DB::table('profanity_rules')->where('id', $badRule->getKey())->update(['effect' => 'unknown']);
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('лот0с'))->toBeTrue();
    Exceptions::assertReportedCount(2);

    Exceptions::fake();
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('лот0с'))->toBeTrue();
    Exceptions::assertReportedCount(1);
});

it('reports the same bad row in each of two consecutive Testbench applications', function (): void {
    $first = app();
    $report = static function (): void {
        useDefaultProfanityRules();
        Exceptions::fake();
        ProfanityRule::create(['pattern' => 'сирень(', 'pattern_type' => 'regex']);

        app(ProfanityContract::class);

        Exceptions::assertReportedCount(1);
    };

    $report();
    $this->refreshApplication();
    expect(app())->not->toBe($first);
    $report();
});

it('reports a changed bad pattern after the row was repaired even when the reason is the same', function (): void {
    useDefaultProfanityRules();
    Exceptions::fake();
    $record = ProfanityRule::create(['pattern' => 'я*', 'pattern_type' => 'wildcard']);

    expect(app(ProfanityContract::class)->contains('ярко'))->toBeFalse();
    Exceptions::assertReportedCount(1);

    $record->update(['pattern' => 'яр*']);
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('ярко'))->toBeTrue();
    Exceptions::assertReportedCount(1);

    $record->update(['pattern' => 'ю*']);
    app()->forgetScopedInstances();
    expect(app(ProfanityContract::class)->contains('юла'))->toBeFalse();
    Exceptions::assertReportedCount(2);
    expect(Exceptions::reported()[1]->reason)->toBe(Exceptions::reported()[0]->reason);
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

it('uses the starter schema for filtering and uniqueness without form overrides', function (): void {
    Schema::create('starter_rules', function (Blueprint $table): void {
        $table->id();
        $table->string('pattern')->unique();
        $table->string('pattern_type');
        $table->boolean('is_active')->default(true);
        $table->string('applies_to');
    });
    config(['profanity.model' => StarterProfanityRule::class]);
    DB::table('starter_rules')->insert([
        ['pattern' => 'лотос', 'pattern_type' => 'exact', 'applies_to' => 'all'],
        ['pattern' => 'камыш', 'pattern_type' => 'exact', 'applies_to' => 'comments'],
    ]);
    $validator = Validator::make(
        ['data' => ['pattern' => 'лотос', 'pattern_type' => 'wildcard', 'effect' => 'unknown']],
        ['data.pattern' => [new ProfanityPattern]],
    );

    expect(app(ProfanityContract::class)->filter('лотос. камыш.'))->toBe('*****. камыш.')
        ->and($validator->errors()->first('data.pattern'))->toBe('This profanity rule already exists.');
});

it('loads active rules when the model constraint joins a table with overlapping columns', function (): void {
    useDefaultProfanityRules();
    Schema::create('rule_authors', function (Blueprint $table): void {
        $table->id();
        $table->boolean('is_active');
    });
    DB::table('rule_authors')->insert(['id' => 10, 'is_active' => true]);
    ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact', 'created_by' => 10]);
    ProfanityRule::create(['pattern' => 'камыш', 'pattern_type' => 'exact', 'created_by' => 10, 'is_active' => false]);
    config(['profanity.model' => JoinedProfanityRule::class]);

    expect(app(ProfanityContract::class)->filter('лотос. камыш.'))->toBe('*****. камыш.');
});

final class JoinedProfanityRule extends ProfanityRule
{
    protected $table = 'profanity_rules';

    protected function constrainProfanityRules(Builder $query): Builder
    {
        return $query->join('rule_authors', 'rule_authors.id', '=', $this->qualifyColumn('created_by'))
            ->where('rule_authors.is_active', true);
    }
}

it('uses a custom model to map selected columns and defaults a missing effect to block', function (): void {
    createLegacyProfanityRules();
    DB::table('legacy_rules')->insert([
        ['term' => 'лотос', 'kind' => 'exact', 'enabled' => true],
        ['term' => 'чабрец', 'kind' => 'exact', 'enabled' => false],
    ]);

    expect(ProfanityFilter::ruleModel())->toBe(LegacyProfanityRule::class)
        ->and(app(ProfanityContract::class)->filter('лотос. чабрец.'))->toBe('*****. чабрец.');
});

final class StarterProfanityRule extends Model implements ProfanityRuleModel
{
    use HasProfanityRules;

    protected $table = 'starter_rules';

    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema(effectColumn: null, uniqueByPattern: true);
    }

    protected function constrainProfanityRules(Builder $query): Builder
    {
        return $query->where('applies_to', 'all');
    }
}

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

class LegacyProfanityRule extends Model implements ProfanityRuleModel
{
    use HasProfanityRules;

    protected $table = 'legacy_rules';

    protected $primaryKey = 'rule_id';

    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema(patternColumn: 'term', patternTypeColumn: 'kind', effectColumn: null, activeColumn: 'enabled');
    }
}

it('uses a mapped allow effect without an effect column in inspection and filtering', function (): void {
    createLegacyProfanityRules();
    config([
        'profanity.model' => MappedEffectRule::class,
        'profanity.dictionaries' => ['sample' => ['words' => ['лотос']]],
    ]);
    DB::table('legacy_rules')->insert(['term' => 'лотос', 'kind' => 'exact', 'enabled' => true]);

    expect(ProfanityRuleInspector::inspect(MappedEffectRule::firstOrFail())['rule']['effect'])->toBe('allow')
        ->and(app(ProfanityContract::class)->filter('лотос'))->toBe('лотос');
});

final class MappedEffectRule extends LegacyProfanityRule
{
    public static function toProfanityRule(array $row): array
    {
        return [...parent::toProfanityRule($row), 'effect' => 'allow'];
    }
}

it('validates mapped site types and finds duplicates by the original column values', function (): void {
    createLegacyProfanityRules();
    config(['profanity.model' => MappedTypeRule::class]);
    $id = DB::table('legacy_rules')->insertGetId(['term' => 'лотос', 'kind' => 'word', 'enabled' => true]);
    $rule = new ProfanityPattern;
    $validate = fn (string $pattern, string $type) => Validator::make(
        ['pattern' => $pattern, 'kind' => $type],
        ['pattern' => [$rule]],
    );

    expect($validate('камыш', 'word')->passes())->toBeTrue()
        ->and($validate('кам*', 'mask')->passes())->toBeTrue()
        ->and($validate('лот(', 'regex')->errors()->first('pattern'))->toStartWith('Invalid profanity pattern.')
        ->and($validate('лотос', 'exact')->passes())->toBeTrue()
        ->and($validate('лотос', 'word')->errors()->first('pattern'))->toBe('This profanity rule already exists.')
        ->and($rule->duplicateRuleId())->toBe($id);
});

final class MappedTypeRule extends LegacyProfanityRule
{
    public static function toProfanityRule(array $row): array
    {
        $rule = parent::toProfanityRule($row);
        $rule['pattern_type'] = match ($rule['pattern_type']) {
            'word' => 'exact',
            'mask' => 'wildcard',
            default => $rule['pattern_type'],
        };

        return $rule;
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
        ->and($validate($rule, 'лотос', 'regex')->passes())->toBeTrue();

    $editRule = new ProfanityPattern(ignoreId: $existing->getKey());
    expect($validate($editRule, 'чабрец')->errors()->first('pattern'))
        ->toBe('Такое правило есть в корзине — восстановите его.')
        ->and($editRule->trashedRuleId())->toBe($trashed->getKey())
        ->and($validate($editRule, 'лотос')->passes())->toBeTrue()
        ->and($editRule->trashedRuleId())->toBeNull();
});

it('allows editing a rule that already holds the same pair as a trashed rule', function (): void {
    useDefaultProfanityRules();
    Schema::table('profanity_rules', fn (Blueprint $table) => $table->dropUnique(['pattern_type', 'pattern']));
    app()->setLocale('ru');

    $trashed = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $trashed->delete();
    $live = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $rule = new ProfanityPattern(ignoreId: $live->getKey());
    $validate = fn (string $type = 'exact') => Validator::make(
        ['pattern' => 'лотос', 'pattern_type' => $type],
        ['pattern' => [$rule]],
    );

    expect($validate()->errors()->first('pattern'))->toBe('')
        ->and($rule->trashedRuleId())->toBeNull();

    $otherType = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'wildcard']);
    $otherType->delete();

    expect($validate('wildcard')->errors()->first('pattern'))
        ->toBe('Такое правило есть в корзине — восстановите его.')
        ->and($rule->trashedRuleId())->toBe($otherType->getKey());

    $duplicate = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);

    expect($validate()->errors()->first('pattern'))->toBe('Такое правило уже существует.')
        ->and($rule->duplicateRuleId())->toBe($duplicate->getKey())
        ->and($rule->trashedRuleId())->toBeNull();
});

it('can validate uniqueness against renamed columns of the configured model', function (): void {
    createLegacyProfanityRules();
    DB::table('legacy_rules')->insert(['term' => 'лотос', 'kind' => 'exact', 'enabled' => false]);

    $validator = Validator::make(
        ['term' => 'лотос', 'kind' => 'exact'],
        ['term' => [new ProfanityPattern]],
    );

    expect($validator->errors()->first('term'))->toBe('This profanity rule already exists.');
});

it('checks live and trashed duplicates by pattern alone when the schema requires it', function (): void {
    useDefaultProfanityRules();
    $existing = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    Schema::table('profanity_rules', fn (Blueprint $table) => $table->unique('pattern'));
    config(['profanity.model' => PatternOnlyProfanityRule::class]);
    $rule = new ProfanityPattern;
    $validate = fn () => Validator::make(
        ['pattern' => 'лотос', 'pattern_type' => 'wildcard'],
        ['pattern' => [$rule]],
    );

    expect($validate()->errors()->first('pattern'))->toBe('This profanity rule already exists.')
        ->and($rule->duplicateRuleId())->toBe($existing->getKey())
        ->and($rule->trashedRuleId())->toBeNull();

    $existing->delete();

    expect($validate()->errors()->first('pattern'))->toBe('This profanity rule is in the trash. Restore it.')
        ->and($rule->trashedRuleId())->toBe($existing->getKey())
        ->and($rule->duplicateRuleId())->toBeNull();
});

final class PatternOnlyProfanityRule extends ProfanityRule
{
    protected $table = 'profanity_rules';

    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema(uniqueByPattern: true);
    }
}

it('allows changing the type of a rule that already holds the same pattern as a trashed rule', function (): void {
    useDefaultProfanityRules();
    config(['profanity.model' => PatternOnlyProfanityRule::class]);
    $trashed = PatternOnlyProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'regex']);
    $trashed->delete();
    $live = PatternOnlyProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $rule = new ProfanityPattern(ignoreId: $live->getKey());
    $validator = Validator::make(
        ['pattern' => 'лотос', 'pattern_type' => 'wildcard'],
        ['pattern' => [$rule]],
    );

    expect($validator->passes())->toBeTrue()
        ->and($rule->trashedRuleId())->toBeNull();
});

it('finds a live duplicate of an invalid trashed rule using the record schema', function (): void {
    useDefaultProfanityRules();
    $trashed = PatternOnlyProfanityRule::create(['pattern' => 'лот(', 'pattern_type' => 'regex']);
    $trashed->delete();
    $live = PatternOnlyProfanityRule::create(['pattern' => 'лот(', 'pattern_type' => 'exact', 'is_active' => false]);

    expect(ProfanityRuleInspector::inspect($trashed)['reason'])->not->toBeNull()
        ->and(ProfanityRuleInspector::liveDuplicateOf($trashed))->toBe($live->getKey())
        ->and(ProfanityRuleInspector::liveDuplicateOf($live))->toBeNull()
        ->and(ProfanityRuleInspector::liveDuplicateOf(ProfanityRule::withTrashed()->findOrFail($trashed->getKey())))->toBeNull();
});

it('returns UUID keys for live and trashed duplicate rules', function (): void {
    Schema::create('uuid_rules', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('pattern');
        $table->string('pattern_type');
        $table->timestamps();
        $table->softDeletes();
    });
    config(['profanity.model' => UuidProfanityRule::class]);
    $record = UuidProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $rule = new ProfanityPattern;
    $validate = fn (ProfanityPattern $rule) => Validator::make(
        ['pattern' => 'лотос', 'pattern_type' => 'exact'],
        ['pattern' => [$rule]],
    );

    expect($validate($rule)->fails())->toBeTrue()
        ->and($rule->duplicateRuleId())->toBe($record->getKey());
    $record->delete();
    expect($validate($rule)->fails())->toBeTrue()
        ->and($rule->trashedRuleId())->toBe($record->getKey())
        ->and($rule->duplicateRuleId())->toBeNull();

    $live = UuidProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $editRule = new ProfanityPattern(ignoreId: $live->getKey());

    expect($validate($editRule)->passes())->toBeTrue()
        ->and($editRule->trashedRuleId())->toBeNull();
});

final class UuidProfanityRule extends Model implements ProfanityRuleModel
{
    use HasProfanityRules, HasUuids, SoftDeletes;

    protected $table = 'uuid_rules';

    protected $guarded = [];

    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema(effectColumn: null, activeColumn: null);
    }
}

it('treats an empty or null effect in a form as block', function (?string $effect): void {
    $validator = Validator::make(
        ['pattern' => 'синий луг', 'pattern_type' => 'exact', 'effect' => $effect],
        ['pattern' => [new ProfanityPattern]],
    );

    expect($validator->passes())->toBeTrue();
})->with(['', null]);

it('can assign a null pattern to the model for form validation', function (): void {
    $record = new ProfanityRule(['pattern' => null]);

    expect($record->getAttributes())->toHaveKey('pattern', null)
        ->and(Validator::make($record->getAttributes(), ['pattern' => new ProfanityPattern])->errors()->first('pattern'))
        ->toBe('Enter a profanity pattern.');
});

it('trims Unicode whitespace in form validation and on model assignment', function (): void {
    useDefaultProfanityRules();
    $existing = ProfanityRule::create(['pattern' => "\u{00A0}лотос\u{2003}", 'pattern_type' => 'exact']);
    $rule = new ProfanityPattern(maxLength: 5);
    $validator = Validator::make(
        ['pattern' => "\u{202F}лотос\u{0085}", 'pattern_type' => 'exact'],
        ['pattern' => [$rule]],
    );

    expect($existing->pattern)->toBe('лотос')
        ->and($validator->errors()->first('pattern'))->toBe('This profanity rule already exists.')
        ->and($rule->duplicateRuleId())->toBe($existing->getKey());
});

it('exposes Unicode pattern trimming for custom model writes', function (): void {
    expect(ProfanityRuleInspector::normalizePattern("\u{00A0}Лотос\u{2003}"))->toBe('Лотос');
});

it('rejects invalid UTF-8 without replacing bytes during trimming', function (): void {
    $record = new ProfanityRule(['pattern' => " \xff "]);
    $validator = Validator::make(
        ['pattern' => " \xff ", 'pattern_type' => 'exact'],
        ['pattern' => [new ProfanityPattern]],
    );

    expect($validator->errors()->first('pattern'))->toContain('pattern must be a non-empty UTF-8 string.')
        ->and($record->pattern)->toBe("\xff");
});

it('rejects empty and whitespace-only patterns without a required rule', function (string $pattern): void {
    $validator = Validator::make(
        ['pattern' => $pattern, 'pattern_type' => 'exact'],
        ['pattern' => [new ProfanityPattern]],
    );

    expect($validator->errors()->first('pattern'))->toBe('Enter a profanity pattern.');
})->with(['', '   ', "\u{00A0}"]);

it('checks the configurable pattern length in characters after trimming', function (): void {
    $validate = fn (string $pattern, ProfanityPattern $rule) => Validator::make(
        ['pattern' => $pattern, 'pattern_type' => 'exact'],
        ['pattern' => [$rule]],
    );

    expect($validate(str_repeat('а', 300), new ProfanityPattern)->errors()->first('pattern'))
        ->toBe('The profanity pattern must not exceed 255 characters.')
        ->and($validate(' лотос ', new ProfanityPattern(maxLength: 5))->passes())->toBeTrue()
        ->and($validate('лотос', new ProfanityPattern(null, 4))->errors()->first('pattern'))
        ->toBe('The profanity pattern must not exceed 4 characters.');
});

it('reads renamed nested form fields and unwraps backed enums before validation', function (): void {
    useDefaultProfanityRules();
    ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $rule = new ProfanityPattern(patternTypeField: 'type', effectField: 'action');
    $validate = fn (string $pattern, BackedEnum|string $effect) => Validator::make(
        ['data' => ['term' => $pattern, 'type' => CustomPatternType::Word, 'action' => $effect]],
        ['data.term' => [$rule]],
    );

    expect($validate('лотос', 'Block')->errors()->first('data.term'))
        ->toBe('This profanity rule already exists.')
        ->and($validate('чабрец', ProfanityRuleEffect::Allow)->passes())->toBeTrue()
        ->and($validate('синий луг', CustomRuleEffect::Permit)->errors()->first('data.term'))
        ->toContain('allow requires an exact word');
});

enum CustomPatternType: string
{
    case Word = 'exact';
}

enum CustomRuleEffect: string
{
    case Permit = 'Allow';
}

it('casts the effect and supplies translated labels for the UI', function (): void {
    useDefaultProfanityRules();
    $rule = ProfanityRule::create(['pattern' => 'ебалка', 'pattern_type' => 'exact', 'effect' => 'Allow'])->refresh();

    expect($rule->effect)->toBe(ProfanityRuleEffect::Allow)
        ->and(app(ProfanityContract::class)->contains('ебалка'))->toBeFalse()
        ->and(ProfanityRuleEffect::Allow->label())->toBe('Allow');

    DB::table('profanity_rules')->where('id', $rule->getKey())->update(['effect' => 'Block']);
    expect($rule->refresh()->effect)->toBe(ProfanityRuleEffect::Block)
        ->and($rule->toArray()['effect'])->toBe('block');

    app()->setLocale('ru');
    expect(ProfanityRuleEffect::Allow->label())->toBe('Разрешить')
        ->and(ProfanityRuleEffect::Block->label())->toBe('Запретить');
});

it('inspects raw and hydrated rows with the same effect rules as the filter', function (): void {
    useDefaultProfanityRules();
    Exceptions::fake();
    $id = DB::table('profanity_rules')->insertGetId([
        'pattern' => 'лотос', 'pattern_type' => 'exact', 'effect' => 'unknown',
    ]);
    $record = ProfanityRule::findOrFail($id);

    expect($record->effect)->toBeNull()
        ->and($record->toArray()['effect'])->toBeNull();
    $result = ProfanityRuleInspector::inspect($record);
    expect($result)->toBe(ProfanityRuleInspector::inspect($record->getAttributes()))
        ->and($result['reason'])->toBe('effect must be block or allow.')
        ->and(ProfanityRuleInspector::inspect(['pattern' => 'лотос', 'pattern_type' => 'exact', 'effect' => null]))
        ->toMatchArray(['rule' => ['id' => null, 'pattern_type' => 'exact', 'pattern' => 'лотос', 'effect' => 'block'], 'reason' => null])
        ->and(app(ProfanityContract::class)->contains('лотос'))->toBeFalse();
    Exceptions::assertReported(InvalidDatabaseProfanityRule::class);

    expect(fn () => $record->effect = 'unknown')->toThrow(ValueError::class);

    DB::table('profanity_rules')->where('id', $id)->update(['effect' => 'ALLOW']);
    $record->refresh();
    expect($record->effect)->toBe(ProfanityRuleEffect::Allow);
    $record->update(['note' => 'changed']);
    expect(DB::table('profanity_rules')->where('id', $id)->value('effect'))->toBe('ALLOW');

    $record->update(['effect' => 'Block']);
    expect(DB::table('profanity_rules')->where('id', $id)->value('effect'))->toBe('block');
});

it('reads unknown stored pattern types without losing the raw value or permitting writes', function (): void {
    useDefaultProfanityRules();
    $id = DB::table('profanity_rules')->insertGetId(['pattern' => 'лотос', 'pattern_type' => 'phrase']);
    $record = ProfanityRule::findOrFail($id);

    expect($record->pattern_type)->toBeNull()
        ->and($record->toArray()['pattern_type'])->toBeNull()
        ->and(ProfanityRuleInspector::inspect($record)['reason'])->toBe('pattern_type must be exact, wildcard or regex.')
        ->and(fn () => $record->pattern_type = 'phrase')->toThrow(ValueError::class);

    $record->update(['note' => 'changed']);
    expect($record->refresh()->getRawOriginal('pattern_type'))->toBe('phrase');

    $record->update(['pattern_type' => ProfanityPatternType::Exact]);
    expect($record->refresh()->pattern_type)->toBe(ProfanityPatternType::Exact)
        ->and($record->toArray()['pattern_type'])->toBe('exact');
});

it('normalizes custom effects and reports unsupported values read from the database', function (): void {
    useDefaultProfanityRules();
    config(['profanity.model' => CustomEffectRule::class]);
    Exceptions::fake();
    DB::table('profanity_rules')->insert([
        ['pattern' => 'лотос', 'pattern_type' => 'exact', 'effect' => 'Block'],
        ['pattern' => 'чабрец', 'pattern_type' => 'exact', 'effect' => 'Block'],
        ['pattern' => 'ебалка', 'pattern_type' => 'exact', 'effect' => 'Allow'],
        ['pattern' => 'камыш', 'pattern_type' => 'exact', 'effect' => 'unknown'],
    ]);

    expect(app(ProfanityContract::class)->filter('лотос. чабрец. ебалка. камыш.'))->toBe('*****. ******. ебалка. камыш.');
    Exceptions::assertReportedCount(1);
    $error = Exceptions::reported()[0];
    expect($error)->toBeInstanceOf(InvalidProfanityRule::class)
        ->and($error->entry['pattern'])->toBe('камыш')
        ->and($error->reason)->toBe('effect must be block or allow.');
});

final class CustomEffectRule extends ProfanityRule
{
    protected $table = 'profanity_rules';

    public static function toProfanityRule(array $row): array
    {
        $entry = parent::toProfanityRule($row);
        $entry['effect'] = match ($row['pattern']) {
            'лотос' => null,
            'ебалка' => CustomRuleEffect::Permit,
            default => $entry['effect'],
        };

        return $entry;
    }
}

it('treats an empty configured model as absent without querying the database', function (): void {
    config(['profanity.model' => '']);
    DB::enableQueryLog();

    expect(ProfanityFilter::ruleModel())->toBeNull()
        ->and(app(ProfanityContract::class)->contains('хуй.'))->toBeTrue()
        ->and(DB::getQueryLog())->toBe([]);
});

it('fails loudly with migration instructions and preserves the query exception', function (): void {
    config(['profanity.model' => ProfanityRule::class]);

    try {
        app(ProfanityContract::class);
        $this->fail('The filter must fail when the configured rules table is missing.');
    } catch (DatabaseProfanityRulesUnavailable $error) {
        expect($error->getMessage())->toContain('vendor:publish --tag=profanity-migrations', 'php artisan migrate')
            ->and($error->getPrevious())->toBeInstanceOf(QueryException::class);
    }
});

it('propagates a query exception about a missing column', function (): void {
    useDefaultProfanityRules();
    config(['profanity.model' => MissingColumnProfanityRule::class]);

    expect(fn () => app(ProfanityContract::class))
        ->toThrow(QueryException::class, 'no such column: profanity_rules.missing_active');
});

final class MissingColumnProfanityRule extends ProfanityRule
{
    protected $table = 'profanity_rules';

    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema(activeColumn: 'profanity_rules.missing_active');
    }
}

it('publishes the package migration with force without overwriting the application migration', function (): void {
    $applicationDatabase = app()->databasePath();
    $directory = sys_get_temp_dir().'/profanity-'.Str::uuid();

    try {
        File::makeDirectory($directory.'/migrations', recursive: true);
        app()->useDatabasePath($directory);
        $siteMigration = $directory.'/migrations/2020_01_01_000000_create_profanity_rules_table.php';
        File::put($siteMigration, '<?php // Application migration');

        app()->getProvider(ProfanityServiceProvider::class)->boot();
        $this->artisan('vendor:publish', ['--tag' => 'profanity-migrations', '--force' => true])->assertSuccessful();

        expect(File::get($siteMigration))->toBe('<?php // Application migration')
            ->and(glob($directory.'/migrations/*_create_laravel_profanity_rules_table.php'))->toHaveCount(1);

        // A second publication uses the timestamp of the already published package migration.
        app()->getProvider(ProfanityServiceProvider::class)->boot();
        expect(array_values(ServiceProvider::pathsToPublish(ProfanityServiceProvider::class, 'profanity-migrations')))
            ->toBe(glob($directory.'/migrations/*_create_laravel_profanity_rules_table.php'));
    } finally {
        app()->useDatabasePath($applicationDatabase);
        app()->getProvider(ProfanityServiceProvider::class)->boot();
        File::deleteDirectory($directory);
    }
});

it('explains active database rules through the configured filter', function (string $mode): void {
    useDefaultProfanityRules();
    config(['profanity.on_match_error' => $mode]);
    $record = ProfanityRule::create(['pattern' => 'лотос', 'pattern_type' => 'exact']);
    $filter = app(ProfanityContract::class);
    expect($filter)->toBeInstanceOf(ExplainsProfanity::class);
    $report = $filter->explain('лотос');
    expect($report->masked)->toBe($filter->filter('лотос'))
        ->and($report->hits[0]->dictionaryKey)->toBe(ProfanityFilter::DATABASE_DICTIONARY)
        ->and($report->hits[0]->rule->original['id'])->toBe($record->getKey());
})->with(['pass', 'throw']);
