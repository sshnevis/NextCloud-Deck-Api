# 08 — The Bale bot

> **Status 2026-12-20 (sixth session):** written; **the bot is not implemented yet and nothing here has run against Bale**. What *is* verified: the PHP reference code of this document (the transport: webhook endpoint, polling loop, handler, state, logging, Bale client, and the changes to `BotLogic`) was run against a mock of the deckbot API and a stand-in for the Bale API — 50 behavioural checks and 21 end-to-end checks pass (section 12.1). What is *not* verified: everything that only the real Bale servers and clients can show (section 13). The test plan (section 12) is the order to close that gap.
>
> **Decisions of the owner (2026-12-20):** the bot runs on **another machine** than Nextcloud; it receives updates by **webhook** (long polling is documented as the development and fallback mode); the texts are **Persian**, proposed here for the owner to correct; **"Not done" asks for a note first**; the **card list is refreshed after done / not done / reopen**.
>
> **Update, seventh session (2026-12-21):** the note prompt is in the Runner now — `BotLogic::askNote()` (the reply carries `noteFor` = card id) and `BotLogic::answerNote(, )` (cancel / skip / note). The logic of `finishNote()` below lives in `answerNote()`; the Handler only keeps the pending state.
>
> Every PHP block below is the content of a named file (`<!-- file: … -->` above the block). The blocks are complete files except the one marked *delta*, which holds the methods that change inside `Runner/BotLogic.php`.

## 1. What the bot is

A small PHP program, separate from Nextcloud, that talks to two sides:

```text
 staff member ⇄ Bale servers ⇄ THE BOT ⇄ HTTPS + JSON ⇄ deckbot app ⇄ Deck
               tapi.bale.ai    (PHP 8.1+)    Bearer <bot token>    (acts as the
               webhook           on another    X-Bale-User-Id        matched account)
                                 machine       = Bale user id
```

| It does | It does not |
| --- | --- |
| Show a person the cards assigned to them, one card with description and comments; let them report **done**, **not done** (with an optional note) and **reopen** a mistaken done | Store tasks, users or notes itself; talk to Deck directly; keep cookies |
| Say everything in Persian, every answer of the API included | Show English server messages to users; the `error.code` is shown in parentheses for support only |
| React to a person in a private chat | React in groups or channels; take an identity from `chat.id`, `reply_to_message`, `forward_from`, `sender_chat` or anything typed by a user |

The contract with Nextcloud is [02](02-bot-api.md); nothing else about the module matters here. The Bale side follows [`docs/Bale-Api.md`](../Bale-Api.md).

## 2. Architecture

| Part | File | Source in this document |
| --- | --- | --- |
| Webhook endpoint | `bot/src/webhook.php` — reached only through the secret path | 4.1 |
| Polling loop (development, fallback) | `bot/bin/poll.php` | 4.2 |
| One-update handler | `bot/src/Handler.php` — identity check, lock, de-duplication, dispatch, note prompt | 5 |
| Conversation logic | `Runner/BotLogic.php` — **the same file the Runner uses** | changes in 9.2 |
| API client | `Runner/DeckBotClient.php` — **unchanged** | [Runner](../../Runner/DeckBotClient.php) |
| Bale client | `bot/src/BaleClient.php` | 6 |
| State | `bot/src/State.php` — JSON files in a directory outside the web root | 8 |
| Logging | `bot/src/Log.php` — JSON lines | 11.2 |
| Configuration | `bot/config.example.php` (committed) → `config.php` (git-ignored, outside the web root) | 11.1 |

Rules of the layout:

- **One brain.** `BotLogic` is the only place that knows screens, texts and `callback_data`. The Runner page and the bot call the same methods, so every text and keyboard is seen in the Runner before Bale sees it.
- **The transport does not think.** `webhook.php`, `poll.php`, `Handler` and `BaleClient` move updates and replies, keep the little state there is and protect against double taps.
- No framework, no composer, no database. PHP ≥ 8.1 with `curl` and `mbstring`; `intl` is optional (Jalali dates, 9.4). Developed and linted with PHP 8.2.
- `bot/` does not exist yet: it is created when the bot is implemented (HANDOFF, step 8). The file blocks of this document are its content.

## 3. Identity rules (every single update)

| Rule | Why |
| --- | --- |
| **Private chats only.** A `message` is handled only when `message.chat.type === 'private'`. A `callback_query` only when `callback_query.message` exists and its `chat.type` is `'private'`. Everything else — groups, channels, `edited_message`, `pre_checkout_query`, a callback without its message, an update with both a message and a callback — is dropped **silently**: no reply, one debug or warning line in the log. | In a group an answer would show one person's tasks to everybody, and `chat.id` is negative there. |
| **The person is `from.id`**, never `chat.id`: `message.from.id` or `callback_query.from.id`, sent as a **string** in `X-Bale-User-Id`. It must be 2–15 digits. | That is the value stored in the profile field ([03](03-identity-mapping.md)). In a private chat `chat.id` happens to equal the user's id, but relying on it breaks with the first group message. |
| **`chat.id` is used for one thing only:** the `chat_id` of `sendMessage` / `editMessageText`, after the private check. If it differs from `from.id` in a private chat, the handler logs a warning and still uses `from.id`. | Replies go where the message came from. |
| **The user is resolved again on every update:** `new DeckBotClient(NC_BASE_URL, NC_BOT_TOKEN, (string)$fromId)`; no cache of "who this is", no cookie jar. | The app matches the Bale id to a Nextcloud account per request. A session cookie is useless (smoke row 23) and must not be kept. |
| **Optional allow-list** (`ALLOWED_BALE_IDS`): when it is not empty, only these ids are handled. | Bounds the damage of the webhook weakness in 4.1. With 17 users this is cheap; recommended for the company. |
| Identities are never read from `reply_to_message`, `forward_from`, `sender_chat`, `web_app_data` (documented as forgeable) or from text a user typed. | All of them can carry somebody else's id. |

## 4. Receiving updates

