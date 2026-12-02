# apimediaru/laravel-profanity

Laravel-адаптер для фильтра русского текста [apimediaru/profanity](https://packagist.org/packages/apimediaru/profanity). Требуются PHP 8.4+ и Laravel 12 или 13. Встроенный словарь доступен сразу после установки.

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
| `model` | Класс Eloquent-модели правил. По умолчанию `null`, фильтр работает без SQL. |
| `on_match_error` | Политика ошибок сопоставления. По умолчанию `pass`. |

Для `php artisan config:cache` используйте в конфиге только скаляры, массивы, пути и имена классов. После изменения настроек в рабочем окружении пересоберите кэш Laravel.

### Словари и исключения

```php
// Фрагмент config/profanity.php
'dictionaries' => [
    'ru' => ApiMedia\Profanity\Dictionaries\RussianDictionary::class,
    'brand' => resource_path('profanity/brand.php'),
    'site' => ['words' => ['лотос'], 'patterns' => ['кам[ыи]ш']],
],
'except' => ['roots' => ['ебал']],
'allow' => ['лотос'],
```

Каждому ключу соответствует класс, реализующий `ApiMedia\Profanity\Contracts\ProfanityDictionaryContract`, доверенный PHP-файл, возвращающий массив, или массив записей. Словарь и `except` используют ключи `words`, `roots`, `patterns`, `phrases`, `exceptions`. Удалите `ru` из массива, чтобы выключить встроенный словарь. Задайте `'dictionaries' => []`, чтобы начать с пустого набора. Применяемая запись словаря, которую ядро считает невалидной, вызывает исключение при сборке.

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

`dictionary()` также принимает имя класса, путь к файлу или экземпляр словаря. Адаптер применяет словари конфига, регистрации из кода и правила модели под ключом `database`, затем настройки исключений, маски и нормализации. Хуки выполняются последними при каждой сборке. Регистрации принадлежат контейнеру приложения. Для долгоживущих процессов регистрируйте их при загрузке приложения и не захватывайте в хуках состояние запроса или задания.

## Правила из БД

Опубликуйте миграцию и выполните её.

```bash
php artisan vendor:publish --tag=profanity-migrations
php artisan migrate
```

Установите `'model' => ApiMedia\LaravelProfanity\Models\ProfanityRule::class` в конфиге. Модель читает активные записи вне корзины. Таблица `profanity_rules` хранит паттерн до 255 символов, тип, действие `effect`, активность, примечание, необязательный id автора и даты, включая дату удаления. Уникальность пары `(pattern_type, pattern)` распространяется на записи в корзине. При присваивании через Eloquent модель обрезает пробелы по краям паттерна и сохраняет регистр. На MySQL и MariaDB миграция задаёт `utf8mb4_bin` для сравнения с учётом регистра.

```php
use ApiMedia\LaravelProfanity\Models\ProfanityRule;
use ApiMedia\Profanity\ProfanityPatternType;

ProfanityRule::create([
    'pattern_type' => ProfanityPatternType::Exact,
    'pattern' => 'лотос',
    'effect' => 'block',
]);
```

Для `effect = allow` подходят точное слово и wildcard, помещающийся в один токен. Выбранный класс модели доступен через `ProfanityFilter::ruleModel()`.

### Существующая таблица

Укажите в `profanity.model` вашу модель с интерфейсом `ProfanityRuleModel`. Например, таблица `comment_rules` хранит id в `rule_id`, паттерн в `expression`, тип в `kind` и признак активности в `enabled`.

```php
namespace App\Models;

use ApiMedia\LaravelProfanity\Contracts\ProfanityRuleModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CommentRule extends Model implements ProfanityRuleModel
{
    use SoftDeletes;

    protected $table = 'comment_rules';

    protected $primaryKey = 'rule_id';

    public static function activeProfanityRules(): Builder
    {
        return static::query()->where('enabled', true)
            ->select('rule_id', 'kind', 'expression');
    }

    public static function toProfanityRule(array $row): array
    {
        return [
            'id' => $row['rule_id'],
            'pattern_type' => $row['kind'],
            'pattern' => $row['expression'],
            'effect' => 'block',
        ];
    }
}
```

В примере `SoftDeletes` добавляет условие по `deleted_at`. Запрос выбирает только поля, нужные для преобразования. Адаптер получает сырые строки через `toBase()`, без создания моделей. Если преобразование опускает `effect`, адаптер подставляет `block`.

## Валидация

```php
use ApiMedia\LaravelProfanity\Rules\ProfanityPattern;
use Illuminate\Support\Facades\Validator;

$rule = new ProfanityPattern(ignoreId: $record?->getKey());
$validator = Validator::make($data, [
    'pattern' => ['bail', 'required', 'string', 'max:255', $rule],
    'pattern_type' => ['required', 'in:exact,wildcard,regex'],
    'effect' => ['sometimes', 'required', 'in:block,allow'],
]);

if ($validator->fails() && $rule->trashedRuleId() !== null) {
    // UI может предложить восстановить запись с этим id.
}
```

При создании используйте `new ProfanityPattern`. При редактировании передавайте ключ загруженной записи. Правило берёт `pattern_type` и `effect` из той же группы полей, что и паттерн, и проверяет обрезанное значение валидатором ядра. Перед сохранением используйте обрезанное значение. Для модели пакета это делает мутатор.

При настроенной модели правило проверяет уникальность пары во всей её таблице, включая неактивные записи и корзину. Для переименованных колонок используйте, например, `new ProfanityPattern(patternColumn: 'expression', patternTypeColumn: 'kind')`. Тип в колонке должен храниться в том же формате, что и значение формы. `trashedRuleId()` возвращает id дубликата в корзине после проверки. Создавайте экземпляр правила для каждого поля формы.

Чтобы переопределить русские или английские сообщения, опубликуйте переводы.

```bash
php artisan vendor:publish --tag=profanity-translations
```

Подробную причину ошибки паттерна возвращает валидатор ядра на английском.

## Ошибки

- При сборке невалидные строки БД пропускаются. Laravel получает исключение через `report()` с id и паттерном в контексте журнала.
- При `pass` ядро отключает сбойный фрагмент на время жизни фильтра, сообщает о сбое через `report()` и продолжает работу с другими правилами. При сбое служебного выражения контракт вызывает `report()`, возвращает исходный текст из `filter()` и `false` из `contains()`.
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
composer workbench:build
composer workbench:serve
```

Workbench показывает отфильтрованный текст на `http://localhost:8000`. Тесты Pest используют Testbench и SQLite в памяти.

Лицензия [MIT](LICENSE).
