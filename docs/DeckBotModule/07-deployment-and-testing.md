# 07 — Deployment and testing

This document is the path from the reference code in [04](04-module-implementation.md) and [05](05-admin-settings-page.md) to a running app on a real server: pre-checks, installation, test data, a smoke test matrix for `curl`, a troubleshooting table and the plan for the **Runner** (the local bot test page).

> **Status 2026-12-20:** the installation (section 2) was executed once on the owner's server — a **Nextcloud All-in-One** installation (Nextcloud 32.0.4, Deck 1.16.3, PHP 8.3, PostgreSQL), done with `deploy/deploy.sh` from the repository root instead of the manual copy. Verified there: the migration creates the three tables, `/ping` answers JSON `401 missing_token` (row 1 and 2), the static assets are served. Everything else in this document — rows 3–23, the Runner, assumptions A3–A12 — is still untested. Details, the All-in-One specifics and the results as they come in are kept in [HANDOFF, section 17](HANDOFF.md#17-third-session-2026-12-20-real-code-repository-first-installation) until they are written back here.
>
> **Update, fourth session (2026-12-20):** rows 3–16, 19 and 22 ran on that server with the owner's own account as `staff1` and as `manager` (one account only). Results, defects and the test tools (`deploy/smoke/local.sh`, `deploy/smoke/api.php`) are in [HANDOFF, section 18](HANDOFF.md#18-fourth-session-2026-12-20-token-link-test-board-first-smoke-rows); notably `occ migrations:migrate` does **not** exist on Nextcloud 32 (A7, install step 4 and section 2.1 need correcting), and Deck 1.16's card-create call ignores `users`/`labels`. They will be written back into this document when the matrix is complete.
>
> **Update, fifth session (2026-12-20):** the matrix is finished as far as one account and a live workspace allow — rows 1–17 (17: owner case), 19, 22 and 23 pass; rows 18, 20, 21, 24–27 were **not run**. The results are in section 4 ("Results on the first server"), the install steps below are corrected (no `occ migrations:migrate` on Nextcloud 32), and the Runner of section 6 exists.
>
> Original note: commands marked *"to confirm"* are expected to exist but were not tried on a server. Expect small corrections and write them back here.

## 1. Pre-checks on the server

| # | Check | Command | Must be |
| --- | --- | --- | --- |
| 1 | Nextcloud version | `occ status` | 30, 31, 32 or 33 (assumption A1, question Q1) |
| 2 | Deck is installed and enabled | `occ app:list` | `deck: enabled` |
| 3 | Deck version matches Nextcloud | `occ app:list` (version shown next to `deck`) | NC 30 → Deck 1.14.x, NC 31 → 1.15.x, NC 32 → 1.16.x, NC 33 → 1.17.x |
| 4 | Deck is enabled for the staff group | Settings → Administration → Apps → Deck, or `occ config:app:get deck enabled` (`"yes"` = everybody, `"group1,group2"` = restricted) | Staff group included |
| 5 | PHP version of the web server | `occ check` or Admin → Basic settings | ≥ 8.1 |
| 6 | HTTPS | open the Nextcloud URL | Valid certificate, no browser warning |
| 7 | Reachable from the bot / Runner machine | `curl -sI https://cloud.example.com/status.php` | HTTP 200 |
| 8 | Apps folder | path of custom apps (`apps/` or `apps-external` when configured) | known and writable for the owner |

`occ` is run as the web server user, e.g. `sudo -u www-data php /var/www/nextcloud/occ status` on Debian/Ubuntu. *Exact paths to confirm.*

## 2. Install, update, uninstall

### 2.1 First installation

| Step | Action | Verify |
| --- | --- | --- |
| 1 | Extract the app from the documents: `cd docs/DeckBotModule && /c/xampp/php/php.exe tools/extract_reference.php C:/xampp/htdocs/NextCloud-Deck-Api/deckbot 04-module-implementation.md 05-admin-settings-page.md` | 26 app files in `deckbot/`; the extra `deckbot/tools/extract_reference.php` is **not** part of the app — delete it |
| 2 | Copy the `deckbot` folder to `apps/deckbot/` of the Nextcloud installation; owner = web server user, readable | `ls -la apps/deckbot/appinfo/info.xml` |
| 3 | `occ app:enable deckbot` | runs the migration → three tables `deckbot_tokens`, `deckbot_identities`, `deckbot_actions` |
| 4 | `occ status` | `needsDbUpgrade: false`. (**Not** `occ migrations:migrate deckbot`: that command does not exist on Nextcloud 32 — A7. The migration ran in step 3; check `oc_migrations` for `deckbot` if in doubt.) |
| 5 | `occ app:list` | `deckbot: enabled` |
| 6 | Settings → Administration → **Deck Bot API** | page renders; no warning "Deck app is not enabled" (assumption A3, A4) |
| 7 | `curl -s https://cloud.example.com/index.php/apps/deckbot/api/v1/ping` | JSON `{"error":{"code":"missing_token",…}}` — not an HTML page (assumption A2) |

