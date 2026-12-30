# Proxy architecture

The Proxy is a separate public-source Laravel 13/PHP 8.5 application. The public,
framework-free protocol dependency is pinned to completed P5 commit 38ad869.
Its installed specifications are authoritative for wire formats; do not copy
or reimplement them. ProtocolGateway delegates bootstrap selection directly to
that package. It exposes no network endpoint and grants no authentication.

The intended transport is HTTPS/WSS with ReactPHP and Ratchet RFC6455.
Single-host internal communication defaults to a Unix socket; TCP is an
alternative for a later transport milestone. Multiple workers and HTTP/3 remain
deferred. T0 installs dependencies; it does not run a forwarding daemon.

MariaDB stores durable registrations and permitted metadata/file references.
Redis stores transient state and isolated native PHP Telegram sessions through
StatelessSession. Session scope is bot plus Telegram user, with Client-committed
opaque context and a 30-day inactivity lifetime. Locking, isolation and lifecycle
must be implemented before enabling that adapter. T0 only configures those
requirements. Dashboard Laravel sessions have their own 120-minute lifetime.

The Client remains authoritative for commands, permissions, TOTP, exchange rules
and financial operations. Telegram is optional and the least powerful frontend:
Telegram ⊂ WebUI ⊂ Text UI. Server announcements are retrieved by each Client;
that path cannot authorize a Proxy backlog.

Delivery must be immediate or fail explicitly. There are no jobs, failed-jobs,
batch, text-cache or database-session tables, queue workers or retry middleware.
Only the framework synchronous driver is configured; transport code must never
dispatch jobs. Reconnection must not replay messages.

T0 exposes a stateless landing page and /up liveness only. Health is not readiness.
proxy:check --connections verifies MariaDB and a random expiring Redis round trip,
never contacts Telegram and never prints connection exception details. Admin auth,
registration, pairing, webhooks, socket listeners and transport await later milestones.

## T1 storage foundation

See STORAGE.md for durable schemas, dedicated Redis ownership leases,
allowlisted operational settings and scheduled retention. These internal services
do not enable authentication or forwarding. Native sessions remain disabled.

## T2 WebSocket transport

Run PHP_BIN=php8.5 bash tools/integration.sh as a non-root user. The harness
requires Python 3.9+, OpenSSL, pcntl and POSIX in addition to T1 prerequisites.
It launches artisan proxy:socket DIRECTORY in the testing environment only.
The private directory contains disposable server.pem and server.key for TLS,
plus bridge.key (64 lowercase hex characters). The command prints ephemeral
loopback and IPC addresses. Never expose the simulation through a reverse proxy.
T3 verifies each simulated instance against disposable MariaDB registrations.

The ReactPHP process accepts WSS /ws/ with Ratchet RFC6455 framing. A P2
authenticate request precedes ownership and P1 negotiation. Only negotiated
text envelopes matching the owner may pass. The hub forwards original bytes.
A second claimant waits for a matching Pong from the owner for up to five
seconds. A third claimant gets a conflict. A disconnected or timed-out owner
releases its lease before the candidate attempts a fresh atomic acquisition.
A foreign Redis lease is never stolen. Lease checks precede each transfer.
Heartbeats default to 30 seconds with three misses. SIGINT/SIGTERM stop
admission, release ownership, and allow 200 ms for close frames to drain.
After an abrupt crash leases expire after three heartbeat intervals plus 10s.

The local application bridge accepts one authenticated full-duplex stream.
Unix sockets default to DIRECTORY/bridge.sock. The optional --tcp flag selects
loopback TCP for trusted local tests only. Each record starts with a four-byte
unsigned big-endian length. Send the bridge key first and expect ready.
Subsequent records carry one P1 envelope. Unavailable destinations return
unavailable INSTANCE_ID MESSAGE_ID. A successful stream write makes no claim
of delivery. Missing bridge access closes the sending WebSocket with 1013.
Backpressure blocks additional writes and closes overloaded links. No retries,
payload persistence, queues or reconnect replay are provided.

Limits load at startup. Restart after changing settings. Defaults include
128 connections, 10 seconds for initial handshake, 8 KiB HTTP headers, 128
fragments per message, and T1 protocol byte ceilings. Redis checks use the
existing synchronous connection with bounded timeouts. Measure event-loop
latency under load before production sizing or multi-worker decisions.

## T3 instance control

POST /api/v1/control accepts one shared P2 JSON request over HTTPS without
query parameters. Use register or authenticate with the Client-generated
secret in the body. Authentication proves that request only. No session is
issued. For rotate_credentials and revoke_instance the Client must obtain
explicit local administrator authorization and send the current secret in
the Authorization header using the Bearer scheme. The Proxy can verify
possession only. Only rotation supplies new_secret. A matching current and
replacement secret fails. WSS uses the same credentials in P2 authenticate.

Success returns 200. Correlated P2 failures use 401 for absent or invalid
authority, 409 for duplicate registration, 422 for unchanged credentials and
503 for storage errors. Invalid transport or controls return empty 400 or 413.
Settings outage before parsing returns empty 503. Never automatically resend
an uncertain operation. A lost secret requires a fresh ID and fresh pairings.

A unique insert reserves each ID permanently. A conditional generation update
and security event commit together. Rotation preserves pairings. Revocation
marks pairings revoked in the same transaction. Future code and session
consumers must check active registration and invalidate stale authority.
WSS checks generation at claim, on each transfer and heartbeat. Idle stale
sockets close on the next check. Already transmitted data cannot be recalled.

Keep the daemon test-only. Hashing and MariaDB checks are synchronous and need
load testing before public service. At rollout enforce TLS, forward Authorization,
disable debug, request/header logging and tracing, and bound request sizes at
ingress before PHP parses JSON. Never use the disposable test hash cost in service.
