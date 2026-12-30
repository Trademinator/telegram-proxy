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

Implemented: MariaDB registration/pairing and scoped reference schemas,
fixed metadata events, isolated Redis ownership leases, validated persistent
settings and bounded scheduled retention cleanup. No command-body retention.

Acceptance:
- Case-sensitive instance IDs and scoped uniqueness; native IDs remain strings.
- Settings persist, reject unknown/invalid values and enforce retention ceilings.
- Atomic leases expire; stale owners cannot refresh or release a replacement.
- Reference expiry, 30/90/7-day retention and bounded batches are tested.
- Registrations and pairings survive routine retention cleanup.
- Migrations roll back/reapply on real disposable MariaDB; Redis is isolated.
- No new public routes, authentication claims or Client/Server changes.

See STORAGE.md and VALIDATION.md. Later authentication, pairing, transport,
sessions/files and administration follow their agreed milestones; this storage
foundation does not renumber or implement those workflows.

## T2 — ReactPHP WebSocket daemon

Implemented single-worker WSS, Unix socket IPC with loopback TCP option,
bounded handshakes and framing, Redis ownership, duplicate probes, heartbeat
and signal cleanup. Concurrent simulated Clients exchange opaque envelopes.
See ARCHITECTURE.md for test-only access and wire details.

T3 owns registration and authentication, including Laravel credential hashing,
rotation and revocation. No public listener or real registrations in T2.

## T3 — Instance registration and authentication

Implemented HTTPS P2 controls and shared per-instance WSS verification.
Duplicate IDs remain reserved. Credential changes invalidate obsolete owners
and pending claims. Rotation preserves pairings and revocation disables them.
Client administrator approval remains Client-owned. Pairing workflows, Telegram
webhooks and public listener deployment remain outside this milestone.

## T3 audit follow-up

The simulation now uses the shared post-login decoder, strict delivery
correlation and timed, deduplicated requests. The registration rate limit
requires the new MariaDB migration. Production rollout, webhook intake,
pairing, sessions and file transfer remain separate milestones.

## T4 — Telegram Bot SDK and webhook

Offline scope covers HTTPS intake, secret validation, native Telegram context,
age checks, bot-scoped duplicate suppression, explicit unavailability and
operator-only registration. The live test awaits the dedicated HTTPS site.
Pairing, Client routing and production rollout are separate steps.