The app has **no build step**: no `npm`, no `composer`, no queue jobs. Updating = replace the folder (PHP's opcache picks the new files up within `opcache.revalidate_freq`, 60 s on Nextcloud All-in-One). A new migration needs a higher `<version>` in `info.xml`; Nextcloud then reports `needsDbUpgrade` and `occ upgrade` runs it. `deploy/deploy.sh` does all of this.

### 2.2 Uninstall

`occ app:disable deckbot` → `occ app:uninstall deckbot`. **Assumption A7 (second half, still open — not tried on the live server):** whether `app:uninstall` drops the three `deckbot_*` tables is unknown; check the database afterwards and drop them manually if they remain:

```sql
SELECT table_name FROM information_schema.tables WHERE table_name LIKE '%deckbot%';   -- MySQL/MariaDB
SELECT tablename FROM pg_tables WHERE tablename LIKE '%deckbot%';                     -- PostgreSQL
```

Uninstalling does not touch Deck data: all writes went through Deck's own services (native done state, comments, labels).

### 2.3 After a Nextcloud or Deck upgrade

Run the short regression: smoke rows **3, 8, 11, 13, 16**, plus row 7 after a Nextcloud upgrade (profile table lookup). If Deck's internal classes changed, `TaskService` / `DeckBridge` in document 04 are the only places to adapt. Raise `max-version` in `info.xml` only after the matrix is green.

## 3. Test data

| Kind | Name | Purpose |
| --- | --- | --- |
| User | `manager` | Owns the board; has manage rights (label creation) |
| User | `staff1` | The linked test user; **Can edit** on the board; sets X (formerly Twitter) = the test Bale ID |
| User | `staff2` | Read-only share → `edit_not_allowed` |
| User (optional) | `staff3` | Same Bale ID as `staff1` → `identity_ambiguous` |
| Group (optional) | `staff` with `staff1` | Card assigned to the group → must appear for `staff1` |
| Board | "Bot test", owner `manager`, shared with `staff1` (Can edit) and `staff2` (read only) | |
| Lists | "To do", "Doing", "Done" | |
| Cards | A: assigned to `staff1` directly, no due date | normal case |
| | B: assigned to `staff1`, due date in the past | `dueState: overdue`, listed first |
| | C: assigned via group `staff` (or a second direct card) | second open card in row 8 |
| | D: done | `status=done` |
| | E: archived | `409 card_archived` |
| | F: no assignee | must **not** appear |
| | G: on a board **not** shared with `staff1` | `404 card_not_found` |
| Token | created in the admin page, name `test`, no expiry | kept in a shell variable |

`staff1` enters the test Bale ID in Settings → Personal info → X (formerly Twitter): **digits only**.

## 4. Smoke test matrix

Run from Git Bash / Linux shell; see [02, section 6](02-bot-api.md#6-examples). Record the card ids from step 8.

```bash
BASE="https://cloud.example.com/index.php/apps/deckbot/api/v1"
TOKEN="PASTE-BOT-TOKEN"        # never commit this line
BALE="912345678"               # the test Bale ID of staff1
H=(-H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" -H "Accept: application/json")
```

| # | Call | Expected |
| --- | --- | --- |
| 1 | `GET /ping` without token | `401` + `missing_token` |
| 2 | `GET /ping` with a wrong token | `401` + `invalid_token` |
| 3 | `GET /ping` with the token | `200`; `status: ok`; `nextcloudVersion`, `deckVersion`, `deckEnabled: true` |
| 4 | `GET /me` without `X-Bale-User-Id` | `400` + `missing_bale_user_id` |
| 5 | `GET /me` with `X-Bale-User-Id: abc12` | `400` + `invalid_bale_user_id` |
| 6 | `GET /me` with an unknown id | `403` + `identity_not_linked` |
| 7 | `GET /me` with the linked id | `200`; `user.uid = staff1`; `identity.source: profile`, `status: active` |
| 8 | `GET /cards?status=open` | exactly the open assigned cards (A, B and C); B (past due date) first with `dueState: overdue`, the others `none`; F is absent; `total` = their number; `canEdit: true` |
| 9 | `GET /cards?status=done` · `?status=all` · `?limit=1&offset=0` | card D · A, B, C, D, E (everything assigned, F still absent) · one card with the unchanged `total` |
| 10 | `GET /cards?status=foo` | `400` + `invalid_request` |
| 11 | `GET /cards/{A}` | full card: `description`, `attachments: []`, `comments` (newest first), `assignedUsers[].displayName` filled, `url` opens the card in Deck (A10; format `<base>/apps/deck/card/<id>` with pretty URLs, `<base>/index.php/apps/deck/card/<id>` without) |
| 12 | `GET /cards/{G}` and `GET /cards/999999999` | `404` + `card_not_found` for both (identical bodies) |
| 13 | `POST /cards/{A}/done` | `200`; `changed: true`; `card.status: done`; Deck UI shows it done; activity entry **by staff1**; no "new login" notification for staff1 (A11) |
| 14 | `POST /cards/{A}/done` again | `200`; `changed: false`; no second activity entry |
| 15 | `POST /cards/{A}/reopen` twice | `changed: true`, then `changed: false` |
| 16 | `POST /cards/{A}/not-done` with `{"note":"Waiting for the finance department."}` | `200`; comment authored by `staff1` with template text + note; `comment.createdAt` present; `label: null` (no label configured) |
| 17 | Configure label `Not done` in the admin page (or `occ config:app:set deckbot not_done_label_title --value 'Not done'`); repeat 16 as `staff1`, then as `manager` (owner) | `staff1` (no manage rights): label skipped, `label: null`, info line in `nextcloud.log`; `manager`: label created, second call does not duplicate it |
| 18 | `POST /cards/{C}/done` as `staff2` (read-only, needs staff2 linked to a second Bale ID) | `403` + `edit_not_allowed`; `POST …/not-done` as `staff2` still adds the comment |
| 19 | `POST /cards/{E}/done` | `409` + `card_archived` |
| 20 | Disable `staff1`, call `/me` | `403` + `user_unavailable`; re-enable afterwards |
| 21 | Disable Deck, call `/cards` | `503` + `deck_unavailable`; re-enable afterwards |
| 22 | Admin page: create a token with an empty name; revoke a token twice | readable error; second revoke is harmless |
| 23 | Cookie replay: `curl -c jar … /me`, then `curl -b jar … /me` **without** the Bearer header | `401` + `missing_token` — the stored cookie does not log in (A5) |

Optional rows (need a test instance or a second account):

| # | Call | Expected |
| --- | --- | --- |
| 24 | `staff3` gets the same Bale ID as `staff1`, call `/me` | `403` + `identity_ambiguous`; `nextcloud.log` has an `app: deckbot` error line naming both uids; the response does not |
| 25 | Set `expires_at` of the token to a past time in `deckbot_tokens` (test instance), call `/ping` | `401` + `token_expired` |
| 26 | Send the token as `Authorization: Basic …` | not `200` — and no usable session (documented reason not to use Basic) |
| 27 | Delete a linked test account, call `/me` | `403` (`identity_not_linked` or `user_unavailable`, A12) |

Row commands for 23:

```bash
curl -s -c jar.txt "${H[@]}" "$BASE/me"      # stores the session cookie
curl -s -b jar.txt -H "Accept: application/json" "$BASE/me"   # no Bearer header → 401 missing_token
rm -f jar.txt
```

During the whole run watch `nextcloud.log` (filter `app: deckbot`): expected are the info lines of row 17 and the error line of row 24; anything else is a finding.

### Results on the first server (2026-12-20)

Nextcloud All-in-One 32.0.4, Deck 1.16.3, PostgreSQL; one account in the roles of `staff1` and `manager`; test board with cards A–F plus a foreign card G. Tools: `deploy/smoke/api.php` (curl client that masks secrets; `--data-file` for JSON bodies under PowerShell), `deploy/smoke/local.sh server …` (server-side helper: token, seed, settings, log, activity). Full notes in [HANDOFF, section 18](HANDOFF.md#18-fourth-session-2026-12-20-token-link-test-board-first-smoke-rows).

| Rows | Result |
| --- | --- |
| 1–7, 9, 10, 12, 14, 15, 19 | pass at the first run |
| 8, 11, 22 | pass after fixing three app defects: `selectDistinct()` takes one array argument (order ignored the due date), assignee display names were `null`, typed entity properties needed defaults (`POST /admin/tokens` answered 500) |
| 13 | pass — one Deck activity entry `card_update_done` by the staff member; no login notification (A11) |
| 16 | pass — the comment ends with the note; comments are listed newest first |
| 17 | pass for `manager` (label created once, attached once); the `staff1` half needs a second account — not run |
| 23 | pass — and the replayed cookies are also refused by a core endpoint (`/ocs/v2.php/cloud/user` → 401) (A5) |
| 18, 20, 21, 24–27 | **not run** — they need a second account or would interrupt a live workspace; run them on a test instance |

Things to know when reading Deck's activity stream: comment entries carry the author `DECK_NOAUTHOR_COMMENT_SYSTEM_ENFORCED` (Deck stores the author on the comment itself), and Deck emits `card_update_description` entries on its 5-minute background tick after card changes even when the description did not change.

## 5. Troubleshooting

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| HTML "404 Not found" page instead of JSON | App not enabled; route name not mapped to the controller class (A2); stale route cache | `occ app:enable deckbot`; compare route names (`bot_api#…` → `BotApiController`) with the class name; log out and in again |
| JSON `Internal Server Error` without `error.code` | A PHP exception that is not a `BotApiException` | `nextcloud.log` (`app: deckbot`); the trace names file and line |
| `Could not resolve OCA\Deck\…` in the log | Deck missing or disabled for that user | `occ app:enable deck`; check the group restriction |
| `503 deck_unavailable` although Deck is on | Deck not enabled for the group of the staff member | include the group (pre-check 4) |
| `401 invalid_token` with a freshly created token | White space / newline in the variable, `Bearer ` prefix missing, token revoked | copy again; `curl -v` to see the header; create a new token |
| `403 identity_not_linked` for a user who "entered the id" | Value differs (`@` removed by Nextcloud, spaces, a username instead of digits), user disabled, or the field was not saved | check Settings → Personal info; `SELECT value FROM oc_accounts_data WHERE uid = '…' AND name = 'twitter';` |
| `403 identity_ambiguous` after a re-test | The old test account still holds the Bale ID | remove the value from the other account; the uids are in the log line |
| Admin page stays empty | JavaScript not loaded (A3) | browser console; check that `js/deckbot-admin.js` exists in the app folder and is served |
| Admin call answers `412` / `401` (OCS error) | `OCS-APIRequest` header missing, or not an administrator | the page sends the header itself — check admin rights and the URL it calls (A4) |
| Requests redirect to the login page / `StrictCookieMissing` | `#[PublicPage]` / `#[NoCSRFRequired]` missing on the route | add both attributes (all seven routes have them) |
| A logged-in administrator is suddenly logged out after calling the API | should not happen (`BotAuthService::$impersonated`) | report: `afterController`/`afterException` did not run |
| Staff member gets "new login" mails | should not happen (A11) | report — `setUser()` behaves differently than expected |
| Everything worked, then broke after a Deck update | Deck's internal API changed | re-run the matrix; adapt `TaskService` / `DeckBridge` |
| Database error "table … not found" on first call | Migration not run | `occ app:enable deckbot` runs it; after an update with a new migration: raise `<version>` in `info.xml`, then `occ upgrade` (there is no `occ migrations:migrate` on Nextcloud 32) |
| `500` from `POST /admin/tokens`: "Typed property … must not be accessed before initialization" | an entity property without a default (Nextcloud 32's `Entity::setter()` reads the old value first) | give every typed entity property a default (fixed in `BotToken` and `Identity`) |
| Runner: "Unable to load dynamic library 'curl' … The specified procedure could not be found" in XAMPP's `apache/logs/error.log` | Apache's own OpenSSL DLLs are older than the ones PHP's `php_curl.dll` needs | nothing to do: `DeckBotClient` falls back to PHP's HTTPS streams; or copy PHP's `libcrypto-3-x64.dll` / `libssl-3-x64.dll` into `C:\xampp\apache\bin` |
| `409 board_archived` instead of `409 card_archived` | Deck reported "card is archived" through a different message | report with the log line; `TaskService::guard()` maps by message |

## 6. Runner — the local bot test page

**Purpose:** exercise the **real** module API before the bot exists, exactly as a Bale user would — and produce the callback-handling code that the bot later reuses.

**Pattern:** [`docs/RobotTest/test.php`](../RobotTest/test.php) — one standalone PHP page on XAMPP (`http://localhost/NextCloud-Deck-Api/Runner/`), no framework, **no network calls to `tapi.bale.ai`**. Folder: `C:\xampp\htdocs\NextCloud-Deck-Api\Runner\`.

**Built on 2026-12-20 (fifth session)** and walked against the real server with `deploy/smoke/runner-walk.php` (21 steps: the round trip below plus every error switch and row 23) — all as expected.

| Part | Content |
| --- | --- |
| `Runner/config.example.php` | `NEXTCLOUD_BASE_URL`, `BOT_TOKEN`, `TEST_BALE_ID` — committed with placeholders |
| `Runner/config.php` | real values — git-ignored (written by `deploy/smoke/write-runner-config.sh`) |
| `Runner/index.php` | the page (answers only to requests from `127.0.0.1` / `::1`, because the token can act as every linked Bale ID) |
| `Runner/BotLogic.php` | the conversation logic of the future bot without Bale transport: text or `callback_data` in, reply text + inline keyboard out — **meant to be reused by the bot** |
| `Runner/DeckBotClient.php` | the API client (curl, or PHP HTTPS streams when the web server's PHP cannot load curl); records every call with the token masked |
| `Runner/data_test/` | only the cookie jar of the row-23 switch; git-ignored, web access denied by an `.htaccess` |

`callback_data` used by `BotLogic.php`: `v<id>` view card, `d<id>` done, `n<id>` not done (**asks for the reason first**: the prompt replaces the keyboard; the next typed text is the note, `skip` reports without one, `cancel` goes back to the card â like document 08, section 8), `r<id>` reopen, `list` open cards, `po<offset>` / `pd<offset>` next page of open / done cards (8 per page). Every error reply ends with `(error.code)`.

Behaviour:

1. A text box and the buttons **my tasks**, **done list**, **me**, **ping** call the API with cURL (`Authorization: Bearer …`, `X-Bale-User-Id: TEST_BALE_ID`, `Accept: application/json`; no cookie jar).
2. The answer is rendered as a chat bubble with **inline buttons**, using the same `callback_data` strings as the future bot: card buttons `v<id>`, then `Done` `d<id>` / `Not done` `n<id>` / `Back` `list`.
3. The card view shows title, board / list, due state, description (Markdown escaped, truncated to 4096 UTF-16 units) and comments; the two buttons call `POST …/done` and `POST …/not-done` ; "Not done" first shows the note prompt (`BotLogic::askNote()`), the answer goes through `BotLogic::answerNote()`.
4. A collapsible **raw traffic** panel shows the last request and response (method, URL, headers **without the token**, status, body) and has a **copy as curl** button.
5. Error simulation switches: no token, wrong token, unknown Bale ID, invalid Bale ID, another user's card id — to walk through the whole error table.
6. No state on disk is required; a page reload starts a new "chat".

**Acceptance criteria**

- All 23 rows of the smoke matrix can be reproduced from the page (rows 17, 20–22 need the admin page or `occ`; row 23 with a cookie jar in the cURL options).
- Every error shows its `error.code`.
- The round trip list → detail → done / not-done → reopen works and is visible in the Deck web UI.

**Later phase (bot test with a real Bale account):** the same calls with a real Bale ID obtained through `getUpdates` — see [03, section 3](03-identity-mapping.md#3-how-a-user-gets-linked). This also checks assumption A8 (Bale IDs ≤ 15 digits).

## 7. Assumptions this document validates

| # | Assumption | Proven by |
| --- | --- | --- |
| A1 | Server runs Nextcloud 30–33 with the matching Deck version | Pre-check 1–3 |
| A2 | `'bot_api#ping'` resolves to `BotApiController` | Install step 7 |
| A3 | `Util::addScript('deckbot', 'deckbot-admin')` loads a plain `js/deckbot-admin.js` without a build step | Install step 6 |
| A4 | `IURLGenerator::getAbsoluteURL('/ocs/v2.php/apps/…')` is right also in a sub-directory installation | Install step 6 (compare with the URL the page calls) |
| A5 | A session cookie from a bot response does not log a client in when replayed | Row 23 |
| A6 | Administrators cannot edit another user's profile field in the web UI | Try it once |
| A7 | `occ migrations:migrate deckbot` exists (**disproven** on NC 32); `occ app:uninstall` keeps or drops the app tables (open) | Install step 4, section 2.2 |
| A8 | Bale user ids are ≤ 15 digits | `getUpdates` with a real account |
| A9 | `CardService::enrichCards()` never throws for accessible boards | Row 8 with several boards |
| A10 | `getRedirectUrlForCard()` returns a URL that opens the card | Row 11 |
| A11 | `IUserSession::setUser()` sends no login notification | Row 13 |
| A12 | Deleting a linked account leads to a `403` | Row 27 |

Everything proven here is written back into [06 — Security](06-security.md) and the `HANDOFF.md` fact tables. State after the first server (2026-12-20): A1, A2, A5, A11 proven; A9 holds for one account; A10 URL format known (browser check by the owner open); A7 first half disproven; A3, A4, A6, A8, A12 and the second half of A7 open — details in [HANDOFF, section 12](HANDOFF.md#12-assumptions-still-to-verify-on-the-server).
