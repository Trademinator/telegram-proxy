# Trademinator Telegram Proxy

Public-source, proprietary Laravel 13 / PHP 8.5 application. **T1 storage and configuration**.
Shared P0–P5 contracts come from trademinator/telegram-protocol at commit 38ad869.
No Telegram forwarding, pairing or admin login is enabled yet.

## Setup

Requires PHP 8.5, Composer 2, PDO MySQL, phpredis, native sessions, MariaDB,
Redis and Node compatible with the locked Vite version.

```sh
composer install
cp .env.example .env
php artisan key:generate
# Set dedicated development MariaDB/Redis credentials in .env.
php artisan migrate
php artisan proxy:check --connections
npm ci --ignore-scripts
npm run build
php artisan serve --host=127.0.0.1
```

On Andres use php8.5 and invoke Composer with php8.5 /home/dieu/bin/composer.
The /up endpoint is process liveness, not infrastructure readiness. The landing
page is stateless. proxy:check runs offline by default; --connections explicitly
tests configured MariaDB and Redis. It never calls Telegram.

## Validation

```sh
composer check
npm run build
PHP_BIN=php8.5 bash tools/integration.sh
```

Unit/feature tests use in-memory SQLite and mock external checks. The integration
script launches disposable MariaDB and Redis with Unix sockets under a temporary
directory, performs migrations/rollback/reapply and real readiness checks, then
stops only those temporary processes. No root or production credentials are needed.

## Scope and next step

Read docs/REQUIREMENTS.md (TP1–TP19), docs/ARCHITECTURE.md,
docs/DEPENDENCIES.md, docs/VALIDATION.md and docs/MILESTONES.md.
Completed: **T1 — Persistent storage and configuration**. See docs/STORAGE.md.
Next: the authentication/control workflow milestones. Client and Server
integration remains in the respective repositories.
Client and Server development stays in their repositories. The user explicitly chose a public repository for transparency on 2026-12-30. StatelessSession's intended dual licensing remains an explicit release
gate; its current upstream declaration is GPL-3.0-or-later.
