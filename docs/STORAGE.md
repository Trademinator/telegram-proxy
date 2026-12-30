# T1 storage and operational configuration

T1 supplies schema and internal storage services. It adds no public endpoints,
authentication, pairing workflow, native sessions, file delivery or socket daemon.
The installed protocol specifications remain authoritative for wire formats.

## Durable metadata

- proxy_instances reserves case-sensitive instance IDs, a credential hash,
  credential generation, offline-notification preference and revocation timestamp.
  T3 uses Laravel's password hasher and increments the version on rotation or revocation.
  Registration must never overwrite an existing ID.
- proxy_pairings holds approved instance/bot/user pairings with a unique scope.
  Permissions remain Client-owned. Revocation timestamps preserve tombstones.
  Registrations and pairings persist indefinitely.
- proxy_message_references preserves instance/bot/user/chat/message scope.
- proxy_file_references includes instance/bot/user/chat, authorization scope/version,
  ETag, format and metadata. Telegram IDs and content lengths remain decimal strings.
  MariaDB uses binary collation for case-sensitive tokens. Future lookups must
  compare opaque strings exactly, including trailing spaces, and match all fields.
- proxy_security_events and proxy_delivery_diagnostics hold fixed event names and
  timestamps only. MetadataEvents rejects arbitrary text. No generic JSON, body,
  credential, code, TOTP, permissions, context or exception slots exist.
- proxy_settings stores allowlisted integer overrides, without free-form values.

Child references cascade on explicit instance deletion. Routine cleanup never
deletes registrations or pairings. Pending pairings and file-reference insertion/lookup remain later work.
Schema alone does not authorize access or make a file reusable. Every reuse must
require fresh online Client authorization, full scope/metadata matching and
current revocation/expiry checks. Do not persist non-cacheable offers.

## Operational settings

Trusted local operators can run:
```sh
php8.5 artisan proxy:settings
php8.5 artisan proxy:settings heartbeat_seconds 45
php8.5 artisan proxy:settings upload_max_bytes 104857600
```

config/proxy_limits.php defines defaults and ranges. Overrides are read fresh
from MariaDB, including in long-running processes. Storage errors fail explicitly;
defaults never conceal unavailable tables or connections. Writers serialize with
transactions and row locks; the reconnect minimum cannot exceed the maximum.
Protocol constants (five-second connection probe, ten-minute pairing code,
thirty-day session inactivity) are not adjustable. Paid broadcasts and IP-based
limiting are not configurable permissions. Upload capacity can exceed 20 MiB,
subject to actual Telegram transport capability when the adapter is implemented.
A configured limit does not implement transport. Future limits join this registry.

No public settings/admin endpoint is added. Infrastructure credentials remain in
environment/application configuration, never the settings table.

## Global registration budget

The Proxy admits up to 60 valid registration attempts per 60-second window
by default. Adjust registration_attempts_per_minute through proxy:settings
(range 1–60000). All HTTP workers share one locked proxy_registration_budget
row containing only a fixed ID, the window end and a count. The first attempt
starts the window. Each admitted attempt consumes a slot before hashing,
including duplicate IDs. Exhaustion returns HTTP 429 with rate_limited. A
missing or unavailable counter returns 503. Authentication, rotation and
revocation remain independent. No IP address is used or stored.

## Transient Redis state

A dedicated proxy_state connection uses PROXY_REDIS_STATE_DB (default 2),
the deployment REDIS_PREFIX and proxy:leases: namespace. An optional
PROXY_REDIS_STATE_URL can override its connection/database explicitly; it does
not inherit the shared REDIS_URL database path. TransientLeases stores
only bounded ownership tokens with mandatory expiry. Acquisition uses atomic NX;
refresh/release compare ownership atomically so stale owners cannot alter a
replacement. Connection failures are sanitized, with no memory/disk fallback.
This primitive neither implements the five-second connection replacement protocol
nor grants authentication or restores live ownership after a process restart.

Telegram native sessions and pairing-code adapters remain disabled. The existing
locking-enabled thirty-day session configuration remains for its later milestone.
No generic payload setter, Redis list/stream or command queue is provided.

## Retention and operation

proxy:prune deletes one bounded batch per table. Laravel schedules it every minute;
deployment must run artisan schedule:run each minute. Repeated batches drain
accumulated metadata. Registrations and pairings are never pruned. References
expire at the earlier of explicit expiry and thirty-day completed retention.
Security and diagnostic ceilings are ninety and seven days; operators may shorten
them. Boundary timestamps expire inclusively. Consumers must reject expired
references even if physical cleanup is delayed or a batch backlog remains.

T1 creates no temporary uploads. upload_abandon_seconds provides the bound for
the later adapter, which must immediately remove successful uploads and clean up
failed/abandoned ones within that limit.

Storage services suppress underlying exceptions and do not chain SQL bindings
or Redis DSNs. Future network adapters must redact requests, disable query
logging/tracing for sensitive operations and avoid logging full records.
No production migration, scheduler activation or deployment is implied.
