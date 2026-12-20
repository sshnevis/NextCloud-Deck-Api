<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCP\IRequest;
use OCP\IUserSession;

/**
 * Turns the two credentials of a bot request (bot token + Bale ID) into a validated context
 * and makes the matched account the active user for the current request.
 */
class BotAuthService {
	private bool $impersonated = false;

	public function __construct(
		private TokenService $tokens,
		private IdentityService $identities,
		private BotContext $context,
		private IUserSession $userSession,
	) {
	}

	/**
	 * @param bool $requireIdentity false for /ping, which only proves that the token works
	 */
	public function authenticate(IRequest $request, bool $requireIdentity = true): void {
		$token = $this->tokens->verify(self::bearerToken($request), $request->getRemoteAddress());
		$this->context->setToken($token);

		if (!$requireIdentity) {
			return;
		}

		$externalId = $this->identities->normalizeExternalId($request->getHeader('X-Bale-User-Id'));
		$identity = $this->identities->resolveUser(IdentityService::PROVIDER_BALE, $externalId);

		// From here on Nextcloud and Deck treat the request as coming from this account.
		// Deck reads the user id from the session when its services are built, so this must happen
		// before any Deck service is resolved (DeckBridge resolves them lazily, never in a constructor).
		$this->userSession->setUser($identity['user']);
		$this->impersonated = true;

		$this->context->setIdentity(
			IdentityService::PROVIDER_BALE,
			$externalId,
			$identity['source'],
			$identity['status'],
			$identity['user'],
		);
	}

	/** Ends the impersonation. Never touches a session that this service did not create. */
	public function clear(): void {
		if ($this->impersonated) {
			$this->impersonated = false;
			$this->userSession->setUser(null);
		}
		$this->context->clear();
	}

	/** @return string|null the secret behind "Bearer ", or null when there is no Bearer header */
	public static function bearerToken(IRequest $request): ?string {
		$header = trim($request->getHeader('Authorization'));
		if (stripos($header, 'bearer ') !== 0) {
			return null;
		}
		$token = trim(substr($header, 7));
		return $token === '' ? null : $token;
	}
}
