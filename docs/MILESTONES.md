# Milestones

## T0 — Telegram Proxy foundation

Scope: Laravel 13/PHP 8.5, MariaDB and Redis configuration, locked Telegram SDK,
ReactPHP, Ratchet RFC6455, StatelessSession and shared protocol dependencies;
Bootstrap/Blade foundation, environment templates, startup checks, tests and
permanent architecture documentation.

Acceptance:
- Application and public liveness/landing routes boot without Telegram credentials.
- Dependencies resolve together; shared protocol consumes completed P5.
- Migrations execute and roll back on disposable MariaDB.
- Redis connectivity and short-lived write/read/delete succeed.
- Tests require no production credentials; failure output excludes secrets.
- No Proxy forwarding or Client/Server changes are introduced.

See VALIDATION.md for actual checks and DEPENDENCIES.md for the unresolved
StatelessSession licensing declaration. The user explicitly approved public source publication on 2026-12-30.

## T1 — Persistent storage and configuration

Next agreed milestone: MariaDB durable metadata, Redis state and centralized
operational settings within TP1–TP19 boundaries. No command-body retention.
Later authentication, pairing, transport, sessions/files and administration work
must follow its agreed scope; this foundation does not renumber or invent it.
