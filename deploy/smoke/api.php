<?php
/**
 * Smoke-test client for the bot API (document 07, section 4). Reads Runner/config.php and masks
 * every secret (token, Bale id, address, account) in what it prints.
 *
 *   php deploy/smoke/api.php [options] <METHOD> <path>
 *
 *   --token=none|wrong          send no / a wrong bot token (default: BOT_TOKEN)
 *   --bale=none|<value>         send no / another X-Bale-User-Id (default: TEST_BALE_ID; not sent for /ping)
 *   --data=<json>               request body (Content-Type: application/json)
 *   --data-file=<file>          request body read from <file> (PowerShell 5.1 strips the double quotes of --data)
 *   --jar=<file>                store cookies in <file> (row 23, first call)
 *   --cookies=<file>            send the cookies of <file> (row 23, second call)
 *   --summary                   print card lists as one line per card
 *   --pick=a,b.c                print only these fields of a successful answer (dot = nested key)
 *
 * Example: php deploy/smoke/api.php GET "/cards?status=open" --summary
 */
declare(strict_types=1);

// Stack traces must never show argument values: they could contain the token or the Bale id.
ini_set('zend.exception_ignore_args', '1');
set_exception_handler(static function (\Throwable $e): void {
	fwrite(STDERR, get_class($e) . ' in line ' . $e->getLine() . "\n");
	exit(1);
});

$root = dirname(__DIR__, 2);
require $root . '/Runner/config.php';

$options = ['token' => null, 'bale' => null, 'data' => null, 'data-file' => null, 'jar' => null, 'cookies' => null, 'pick' => null, 'summary' => false];
$positional = [];
foreach (array_slice($argv, 1) as $argument) {
	if (preg_match('/^--(token|bale|data|data-file|jar|cookies|pick)=(.*)$/s', $argument, $m) === 1) {
		$options[$m[1]] = $m[2];
	} elseif ($argument === '--summary') {
		$options['summary'] = true;
	} else {
		$positional[] = $argument;
	}
}
if (count($positional) !== 2) {
	fwrite(STDERR, "usage: php deploy/smoke/api.php [options] <METHOD> <path>\n");
	exit(2);
}
[$method, $path] = $positional;
if ($options['data-file'] !== null) {
	$options['data'] = file_get_contents($options['data-file']);
	if ($options['data'] === false || json_decode($options['data']) === null) {
		fwrite(STDERR, "--data-file: not readable or not valid JSON\n");
		exit(2);
	}
}

$headers = ['Accept: application/json'];
$token = match ($options['token']) {
	null => BOT_TOKEN,
	'none' => null,
	'wrong' => str_repeat('x', 40),
	default => $options['token'],
};
if ($token !== null) {
	$headers[] = 'Authorization: Bearer ' . $token;
}
$bale = $options['bale'] ?? (str_starts_with($path, '/ping') ? 'none' : TEST_BALE_ID);
if ($bale !== 'none') {
	$headers[] = 'X-Bale-User-Id: ' . $bale;
}

$url = rtrim(NEXTCLOUD_BASE_URL, '/') . '/index.php/apps/deckbot/api/v1' . $path;
$ch = curl_init($url);
curl_setopt_array($ch, [
	CURLOPT_CUSTOMREQUEST => strtoupper($method),
	CURLOPT_RETURNTRANSFER => true,
	CURLOPT_TIMEOUT => 60,
	CURLOPT_HEADER => true,
]);
if ($options['data'] !== null) {
	$headers[] = 'Content-Type: application/json';
	curl_setopt($ch, CURLOPT_POSTFIELDS, $options['data']);
}
if ($options['jar'] !== null) {
	curl_setopt($ch, CURLOPT_COOKIEJAR, $options['jar']);
}
if ($options['cookies'] !== null) {
	curl_setopt($ch, CURLOPT_COOKIEFILE, $options['cookies']);
}
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

$start = microtime(true);
$raw = curl_exec($ch);
if ($raw === false) {
	fwrite(STDERR, 'curl error: ' . curl_error($ch) . "\n");
	exit(1);
}
$status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$responseHeaders = substr($raw, 0, $headerSize);
$body = substr($raw, $headerSize);
$cookies = preg_match_all('/^set-cookie:\s*([^=;]+)/mi', $responseHeaders, $m) ? implode(',', array_unique($m[1])) : '-';

$out = sprintf("%s %s -> HTTP %d (%.2f s, set-cookie: %s)\n", strtoupper($method), $path, $status, microtime(true) - $start, $cookies);
$json = json_decode($body, true);
if ($options['pick'] !== null && is_array($json) && !isset($json['error'])) {
	foreach (explode(',', $options['pick']) as $field) {
		$value = $json;
		foreach (explode('.', $field) as $key) {
			$value = is_array($value) && array_key_exists($key, $value) ? $value[$key] : null;
		}
		$out .= '  ' . $field . ' = ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	}
} elseif ($options['summary'] && is_array($json) && isset($json['cards'])) {
	$out .= sprintf("status=%s total=%d limit=%d offset=%d\n", $json['status'], $json['total'], $json['limit'], $json['offset']);
	foreach ($json['cards'] as $card) {
		$out .= sprintf("  #%d %-34s status=%-8s due=%-8s canEdit=%s board=%s stack=%s labels=%d assigned=%s\n",
			$card['id'], $card['title'], $card['status'], $card['dueState'], json_encode($card['canEdit']),
			$card['board']['title'], $card['stack']['title'], count($card['labels']),
			implode(',', array_map(static fn ($a) => $a['type'] . ':' . $a['id'], $card['assignedUsers'])));
	}
} elseif ($json !== null) {
	// decoded as objects again, so that {} stays {} in the output
	$out .= json_encode(json_decode($body), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
} else {
	$out .= substr($body, 0, 2000) . "\n";
}

// mask everything that must not appear in a chat or a log
$secrets = [BOT_TOKEN => '<BOT_TOKEN>', rtrim(NEXTCLOUD_BASE_URL, '/') => '<NEXTCLOUD_BASE_URL>', TEST_BALE_ID => '<TEST_BALE_ID>'];
$host = parse_url(NEXTCLOUD_BASE_URL, PHP_URL_HOST);
if (is_string($host)) {
	$secrets[$host] = '<host>';
}
$env = @file_get_contents($root . '/.secrets/server.env');
if ($env !== false && preg_match_all('/^(NC_ADMIN_UID|NC_ADMIN_EMAIL|SSH_HOST|TEST_BALE_NAME|TEST_BALE_USERNAME)=("?)(.*)\2\s*$/m', $env, $m, PREG_SET_ORDER)) {
	foreach ($m as $match) {
		if (strlen($match[3]) >= 3) {
			$secrets[$match[3]] = '<' . $match[1] . '>';
		}
	}
}
// strtr() replaces the longest match first; numeric keys (the Bale id) become ints, which strtr accepts
echo strtr($out, $secrets);
