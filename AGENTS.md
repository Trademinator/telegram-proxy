# Trademinator Telegram Proxy

Read docs/REQUIREMENTS.md and docs/ARCHITECTURE.md before implementation.

- This is the public-source proprietary Proxy application: Laravel 13, PHP 8.5.
- Keep Client and Server development in their own repositories.
- Preserve opaque payloads and immediate delivery or explicit error. No command queues, retries, replay, backlog, text caches or offline snapshots.
- Client daemon owns command interpretation, permissions, TOTP and all financial policies. Telegram ⊂ WebUI ⊂ Text UI.
- Preserve Telegram-native IDs and bot/chat/user/instance scope.
- Protocol version is mandatory; Client software version optional. Negotiate protocols only.
- Never persist or log payloads, secrets, TOTP or real account fixtures.
- Do not create public admin, registration, webhook or socket endpoints before their authentication milestone.
- Run composer check and npm run build. For infrastructure changes run tools/integration.sh against disposable services.
- Keep dependency lockfiles and milestone/validation notes current.
- No production deployment is implied by T0.
