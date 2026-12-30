# Dependencies and release gates

- Laravel 13 / PHP 8.5, Telegram SDK irazasyed/telegram-bot-sdk, ReactPHP
  event-loop/socket/http and Ratchet RFC6455 are resolved together in composer.lock.
- trademinator/telegram-protocol uses its public VCS repository with a dev-main constraint; composer.lock
  pins commit 0a684b767350c7badf4f7f1414cff49d6c8447ef after the P5 audit. No 1.0.0 release or Packagist publication is claimed.
  Switch to a tagged stable version when that release is explicitly approved.
- okayinc/stateless-session 0.0.10 declares GPL-3.0-or-later in both its package
  metadata and shipped licence. The proposed MIT/GPL dual licence is not present.
  Local evaluation does not establish proprietary distribution permission.
  Confirm permission or publish the intended upstream licence before distribution;
  do not silently relabel, fork or alter that dependency's licence here.
- The application is proprietary; dependency licences remain their own.
  THIRD_PARTY_NOTICES.md preserves the Laravel skeleton's MIT attribution.
- Bootstrap is installed locally through npm, without a CDN. Both lockfiles are
  committed. npm scripts install no credentials and the T0 page makes no external calls.

All Telegram credentials remain empty in templates. Installing the SDK does not
register a webhook or send messages. StatelessSession is installed but not started
during Laravel bootstrap; its global native session state requires an isolated,
locked adapter before use in a persistent event loop.
