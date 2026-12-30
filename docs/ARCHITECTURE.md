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
