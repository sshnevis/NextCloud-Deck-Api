<?php
declare(strict_types=1);

namespace OCA\Deckbot\Exceptions;

use Throwable;

/**
 * An error that is reported to the bot as JSON with an HTTP status and a stable error code.
 * Converted into a response by BotAuthMiddleware::afterException().
 */
class BotApiException extends \Exception {
	public function __construct(
		private string $errorCode,
		string $message,
		private int $httpStatus,
		private array $details = [],
		?Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function getErrorCode(): string {
		return $this->errorCode;
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}

	public function getDetails(): array {
		return $this->details;
	}

	public function toArray(): array {
		return [
			'error' => [
				'code' => $this->errorCode,
				'message' => $this->getMessage(),
				'details' => (object)$this->details,
			],
		];
	}
}
