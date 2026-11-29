# AI Model Bench - як усе влаштовано

Документ для розробника: з чого складається стенд, як дані проходять від статті до оцінки, де що лежить і як розширювати. Як користуватись стендом, описано в [USER_GUIDE.md](USER_GUIDE.md), вимоги до системи в [../TZ.md](../TZ.md).

---

## 1. Загальна картина

```
                 ┌────────────── config/bench.php ──────────────┐   ┌─ config/scenarios.php ─┐
                 │ drivers · providers · models · limits ·      │   │ prompts · JSON schema · │
                 │ metrics · retry · articles                   │   │ metrics · judge rubric  │
                 └───────────────┬───────────────────────────────┘   └───────────┬────────────┘
                                 │ sync                                          │ sync
                                 ▼                                               ▼
  Браузер ──► nginx ──► Laravel (php-fpm) ──────────► SQLite (database/database.sqlite)
  CLI (artisan) ────────────────┘   │                         ▲
                                    │ dispatch jobs           │ results, evaluations
                                    ▼                         │
                           черга (таблиця jobs) ──► worker ───┘
                                                       │
                                                       ▼ HTTP (OpenAI-compatible)
                                     Gemini · Groq · OpenRouter · Cloudflare · сайти зі статтями
```

- **Конфіг - джерело правди** для провайдерів, моделей, сценаріїв і метрик. БД лише відображає конфіг і зберігає результати.
- **Запити до моделей і завантаження статей ідуть через чергу.** Воркер дотримується лімітів і, коли треба чекати, повертає задачу в чергу із затримкою, а не блокує процес. Винятки: `ping`, `--sync` у CLI і читання URL у Playground виконуються одразу.
- **Один HTTP-клієнт на всіх провайдерів**: усі вони говорять OpenAI-сумісним `/chat/completions`.

### Стек

| Що | Чим |
| --- | --- |
| Мова, фреймворк | PHP 8.3, Laravel 13 |
| БД | SQLite, схема в `database/schema.sql`, **без Laravel-міграцій** |
| Черга, кеш | драйвер `database` (таблиці `jobs`, `cache`) |
| UI | Blade + Alpine.js + Tailwind з CDN, без збірки Node |
| HTTP | Laravel HTTP Client (Guzzle) |
| Витяг статей | `fivefilters/readability.php` |
| JSON Schema | `opis/json-schema` |
| Тести, якість | PHPUnit, Laravel Pint, Larastan level 6 |
| Оточення | Docker Compose: `app` (php-fpm), `web` (nginx, порт `BENCH_PORT`=8011), `worker` (`queue:work`) |

---

## 2. Структура каталогів

```
app/
  Contracts/        інтерфейси: LlmClient, ModelCatalog, RateLimiter, Metric, ArticleFetcher/Extractor, HostResolver
  Enums/            статуси й типи: RunStatus, ResultStatus, JsonMode, ResponseFormat, VoteWinner, ...
  Llm/              робота з провайдерами
    Catalogs/       драйвери пошуку моделей (openai, openrouter, cloudflare)
    Dto/            ChatRequest, ChatResponse, ModelInfo, Usage
    Exceptions/     ProviderException, RateLimitedException, UnknownDriverException, ...
  RateLimit/        ліміти RPM/RPD/TPM, політика повторів, оцінка токенів
  Services/Models/  синхронізація моделей з конфігу/каталогів, вибір за шаблоном
  Services/Ping/    перевірка моделей
  Scenarios/        сценарії з config/scenarios.php
  Articles/         завантаження і чистка статей за URL (SSRF-захист, Readability)
  Datasets/         імпорт CSV/JSON/JSONL, ручне редагування, статистика
  Runs/             планування і запуск прогонів
    Execution/      виконання одного запиту: виклик, розбір JSON, запис, помилки
    Report/         зведення, матриця «стаття × модель», CSV
  Metrics/          автометрики відповіді (підключаються через конфіг)
  Evaluation/       точність відносно еталону, стабільність, Elo, лідери
    Judge/          модель-суддя
    Arena/          сліпе A/B
  Jobs/             задачі черги: ExecuteResultJob, FetchArticleJob, JudgeResultJob
  Http/             контролери (тонкі) і Form Requests
  Console/Commands/ artisan-команди bench:* (тонкі)
  Models/           Eloquent-моделі (без бізнес-логіки)
  Support/          ConfiguredFactory, InlineScheduler, Stats
config/bench.php     провайдери, моделі, драйвери, метрики, ліміти, повтори, статті
config/scenarios.php сценарії
database/schema.sql  схема БД; database/patches/*.sql - зміни для вже створених БД
resources/views/     Blade-шаблони
tests/               Unit + Feature, фікстури відповідей API і HTML-статей
docker/, docker-compose.yml, Makefile
```

