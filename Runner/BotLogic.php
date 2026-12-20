<?php
/**
 * The conversation logic of the future Bale bot, without the Bale transport: a chat message or an
 * inline button (callback_data) goes in, a reply (text + inline keyboard) comes out.
 * The Runner renders the reply in the page; the bot will send it with sendMessage / editMessageText.
 *
 * callback_data (1-64 bytes, docs/Bale-Api.md):
 *   v<id>  view card         d<id>  done            n<id>  not done (asks for a note first, see askNote)
 *   r<id>  reopen            list   open cards      po<offset> / pd<offset>  page of open / done cards
 *
 * "Not done" is not idempotent, so the button never reports directly: n<id> shows the note prompt
 * (askNote), the next text of the person is answered by answerNote(). Who keeps the "note pending"
 * state is the caller: the Runner page in a variable, the bot in its State store.
 *
 * Texts are English for now; the bot will replace them by Persian texts (the error codes stay).
 */
declare(strict_types=1);

final class BotLogic {
	public const PAGE_SIZE = 8;
	public const MAX_TEXT_UTF16 = 4096;
	public const DESCRIPTION_UTF16 = 2500;
	public const SHOWN_COMMENTS = 3;
	/** Sent instead of a note: the card is reported without one. Compared like noteWord(). */
	public const NOTE_WORDS = ['skip', 'without note', 'no note'];
	/** Cancels the note prompt; nothing is written. Compared like noteWord(). */
	public const CANCEL_WORDS = ['cancel', 'abort'];

	/** Message per error.code of 02-bot-api.md, section 5 (what the user would read). */
	private const ERRORS = [
		'missing_bale_user_id' => 'The bot did not send your Bale id (bot bug).',
		'invalid_bale_user_id' => 'The Bale id sent by the bot is not valid (bot bug).',
		'invalid_request' => 'The bot sent an invalid request (bot bug).',
		'missing_token' => 'The bot is not configured: no token.',
		'invalid_token' => 'The bot is not configured: the token is wrong or revoked. Please tell the administrator.',
		'token_expired' => 'The bot token has expired. Please tell the administrator.',
		'identity_not_linked' => 'Your Bale account is not linked yet. Enter your Bale id in Nextcloud: Settings > Personal info > X (formerly Twitter).',
		'identity_ambiguous' => 'Your Bale id is entered in more than one Nextcloud account. An administrator has to fix it.',
		'identity_pending' => 'Your link waits for approval by an administrator.',
		'identity_disabled' => 'An administrator disabled your link. Please contact the administrator.',
		'user_unavailable' => 'Your Nextcloud account is disabled. Please contact the administrator.',
		'edit_not_allowed' => 'You can read this card but not change it. The board owner has to give you "Can edit".',
		'card_not_found' => 'This card does not exist or you cannot see it. Refresh the list.',
		'card_archived' => 'This card is archived.',
		'board_archived' => 'The board of this card is archived.',
		'deck_unavailable' => 'Deck is not available for your account. Please tell the administrator.',
		'internal_error' => 'The server had an error. Please try again later.',
		'network' => 'Nextcloud is not reachable right now.',
	];

	public function __construct(private DeckBotClient $api) {
	}

	/** @return array{text: string, keyboard: list<list<array<string, string>>>} */
	public function handleText(string $text): array {
		$command = mb_strtolower(trim($text));
		return match ($command) {
			'/start', '/help', 'help' => $this->reply("Hello! Commands: * my tasks *, * done list *, * me *, * ping *.", [[$this->button('My tasks', 'list')]]),
			'/tasks', 'my tasks', 'tasks' => $this->cardList('open', 0),
			'/done', 'done list' => $this->cardList('done', 0),
			'/me', 'me' => $this->me(),
			'/ping', 'ping' => $this->ping(),
			default => $this->reply('Unknown command. Try * my tasks *.', [[$this->button('My tasks', 'list')]]),
		};
	}

