# 06 — Security

This document describes what the `deckbot` app protects, against which attacks, and what the **bot** and the **administrators** have to do on their side. It is the checklist to re-read before the system is opened to real users.

Status of the statements, like in documents 01–05:

| Label | Meaning |
| --- | --- |
| **Verified** | Read in the Nextcloud 30–33 or Deck 1.14–1.17 source code (see [`HANDOFF.md`](HANDOFF.md) §5–6 and `research/`) |
| **In the code** | Implemented in the reference code of [04](04-module-implementation.md) and [05](05-admin-settings-page.md); not yet executed on a server |
| **Assumption** | Believed to be true, to be proven by the smoke tests in [07](07-deployment-and-testing.md) |
| **Obligation** | Something the bot, the Runner or the administrators must do; the module cannot enforce it |

## 1. Assets and trust boundaries

| Asset | Who is allowed to see or change it | Protected by |
| --- | --- | --- |
| Deck cards of a staff member | The staff member themself (according to Deck permissions) | Bot token + Bale ID matching + Deck's own permission checks |
| Done state, comments, labels of a card | Same | Same; every write is done **as the staff member** through Deck's services |
| Bot token (secret) | The bot only | Stored as SHA-256 hash; shown once; never logged |
| Nextcloud accounts of the staff | — | The module never receives a Nextcloud password |
| Session of a logged-in administrator who opens the API URL in a browser | — | The module never clears a session it did not create |

```
  Bale user ──► Bale servers ──► your bot ──(HTTPS, Bearer token + Bale ID)──► deckbot ──(PHP, as the staff member)──► Deck
                 trusted         holds the               ^                     │
                                  master key             │                     └── Deck permission checks stay active
                                                         |
                              everything beyond this line is untrusted input
```

The **bot** is the most sensitive component: whoever can call the API with a valid token can act as **every linked Bale ID**. The module can only check what it receives; it cannot know whether a request really originates from Bale.

## 2. Credentials model

| Item | Value | Status |
| --- | --- | --- |
| Bot token | 40 alphanumeric characters from `OCP\Security\ISecureRandom::generate()` with `CHAR_ALPHANUMERIC` (≈ 238 bits of entropy) | In the code (`TokenService::create`) |
| Storage | Only `SHA-256(token)` in `deckbot_tokens.token_hash` (unique index) plus the last 4 characters in `token_hint` for the admin list | In the code (migration, `TokenService`) |
| Why a plain SHA-256 is enough here | A password needs a slow hash because people choose short ones. A 238-bit random secret cannot be brute-forced offline, and a fast hash keeps verification to one indexed lookup. | Verified (arithmetic) |
| Visibility | Returned exactly once by `POST /ocs/v2.php/apps/deckbot/api/v1/admin/tokens`; never written to a log, never stored in clear text | In the code (`AdminApiController::createToken`) |
| Header | `Authorization: Bearer <token>` | Contract: [02, section 1](02-bot-api.md#1-authentication-and-identification) |
| Transport | HTTPS only | Obligation (server configuration) |

**Obligations for the bot side**

- Keep the token in the bot's configuration **outside any repository**; add the configuration file to `.gitignore` (the Runner's `config.php` too, see 07).
- Never put the token into a URL or query string — reverse proxies and web servers log URLs.
- Do not use a cookie jar when calling the API (see section 4).
- Rotate on suspicion: create a second token → switch the bot → revoke the old one. Tokens are independent, so there is no downtime.
- Optionally create the token with an expiry (`expires_at`); an expired token answers `401 token_expired`.

## 3. Attack: guessing or stealing the token

| Protection | Detail | Status |
| --- | --- | --- |
| Missing header | `401 missing_token` | In the code (`TokenService::verify`) |
| Unknown or revoked token | `401 invalid_token`; every failure is registered with `IThrottler::registerAttempt('deckbot_token', $ip)` | In the code |
| Expired token | `401 token_expired`; also registered as a failed attempt | In the code |
| Brute-force delays | Every bot route carries `#[BruteForceProtection(action: 'deckbot_token')]`: Nextcloud's `BruteForceMiddleware` answers with growing delays for that IP and finally with HTTP 429 | Verified (middleware behaviour), in the code |
| Rate limit | `#[AnonRateLimit(limit: 120, period: 60)]` on every bot route: 120 requests per minute per client IP | Verified (attribute exists since NC 27), in the code |
| Guessing is hopeless anyway | 62^40 ≈ 2^238 possible values | Verified (arithmetic) |

The limits mainly protect the database and the server from being flooded; they are not what makes the token safe.

