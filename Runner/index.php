<?php
/**
 * Runner — local bot test page (docs/DeckBotModule/07-deployment-and-testing.md, section 6).
 *
 * Behaves like an opened Bale chat with the future bot, but calls the REAL deckbot API of the
 * Nextcloud server in Runner/config.php. Nothing is sent to tapi.bale.ai. The conversation logic
 * lives in BotLogic.php (reusable by the bot), the HTTP calls in DeckBotClient.php.
 *
 * Open: http://localhost/NextCloud-Deck-Api/Runner/   (answers only to requests from this machine)
 */
declare(strict_types=1);

// The page holds a token that can act as every linked Bale id: never serve it to other machines.
if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
	http_response_code(403);
	exit('The Runner answers only to requests from this machine.');
}

if (!is_file(__DIR__ . '/config.php')) {
	http_response_code(500);
	exit('Runner/config.php is missing: copy config.example.php to config.php and fill it in.');
}
if (!function_exists('curl_init') && !extension_loaded('openssl')) {
	http_response_code(500);
	exit('The PHP of the web server has neither the curl nor the openssl extension; HTTPS calls are impossible.');
}
require __DIR__ . '/config.php';
require __DIR__ . '/DeckBotClient.php';
require __DIR__ . '/BotLogic.php';

const DATA_DIR = __DIR__ . '/data_test';
const JAR_FILE = DATA_DIR . '/jar.txt';
const UNKNOWN_BALE_ID = '100000001';
const INVALID_BALE_ID = 'abc12';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
	header('Content-Type: application/json; charset=utf-8');
	$in = json_decode((string)file_get_contents('php://input'), true);
	// kind "note": the text answers the note prompt that is pending for card "card" (askNote).
	$kind = is_array($in) ? ($in['kind'] ?? '') : '';
	if (!is_array($in) || !is_string($in['value'] ?? null) || !in_array($kind, ['text', 'callback', 'note'], true)
		|| ($kind === 'note' && (!is_int($in['card'] ?? null) || $in['card'] < 1))) {
		http_response_code(400);
		echo json_encode(['message' => 'bad request']);
		exit;
	}

	$token = match ($in['token'] ?? 'ok') {
		'none' => null,
		'wrong' => str_repeat('x', 40),
		default => BOT_TOKEN,
	};
	$bale = match ($in['bale'] ?? 'ok') {
		'none' => null,
		'invalid' => INVALID_BALE_ID,
		'unknown' => UNKNOWN_BALE_ID,
		default => TEST_BALE_ID,
	};
	$jar = null;
	$cookies = null;
	if (in_array($in['cookies'] ?? 'off', ['store', 'replay'], true)) {
		if (!is_dir(DATA_DIR)) {
			mkdir(DATA_DIR, 0700, true);
			file_put_contents(DATA_DIR . '/.htaccess', "Require all denied\n");
		}
		if ($in['cookies'] === 'store') {
			@unlink(JAR_FILE);
			$jar = JAR_FILE;
		} else {
			$cookies = JAR_FILE;
		}
	}

	$client = new DeckBotClient(NEXTCLOUD_BASE_URL, $token, $bale, $jar, $cookies);
	$bot = new BotLogic($client);
	$reply = match ($in['kind']) {
		// "a note is pending" lives in the page; the bot keeps it in its own state store
		'note' => $bot->answerNote($in['card'], $in['value']),
		'text' => $bot->handleText($in['value']),
		// "note" in the body = a programmatic not-done (smoke walk); a click on n<id> comes without it
		default => $bot->handleCallback($in['value'], is_string($in['note'] ?? null) && $in['note'] !== '' ? $in['note'] : null),
	};

	echo json_encode(['reply' => $reply, 'traffic' => $client->traffic], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}

