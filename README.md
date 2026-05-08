# GhostWriter

Symfony 7 and Doctrine: articles with AI-assisted SEO drafts and social posts (OpenAI, Anthropic, or Ollama). Optional **Redis** (Predis) cache for AI responses.

## Architecture

- **Layered flow:** HTTP controllers stay thin; application logic lives in `AIService` (and related code); persistence uses Doctrine entities and repositories.
- **Dependency injection:** Symfony autowiring and constructor injection; secrets and toggles come from environment variables (including Docker overrides).
- **Repository pattern:** `ArticleRepository` centralises data access instead of scattering queries in controllers.
- **ORM and migrations:** Attribute-mapped entities and Doctrine migrations for reproducible schema changes.
- **Forms and mapping:** `ArticleType` uses a `CallbackTransformer` so the domain holds structured `socialPosts` data while the UI edits JSON text.
- **Optional Redis:** If `REDIS_URL` is unset or connection fails, AI still runs without a cache (graceful degradation).
- **AI provider selection:** `AI_PROVIDER=auto` tries backends in order when credentials allow (strategy / chain-style behaviour).
- **Environment-driven config:** Model names, dry-run mode, and provider URLs are externalised; Compose wires internal service hostnames.
- **Single-purpose controller:** The about page uses an invokable controller for a read-only route.
- **Web defaults:** Symfony forms with CSRF, server-side validation, and business rules (for example metadata editability on create vs edit, and human-review flags) enforced in controllers and forms.

## Requirements

- PHP 8.3+, Composer 2, and the `intl`, `pdo_sqlite`, and `zip` extensions (or the stack defined in `docker/php/Dockerfile`).
- Optional: Docker and Docker Compose v2.

## Local development (without Docker)

```bash
composer install
cp .env.example .env   # or keep the bundled .env and adjust variables
mkdir -p var
php bin/console doctrine:migrations:migrate --no-interaction
symfony server:start
# or: php -S localhost:8000 -t public
```

To enable AI response caching with Redis locally, set in `.env` or `.env.local`:

```env
REDIS_URL=redis://127.0.0.1:6379
```

If `REDIS_URL` is empty, the app runs without Redis (no AI cache).

## Docker (PHP-FPM, Nginx, Redis)

`docker-compose.yml` runs **PHP 8.3**, **Nginx** (app at **http://localhost:8080**), **Redis 7**, and sets `REDIS_URL` and `DATABASE_URL` for SQLite under the project tree.

```bash
composer install
mkdir -p var
docker compose build
docker compose up -d
docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction
```

Open [http://localhost:8080](http://localhost:8080). Redis is published on host port **6379** (handy for debugging; do not expose it in production).

**Ollama from the PHP container:** Compose sets `OLLAMA_BASE_URL=http://host.docker.internal:11434` so PHP can reach Ollama on the host (Linux needs `extra_hosts: host.docker.internal:host-gateway`, which is already included).

## Environment variables

Copy `.env.example` to `.env` and set at least `APP_SECRET`. OpenAI and Anthropic keys are optional if you use `AI_DRY_RUN=1` or Ollama only. In-app product behaviour is summarised at `/acerca`.

## Local checks

```bash
composer validate --no-check-publish
php bin/console lint:yaml config --parse-tags
php bin/console lint:container
php bin/console lint:twig templates
```

## License

See `composer.json` (`license` field).