**Правило шарів:** контролери і команди лише читають вхід, викликають сервіс і показують результат. Логіка живе в сервісах (`Runs`, `Evaluation`, `Services`, ...). Eloquent-моделі - лише дані та звʼязки.

---

## 3. Конфіг і точки розширення

Стенд розширюється записами в конфігу, без правок існуючого коду.

### 3.1 Драйвери (`bench.drivers`)

```php
'drivers' => [
    'clients'  => ['openai' => OpenAiCompatibleClient::class],          // LlmClientInterface
    'catalogs' => ['openai' => OpenAiModelsCatalog::class,              // ModelCatalogInterface
                   'openrouter' => OpenRouterCatalog::class,
                   'cloudflare' => CloudflareCatalog::class],
],
```

`DriverResolver` бере клас за назвою драйвера через `Support\ConfiguredFactory`. Фабрика перевіряє, що клас існує і реалізує потрібний інтерфейс. Помилка в назві драйвера дає `UnknownDriverException`, яка показується як збій лише цього провайдера.

### 3.2 Провайдери і моделі (`bench.providers`)

```php
'groq' => [
    'driver' => 'openai',                       // яким клієнтом говорити
    'catalog' => 'openai',                      // як шукати моделі (--discover), null = тільки конфіг
    'base_url' => 'https://api.groq.com/openai/v1',
    'api_key' => env('GROQ_API_KEY'), 'api_key_env' => 'GROQ_API_KEY',
    'headers' => [], 'exclude' => ['/whisper/i'],
    'limits' => ['rpm' => 30, 'rpd' => 1000, 'tpm' => 6000, 'min_interval_ms' => 2000],
    'model_limits' => ['/regex/' => [...]],     // перевизначення лімітів за шаблоном
    'models' => ['openai/gpt-oss-20b' => ['name' => '...', 'json' => true, 'enabled' => true, 'limits' => [...]]],
],
```

`ProviderRegistry` перетворює запис на `ProviderConfig` (readonly DTO): підставляє `{account_id}` в адресу, визначає, чого бракує (`GEMINI_API_KEY is not set`), і рахує ліміти моделі в такому пріоритеті: ліміти моделі → регулярний вираз → ліміти провайдера.

**Коди провайдерів ніде не захардкоджені**: це просто ключі конфігу.

### 3.3 Сценарії (`config/scenarios.php`)

Сценарій - це system prompt, шаблон user-повідомлення (`{{input}}`, `{{title}}`, `{{url}}`, `{{meta.*}}`), формат відповіді (`text` / `json_object` / `json_schema`), JSON Schema, параметри (`temperature`, `max_tokens`), автометрики і критерії судді (`judge_rubric`).

### 3.4 Метрики (`bench.metrics`)

```php
'metrics' => ['max_length' => MaxLengthMetric::class, 'score_error' => ScoreErrorMetric::class, 'language_match' => LanguageMatchMetric::class],
```

Сценарій посилається на метрики за назвою: `'announcement_length_ok' => ['metric' => 'max_length', 'field' => 'announcement', 'max' => 200]`.

### Як додати…

