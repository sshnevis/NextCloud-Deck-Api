<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\BotToken;
use OCA\Deckbot\Db\BotTokenMapper;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ISecureRandom;

class TokenService {
	/** Brute-force action name; also used by the #[BruteForceProtection] attribute on the controller. */
	public const THROTTLE_ACTION = 'deckbot_token';

	private const SECRET_LENGTH = 40;
	private const TOUCH_INTERVAL = 60;

	public function __construct(
		private BotTokenMapper $mapper,
		private ISecureRandom $random,
		private IThrottler $throttler,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Creates a token. The secret exists only in the returned array; store it now, it cannot be shown later.
	 *
	 * @return array{secret: string, token: BotToken}
	 */
	public function create(string $name, ?string $createdBy, ?int $expiresAt): array {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 64) {
			throw new BotApiException('invalid_request', 'The token name must contain 1–64 characters.', 400);
		}

		$secret = $this->random->generate(self::SECRET_LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);

		$token = new BotToken();
		$token->setName($name);
		$token->setTokenHash(self::hash($secret));
		$token->setTokenHint(substr($secret, -4));
		$token->setCreatedBy($createdBy);
		$token->setCreatedAt($this->timeFactory->getTime());
		$token->setExpiresAt($expiresAt);

		return ['secret' => $secret, 'token' => $this->mapper->insert($token)];
	}

	public static function hash(string $secret): string {
		return hash('sha256', $secret);
	}

	public function verify(?string $secret, string $remoteAddress): BotToken {
		if ($secret === null || $secret === '') {
			throw new BotApiException('missing_token', 'Send the bot token as "Authorization: Bearer <token>".', 401);
		}

		$token = $this->mapper->findByHash(self::hash($secret));
		if ($token === null || $token->isRevoked()) {
			$this->throttler->registerAttempt(self::THROTTLE_ACTION, $remoteAddress);
			throw new BotApiException('invalid_token', 'Unknown or revoked bot token.', 401);
		}

		$now = $this->timeFactory->getTime();
		if ($token->isExpired($now)) {
			$this->throttler->registerAttempt(self::THROTTLE_ACTION, $remoteAddress);
			throw new BotApiException('token_expired', 'The bot token has expired.', 401);
		}

		// Remember the last use, but not more than once per minute.
		if ($token->getLastUsedAt() === null || $now - $token->getLastUsedAt() >= self::TOUCH_INTERVAL) {
			$this->mapper->touch($token->getId(), $now);
			$token->setLastUsedAt($now);
		}

		return $token;
	}

	/** @return BotToken[] */
	public function listAll(): array {
		return $this->mapper->findAll();
	}

	public function revoke(int $tokenId): BotToken {
		$token = $this->mapper->find($tokenId);
		if ($token === null) {
			throw new BotApiException('invalid_request', 'Unknown token.', 404);
		}
		if (!$token->isRevoked()) {
			$this->mapper->revoke($tokenId, $this->timeFactory->getTime());
		}
		return $this->mapper->find($tokenId) ?? $token;
	}
}