**Why no HTTP Basic auth:** for unauthenticated requests `lib/base.php` runs `handleLogin()` → `tryBasicAuthLogin()`. An `Authorization: Basic …` header would be tried as a real user login with our token as the password — failed-login records and throttling for a user that does not exist. An unknown `Bearer` token is ignored by `tryTokenLogin()`. **Verified** in the NC 30–33 source (see `research/nc-stable32/lib/base.php`).

## 4. Attack: pretending to be somebody else (identity)

### 4.1 The Bale ID is only as trustworthy as the channel it arrives through

| Channel | Trust | Status |
| --- | --- | --- |
| Long polling (`getUpdates` over TLS to `tapi.bale.ai`) | `from.id` comes from Bale | Verified (`docs/Bale-Api.md`) |
| Webhook (`setWebhook`) | **Not protected.** `setWebhook` has only a `url` parameter (HTTPS, ports 443 or 88) and no secret-token parameter. Anyone who learns the URL can post forged updates with any `from.id`. | Verified (`docs/Bale-Api.md`) |

**Obligations for the bot side**

- Use **long polling** (default, question Q7). `getUpdates` and `setWebhook` exclude each other; never both.
- If a webhook is ever needed: an unguessable path and/or an IP allow-list in front of the endpoint, and reject every update whose chat is not `private`.
- Send `message.from.id` / `callback_query.from.id` — never `chat.id` and never a username.
- Ignore everything that is not a private chat (`message.chat.type !== 'private'`); group and channel ids never match an account (`403 identity_not_linked`).

### 4.2 The profile field is edited by the users themselves

The link lives in the profile field **X (formerly Twitter)**, which each user edits in Settings → Personal info (see [03](03-identity-mapping.md)). A user can therefore enter a **colleague's** Bale ID.

| Effect | Limit |
| --- | --- |
| The user's own Bale account would show the **colleague's** cards and could report them done / not done | The module always acts **as the matched account** (the colleague), so Deck permissions of the *colleague* apply and every write is recorded in the *colleague's* name. The user gains nothing they could not get by logging in as the colleague — which they cannot. |

The damage is limited to "wrong person reports the wrong tasks". The real Bale ID owner keeps working (their ID is not unique any more → `403 identity_ambiguous` once both accounts hold the value — see 4.3).

| Option | Protection | When | Status |
| --- | --- | --- | --- |
| **A. Trust the field** | None; simple | Test phase and small trusted teams — **default in version 1** (question Q6) | In the code |
| B. Approve once | First use of an unknown Bale ID creates a `pending` entry; an administrator approves it in the admin page | Recommended for production (Phase 3) | Schema and code path exist (`identity_pending`); admin UI missing |
| C. Manual mapping only | Administrator enters every Bale ID; the profile field is not used | Teams where users should not manage anything (Phase 3) | Same |

### 4.3 Duplicates, disabled and deleted accounts

| Case | Behaviour | Status |
| --- | --- | --- |
| Two accounts contain the same Bale ID | `403 identity_ambiguous`. The lookup is the app's own `SELECT uid FROM accounts_data WHERE name = ? AND value = ?` because Nextcloud's `IAccountManager::searchUsers()` silently drops duplicates. The affected account ids go to `nextcloud.log` only, never to the caller. | Verified (why), in the code (`IdentityService`) |
| Linked account is disabled | `403 user_unavailable` | In the code |
| Linked account is deleted | Expected: Nextcloud removes the account's profile rows → `403 identity_not_linked`. If the rows stayed, the account lookup would still fail → `403 user_unavailable`. Either way the request is refused. | Assumption A12 (not part of the smoke matrix; try once on a test instance) |
| Manual entry with status `disabled` / `pending` | `403 identity_disabled` / `403 identity_pending` (Phase 3) | In the code |

## 5. Acting as another account (impersonation) and its side effects

The module calls `IUserSession::setUser($matchedUser)` in `BotAuthMiddleware::beforeController()` so that Deck treats the request as coming from the staff member.