| Що | Що зробити |
| --- | --- |
| модель | рядок у `providers.<code>.models` → `make sync` |
| OpenAI-сумісного провайдера | запис у `providers` з `driver => 'openai'` → `make sync` |
| новий протокол (Anthropic, нативний Gemini) | клас `LlmClientInterface` + рядок у `drivers.clients` |
| пошук моделей у новому API | клас `ModelCatalogInterface` + рядок у `drivers.catalogs` |
| сценарій | запис у `config/scenarios.php` → `bench:scenarios:sync` |
| метрику | клас `MetricInterface` + рядок у `bench.metrics` + посилання зі сценарію |
| колонку в БД | правка `database/schema.sql` + патч `database/patches/YYYY-MM-DD-*.sql` |

---

## 4. База даних

Схема: `database/schema.sql`. Тести накочують її в SQLite у памʼяті (`Tests\Concerns\LoadsSchema`).

```
providers ─1:N─ models ─┐
                        ├─ run_models (N:M) ─ runs ─1:N─ results ─1:N─ evaluations
scenarios ─1:N─ runs ───┘                       │            │
datasets ─1:N─ dataset_items ───────────────────┘ (item)     └── pairwise_votes (result_a, result_b)
```

| Таблиця | Що зберігає |
| --- | --- |
| `providers` | код і назва провайдера (копія з конфігу) |
| `models` | модель провайдера: `source` (config/catalog), `enabled`, `enabled_by_user` (вмикали вручну), `available` (є в конфігу/каталозі), `supports_json` |
| `scenarios` | копія сценарію з конфігу |
| `datasets`, `dataset_items` | статті: текст, `source_url`, сирий HTML, `expected_score` (еталон), `fetch_status` |
| `runs` | прогін: сценарій, датасет або ad-hoc текст, `repeats`, статус, **`scenario_snapshot`** - копія сценарію на момент запуску |
| `run_models` | які моделі в прогоні |
| `results` | одна відповідь (прогін × модель × стаття × повтор): повний `request_json`, `raw_response`, `parsed_json`, `json_mode`, валідність, затримка, токени, `retries`, помилка |
| `evaluations` | оцінки відповіді: `auto` (метрики), `human` (1-5), `judge` (`judge_overall`, `judge:<критерій>`, `judge_error`, `judge_model_id`) |
| `pairwise_votes` | сліпі голоси A/B |
| `jobs`, `cache`, ... | службові таблиці Laravel (черга, лічильники лімітів) |

`results` створюються **заздалегідь** при плануванні, зі статусом `pending` і готовим запитом. Тому прогрес - це просто кількість `pending`, а відтворити запит можна з БД.

---

## 5. Шлях запиту до моделі

```
LimitedChatCaller::call(providerCode, ChatRequest)
   │
   ├─ ProviderRegistry::get(code) ............ є в конфігу? інакше refused
   ├─ RateLimiter::acquire(provider, model, tokens)
   │      exhausted → refused (денна квота)
   │      wait N ms → CallOutcome::wait
   ├─ DriverResolver::client(provider) ........ клас за назвою драйвера
   └─ OpenAiCompatibleClient::chat()
          └─ ProviderHttp::send()  Bearer-ключ, заголовки, таймаути
                 HTTP 429      → RateLimitedException (+ Retry-After з заголовків/тіла)
                 HTTP 4xx/5xx  → ProviderException (ключ у тексті маскується)
          └─ ChatCompletionMapper  content (рядок або частини), usage, finish_reason,
                                   помилка всередині HTTP 200 (OpenRouter)
```

`LimitedChatCaller` повертає `CallOutcome`: відповідь, очікування, помилку провайдера або відмову. Ним користуються і прогони, і суддя.

### Ліміти (`RateLimit/ProviderRateLimiter`)

Лічильники лежать у кеші з фіксованими вікнами:
- **RPM, TPM** - вікно хвилина, окремо для кожної пари «провайдер + модель»;
- **RPD** - доба UTC; вичерпано → `exhausted` до опівночі UTC;
- **min_interval_ms** - пауза між будь-якими запитами до одного провайдера;
- `markExhausted()` - якщо провайдер постійно віддає 429, модель відкладається до кінця доби.

Токени для TPM оцінює `TokenEstimator`: символи / 4 плюс `max_tokens`. Лічильники розраховані на **один воркер** і не блокуються.

