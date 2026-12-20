# Changelog

All notable changes to the **Deck Bot API** (`deckbot`) app are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow
the app version in [`appinfo/info.xml`](appinfo/info.xml).

## [0.2.1] — 2026-12-21

### Added

- Admin settings page: a read-only **Linked accounts** table — every account that filled the
  "X (formerly Twitter)" profile field, with avatar, display name, email and Bale id. Values
  the bot cannot use (not 2–15 digits, duplicated across accounts) are marked, disabled
  accounts are flagged (`lib/Controller/AdminApiController.php::identities`,
  `IdentityService::listLinkedProfiles`).

## [0.2.0] — 2026-12-21

### Added

- **Assignment notifications**: when a card is assigned to a person, the app can call a
  webservice that messages the person on Bale. Deck's `CardUpdatedEvent`/`CardDeletedEvent`
  are diffed against the new `deckbot_assignees` snapshot table, so only *newly* assigned
  people are notified (`lib/Listener/AssignNotifyListener.php`,
  `lib/Service/AssigneeService.php`). The notification never breaks a card save: failures
  are logged and swallowed.
- Reverse identity lookup (`IdentityService::findExternalId`): the Bale id of a Nextcloud
  account, from the admin-managed identities or the profile field.
- Admin settings page: a **setup guide** at the top (enable Deck, link Bale ids, create a
  token, base URL, required headers), the **list of webservices** the app offers, and an
  **"Example requests for developers"** popup with copyable `curl` samples for
  `/ping`, `/me` and `/cards`.
- `composer.json` and this changelog; App Store metadata: `tools` category, `<website>`.

### Fixed

- Admin page: the literal text `null` appeared under the app description when the Deck app
  was enabled (a `null` child passed to `replaceChildren`).

### Changed

- **Repository layout**: the repository root now *is* the Nextcloud app
  (`appinfo/`, `lib/`, `js/`, …) — clone it directly into `custom_apps/deckbot/`.
  Design docs moved from `docs/DeckBotModule/` to `docs/`.

## [0.1.2] — 2026-12-20

### Added

- Webservice URL setting (`notifier_url_template`) on the admin page: the template for the
  bot-side endpoint that sends a message to a Bale user, with `{bale_id}` and `{text}`
  placeholders.

## [0.1.1] — 2026-12-20

### Fixed

- Admin page read undefined field keys; the `{note}` placeholder now works in the
  "not done" comment template; the Runner asks for the note before reporting not done.

## [0.1.0] — 2026-12-19

### Added

- Initial release: token-protected bot API (`/ping`, `/me`, `/cards`, `/cards/{id}`,
  `/cards/{id}/done`, `/cards/{id}/not-done`, `/cards/{id}/reopen`) on top of the Deck app.
- Bot tokens (SHA-256 hash storage, expiry, revoke) managed on the admin settings page.
- Identity mapping: Bale user id → Nextcloud account via the profile field
  "X (formerly Twitter)" or admin-managed identity entries.
- Database tables `deckbot_tokens`, `deckbot_identities`, `deckbot_actions`.
