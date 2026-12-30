# Permanent requirements

Baseline: the Telegram Proxy planning discussion concluded on 2026-12-30.
This is a consolidated implementation reference, not a verbatim transcript.
Later explicit decisions supersede earlier proposals. Application requirements are carried forward from the completed public protocol
package at P5 commit 38ad869. T0 implements foundation only.

## Non-negotiable boundaries

1. This public MIT package has PHP 8.3+ compatibility and no third-party runtime
   dependencies. The public-source proprietary Proxy has its own repository/releases.
2. The Proxy transports opaque payloads and understands transport metadata only.
   It never implements financial or command semantics.
3. Client daemon authority and the Telegram ⊂ WebUI ⊂ Text UI hierarchy remain
   intact. All permissions, TOTP and trading checks stay in the Client.
4. Deliver immediately or return an error. No Proxy command queues, offline
   snapshots, retained payloads, automatic message retry, replay or backlog.
5. Preserve Telegram-native identifiers and their required context; do not
   pretend a Telegram message ID is globally unique across all chats/bots.
6. Protocol version is mandatory. Client software version is optional. Version
   negotiation is about protocol compatibility, not feature permissions.
7. No secrets, real message bodies or TOTP values in repository fixtures/logs.
8. Client and Server implementation remains in the corresponding projects.

## TP1–TP19 index

| Decision | Recorded requirement / boundary |
| --- | --- |
| TP1 — Scope | Trademinator Telegram integration. No general-purpose multi-product gateway is part of P0. |
| TP2 — Hosting | `telegram.trademinator.com` and `/api/v1/`, `/ws/`, `/webhook/` were planning targets; deployment/routes are not package contracts or provisioned by P0. |
| TP3 — Telegram adapter | Use `irazasyed/telegram-bot-sdk` in the Proxy, not in the framework-free package. This supersedes the earlier direct-API proposal. |
| TP4 — Sessions | `okayinc/stateless-session`, native PHP sessions and Redis handler; dedicated namespace, locking and persistence. Session identity is scoped by Telegram user and bot. Client-committed context supports recovery. |
| TP5 — Availability | Telegram access is free, with no additional credits/accounts required for this frontend. Existing Client policies still govern access and actions. |
| TP6 — Authentication | HTTPS/WSS, random 256-bit instance secret stored hashed in MariaDB, and Telegram webhook secret. Use established implementations; no custom cryptography. TOTP and command permission checks remain Client-side. This supersedes the earlier asymmetric challenge-response proposal. |
| TP7 — Connection ownership | One active connection per instance. Option C: ping the existing connection; accept a replacement only if it fails to respond within five seconds, otherwise reject the newcomer. Offline notifications default on and are configurable per instance. |
| TP8 — Connection health | Heartbeat/reconnect handling is transport-only. The recorded baseline is a 30-second heartbeat, three missed heartbeats and exponential reconnect backoff with jitter from 1 to 60 seconds. Operational limits are configurable under TP13. Reconnection cannot replay payloads. |
| TP9 — Payload handling | Transport opaque data without understanding trading or command meaning. Never persist, log or queue sensitive payloads/TOTP. Preserve Telegram-native message IDs. |
| TP10 — Storage split | MariaDB for durable registrations and permitted message/file references; Redis for transient state. Sensitive arguments stay volatile. Storage must not become an offline command queue. |
| TP11 — Cache/session policy | File references in MariaDB only; no text cache or offline snapshots. Redis sessions last 30 days; paired registrations persist indefinitely. |
| TP12 — Retention | Completed metadata 30 days, security audit metadata 90 days, delivery diagnostics 7 days; temporary uploads removed after delivery. These are metadata retention limits, not permission to retain command bodies. Failed/abandoned uploads need bounded cleanup in the Proxy implementation. |
| TP13 — Administration | Admin-only dashboard, no observer role. All operational limits configurable. |
| TP14 — Telegram limits | Paid broadcasts disabled. No IP-based registration/session limits. Upload limits adjustable beyond 20 MiB within the actual Telegram transport capabilities. |
| TP15 — Compatibility | Protocol-version negotiation only; older protocols remain supported until explicitly retired. Mandatory protocol version; optional Client software version, following the final TP15.9 decision. |
| TP16 — Internal transport | Prefer Unix sockets on one server; internal TCP alternative. Multiple WebSocket workers deferred until benchmarks justify them. |
| TP17 — Optional frontend | Telegram is optional; Client operation is independent. Immediate delivery or error, no Proxy queues, retained payloads, retries, replay or backlog. |
| TP18 — Repositories/licensing | Public MIT `trademinator/telegram-protocol`; public-source proprietary `trademinator/telegram-proxy`; independent releases. StatelessSession dual GPL/MIT licensing was proposed and must be checked before Proxy dependency integration. No secrets committed. |
| TP19 — Announcements | Server → Client → frontends, free-form English Markdown/Unicode, severity 0–7 as syslog, targeted recipients, offline retrieval from Server, mandatory display, one-way with no acknowledgements or revision negotiation. Exactly six fields: `id`, `severity`, `body`, `time`, `recipients`, `status`. Each Client handles its own retrieval/display. Informational only. |

