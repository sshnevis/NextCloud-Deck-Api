<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\BotToken;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\IUser;

/**
 * Who is calling during the current request. Filled by BotAuthService; the app container hands out
 * the same instance to every service of the app for the whole request.
 */
class BotContext {
	private ?BotToken $token = null;
	private string $provider = '';
	private string $externalId = '';
	private string $identitySource = '';
	private string $identityStatus = '';
	private ?IUser $user = null;

	public function setToken(BotToken $token): void {
		$this->token = $token;
	}

	public function setIdentity(string $provider, string $externalId, string $source, string $status, IUser $user): void {
		$this->provider = $provider;
		$this->externalId = $externalId;
		$this->identitySource = $source;
		$this->identityStatus = $status;
		$this->user = $user;
	}

	public function clear(): void {
		$this->token = null;
		$this->provider = '';
		$this->externalId = '';
		$this->identitySource = '';
		$this->identityStatus = '';
		$this->user = null;
	}

	public function getToken(): BotToken {
		if ($this->token === null) {
			throw new BotApiException('internal_error', 'The request was not authenticated.', 500);
		}
		return $this->token;
	}

	public function getUser(): ?IUser {
		return $this->user;
	}

	/** @throws BotApiException when no staff member was matched (i.e. the route did not require a Bale ID) */
	public function requireUserId(): string {
		if ($this->user === null) {
			throw new BotApiException('internal_error', 'This endpoint needs a messenger user id.', 500);
		}
		return $this->user->getUID();
	}

	public function getProvider(): string {
		return $this->provider;
	}

	public function getExternalId(): string {
		return $this->externalId;
	}

	public function getIdentitySource(): string {
		return $this->identitySource;
	}

	public function getIdentityStatus(): string {
		return $this->identityStatus;
	}
}