| Concern | Finding | Status |
| --- | --- | --- |
| `setUser()` writes the user id into the PHP session of the request, so the response sets a session cookie | Correct, and unavoidable with this approach | Verified |
| Can that cookie be replayed to log in as the staff member? | **No.** On a later request `OC\User\Session::getUser()` restores the user from the session **and then calls `validateSession()`**, which runs `validateToken(session id, checkOwner: true)`: the session id must be a registered login token of that user. A session created by a bot request has no such token, so Nextcloud logs it out. | Verified in NC 30, 31, 32, 33 (`Session.php` in `research/branches-stable30`, `-31`, `nc-stable32`, `branches-stable33`) — **and** Assumption A5 until proven on the real server (smoke row 23) |
| The module's own clean-up | `BotAuthMiddleware::afterController()` / `afterException()` call `BotAuthService::clear()`, which calls `setUser(null)` — but **only** if the service impersonated in this request (`BotAuthService::$impersonated`) | In the code |
| An administrator opens the API URL in a logged-in browser tab | Not logged out: the session was not impersonated, so it is left alone | In the code |
| A PHP fatal error in the middle of a request | Skips both hooks. The session is still unusable because of `validateSession()`. | Verified (same as above) |
| Login hooks, "new login" notifications | `setUser()` is not a login and should trigger neither login hooks nor a notification; the staff member must not get a "new device signed in" mail for every bot request | Assumption A11 — watch for notifications during the smoke tests (07) |
| Activity and notifications created during the request | Attributed to the staff member (`ActivityManager::triggerEvent(..., $author = null)` defaults to the service's user id). Desired: "marked as done by Sina". | Verified (Deck 1.14–1.17) |
| Timing of Deck service creation | Deck captures the user id when a service is constructed; the app resolves Deck classes only lazily, after impersonation (`DeckBridge`), and never in a constructor | In the code |
| `CardService::enrichCards()` with a null user | Would be a PHP `TypeError` (`getReadMark(…, IUser $user)` is not nullable). Cannot happen: every route except `/ping` requires a matched user before any Deck call. | Verified (why), in the code |

**Obligation for the bot and the Runner:** do not use a cookie jar. The API needs no session.

## 6. Authorization — what the module can reach

| Rule | Detail | Status |
| --- | --- | --- |
| Everything goes through Deck's own services | `CardService::find/done/undone/assignLabel`, `CommentService::create/list`, `LabelService::create`, `PermissionService`. Deck's permission checks run exactly as in its web UI. | In the code |
| No direct writes to Deck tables | The single own SQL (`TaskService::queryAssignedCards`) is **read-only** and limited to board ids from `BoardMapper::findAllForUser()` for the staff member | In the code |
| Reading a card | `CardService::find()` → Deck READ check → `404 card_not_found` for unknown, deleted **and unreadable** cards. Deck deliberately does not distinguish, and neither does the module (no existence leak). | Verified (why), in the code |
| `done` / `reopen` | `PermissionService::checkPermission(…, PERMISSION_EDIT)` → `403 edit_not_allowed`; predictable through `canEdit` on the card | In the code |
| `not-done` comment | Needs READ permission only, like writing a comment in the Deck UI | Verified (Deck `CommentService::create`) |
| `not-done` label, clearing done | Only when the person can edit; otherwise skipped (`label: null`, a log line) | In the code |
| Cards on an archived board are never listed | `BoardMapper::findAllForUser($uid, null, false)` excludes archived and deleted boards | Verified, in the code |

## 7. Information disclosure and privacy

| Item | Behaviour | Status |
| --- | --- | --- |
| Error messages | Contain the card id at most (`details.cardId`). `identity_*` codes reveal whether a Bale ID is linked — accepted, because the caller already holds the bot token. | In the code |
| Bale ID on the profile page | The field "X (formerly Twitter)" is shown on the user's profile page to logged-in accounts by default (`DEFAULT_SCOPES[twitter] = v2-local`). The ID alone is harmless without the bot token, but users should set the field to "Only visible to me". The lookup reads the table directly, so the visibility setting does not matter for the link. | Verified (scope); visibility advice is an **Obligation** for users (03, section 3) |
| Who sees which cards | Only cards of the matched account, under that account's Deck permissions | In the code |
| Audit trail in version 1 | Deck's activity log records done / not-done in the user's name. There is **no** dedicated log of "which token did what" yet. | — |
| Audit trail in Phase 3 | Table `deckbot_actions` (provider, external id, uid, card, board, action, result, token id, time) — exists but is not written yet | Schema in the code |
| Admin endpoints | OCS routes: session login + administrator + header `OCS-APIRequest: true` (CSRF-safe). No `#[NoAdminRequired]`. | Verified (why), in the code |
| Admin page rendering | Everything is rendered with `textContent` / `document.createElement`, never `innerHTML` — a token name cannot inject script | In the code (`js/deckbot-admin.js`) |
| Unexpected exceptions | Any exception that is not a `BotApiException` on a bot route becomes `500 internal_error` with `details.requestId` (Nextcloud's request id) and is logged with the exception under `app = deckbot` — never an HTML page | In the code (`BotAuthMiddleware::afterException`) |
| Logging by the module | `nextcloud.log` entries with `app = deckbot`: ambiguous identities (error, with the uids), skipped label steps (info), unexpected Deck rejections (warning), unexpected exceptions (error). No tokens are ever logged. Bale IDs appear only in the `identity_ambiguous` line. | In the code |
| `error.details.requestId` | Present on `500 internal_error` answers of the error handler | In the code |

## 8. Input handling

| Input | Rule | Status |
| --- | --- | --- |
| `X-Bale-User-Id` | Trimmed, leading `@` removed, must be 2–15 digits (`ctype_digit`) → otherwise `400 invalid_bale_user_id` / `400 missing_bale_user_id` | In the code (`IdentityService::normalizeExternalId`) |
| `Authorization` | Must start with `Bearer ` (case-insensitive); everything else is `401 missing_token` | In the code (`BotAuthService::bearerToken`) |
| `cardId` route parameter | `\d+` in `routes.php`, cast to `int` | In the code |
| `status`, `limit`, `offset` | Validated in `TaskService::listCards()` (`open` / `done` / `all`; limit 1–200; offset ≥ 0) → `400 invalid_request` | In the code |
| `note` | ≤ 1000 characters (`mb_strlen`), control characters removed (tabs and line breaks kept), stored as a Markdown comment | In the code (`TaskService::cleanNote`) |
| Admin: `name`, `expiresInDays`, settings | Validated by hand in `AdminApiController` / `SettingsService` / `TokenService` | In the code |
| Card titles and descriptions | **User content from Deck.** The module passes it through unchanged. | Obligation for the bot: escape Bale Markdown and truncate to 4096 UTF-16 code units |

## 9. Dependency risk: internal Deck APIs

| Item | Risk | Mitigation |
| --- | --- | --- |
| `OCA\Deck\Service\*`, `OCA\Deck\Db\*` | Deck has **no supported public PHP API**; these classes can change in any Deck release (other apps use them the same way, e.g. the `shiftsnext` sample) | Every Deck call is isolated in `DeckBridge` and `TaskService`; `info.xml` caps at NC 33; after every Deck upgrade run the smoke tests of 07 (minimum rows 3, 8, 11, 13, 16); `GET /ping` reports `deckVersion` |
| One Deck SQL shape (`TaskService::queryAssignedCards`) | Table or column names can change | Same; row 8 of the smoke matrix fails loudly |
| Nextcloud platform APIs (`OCP\…`) | Public API; every class used exists unchanged in NC 30–33 | `tools/check_imports.php` checks every import |
| Reading `accounts_data` directly | Internal table of Nextcloud's profile storage | Checked by smoke row 7 after every Nextcloud upgrade |

## 10. Operational security and go-live checklist

| # | Check | Who |
| --- | --- | --- |
| 1 | HTTPS with a valid certificate on the Nextcloud server (Bale webhooks require HTTPS too; the bot/Runner must be able to reach the server) | Administrator |
| 2 | Database backup taken **before** the app is enabled | Administrator |
| 3 | Deck is installed and enabled for the staff group | Administrator |
| 4 | Staff members have **edit** rights on the boards with their tasks | Board owners |
| 5 | Every staff member has entered their Bale ID (digits only) and set the field's visibility to private | Each user |
| 6 | Trust mode decided (A now, B recommended before production — Q6) | Owner |
| 7 | Polling vs. webhook decided (Q7); if webhook: unguessable path / IP allow-list and private-chat check | Owner |
| 8 | Exactly as many bot tokens as there are bots; each has a name; unused tokens revoked | Administrator |
| 9 | Token stored outside the repository; `Runner/config.php` is in `.gitignore` | Owner |
| 10 | Smoke tests of 07 green, `nextcloud.log` checked for `app: deckbot` entries | Owner |
| 11 | Log level: warnings of the module are visible in `nextcloud.log` | Administrator |
| 12 | Uninstall on a test instance tried at least once (does `occ app:uninstall` drop the app tables? — assumption A7) | Owner |

## 11. Summary of what the module does **not** protect against

| Gap | Why it is accepted / what to do |
| --- | --- |
| A compromised bot server | The bot holds the master key. Protect the bot server like the Nextcloud server itself; rotate the token when in doubt; give tokens an expiry. |
| A user who enters a colleague's Bale ID | Limited to "wrong person reports wrong tasks" (section 4.2). Switch to option B before production. |
| Forged updates through a webhook | Use polling; see 4.1. |
| No dedicated audit log of bot actions in version 1 | Deck's activity log shows who did what; `deckbot_actions` follows in Phase 3. |
| Cards assigned through a **circle** are not listed (03, section 6) | Functional limitation, not a security problem: single-card access is still checked by Deck. |
| `not-done` can be called repeatedly and adds a comment every time | By design (02). The bot must remove the buttons before calling. Rate limit applies. |
