<?php
declare(strict_types=1);

namespace OCA\Deckbot\Controller;

use OCA\Deckbot\AppInfo\Application;
use OCA\Deckbot\Exceptions\BotApiException;
use OCA\Deckbot\Service\IdentityService;
use OCA\Deckbot\Service\SettingsService;
use OCA\Deckbot\Service\TokenService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\App\IAppManager;
use OCP\IRequest;

/**
 * Endpoints behind the admin settings page (Settings → Administration → Deck Bot API).
 *
 * There is no #[NoAdminRequired] here on purpose: without it Nextcloud requires a logged-in administrator.
 * As OCS routes the endpoints are also safe against cross-site requests: the browser must send the
 * header "OCS-APIRequest: true", which other web sites cannot do.
 */
class AdminApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SettingsService $settings,
		private TokenService $tokens,
		private IdentityService $identityService,
		private IAppManager $appManager,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Everything the page needs to render itself. */
	public function settings(): DataResponse {
		$deckInstalled = $this->appManager->isInstalled('deck');
		return new DataResponse([
			'settings' => $this->settings->getAll(),
			'deck' => [
				'installed' => $deckInstalled,
				'enabled' => $this->appManager->isEnabledForAnyone('deck'),
				'version' => $deckInstalled ? $this->appManager->getAppVersion('deck') : null,
			],
			'identity' => [
				'profileFieldLabel' => 'X (formerly Twitter)',
				'profileProperty' => IdentityService::PROFILE_PROPERTY,
			],
		]);
	}

	public function updateSettings($notDoneCommentTemplate, $notDoneLabelTitle, $notDoneLabelColor, $notDoneClearDone, $notifierUrl): DataResponse {
		try {
			$settings = $this->settings->update([
				SettingsService::KEY_NOT_DONE_COMMENT => $notDoneCommentTemplate,
				SettingsService::KEY_NOT_DONE_LABEL_TITLE => $notDoneLabelTitle,
				SettingsService::KEY_NOT_DONE_LABEL_COLOR => $notDoneLabelColor,
				SettingsService::KEY_NOT_DONE_CLEAR_DONE => $notDoneClearDone,
				SettingsService::KEY_NOTIFIER_URL => $notifierUrl,
			]);
		} catch (BotApiException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['settings' => $settings]);
	}

	public function identities(): DataResponse {
		return new DataResponse(['identities' => $this->identityService->listLinkedProfiles()]);
	}

	public function tokens(): DataResponse {
		return new DataResponse(['tokens' => $this->tokenList()]);
	}

	public function createToken($name, $expiresInDays = null): DataResponse {
		$expiresAt = null;
		if ($expiresInDays !== null && $expiresInDays !== '') {
			if (!is_numeric($expiresInDays) || (int)$expiresInDays < 1 || (int)$expiresInDays > 3650) {
				return new DataResponse(['message' => 'Expiry must be a number of days between 1 and 3650, or empty.'], Http::STATUS_BAD_REQUEST);
			}
			$expiresAt = time() + (int)$expiresInDays * 86400;
		}

		try {
			$created = $this->tokens->create((string)$name, $this->userId, $expiresAt);
		} catch (BotApiException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}

		// The only moment at which the secret leaves the server.
		return new DataResponse(['secret' => $created['secret'], 'tokens' => $this->tokenList()]);
	}

	public function revokeToken(int $tokenId): DataResponse {
		try {
			$this->tokens->revoke($tokenId);
		} catch (BotApiException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['tokens' => $this->tokenList()]);
	}

	/** @return array<int, array> */
	private function tokenList(): array {
		$list = [];
		foreach ($this->tokens->listAll() as $token) {
			$list[] = $token->jsonSerialize();
		}
		return $list;
	}
}
