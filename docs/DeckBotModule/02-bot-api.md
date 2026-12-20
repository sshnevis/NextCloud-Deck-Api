# 02 — Bot API contract

This is the complete contract between the bot (or the Runner) and the `deckbot` app. The bot must be written against this document; nothing else about the module's internals is relevant to it.

- **Base URL:** `https://cloud.example.com/index.php/apps/deckbot/api/v1`
- **Protocol:** HTTPS only, JSON in and JSON out, UTF-8
- **Versioning:** additive changes inside `v1` (new optional fields) are allowed; clients **must ignore unknown fields**. Breaking changes will get a new prefix (`/api/v2`).

## 1. Authentication and identification

Every request carries two credentials:

| Header | Required | Value | Meaning |
| --- | --- | --- | --- |
| `Authorization` | yes, all endpoints | `Bearer <BOT_TOKEN>` | Identifies the **bot**. The token is created by a Nextcloud administrator (see [05](05-admin-settings-page.md)). |
| `X-Bale-User-Id` | yes, except `GET /ping` | 2–15 digits, e.g. `912345678` | Identifies the **person** the bot is talking to. Must be the Bale *user id* (`message.from.id` or `callback_query.from.id`), never a group chat id and never a username. |
| `Accept` | recommended | `application/json` | |

Do **not** use HTTP Basic authentication for this API: Nextcloud would try the credentials as a real login and count them as failed login attempts.

What happens on the server for each request (see [04](04-module-implementation.md)):

1. The bot token is checked (only its hash is stored).
2. The Bale ID is matched to a Nextcloud account (see [03](03-identity-mapping.md)).
3. For the rest of the request the app acts **as that account**. Everything it reads or writes is checked by Deck with that person's permissions, and everything it writes is recorded in that person's name.

## 2. Endpoints

| Method | Path | Bale ID | Purpose |
| --- | --- | --- | --- |
| `GET` | `/ping` | – | Connectivity and version check |
| `GET` | `/me` | required | Which Nextcloud account the Bale ID is linked to |
| `GET` | `/cards` | required | Cards assigned to the person |
| `GET` | `/cards/{cardId}` | required | One card with full description, attachments and comments |
| `POST` | `/cards/{cardId}/done` | required | Mark the card as done |
| `POST` | `/cards/{cardId}/not-done` | required | Record "not done" on the card |
| `POST` | `/cards/{cardId}/reopen` | required | Undo a mistaken "done" |

`POST` requests need no body except `/not-done` (optional note). Send `Content-Type: application/json` when a body is used.

### Rate limits

