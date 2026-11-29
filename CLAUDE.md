# AI Model Bench

Laravel 13 / PHP 8.3 bench for comparing LLMs on free API tiers (Gemini, Groq, OpenRouter, Cloudflare).

## Read first

- `docs/ARCHITECTURE.md` - how it is built: layers, request flow, DB, extension points. **Read before changing code.**
- `docs/USER_GUIDE.md` - how the bench is used (UI, CLI, troubleshooting).
- `TZ.md` - spec and stage status (section 16), `README.md` - quick reference.
- Task context between sessions: `.claude/memory/tasks/*.md` (local, not in git).

## Run everything in Docker

Local PHP lacks pdo_sqlite/dom. Use make targets or `docker compose run --rm --no-deps -T app <cmd>`:

- `make test` - PHPUnit (`php artisan test --compact`)
- `make lint` - Pint, `make stan` - Larastan level 6, `make check` - all three (run before every commit)
- UI: http://localhost:8011 (`BENCH_PORT`), port 8099 is taken by local phpmyadmin

## Rules

- No Laravel migrations. Schema lives in `database/schema.sql` (idempotent `CREATE ... IF NOT EXISTS`); tests load it via `Tests\Concerns\LoadsSchema`.
- Providers, models, scenarios and metrics are connected only through `config/bench.php` / `config/scenarios.php`. Drivers and metrics are resolved by name via `App\Support\ConfiguredFactory`. Do not hardcode provider codes in code.
- Tests use `$this->useTestProviders()` for deterministic provider config and `Http::fake()`; never hit real APIs in tests. `SeedsBench` gives models + scenarios + a labeled dataset, `fakeDns()` stubs `UrlGuard` DNS.
- SOLID/DRY per global rules: constructor injection, readonly DTOs, enums, thin commands/controllers. Logic goes to services (`app/Runs`, `app/Evaluation`, `app/Services`, ...).
- Real model calls always go through `App\Llm\LimitedChatCaller` (rate limits), never a client directly.

## Gotchas

- **Restart the worker after code or config changes**: `make restart` (or `docker compose restart worker`). The queue worker is a long-running process and keeps old code/config.
- **Schema change = two steps**: edit `database/schema.sql` and add `database/patches/YYYY-MM-DD-<name>.sql` with `ALTER TABLE`; apply the patch to the local DB: `docker compose run --rm --no-deps -T app sh -c 'sqlite3 database/database.sqlite < database/patches/<file>.sql'`.
- **`.env*` files are blocked for the agent** (read and write, including `.env.example` and `git diff` on them). Give the user exact lines / a `! <command>` to run instead.
- Changing models in `config/bench.php`: verify the ID live first (`bench:models:ping --model=provider:id`), then `make sync`. Researched IDs are often wrong (Groq returned 404 for them).
- Tests: never name a helper `run()` (final in PHPUnit). `expectsOutputToContain` consumes one output line per expectation; for one table row use a single expectation.
- Heredoc-heavy Bash commands may be denied by the permission classifier; create files with the Write tool.
- Git: branches `ft-*` / `im-*` from fresh `main`, one PR per stage. Commit author for this repo is set locally (`tutsan8@ukr.net`); do not change it. Never commit without the user's explicit OK.

## Live model status (2026-11-28)

Working: `gemini-3.5-flash-lite`, `gemma-4-26b-a4b-it` (emits `<thought>` blocks), Groq `openai/gpt-oss-120b`, `openai/gpt-oss-20b`, `qwen/qwen3.8-27b`, OpenRouter `baidu/ernie-5.5-flash-preview:free`, `nvidia/nemotron-3-ultra-550b-a55b:free`, Cloudflare `@cf/meta/llama-3.3-70b-instruct-fp8-fast`.
Flaky: `gemini-3.8-flash`, `gemma-4-31b-it` (HTTP 503 high demand). Avoid `openrouter/free` (random model per request) and reasoning models with small `max_tokens` (empty replies).
Default LLM judge: not chosen yet - pick by agreement with human ratings on a run page.