### Повтори (`RateLimit/RetryPolicy`)

Повторюються 429, 5xx, 408 і обриви з'єднання, до `bench.retry.max` разів (3). Пауза: `Retry-After`, якщо провайдер його передав, інакше 2 с × 2^(n-1) + випадкова добавка, але не більше 5 хв.

---

## 6. Прогін від форми до звіту

```
Форма / bench:run
  └─ AdhocInputResolver ......... ad-hoc вхід, що складається з одного URL → текст статті (ArticleReader)
  └─ RunRequestFactory .......... slug/ids/шаблони → RunRequest (сценарій, моделі, датасет, повтори)
  └─ RunForecaster .............. запитів на модель vs залишок RPD (лише показ)
  └─ RunPlanner ................. транзакція: runs + run_models + results(pending)
        └─ RunInputResolver ..... готові статті датасету (є текст) або ad-hoc текст
        └─ RequestBuilder ....... повідомлення + JsonMode:
                                    native   - модель вміє response_format
                                    fallback - supports_json=false, JSON шукаємо в тексті
                                    none     - сценарій текстовий
              └─ PromptRenderer . підстановка {{input}}, {{title}}, ...
  └─ RunLauncher
        ├─ dispatch(): ExecuteResultJob на кожен result (черга, за замовчуванням)
        └─ runInline(): InlineScheduler (CLI --sync, тести)

ExecuteResultJob → ResultExecutor::execute(result)
  ├─ лише pending (ідемпотентно); перший виклик → run.status = running
  ├─ LimitedChatCaller::call()
  │     wait   → job->release(сек)   воркер іде до інших провайдерів
  │     error  → FailureResolver
  │                400 + response_format → прибрати формат, json_mode=fallback, одразу ще раз
  │                транзієнтна помилка   → retries++, release(backoff)
  │                інакше                → status error / rate_limited (+ markExhausted)
  │     refused → status error / rate_limited
  │     response → ResultRecorder
  │                  JsonResponseParser   прибирає <think>/<thought>, ```json, текст навколо
  │                  JsonSchemaValidator  перевіряє за схемою сценарію
  │                  MetricEvaluator      автометрики → evaluations(auto)
  └─ RunProgress::refresh() ... не лишилось pending → run.status = done
```

`InlineScheduler` виконує задачі в процесі: завжди бере ту, яку можна виконати найраніше, і спить лише тоді, коли чекати мусять усі. Ним користуються `--sync` і суддя в CLI.

---

## 7. Статті за URL

```
DatasetController/FetchUrlsCommand → ArticleImporter::queue() → dataset_item(pending) + FetchArticleJob
FetchArticleJob → ArticleImporter::process() → ArticleReader::read(url[, stored html])
   ├─ HttpArticleFetcher   редиректи вручну, кожен крок через UrlGuard; ліміт 5 MB; лише text/html; перекодування в UTF-8
   │    └─ UrlGuard        лише http(s); хост резолвиться (HostResolverInterface) і не може бути приватною/зарезервованою IP (SSRF)
   ├─ ReadabilityExtractor заголовок, текст, автор, дата, мова з <html lang>
   ├─ ArticleTextNormalizer пробіли, обрізання до max_chars на межі слова
   ├─ LanguageDetector     uk/ru/en за символами, якщо мови немає в HTML
   └─ < min_chars → ArticleFetchException «paywall / JS / порожньо» → fetch_status = failed