- At most **120 requests per minute** per client IP (the bot's server IP). A busy bot should cache lists for a few seconds rather than re-fetching for every button press.
- Repeated invalid tokens trigger Nextcloud's brute-force protection: responses get slower and are finally refused with HTTP 429.

## 3. Data types

### Card

Returned by every endpoint. List endpoints return the short form, `GET /cards/{cardId}` returns the full form (fields in the last section included).

| Field | Type | Description |
| --- | --- | --- |
| `id` | integer | Deck card id; used in all `/cards/{cardId}` calls |
| `title` | string | |
| `status` | `open` \| `done` \| `archived` | `done` = done timestamp set; `archived` = archived in Deck |
| `descriptionPreview` | string | First 280 characters of the description, whitespace collapsed |
| `dueDate` | string \| null | ISO 8601, UTC, e.g. `2026-12-20T10:00:00+00:00` |
| `dueState` | `overdue` \| `today` \| `future` \| `none` | Relative to the current time **in the person's Nextcloud timezone**; `none` = no due date |
| `doneAt` | string \| null | When the card was marked done |
| `createdAt`, `lastModified` | string | ISO 8601, UTC |
| `owner` | string | Nextcloud user id of the card owner |
| `board` | object | `{ "id": 3, "title": "Sales" }` |
| `stack` | object | `{ "id": 7, "title": "In progress" }` (Deck list) |
| `labels` | array | `[ { "id": 2, "title": "Urgent", "color": "FF0000" } ]`, color without `#` |
| `assignedUsers` | array | `[ { "type": "user", "id": "sina", "displayName": "Sina Shiri" } ]`; `type` is `user`, `group` or `circle` |
| `commentsCount` | integer | |
| `attachmentCount` | integer | |
| `canEdit` | boolean | Whether this person may mark the card done / not done (edit permission on the board) |
| `url` | string | Link that opens the card in the Deck web browser interface |

Only in the full form:

| Field | Type | Description |
| --- | --- | --- |
| `description` | string | Full description, Markdown as stored in Deck |
| `attachments` | array | `[ { "id": 5, "type": "deck_file", "name": "report.pdf", "filesize": 20480, "mimetype": "application/pdf", "createdAt": "…" } ]` |
| `comments` | array | Latest 20 comments, newest first: `[ { "id": 991, "actorId": "sina", "actorDisplayName": "Sina Shiri", "message": "…", "createdAt": "…" } ]` |

All timestamps are ISO 8601 in UTC. Unknown fields must be ignored.

## 4. Endpoints in detail

### `GET /ping`

Checks connectivity and the bot token. Does not need a Bale ID.

```json
{
  "status": "ok",
  "app": "deckbot",
  "appVersion": "0.1.1",
  "nextcloudVersion": "32.0.3",
  "deckVersion": "1.16.9",
  "deckEnabled": true,
  "serverTime": "2026-12-19T10:30:00+00:00"
}
```

`deckVersion` is `null` and `deckEnabled` is `false` when Deck is not installed/enabled.

### `GET /me`

Tells which account the Bale ID was linked to. Useful for the "you are not linked yet" message and for the Runner.

```json
{
  "user": { "uid": "sina", "displayName": "Sina Shiri" },
  "identity": {
    "provider": "bale",
    "externalId": "912345678",
    "source": "profile",
    "status": "active"
  }
}
```

### `GET /cards`

Query parameters:

| Name | Default | Values | Description |
| --- | --- | --- | --- |
| `status` | `open` | `open`, `done`, `all` | `open` = not done and not archived; `done` = done timestamp set; `all` = both plus archived |
| `limit` | `50` | 1–200 | Page size |
| `offset` | `0` | ≥ 0 | Page start |

Which cards are "mine" is defined in [03, section 6](03-identity-mapping.md#6-which-cards-count-as-mine).

**Order:** cards with a due date first (earliest due date first), then cards without a due date by last modification (newest first). The order is stable and identical on every database.

```json
{
  "status": "open",
  "total": 12,
  "limit": 50,
  "offset": 0,
  "cards": [
    {
      "id": 321,
      "title": "Prepare weekly report",
      "status": "open",
      "descriptionPreview": "Collect the numbers from the CRM and send them to the manager.",
      "dueDate": "2026-12-20T10:00:00+00:00",
      "dueState": "future",
      "doneAt": null,
      "createdAt": "2026-12-15T08:11:02+00:00",
      "lastModified": "2026-12-18T13:40:55+00:00",
      "owner": "manager",
      "board": { "id": 3, "title": "Sales" },
      "stack": { "id": 7, "title": "In progress" },
      "labels": [ { "id": 2, "title": "Urgent", "color": "FF0000" } ],
      "assignedUsers": [ { "type": "user", "id": "sina", "displayName": "Sina Shiri" } ],
      "commentsCount": 3,
      "attachmentCount": 1,
      "canEdit": true,
      "url": "https://cloud.example.com/index.php/apps/deck/card/321"
    }
  ]
}
```

`total` is the number of matching cards ignoring `limit`/`offset`, so the bot can page with `offset`.

### `GET /cards/{cardId}`

```json
{
  "card": {
    "id": 321,
    "title": "Prepare weekly report",
    "status": "open",
    "descriptionPreview": "Collect the numbers from the CRM and send them to the manager.",
    "dueDate": "2026-12-20T10:00:00+00:00",
    "dueState": "future",
    "doneAt": null,
    "createdAt": "2026-12-15T08:11:02+00:00",
    "lastModified": "2026-12-18T13:40:55+00:00",
    "owner": "manager",
    "board": { "id": 3, "title": "Sales" },
    "stack": { "id": 7, "title": "In progress" },
    "labels": [ { "id": 2, "title": "Urgent", "color": "FF0000" } ],
    "assignedUsers": [ { "type": "user", "id": "sina", "displayName": "Sina Shiri" } ],
    "commentsCount": 3,
    "attachmentCount": 1,
    "canEdit": true,
    "url": "https://cloud.example.com/index.php/apps/deck/card/321",
    "description": "Collect the numbers from the CRM and **send** them to the manager.\n\nTemplate: [report.odt](...)",
    "attachments": [
      { "id": 5, "type": "deck_file", "name": "report.odt", "filesize": 20480, "mimetype": "application/vnd.oasis.opendocument.text", "createdAt": "2026-12-15T08:15:00+00:00" }
    ],
    "comments": [
      { "id": 991, "actorId": "manager", "actorDisplayName": "The Manager", "message": "Please finish before Friday.", "createdAt": "2026-12-18T13:40:55+00:00" }
    ]
  }
}
```

### `POST /cards/{cardId}/done`

Marks the card as done (Deck's native done state). Needs edit permission on the board.

```json
{ "action": "done", "changed": true, "card": { "...full card object..." : "..." } }
```

`changed` is `false` when the card was already done — nothing is written in that case, the call is safe to repeat.

### `POST /cards/{cardId}/not-done`

Records that the person reports the task as **not done**. Optional body:

```json
{ "note": "Waiting for the finance department." }
```

| Step | Condition | Effect |
| --- | --- | --- |
| 1. Clear done | card was done **and** setting "also clear done" is on **and** the person can edit | Done timestamp is removed (card becomes `open`) |
| 2. Comment | always | A comment is added to the card in the person's name. Text comes from the admin setting (default: `❌ Reported as **not done** via {provider} by {user} on {datetime} UTC.`), The note (the text the person sends) goes where the template has `{note}`; a template without `{note}` is followed by the note, separated by an empty line. |
| 3. Label | a label title is configured **and** the person can edit | The label (e.g. `Not done`) is attached to the card. It is created on the board automatically if the person has manage rights there; otherwise the step is skipped. |

`note` is optional, limited to 1000 characters, control characters removed.

The steps run in this order and are not a transaction: if step 2 fails after step 1 ran, the card is open again without a comment, and the bot gets the error. Steps 1 and 3 are skipped (never an error) when the person cannot edit; a comment is always attempted.

```json
{
  "action": "not_done",
  "clearedDone": false,
  "comment": { "id": 1010, "actorId": "sina", "actorDisplayName": "Sina Shiri", "message": "❌ Reported as **not done** via Bale by Sina Shiri on 2026-12-19 10:31 UTC.\n\nWaiting for the finance department.", "createdAt": "2026-12-19T10:31:05+00:00" },
  "label": { "id": 9, "title": "Not done", "color": "CC0000" },
  "card": { "...full card object..." : "..." }
}
```

`label` is `null` when no label was configured or it could not be attached.

**This call is not idempotent:** every call adds a comment. The bot must protect against double taps itself (for example remove the buttons before calling).

### `POST /cards/{cardId}/reopen`

Removes the done timestamp of a card that was marked done by mistake. Needs edit permission.

```json
{ "action": "reopen", "changed": true, "card": { "...full card object..." : "..." } }
```

`changed` is `false` when the card was not done.

## 5. Errors

All errors use HTTP status codes and one JSON shape:

```json
{
  "error": {
    "code": "identity_not_linked",
    "message": "No Nextcloud account is linked to this messenger account.",
    "details": {}
  }
}
```

`code` is stable and meant for programmatic handling; `message` is English and for logs only — the bot should show its own Persian texts.

| HTTP | `code` | When it happens | What the bot should do |
| --- | --- | --- | --- |
| 400 | `missing_bale_user_id` | `X-Bale-User-Id` header missing or empty | Bot bug — fix the request |
| 400 | `invalid_bale_user_id` | Header is not 2–15 digits | Bot bug or wrong value sent |
| 400 | `invalid_request` | Bad query/body parameter (e.g. `status=foo`, note too long) | Bot bug |
| 401 | `missing_token` | No `Authorization: Bearer …` header | Bot configuration problem |
| 401 | `invalid_token` | Unknown or revoked bot token | Bot configuration problem; alert the administrator |
| 401 | `token_expired` | Token has an expiry date that passed | Ask the administrator for a new token |
| 403 | `identity_not_linked` | No Nextcloud account has this Bale ID in its profile | Tell the user how to get linked (see [03](03-identity-mapping.md#3-how-a-user-gets-linked)) |
| 403 | `identity_ambiguous` | More than one account claims this Bale ID | Tell the user an administrator has to fix it |
| 403 | `identity_pending` | *(Phase 3)* Link waits for administrator approval | Tell the user to wait |
| 403 | `identity_disabled` | *(Phase 3)* An administrator disabled the link | Tell the user to contact the administrator |
| 403 | `user_unavailable` | Linked account is disabled or deleted | Tell the user to contact the administrator |
| 403 | `edit_not_allowed` | Person may read the card but has no edit permission on its board | Explain that the board owner must grant "Can edit" |
| 404 | `card_not_found` | Unknown card id, deleted card, or card the person may not read | Refresh the list; do not retry the same id |
| 409 | `card_archived` | `done`/`reopen` on an archived card, or Deck reporting "card is archived" | Tell the user; refresh the list |
| 409 | `board_archived` | Deck reports that the board of the card is archived | Tell the user; refresh the list |
| 429 | – | Rate limit or brute-force protection; body may be empty | Back off, retry later |
| 503 | `deck_unavailable` | Deck app is not enabled for the person's account | Alert the administrator |
| 500 | `internal_error` | Unexpected server error (anything that is not one of the codes above); `details.requestId` carries Nextcloud's request id when the error came from the app's error handler | Log `details.requestId` if present, alert the administrator |

Two rules the bot can rely on:

- **404 hides 403 for reading:** a card the person is not allowed to see returns `card_not_found`, exactly like a card that does not exist.
- **403 `edit_not_allowed` only for writing:** reading works, changing does not. `canEdit: false` on the card predicts this.

## 6. Examples

Replace the host, token and Bale ID. Line continuations are for Git Bash / Linux shells.

```bash
BASE="https://cloud.example.com/index.php/apps/deckbot/api/v1"
TOKEN="PASTE-BOT-TOKEN"
BALE="912345678"

# 1. connectivity
curl -s -H "Authorization: Bearer $TOKEN" "$BASE/ping"

# 2. who am I
curl -s -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" "$BASE/me"

# 3. my open cards
curl -s -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" "$BASE/cards?status=open"

# 4. one card
curl -s -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" "$BASE/cards/321"

# 5. done
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" "$BASE/cards/321/done"

# 6. not done, with a note
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" \
     -H "Content-Type: application/json" -d '{"note":"Waiting for the finance department."}' \
     "$BASE/cards/321/not-done"

# 7. reopen
curl -s -X POST -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE" "$BASE/cards/321/reopen"

# expected error: unknown Bale ID
curl -s -i -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: 100000001" "$BASE/me"
```

## 7. How the bot is expected to use the API

This is a short preview for the Runner and the later bot documentation. It is based on [`docs/Bale-Api.md`](../Bale-Api.md).

| Bale event | Bot action |
| --- | --- |
| `message` with `/tasks` (or "تسک‌های من") in a **private** chat | `GET /cards?status=open`. Send a message with an inline keyboard, one button per card: `{"text": "<title>", "callback_data": "v<cardId>"}` |
| `callback_query` with `data = "v<cardId>"` | `GET /cards/<cardId>`. `editMessageText` the same message with the card text and buttons `d<cardId>` (Done), `n<cardId>` (Not done), `list` (Back) |
| `callback_query` with `data = "d<cardId>"` | `POST /cards/<cardId>/done`, then `editMessageText` to a confirmation without buttons |
| `callback_query` with `data = "n<cardId>"` | `POST /cards/<cardId>/not-done`, then `editMessageText` to a confirmation without buttons |
| Any error | Map `error.code` to a Persian message (table in section 5) |

Rules that come from the Bale API and must be respected by the bot:

- `X-Bale-User-Id` is `callback_query.from.id` / `message.from.id`. Ignore anything that is not a private chat (`message.chat.type !== "private"`).
- Call `answerCallbackQuery` after **every** inline button press.
- `callback_data` is limited to 1–64 bytes, so it only carries the action letter and the card id.
- Message text is limited to 4096 **UTF-16 code units**; truncate `description` accordingly.
- Bale Markdown needs a space around `*` and `_`; escape or strip Markdown characters from card titles.