	/**
	 * @param string|null $note only for a programmatic call: with it the report is sent at once
	 *   (the smoke walk); without it the button shows the note prompt, like the bot does
	 * @return array{text: string, keyboard: list<list<array<string, string>>>}
	 */
	public function handleCallback(string $data, ?string $note = null): array {
		if ($data === 'list') {
			return $this->cardList('open', 0);
		}
		if (preg_match('/^p([od])(\d{1,6})$/', $data, $m) === 1) {
			return $this->cardList($m[1] === 'o' ? 'open' : 'done', (int)$m[2]);
		}
		if (preg_match('/^([vdnr])(\d{1,12})$/', $data, $m) !== 1) {
			return $this->reply('Unknown button.', [[$this->button('Back', 'list')]]);
		}
		$cardId = (int)$m[2];
		return match ($m[1]) {
			'v' => $this->cardView($cardId),
			'd' => $this->done($cardId),
			'n' => $note === null ? $this->askNote($cardId) : $this->notDone($cardId, $note),
			'r' => $this->reopen($cardId),
		};
	}

	/**
	 * The note prompt: replaces the card view, so the "Not done" button is gone until the prompt is answered.
	 * The reply carries "noteFor" = card id: the caller keeps that as "a note is pending for this card".
	 * @return array{text: string, keyboard: list<list<array<string, string>>>, noteFor?: int}
	 */
	public function askNote(int $cardId): array {
		$r = $this->api->request('GET', '/cards/' . $cardId);
		if ($r['error'] !== null) {
			return $this->error($r['error'], [[$this->button('Back', 'list')]]);
		}
		return $this->reply(
			"Why was this not done?\nWrite the reason and send it, or send * skip * to report without a note, * cancel * to go back.\n\n* "
			. self::plain((string)($r['json']['card']['title'] ?? '')) . ' *',
			[[$this->button('Cancel', 'v' . $cardId)]],
		) + ['noteFor' => $cardId];
	}

	/**
	 * The text the person sends while a note is pending for the card: cancel, report without a note,
	 * or the text is the note. Call it only once per prompt (not-done is not idempotent).
	 * @return array{text: string, keyboard: list<list<array<string, string>>>}
	 */
	public function answerNote(int $cardId, string $text): array {
		$word = self::noteWord($text);
		if (in_array($word, self::CANCEL_WORDS, true)) {
			$reply = $this->cardView($cardId);
			$reply['text'] = "Cancelled, nothing was written.\n\n" . $reply['text'];
			return $reply;
		}
		return $this->notDone($cardId, in_array($word, self::NOTE_WORDS, true) ? '' : $text);
	}

	/** Makes a typed word comparable: lower-case, spaces collapsed (the bot adds the Persian letter rules). */
	public static function noteWord(string $text): string {
		return (string)preg_replace('/\s+/u', ' ', mb_strtolower(trim($text)));
	}

	// ------------------------------------------------------------------ screens

	private function ping(): array {
		$r = $this->api->request('GET', '/ping');
		if ($r['error'] !== null) {
			return $this->error($r['error']);
		}
		$j = $r['json'];
		return $this->reply(sprintf("Connection ok.\ndeckbot %s, Nextcloud %s, Deck %s (%s)",
			$j['appVersion'] ?? '?', $j['nextcloudVersion'] ?? '?', $j['deckVersion'] ?? '-',
			!empty($j['deckEnabled']) ? 'enabled' : 'NOT enabled'), []);
	}

	private function me(): array {
		$r = $this->api->request('GET', '/me');
		if ($r['error'] !== null) {
			return $this->error($r['error']);
		}
		$user = $r['json']['user'] ?? [];
		$identity = $r['json']['identity'] ?? [];
		return $this->reply(sprintf("You are linked to * %s * (%s).\nSource: %s, status: %s",
			self::plain((string)($user['displayName'] ?? '')), self::plain((string)($user['uid'] ?? '')),
			$identity['source'] ?? '?', $identity['status'] ?? '?'), [[$this->button('My tasks', 'list')]]);
	}

