<?php
/**
 * Drives the Runner page (Runner/index.php on the local XAMPP) like a person clicking through it and
 * prints every bot reply, its buttons and the API calls behind it. Pipe the output through
 * "deploy/smoke/local.sh mask": replies contain the account's display name.
 *
 *   php deploy/smoke/runner-walk.php [runner-url] [card-a] [card-archived] [card-foreign]
 *
 * Defaults: http://localhost/NextCloud-Deck-Api/Runner/, cards 506, 510, 1 (the test board, HANDOFF section 18).
 */
declare(strict_types=1);

$url = $argv[1] ?? 'http://localhost/NextCloud-Deck-Api/Runner/';
$a = $argv[2] ?? '506';
$archived = $argv[3] ?? '510';
$foreign = $argv[4] ?? '1';

// [label, kind, value, switches + note / card]
$steps = [
	['ping', 'text', 'ping', []],
	['me', 'text', 'me', []],
	['list -> my tasks', 'text', 'my tasks', []],
	['card A', 'callback', "v$a", []],
	['done', 'callback', "d$a", []],
	['done again', 'callback', "d$a", []],
	['reopen', 'callback', "r$a", []],
	['reopen again', 'callback', "r$a", []],
	['not done -> note prompt', 'callback', "n$a", []],
	['note prompt: the reason', 'note', 'Runner walk: waiting for the finance department.', ['card' => (int)$a]],
	['card A after not done', 'callback', "v$a", []],
	['not done -> note prompt', 'callback', "n$a", []],
	['note prompt: cancel', 'note', 'cancel', ['card' => (int)$a]],
	['not done -> note prompt', 'callback', "n$a", []],
	['note prompt: skip', 'note', 'skip', ['card' => (int)$a]],
	['done list', 'text', 'done list', []],
	['archived card: done', 'callback', "d$archived", []],
	['foreign card', 'callback', "v$foreign", []],
	['nonexistent card', 'callback', 'v999999999', []],
	['switch: no token', 'text', 'ping', ['token' => 'none']],
	['switch: wrong token', 'text', 'ping', ['token' => 'wrong']],
	['switch: no Bale id', 'text', 'me', ['bale' => 'none']],
	['switch: invalid Bale id', 'text', 'me', ['bale' => 'invalid']],
	['switch: unknown Bale id', 'text', 'me', ['bale' => 'unknown']],
	['row 23: store cookies', 'text', 'me', ['cookies' => 'store']],
	['row 23: replay cookies, no token', 'text', 'me', ['cookies' => 'replay', 'token' => 'none']],
];

foreach ($steps as $i => [$label, $kind, $value, $extra]) {
	$body = array_merge(['kind' => $kind, 'value' => $value, 'token' => 'ok', 'bale' => 'ok', 'cookies' => 'off'], $extra);
	$ch = curl_init($url);
	curl_setopt_array($ch, [
		CURLOPT_POST => true,
		CURLOPT_POSTFIELDS => json_encode($body),
		CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT => 60,
	]);
	$raw = (string)curl_exec($ch);
	$data = json_decode($raw, true);
	printf("\n=== %d. %s  (%s %s)\n", $i + 1, $label, $kind, $value);
	if (!is_array($data) || !isset($data['reply'])) {
		echo 'RUNNER FAILED: HTTP ' . curl_getinfo($ch, CURLINFO_RESPONSE_CODE) . ' ' . substr($raw, 0, 300) . "\n";
		continue;
	}
	foreach ($data['traffic'] as $call) {
		printf("  api: %s %s -> %d%s\n", $call['method'], preg_replace('#^https?://[^/]+/index.php/apps/deckbot/api/v1#', '', $call['url']), $call['status'],
			$call['setCookie'] ? '' : ' (no cookie)');
	}
	echo '  ' . str_replace("\n", "\n  ", $data['reply']['text']) . "\n";
	foreach ($data['reply']['keyboard'] as $row) {
		echo '  [' . implode('] [', array_map(static fn (array $b): string => $b['text'] . ' = ' . ($b['callback_data'] ?? 'url'), $row)) . "]\n";
	}
}
