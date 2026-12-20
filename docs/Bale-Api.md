# Bale Bot API Reference

> **Audience:** Any AI or developer building a Bale Messenger bot in any language or project.  
> **Source:** Official Bale bot documentation (`bale-docs.html`, `_bale_raw_sections.md`), translated to English.  
> **Compatibility:** Based on the Telegram Bot API with Bale-specific differences. Prefer this document over Telegram docs when they conflict.

---

## How an AI should use this file

1. **Always call** `https://tapi.bale.ai/bot<token>/METHOD_NAME` over **HTTPS** (never `api.telegram.org`).
2. **File downloads:** `https://tapi.bale.ai/file/bot<token>/<file_path>` after `getFile`.
3. Prefer **JSON POST** for non-file calls; use **multipart/form-data** for uploads.
4. Receive updates via **webhook** (`setWebhook`) or **long polling** (`getUpdates`) — **never both at once**.
5. Store user and chat IDs as **64-bit signed integers** (values may exceed 2^31).
6. After **every** inline button press, call **`answerCallbackQuery`** (even with empty parameters).
7. Wallet payments: respond to `pre_checkout_query` within **10 seconds**, then wait for `message.successful_payment`.
8. Bale-only methods (not in standard Telegram libraries): **`askReview`**, **`inquireTransaction`** — call via raw HTTP.
9. Text in `sendMessage` uses **Bale Markdown** with mandatory spacing rules (see [sendMessage](#sendmessage)).
10. Use the [Method index](#method-index) and [Type index](#type-index) for quick lookup; each method table lists all official parameters.

---

## Quick start checklist

- [ ] Create bot via [@botfather](https://ble.ir/botfather) → receive token `123456789:ABC...`
- [ ] Verify: `GET https://tapi.bale.ai/bot<token>/getMe`
- [ ] Choose **one** update mode:
  - **Webhook:** HTTPS URL on port **443** or **88** → `setWebhook`
  - **Polling:** `deleteWebhook` → loop `getUpdates` with recalculated `offset`
- [ ] Handle each `Update` (at most one payload field): `message`, `edited_message`, `callback_query`, `pre_checkout_query`
- [ ] Reply with `sendMessage` / media methods; log errors when `ok === false`

### Minimal webhook handler

```
POST /webhook
body = JSON Update

if update.message:
  chat_id = update.message.chat.id
  text = update.message.text or ""
  if text == "/start":
    api("sendMessage", {chat_id, text: "Welcome"})
  else:
    api("sendMessage", {chat_id, text: "Got it"})
```

### Minimal API call

```http
POST https://tapi.bale.ai/bot<token>/sendMessage
Content-Type: application/json

{"chat_id": 123456, "text": "Hello"}
```

### Response envelope

Success:

```json
{"ok": true, "result": {}}
```

Failure:

```json
{"ok": false, "error_code": 400, "description": "...", "parameters": {"retry_after": 3}}
```

---

## Table of contents

1. [Creating a Bot](#creating-a-bot)
2. [Making Requests](#making-requests)
3. [Getting Updates](#getting-updates)
4. [Available Types](#available-types)
5. [Sending Files](#sending-files)
6. [Available Methods](#available-methods)
7. [Updating Messages](#updating-messages)
8. [Stickers](#stickers)
9. [Payments](#payments)
10. [Bale vs Telegram differences](#bale-vs-telegram-differences)
11. [Recipes and patterns](#recipes-and-patterns)
12. [Method index](#method-index)
13. [Type index](#type-index)

---

## Creating a Bot

To create a bot, chat with **@botfather** in Bale: [https://ble.ir/botfather](https://ble.ir/botfather).

When you create a bot, it receives a unique authentication token, for example:

```text
123456789:abcdIuZmK5qNEm2A1BhUaAg7MPJv1O9KCcBQB2ro
```

Keep the token secret. Do not commit it to public repositories or expose it under a web root.

---

## Making Requests

All Bale Bot API requests must use **HTTPS**:

```text
https://tapi.bale.ai/bot<token>/METHOD_NAME
```

Example:

```text
https://tapi.bale.ai/bot123456789:abcd.../getMe
```

**HTTP methods:** `GET` and `POST`.

**Parameter encodings (four supported):**

| Encoding | Usage |
| --- | --- |
| URL query string | Simple GET / small payloads |
| `application/x-www-form-urlencoded` | Form POST |
| `application/json` | Preferred for non-upload requests (**not** for file upload) |
| `multipart/form-data` | **File uploads** |

**File download URL:**

```text
https://tapi.bale.ai/file/bot<token>/<file_path>
```

Obtain `<file_path>` from the `File` object returned by `getFile`.

**Response:** JSON object with boolean `ok`.

| Field | Type | Description |
| --- | --- | --- |
| `ok` | Boolean | `true` if the request succeeded |
| `description` | String | Optional human-readable explanation |
| `result` | any | Present when `ok` is `true` |
| `error_code` | Integer | Present when `ok` is `false` |
| `parameters` | ResponseParameters | Optional; may contain `retry_after` for rate limits |

**General rules:**

- Method names are **case-insensitive**.
- All requests must use **UTF-8** encoding.
- Integer IDs may exceed 2^31; use **64-bit signed integer** or **64-bit float** storage (up to 52 significant bits documented for some fields).

---

## Getting Updates

Two mutually exclusive modes exist:

1. **`getUpdates`** — long polling
2. **Webhook** — HTTPS POST of serialized `Update` JSON to your URL

Received updates are stored on the server until the bot fetches them via one of the above methods. Currently, **the last 2000 updates are kept for 24 hours**.

Both modes deliver the same `Update` JSON object.

### Update

Represents an incoming update. One update is created for each event in chats and each user interaction with the bot. **At most one** optional payload field may be present per update (e.g. an update cannot contain both `message` and `callback_query`).

| Field | Type | Description |
| --- | --- | --- |
| `update_id` | Integer | Unique update identifier. Update IDs start at zero and increase sequentially. Especially useful with webhooks to ignore duplicates or recover correct ordering. |
| `message` | Message | *Optional.* New incoming message of any kind — text, photo, sticker, etc. |
| `edited_message` | Message | *Optional.* New version of a message previously sent to the bot. |
| `callback_query` | CallbackQuery | *Optional.* New incoming callback query. Sent when a user taps an inline keyboard button. `CallbackQuery.data` equals the value set when defining the button. |
| `pre_checkout_query` | PreCheckoutQuery | *Optional.* Sent before a wallet payment is finalized when the user pays via a money-request message. Contains all payment information for the bot to review. |

### getUpdates

Use this method to receive updates via **long polling**. Returns an array of `Update` objects.

> **Note:** To avoid duplicate updates, **recalculate `offset`** after each server response.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `offset` | Integer | Optional | Identifier of the first update to return. Must be **one greater** than the highest `update_id` among previously received updates. By default, updates starting with the earliest unconfirmed update are returned. Once `getUpdates` is called with an `offset` greater than an update's `update_id`, that update is considered confirmed. Negative offset is allowed: fetches updates from the end of the queue; **all previous updates are discarded**. |
| `limit` | Integer | Optional | Maximum number of updates to return. Accepted values: **1–100**. Default: **100**. |
| `timeout` | Integer | Optional | Duration in **seconds** to wait in long polling. If no update arrives within this period, an empty response is returned. Reduces request count and improves efficiency. |

### setWebhook

Sets an outgoing webhook URL where updates are delivered. When an update exists for the bot, an **HTTPS POST** is sent to the specified URL containing the serialized update JSON. Returns `true` on success.

> **Note:** Supported webhook **ports:** **443**, **88**.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `url` | String | **Required** | HTTPS URL where updates should be sent. Send an **empty string** to disable the webhook integration. |

### deleteWebhook

Use when switching back to `getUpdates`. Disables the webhook connection. Returns `true` on success. Takes no parameters.

### getWebhookInfo

Returns the current webhook status. Takes no parameters. On success, returns a `WebhookInfo` object. If the bot uses `getUpdates`, the returned object has an empty `url` field.

### WebhookInfo

| Field | Type | Description |
| --- | --- | --- |
| `url` | String | Webhook URL, or empty if no webhook is configured |

---

## Available Types

All data types used in API responses are JSON objects described below.

For integer storage, signed **32-bit** integers are sufficient unless otherwise noted. Some ID and size fields require **64-bit** storage (up to 52 significant bits).

**Optional fields** may be omitted from responses depending on context (e.g. `first_name` is present for private chats but may be absent for other chat types).



### User

Represents a Bale user or bot.

| Field | Type | Description |
| --- | --- | --- |
| `id` | Integer | *Optional.* May exceed 2^31; some languages may mis-parse it. Field has at most **52 significant bits** — use signed 64-bit integer or 64-bit float. |
| `is_bot` | Boolean | `true` if this user is a bot |
| `first_name` | String | First name of the user or bot |
| `last_name` | String | *Optional.* Last name |
| `username` | String | *Optional.* Username |
| `language_code` | String | *Optional.* IETF language tag |

### Chat

Represents a chat.

| Field | Type | Description |
| --- | --- | --- |
| `id` | Integer | Unique chat identifier. May exceed 2^31; use 64-bit storage (52 significant bits). |
| `type` | String | One of `private`, `group`, or `channel` |
| `title` | String | *Optional.* Title for groups or channels |
| `username` | String | *Optional.* Username for private chats or channels |
| `first_name` | String | *Optional.* Other party's first name in a private chat |
| `last_name` | String | *Optional.* Other party's last name in a private chat |

### ChatFullInfo

Full information about a chat.

| Field | Type | Description |
| --- | --- | --- |
| `id` | Integer | Unique chat identifier (64-bit storage recommended) |
| `type` | String | `private`, `group`, or `channel` |
| `title` | String | *Optional.* Group or channel title |
| `username` | String | *Optional.* Username |
| `first_name` | String | *Optional.* Private chat counterpart first name |
| `last_name` | String | *Optional.* Private chat counterpart last name |
| `photo` | ChatPhoto | *Optional.* Chat photo |
| `bio` | String | *Optional.* "About me" text in a private chat |
| `description` | String | *Optional.* Group or channel description |
| `invite_link` | String | *Optional.* Invite link if the bot can access it |
| `linked_chat_id` | String | *Optional.* Unique identifier of the linked discussion group for a channel, if any |

### Message

Represents a message.

| Field | Type | Description |
| --- | --- | --- |
| `message_id` | Integer | Unique message identifier within this chat |
| `from` | User | *Optional.* Sender. Empty for channel posts. |
| `date` | Integer | Date the message was sent (Unix timestamp) |
| `chat` | Chat | Chat the message belongs to |
| `sender_chat` | Chat | *Optional.* Set when the message is sent on behalf of a chat and the real sender is hidden (e.g. channel posts). For compatibility, `from` contains a dummy value in this case. |
| `forward_from` | User | *Optional.* For forwarded messages: original sender |
| `forward_from_chat` | Chat | *Optional.* For forwarded messages: original chat (anonymous channel admins) |
| `forward_from_message_id` | Integer | *Optional.* Original message ID in the channel, for messages forwarded from channels |
| `forward_date` | Integer | *Optional.* Original send date (Unix timestamp) for forwarded messages |
| `reply_to_message` | Message | *Optional.* Message this message replies to. Note: nested `reply_to_message` is **not** populated inside this field. |
| `edit_date` | Integer | *Optional.* Last edit date (Unix timestamp) |
| `media_group_id` | String | *Optional.* Unique identifier of an album this message belongs to |
| `text` | String | *Optional.* UTF-8 text for text messages |
| `entities` | Array of MessageEntity | *Optional.* Special entities in text (mentions, bot commands) |
| `animation` | Animation | *Optional.* Animation info. When set, `document` is also set for backward compatibility. |
| `audio` | Audio | *Optional.* Audio file info |
| `document` | Document | *Optional.* General file info |
| `photo` | Array of PhotoSize | *Optional.* Available photo sizes |
| `sticker` | Sticker | *Optional.* Sticker info |
| `video` | Video | *Optional.* Video info |
| `voice` | Voice | *Optional.* Voice message info |
| `caption` | String | *Optional.* Caption for animation, audio, document, photo, video, or voice |
| `caption_entities` | Array of MessageEntity | *Optional.* Special entities in the caption |
| `contact` | Contact | *Optional.* Shared contact |
| `location` | Location | *Optional.* Shared location |
| `new_chat_members` | Array of User | *Optional.* New members added to the group (may include the bot) |
| `left_chat_member` | User | *Optional.* Member removed or who left (may be the bot) |
| `invoice` | Invoice | *Optional.* Money request or crowdfunding message |
| `successful_payment` | SuccessfulPayment | *Optional.* Successful payment receipt |
| `web_app_data` | WebAppData | *Optional.* Service message with data from a Mini App |
| `reply_markup` | InlineKeyboardMarkup | *Optional.* Inline keyboard attached to the message |

### MessageId

| Field | Type | Description |
| --- | --- | --- |
| `message_id` | Integer | Unique message identifier |

### MessageEntity

Represents a special entity in message text (e.g. @username, /command).

| Field | Type | Description |
| --- | --- | --- |
| `type` | String | Currently one of `mention` or `bot_command` |
| `offset` | Integer | Start position in UTF-16 code units |
| `length` | Integer | Length in UTF-16 code units |

### PhotoSize

One size of a photo or sticker/file thumbnail.

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier for download or reuse |
| `file_unique_id` | String | Unique file identifier stable over time and across bots; **cannot** be used to download |
| `width` | Integer | Photo width |
| `height` | Integer | Photo height |
| `file_size` | Integer | *Optional.* File size in bytes |

### Animation

Animation file (GIF or H.264/MPEG-4 AVC video without sound).

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |
| `width` | Integer | Video width |
| `height` | Integer | Video height |
| `duration` | Integer | Duration in seconds |
| `thumbnail` | PhotoSize | *Optional.* Animation thumbnail |
| `file_name` | String | *Optional.* Original animation name |
| `mime_type` | String | *Optional.* MIME type |
| `file_size` | Integer | *Optional.* Size in bytes (may exceed 2^31; use 64-bit) |

### Audio

Audio file (music).

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |
| `duration` | Integer | Duration in seconds |
| `title` | String | *Optional.* Title |
| `file_name` | String | *Optional.* Original filename |
| `mime_type` | String | *Optional.* MIME type |
| `file_size` | Integer | *Optional.* Size in bytes (64-bit if large) |

### Document

General file (not photo, voice, or audio message).

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |
| `thumbnail` | PhotoSize | *Optional.* Document thumbnail |
| `file_name` | String | *Optional.* Original filename |
| `mime_type` | String | *Optional.* MIME type |
| `file_size` | Integer | *Optional.* Size in bytes (64-bit if large) |

### Video

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |
| `width` | Integer | Video width |
| `height` | Integer | Video height |
| `duration` | Integer | Duration in seconds |
| `file_name` | String | *Optional.* Original filename |
| `mime_type` | String | *Optional.* MIME type |
| `file_size` | Integer | *Optional.* Size in bytes (64-bit if large) |

### Voice

Voice message.

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |

### Contact

| Field | Type | Description |
| --- | --- | --- |
| `phone_number` | String | Contact phone number |
| `first_name` | String | First name |
| `last_name` | String | *Optional.* Last name |
| `user_id` | Integer | *Optional.* Contact's Bale user ID (32-bit) |

### Location

| Field | Type | Description |
| --- | --- | --- |
| `longitude` | Float | Longitude |
| `latitude` | Float | Latitude |

### Invoice

Money request or crowdfunding message.

| Field | Type | Description |
| --- | --- | --- |
| `title` | String | Message title |
| `description` | String | Message description |
| `total_amount` | Integer | Total amount of the request |

### File

Ready-to-download file. Download via `https://tapi.bale.ai/file/bot<token>/<file_path>`.

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |
| `file_size` | Integer | *Optional.* Size in bytes (64-bit if large) |
| `file_path` | String | *Optional.* Path for download URL |

### ReplyKeyboardMarkup

Custom reply keyboard.

| Field | Type | Description |
| --- | --- | --- |
| `keyboard` | Array of Array of KeyboardButton | Rows of buttons |

### KeyboardButton

Reply keyboard button. Plain strings may be used instead for simple text buttons.

| Field | Type | Description |
| --- | --- | --- |
| `text` | String | Button label; sent as message text if no optional fields are used |
| `request_contact` | Boolean | *Optional.* If `true`, sends user's contact on press |
| `request_location` | Boolean | *Optional.* If `true`, opens map to send location |
| `web_app` | WebAppInfo | *Optional.* Mini App opened on press |

### InlineKeyboardMarkup

Inline keyboard shown below the message.

| Field | Type | Description |
| --- | --- | --- |
| `inline_keyboard` | Array of Array of InlineKeyboardButton | Rows of inline buttons |

### InlineKeyboardButton

Inline button. **Use only one** optional field per button.

| Field | Type | Description |
| --- | --- | --- |
| `text` | String | Button label |
| `url` | String | *Optional.* URL opened on press |
| `callback_data` | String | *Optional.* Data sent to bot in callback query; **1–64 bytes** |
| `web_app` | WebAppInfo | *Optional.* Mini App opened on press |
| `copy_text` | CopyTextButton | *Optional.* Copies specified text on press |

### ReplyKeyboardRemove

Removes the custom reply keyboard. Custom keyboards persist until replaced.

| Field | Type | Description |
| --- | --- | --- |
| `remove_keyboard` | true | Requests clients to remove the custom keyboard |

### CallbackQuery

Incoming callback from an inline keyboard button. If the button was attached to a bot message, `message` is present.

> **Important:** After the user presses an inline button, the button stays in a loading state until **`answerCallbackQuery`** is called — **always call it**, even without optional parameters.

| Field | Type | Description |
| --- | --- | --- |
| `id` | String | Unique query identifier |
| `from` | User | Sender |
| `message` | Message | *Optional.* Message the button was attached to. Content may be unavailable for very old messages. |
| `data` | String | *Optional.* Button callback data. The message may no longer have a button with this data. |

### WebAppData

Data sent from a Mini App to the bot.

| Field | Type | Description |
| --- | --- | --- |
| `data` | String | Data from the Mini App. **May be forged** — do not trust without validation. |

### WebAppInfo

| Field | Type | Description |
| --- | --- | --- |
| `url` | String | Mini App HTTPS URL |

### CopyTextButton

Inline button that copies text.

| Field | Type | Description |
| --- | --- | --- |
| `text` | String | Text to copy; **1–256 characters** |

### ChatMember

Information about a chat member. Four variants:

- `ChatMemberOwner` (`status`: `"creator"`)
- `ChatMemberAdministrator` (`status`: `"administrator"`)
- `ChatMemberMember` (`status`: `"member"`)
- `ChatMemberRestricted` (`status`: `"restricted"`)

#### ChatMemberOwner

| Field | Type | Description |
| --- | --- | --- |
| `status` | String | Always `"creator"` |
| `user` | User | User info |

#### ChatMemberAdministrator

| Field | Type | Description |
| --- | --- | --- |
| `status` | String | Always `"administrator"` |
| `user` | User | User info |
| `can_delete_messages` | Boolean | Can delete others' messages |
| `can_manage_video_chats` | Boolean | Can manage video chats |
| `can_restrict_members` | Boolean | Can ban/restrict members |
| `can_promote_members` | Boolean | Can promote admins with limited rights |
| `can_change_info` | Boolean | Can change chat title, photo, settings |
| `can_invite_users` | Boolean | Can invite users |
| `can_post_stories` | Boolean | Can post channel stories |
| `can_post_messages` | Boolean | *Optional.* Channels: can post messages |
| `can_edit_messages` | Boolean | *Optional.* Channels: can edit others' messages |
| `can_pin_messages` | Boolean | *Optional.* Groups: can pin messages |

#### ChatMemberMember

| Field | Type | Description |
| --- | --- | --- |
| `status` | String | Always `"member"` |
| `user` | User | User info |

#### ChatMemberRestricted

Supergroup member with restrictions.

| Field | Type | Description |
| --- | --- | --- |
| `status` | String | Always `"restricted"` |
| `user` | User | User info |
| `is_member` | Boolean | `true` if currently in the group |
| `can_send_messages` | Boolean | Can send text messages |
| `can_send_audios` | Boolean | Can send audio files |
| `can_send_documents` | Boolean | Can send documents |
| `can_send_photos` | Boolean | Can send photos |
| `can_send_videos` | Boolean | Can send videos |
| `can_change_info` | Boolean | Can change group title/photo |
| `can_invite_users` | Boolean | Can invite users |
| `can_pin_messages` | Boolean | Can pin messages |

### ChatPhoto

| Field | Type | Description |
| --- | --- | --- |
| `small_file_id` | String | Small chat photo (160×160); valid until photo changes |
| `small_file_unique_id` | String | Unique small photo ID (not for download) |
| `big_file_id` | String | Big chat photo (640×640); valid until photo changes |
| `big_file_unique_id` | String | Unique big photo ID (not for download) |

### ResponseParameters

| Field | Type | Description |
| --- | --- | --- |
| `retry_after` | Integer | *Optional.* Seconds to wait after rate limit before retrying |

### InputMedia

Union type for media group items: `InputMediaPhoto`, `InputMediaVideo`, `InputMediaAnimation`, `InputMediaAudio`, `InputMediaDocument`.

**`media` field (all InputMedia types):** one of:

1. **`file_id`** string — reuse file on Bale servers (recommended)
2. **HTTP URL** — Bale downloads and sends
3. **`attach://<file_attach_name>`** — upload via multipart/form-data with that field name

#### InputMediaPhoto

| Field | Type | Description |
| --- | --- | --- |
| `type` | String | Must be `photo` |
| `media` | String | Photo to send (see rules above) |
| `caption` | String | *Optional.* Caption, 0–1024 characters |

#### InputMediaVideo

| Field | Type | Description |
| --- | --- | --- |
| `type` | String | Must be `video` |
| `media` | String | Video to send |
| `thumbnail` | InputFile or String | *Optional.* JPEG thumbnail &lt;200 KB, width/height ≤320. Ignored unless uploaded via multipart. Use `attach://name` if uploaded. Thumbnails cannot be reused by `file_id`. |
| `caption` | String | *Optional.* 0–1024 characters |
| `width` | Integer | *Optional.* Video width |
| `height` | Integer | *Optional.* Video height |
| `duration` | Integer | *Optional.* Duration in seconds |

#### InputMediaAnimation

| Field | Type | Description |
| --- | --- | --- |
| `type` | String | Must be `animation` |
| `media` | String | Animation to send |
| `thumbnail` | InputFile or String | *Optional.* Same thumbnail rules as video |
| `caption` | String | *Optional.* 0–1024 characters |
| `width` | Integer | *Optional.* Width |
| `height` | Integer | *Optional.* Height |
| `duration` | Integer | *Optional.* Duration in seconds |

#### InputMediaAudio

| Field | Type | Description |
| --- | --- | --- |
| `type` | String | Must be `audio` |
| `media` | String | Audio to send |
| `thumbnail` | InputFile or String | *Optional.* Same thumbnail rules |
| `caption` | String | *Optional.* 0–1024 characters |
| `duration` | Integer | *Optional.* Duration in seconds |
| `title` | String | *Optional.* Audio title |

#### InputMediaDocument

| Field | Type | Description |
| --- | --- | --- |
| `type` | String | Must be `document` |
| `media` | String | Document to send |
| `thumbnail` | InputFile or String | *Optional.* Same thumbnail rules |
| `caption` | String | *Optional.* 0–1024 characters |

### InputFile

File content uploaded via **multipart/form-data**, same as browser file upload.

### Sticker

| Field | Type | Description |
| --- | --- | --- |
| `file_id` | String | File identifier |
| `file_unique_id` | String | Unique identifier (not for download) |
| `type` | String | `regular` or `mask` |
| `width` | Integer | Sticker width |
| `height` | Integer | Sticker height |
| `file_size` | Integer | *Optional.* Size in bytes |

### StickerSet

| Field | Type | Description |
| --- | --- | --- |
| `name` | String | Sticker set name |
| `title` | String | Sticker set title |
| `stickers` | Array of Sticker | All stickers in the set |
| `thumbnail` | PhotoSize | *Optional.* Set thumbnail (.WEBP, .TGS, or .WEBM) |

### LabeledPrice

| Field | Type | Description |
| --- | --- | --- |
| `label` | String | Product or service label |
| `amount` | Integer | Price in **Rials** (integer) |

### PreCheckoutQuery

Payment info the bot must approve via `answerPreCheckoutQuery` **before** completion. Wallet payments only.

> Receiving this update does **not** mean payment succeeded — wait for `SuccessfulPayment` in a message.

| Field | Type | Description |
| --- | --- | --- |
| `id` | String | Unique transaction identifier |
| `from` | User | Payer |
| `currency` | String | Price unit: **IRR** (Rial) |
| `total_amount` | Integer | Total price |
| `invoice_payload` | String | Payload from `sendInvoice` |

### SuccessfulPayment

| Field | Type | Description |
| --- | --- | --- |
| `currency` | String | **IRR** (Rial) |
| `total_amount` | Integer | Total price |
| `invoice_payload` | String | Payload from `sendInvoice` |
| `telegram_payment_charge_id` | String | Unique payment ID; for wallet payments equals `PreCheckoutQuery.id` |
| `provider_payment_charge_id` | String | Wallet transaction tracking number for Bale wallet payments |

### Transaction

Returned by `inquireTransaction`.

| Field | Type | Description |
| --- | --- | --- |
| `id` | String | Unique transaction identifier |
| `status` | String | `pending` — processing; `paid` — success; `failed` — failed; `rejected` — rejected by bot |
| `userID` | Integer | Payer user ID |
| `amount` | Integer | Amount in **Rials** |
| `createdAt` | Integer | Creation time (Unix timestamp or similar) |



---

## Sending Files

Three ways to send files (photos, stickers, audio, media, etc.):

1. **`file_id`** — file already on Bale servers; pass as parameter (no size limit for resend).
2. **HTTP URL** — Bale downloads and sends. Max **5 MB** for photos, **20 MB** for other types via URL.
3. **multipart/form-data POST** — browser-style upload. Max **10 MB** for photos, **50 MB** for other types.

### Sending by file_id

- **Cannot change file type** when resending (video cannot become photo, etc.).
- **Thumbnails cannot be resent.**
- Resending a photo by `file_id` sends **all sizes**.
- `file_id` is **unique per bot** and cannot be transferred between bots.
- One file may have **multiple valid `file_id` values** even for the same bot.

### Sending by URL

- File must have correct **MIME type** (e.g. `audio/mpeg` for `sendAudio`).
- **`sendDocument` via URL:** only **GIF, PDF, ZIP** are supported.
- **`sendVoice` via URL:** must be `audio/ogg`, max **1 MB**. Voice messages **1–20 MB** are sent as documents.
- Other URL behavior may work but is **not guaranteed**.



---

## Available Methods

Method names are **case-insensitive**. Both `GET` and `POST` are supported. Use query string, form-urlencoded, JSON, or multipart as described in [Making Requests](#making-requests).

Successful calls return JSON with the method-specific object in `result`.

### getMe

Simple token test. **No parameters.** Returns basic bot info as a `User` object.

### sendMessage

Sends text messages. Returns the sent `Message` on success.

#### Bale Markdown formatting

All outgoing text is formatted as **Markdown**:

| Style | Syntax | Rule |
| --- | --- | --- |
| **Bold** | `* text *` | Space **before** first `*` and **after** last `*` |
| *Italic* | `_ text _` | Space **before** first `_` and **after** last `_` |
| Link | `[label](url)` | **No space** between `]` and `(` |
| Instant view | `` ```[text]details``` `` | Text in brackets, details after, wrapped in triple backticks |

Example link: `[Read more](https://example.com)`

Example instant view: `` ```[Title]Extra details shown on tap``` ``

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat ID or channel `@username` |
| `text` | String | **Required** | Message text, **1–4096** characters |
| `reply_to_message_id` | Integer | Optional | ID of message being replied to |

> **Length counting:** the 4096-character limit is counted in **UTF-16 code units** (same as `MessageEntity` offset/length), not Unicode codepoints — an emoji outside the BMP counts as **2**. Emoji-heavy text can therefore exceed the limit and make the send fail with no obvious cause; count UTF-16 units (e.g. `strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')) / 2` in PHP) before sending long text.
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI (JSON-serialized) |

### forwardMessage

Forwards any message type. Returns the sent `Message`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat or `@channelusername` |
| `from_chat_id` | Integer or String | **Required** | Chat where the original message was sent |
| `message_id` | Integer | **Required** | Message ID in `from_chat_id` |

### copyMessage

Copies messages without a forward link. Service messages and payment receipts **cannot** be copied. Returns `MessageId` on success.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat or `@channelusername` |
| `from_chat_id` | Integer or String | **Required** | Source chat |
| `message_id` | Integer | **Required** | Message ID in source chat |

### sendPhoto

Sends photos. Returns the sent `Message`.

> **Source documentation quirk:** Some Persian doc mirrors incorrectly list `from_chat_id` as required (copied from `forwardMessage`). The actual parameters are **`chat_id`** and **`photo`** (required), plus optional fields below.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat or `@channelusername` |
| `photo` | InputFile or String | **Required** | `file_id`, HTTP URL, or multipart upload |
| `caption` | String | Optional | Caption, 0–4096 characters (also when resending by `file_id`) |
| `reply_to_message_id` | Integer | Optional | Reply target message ID |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendAudio

Sends audio files for the **music player** (.MP3 or .M4A). Max **50 MB** (may change). For **voice notes**, use `sendVoice`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `audio` | InputFile or String | **Required** | Audio file |
| `caption` | String | Optional | 0–4096 characters |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendDocument

Sends general files. Max **50 MB** (may change).

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `document` | InputFile or String | **Required** | File to send |
| `caption` | String | Optional | 0–4096 characters |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendVideo

Sends MPEG4 video (other formats may be sent as document). Max **50 MB**.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `video` | InputFile or String | **Required** | Video file |
| `caption` | String | Optional | 0–4096 characters after entity parsing |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendAnimation

Sends GIF or H.264/MPEG-4 AVC without sound. Max **50 MB**.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `animation` | InputFile or String | **Required** | Animation file |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendVoice

Sends voice messages. Max **50 MB**.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `voice` | InputFile or String | **Required** | Voice file |
| `caption` | String | Optional | 0–4096 characters |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendMediaGroup

Sends albums of photos, videos, documents, or audio. Documents and audio can only be grouped with the same type. Returns array of sent `Message` objects.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `media` | Array of InputMediaPhoto, InputMediaVideo, InputMediaDocument, InputMediaAudio | **Required** | JSON-serialized media items |
| `reply_to_message_id` | Integer | Optional | Reply target |

### sendLocation

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `latitude` | Float | **Required** | Latitude |
| `longitude` | Float | **Required** | Longitude |
| `horizontal_accuracy` | Float | Optional | Location uncertainty radius in meters, **0–1500** |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendContact

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `phone_number` | String or Integer | **Required** | Contact phone number |
| `first_name` | String | **Required** | First name |
| `last_name` | String | Optional | Last name |
| `reply_to_message_id` | Integer | Optional | Reply target |
| `reply_markup` | InlineKeyboardMarkup, ReplyKeyboardMarkup, or ReplyKeyboardRemove | Optional | Extra UI |

### sendChatAction

Shows a typing/upload status for up to **6 seconds**. Use when the bot will respond with noticeable delay.

**`action` values:** `typing`, `upload_photo`, `record_video`, `upload_video`, `record_voice`, `upload_voice`, `choose_sticker`

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `action` | String | **Required** | One of the action values above |

### getFile

Returns basic file info for download. Max downloadable size **20 MB**. Download link valid ~**1 hour**; call again after expiry.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `file_id` | String | **Required** | File to look up |

### answerCallbackQuery

Responds to inline button callbacks. Returns `true` on success.

> Added to Bale clients from **Khordad 1404**. If `callback_query_id` **starts with `1`**, the client is old and does not support this — send a regular message instead.

> **Always call** after inline button press to clear loading state.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `callback_query_id` | String | **Required** | Callback query ID |
| `text` | String | Optional | Notification text, **0–200** characters. Empty = dismiss loading only |
| `show_alert` | Boolean | Optional | If `true`, show as alert; else toast at top |

### askReview

Requests the user to rate/review the bot (**Bale-only**; not in Telegram libraries). Shows a review form in the client. Returns `true` on success.

Available from **Aban 1404** on newer clients. Older clients ignore it. Server may apply rate limits — form display is not guaranteed. User must be on the bot or Mini App page. Best used after successful service; prefer returning users over brand-new users.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `user_id` | Integer | **Required** | User to show the review form |
| `delay_seconds` | Integer | **Required** | Delay in seconds before showing the form |

### banChatMember

Bans a user in a group or channel. Banned users cannot rejoin via invite links until unbanned. Bot must be admin. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target group or `@channelusername` |
| `user_id` | Integer | **Required** | Target user |

### unbanChatMember

Unbans a user. Does not re-add them automatically; they may join via invite link. Bot must be admin. By default ensures user is **not** a member (removes if present). Use `only_if_banned` to avoid removal. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target group or channel |
| `user_id` | Integer | **Required** | Target user |
| `only_if_banned` | Boolean | Optional | Do nothing if user is not banned |

### promoteChatMember

Promotes or demotes a user. Bot must be admin with sufficient rights. To demote, set **all** boolean flags to `false`. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `user_id` | Integer | **Required** | Target user |
| `can_change_info` | Boolean | Optional | Admin can change chat info |
| `can_post_messages` | Boolean | Optional | Can post (channels) |
| `can_edit_messages` | Boolean | Optional | Can edit messages |
| `can_delete_messages` | Boolean | Optional | Can delete messages |
| `can_manage_video_chats` | Boolean | Optional | Can manage video chats |
| `can_invite_users` | Boolean | Optional | Can invite users |
| `can_restrict_members` | Boolean | Optional | Can restrict/ban members |
| `can_promote_members` | Boolean | Optional | Can promote admins with limited rights (see `ChatMemberAdministrator`) |
| `can_post_stories` | Boolean | Optional | Can post channel stories |
| `can_pin_messages` | Boolean | Optional | Can pin messages (groups) |

### setChatPhoto

Sets a new chat photo. Not for private chats. Bot must be admin. Photo via **multipart/form-data**. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `photo` | InputFile | **Required** | New chat photo upload |

### leaveChat

Bot leaves a group or channel. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Chat to leave |

### getChat

Returns up-to-date chat info as `ChatFullInfo`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |

### getChatAdministrators

Returns array of `ChatMember` administrators.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |

### getChatMembersCount

Returns member count as integer.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |

### getChatMember

Returns `ChatMember` for one user. Bot must be admin.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `user_id` | Integer | **Required** | Target user |

### pinChatMessage

Pins a message. Non-private chats: bot must be admin with `can_pin_messages`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `message_id` | Integer | **Required** | Message to pin |

### unPinChatMessage

Unpins one message. Same admin requirements.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `message_id` | Integer | **Required** | Message to unpin |

### unpinAllChatMessages

Unpins all messages. Same admin requirements.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |

### setChatTitle

Changes group title. Not for private chats.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `title` | String | **Required** | New title |

### setChatDescription

Changes group or channel description. Bot needs appropriate rights.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `description` | String | **Required** | New description |

### deleteChatPhoto

Deletes chat photo. Not for private chats.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |

### createChatInviteLink

Creates a new group invite link.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |

### revokeChatInviteLink

Revokes an invite link; a new link is created and returned.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `invite_link` | String | **Required** | Invite link to revoke |

### exportChatInviteLink

Creates a new primary invite link, revoking the previous one if it existed.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |



---

## Updating Messages

Edit existing messages instead of sending new ones — useful for inline keyboards and reducing clutter.

### editMessageText

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `message_id` | Integer | **Required** | Message to edit |
| `text` | String | **Required** | New text, 1–4096 characters |
| `reply_markup` | InlineKeyboardMarkup | Optional | New inline keyboard |

### editMessageCaption

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `message_id` | Integer | **Required** | Message to edit |
| `caption` | String | Optional | New caption, up to 4096 characters |
| `reply_markup` | InlineKeyboardMarkup | Optional | New inline keyboard |

### editMessageReplyMarkup

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `message_id` | Integer | **Required** | Message to edit |
| `reply_markup` | InlineKeyboardMarkup | Optional | New inline keyboard |

### deleteMessage

Deletes a message (including service messages) subject to:

- Message must be **less than 48 hours** old
- Bot can delete **outgoing** messages in private chats and groups
- Bot can delete **incoming** messages in **private** chats
- Bot **admin** in groups: can delete any message
- Bot with **`can_delete_messages`** in channels: can delete any message

Returns `true` on success.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `message_id` | Integer | **Required** | Message to delete |



---

## Stickers

### uploadStickerFile

Uploads a sticker file for later use in `createNewStickerSet` / `addStickerToSet` (reusable). Returns uploaded `File`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `user_id` | Integer | **Required** | Owner user ID |
| `sticker` | InputFile | **Required** | .WEBP, .PNG, .TGS, or .WEBM |

### createNewStickerSet

Creates a new sticker set owned by the user. Bot can edit the set. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `user_id` | Integer | **Required** | Owner user ID |
| `name` | String | **Required** | Short name: English letters, digits, `_`; must start with letter; no consecutive `__`; must end with `_by_<botusername>_` (username case-sensitive); 1–64 chars |
| `title` | String | **Required** | Set title, 1–64 characters |
| `sticker` | Array of InputSticker | **Required** | JSON list of **1–50** stickers |

> **`InputSticker`:** Referenced by sticker methods but not fully documented in the Persian API pages. Follow Telegram-compatible sticker upload patterns and fields used by your HTTP client.

### addStickerToSet

Adds a sticker to a bot-created set. Format must match existing stickers. Limits: emoji sets **200**, video sets **50**, regular sets **120**. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `user_id` | Integer | **Required** | Set owner user ID |
| `name` | String | **Required** | Sticker set name |
| `sticker` | InputSticker | **Required** | JSON object for the new sticker; no-op if identical sticker already exists |



---

## Payments

Bots can send **money request** messages. Users pay via **Bale Wallet** only.

Set **`provider_token`** in `sendInvoice` to the wallet payment token from [@botfather](https://ble.ir/botfather). After payment, funds are credited to the developer's bot wallet immediately.

**Test token** (no real transfer):

```text
WALLET-TEST-1111111111111111
```

> **Recent change:** Card-to-card money requests were **removed**. Wallet is the only official, stable payment method.

For support, contact Bale support via the **Bots** section: [https://ble.ir/supportbot](https://ble.ir/supportbot)

### Electronic Wallet

Bale provides electronic wallets (personal, business, organizational) for micro-payments and transactions. Wallet payments avoid card entry per purchase. Developer-facing wallet API features include: all bank card compatibility, transaction inquiry, refunds, automatic receipts, instant deposit/withdrawal, and revenue sharing.

### sendInvoice

Sends a money request / purchase invoice. Returns the sent `Message`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `chat_id` | String or Integer | **Required** | Target chat |
| `title` | String | **Required** | Product name, 1–32 characters |
| `description` | String | **Required** | Product description, 1–255 characters |
| `payload` | String | **Required** | Bot-defined invoice payload, 1–128 bytes; not shown to user; returned in `SuccessfulPayment` |
| `provider_token` | String | **Required** | Wallet token from @botfather |
| `prices` | Array of LabeledPrice | **Required** | JSON price breakdown; **sum = total** in Rials |
| `photo_url` | String | Optional | Product image URL for the invoice |
| `reply_to_message_id` | Integer | Optional | Message being replied to |

### createInvoiceLink

Creates a wallet payment link string for **Mini Apps** (see Mini App `openInvoice` docs). Returns the link string.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `title` | String | **Required** | Product name, 1–32 characters |
| `description` | String | **Required** | Description, 1–255 characters |
| `payload` | String | **Required** | Bot payload, 1–128 bytes |
| `provider_token` | String | **Required** | Wallet token |
| `prices` | Array of LabeledPrice | **Required** | Price list in Rials |

### answerPreCheckoutQuery

Approve or reject payment before finalization. Bot must respond within **10 seconds** or payment is cancelled. Returns `true`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `pre_checkout_query_id` | String | **Required** | Query ID from update |
| `ok` | Boolean | **Required** | `true` if order is valid and ready to fulfill |
| `error_message` | String | Optional | Required if `ok` is `false`; shown to user |

### inquireTransaction

Query transaction status by ID (**Bale-only**; raw HTTP). Returns `Transaction`.

| Parameter | Type | Required | Description |
| --- | --- | --- | --- |
| `transaction_id` | String | **Required** | Unique transaction ID |



---

## Bale vs Telegram differences

| Topic | Bale | Telegram (typical) |
| --- | --- | --- |
| API base | `https://tapi.bale.ai/bot<token>/` | `https://api.telegram.org/bot<token>/` |
| File download | `https://tapi.bale.ai/file/bot<token>/<path>` | `https://api.telegram.org/file/bot<token>/<path>` |
| BotFather | [ble.ir/botfather](https://ble.ir/botfather) | @BotFather on Telegram |
| Webhook ports | **443**, **88** only | Broader port support |
| Text format | Bale Markdown (spaces around `*` and `_`) | Telegram Markdown/HTML variants |
| Payments | **Wallet only**; card-to-card removed | Multiple providers |
| Currency | **IRR** (Rial), integer | Often smallest currency units |
| Test payment token | `WALLET-TEST-1111111111111111` | Provider-specific |
| Bale-only methods | `askReview`, `inquireTransaction` | N/A |
| `answerCallbackQuery` | Old clients: ID starting with `1` = unsupported | Different rollout |
| `askReview` | From Aban 1404; may not display | Not available |
| MessageEntity types | `mention`, `bot_command` | Many more types |
| Libraries | Change base URL; add raw HTTP for Bale-only | Native support |

---

## Recipes and patterns

### Webhook setup

```http
POST https://tapi.bale.ai/bot<token>/setWebhook
Content-Type: application/json

{"url": "https://example.com:443/webhook"}
```

Empty `url` disables webhook. Call `deleteWebhook` before polling. Verify with `getWebhookInfo`.

### Long polling loop

```
offset = 0
loop:
  updates = getUpdates({offset, timeout: 30, limit: 100})
  for u in updates:
    handle(u)
    offset = u.update_id + 1
```

### Reply keyboard (contact / location)

```json
{
  "chat_id": 123,
  "text": "Share your phone",
  "reply_markup": {
    "keyboard": [[{"text": "Send contact", "request_contact": true}]]
  }
}
```

Remove: `{"remove_keyboard": true}`

### Inline keyboard + callback

```json
{
  "chat_id": 123,
  "text": "Choose",
  "reply_markup": {
    "inline_keyboard": [[
      {"text": "Yes", "callback_data": "yes"},
      {"text": "Copy", "copy_text": {"text": "coupon-123"}},
      {"text": "Open", "url": "https://example.com"}
    ]]
  }
}
```

On `callback_query`: read `data` → **`answerCallbackQuery`** → optionally edit message.

### Mini App button

```json
{"text": "Open app", "web_app": {"url": "https://example.com/miniapp"}}
```

Data arrives as `message.web_app_data.data` — treat as **untrusted**.

### Wallet payment flow

1. Get `provider_token` from @botfather (or test token).
2. `sendInvoice` with `prices: [{"label": "Item", "amount": 10000}]` (Rials).
3. On `pre_checkout_query` → `answerPreCheckoutQuery` within **10s**.
4. On `message.successful_payment` → fulfill using `invoice_payload`.
5. Optional: `inquireTransaction` for status.

### Download user media

1. Get `file_id` from message (largest photo size, etc.).
2. `getFile` → `file_path`.
3. GET `https://tapi.bale.ai/file/bot<token>/<file_path>` (~1 hour validity).
4. Max download **20 MB**.

### Admin inbox pattern

```
on message (not /start):
  log user_id, username, text
  for admin_id in ADMIN_IDS:
    sendMessage(admin_id, format_notification(...))
  sendMessage(user_chat_id, "Received — we will reply soon.")
```

### Rate limits

If `parameters.retry_after` is set, sleep that many seconds before retry.

---

## Method index

| Category | Methods |
| --- | --- |
| Updates & webhook | `getUpdates`, `setWebhook`, `deleteWebhook`, `getWebhookInfo` |
| Core messaging | `getMe`, `sendMessage`, `forwardMessage`, `copyMessage`, `sendChatAction` |
| Media | `sendPhoto`, `sendAudio`, `sendDocument`, `sendVideo`, `sendAnimation`, `sendVoice`, `sendMediaGroup`, `getFile` |
| Location & contact | `sendLocation`, `sendContact` |
| Callbacks & reviews | `answerCallbackQuery`, `askReview` |
| Chat admin | `banChatMember`, `unbanChatMember`, `promoteChatMember`, `setChatPhoto`, `deleteChatPhoto`, `leaveChat`, `getChat`, `getChatAdministrators`, `getChatMembersCount`, `getChatMember`, `pinChatMessage`, `unPinChatMessage`, `unpinAllChatMessages`, `setChatTitle`, `setChatDescription`, `createChatInviteLink`, `revokeChatInviteLink`, `exportChatInviteLink` |
| Edit / delete | `editMessageText`, `editMessageCaption`, `editMessageReplyMarkup`, `deleteMessage` |
| Stickers | `uploadStickerFile`, `createNewStickerSet`, `addStickerToSet` |
| Payments | `sendInvoice`, `createInvoiceLink`, `answerPreCheckoutQuery`, `inquireTransaction` |

**Total: 49 methods**

---

## Type index

| Category | Types |
| --- | --- |
| Updates | `Update`, `WebhookInfo` |
| Users & chats | `User`, `Chat`, `ChatFullInfo`, `ChatPhoto`, `ChatMemberOwner`, `ChatMemberAdministrator`, `ChatMemberMember`, `ChatMemberRestricted` |
| Messages | `Message`, `MessageId`, `MessageEntity` |
| Media | `PhotoSize`, `Animation`, `Audio`, `Document`, `Video`, `Voice`, `File`, `InputFile`, `InputMediaPhoto`, `InputMediaVideo`, `InputMediaAnimation`, `InputMediaAudio`, `InputMediaDocument` |
| Keyboards | `ReplyKeyboardMarkup`, `KeyboardButton`, `InlineKeyboardMarkup`, `InlineKeyboardButton`, `ReplyKeyboardRemove`, `CopyTextButton` |
| Callbacks & apps | `CallbackQuery`, `WebAppData`, `WebAppInfo` |
| Other message content | `Contact`, `Location`, `Invoice`, `Sticker`, `StickerSet` |
| Payments | `LabeledPrice`, `PreCheckoutQuery`, `SuccessfulPayment`, `Transaction` |
| Errors | `ResponseParameters` |

---

## Notes for implementers

- Optional JSON fields may be absent — always null-check.
- Store IDs as 64-bit integers.
- `sendPhoto`: ignore erroneous `from_chat_id` in some doc mirrors; use `chat_id` + `photo`.
- `createNewStickerSet` / `addStickerToSet` use `InputSticker` (see sticker method notes).
- `deleteMessage`: 48-hour age limit; permission rules apply per chat type.
- Serialize nested `reply_markup` as JSON in request bodies.
- Multipart uploads: non-file fields as form fields; files as parts; media groups use `attach://fieldname`.
- Payment amounts are always **Rials** (integer).

---

*Complete English reference for AI and developers. Source: Bale official bot API documentation (`bale-docs.html`). Prefer live Bale docs if production API diverges.*
