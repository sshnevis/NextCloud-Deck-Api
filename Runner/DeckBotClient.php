<?php
/**
 * Minimal HTTP client for the deckbot API (contract: docs/DeckBotModule/02-bot-api.md).
 * The Runner uses it, and the Bale bot can use it unchanged. Every call is recorded in $traffic
 * with the bot token masked, so the page can show the raw exchange.
 */
declare(strict_types=1);

final class DeckBotClient {
	public const API_PATH = '/index.php/apps/deckbot/api/v1';

	/** @var list<array<string, mixed>> */
	public array $traffic = [];

	/**
	 * @param string|null $token    bot token; null = send no Authorization header
	 * @param string|null $baleId   value of X-Bale-User-Id; null = send no header
	 * @param string|null $jarFile  store response cookies in this file (smoke row 23, first call)
	 * @param string|null $cookieFile send the cookies of this file (smoke row 23, second call)
	 */
	public function __construct(
		private string $baseUrl,
		private ?string $token,
		private ?string $baleId,
		private ?string $jarFile = null,
		private ?string $cookieFile = null,
	) {
		$this->baseUrl = rtrim($baseUrl, '/');
	}

	/**
	 * @param array<string, mixed>|null $body JSON body (only for POST /cards/{id}/not-done)
	 * @return array{status: int, json: array<string, mixed>|null, error: string|null}
	 *         error = error.code of the API, "http_<status>" for a non-JSON error, or "network"
	 */
	public function request(string $method, string $path, ?array $body = null): array {
		$url = $this->baseUrl . self::API_PATH . $path;
		$headers = ['Accept: application/json'];
		if ($this->token !== null) {
			$headers[] = 'Authorization: Bearer ' . $this->token;
		}
		if ($this->baleId !== null && !str_starts_with($path, '/ping')) {
			$headers[] = 'X-Bale-User-Id: ' . $this->baleId;
		}
		$payload = null;
		if ($body !== null) {
			$payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
			$headers[] = 'Content-Type: application/json';
		}

		$start = microtime(true);
		[$status, $responseHeaders, $responseBody, $transportError] = function_exists('curl_init')
			? $this->sendWithCurl($method, $url, $headers, $payload)
			: $this->sendWithStreams($method, $url, $headers, $payload);
		$seconds = round(microtime(true) - $start, 2);

		$json = json_decode($responseBody, true);
		$json = is_array($json) ? $json : null;

		$error = null;
		if ($transportError !== null) {
			$error = 'network';
		} elseif ($status >= 400) {
			$error = is_string($json['error']['code'] ?? null) ? $json['error']['code'] : 'http_' . $status;
		}

		preg_match_all('/^set-cookie:\s*([^=;]+)/mi', $responseHeaders, $cookieNames);
		$this->traffic[] = [
			'method' => $method,
			'url' => $url,
			'requestHeaders' => array_map([$this, 'maskHeader'], $headers),
			'requestBody' => $payload,
			'status' => $status,
			'seconds' => $seconds,
			'setCookie' => array_values(array_unique($cookieNames[1])),
			'responseBody' => $json !== null ? json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : ($transportError ?? substr($responseBody, 0, 4000)),
			'curl' => $this->curlCommand($method, $url, $headers, $payload),
		];

		return ['status' => $status, 'json' => $json, 'error' => $error];
	}

	/**
	 * @param list<string> $headers
	 * @return array{0: int, 1: string, 2: string, 3: string|null} status, raw response headers, body, transport error
	 */
	private function sendWithCurl(string $method, string $url, array $headers, ?string $payload): array {
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_CUSTOMREQUEST => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER => true,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_CONNECTTIMEOUT => 10,
			CURLOPT_HTTPHEADER => $headers,
		]);
		if ($payload !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
		}
		if ($this->jarFile !== null) {
			curl_setopt($ch, CURLOPT_COOKIEJAR, $this->jarFile);
		}
		if ($this->cookieFile !== null) {
			curl_setopt($ch, CURLOPT_COOKIEFILE, $this->cookieFile);
		}
		$raw = curl_exec($ch);
		$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$headerSize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
		$error = $raw === false ? curl_error($ch) : null;
		curl_close($ch);
		return $raw === false ? [0, '', '', $error] : [$status, substr($raw, 0, $headerSize), substr($raw, $headerSize), null];
	}

	/**
	 * Fallback without the curl extension (XAMPP's Apache cannot always load php_curl.dll).
	 * The cookie jar is then a plain "name=value" list, enough for the replay test.
	 *
	 * @param list<string> $headers
	 * @return array{0: int, 1: string, 2: string, 3: string|null}
	 */
	private function sendWithStreams(string $method, string $url, array $headers, ?string $payload): array {
		if ($this->cookieFile !== null && is_file($this->cookieFile)) {
			$pairs = array_filter(array_map('trim', file($this->cookieFile) ?: []), static fn (string $l): bool => str_contains($l, '='));
			if ($pairs !== []) {
				$headers[] = 'Cookie: ' . implode('; ', $pairs);
			}
		}
		$context = stream_context_create(['http' => [
			'method' => $method,
			'header' => implode("\r\n", $headers),
			'content' => $payload ?? '',
			'ignore_errors' => true,
			'timeout' => 30,
			'follow_location' => 0,
		]]);
		$body = @file_get_contents($url, false, $context);
		$responseHeaders = $http_response_header ?? [];
		if ($body === false && $responseHeaders === []) {
			return [0, '', '', error_get_last()['message'] ?? 'request failed'];
		}
		$status = preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0] ?? '', $m) === 1 ? (int)$m[1] : 0;
		if ($this->jarFile !== null) {
			$cookies = [];
			foreach ($responseHeaders as $line) {
				if (preg_match('/^set-cookie:\s*([^;]+)/i', $line, $c) === 1) {
					$cookies[] = trim($c[1]);
				}
			}
			file_put_contents($this->jarFile, implode("\n", $cookies) . "\n");
		}
		return [$status, implode("\r\n", $responseHeaders), (string)$body, null];
	}

	private function maskHeader(string $header): string {
		return str_starts_with($header, 'Authorization: Bearer ') ? 'Authorization: Bearer $TOKEN' : $header;
	}

	/** @param list<string> $headers */
	private function curlCommand(string $method, string $url, array $headers, ?string $payload): string {
		$parts = ['curl -s'];
		if ($method !== 'GET') {
			$parts[] = '-X ' . $method;
		}
		foreach ($headers as $header) {
			// the token stays a shell variable: set TOKEN=... in the shell, never paste it here
			$parts[] = str_starts_with($header, 'Authorization: Bearer ') ? '-H "Authorization: Bearer $TOKEN"' : "-H '" . $header . "'";
		}
		if ($payload !== null) {
			$parts[] = "-d '" . str_replace("'", "'\\''", $payload) . "'";
		}
		$parts[] = "'" . $url . "'";
		return implode(' ', $parts);
	}
}