$tokenHint = '…' . substr(BOT_TOKEN, -4);
$baleHint = str_repeat('•', max(0, strlen(TEST_BALE_ID) - 3)) . substr(TEST_BALE_ID, -3);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>DeckBot Runner</title>
<style>
	* { box-sizing: border-box; }
	body { margin: 0; font: 14px/1.45 system-ui, "Segoe UI", Tahoma, sans-serif; background: #e6ebee; color: #1c2b33; }
	.wrap { display: grid; grid-template-columns: minmax(360px, 520px) 1fr; gap: 16px; max-width: 1400px; margin: 0 auto; padding: 16px; height: 100vh; }
	.phone { display: flex; flex-direction: column; background: #fff; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,.12); overflow: hidden; }
	.head { background: #00a884; color: #fff; padding: 10px 14px; }
	.head b { font-size: 16px; }
	.head small { display: block; opacity: .85; }
	.chat { flex: 1; overflow-y: auto; padding: 12px; background: #dfe9e4; }
	.msg { max-width: 88%; margin: 6px 0; padding: 8px 10px; border-radius: 10px; white-space: pre-wrap; word-wrap: break-word; }
	.me { margin-left: auto; background: #d9fdd3; }
	.bot { background: #fff; }
	.bot.err { border-left: 4px solid #d33; }
	.kb { display: flex; flex-direction: column; gap: 4px; margin-top: 6px; white-space: normal; }
	.kb .row { display: flex; gap: 4px; }
	.kb button, .kb a { flex: 1; padding: 6px; border: 1px solid #9cc; border-radius: 6px; background: #f3fbfb; color: #075e54; cursor: pointer; font: inherit; text-align: center; text-decoration: none; }
	.kb button:disabled { opacity: .45; cursor: default; }
	.kb .cb { display: block; font-size: 10px; color: #789; }
	.input { border-top: 1px solid #ddd; padding: 8px; display: flex; flex-direction: column; gap: 6px; }
	.input .row { display: flex; gap: 6px; flex-wrap: wrap; }
	.input input[type=text] { flex: 1; padding: 6px 8px; border: 1px solid #bbb; border-radius: 6px; font: inherit; min-width: 120px; }
	.input button { padding: 6px 10px; border: 0; border-radius: 6px; background: #00a884; color: #fff; cursor: pointer; font: inherit; }
	.input button.alt { background: #5b7c8a; }
	.side { display: flex; flex-direction: column; gap: 12px; overflow: hidden; }
	.panel { background: #fff; border-radius: 12px; box-shadow: 0 2px 10px rgba(0,0,0,.08); padding: 12px 14px; }
	.panel h2 { margin: 0 0 8px; font-size: 15px; }
	.switches { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px 16px; }
	.switches label { display: block; font-weight: 600; font-size: 12px; color: #456; }
	.switches select { width: 100%; padding: 4px; font: inherit; }
	.traffic { flex: 1; overflow-y: auto; }
	.call { border: 1px solid #dde; border-radius: 8px; margin-bottom: 10px; }
	.call summary { padding: 6px 10px; cursor: pointer; font-family: Consolas, monospace; font-size: 13px; }
	.call .s2 { color: #087f23; } .call .s4, .call .s5 { color: #c62828; }
	.call pre { margin: 0; padding: 8px 10px; background: #f6f8fa; border-top: 1px solid #eee; font: 12px/1.4 Consolas, monospace; white-space: pre-wrap; word-break: break-all; max-height: 420px; overflow: auto; }
	.call .tools { padding: 6px 10px; border-top: 1px solid #eee; }
	.call .tools button { font: inherit; font-size: 12px; padding: 3px 8px; cursor: pointer; }
	.hint { color: #678; font-size: 12px; }
</style>
</head>
<body>
<div class="wrap">
	<div class="phone">
		<div class="head"><b>DeckBot (Runner)</b><small>Bale id <?= htmlspecialchars($baleHint) ?> · token <?= htmlspecialchars($tokenHint) ?> · real Nextcloud API, no Bale</small></div>
		<div class="chat" id="chat"></div>
		<div class="input">
			<div class="row">
				<button data-text="my tasks">my tasks</button>
				<button data-text="done list">done list</button>
				<button data-text="me">me</button>
				<button data-text="ping">ping</button>
				<button class="alt" id="clear">new chat</button>
			</div>
			<div class="row">
				<input type="text" id="text" placeholder="Type a message, e.g. /tasks">
				<button id="send">Send</button>
			</div>
			<div class="row">
				<input type="text" id="cardId" placeholder="Card id (e.g. a card of another user, or 999999999)">
				<button class="alt" id="openCard">Open card id</button>
			</div>
		</div>
	</div>
	<div class="side">
		<div class="panel">
			<h2>Error simulation</h2>
			<div class="switches">
				<div><label for="swToken">Bot token</label>
					<select id="swToken"><option value="ok">configured token</option><option value="none">no token → missing_token</option><option value="wrong">wrong token → invalid_token</option></select></div>
				<div><label for="swBale">X-Bale-User-Id</label>
					<select id="swBale"><option value="ok">test Bale id</option><option value="none">none → missing_bale_user_id</option><option value="invalid">abc12 → invalid_bale_user_id</option><option value="unknown">100000001 → identity_not_linked</option></select></div>
				<div><label for="swCookies">Cookies (smoke row 23)</label>
					<select id="swCookies"><option value="off">no cookie jar (like the bot)</option><option value="store">store cookies in data_test/jar.txt</option><option value="replay">send stored cookies</option></select></div>
			</div>
			<p class="hint">Row 23: “me” with <i>store cookies</i>, then “me” with <i>send stored cookies</i> and <i>no token</i> → must be <code>missing_token</code>. The switches apply to the next action.</p>
		</div>
		<div class="panel traffic" id="trafficPanel">
			<h2>Raw traffic <span class="hint">(newest first; the token is shown as $TOKEN)</span></h2>
			<div id="traffic"></div>
		</div>
	</div>
</div>
<script>
(function () {
	'use strict';
	var chat = document.getElementById('chat');
	var trafficBox = document.getElementById('traffic');
	var textInput = document.getElementById('text');
	var busy = false;
	var pendingNote = null;   // card id a note is pending for, or null

	function setNoteHint() {
		textInput.placeholder = pendingNote === null
			? 'Type a message, e.g. /tasks'
			: 'Your note for “Not done” (or: skip / cancel)';
	}

	function el(tag, cls, text) {
		var e = document.createElement(tag);
		if (cls) { e.className = cls; }
		if (text !== undefined) { e.textContent = text; }
		return e;
	}

	// Bale Markdown "* bold *" (spaces required) rendered as <b>; everything else is plain text
	function renderText(target, text) {
		var re = /(^|\s)\* (.+?) \*(?=\s|$)/g, last = 0, m;
		while ((m = re.exec(text)) !== null) {
			target.appendChild(document.createTextNode(text.slice(last, m.index) + m[1]));
			target.appendChild(el('b', '', m[2]));
			last = m.index + m[0].length;
		}
		target.appendChild(document.createTextNode(text.slice(last)));
	}

	function addUser(text) {
		chat.appendChild(el('div', 'msg me', text));
		chat.scrollTop = chat.scrollHeight;
	}

	function addBot(reply) {
		var box = el('div', 'msg bot' + (reply.error ? ' err' : ''));
		renderText(box, reply.text);
		if (reply.keyboard && reply.keyboard.length) {
			var kb = el('div', 'kb');
			reply.keyboard.forEach(function (row) {
				var r = el('div', 'row');
				row.forEach(function (b) {
					if (b.url) {
						var a = el('a', '', b.text);
						a.href = b.url; a.target = '_blank'; a.rel = 'noopener';
						r.appendChild(a);
					} else {
						var btn = el('button', '', b.text);
						btn.appendChild(el('span', 'cb', b.callback_data));
						btn.addEventListener('click', function () {
				// like the real bot: a pressed keyboard cannot be pressed twice (the note prompt replaces it)
				kb.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
				if (pendingNote !== null && b.callback_data !== 'v' + pendingNote) {
					addBot({ text: '(the pending note prompt was forgotten)', keyboard: [] });
				}
							send('callback', b.callback_data, '[' + b.text + ']  ' + b.callback_data);
						});
						r.appendChild(btn);
					}
				});
				kb.appendChild(r);
			});
			box.appendChild(kb);
		}
		chat.appendChild(box);
		chat.scrollTop = chat.scrollHeight;
	}

	function addTraffic(calls) {
		calls.slice().reverse().forEach(function (c) {
			var d = el('details', 'call');
			var s = el('summary');
			s.appendChild(el('span', 's' + String(c.status).charAt(0), c.status || 'ERR'));
			s.appendChild(document.createTextNode(' ' + c.method + ' ' + c.url.replace(/^https?:\/\/[^/]+/, '') + '  (' + c.seconds + ' s)'));
			d.appendChild(s);
			var req = c.method + ' ' + c.url + '\n' + c.requestHeaders.join('\n') + (c.requestBody ? '\n\n' + c.requestBody : '');
			d.appendChild(el('pre', '', 'REQUEST\n' + req));
			d.appendChild(el('pre', '', 'RESPONSE  HTTP ' + c.status + (c.setCookie.length ? '   set-cookie: ' + c.setCookie.join(', ') : '') + '\n' + c.responseBody));
			var tools = el('div', 'tools');
			var copy = el('button', '', 'copy as curl');
			copy.addEventListener('click', function () {
				navigator.clipboard.writeText(c.curl).then(function () { copy.textContent = 'copied'; });
			});
			tools.appendChild(copy);
			d.appendChild(tools);
			trafficBox.insertBefore(d, trafficBox.firstChild);
		});
		if (trafficBox.firstChild) { trafficBox.firstChild.open = true; }
	}

	function send(kind, value, shown) {
		if (busy) { return; }
		busy = true;
		addUser(shown || value);
		var body = {
			kind: kind, value: value,
			token: document.getElementById('swToken').value,
			bale: document.getElementById('swBale').value,
			cookies: document.getElementById('swCookies').value
		};
		if (kind === 'note') { body.card = pendingNote; }
		fetch(location.pathname, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
			.then(function (r) { return r.json(); })
			.then(function (data) {
				addBot(data.reply);
				addTraffic(data.traffic || []);
				// the prompt is consumed before it is answered; any other screen forgets it (like the bot)
				pendingNote = data.reply.noteFor || null;
				setNoteHint();
			})
			.catch(function (e) { addBot({ text: 'Runner error: ' + e, keyboard: [], error: 'runner' }); })
			.then(function () { busy = false; });
	}

	document.querySelectorAll('[data-text]').forEach(function (b) {
		b.addEventListener('click', function () { send('text', b.getAttribute('data-text')); });
	});
	document.getElementById('send').addEventListener('click', function () {
		if (textInput.value.trim() === '') { return; }
		var note = pendingNote;
		var text = textInput.value.trim();
		textInput.value = '';
		send(note === null ? 'text' : 'note', text);
	});
	textInput.addEventListener('keydown', function (e) {
		if (e.key === 'Enter') { document.getElementById('send').click(); }
	});
	document.getElementById('openCard').addEventListener('click', function () {
		var id = document.getElementById('cardId').value.trim();
		if (/^\d{1,12}$/.test(id)) { send('callback', 'v' + id, '[open card]  v' + id); }
	});
	document.getElementById('clear').addEventListener('click', function () {
		chat.textContent = '';
		trafficBox.textContent = '';
		pendingNote = null;
		setNoteHint();
		addBot({ text: 'New chat. Press * my tasks * to start.', keyboard: [] });
	});
	addBot({ text: 'New chat. Press * my tasks * to start.', keyboard: [] });
}());
</script>
</body>
</html>
