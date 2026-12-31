# MyFamily Health – Backend API

Laravel 12 REST API for the MyFamily Health family medical records system. Version 1.0.

Repository: <https://github.com/najibyusof/medical-backend>

## Requirements

- PHP 8.3 or newer with `pdo_mysql`, `mbstring`, `openssl`, `xml`, `curl`, `fileinfo`, `gd`
- Composer 2
- MySQL 8

## Setup

```bash
composer install
cp .env.example .env
php artisan key:generate
```

Create the databases:

```sql
CREATE DATABASE myfamily_health CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE myfamily_health_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Edit `.env`:

| Key | Local example | Notes |
|---|---|---|
| `APP_URL` | `http://127.0.0.1:8077` | API base URL |
| `APP_DEBUG` | `true` locally, `false` in production | |
| `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` | `myfamily_health` and your MySQL user | |
| `WEB_ALLOWED_ORIGINS` | `http://127.0.0.1:8080,http://127.0.0.1:8081` | Browser origins allowed by CORS |
| `WEB_APP_URL` | `http://127.0.0.1:8080` | Used in email links |
| `QUEUE_CONNECTION` | `sync` locally, `database` in production | |
| `DOCUMENTS_DISK` | `local` | Private document storage (`s3` supported) |
| `AI_PROVIDER` | `template` | Default structured AI provider: `template`, `fake`, `openai`, `anthropic`, `gemini`, `ollama` |
| `AI_ALLOW_EXTERNAL_PROVIDERS` | `false` | Must be `true` **and** provider listed in `AI_APPROVED_EXTERNAL_PROVIDERS` before any medical data leaves the server |
| `AI_APPROVED_EXTERNAL_PROVIDERS` | empty | Comma-separated approved external provider keys (for example `openai`) |
| `AI_CLASSIFY_PROVIDER`, `AI_EXTRACT_PROVIDER`, `AI_SUMMARY_PROVIDER` | empty | Optional per-task provider overrides |
| `AI_OCR_DRIVER` | `null` | `null`, `command` (local Tesseract), `http` (external, privacy-gated) or `fake` (tests) |
| `AI_PDFTOTEXT_BINARY`, `AI_PDFTOPPM_BINARY` | `pdftotext`, `pdftoppm` | Local PDF text extraction and scanned-page rendering |

See `.env.example` and `config/ai.php` for model tiers, limits, cache and pricing-related options.

Then:

```bash
php artisan migrate --seed --force
php artisan openapi:generate
php artisan serve --host=127.0.0.1 --port=8077
```

- `php artisan migrate --seed` loads reference data only (roles and permissions, system settings, document categories, lab catalog, clinical reference ranges). No user account is seeded.
- Create the first user with `POST /api/v1/auth/register` or the web app registration page.

### Local preview data

For preview only, seed fictitious accounts and a demo family:

```bash
php artisan db:seed --class=DemoSeeder
```

| Email | Password | Role |
|---|---|---|
| `owner@demo.test` | `DemoPass123!` | Family owner (implicit admin) |
| `editor@demo.test` | `DemoPass123!` | Family member, editor on both demo patients |
| `viewer@demo.test` | `DemoPass123!` | Family member, viewer on one demo patient |
| `admin@demo.test` | `DemoPass123!` | Platform admin |

`DemoSeeder` is not called by `DatabaseSeeder`. Outside `local` or `testing`, `php artisan db:seed --class=DemoSeeder` prints the guard error and exits with code 1 before Laravel asks the production confirmation prompt; direct calls to `run()` throw. It is idempotent and prints the accounts at the end of the run. All data is fictitious; do not use it with real patient information.

## API

- Base path: `/api/v1`. Health check: `/up`.
- OpenAPI file: `public/openapi.yaml` (generated, 123 paths), served at `/openapi.yaml`. Regenerate it with `php artisan openapi:generate` after route or validation changes.
- Auth: Bearer token from `POST /api/v1/auth/login` (Laravel Sanctum). Tokens expire after `SANCTUM_TOKEN_EXPIRATION_MINUTES`.
- Every request is authorized on the server: family isolation, patient roles (`admin`, `editor`, `viewer`), family owner implicit admin, permissions for admin operations.

## Tests

`phpunit.xml` uses MySQL database `myfamily_health_test` with user `root` and an empty password. Adjust it to your MySQL account.

```bash
vendor/bin/pest
```

Result at last run (31 Dec 2026): 94 passed, 1317 assertions. The suite covers auth, families and invitations, patient access, all clinical record types, medications, appointments, documents, labs, vitals, timeline and doctor summary, AI extraction verification and summaries, sync (bootstrap, incremental changes, revoked and re-granted patients) and audit logs. `DocumentProcessingTest` also covers local PDF text detection, selective OCR, classification/tier routing, full-module verification, traceability, caching/duplicates, limits/retry, privacy gating and usage dashboards.

## Artisan commands

| Command | Purpose |
|---|---|
| `php artisan openapi:generate` | Write `public/openapi.yaml` from routes and validation rules |
| `php artisan appointments:notify --days=2` | Create reminders for upcoming appointments (scheduled daily at 08:00) |
| `php artisan timeline:rebuild {patient?}` | Rebuild timeline events for one patient or all |
| `php artisan schedule:work` / cron `schedule:run` | Run scheduled tasks |
| `php artisan queue:work database` | Process queued jobs (production) |

## Key directories

| Path | Content |
|---|---|
| `app/Models` | Eloquent models; public IDs are ULIDs |
| `app/Services` | Clinical record service, medications, document processing (`DocumentProcessingService`), extraction verification (`ExtractionVerificationService`), AI usage (`AiUsageService`), sync, timeline, summaries |
| `app/Http/Controllers/Api` | REST controllers |
| `app/Http/Requests` | Validation |
| `app/Policies` | Patient, family and record authorization |
| `app/Contracts` / `app/Services/AI` | Replaceable OCR (`OcrProvider`) and LLM (`LlmProvider`) contracts and drivers |
| `config/ai.php`, `config/sync.php`, `config/documents.php`, `config/cors.php` | Feature settings |
| `database/migrations`, `database/seeders` | Schema and reference data |
| `tests/Feature`, `tests/Unit` | Pest test suite |

## Deployment

Do not expose `storage/`, `.env` or `vendor/`. The web server document root must be `public/`.

For production: set `APP_ENV=production`, `APP_DEBUG=false`, use HTTPS and strong database/Sanctum settings, run `php artisan migrate --force`, run a queue worker (`php artisan queue:work database`) and the scheduler (`php artisan schedule:run` every minute or `php artisan schedule:work`), and back up the database and private document storage. Keep `.env`, keys and uploaded documents out of version control.

## Repository hygiene

`.gitignore` excludes `.env` and other `.env.*` files (except `.env.example`), SQLite databases, uploaded documents under `storage/`, logs, `vendor/`, `node_modules/`, build output and editor/OS files. Never commit real credentials, API keys or patient data.

## Verification notes

- Backend test suite (94 tests, 1317 assertions) and local live API smoke test passed.
- External OCR/structured AI providers (OpenAI, Anthropic, Gemini, Ollama, HTTP OCR, Tesseract command OCR), SMTP email, queue worker and scheduler, and cloud deployment are implemented or documented but **not tested** against live services here. Scanned PDF rendering needs `pdftoppm`; tests use selectable PDFs and the fake OCR provider.