```

`ArticleReader` використовується і в датасетах, і для URL у Playground. Сирий HTML зберігається, щоб перечистити статтю без повторного завантаження (`bench:dataset:refetch` без `--download`).

---

## 8. Оцінка якості

| Компонент | Що рахує |
| --- | --- |
| `Runs/Report/RunReportBuilder` | зведення по моделях: OK, помилки, JSON/схема, p50/p95, токени, середні автометрики |
| `Runs/Report/RunMatrixBuilder` | матриця «стаття × модель» з усіма повторами (теплова карта, відповіді поруч) |
| `Scenarios/ScenarioDisplay` | яке поле відповіді вважати оцінкою і текстом; виводиться з метрик сценарію |
| `Evaluation/ReferenceAccuracyCalculator` | MAE, частка в межах ±1, зсув, Spearman, збіг топ-K з еталоном |
| `Evaluation/ConsistencyCalculator` | σ між повторами, відхилення від медіани моделей |
| `Evaluation/QualityReportBuilder` | усе це для прогону + оцінки суддів (окремо для кожного) + ручні оцінки + Elo |
| `Evaluation/LeaderboardBuilder` | лідери по всіх прогонах (без суддів: різні судді непорівнянні) |
| `Support/Stats` | середнє, медіана, σ, перцентиль, ранги з урахуванням однакових значень, Spearman |

### Модель-суддя (`Evaluation/Judge`)

```
JudgeController / bench:judge → JudgeService
   pending(): ok-відповіді прогону, крім відповідей самого судді, ще не оцінені цим суддею
   dispatch() → JudgeResultJob  |  runInline() → InlineScheduler
JudgeExecutor::execute(result, judge)
   вже оцінено → пропуск (ідемпотентно)
   JudgePromptBuilder  точні повідомлення, які отримала модель + її відповідь; критерії з judge_rubric (JudgeCriteria)
   LimitedChatCaller   ті самі ліміти
   JudgeVerdictParser  {"scores": {...}, "overall": 1-10, "comment": "..."}
   JudgeRecorder       транзакція: judge_overall + judge:<критерій> або judge_error
```

Узгодженість судді з людиною - Spearman між `judge_overall` і ручною оцінкою на спільних відповідях, окремо для кожного судді.

### Арена (`Evaluation/Arena/ArenaService`)

`pick()` бере випадкову ще не оцінену пару відповідей на ту саму статтю від різних моделей і перемішує A/B. `vote()` перевіряє, що пара належить прогону, має спільний вхід і різні моделі, і що за неї ще не голосували. `EloCalculator` (K = 32, старт 1000) переглядає голоси в порядку часу; голос «обидві погані» рейтинг не змінює.

---

## 9. Синхронізація моделей

```
ModelSyncService::sync(provider?, discover?)
  1. providers ← конфіг (updateOrCreate)
  2. ModelCatalogPersister::persist(config models, source=config)
  3. --discover: catalog->listModels() → persist(source=catalog)
```

Правила `ModelCatalogPersister`:
- нова модель з конфігу вмикається за замовчуванням, знайдена через API - вимкнена;
- модель зникла зі свого джерела → `available = 0`, історія результатів лишається;
- дані каталогу не перезаписують активну модель з конфігу, але підхоплюють модель, прибрану з конфігу;
- `enabled`, виставлений вручну (`enabled_by_user`), синхронізація не чіпає. Модель з каталогу, яку додали в конфіг і яку користувач не чіпав, бере стан із конфігу.

---

## 10. Тести

```bash
make test        # PHPUnit
make check       # Pint + Larastan + тести
```

- `tests/Unit` - чиста логіка: статистика, калькулятори, парсери, політика повторів.
- `tests/Feature` - сервіси, команди, HTTP-сторінки на SQLite в памʼяті.
- **Справжніх API в тестах немає**: усі виклики йдуть через `Http::fake()`, з фікстурами в `tests/Fixtures` (відповіді каталогів, HTML-статті).
- `useTestProviders()` підставляє детермінований конфіг провайдерів, `fakeDns()` - резолвер для `UrlGuard`, `SeedsBench` - моделі, сценарії і невеликий розмічений датасет.
- Час і паузи: `travelTo()`, `Sleep::fake(syncWithCarbon: true)`.

---

## 11. Домовленості

- SOLID/DRY: залежності через конструктор і на інтерфейси, readonly DTO, enum замість рядкових констант.
- `new` всередині класів дозволений лише для DTO/повідомлень (jobs) і в адаптерах сторонніх бібліотек (`ReadabilityExtractor`).
- Laravel-міграції заборонені. Схему змінюють `schema.sql` і SQL-патч.
- Код коментується англійською, UI - українською.
- `.env` у git не потрапляє; шаблон змінних - `.env.example`.
