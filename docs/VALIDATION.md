# T1 validation — 2026-12-30

Implemented with PHP 8.5.13. No dependency or lockfile changes.

| Check | Result |
| --- | --- |
| Composer strict validation / optimized PSR-4 / Pint | PASS |
| Unit and feature tests | PASS, 15 tests / 77 assertions |
| MariaDB/Redis integration tests | PASS, 4 tests / 27 assertions |
| Disposable MariaDB migrations, rollback and reapply | PASS |
| Case-sensitive IDs, duplicate registration/pairing rejection, cascades | PASS |
| Native 64-bit decimal identifiers | PASS, strings preserved |
| Persistent settings / cross-process read / invalid inputs | PASS |
| Reference expiry and 30/90/7-day boundaries / bounded batches | PASS |
| Registration and pairing retention | PASS, not removed by cleanup |
| Redis NX ownership / expiry / stale-owner refresh and release | PASS |
| Redis failure | PASS, sanitized explicit error without fallback |
| Cached config and no leftover Redis lease keys | PASS |
| npm production build | PASS |
| New public endpoints | None |

The integration script starts only disposable Unix-socket services, verifies
settings in a separate PHP process and stops its own processes. It does not
migrate or restart production services. The integration suite requires the
script's explicit disposable-environment marker and database/socket checks.

Native sessions, authentication, pairing workflows, file transfer, temporary
upload cleanup and live Telegram delivery remain later milestones. No Client
or Server source changed. GitHub CI status is reported separately.

# T0 validation — 2026-12-30

Implemented and checked under PHP 8.5.13.

| Check | Result |
| --- | --- |
| Dependency resolution | PASS; Laravel 13.50.0, Telegram SDK 3.16.0, StatelessSession 0.0.10, protocol P5 38ad869 |
| Composer strict validation and optimized PSR-4 autoload | PASS |
| Laravel Pint | PASS, 28 PHP files |
| PHPUnit | PASS, 9 tests / 38 assertions |
| Stateless landing page and /up | PASS; no external credentials, database or Redis required |
| Bootstrap protocol negotiation | PASS; supported version selection, unsupported version and feature-field rejection |
| Startup checks and sanitized failures | PASS; offline by default; explicit infrastructure checks |
| MariaDB | PASS; disposable Unix-socket instance, migration/rollback/reapply |
| Redis | PASS; disposable Unix-socket instance, expiring write/read/delete, no leftover probe keys |
| Cached configuration | PASS; no inherited durable queue connections |
| Redis unavailable | PASS; readiness returns nonzero and redis: failed |
| Frontend | PASS; npm install --ignore-scripts and Vite production build |
| Dependency advisories at install time | Composer and npm reported none |

CI repeats Composer/PHPUnit, frontend build and disposable MariaDB/Redis checks
on PHP 8.5. GitHub execution status is reported separately from these local results.

No production services, Client code, Server code, bots, webhook settings, trading
policies or upstream protocol files were changed. T0 does not test live Telegram
delivery; forwarding/authentication/session adapters remain later work.

The owner chose a public repository for transparency during T0. StatelessSession
upstream still declares GPL-3.0-or-later; the intended dual licence is not claimed.

## T2

PHP 8.5 Composer checks passed with 15 tests and 77 assertions. Vite build
passed. Disposable integration passed with 4 tests and 27 assertions plus
the Python socket suite. Real TLS simulations covered two concurrent
case-distinct instances, both IPC modes, byte preservation, offline failure,
bad credentials, unsupported protocol, matching Pong, five-second takeover,
heartbeat expiry, excessive fragmentation, wrong instance, lost lease,
normal close, signal shutdown and cleanup. No live bot or public endpoint.

## T3 — 2026-12-30

PHP 8.5 Composer check passed (17 tests, 149 assertions), as did npm run build.
Disposable MariaDB and Redis passed (4 PHPUnit tests, 27 assertions).
The Python harness submitted HTTPS-shaped requests through the Laravel kernel
via stdin, including concurrent registration and rotation with exactly one
winner each. Real loopback TLS WebSockets rejected cross-instance secrets,
a stale pending claimant and obsolete owners in both traffic directions.
Unix and TCP bridge, duplicate probes, heartbeat and lease cleanup passed.
No live HTTPS ingress, real secrets, production deployment or Client changes.

## Protocol audit follow-up — 2026-12-30

The local PHP 8.5.13 simulation passed 22 unit and feature tests with 212
assertions, plus 4 integration tests with 27 assertions. Disposable MariaDB
migration, rollback and reapplication, Redis duplicate suppression, concurrent
registration and rotation, WSS reconnects, stale input, wrong direction, reply
isolation and both Unix and loopback TCP bridges passed. The protocol lock
references 0a684b7. CI verifies installation against the committed lockfile.
No production services, Telegram messages or Client credentials were used.

## T4 — Offline validation

Run composer check, npm run build and bash tools/integration.sh. Feature
tests exercise the Laravel endpoint with synthetic requests and inspect
the SDK installation request using a mock transport. The disposable Redis
test checks scope, duplicate suppression, expiry and cleanup. GitHub Actions
records results for each revision. These tests do not register a webhook,
verify public TLS or demonstrate Telegram delivery.
