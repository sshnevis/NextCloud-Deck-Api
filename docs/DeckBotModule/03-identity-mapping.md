# 03 — Identity mapping (Bale ID → Nextcloud account)

The bot only knows the **Bale ID** of the person it is talking to. The module has to find out which Nextcloud account that is, because Deck permissions and all writes are done in that person's name.

## 1. The idea

Reuse an existing profile field of every Nextcloud user: **"X (formerly Twitter)"**. Each staff member puts their numeric Bale ID into that field. The module searches for the account whose field equals the Bale ID sent by the bot.

No change to the Nextcloud database structure is needed, the field is visible to the user, and the administrator can see at a glance who is linked.

## 2. Facts about the profile field (verified in Nextcloud 30–33 source)

| Fact | Value |
| --- | --- |
| Where the user edits it | Settings → **Personal info** → section "Personal info" → **X (formerly Twitter)** |
| Internal property name | `twitter` (`OCP\Accounts\IAccountManager::PROPERTY_TWITTER`) |
| Where it is stored | Table `accounts_data`, one row per property: `uid`, `name` (`twitter`), `value` |
| Who can change it | The user themself in the web interface. **Assumption (A6, to be tried on the server):** administrators have no web interface to edit another user's profile fields; the controller that saves personal-info fields was not located in the source. If an administrator *can* set it, that is convenient for onboarding and does not weaken the model (administrators are trusted). |
| Validation when saving | Server side, in `OC\Accounts\AccountManager::sanitizePropertyTwitter()`: value must match `/^@?([a-zA-Z0-9_]{2,15})$/`; a leading `@` is removed; an empty value clears the field. Identical in Nextcloud 30, 31, 32 and 33. |
| Visibility | The field has its own visibility on the profile page (default: visible to logged-in accounts). The module reads the table directly, so **the visibility setting does not matter** for the lookup. |
| Public API to search by value | `IAccountManager::searchUsers('twitter', [$id])` exists, but it silently drops duplicates. The module therefore runs its own `SELECT uid FROM accounts_data WHERE name = 'twitter' AND value = ?` so that two accounts with the same value can be detected. |

**Consequences for the Bale ID**

- A plain numeric Bale ID such as `912345678` passes the validation unchanged: digits only, 2–15 characters. This is exactly what we need.
- Prefixed forms are **not** possible: `bale:912345678` contains a colon and is rejected; `bale_912345678` would pass only while the total stays ≤ 15 characters, which is too fragile.
- A Bale ID with more than 15 digits could not be stored in the field. Bale IDs are far below that today; if it ever happens, the manual mapping of Phase 3 is the way out.

## 3. How a user gets linked

1. The user finds out their Bale ID.
   - Later, with the real bot: they send `/start` and the bot answers with their ID.
   - Today, for testing: send any message to the bot once and read the ID from the update — `curl -s "https://tapi.bale.ai/bot<TOKEN>/getUpdates"` → `result[0].message.from.id`.
2. The user opens Nextcloud → Settings → Personal info → **X (formerly Twitter)** and enters **only the digits**, for example `912345678`.
3. The user saves (Nextcloud asks for the password to confirm).
4. From the next bot message on, the link works. There is no cache, no restart, no administrator action.

Recommended: the user also sets the visibility of that field to "Only visible to me" so the ID is not shown on their profile page. The ID alone does not allow anything without the bot token, but there is no reason to publish it.

In version 1 there is no administrator page to set the field for somebody else (and, per assumption A6, no core web interface for it either). For accounts that must be linked without the user's help (or with a value that the field rejects), Phase 3 adds a **manual mapping** in the admin page — the table `deckbot_identities` already exists in the schema for it.

## 4. Value format rules

| Rule | Example |
| --- | --- |
| Digits only, no spaces | `912345678` ✔ · `912 345 678` ✘ (rejected by Nextcloud) |
| No `@` needed; Nextcloud removes it anyway | `@912345678` → stored as `912345678` |
| No prefix, no username | `bale:912345678` ✘ · `sina_shiri` ✘ |
| Length 2–15 digits | `1` ✘ · `912345678` ✔ |
| The Bale **user id**, not a group chat id and not a username | private chat: `message.from.id` |

The bot must send exactly the same digits in `X-Bale-User-Id`. The module trims white space and a leading `@` before comparing; everything else must match.

