# apimediaru/laravel-profanity

Laravel-адаптер для фильтра русского текста [apimediaru/profanity](https://packagist.org/packages/apimediaru/profanity). Требуются PHP 8.4+ и Laravel 12.40.0 или новее в ветке 12, либо Laravel 13. Встроенный словарь доступен сразу после установки. Пакет предназначен для приложения Laravel и использует его контейнер, конфигурацию и глобальные хелперы. Composer-зависимости перечисляют используемые компоненты `illuminate/*`. Приложение предоставляет их через `laravel/framework`.

## Установка

```bash
composer require apimediaru/laravel-profanity
```

Laravel подключает провайдер автоматически. Используйте контракт ядра в контроллере, сервисе или задании очереди.

```php
use ApiMedia\Profanity\Contracts\ProfanityContract;

function moderate(string $text, ProfanityContract $filter): string
{
    return $filter->filter($text);
}

// $filter->contains($text) проверяет, есть ли совпадение.
```

## Конфигурация

Чтобы изменить настройки, опубликуйте [`config/profanity.php`](config/profanity.php).

```bash
php artisan vendor:publish --tag=profanity-config
```

| Ключ | Назначение |
|---|---|
| `dictionaries` | Именованные словари. По умолчанию содержит `ru` с классом `RussianDictionary`. |
| `except` | Убирает перечисленные записи из объединённого словаря. |
| `allow` | Разрешает токены по точному слову или wildcard с `*`. |
| `mask` | Один символ UTF-8 (по умолчанию `*`) или класс с методом `__invoke(string $original): string` из контейнера. |
| `extra_char_map` | Дополнительные соответствия для нормализации, например `['о' => ['8']]`. |
| `model` | Класс Eloquent-модели правил. `null` и пустая строка отключают источник из БД. |
| `on_match_error` | Политика ошибок сопоставления. По умолчанию `pass`. |

Для `php artisan config:cache` используйте в конфиге только скаляры, массивы, пути и имена классов. После изменения настроек в рабочем окружении пересоберите кэш Laravel.

### Словари и исключения

```php
// Фрагмент config/profanity.php
'dictionaries' => [
    'ru' => ApiMedia\Profanity\Dictionaries\RussianDictionary::class,
    'brand' => 'resources/profanity/brand.php',
    'site' => ['words' => ['лотос'], 'patterns' => ['кам[ыи]ш']],
],
'except' => ['roots' => ['ебал']],
'allow' => ['лотос'],
```

Каждому ключу соответствует класс, реализующий `ApiMedia\Profanity\Contracts\ProfanityDictionaryContract`, доверенный PHP-файл, возвращающий массив, или массив записей. Относительный путь к файлу разрешается от `base_path()`. Абсолютные пути и URL потоковых обёрток вида `scheme://` используются как заданы. Доступность обёртки для подключения PHP-файла зависит от настроек PHP. Если имя похоже на имя класса и соответствующего файла нет, сборка сообщает `Dictionary class … not found`. Словарь и `except` используют ключи `words`, `roots`, `patterns`, `phrases`, `exceptions`. Удалите `ru` из массива, чтобы выключить встроенный словарь. Задайте `'dictionaries' => []`, чтобы начать с пустого набора. Применяемая запись словаря, которую ядро считает невалидной, вызывает исключение при сборке.

`allow` имеет приоритет над запретами для токена. Для удаления целой фразы используйте `except['phrases']`. PHP-файлы словарей исполняются при сборке, поэтому подключайте файлы, которым доверяете.

### Настройка из кода

В `boot()` сервис-провайдера приложения можно добавить словарь, снять его по ключу и настроить сборщик.

```php
use ApiMedia\LaravelProfanity\ProfanityFilter;
use ApiMedia\Profanity\ProfanityBuilder;

ProfanityFilter::dictionary('brand', ['words' => ['лотос']]);
ProfanityFilter::withoutDictionary('ru');

ProfanityFilter::configureUsing(static function (ProfanityBuilder $builder): void {
    $builder->maxPatternTokenLength(128);
});
```

`dictionary()` также принимает имя класса, путь к файлу или экземпляр словаря. Адаптер применяет словари конфига, регистрации из кода и правила модели под ключом `database`, затем настройки исключений, маски и нормализации. Хуки выполняются последними при каждой сборке. Вызывайте `dictionary()`, `withoutDictionary()` и `configureUsing()` в `boot()` сервис-провайдера. Регистрации хранятся на уровне приложения. В Octane и очередях вызовы `configureUsing()` из обработчиков накапливают хуки между запросами или заданиями, поэтому регистрируйте их один раз при загрузке приложения и избегайте захвата состояния запроса или задания.

Если приложение предоставляет собственный фильтр, зарегистрируйте привязку `ProfanityContract` в контейнере до первого обращения к контракту. Используйте `scoped()`, если экземпляр должен переиспользоваться в пределах запроса или задания.

Чтобы отключить словарь `database` и избежать SQL, задайте `model = null` или вызовите `ProfanityFilter::withoutDictionary('database')` в `boot()`. Хук `configureUsing()`, удаляющий `database` из сборщика, выполняется после SELECT.

## Правила из БД

Опубликуйте миграцию и выполните её.

```bash
php artisan vendor:publish --tag=profanity-migrations
php artisan migrate
```

Публикуемый файл заканчивается на `_create_laravel_profanity_rules_table.php`. Публикация с `--force` сохраняет миграции приложения с суффиксом `_create_profanity_rules_table.php`. Для уже существующей таблицы используйте свою модель и миграцию приложения.

Установите `'model' => ApiMedia\LaravelProfanity\Models\ProfanityRule::class` в конфиге после выполнения миграции. Модель читает активные записи вне корзины. Таблица `profanity_rules` хранит паттерн до 255 символов, тип, действие `effect`, активность, примечание, необязательный id автора и даты, включая дату удаления. Уникальность пары `(pattern_type, pattern)` распространяется на записи в корзине. При присваивании через Eloquent модель обрезает пробельные символы Unicode по краям паттерна и сохраняет регистр. На MySQL и MariaDB миграция задаёт `utf8mb4_bin` для сравнения с учётом регистра.

```php
use ApiMedia\LaravelProfanity\Enums\ProfanityRuleEffect;
use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\Profanity\ProfanityPatternType;

ProfanityRule::create([
    'pattern_type' => ProfanityPatternType::Exact,
    'pattern' => 'лотос',
    'effect' => ProfanityRuleEffect::Block,
]);
```

Модель приводит `effect` к `ProfanityRuleEffect`. Для выпадающих списков используйте `ProfanityRuleEffect::cases()`, `->value` и `->label()`. Метки переводятся на русский и английский. Входные значения эффекта сравниваются без учёта регистра, поэтому `'Block'` сохраняется как `block`. Для своей модели можно подключить `ApiMedia\LaravelProfanity\Casts\ProfanityRuleEffectCast`. Неизвестный сохранённый эффект читается как `null`, а присваивание неизвестного эффекта выбрасывает `ValueError`.

Модель приводит `pattern_type` к `ProfanityPatternType` через публичный `ApiMedia\LaravelProfanity\Casts\ProfanityPatternTypeCast`. Неизвестный сохранённый тип читается и сериализуется как `null`. При присваивании неизвестного типа cast выбрасывает `ValueError`.

Для `effect = allow` подходят точное слово и wildcard, помещающийся в один токен. Выбранный класс модели доступен через `ProfanityFilter::ruleModel()`.

### Существующая таблица

Укажите в `profanity.model` вашу модель с интерфейсом `ProfanityRuleModel`. Например, таблица сайта содержит `pattern`, `pattern_type`, `is_active`, `applies_to` и `unique('pattern')`. Колонки `effect` в ней нет.

```php
namespace App\Models;

use ApiMedia\LaravelProfanity\Concerns\HasProfanityRules;
use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use ApiMedia\LaravelProfanity\ProfanityRuleSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProfanityRule extends Model implements ProfanityRuleModel
{
    use HasProfanityRules, SoftDeletes;

    public static function profanityRuleSchema(): ProfanityRuleSchema
    {
        return new ProfanityRuleSchema(
            effectColumn: null,
            uniqueByPattern: true,
            authorColumn: null,
            noteColumn: null,
        );
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function constrainProfanityRules(Builder $query): Builder
    {
        return $query->where('applies_to', 'all');
    }
}
```

Схема задаёт колонки паттерна, типа, эффекта и активности и определяет, проверяется ли уникальность по паттерну или по паре. `authorColumn` и `noteColumn` сообщают интерфейсу имена колонок автора и примечания. По умолчанию это `created_by` и `note`. Для отсутствующих колонок укажите `null`. При `activeColumn: null` трейт опускает условие по активности. `SoftDeletes` исключает удалённые записи из фильтра.

`HasProfanityRules` строит запрос и преобразует сырые строки по схеме. Если колонки эффекта нет, стандартный маппинг возвращает `null`. Адаптер приводит `null` к `block`, а строковые эффекты к нижнему регистру. Вычисленный моделью `allow` действует и при `effectColumn: null`.

Если сайт хранит свои типы, переопределите `toProfanityRule()` в модели и вызовите реализацию трейта через алиас.

```php
use HasProfanityRules {
    toProfanityRule as private baseToProfanityRule;
}

public static function toProfanityRule(array $row): array
{
    $rule = static::baseToProfanityRule($row);
    $rule['pattern_type'] = match ($rule['pattern_type']) {
        'word' => 'exact',
        'mask' => 'wildcard',
        default => $rule['pattern_type'],
    };

    return $rule;
}
```

Адаптер читает сырые строки через `toBase()`. Если маппинг использует дополнительные колонки, добавьте их к выборке через `addSelect()` в `constrainProfanityRules()` или определите выборку в `activeProfanityRules()`. Для соединений квалифицируйте колонки, которые добавляет ваша модель.

В таблице админки можно показать причину, по которой строка пропущена при проверке. `ApiMedia\LaravelProfanity\ProfanityRuleInspector::inspect($record)` возвращает массив с нормализованной записью `rule` и полем `reason`. Если `reason === null`, запись прошла валидацию ядра. Передайте модель или массив сырых атрибутов. Для массива помощник использует `profanity.model` или модель пакета по умолчанию. Другой класс можно передать вторым аргументом. Помощник проверяет правило независимо от активности, удаления и дополнительных условий выборки.

Перед восстановлением вызовите `ProfanityRuleInspector::liveDuplicateOf($record)`. Он возвращает ключ другой записи вне корзины или `null`. Поиск использует сырые атрибуты записи и схему её модели, учитывает неактивные записи и работает для паттернов, которые ядро считает невалидными.

Если настроенная таблица отсутствует, сборка завершается исключением `DatabaseProfanityRulesUnavailable` с подсказкой по миграции. Первоначальный `QueryException` доступен через `getPrevious()`. При других ошибках запроса передаётся исходный `QueryException`.

## Валидация

```php
use ApiMedia\LaravelProfanity\Rules\ProfanityPattern;
use Illuminate\Support\Facades\Validator;

$rule = new ProfanityPattern(ignoreId: $record?->getKey());
$validator = Validator::make($data, [
    'pattern' => ['bail', $rule],
]);

if ($validator->fails() && $rule->trashedRuleId() !== null) {
    // UI может предложить восстановить запись с этим id.
}
```

При создании используйте `new ProfanityPattern`. При редактировании передавайте ключ загруженной записи. Правило неявное. Оно проверяет пустой и отсутствующий паттерн, поэтому сочетание с `nullable` некорректно. Для длины учитывается паттерн после удаления пробельных символов Unicode по краям. Лимит по умолчанию 255 символов, его можно изменить через `maxLength` в пределах колонки и ограничений ядра. Перед сохранением используйте обрезанное значение. В своей модели вызовите тот же метод, который использует валидатор и мутатор модели пакета.

```php
public function setPatternAttribute(?string $pattern): void
{
    $this->attributes['pattern'] = $pattern === null
        ? null
        : \ApiMedia\LaravelProfanity\ProfanityRuleInspector::normalizePattern($pattern);
}
```

Правило формирует сырую строку для `toProfanityRule()` из полей формы, в том числе вложенных. Схема задаёт колонки и режим уникальности. `patternTypeField` и `effectField` переопределяют имена соседних полей формы. При наличии колонки эффекта пустая строка из формы передаётся маппингу как `null`, который по умолчанию даёт `block`. Для проверки ядром используется результат маппинга. Дубликаты ищутся по сырым значениям, с обрезанным паттерном.

Правило проверяет всю таблицу, включая неактивные записи и корзину. `duplicateRuleId()` возвращает ключ записи вне корзины, `trashedRuleId()` возвращает ключ записи в корзине. Оба метода возвращают `int|string|null` и поддерживают UUID. Создавайте экземпляр правила для каждого поля формы.

Чтобы переопределить русские или английские сообщения, опубликуйте переводы.

```bash
php artisan vendor:publish --tag=profanity-translations
```

Подробную причину ошибки паттерна возвращает валидатор ядра на английском.

## Ошибки

- При сборке невалидные строки БД пропускаются. Адаптер передаёт `ApiMedia\LaravelProfanity\Exceptions\InvalidDatabaseProfanityRule` в `report()` с id и паттерном в контексте журнала. Этот класс можно использовать в настройках Laravel `dontReport` и `throttle`.
- При `pass` ядро отключает сбойный фрагмент на время жизни фильтра, сообщает о сбое через `report()` и продолжает работу с другими правилами. При сбое служебного выражения контракт вызывает `report()`, возвращает исходный текст из `filter()` и `false` из `contains()`.
- Для невалидных строк БД, сбоев отдельных фрагментов и служебных выражений адаптер вызывает `report()` один раз на экземпляр обработчика исключений Laravel для сочетания источника, ключа словаря, id (если есть), типа, паттерна, эффекта и причины. Новый обработчик, в том числе при `Exceptions::fake()`, получает свой набор ключей. При добавлении нового ключа сверх 1000 набор сбрасывается.
- При `throw` исключение передаётся вызывающему коду. Внедряйте `ProfanityContract`, чтобы получить выбранную политику целиком. Конкретный `ApiMedia\Profanity\Profanity` предоставляет прямой доступ к собранному фильтру ядра.

## Octane и очереди

Фильтр собирается при первом обращении за HTTP-запрос или задание очереди. В пределах scope повторные обращения переиспользуют экземпляр. При включённой модели сборка делает один SELECT активных правил. Изменения видны в следующем scope. Межзапросного кэша и обращения к Redis для правил нет. Если фильтр собрали внутри транзакции, которая затем откатилась, он сохраняет прочитанные правила до конца текущего scope.

Передавайте фильтру обычный текст. Для HTML приложение отвечает за выбор видимых текстовых узлов и сохранение разметки. Ядро по умолчанию пропускает проверку regex и wildcard для токенов длиннее 256 символов.

## Разработка

```bash
composer install
composer test
composer lint
composer analyse
composer validate --strict
bash .github/tests/workbench.sh
composer workbench:build
composer workbench:serve
```

Workbench показывает отфильтрованный текст на `http://localhost:8000`. Тесты Pest используют Testbench и SQLite в памяти. CI проверяет Laravel 12 и 13, включая отдельную установку минимальных версий зависимостей на PHP 8.4 с `--prefer-lowest` и `COMPOSER_NO_SECURITY_BLOCKING=1`. Эта установка проверяет Laravel 12.40.0.

Лицензия [MIT](LICENSE).

## Разбор текста

Фильтр из контейнера реализует `ApiMedia\Profanity\Contracts\ExplainsProfanity` при обеих настройках `on_match_error`. В отчёте правила из БД имеют ключ `ProfanityFilter::DATABASE_DICTIONARY` и идентификатор в `$hit->rule->original['id']`. При подмене `ProfanityContract` поддержка `explain()` определяется через `instanceof ExplainsProfanity`.