## Announcement severity vocabulary

| Value | Syslog severity |
| --- | --- |
| 0 | Emergency |
| 1 | Alert |
| 2 | Critical |
| 3 | Error |
| 4 | Warning |
| 5 | Notice |
| 6 | Informational |
| 7 | Debug |

Severity determines frontend presentation. Announcements have no separate
type/category field and cannot be blocked. Status and recipient encodings,
timestamp serialization and validation belong to later contract work; this
document does not invent their wire representation.

The Client's previously agreed handling of `/pause` remains Client-owned.
It does not authorize a Proxy-side pause queue or command-specific exception
to opaque transport.

## TP4/TP6 details carried forward for P2

The Client generates the random 256-bit instance secret and protects it locally;
the Proxy stores only a secure hash. The same credentials authenticate HTTPS/WSS.
Open registration cannot overwrite an existing registration. Authenticated local
administrator rotation invalidates the old secret while preserving pairings;
revocation removes access. Losing the secret requires re-registration/re-pairing.

The Client generates/displays a single-use pairing code valid for ten minutes.
The Telegram user sends `/pair CODE`; the verified Telegram identity is forwarded
to the Client. The WebUI administrator explicitly approves and assigns permissions,
then the Client confirms pairing. Multiple users/instances and WebUI revocation
are supported. Session IDs are lookup mechanisms, never proof of identity.
Session continuity cannot extend authentication/TOTP validity, restore
confirmations, circumvent revocation, replay operations or override authorization.

P2 defines structures only in `CONTROL-V1.md`; application implementation enforces
these requirements. Credentials/codes are never logged or retained as text.

## TP4/TP11/TP12 details carried forward for P4

The Client controls file cacheability, opaque ETag, expiration and authorization
scope/version. Telegram file_id reuse requires fresh online Client authorization
and isolation by instance, bot, user, chat, opaque scope/version, ETag and format.
Expired/rejected references require fresh upload for a currently authorized offer.
No authorization denial may be turned into permission to upload. Cache only
file references in MariaDB; never text, bytes or offline snapshots. Redis session
expiry is 30 days of inactivity; paired registrations remain indefinite.

Session context is Client-committed and opaque. Replacement, invalidation,
restoration and clearing cannot revive confirmations, credentials or permission.
`SESSION-V1.md` and `FILES-V1.md` specify the P4 transport representations;
applications retain all state, authentication, authorization and cleanup duties.

## T0 repository visibility amendment — 2026-12-30

The owner explicitly chose to keep Trademinator/telegram-proxy public for
transparency. This supersedes the earlier TP18 private repository requirement.
Public visibility does not itself change the application or dependency licences.
