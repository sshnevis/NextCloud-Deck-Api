<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\AppInfo\Application;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\IConfig;

class SettingsService {
	public const KEY_NOT_DONE_COMMENT = 'not_done_comment_template';
	public const KEY_NOT_DONE_LABEL_TITLE = 'not_done_label_title';
	public const KEY_NOT_DONE_LABEL_COLOR = 'not_done_label_color';
	public const KEY_NOT_DONE_CLEAR_DONE = 'not_done_clear_done';

	public const DEFAULTS = [
		self::KEY_NOT_DONE_COMMENT => '❌ Reported as **not done** via {provider} by {user} on {datetime} UTC.',
		self::KEY_NOT_DONE_LABEL_TITLE => '',
		self::KEY_NOT_DONE_LABEL_COLOR => 'CC0000',
		self::KEY_NOT_DONE_CLEAR_DONE => '1',
	];

	public function __construct(
		private IConfig $config,
	) {
	}

	public function get(string $key): string {
		return (string)$this->config->getAppValue(Application::APP_ID, $key, self::DEFAULTS[$key] ?? '');
	}

	public function getBool(string $key): bool {
		return self::toBool($this->get($key));
	}

	/** Validates and stores all settings at once. @return array the stored settings */
	public function update(array $input): array {
		$comment = trim((string)($input[self::KEY_NOT_DONE_COMMENT] ?? ''));
		if ($comment === '' || mb_strlen($comment) > 1000) {
			throw new BotApiException('invalid_request', 'The comment template must contain 1–1000 characters.', 400);
		}

		$labelTitle = trim((string)($input[self::KEY_NOT_DONE_LABEL_TITLE] ?? ''));
		if (mb_strlen($labelTitle) > 100) {
			throw new BotApiException('invalid_request', 'The label title must not be longer than 100 characters.', 400);
		}

		$labelColor = strtoupper(ltrim(trim((string)($input[self::KEY_NOT_DONE_LABEL_COLOR] ?? '')), '#'));
		if (preg_match('/^[0-9A-F]{6}$/', $labelColor) !== 1) {
			throw new BotApiException('invalid_request', 'The label color must be 6 hex digits, for example CC0000.', 400);
		}

		$this->config->setAppValue(Application::APP_ID, self::KEY_NOT_DONE_COMMENT, $comment);
		$this->config->setAppValue(Application::APP_ID, self::KEY_NOT_DONE_LABEL_TITLE, $labelTitle);
		$this->config->setAppValue(Application::APP_ID, self::KEY_NOT_DONE_LABEL_COLOR, $labelColor);
		$this->config->setAppValue(
			Application::APP_ID,
			self::KEY_NOT_DONE_CLEAR_DONE,
			self::toBool($input[self::KEY_NOT_DONE_CLEAR_DONE] ?? '1') ? '1' : '0',
		);

		return $this->getAll();
	}

	/** @return array<string, string> */
	public function getAll(): array {
		$all = [];
		foreach (array_keys(self::DEFAULTS) as $key) {
			$all[$key] = $this->get($key);
		}
		return $all;
	}

	public static function toBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return $value !== 0;
		}
		return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
	}
}
