<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\Identity;
use OCA\Deckbot\Db\IdentityMapper;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class IdentityService {
	public const PROVIDER_BALE = 'bale';

	/** Internal name of the profile field shown as "X (formerly Twitter)". */
	public const PROFILE_PROPERTY = 'twitter';

	public const MIN_ID_LENGTH = 2;
	/** Nextcloud rejects longer values in that profile field. */
	public const MAX_ID_LENGTH = 15;

	public function __construct(
		private IdentityMapper $identityMapper,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	/** Cleans the value of the X-Bale-User-Id header. @return string digits only */
	public function normalizeExternalId(string $raw): string {
		$id = trim(ltrim(trim($raw), '@'));
		if ($id === '') {
			throw new BotApiException('missing_bale_user_id', 'The header X-Bale-User-Id is required.', 400);
		}
		if (!ctype_digit($id) || strlen($id) < self::MIN_ID_LENGTH || strlen($id) > self::MAX_ID_LENGTH) {
			throw new BotApiException(
				'invalid_bale_user_id',
				'X-Bale-User-Id must be the messenger user id: 2–15 digits.',
				400,
			);
		}
		return $id;
	}

	/**
	 * @return array{user: IUser, source: string, status: string}
	 */
	public function resolveUser(string $provider, string $externalId): array {
		// 1. An entry managed by an administrator always wins.
		$identity = $this->identityMapper->find($provider, $externalId);
		if ($identity !== null) {
			if ($identity->getStatus() === Identity::STATUS_DISABLED) {
				throw new BotApiException('identity_disabled', 'This messenger account was disabled by an administrator.', 403);
			}
			if ($identity->getStatus() === Identity::STATUS_PENDING) {
				throw new BotApiException('identity_pending', 'This messenger account is waiting for administrator approval.', 403);
			}
			return $this->finish($identity->getUid(), Identity::SOURCE_MANUAL, Identity::STATUS_ACTIVE);
		}

		// 2. Fall back to the profile field.
		$uids = $this->identityMapper->findProfileUids(self::PROFILE_PROPERTY, $externalId);
		if (count($uids) === 0) {
			throw new BotApiException('identity_not_linked', 'No Nextcloud account is linked to this messenger account.', 403);
		}
		if (count($uids) > 1) {
			// The account ids go to the server log only, never to the caller.
			$this->logger->error('More than one account claims messenger id {provider}:{externalId}: {uids}', [
				'app' => 'deckbot',
				'provider' => $provider,
				'externalId' => $externalId,
				'uids' => implode(', ', $uids),
			]);
			throw new BotApiException('identity_ambiguous', 'More than one account claims this messenger account. An administrator has to correct the profile fields.', 403);
		}

		return $this->finish($uids[0], Identity::SOURCE_PROFILE, Identity::STATUS_ACTIVE);
	}

	/** @return array{user: IUser, source: string, status: string} */
	private function finish(string $uid, string $source, string $status): array {
		$user = $this->userManager->get($uid);
		if ($user === null || !$user->isEnabled()) {
			throw new BotApiException('user_unavailable', 'The linked account does not exist or is disabled.', 403);
		}
		return ['user' => $user, 'source' => $source, 'status' => $status];
	}
}