	private function cardList(string $status, int $offset): array {
		$r = $this->api->request('GET', sprintf('/cards?status=%s&limit=%d&offset=%d', $status, self::PAGE_SIZE, $offset));
		if ($r['error'] !== null) {
			return $this->error($r['error']);
		}
		$total = (int)($r['json']['total'] ?? 0);
		$cards = $r['json']['cards'] ?? [];
		if ($total === 0) {
			return $this->reply($status === 'open' ? 'You have no open cards.' : 'You have no done cards.', [[$this->button('My tasks', 'list')]]);
		}

		$keyboard = [];
		foreach ($cards as $card) {
			$mark = match ($card['dueState'] ?? 'none') {
				'overdue' => '⚠️ ',
				'today' => '⏰ ',
				default => $card['status'] === 'done' ? '✅ ' : '',
			};
			$keyboard[] = [$this->button($mark . self::plain(mb_substr((string)$card['title'], 0, 60)), 'v' . (int)$card['id'])];
		}
		$letter = $status === 'open' ? 'o' : 'd';
		$paging = [];
		if ($offset > 0) {
			$paging[] = $this->button('◀ Previous', 'p' . $letter . max(0, $offset - self::PAGE_SIZE));
		}
		if ($offset + count($cards) < $total) {
			$paging[] = $this->button('Next ▶', 'p' . $letter . ($offset + self::PAGE_SIZE));
		}
		if ($paging !== []) {
			$keyboard[] = $paging;
		}

		$title = $status === 'open' ? 'Your open cards' : 'Your done cards';
		return $this->reply(sprintf('* %s * (%d-%d of %d):', $title, $offset + 1, $offset + count($cards), $total), $keyboard);
	}

	private function cardView(int $cardId): array {
		$r = $this->api->request('GET', '/cards/' . $cardId);
		if ($r['error'] !== null) {
			return $this->error($r['error'], [[$this->button('Back', 'list')]]);
		}
		$card = $r['json']['card'];
		return $this->reply($this->cardText($card), $this->cardKeyboard($card));
	}

	private function done(int $cardId): array {
		$r = $this->api->request('POST', '/cards/' . $cardId . '/done');
		if ($r['error'] !== null) {
			return $this->error($r['error'], [[$this->button('Back to the card', 'v' . $cardId), $this->button('Back', 'list')]]);
		}
		$title = self::plain((string)($r['json']['card']['title'] ?? ''));
		$text = !empty($r['json']['changed']) ? "✅ Marked as done:\n* " . $title . ' *' : 'This card was already done: ' . $title;
		return $this->reply($text, [[$this->button('Undo (reopen)', 'r' . $cardId), $this->button('Back', 'list')]]);
	}

	private function notDone(int $cardId, ?string $note): array {
		$note = $note !== null ? trim($note) : '';
		$r = $this->api->request('POST', '/cards/' . $cardId . '/not-done', $note !== '' ? ['note' => $note] : null);
		if ($r['error'] !== null) {
			return $this->error($r['error'], [[$this->button('Back to the card', 'v' . $cardId), $this->button('Back', 'list')]]);
		}
		$j = $r['json'];
		$lines = ["❌ Reported as not done:\n* " . self::plain((string)($j['card']['title'] ?? '')) . ' *', 'A comment was added in your name.'];
		if (!empty($j['clearedDone'])) {
			$lines[] = 'The card is open again.';
		}
		if (is_array($j['label'] ?? null)) {
			$lines[] = 'Label: ' . self::plain((string)$j['label']['title']);
		}
		// the comment as Deck stored it: the admin's template with the note
		if (is_string($j['comment']['message'] ?? null)) {
			$lines[] = 'Comment on the card: ' . self::plain($j['comment']['message']);
		}
		return $this->reply(implode("\n", $lines), [[$this->button('Back to the card', 'v' . $cardId), $this->button('Back', 'list')]]);
	}

	private function reopen(int $cardId): array {
		$r = $this->api->request('POST', '/cards/' . $cardId . '/reopen');
		if ($r['error'] !== null) {
			return $this->error($r['error'], [[$this->button('Back to the card', 'v' . $cardId), $this->button('Back', 'list')]]);
		}
		$title = self::plain((string)($r['json']['card']['title'] ?? ''));
		$text = !empty($r['json']['changed']) ? "↩️ Open again:\n* " . $title . ' *' : 'This card was not done: ' . $title;
		return $this->reply($text, [[$this->button('Show the card', 'v' . $cardId), $this->button('Back', 'list')]]);
	}

	// ------------------------------------------------------------------ building blocks