## 5. Resolution algorithm

Runs on every API request in `IdentityService` (see [04](04-module-implementation.md)):

```
input: provider = "bale", externalId = value of header X-Bale-User-Id

1. normalize externalId
     strip white space and a leading "@"; must be 2–15 digits
     else → 400 invalid_bale_user_id (empty → 400 missing_bale_user_id)

2. explicit entry in deckbot_identities (administrator override; Phase 3)
     status "disabled" → 403 identity_disabled
     status "pending"  → 403 identity_pending
     status "active"   → use its uid, source = "manual"

3. otherwise: profile lookup
     SELECT uid FROM accounts_data WHERE name = 'twitter' AND value = externalId

     0 rows → 403 identity_not_linked
     >1 rows → 403 identity_ambiguous   (also written to the Nextcloud log with the uids)
     1 row   → uid, source = "profile"

4. load the account
     missing or disabled → 403 user_unavailable
     otherwise → ok; the request continues acting as this account
```

The lookup never returns a disabled account and never picks one of several accounts on its own. Error messages sent to the bot never contain user ids of other accounts.

## 6. Which cards count as "mine"

`GET /cards` returns a card if **all** of these hold:

| Level | Condition |
| --- | --- |
| Board | The person can see it: they own it, or it is shared with them, with one of their groups, or with a circle they belong to. Board is not archived and not deleted. |
| Card | There is an assignment for the person: their account is **assigned** to the card, or one of their groups is assigned to it. |
| Card | Card is not deleted; its list (Deck "stack") is not deleted. |
| `status=open` | Card is not archived and has no done timestamp. |
| `status=done` | Card has a done timestamp. |
| `status=all` | No further filter. |

Not included in version 1:

- Cards assigned only through a **circle** (resolving circle members is left for Phase 3).
- Cards without any assignee, even on the person's own board — "assigned to me" is the rule. If the team wants "everything on my own boards", that is a small extension of the query.
- Cards on archived boards.

Reading or changing a single card additionally goes through Deck's own permission checks, so a card id that was guessed or copied from another board gives `404 card_not_found`.

## 7. Edge cases

| Situation | Result |
| --- | --- |
| User changes the Bale ID in their profile | Next request uses the new value; nothing to clear |
| User clears the field | Next request → `403 identity_not_linked` |
| Two accounts contain the same Bale ID | `403 identity_ambiguous`; administrator removes the value from the wrong account |
| Linked account is disabled | `403 user_unavailable` |
| Linked account is deleted | Nextcloud removes its profile rows → `403 identity_not_linked` |
| Bale user id longer than 15 digits | Cannot be put into the field; needs the manual mapping (Phase 3) |
| Bot sends a group chat id | No account matches → `403 identity_not_linked`; the bot should not call the API for group chats at all |
| Deck is not enabled for the linked account | `503 deck_unavailable` |

## 8. Telegram (later)

Telegram user ids are **not** related to Bale ids: the same person has different numbers there. If the Telegram bot is added:

1. The bot sends a second header `X-Telegram-User-Id` instead of `X-Bale-User-Id`.
2. The module resolves it with provider `telegram` instead of `bale`. The `deckbot_identities` table already has a `provider` column and its unique index is `(provider, external_id)`.
3. The profile field cannot hold both numbers. The practical solution is the manual mapping of Phase 3, or a second profile field with free-text validation (for example "Organisation"). That decision can wait until the Bale path works.

## 9. Security of the link

The field is edited by the users themselves, so **a user could type the Bale ID of a colleague** and would then receive that colleague's tasks in their own Bale — and could mark them done. In exchange, Deck permissions still limit everything: the module always acts as the *account that was matched*, so a user can only reach cards that the matched account may already reach. The real damage is therefore limited to "wrong person reports the wrong tasks".

| Option | Protection | When |
| --- | --- | --- |
| A. Trust the field (default in version 1) | None; simple | Test phase and small trusted teams |
| B. Approve once (Phase 3) | First use of an unknown Bale ID creates a `pending` entry; an administrator approves it in the admin page; only then does `403 identity_pending` turn into success | Recommended for production |
| C. Manual mapping only (Phase 3) | Administrator enters every Bale ID; the profile field is not used | Teams where users should not manage anything |

The code path for B and C is already in the schema and in `IdentityService` (step 2 of the algorithm); only the admin page for it is missing.