Bale offers `setWebhook` and `getUpdates`; **they are mutually exclusive**. The owner chose the webhook. The polling loop is kept because it is needed for development, for the first `getUpdates` that shows a Bale id ([03, section 3](03-identity-mapping.md#3-how-a-user-gets-linked); assumption A8) and as the fallback when the webhook host is down.

### 4.1 Webhook (the chosen mode)

```text
Bale ──HTTPS POST <bot host>/<secret path>  JSON Update──▶ nginx (443 or 88) ──▶ php-fpm ──▶ bot/src/webhook.php
Bale ◀── 200 {"ok":true} at once                                                          │ fastcgi_finish_request()
                                                                                           ▼
                                                                              Handler → deckbot API → Bale API
```

**Bale does not sign what it sends.** `setWebhook` has only a `url` parameter ([Bale-Api.md](../Bale-Api.md), `setWebhook`), so whoever learns the URL can post a forged update with any `from.id`, and the bot would act as that person. The URL is a secret of the same class as the bot token. The endpoint is protected in layers:

| Layer | Protection |
| --- | --- |
| 1 | **Unguessable path**, 24 random bytes: `/hook-<48 hex characters>` (`php -r 'echo "/hook-" . bin2hex(random_bytes(24));'`). Compared with `hash_equals()`. Never in the repository, never in a log, never in a ticket. |
| 2 | nginx answers **404 to every other path** and runs the endpoint file from **outside the web root** (11.3). |
| 3 | `webhook.php` accepts **only `POST`** with at most 64 KB of JSON. |
| 4 | `Handler`: private chat only, `from.id` only, digit check, allow-list (section 3). |
| 5 | De-duplication by `update_id` and one update of a person at a time (section 5), so a replayed update does not repeat an action. |
| — | Optional: allow only Bale's sending addresses in nginx — *Bale does not publish them in the reference; check before relying on it.* |

Residual risk, stated plainly: a leaked webhook URL still lets an attacker act as a linked person. Rotate the path like a password (new path in nginx and `config.php`, then `setWebhook` again).

**How the endpoint answers.** It returns `200 {"ok":true}` as soon as the path is verified — *before* any work — and calls `fastcgi_finish_request()` when PHP runs under php-fpm. Bale's timeout and retry behaviour are **not documented**; answering first means a slow Nextcloud never causes Bale to retry. A malformed body is logged and answered `200` too, so Bale does not retry garbage. A crash inside the handler is caught: class, file and line go to the log, never a trace with argument values.

<!-- file: src/webhook.php -->
```php
<?php
/**
 * Webhook endpoint of the bot (docs/DeckBotModule/08-bale-bot.md, section 4.1).
 * Reached only through the secret path configured in nginx (section 11.3); the file itself is
 * outside the web root. Served by php-fpm; answers 200 before the work starts.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/config.php';           // outside the web root, git-ignored
require_once __DIR__ . '/Log.php';

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
http_response_code(404);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !hash_equals(WEBHOOK_PATH, $path)) {
	exit;
}

// The caller knows the secret path: from here on always 200, problems go to the log.
http_response_code(200);
header('Content-Type: application/json');
echo '{"ok":true}';
if (function_exists('fastcgi_finish_request')) {
	fastcgi_finish_request();
}

$log = new Log(LOG_FILE);
$raw = (string)file_get_contents('php://input');
$update = strlen($raw) <= 65536 ? json_decode($raw, true) : null;
if (!is_array($update)) {
	$log->warn('webhook', 'body is not JSON or too large', ['bytes' => strlen($raw)]);
	exit;
}

require_once __DIR__ . '/common.php';
try {
	makeHandler($log)->handle($update);
} catch (Throwable $e) {
	// class, file and line only: a trace would print argument values (tokens, notes)
	$log->error('webhook', 'uncaught ' . get_class($e), ['file' => basename($e->getFile()), 'line' => $e->getLine()]);
}
```

**Setting and checking the webhook** (once, from the bot machine; the token comes from the environment, so it never appears in a committed file or in a script):

```bash
set +x; source /etc/deckbot-bot/bale.env     # BALE_TOKEN=<token from @botfather>, WEBHOOK_URL=https://<bot host>/<secret path>
B="https://tapi.bale.ai/bot${BALE_TOKEN}"
curl -s "$B/getMe"                                           # {"ok":true,"result":{"username":...}}
curl -s "$B/deleteWebhook"                                   # clean start; a no-op when none is set
curl -s "$B/setWebhook" -H 'Content-Type: application/json' -d "{\"url\":\"${WEBHOOK_URL}}\"
curl -s "$B/getWebhookInfo"                                  # "url" must be the one above
```

The token is part of the URL of every Bale call. Run this from a file or after a leading space (`HISTCONTROL=ignorespace`), and never log a Bale URL.

### 4.2 Long polling (development, first Bale id, fallback)

<!-- file: bin/poll.php -->
```php
<?php
/**
 * Long polling loop of the bot (docs/DeckBotModule/08-bale-bot.md, section 4.2): development,
 * the first Bale id, and the fallback when the webhook host is down. One instance at a time.
 * Run under systemd (section 11.3): php /srv/deckbot-bot/bin/poll.php
 */
declare(strict_types=1);

require dirname(__DIR__) . '/config.php';
require_once __DIR__ . '/../src/Log.php';
require_once __DIR__ . '/../src/State.php';
require_once __DIR__ . '/../src/BaleClient.php';
require_once __DIR__ . '/../src/common.php';

$log = new Log(LOG_FILE);
$state = new State(STATE_DIR);

// A second poller would fetch the same updates: the lock makes sure there is one.
$lock = fopen($state->file('poll.lock'), 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
	$log->error('poll', 'another poller is running');
	exit(1);
}

$stop = false;
if (function_exists('pcntl_async_signals')) {
	pcntl_async_signals(true);
	pcntl_signal(SIGTERM, static function () use (&$stop): void { $stop = true; });
	pcntl_signal(SIGINT, static function () use (&$stop): void { $stop = true; });
}

$bale = new BaleClient(BALE_BOT_TOKEN, $log, BALE_API_BASE);
$handler = makeHandler($log, $bale);
$offset = (int)$state->get('offset', '0');          // survives restarts: nothing is handled twice
$wait = 1;
while (!$stop) {
	$r = $bale->call('getUpdates', [
		'offset' => $offset > 0 ? $offset : null,  // null = the first unconfirmed update
		'timeout' => POLL_TIMEOUT,                 // seconds to wait inside this call
		'limit' => 100,
	], POLL_TIMEOUT + 20);                        // the HTTP timeout must exceed the long poll

	if (!$r['ok']) {
		$log->error('poll', 'getUpdates failed', ['code' => $r['error_code'], 'description' => $r['description']]);
		if ($r['error_code'] === 409) {           // a webhook is set: Bale refuses getUpdates
			$log->error('poll', 'run deleteWebhook first, or stop the poller');
			exit(1);
		}
		sleep(max($wait, $r['retry_after'] ?? 0));
		$wait = min($wait * 2, 60);               // back-off 1, 2, 4, ... 60 seconds
		continue;
	}
	$wait = 1;

	foreach (is_array($r['result'] ?? null) ? $r['result'] : [] as $update) {
		if (!is_array($update)) {
			continue;
		}
		$handler->handle($update);
		$offset = (int)($update['update_id'] ?? $offset - 1) + 1;
		$state->set('offset', (string)$offset);   // after handling: a crash repeats one update, never skips one
	}
}
```

Rules of the loop:

- **`offset` is one greater than the highest `update_id` that was handled.** It is saved **after** each update, so a crash repeats at most one update — and the de-duplication of section 5 drops that repeat. **Never send a negative offset** (it discards all queued updates) and never reset the saved value by hand.
- `offset = null` on the first call returns everything still queued (Bale keeps the last 2000 updates for 24 hours). After a long downtime the bot would answer old commands; accept that, or save a high offset before the downtime.
- **Error back-off:** a transport error, `ok: false` or a non-JSON body → log, wait 1 s, doubled after each further failure up to 60 s, back to 1 s after a good answer. A `retry_after` in the answer is honoured (wait at least that long). Error 409 means a webhook is set: stop with a clear message.
- `timeout` (30 s) is the time Bale waits inside `getUpdates`; the HTTP timeout of the call must be longer (`POLL_TIMEOUT + 20`).
- `deleteWebhook` before the first `getUpdates`; `getWebhookInfo` shows which mode is active (empty `url` = polling).
- One poller at a time: the lock file makes a second instance exit with code 1. The loop ends on `SIGTERM` / `SIGINT` (what `systemctl stop` sends) when the `pcntl` functions exist; under systemd `KillMode=mixed` sends the signal to PHP directly.

### 4.3 Switching modes

| Direction | Steps |
| --- | --- |
| Polling → webhook | `systemctl stop deckbot-bot` → `setWebhook` (4.1) → `getWebhookInfo` shows the URL |
| Webhook → polling | `deleteWebhook` → `systemctl start deckbot-bot`. Updates that arrived in between stay queued for `getUpdates`. |

Never run both: Bale refuses `getUpdates` while a webhook is set, and two consumers would handle every update twice.

## 5. Handling one update

`Handler::handle()` checks in this order; each step can end the handling:

1. **Shape:** exactly one of `message`, `callback_query`. Both → warning and drop. Neither (`edited_message`, `pre_checkout_query`, unknown) → drop.
2. **Private chat, `from.id`, allow-list** (section 3). Dropped silently.
3. **One update of a person at a time:** `flock` on a per-user lock file. A callback does not wait (a second tap while the first is being handled is dropped); a text waits up to 5 s.
4. **De-duplication:** an `update_id` that was seen in the last hour is dropped. Recorded before the work, so a webhook retry never repeats an action.
5. **Dispatch:**
   - `message` with text → if a **note is pending** for this user, the text is the answer to the note prompt (section 8); otherwise `BotLogic::handleText()` → `sendMessage`.
   - `message` without text (photo, sticker, voice, …) → ignored; while a note is pending, the user is asked to send text and the prompt stays.
   - `callback_query` → **`answerCallbackQuery` first**, then `BotLogic` → `editMessageText` on the message the button was on (section 6).
6. **Admin alert:** when Nextcloud answered `missing_token`, `invalid_token`, `token_expired` or `deck_unavailable`, the Bale ids in `ADMIN_BALE_IDS` get a message — once per code in half an hour, so a broken token does not flood anybody.

<!-- file: src/Handler.php -->
```php
<?php
/**
 * One update in, a few Bale calls out (docs/DeckBotModule/08-bale-bot.md, sections 3, 5 and 8).
 * The transport does not think: screens, texts and callback_data belong to BotLogic.
 */
declare(strict_types=1);

final class Handler {
	/** error codes that mean "the administrator has to act": the admins in adminBaleIds are told (at most every 30 min per code). */
	private const CONFIG_ERRORS = ['missing_token', 'invalid_token', 'token_expired', 'deck_unavailable'];
	private const ALERT_EVERY = 1800;
	/** a second "not done" on the same card inside this time is a double tap on an old message */
	private const NOT_DONE_COOLDOWN = 30;
	/** The words are compared after word(): written here without ZWNJ and with Persian letters. */
	private const NOTE_WORDS = ['بدون یادداشت', 'بدون توضیح', 'skip'];
	private const CANCEL_WORDS = ['انصراف', 'لغو', 'بیخیال', 'cancel'];

	public function __construct(
		private Log $log,
		private State $state,
		private BaleApi $bale,
		private Closure $logicFactory,
		private array $allowedBaleIds = [],
		private array $adminBaleIds = [],
		private int $noteTimeout = 600,
	) {
	}

	public function handle(array $update): void {
		$updateId = (int)($update['update_id'] ?? 0);
		$callback = $update['callback_query'] ?? null;
		$message = $update['message'] ?? null;
		if (is_array($callback) && is_array($message)) {
			$this->log->warn('drop', 'update carries message and callback_query', ['update' => $updateId]);
			return;
		}

		$isCallback = is_array($callback);
		$payload = $isCallback ? $callback : (is_array($message) ? $message : null);
		if ($payload === null) {                               // edited_message, pre_checkout_query, unknown
			$this->log->debug('drop', 'no usable payload', ['update' => $updateId]);
			return;
		}
		// The person is from.id; the chat is read from the message the update hangs on.
		$from = is_array($payload['from'] ?? null) ? $payload['from'] : [];
		$baleId = (string)($from['id'] ?? '');
		$carrier = $isCallback ? ($callback['message'] ?? null) : $message;
		$chat = is_array($carrier) && is_array($carrier['chat'] ?? null) ? $carrier['chat'] : [];
		$reason = match (true) {
			($chat['type'] ?? '') !== 'private' => 'not a private chat',
			preg_match('/^\d{2,15}$/', $baleId) !== 1 => 'unusable from.id',
			$this->allowedBaleIds !== [] && !in_array($baleId, $this->allowedBaleIds, true) => 'not on the allow-list',
			default => '',
		};
		if ($reason !== '') {
			$this->log->debug('drop', $reason, ['update' => $updateId]);
			return;
		}
		$chatId = (int)($chat['id'] ?? 0);
		if ((string)$chatId !== $baleId) {
			// Should never happen in a private chat; if Bale ever sends it, we want it in the log, not in the identity.
			$this->log->warn('odd', 'chat.id differs from from.id', ['user' => Log::hash($baleId)]);
		}

		// One update of a person at a time: two quick taps become two callbacks that must not overlap.
		$lock = fopen($this->state->file('user-' . State::user($baleId) . '.lock'), 'c');
		if (!$lock || !$this->lock($lock, $isCallback ? 0 : 50)) {
			$this->log->debug('drop', 'user busy', ['user' => Log::hash($baleId)]);
			return;
		}
		try {
			if ($updateId > 0 && !$this->state->firstSeen('upd-' . $updateId)) {
				$this->log->debug('drop', 'update_id already handled', ['update' => $updateId]);
				return;
			}
			$reply = $isCallback ? $this->callback($baleId, $chatId, $callback) : $this->text($baleId, $chatId, $message);
			$this->alert($reply);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	/** @param resource $lock  @param int $tries  tries of 100 ms; 0 = do not wait */
	private function lock($lock, int $tries): bool {
		for ($i = 0; $i <= $tries; $i++) {
			if (flock($lock, LOCK_EX | LOCK_NB)) {
				return true;
			}
			if ($i < $tries) {
				usleep(100000);
			}
		}
		return false;
	}

	private function text(string $baleId, int $chatId, array $message): ?array {
		$text = trim((string)($message['text'] ?? ''));
		$pending = $this->state->pendingNote($baleId);
		if ($text === '') {                                    // photo, sticker, voice, ...
			if ($pending !== null) {
				$this->bale->call('sendMessage', ['chat_id' => $chatId, 'text' => 'لطفاً دلیل «انجام نشد» را به صورت متن بفرستید.']);
			}
			return null;
		}
		if ($pending !== null) {
			return $this->finishNote($baleId, $pending, $text);
		}
		$reply = $this->logic($baleId)->handleText($text);
		$this->bale->call('sendMessage', ['chat_id' => $chatId, 'text' => $reply['text'], 'reply_markup' => self::markup($reply['keyboard'])]);
		return $reply;
	}

	/** The text after the note prompt: cancel, send without a note, or the text is the note. */
	private function finishNote(string $baleId, array $pending, string $text): array {
		// consume the prompt first: a text that arrives twice cannot write two comments (not-done is not idempotent)
		$this->state->clearNote($baleId);
		$word = self::word($text);
		$cancel = in_array($word, self::CANCEL_WORDS, true);
		$logic = $this->logic($baleId);
		$reply = $cancel
			? $logic->handleCallback('v' . $pending['card'])
			: $logic->handleCallback('n' . $pending['card'], in_array($word, self::NOTE_WORDS, true) ? null : self::cleanNote($text));
		if ($cancel) {
			$reply['text'] = "یادداشت «انجام نشد» لغو شد.\n\n" . $reply['text'];
		}
		if (!$cancel && !isset($reply['error'])) {
			$this->state->markNotDone($baleId, $pending['card']);
		}
		$this->edit($pending['chat'], $pending['msg'], $reply);
		return $reply;
	}

	private function callback(string $baleId, int $chatId, array $callback): ?array {
		$data = (string)($callback['data'] ?? '');
		$messageId = (int)($callback['message']['message_id'] ?? 0);
		// Bale shows a loading state on the button until answerCallbackQuery is called: always, first.
		$this->bale->call('answerCallbackQuery', ['callback_query_id' => (string)($callback['id'] ?? '')]);

		if (preg_match('/^n(\d{1,12})$/', $data, $match) === 1 && $messageId > 0) {
			$cardId = (int)$match[1];
			$pending = $this->state->pendingNote($baleId);
			if (($pending !== null && $pending['card'] === $cardId)
				|| $this->state->secondsSinceNotDone($baleId, $cardId) < self::NOT_DONE_COOLDOWN) {
				$this->log->debug('drop', 'double tap on not-done', ['user' => Log::hash($baleId), 'card' => $cardId]);
				return null;
			}
			if ($pending !== null) {                           // a prompt for another card is open: close it
				$this->edit($pending['chat'], $pending['msg'], ['text' => '⌛ این درخواست یادداشت منقضی شد.', 'keyboard' => []]);
			}
			$this->state->setNote($baleId, $cardId, $chatId, $messageId, $this->noteTimeout);
			$reply = $this->logic($baleId)->notePrompt($cardId); // replaces the keyboard, so the button cannot be pressed again
			if (isset($reply['error'])) {
				$this->state->clearNote($baleId);
			}
			$this->edit($chatId, $messageId, $reply);
			return $reply;
		}

		$this->state->clearNote($baleId);                     // any other button ends a pending note
		$reply = $this->logic($baleId)->handleCallback($data);
		$this->edit($chatId, $messageId, $reply);
		return $reply;
	}

	private function edit(int $chatId, int $messageId, array $reply): void {
		if ($messageId <= 0 || $reply['text'] === '') {
			return;
		}
		$params = ['chat_id' => $chatId, 'message_id' => $messageId, 'text' => $reply['text']];
		// editMessageText, not a new message; when the old message cannot be edited any more, fall back to sendMessage
		if (!$this->bale->call('editMessageText', $params + ['reply_markup' => self::markup($reply['keyboard'])])['ok']) {
			$this->bale->call('sendMessage', $params + ['reply_markup' => self::markup($reply['keyboard'])]);
		}
	}

	/** Tells the admins about configuration problems - once per code and half an hour. */
	private function alert(?array $reply): void {
		$code = $reply['error'] ?? null;
		if (!is_string($code) || !in_array($code, self::CONFIG_ERRORS, true) || $this->adminBaleIds === []) {
			return;
		}
		if (time() - (int)$this->state->get('alert-' . $code) < self::ALERT_EVERY) {
			return;
		}
		$this->state->set('alert-' . $code, (string)time());
		foreach ($this->adminBaleIds as $adminId) {
			$this->bale->call('sendMessage', ['chat_id' => (int)$adminId, 'text' => '⚠️ ربات کارها: سرور Nextcloud در پاسخ به ربات خطای «' . $code . '» داد.']);
		}
	}

	private function logic(string $baleId): BotLogic {
		return ($this->logicFactory)($baleId);
	}

	private static function markup(array $keyboard): ?array {
		return $keyboard === [] ? null : ['inline_keyboard' => $keyboard];
	}

	/**
	 * Makes typed words comparable: Persian users write the same word with or without the half-space
	 * (ZWNJ) and with Arabic instead of Persian letter forms. BotLogic uses the same rule for commands.
	 */
	public static function word(string $text): string {
		$text = str_replace(["\u{200C}", "\u{064A}", "\u{0643}"], ['', "\u{06CC}", "\u{06A9}"], mb_strtolower(trim($text)));
		return (string)preg_replace('/\s+/u', ' ', $text);
	}

	/** The note becomes a Markdown comment on the card: control characters out, at most 1000 characters. */
	private static function cleanNote(string $text): string {
		$note = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
		return mb_substr(trim($note), 0, 1000);
	}
}
```

## 6. Talking to Bale

<!-- file: src/BaleClient.php -->
```php
<?php
/**
 * Calls of the Bale Bot API (docs/Bale-Api.md): JSON POST to https://tapi.bale.ai/bot<token>/<method>.
 * The handler depends on the interface, so it can be tested without Bale.
 */
declare(strict_types=1);

interface BaleApi {
	/** @return array{ok: bool, result: mixed, error_code: int|null, description: string|null, retry_after: int|null} */
	public function call(string $method, array $params, ?int $timeout = null): array;
}

final class BaleClient implements BaleApi {
	public function __construct(private string $token, private Log $log, private string $baseUrl = 'https://tapi.bale.ai') {
	}

	public function call(string $method, array $params, ?int $timeout = null): array {
		// null values would be sent as "null"; the Bale API wants absent parameters instead
		$params = array_filter($params, static fn ($value) => $value !== null);
		$handle = curl_init($this->baseUrl . '/bot' . $this->token . '/' . $method);
		curl_setopt_array($handle, [
			CURLOPT_POST => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
			CURLOPT_POSTFIELDS => json_encode((object)$params, JSON_UNESCAPED_UNICODE),
			CURLOPT_CONNECTTIMEOUT => 5,
			CURLOPT_TIMEOUT => $timeout ?? 15,
		]);
		$raw = curl_exec($handle);
		$transportError = $raw === false ? curl_error($handle) : null;
		curl_close($handle);

		$json = is_string($raw) ? json_decode($raw, true) : null;
		$json = is_array($json) ? $json : [];
		$parameters = is_array($json['parameters'] ?? null) ? $json['parameters'] : [];
		$result = [
			'ok' => ($json['ok'] ?? false) === true,
			'result' => $json['result'] ?? null,
			'error_code' => isset($json['error_code']) ? (int)$json['error_code'] : null,
			'description' => is_string($json['description'] ?? null) ? $json['description'] : $transportError,
			'retry_after' => isset($parameters['retry_after']) ? (int)$parameters['retry_after'] : null,
		];
		if (!$result['ok']) {
			// the method name is logged, never the URL: the URL contains the bot token
			$this->log->warn('bale', $method . ' failed', ['code' => $result['error_code'], 'description' => $result['description']]);
		}
		return $result;
	}
}
```

Rules for every Bale call:

| Rule | Detail |
| --- | --- |
| JSON POST | `Content-Type: application/json`, UTF-8. Nested `reply_markup` is sent as a JSON **object** inside the body (as in the inline-keyboard recipe of `Bale-Api.md`). *Unverified on the real API — test T2.* |
| `null` parameters | left out of the body (the Bale API wants absent parameters, not `"null"`) |
| Timeouts | 5 s to connect, 15 s per call; `getUpdates` longer (4.2) |
| Failures | `ok: false` → `error_code`, `description`, `retry_after` are returned to the caller and the method name is logged at WARN. **Never log the URL**: it contains the bot token. |
| Trace safety | set `zend.exception_ignore_args = On` for the bot's PHP (11.3): a PHP trace prints argument values — tokens and notes. The handler logs class, file and line only. |

<!-- file: src/common.php -->
```php
<?php
/**
 * Everything the entry points (webhook.php, poll.php) need after config.php.
 */
declare(strict_types=1);

// require_once: the entry points load Log.php (and poll.php State.php, BaleClient.php) before this file
foreach (['Log', 'State', 'BaleClient', 'Handler'] as $class) {
	require_once __DIR__ . '/' . $class . '.php';
}
foreach (['DeckBotClient', 'BotLogic'] as $class) {
	require_once LOGIC_DIR . '/' . $class . '.php';
}

/** The handler with the configured clients. $bale exists for tests; production passes nothing. */
function makeHandler(Log $log, ?BaleApi $bale = null): Handler {
	return new Handler(
		$log,
		new State(STATE_DIR),
		$bale ?? new BaleClient(BALE_BOT_TOKEN, $log, BALE_API_BASE),
		static fn (string $baleId): BotLogic => new BotLogic(new DeckBotClient(NC_BASE_URL, NC_BOT_TOKEN, $baleId)),
		ALLOWED_BALE_IDS,
		ADMIN_BALE_IDS,
		NOTE_TIMEOUT,
	);
}
```

### 6.1 `answerCallbackQuery` — after every press

Bale shows a loading state on an inline button until the bot calls `answerCallbackQuery`. The handler calls it **first** in every callback, with the `callback_query_id` and no text — before anything else can fail. Two notes from the reference:

- The id **starts with `1` on old clients**, which do not support the call. The call fails harmlessly there (one WARN line); the user still gets feedback because the message itself is edited. *Unverified — test T14.*
- `text` of `answerCallbackQuery` is limited to 200 characters. Error texts are longer, so they go into the message, not into the toast.

### 6.2 `editMessageText`, not new messages

A button press **rewrites the message the button was on**: the list becomes the card, the card becomes the note prompt, the prompt becomes the confirmation with the refreshed list. One conversation, one message. `Handler::edit()` falls back to `sendMessage` when the edit fails (message deleted or too old, Bale refuses). New messages are only sent for typed commands.

Bale counts a text as unchanged when it is identical; pressing a button twice quickly can then produce "message is not modified". The handler drops the second tap, and a failed edit falls back to a new message. *Unverified whether Bale sends this error — test T8.*

### 6.3 Bale Markdown neutralisation

Bale formats **every** outgoing text as Markdown, and it has **no escape character**: `* text *` is bold, `_ text _` italic, `[label](url)` a link, `` ```[text]details``` `` an instant view. Card titles, descriptions, comments, label names, user names and notes come from Deck — they are user content. Everything from Deck goes through `BotLogic::plain()` before it is put into a text:

| What `plain()` does | Against |
| --- | --- |
| removes `*` and backticks | bold and instant view |
| removes `_` at the start or end of a word (`(^|\s)_+` and `_+(\s|$)`) | italic; `snake_case_names` keep their inner underscores |
| turns `[` into `(` and `]` into `)` | links; the remainder `)(url)` is plain text |

The bot's own texts are the only place where `*` is used — for bold titles (`* <title> *`), with a space before and after, as Bale requires. Persian texts must keep that space (the RTL rendering does not change the bytes). *Unverified how Bale renders `*` in right-to-left text — test T3.*

### 6.4 The 4096 limit

`text` of `sendMessage` and `editMessageText` is 1–4096 **UTF-16 code units**; an emoji outside the Basic Multilingual Plane counts as 2. The count is `strlen(mb_convert_encoding($text, 'UTF-16BE', 'UTF-8')) / 2`. `BotLogic` truncates with `truncateUtf16()` (never splits a character, always leaves room for `…`) at three places:

| Where | Limit | Why |
| --- | --- | --- |
| card description in the card view | 2500 units | leaves room for title, labels, comments |
| each comment | 300 units | |
| the whole message, last step before it is returned | 4096 units | the hard limit of Bale |

Button labels are cut at 60 characters. A note is cut at 1000 characters, the API's own limit (02, section 4).

## 7. Screens, keyboards and `callback_data`

**Exactly the `callback_data` of `Runner/BotLogic.php`** — do not add letters without changing the Runner too (it validates with `/^([vdnr])(\d{1,12})$/` and `/^p([od])(\d{1,6})$/`):

| `callback_data` | Means | BotLogic | Result |
| --- | --- | --- | --- |
| `v<id>` | show card | `cardView` | card view |
| `d<id>` | done | `done` | confirmation + refreshed list |
| `n<id>` | not done | `notePrompt`, later `notDone($id, $note)` | note prompt (section 8) |
| `r<id>` | reopen (Undo) | `reopen` | confirmation + refreshed list |
| `list` | open cards, first page | `cardList('open', 0)` | list |
| `po<offset>` / `pd<offset>` | next / previous page, open or done | `cardList(status, offset)` | list |

`callback_data` is limited to 1–64 bytes; the longest value here is 8 bytes.

| Screen | Rows of the inline keyboard (top to bottom) |
| --- | --- |
| Help | [کارهای من → `list`] |
| Open or done list | one row per card: `⚠️ ` overdue, `⏰ ` due today, `✅ ` done, then the title (60 characters) → `v<id>`; then the paging row `[◀ قبلی → p<o\|d><offset>] [بعدی ▶ → …]` when there is more than one page; the button کارهای من when the list is empty |
| Card view, open and editable | [✅ انجام شد → `d<id>`] [❌ انجام نشد → `n<id>`] |
| Card view, done and editable | [↩️ برداشتن → `r<id>`] [❌ انجام نشد → `n<id>`] |
| Card view, not editable | [❌ انجام نشد → `n<id>`] |
| Card view, archived | (no action row) |
| Card view, every case | then [🌐 باز کردن در Deck → `url` = `card.url`] and [🔙 کارهای من → `list`] |
| Note prompt | [🔙 بازگشت به کارت → `v<id>`] — **no action button** |
| After done | the list, then [↩️ برداشتن → `r<id>`] |
| After not done / reopen | the list, then [🔍 نمایش کارت → `v<id>`] |
| Error | [🔙 بازگشت به کارت → `v<id>`] [کارهای من → `list`], or [کارهای من → `list`] when there is no card |

The rules that decide the action row are the ones the Runner already has: `d` only when `status === 'open' && canEdit`; `r` only when `status === 'done' && canEdit`; `n` whenever `status !== 'archived'` (a comment needs read permission only). The URL button has `url`, the others `callback_data`; a button never has both.

## 8. "Not done" with a note, and the double-tap protection

`POST /cards/{id}/not-done` **is not idempotent** — every call adds a comment (02, section 4). The bot therefore never calls it from a button directly:

```text
button «❌ انجام نشد» (n<id>)
  │ 1. answerCallbackQuery
  │ 2. pending note for the same card? or a not-done on this card < 30 s ago? → drop (double tap)
  │ 3. remember: note pending for <id>, on this message, valid 10 minutes
  │ 4. GET /cards/<id> → editMessageText: the note prompt, with only a «back to card» button
  ▼
the user sends a text
  │ 5. the prompt is consumed BEFORE anything is sent to Nextcloud
  │ 6. «انصراف» / «لغو» / «بیخیال» / «cancel» → back to the card view, nothing written
  │    «بدون یادداشت» / «بدون توضیح» / «skip» → POST not-done without a note
  │    anything else → the text is the note (cleaned, ≤ 1000 characters) → POST not-done with it
  │ 7. editMessageText on the prompt: confirmation + refreshed list
```

The words are compared after `Handler::word()`: lower-case, without the half-space (ZWNJ), Arabic letter forms turned into Persian ones (`ي` → `ی`, `ك` → `ک`), spaces collapsed — people type the same word in several ways.

What else ends a pending prompt: any other button (the next screen is shown, the prompt is forgotten), a prompt for another card (the older prompt message is edited to «⌛ این درخواست یادداشت منقضی شد.»), and the timeout of 10 minutes (an expired prompt is ignored; the next text is an ordinary command). A photo or voice message keeps the prompt and asks for text.

**Six layers against two comments from one intention:**

| # | Layer | Catches |
| --- | --- | --- |
| 1 | The prompt **replaces the keyboard** of the message: the button that was pressed no longer exists. | a second tap after the prompt is on screen |
| 2 | A second `n<id>` **while the prompt is open for the same card** is dropped. | two taps that both arrived before the edit |
| 3 | The pending note is **consumed before the API call**; a text that is delivered twice is an ordinary command the second time. | a repeated webhook delivery of the note text |
| 4 | The **per-user lock**: updates of one person are handled one after another, never in parallel. | two callbacks of the same person running at once |
| 5 | **`update_id` de-duplication** (one hour). | Bale delivering the same update again |
| 6 | **Cooldown of 30 s** after a successful not-done on a card. | the same button on an **older** message that still shows it (buttons of old messages cannot be removed) |

`done` and `reopen` are idempotent on the server (`changed: false` the second time), so they need no protection beyond layers 4 and 5. When the answer to a not-done call is lost (`network`), nobody knows whether the comment was written: the bot says so and shows the card (`not_done_unknown`, section 10) instead of retrying. Done and reopen may be repeated by the user safely.

**State** — small JSON files in `STATE_DIR`, named with a hash of the Bale id (no ids in file names):

<!-- file: src/State.php -->
```php
<?php
/**
 * The small state of the bot, as files in one directory outside the web root: the pending
 * "not done" note per user, the update ids already handled, the polling offset, alert throttling.
 */
declare(strict_types=1);

final class State {
	private const SEEN_TTL = 3600;

	public function __construct(private string $dir) {
		if (!is_dir($dir)) {
			mkdir($dir, 0770, true);
		}
		if (!is_dir($dir . '/seen')) {
			mkdir($dir . '/seen', 0770, true);
		}
	}

	public function file(string $name): string {
		return $this->dir . '/' . $name;
	}

	public function get(string $key, string $default = ''): string {
		$value = @file_get_contents($this->file($key . '.json'));
		return $value === false ? $default : $value;
	}

	public function set(string $key, string $value): void {
		$file = $this->file($key . '.json');
		$temp = $file . '.tmp';
		file_put_contents($temp, $value);
		rename($temp, $file);
	}

	/** @return array{card: int, chat: int, msg: int}|null the pending note prompt, null when there is none or it expired */
	public function pendingNote(string $baleId): ?array {
		$raw = $this->get('note-' . self::user($baleId));
		$note = json_decode($raw, true);
		if (!is_array($note) || (int)($note['until'] ?? 0) < time()) {
			$this->clearNote($baleId);
			return null;
		}
		return ['card' => (int)$note['card'], 'chat' => (int)$note['chat'], 'msg' => (int)$note['msg']];
	}

	public function setNote(string $baleId, int $cardId, int $chatId, int $messageId, int $timeout): void {
		$this->set('note-' . self::user($baleId), (string)json_encode([
			'card' => $cardId, 'chat' => $chatId, 'msg' => $messageId, 'until' => time() + $timeout,
		]));
	}

	public function clearNote(string $baleId): void {
		@unlink($this->file('note-' . self::user($baleId) . '.json'));
	}

	/** Seconds since the last successful "not done" of this user on this card, or PHP_INT_MAX. */
	public function secondsSinceNotDone(string $baleId, int $cardId): int {
		$last = (int)$this->get('nd-' . self::user($baleId) . '-' . $cardId);
		return $last > 0 ? time() - $last : PHP_INT_MAX;
	}

	public function markNotDone(string $baleId, int $cardId): void {
		$this->set('nd-' . self::user($baleId) . '-' . $cardId, (string)time());
	}

	/** true the first time a key is seen, false for a repeat. Entries expire after one hour. */
	public function firstSeen(string $key): bool {
		$file = $this->dir . '/seen/' . hash('sha256', $key);
		$handle = @fopen($file, 'x');
		if ($handle === false) {
			return false;
		}
		fclose($handle);
		if (random_int(1, 100) === 1) {
			foreach (glob($this->dir . '/seen/*') ?: [] as $old) {
				if (filemtime($old) < time() - self::SEEN_TTL) {
					@unlink($old);
				}
			}
		}
		return true;
	}

	public static function user(string $baleId): string {
		return Log::hash($baleId);
	}
}
```

Optional extension, **not** in the reference: buttons for «send without note» and «cancel» on the prompt. They need two new `callback_data` letters (for example `N<id>` and `c<id>`), which means changing the validating regex of `Runner/BotLogic.php` too. The text words were chosen to keep the Runner unchanged.

## 9. The conversation in Persian

### 9.1 Commands

Typed text is normalised like the note words (`word()`, section 8) and matched exactly:

| The user types | Screen |
| --- | --- |
| `/start`, `/help`, `شروع`, `راهنما`, `کمک` | help |
| `/tasks`, `کارهای من`, `کارها`, `تسکهای من` | open cards, first page |
| `/done`, `انجامشدهها`, `کارهای انجامشده` | done cards, first page |
| `/me`, `من` | which Nextcloud account this Bale id is linked to |
| `/ping`, `وضعیت`, `اتصال` | connection and versions |
| anything else | «unknown command» + the button کارهای من |

Bale has no `setMyCommands` in the reference (no `/` menu for users). So `/start` may also send a **reply keyboard** that stays above the typing field, which is what non-technical staff will use (optional; not in the reference code):

```json
{"chat_id": 123456789, "text": "<help text>", "reply_markup": {"keyboard": [["کارهای من", "انجامشدهها"]], "resize_keyboard": true}}
```

`resize_keyboard` is a Telegram parameter and is **not listed** in `Bale-Api.md`; leave it away if Bale rejects it.

### 9.2 What changes in `Runner/BotLogic.php`

1. **New method `notePrompt(int $cardId)`** — the note prompt.
2. **List in two pieces:** `listText()` and `listKeyboard()` are split out of `cardList()`, so the list can be appended to a confirmation.
3. **New helper `withList($head, $rows)`** — after a write: the confirmation on top, the refreshed **open** list below it, the extra buttons under the list. If the list call fails, the confirmation stands alone (the write succeeded; an error text would be wrong).
4. **`done()`, `notDone()`, `reopen()`** return `withList(...)` instead of a bare confirmation.
5. **`error()`** knows the new keys of section 10; `handleText()` gets the Persian command words of 9.1.

The methods (delta; the class body is indented one tab in the real file):

<!-- file: src/BotLogic.php#delta -->
```php
/** The note prompt (08, section 8): shown in place of the card view; its keyboard has no action button any more. */
public function notePrompt(int $cardId): array {
	$r = $this->api->request('GET', '/cards/' . $cardId);
	if ($r['error'] !== null) {
		return $this->error($r['error'], [[$this->button('🔙 کارهای من', 'list')]]);
	}
	return $this->reply("دلیل «انجام نشد» را بنویسید و بفرستید.\n"
		. "اگر یادداشتی ندارید «بدون یادداشت» و برای انصراف «انصراف» را بفرستید.\n\n"
		. '* ' . self::plain((string)$r['json']['card']['title']) . ' *', [[$this->button('🔙 بازگشت به کارت', 'v' . $cardId)]]);
}

private function cardList(string $status, int $offset): array {
	$r = $this->api->request('GET', sprintf('/cards?status=%s&limit=%d&offset=%d', $status, self::PAGE_SIZE, $offset));
	if ($r['error'] !== null) {
		return $this->error($r['error']);
	}
	$keyboard = $this->listKeyboard($status, $offset, $r['json']);
	if ($keyboard === []) {
		$keyboard[] = [$this->button('🔙 کارهای من', 'list')];
	}
	return $this->reply($this->listText($status, $r['json']), $keyboard);
}

/** @param array<string, mixed> $json answer of GET /cards */
private function listText(string $status, array $json): string {
	$cards = $json['cards'] ?? [];
	if ((int)($json['total'] ?? 0) === 0) {
		return $status === 'open' ? 'کار باز ندارید 🎉' : 'کار انجام‌شده‌ای ندارید.';
	}
	$title = $status === 'open' ? 'کارهای باز شما' : 'کارهای انجام‌شده شما';
	return sprintf('* %s * (%d–%d از %d):', $title, (int)($json['offset'] ?? 0) + 1, (int)($json['offset'] ?? 0) + count($cards), (int)$json['total']);
}

/** One button per card, then the paging row. @param array<string, mixed> $json answer of GET /cards */
private function listKeyboard(string $status, int $offset, array $json): array {
	$keyboard = [];
	foreach ($json['cards'] ?? [] as $card) {
		$mark = match ($card['dueState'] ?? 'none') {
			'overdue' => '⚠️ ',
			'today' => '⏰ ',
			default => $card['status'] === 'done' ? '✅ ' : '',
		};
		$keyboard[] = [$this->button($mark . self::plain(mb_substr((string)$card['title'], 0, 60)), 'v' . (int)$card['id'])];
	}
	$total = (int)($json['total'] ?? 0);
	$shown = count($json['cards'] ?? []);
	$paging = [];
	if ($offset > 0) {
		$paging[] = $this->button('◀ قبلی', 'p' . ($status === 'open' ? 'o' : 'd') . max(0, $offset - self::PAGE_SIZE));
	}
	if ($offset + $shown < $total) {
		$paging[] = $this->button('بعدی ▶', 'p' . ($status === 'open' ? 'o' : 'd') . ($offset + self::PAGE_SIZE));
	}
	if ($paging !== []) {
		$keyboard[] = $paging;
	}
	return $keyboard;
}

/**
 * After a write (done / not done / reopen) the same message shows the confirmation on top and the
 * refreshed open list below it (08, section 9.2). If the list cannot be fetched, the confirmation
 * stands alone: the write itself succeeded.
 *
 * @param list<list<array<string, string>>> $rows extra buttons below the list (Undo, Show the card)
 */
private function withList(string $head, array $rows): array {
	$r = $this->api->request('GET', sprintf('/cards?status=open&limit=%d&offset=0', self::PAGE_SIZE));
	if ($r['error'] !== null) {
		return $this->reply($head, $rows);
	}
	$keyboard = $this->listKeyboard('open', 0, $r['json']);
	return $this->reply($head . "\n\n" . $this->listText('open', $r['json']), [...$keyboard, ...$rows]);
}

private function done(int $cardId): array {
	$r = $this->api->request('POST', '/cards/' . $cardId . '/done');
	if ($r['error'] !== null) {
		return $this->error($r['error'], [[$this->button('🔙 بازگشت به کارت', 'v' . $cardId), $this->button('کارهای من', 'list')]]);
	}
	$title = '* ' . self::plain((string)($r['json']['card']['title'] ?? '')) . ' *';
	$head = !empty($r['json']['changed']) ? "✅ انجام‌شده ثبت شد:\n" . $title : "این کار قبلاً انجام‌شده بود:\n" . $title;
	return $this->withList($head, [[$this->button('↩️ برداشتن', 'r' . $cardId)]]);
}

private function notDone(int $cardId, ?string $note): array {
	$note = $note !== null ? trim($note) : '';
	$r = $this->api->request('POST', '/cards/' . $cardId . '/not-done', $note !== '' ? ['note' => $note] : null);
	if ($r['error'] !== null) {
		// not-done is not idempotent: after a lost answer nobody knows whether the comment was written
		$back = [[$this->button('🔍 نمایش کارت', 'v' . $cardId), $this->button('کارهای من', 'list')]];
		return $this->error($r['error'] === 'network' ? 'not_done_unknown' : $r['error'], $back);
	}
	$j = $r['json'];
	$lines = ["❌ انجام‌نشد ثبت شد:\n* " . self::plain((string)($j['card']['title'] ?? '')) . ' *', 'در نام شما روی کارت نظر نوشته شد.'];
	if ($note !== '') {
		$lines[] = 'یادداشت شما: ' . self::plain($note);
	}
	if (!empty($j['clearedDone'])) {
		$lines[] = 'کار دوباره باز شد.';
	}
	if (is_array($j['label'] ?? null)) {
		$lines[] = 'برچسب: ' . self::plain((string)$j['label']['title']);
	}
	return $this->withList(implode("\n", $lines), [[$this->button('🔍 نمایش کارت', 'v' . $cardId)]]);
}

private function reopen(int $cardId): array {
	$r = $this->api->request('POST', '/cards/' . $cardId . '/reopen');
	if ($r['error'] !== null) {
		return $this->error($r['error'], [[$this->button('🔍 نمایش کارت', 'v' . $cardId), $this->button('کارهای من', 'list')]]);
	}
	$title = '* ' . self::plain((string)($r['json']['card']['title'] ?? '')) . ' *';
	$head = !empty($r['json']['changed']) ? "↩️ کار دوباره باز شد:\n" . $title : "این کار انجام‌شده نبود:\n" . $title;
	return $this->withList($head, [[$this->button('🔍 نمایش کارت', 'v' . $cardId)]]);
}
```

Consequences to know:

- After **done** the card is gone from the open list (it is done now) — the Undo button is the way back to it.
- After **not done** the card is still in the list, unless the setting "also clear done" reopened it — then it moves to the open list as well. Either way it is listed where Deck has it now.
- After **reopen** the card is back in the list.
- Each write costs **two** API calls (the write and the list): at most 2 calls per button press, far below the 120 per minute of the API.
- A list of 8 cards plus a confirmation stays far below 4096 UTF-16 units; `withList()` is still cut by the last-step truncation of `reply()` if it ever grows.

### 9.3 All texts

Proposed by the assistant on 2026-12-20; **the owner corrects them**. `{…}` are placeholders. Texts in code (the note prompt, the confirmations, the button labels, the two admin and prompt messages) are in the blocks above and are not repeated here.

| Where | Persian text | English gloss |
| --- | --- | --- |
| Help (`/start`, `/help`) | سلام {first_name} 👋\nمن ربات کارهای Nextcloud هستم؛ کارهایی که در Deck به شما سپرده شده را اینجا میبینید و میتوانید نتیجه را ثبت کنید.\n\n* کارهای من * — فهرست کارهای باز\n* انجامشدهها * — کارهایی که انجام شدهاند\n* من * — حساب Nextcloud متصل به این گفتگو\n* وضعیت * — بررسی اتصال به سرور\n\nروی هر کار بزنید تا توضیحهایش را ببینید، بعد «انجام شد» یا «انجام نشد» را انتخاب کنید. | Hello … I am the Nextcloud tasks bot; here you see the cards assigned to you in Deck and can record the result. My tasks — open cards. Done — cards that are done. Me — the linked Nextcloud account. Status — connection check. Tap a card to see its details, then choose Done or Not done. |
| Unknown command | این دستور را نمیشناسم. «کارهای من» را بزنید یا `/help` را بفرستید. | I do not know this command. Tap "My tasks" or send /help. |
| Open list, header | * کارهای باز شما * ({from}–{to} از {total}): | Your open cards (x–y of n) |
| Open list, empty | کار باز ندارید 🎉 | You have no open cards |
| Done list, header | * کارهای انجامشده شما * ({from}–{to} از {total}): | Your done cards |
| Done list, empty | کار انجامشدهای ندارید. | You have no done cards |
| Card view, line 2 | {board} › {list} | |
| Card view, status | وضعیت: باز · سررسید گذشته از {date} / وضعیت: باز · سررسید امروز، {time} / وضعیت: باز · سررسید {date} / وضعیت: باز · بدون سررسید / وضعیت: انجامشده در {date} / وضعیت: بایگانیشده | open, overdue since … / due today … / due … / no due date / done at … / archived |
| Card view, labels | برچسبها: {a}، {b} | Labels |
| Card view, assignees | واگذارشده به: {a}، {b} | Assigned to |
| Card view, read-only | شما در این کار فقط میتوانید «انجام نشد» ثبت کنید (اجازهٔ ویرایش ندارید). | You can only report "not done" on this card (no edit permission). |
| Card view, attachments | پیوستها: {a}، {b} | Attachments (names only; the bot cannot send Deck files) |
| Card view, comments | نظرها (آخرین {n} از {m}):\n— {name}، {date}: {text} | Comments (latest n of m) |
| Unknown button | این دکمه دیگر معتبر نیست. | This button is no longer valid. |
| `me` | شما به حساب Nextcloud زیر متصل هستید:\n* {displayName} * ({uid})\nمنبع اتصال: {source}، وضعیت: {status} | You are linked to this Nextcloud account … Source, status |
| `ping` | اتصال برقرار است.\ndeckbot {appVersion}، Nextcloud {nextcloudVersion}، Deck {deckVersion} ({فعال یا غیرفعال}) | Connection OK … (enabled or not) |

### 9.4 Dates

The API returns UTC. The Runner prints UTC; for staff in Iran the bot should show Tehran time, and the Jalali calendar when PHP has `intl`:

```php
/**
 * 2026-12-20T10:00:00+00:00 -> ۱۴۰۵/۹/۲۹،‏ ۱۳:۳۰ (Tehran time, Jalali calendar)
 * or 2026-12-20 13:30 when the intl extension is missing. "?" for null.
 */
function faDate(?string $iso): string {
	$time = is_string($iso) ? strtotime($iso) : false;
	if ($time === false) {
		return '؟';
	}
	if (class_exists('IntlDateFormatter')) {
		$text = (new IntlDateFormatter('fa_IR@calendar=persian', IntlDateFormatter::MEDIUM, IntlDateFormatter::SHORT, 'Asia/Tehran'))->format($time);
		if (is_string($text)) {
			return $text;
		}
	}
	return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i');
}
```

The fallback branch was run with PHP 8.2 (`2026-12-20T10:00:00+00:00` → `2026-12-20 13:30`); the `intl` branch was not — XAMPP has no `intl`. `dueState` itself comes from the API, already computed in the person's Nextcloud timezone, so only the printed date depends on this function.

## 10. Errors in Persian

The API answers `{ "error": { "code", "message", "details" } }`; `code` is stable, `message` is English and for logs only. `DeckBotClient` returns `error.code`, or `network` (Nextcloud not reachable) or `http_<status>` (no JSON). `BotLogic::error()` prints `⛔ <Persian text>\n(<code>)` and adds the key `error` to the reply, which the handler uses for the admin alert. Every reply of the table gets the keyboard «بازگشت به کارت» / «کارهای من» (or «کارهای من» alone).

| `code` | Persian text | The bot |
| --- | --- | --- |
| `missing_bale_user_id` | خطای داخلی ربات: شناسهٔ بیل شما به سرور ارسال نشد. به مدیر اطلاع دهید. | cannot happen with the handler of section 5 (it drops ids that are not 2–15 digits); keep the text for safety |
| `invalid_bale_user_id` | خطای داخلی ربات: شناسهٔ بیل شما معتبر نیست. به مدیر اطلاع دهید. | same |
| `invalid_request` | ربات درخواست نامعتبری به سرور فرستاد (خطای داخلی ربات). به مدیر اطلاع دهید. | bot bug — log at ERROR with what was sent |
| `missing_token` | ربات تنظیم نشده است (توکن ندارد). به مدیر اطلاع دهید. | alert to the admins (6) |
| `invalid_token` | توکن ربات اشتباه است یا باطل شده است. به مدیر اطلاع دهید. | alert to the admins |
| `token_expired` | توکن ربات منقضی شده است. به مدیر اطلاع دهید. | alert to the admins |
| `identity_not_linked` | حساب بیل شما هنوز به Nextcloud وصل نشده است.\nدر Nextcloud به تنظیمات ← اطلاعات شخصی بروید و شناسهٔ بیل خود را در فیلد «X (formerly Twitter)» وارد کنید (فقط رقم). | tell the user how to get linked; no retry |
| `identity_ambiguous` | شناسهٔ بیل شما در بیش از یک حساب Nextcloud وارد شده است. مدیر باید آن را اصلاح کند. | no retry |
| `identity_pending` *(Phase 3)* | اتصال حساب شما در انتظار تأیید مدیر است. | no retry |
| `identity_disabled` *(Phase 3)* | مدیر اتصال حساب شما را غیرفعال کرده است. با مدیر تماس بگیرید. | no retry |
| `user_unavailable` | حساب Nextcloud شما غیرفعال یا حذف شده است. با مدیر تماس بگیرید. | no retry |
| `edit_not_allowed` | شما این کار را میبینید، اما اجازهٔ تغییرش را ندارید. صاحبتابلو باید حق «Can edit» را به شما بدهد. | the Done button is not shown when `canEdit` is false, so this only comes from a stale message |
| `card_not_found` | این کار وجود ندارد یا شما به آن دسترسی ندارید. فهرست را تازه کنید. | do not retry the same id; offer «کارهای من» |
| `card_archived` | این کار بایگانیشده است. | offer «کارهای من» |
| `board_archived` | تابلوی این کار بایگانیشده است. | offer «کارهای من» |
| `deck_unavailable` | برنامهٔ Deck برای حساب شما در دسترس نیست. به مدیر اطلاع دهید. | alert to the admins |
| `internal_error` | سرور Nextcloud خطا داد. اگر تکرار شد، این کد را به مدیر بدهید: {requestId} | `details.requestId` when present; log at ERROR |
| HTTP 429 (`http_429`, body may be empty) | درخواستها پشت سر هم زیاد بود. کمی صبر کنید و دوباره تلاش کنید. | back off; never loop |
| `http_<n>`, any other status | پاسخ غیرمنتظره از سرور (HTTP {n}). کمی بعد دوباره تلاش کنید. | log status and code |
| `network` | سرور Nextcloud در دسترس نیست. کمی بعد دوباره تلاش کنید. | done / reopen may be repeated by the user; see the next row |
| `not_done_unknown` | اتصال در وسط کار قطع شد؛ مطمئن نیستیم «انجام نشد» ثبت شد یا نه. کارت را باز کنید و اگر نظری اضافه نشده بود، دوباره تلاش کنید. | used **instead of** `network` after a not-done call; never retried automatically |
| unknown code | پاسخ غیرمنتظره از سرور. کمی بعد دوباره تلاش کنید. | fallback of `BotLogic::error()` |

Two things the bot can rely on (02, section 5): a card the person may not read is `card_not_found`, exactly like a card that does not exist; `edit_not_allowed` comes only from writes.

## 11. Configuration, logging, deployment

### 11.1 Configuration

<!-- file: config.example.php -->
```php
<?php
/**
 * Configuration of the bot (docs/DeckBotModule/08-bale-bot.md, section 11). Copy to config.php
 * (git-ignored) and fill it in. On the bot machine config.php lives outside the web root
 * (e.g. /etc/deckbot-bot/config.php) and is readable by PHP only. It holds three secrets:
 * the deckbot token, the Bale bot token and the webhook path.
 *
 * Constants, not a returned array: nothing here can be printed by a web request.
 */
declare(strict_types=1);

// --- secrets ---
const NC_BOT_TOKEN = 'PASTE-THE-DECKBOT-TOKEN';          // Settings > Administration > Deck Bot API, shown once at creation
const BALE_BOT_TOKEN = '123456789:PASTE-THE-TOKEN-FROM-BOTFATHER';
const WEBHOOK_PATH = '/hook-PASTE-48-HEX-CHARACTERS';     // php -r 'echo "/hook-" . bin2hex(random_bytes(24));'

// --- addresses ---
const NC_BASE_URL = 'https://cloud.example.com';         // Nextcloud base URL, HTTPS, no trailing slash
const BALE_API_BASE = 'https://tapi.bale.ai';

// --- files (all outside the web root) ---
const LOG_FILE = '/var/log/deckbot-bot/bot.log';
const STATE_DIR = '/var/lib/deckbot-bot';                 // must be writable by PHP
const LOGIC_DIR = '/srv/deckbot-bot/logic';               // where BotLogic.php and DeckBotClient.php were copied to

// --- behaviour ---
const LOG_LEVEL = 'INFO';                                 // DEBUG | INFO | WARN | ERROR
const NOTE_TIMEOUT = 600;                                 // seconds the note prompt waits for the text
const POLL_TIMEOUT = 30;                                  // long polling only: seconds one getUpdates call waits
const ALLOWED_BALE_IDS = [];                              // e.g. ['912345678', ...]; [] = every linked Bale id
const ADMIN_BALE_IDS = [];                                // told when Nextcloud answers missing_token, invalid_token, token_expired or deck_unavailable
```

| Secret | Where it comes from | Where it lives |
| --- | --- | --- |
| `NC_BOT_TOKEN` | Settings → Administration → Deck Bot API, shown once | `config.php` of the bot; in this repository only in the git-ignored `Runner/config.php` and `.secrets/` |
| `BALE_BOT_TOKEN` | @botfather in Bale | `config.php` of the bot; locally in `.secrets/` (git-ignored) |
| `WEBHOOK_PATH` | `php -r 'echo "/hook-" . bin2hex(random_bytes(24));'` | `config.php` **and** the nginx server block |

**None of the three ever goes into a committed file.** The pre-commit hook (`.githooks/pre-commit`) refuses a bot token pattern and every value of `.secrets/server.env` and `Runner/config.php`; `bot/config.php`, `bot/state/` and `bot/logs/` are in `.gitignore` since 2026-12-20, before the folder exists. On the bot machine `config.php` is outside the web root, owned by `root:www-data`, mode `0640`.

### 11.2 Logging

<!-- file: src/Log.php -->
```php
<?php
/**
 * JSON-lines log of the bot. Context may carry ids, codes and durations - never tokens,
 * the webhook path, card texts or notes (docs/DeckBotModule/08-bale-bot.md, section 10).
 */
declare(strict_types=1);

final class Log {
	private const LEVELS = ['DEBUG' => 0, 'INFO' => 1, 'WARN' => 2, 'ERROR' => 3];

	public function __construct(private string $file) {
	}

	public function debug(string $event, string $message, array $context = []): void {
		$this->line('DEBUG', $event, $message, $context);
	}

	public function info(string $event, string $message, array $context = []): void {
		$this->line('INFO', $event, $message, $context);
	}

	public function warn(string $event, string $message, array $context = []): void {
		$this->line('WARN', $event, $message, $context);
	}

	public function error(string $event, string $message, array $context = []): void {
		$this->line('ERROR', $event, $message, $context);
	}

	/** 12 hex characters of the SHA-256 of a Bale id: enough to follow one user in the log, not to read ids. */
	public static function hash(string $id): string {
		return substr(hash('sha256', $id), 0, 12);
	}

	private function line(string $level, string $event, string $message, array $context): void {
		$configured = defined('LOG_LEVEL') && is_string(LOG_LEVEL) ? LOG_LEVEL : 'INFO';
		if (self::LEVELS[$level] < (self::LEVELS[$configured] ?? 1)) {
			return;
		}
		$record = ['ts' => gmdate('Y-m-d\TH:i:s') . '.' . sprintf('%03d', (int)(microtime(true) * 1000) % 1000) . 'Z', 'level' => $level, 'event' => $event, 'message' => $message] + $context;
		@file_put_contents($this->file, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);
	}
}
```

| Rule | Detail |
| --- | --- |
| Format | one JSON object per line: `ts` (UTC, milliseconds), `level`, `event`, `message`, plus ids |
| Levels | `DEBUG` (drops, double taps), `INFO` (default in production), `WARN` (failed Bale calls, oddities), `ERROR` (failed updates, crashes, config errors) |
| Never logged | both tokens, the webhook path, card titles and descriptions, notes, Bale URLs, PHP traces with arguments |
| Users in the log | a Bale id appears as `Log::hash()`: 12 hex characters of its SHA-256 — enough to follow one person through a day, not to read ids off a log file |
| Rotation | `logrotate`, daily, 14 files, compress (snippet in 11.3) |
| Reading | `grep '"level":"ERROR"' /var/log/deckbot-bot/bot.log`, or `jq` over the lines |

### 11.3 Deployment on the other machine

Assumed: a Linux host with nginx and PHP-FPM 8.1+ that can reach the Nextcloud domain. Nothing is installed on the Nextcloud server.

**1. Files** (from a checkout of the repository, or copied by hand):

| On the bot machine | From |
| --- | --- |
| `/srv/deckbot-bot/src/` | `bot/src/` of this document: `webhook.php`, `common.php`, `Handler.php`, `BaleClient.php`, `State.php`, `Log.php` |
| `/srv/deckbot-bot/bin/poll.php` | `bot/bin/poll.php` (only for the polling mode) |
| `/srv/deckbot-bot/logic/` | `Runner/BotLogic.php` and `Runner/DeckBotClient.php` |
| `/srv/deckbot-bot/empty/` | an empty directory — the document root of nginx |
| `/etc/deckbot-bot/config.php` | from `config.example.php`, filled in (`root:www-data`, `0640`) |
| `/var/lib/deckbot-bot/`, `/var/log/deckbot-bot/` | writable by PHP (`www-data`, `0750` / `0640`) |

**2. nginx** — the secret path is the only door:

```nginx
server {
    listen 443 ssl;                              # Bale also allows port 88
    server_name bot.example.com;                 # any name with a valid certificate (Let's Encrypt)
    ssl_certificate     /etc/letsencrypt/live/bot.example.com/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/bot.example.com/privkey.pem;

    root /srv/deckbot-bot/empty;

    location = /hook-PASTE-48-HEX-CHARACTERS {   # exactly WEBHOOK_PATH of config.php
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME /srv/deckbot-bot/src/webhook.php;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }
    location / { return 404; }
}
```

Check: `curl -s -o /dev/null -w '%{http_code}\n' https://bot.example.com/anything` → `404`; the same on the secret path with `-X POST` → `200`.

**3. PHP-FPM** — the default pool is enough; in `php.ini` for FPM: `zend.exception_ignore_args = On`, `expose_php = Off`, `opcache.validate_timestamps = On` (so an updated file is active without a restart, after `opcache.revalidate_freq`, 60 s by default). Extensions: `curl`, `mbstring`; `intl` optional; `pcntl` is available in PHP's command-line SAPI in the common Linux packages (used by the poller only).

**4. systemd unit** — only for the polling mode (`/etc/systemd/system/deckbot-bot.service`):

```ini
[Unit]
Description=deckbot Bale bot (long polling)
After=network-online.target
Wants=network-online.target

[Service]
User=www-data
ExecStart=/usr/bin/php /srv/deckbot-bot/bin/poll.php
Restart=always
RestartSec=5
KillMode=mixed
NoNewPrivileges=true
PrivateTmp=true
ProtectHome=true
ProtectSystem=strict
ReadWritePaths=/var/lib/deckbot-bot /var/log/deckbot-bot

[Install]
WantedBy=multi-user.target
```

**5. logrotate** (`/etc/logrotate.d/deckbot-bot`):

```
/var/log/deckbot-bot/bot.log {
    daily
    rotate 14
    compress
    missingok
    notifempty
    su www-data www-data
}
```

**6. Order of the first start:** files → `config.php` → nginx and PHP-FPM → `getMe` → `deleteWebhook` → `setWebhook` → `getWebhookInfo` → the Bale test plan (12.3). Firewall: inbound only 443 (or 88), outbound 443.

**Update:** replace the files under `/srv/deckbot-bot/`, wait a minute (opcache) or `systemctl reload php8.2-fpm`. Changing `WEBHOOK_PATH` means nginx, `config.php` **and** `setWebhook`.

## 12. Test plan

### 12.1 What is verified today, and how to repeat it

The reference code of this document was tested on 2026-12-20 with PHP 8.2.35 on the owner's machine, without Bale and without the real server: `mock-api.php` (a mock of the deckbot API with six cards) behind `php -S 127.0.0.1:8765`, and a second `php -S` that serves `webhook.php`. The harness is in `.build/doc08/` of the repository folder (git-ignored; `gen.php` there builds this document from the tested files, so the code blocks above are the tested code).

| Harness | Checks | Covers |
| --- | --- | --- |
| `test.php` (handler, unit) | 50 | non-private and malformed updates cause no Bale call; `from.id` only (never `reply_to_message`); `update_id` de-duplication; `answerCallbackQuery` first; `editMessageText` on the same message; note prompt (pending state, double tap, note, skip, cancel, another card, non-text message, expiry, cooldown); done / reopen; refreshed list with and without the done card; error code in the reply; `sendMessage` fallback; allow-list; admin alert once; note cleaned and cut; word normalisation; nothing secret in the log; Markdown neutralisation; UTF-16 truncation; `BaleClient` (JSON, `null` left out, failure envelope) |
| `e2e.sh` (webhook, poller) | 21 | 404 on other paths and on GET; 200 on garbage and on an oversized body; group message handled by nobody; two updates recorded; no failed Bale call; poller: second instance refused, offset = last id + 1, restart handles nothing again, back-off 1 s / 2 s, `retry_after` 3 s honoured |

Repeat: `php -S 127.0.0.1:8765 mock-api.php` and `php -S 127.0.0.1:8766 -t public public/index.php` in `.build/doc08`, then `php test.php` and `bash e2e.sh` there. `gen.php` rebuilds the document after a change to one of the files; `extract.php` and `assemble.php` do the reverse (the code out of the document into `doc08-from-doc/`, with `BotLogic.php` assembled from the Runner file and the delta), which is how it was checked that the document carries the tested code. On Windows the poller is stopped by `-d max_execution_time` in the harness; under systemd it ends on `SIGTERM`.

**Not covered by the harness:** the real Bale API and clients, the real nginx / php-fpm setup, the Jalali branch of `faDate()`, `pcntl` signal handling, and `fastcgi_finish_request()` (it does not exist under `php -S`).

### 12.2 Phase 1 — the Runner (no Bale)

Goal: the texts and the refreshed list are right before Bale sees them. Only the test board is touched.

| # | Step | Expected |
| --- | --- | --- |
| R1 | Apply the delta of 9.2 and the texts of 9.1 / 9.3 to `Runner/BotLogic.php` | `php -l` clean; `deploy/smoke/runner-walk.php` runs (update its expectations to the Persian texts) |
| R2 | Runner: «my tasks» | header «کارهای باز شما (1–3 از 3)»; B ⚠️ (507) first, then 506 and 508 |
| R3 | Card 506 | Persian lines; buttons انجام شد / انجام نشد / باز کردن در Deck / کارهای من |
| R4 | **Open in Deck** | the browser opens card 506 — **closes assumption A10** |
| R5 | Done | confirmation + list **without** 506 + button برداشتن; Deck UI shows 506 done |
| R6 | برداشتن (reopen) | 506 back in the list; Deck UI shows it open |
| R7 | Not done with a note (the Runner's note field stands in for the prompt) | comment on 506 with the note; confirmation + list; `label` line only when a label is configured |
| R8 | Card 510 (archived) from `status=all`, and cards 1 / 999999999 | `(card_archived)` when Done is pressed on it from a stale button; `(card_not_found)` |
| R9 | Error switches: no token, wrong token, Bale id none / `abc12` / unknown, cookie replay | the Persian text of section 10 with the code in parentheses |
| R10 | A card on the test board with a 3000-character description containing `* _ [ ] `` ` and emoji | description cut at 2500 units with `…`; Markdown characters gone; the message is under 4096 units |

### 12.3 Phase 2 — Bale, with the owner's own account only

Only the owner's Bale id is linked, so nothing can happen to other accounts. **Only cards of the board "DeckBot test" are touched (A 506 … F 511); the two real done cards that appear in the done list are never pressed.** Check the results in the Deck web UI and in `bot.log`.

| # | Step | Expected |
| --- | --- | --- |
| T1 | `getMe` | `ok: true`, the bot's username |
| T2 | A test call of `sendMessage` to the owner's chat with a `reply_markup` object in a JSON body | the button shows — confirms the JSON shape (6) |
| T3 | `/start` in a private chat | help text in Persian; `* … *` rendered bold and right-to-left |
| T4 | «کارهای من» | B ⚠️ first, then A and C; the order of the API |
| T5 | Tap a card | the **same** message becomes the card view; no new message; the button's loading state ends |
| T6 | «باز کردن در Deck» | the card opens in a logged-in browser (A10, also from the phone) |
| T7 | «انجام نشد» → prompt → type a text | no comment before the text; then **one** comment with the note; the prompt message becomes confirmation + list |
| T8 | Tap «انجام نشد» twice as fast as possible | one prompt, no second comment; no "message is not modified" error visible |
| T9 | Prompt → «بدون یادداشت»; prompt → «انصراف» (also typed with half-space / Arabic letters) | not-done without a note; back to the card view |
| T10 | «انجام شد» on card A | confirmation + list without A + برداشتن; Deck UI: A done, activity by the owner's account, no login notification |
| T11 | «برداشتن» | A back in the list; Deck UI: open |
| T12 | Done twice (stale button on an old message) | second answer: «این کار قبلاً انجامشده بود»; one activity entry only |
| T13 | Stale «انجام نشد» on an old message right after T7 | dropped by the cooldown (nothing happens) — after 30 s it opens a new prompt |
| T14 | On an old Bale client, if one is at hand (callback id starting with `1`) | one WARN line in the log for `answerCallbackQuery`; the message still changes |
| T15 | `me`, `ping` | linked account; versions |
| T16 | Add the bot to a test group with only the owner in it; send «کارهای من»; press an old button there | **no reaction**; a `DEBUG` line "not a private chat" |
| T17 | During a prompt: send a photo | «لطفاً دلیل … متن بفرستید»; the prompt stays; then the text works |
| T18 | Stop nginx for a minute, send two commands, start nginx | record what Bale does (redelivers or not) — **fills the gap in 13** |
| T19 | `curl -X POST https://<bot host>/<wrong path>` and the secret path with a forged update of another `from.id` | 404; and the forged update is handled only when that id is allow-listed and linked — the demonstration of why the path is secret |
| T20 | Read `bot.log` | no token, no webhook path, no note, no Bale id in clear |

Phase 3 (when a second test account exists, on a test instance): a second user with the same buttons at the same time, `identity_ambiguous`, `edit_not_allowed` from a stale Done button.

## 13. Not verified — facts about Bale to confirm first

`docs/Bale-Api.md` is a translation of the official pages; these points are either not in it or not tested with real Bale. Each has a test in 12.3.

| # | Open point | Until then |
| --- | --- | --- |
| B1 | Webhook: timeout after which Bale gives up; whether it retries on non-2xx; what happens to updates sent while the endpoint is down | answer 200 immediately (4.1); test T18 |
| B2 | Whether Bale accepts `reply_markup` as a JSON object inside a JSON body | T2 |
| B3 | Rendering of `*` bold inside right-to-left Persian text | T3 |
| B4 | Callback ids starting with `1` (old clients): does `answerCallbackQuery` really fail there, and does the client clear the loading state? | T14 |
| B5 | "message is not modified" on an identical edit; the exact error text of a message over 4096 UTF-16 units | T8, R10 |
| B6 | Whether Bale publishes the IP addresses its webhooks come from | no IP allow-list |
| B7 | Bale user ids ≤ 15 digits (assumption A8) | first `getUpdates` |
| B8 | Whether `edited_message` arrives for a user's message (ignored by the bot either way) | — |
| B9 | `resize_keyboard` of the reply keyboard | leave it away if rejected |
| B10 | A webhook on port 88 works as documented | use 443 |

## 14. Before the first staff member uses it

- [ ] Phase 1 (Runner) walked by a person, texts corrected by the owner
- [ ] Phase 2 (Bale) green for the owner's account; B1–B5 of section 13 answered and written back here
- [ ] A10 confirmed ("Open in Deck" opens the card)
- [ ] `config.php` outside the web root, `0640 root:www-data`; no secret in the repository (hook self-test: `.githooks/pre-commit-selftest.sh`)
- [ ] `ALLOWED_BALE_IDS` filled with the staff who should use the bot; `ADMIN_BALE_IDS` with the administrator's Bale id (the administrator has to have sent `/start` to the bot once)
- [ ] Every staff member linked ([03, section 3](03-identity-mapping.md#3-how-a-user-gets-linked)) and told to set the visibility of the profile field to private
- [ ] HTTPS with a valid certificate on the bot host; port 443 (or 88) only
- [ ] `logrotate` in place; `LOG_LEVEL` = `INFO`
- [ ] After every Deck or Nextcloud upgrade: the regression of [07, section 2.3](07-deployment-and-testing.md#23-after-a-nextcloud-or-deck-upgrade) — the bot itself needs no change
