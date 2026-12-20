# 01 — Overview

## 1. Goal

Staff members should be able to handle their Nextcloud **Deck** tasks from inside **Bale** (and later Telegram) without opening Nextcloud:

1. A person writes to the bot (for example "my tasks").
2. The bot answers with the list of Deck cards assigned to that person.
3. Tapping a card shows its description and two buttons: **Done** and **Not done**.
4. Pressing a button records the result on the card in Deck.

To make this possible we build a Nextcloud app, **`deckbot`**, that acts as the API between the bot and Deck. The bot itself is a separate program; it is built in a later phase from the contract in [02 — Bot API](02-bot-api.md).

## 2. Scope

**In scope for version 1 (this documentation set)**

- A Nextcloud app (`deckbot`) with a JSON API: list my cards, read one card, mark done, report not done, reopen.
- Authentication of the bot with a **bot token** created by an administrator in the Nextcloud admin settings.
- Matching a **Bale ID** to a Nextcloud account through the profile field **"X (formerly Twitter)"**.
- An admin settings page: create/revoke bot tokens and configure the "not done" behaviour.
- A local **Runner** page that simulates the Bale chat for one test Bale ID and exercises the real API.

**Out of scope for version 1** (listed so nobody expects it)

- The real Bale bot (long polling / webhook, keyboards, Persian texts).
- Creating, editing, deleting or assigning cards from the bot.
- Group chats in Bale (only one-to-one chats between a staff member and the bot).
- Telegram (the design leaves room for it, see [03](03-identity-mapping.md#8-telegram-later)).
- Administrator approval of Bale IDs before first use (prepared in the schema, planned as Phase 3).

## 3. System context

```
        Bale / Telegram                         Your bot server                      Nextcloud
  +----------------------+     HTTPS, JSON      +------------------+    PHP     +---------------------------+
  | staff member         |  sendMessage,       | bot              |----------->| deckbot app               |
  |  (private chat)      |<--------------------| (your code,      |            |  1. verify bot token       |
  |                      |   inline keyboards  |  PHP)            |            |  2. Bale ID -> NC account  |
  +----------------------+                     +------------------+            |  3. act as that account    |
            ^                                                                 |        |                   |
            |                                                                 |        v                   |
       tapi.bale.ai                                                           |      Deck app (cards)       |
      (Bale Bot API,                                                          +---------------------------+
       see docs/Bale-Api.md)                                                             ^
                                                                                         |  PHP service calls
                                             +------------------+                      |
                                             | Runner           |----------------------+
                                             | (local test page)|   same HTTP API as the bot,
                                             +------------------+   one hard-coded Bale ID
```

| Component | Runs where | Responsibility |
| --- | --- | --- |
| **deckbot app** | Inside Nextcloud (`apps/deckbot`) | Token check, Bale-ID-to-account matching, acting as that account, reading/writing Deck cards |
| **bot** | Your server (PHP) | Talks to Bale, renders lists and buttons, calls the deckbot API on every user action |
| **Runner** | Local machine (XAMPP) | Simulates the Bale chat in the browser and calls the deckbot API, so the module can be tested before the bot exists |
| **Deck** | Inside Nextcloud | Stores boards, lists and cards; `deckbot` uses Deck's own PHP services so all permission checks, activity entries and notifications stay intact |

## 4. End-to-end flow

```
 Staff                  Bot                        deckbot app                    Deck
   |  "my tasks"          |                              |                            |
   |--------------------->|  GET /api/v1/cards           |                            |
   |                      |----------------------------->| check bot token            |
   |                      |                              | Bale ID -> account (profile "X" field)
   |                      |                              | switch to that account     |
   |                      |                              |-- assigned, open cards --->|
   |                      |<-- { cards: [...] } ---------|                            |
   |<-- list with buttons-|                              |                            |
   |  taps card 321       |  GET /api/v1/cards/321       |                            |
   |--------------------->|----------------------------->|-- card + description ----->|
   |                      |<-- { card: {...} } ----------|                            |
   |<-- card text,        |                              |                            |
   |    [Done] [Not done] |                              |                            |
   |  taps "Done"         |  POST /api/v1/cards/321/done |                            |
   |--------------------->|----------------------------->| CardService::done() ------>|
   |                      |<-- { changed: true } --------|                            |
   |<-- "Recorded"        |                              |                            |
```

Every bot request carries the same two credentials: the **bot token** (identifies the bot) and the **Bale ID** (identifies the staff member the bot is talking to).

## 5. How "done" and "not done" map to Deck

Deck cards (Deck 1.14 and later) have a native **done** state: a card has a `done` timestamp that the Deck user interface shows as "completed", plus its own activity entry. There is no native "not done" state.

| Bale button | What deckbot does in Deck | Visible in Deck as |
| --- | --- | --- |
| **Done** | Sets the card's done timestamp (`CardService::done`) | Card shown as done; activity "marked as done" by the staff member |
| **Not done** | Adds a comment to the card (text configurable), optionally attaches a label such as "Not done", and — if the card was done and the setting is on — clears the done timestamp | A comment (and label) written in the name of the staff member |
| **Reopen** (extra, for a mistaken "Done") | Clears the done timestamp (`CardService::undone`) | Card back to normal |

The card is **not moved to another list**. If the team wants finished cards in a "Done" list, that is a possible later option ("done strategy"), not part of version 1.

## 6. Design decisions

| # | Decision | Why | Alternative that was rejected, and why |
| --- | --- | --- | --- |
| D1 | Use Deck's native **done** state for the "Done" button | Built into Deck 1.14–1.17, reversible, no per-board setup, activity log included | Moving cards to a "Done" list: needs a configured list on every board and loses the original list |
| D2 | "Not done" is recorded as a **comment** (plus optional label) | A comment is visible on the card, timestamped, authored by the staff member and cannot be confused with Deck's own states | Only a label: too easy to overlook; only a status: Deck has none |
| D3 | One shared **bot token** for the bot; the staff member is identified per request by a header | The bot never has Nextcloud passwords; one secret to rotate | Per-user app passwords: the bot would have to store and refresh every user's password and would get full access to all their data |
| D4 | The Bale ID is stored in the profile field **"X (formerly Twitter)"** | Your idea; no schema change in Nextcloud; field is visible and editable by the user in Settings → Personal info; a numeric Bale ID passes Nextcloud's validation for that field | A custom profile field is not possible in Nextcloud; a new "linked accounts" table is kept for administrator overrides and approvals |
| D5 | For each request the app **acts as the matched account** (sets the active user) | Every Deck permission check, activity entry, notification and comment then behaves exactly as if the staff member did it in the web UI | A privileged service account with direct database writes: bypasses Deck's permissions and logic |
| D6 | The app calls **Deck's PHP services** directly, not Deck's HTTP API | It runs inside the same Nextcloud; no second HTTP hop, no stored credentials | Loop-back HTTP calls to `/apps/deck/api/v1.0`: needs an app password per user and the public API has no `done`/`undone` endpoints (only the internal routes have) |
| D7 | "My cards" = cards **assigned to the user** (directly or through one of their groups) on boards the user can see | Matches "which tasks are mine"; assignment is the only per-card "who" in Deck | All cards of all boards: most of them are not the person's task |
| D8 | Bot tokens are stored **hashed** and shown **once** on creation | A database dump must not reveal usable tokens | Plain storage: simpler, but unacceptable for a secret |
| D9 | Bot API = plain AppFramework routes returning clean JSON; admin endpoints = OCS routes | The bot needs plain JSON; the admin page lives in a browser session where OCS + `OCS-APIRequest` header is the standard, CSRF-safe way | OCS for the bot too: wraps every response in an `ocs` envelope |
| D10 | No JavaScript build system; the admin page is plain browser JavaScript | Keeps the app a "copy the folder and enable" module like `exiryab_reserve` | Vite/Vue build: much more tooling for one small page |
| D11 | The Runner is a **local chat simulator** with a hard-coded Bale ID, following `docs/RobotTest/test.php` | Lets us test the whole API before writing the bot | Testing with the real bot first: slower feedback, needs a public server |

## 7. Version matrix

| Component | Supported | Notes |
| --- | --- | --- |
| Nextcloud | 30, 31, 32, 33 | All platform facts were read in these branches; the app declares `min-version="30" max-version="33"` |
| Deck | 1.14 (NC 30), 1.15 (NC 31), 1.16 (NC 32), 1.17 (NC 33) | Every Deck method used by the module has the same signature in all four versions |
| PHP | 8.1 or newer | Minimum of Nextcloud 30 |
| Database | MySQL/MariaDB, PostgreSQL, SQLite | Only standard query-builder features are used |

**The target server version is not known yet** — see the open questions in section 10.

## 8. Phased plan

| Phase | Deliverable | Status |
| --- | --- | --- |
| 0 | This documentation set | done |
| 1a | Implement `deckbot` from documents 04 and 05, install it on the server | next |
| 1b | Runner page (document 07): simulate the Bale chat for one Bale ID and pass the test matrix | next |
| 2 | Finalize the API contract from the Runner results, then write the complete bot documentation and the Bale bot | later |
| 3 | Hardening: administrator approval of Bale IDs, audit log of bot actions, optional Telegram header | later |

## 9. Glossary

| Term | Meaning |
| --- | --- |
| AppFramework | Nextcloud's PHP framework used by apps: controllers, routes, middleware, dependency injection |
| OCS | "Nextcloud Share API" style endpoints under `/ocs/v2.php/apps/<app>/…`; responses are wrapped in an `ocs` envelope |
| Bot token | Secret string created in the admin page; sent as `Authorization: Bearer <token>` |
| Bale ID | Numeric user id that Bale puts in every update (`from.id`) |
| Impersonation | Making the app act as the matched account for one request, without knowing that account's password |
| Deck service | PHP class of the Deck app such as `OCA\Deck\Service\CardService` that contains Deck's business logic |

## 10. Open questions for the owner

These do not block implementation; the default below is used until you decide otherwise.

| # | Question | Default used |
| --- | --- | --- |
| Q1 | Which Nextcloud and Deck versions run on the target server? | Range 30–33 |
| Q2 | Is it OK that "Done" keeps the card in its list and only marks it as done? | Yes (D1) |
| Q3 | What should "Not done" write on the card: comment only, or comment plus a label? Which language for the text? | Comment plus optional label (label switched off by default); English text with placeholders |
| Q4 | Do staff members have **edit** permission on the boards where their tasks live? Marking done needs it. | Yes |
| Q5 | Should a staff member with read-only access be able to mark their own card done (app would act as the board owner)? | No |
| Q6 | Is it acceptable that users can edit their own "X" field, i.e. that a user could enter somebody else's Bale ID? | Yes for the test phase; administrator approval is recommended for production (Phase 3) |
| Q7 | Will the bot use long polling (`getUpdates`) or a webhook? | Polling |
| Q8 | Is `deckbot` the right name for the app? | `deckbot` |