	/** @param array<string, mixed> $card full card object of 02-bot-api.md */
	private function cardText(array $card): string {
		$due = match ($card['dueState'] ?? 'none') {
			'overdue' => 'overdue since ' . self::shortDate($card['dueDate']),
			'today' => 'due today ' . self::shortDate($card['dueDate']),
			'future' => 'due ' . self::shortDate($card['dueDate']),
			default => 'no due date',
		};
		$lines = [
			'* ' . self::plain((string)$card['title']) . ' *',
			self::plain((string)$card['board']['title']) . ' › ' . self::plain((string)$card['stack']['title']),
			'Status: ' . $card['status'] . ' · ' . $due,
		];
		if (!empty($card['labels'])) {
			$lines[] = 'Labels: ' . implode(', ', array_map(static fn (array $l): string => self::plain((string)$l['title']), $card['labels']));
		}
		if (!empty($card['assignedUsers'])) {
			$lines[] = 'Assigned: ' . implode(', ', array_map(static fn (array $a): string => self::plain((string)($a['displayName'] ?? $a['id'])), $card['assignedUsers']));
		}
		if (!$card['canEdit']) {
			$lines[] = 'You can only report "not done" on this card (no edit permission).';
		}
		$description = trim((string)($card['description'] ?? ''));
		if ($description !== '') {
			$lines[] = '';
			$lines[] = self::truncateUtf16(self::plain($description), self::DESCRIPTION_UTF16);
		}
		if (!empty($card['attachments'])) {
			$lines[] = '';
			$lines[] = 'Attachments: ' . implode(', ', array_map(static fn (array $a): string => self::plain((string)$a['name']), $card['attachments']));
		}
		$comments = array_slice($card['comments'] ?? [], 0, self::SHOWN_COMMENTS);
		if ($comments !== []) {
			$lines[] = '';
			$lines[] = sprintf('Comments (latest %d of %d):', count($comments), (int)$card['commentsCount']);
			foreach ($comments as $comment) {
				$lines[] = '— ' . self::plain((string)$comment['actorDisplayName']) . ', ' . self::shortDate($comment['createdAt']) . ': '
					. self::truncateUtf16(self::plain(preg_replace('/\s+/u', ' ', (string)$comment['message']) ?? ''), 300);
			}
		}
		return self::truncateUtf16(implode("\n", $lines), self::MAX_TEXT_UTF16);
	}

	/** @param array<string, mixed> $card */
	private function cardKeyboard(array $card): array {
		$id = (int)$card['id'];
		$row = [];
		if ($card['status'] === 'open' && $card['canEdit']) {
			$row[] = $this->button('✅ Done', 'd' . $id);
		}
		if ($card['status'] === 'done' && $card['canEdit']) {
			$row[] = $this->button('↩️ Reopen', 'r' . $id);
		}
		if ($card['status'] !== 'archived') {
			$row[] = $this->button('❌ Not done', 'n' . $id);
		}
		$keyboard = $row === [] ? [] : [$row];
		$keyboard[] = [['text' => 'Open in Deck', 'url' => (string)$card['url']]];
		$keyboard[] = [$this->button('Back', 'list')];
		return $keyboard;
	}

	private function error(string $code, array $keyboard = []): array {
		$text = self::ERRORS[$code] ?? 'Unexpected answer from Nextcloud.';
		return $this->reply('⛔ ' . $text . "\n(" . $code . ')', $keyboard) + ['error' => $code];
	}

	/** @return array{text: string, callback_data: string} */
	private function button(string $text, string $data): array {
		return ['text' => $text, 'callback_data' => $data];
	}

	private function reply(string $text, array $keyboard): array {
		return ['text' => $text, 'keyboard' => $keyboard];
	}

	/**
	 * Bale Markdown has no escape character: neutralise what could start formatting in user content
	 * (bold "* x *", italic "_ x _", links "[a](b)", instant view "```").
	 */
	public static function plain(string $text): string {
		$text = str_replace(['*', '`'], '', $text);
		$text = (string)preg_replace('/(^|\s)_+|_+(\s|$)/u', '$1$2', $text);
		return strtr($text, ['[' => '(', ']' => ')']);
	}

	/** Bale counts message length in UTF-16 code units (emojis count 2). */
	public static function truncateUtf16(string $text, int $max): string {
		if (strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2 <= $max) {
			return $text;
		}
		$result = '';
		$units = 0;
		foreach (mb_str_split($text) as $char) {
			$charUnits = strlen(mb_convert_encoding($char, 'UTF-16LE', 'UTF-8')) / 2;
			if ($units + $charUnits > $max - 1) {
				break;
			}
			$result .= $char;
			$units += $charUnits;
		}
		return $result . '…';
	}

	private static function shortDate(mixed $iso): string {
		$time = is_string($iso) ? strtotime($iso) : false;
		return $time === false ? '?' : gmdate('Y-m-d H:i', $time) . ' UTC';
	}
}
