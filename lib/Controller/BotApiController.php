<?php
declare(strict_types=1);

namespace OCA\Deckbot\Controller;

use OCA\Deckbot\AppInfo\Application;
use OCA\Deckbot\Service\BotContext;
use OCA\Deckbot\Service\TaskService;
use OCA\Deckbot\Service\TokenService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\App\IAppManager;
use OCP\IRequest;
use OCP\Util;

/**
 * The JSON API consumed by the Bale/Telegram bot or the local Runner (contract: document 02).
 *
 * Every route is public at the framework level; the real protection is BotAuthMiddleware.
 * The controller deliberately has no $userId parameter: it would be resolved before the
 * middleware can impersonate the staff member (see document 04, section 3).
 */
class BotApiController extends Controller {
	public function __construct(
		IRequest $request,
		private TaskService $tasks,
		private BotContext $context,
		private IAppManager $appManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function ping(): JSONResponse {
		$deckInstalled = $this->appManager->isInstalled('deck');
		return new JSONResponse([
			'status' => 'ok',
			'app' => Application::APP_ID,
			'appVersion' => $this->appManager->getAppVersion(Application::APP_ID),
			'nextcloudVersion' => implode('.', array_slice(Util::getVersion(), 0, 3)),
			'deckVersion' => $deckInstalled ? $this->appManager->getAppVersion('deck') : null,
			'deckEnabled' => $this->appManager->isEnabledForAnyone('deck'),
			'serverTime' => gmdate('c'),
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function me(): JSONResponse {
		$user = $this->context->getUser();
		return new JSONResponse([
			'user' => [
				'uid' => $user !== null ? $user->getUID() : null,
				'displayName' => $user !== null ? (string)$user->getDisplayName() : null,
			],
			'identity' => [
				'provider' => $this->context->getProvider(),
				'externalId' => $this->context->getExternalId(),
				'source' => $this->context->getIdentitySource(),
				'status' => $this->context->getIdentityStatus(),
			],
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function cards($status = null, $limit = null, $offset = null): JSONResponse {
		$status = is_string($status) ? strtolower(trim($status)) : TaskService::STATUS_OPEN;
		$limit = is_numeric($limit) ? (int)$limit : TaskService::DEFAULT_LIMIT;
		$offset = is_numeric($offset) ? (int)$offset : 0;
		return new JSONResponse($this->tasks->listCards($status, $limit, $offset));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function card(int $cardId): JSONResponse {
		return new JSONResponse($this->tasks->getCard($cardId));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function done(int $cardId): JSONResponse {
		return new JSONResponse($this->tasks->markDone($cardId));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function notDone(int $cardId, $note = null): JSONResponse {
		return new JSONResponse($this->tasks->reportNotDone($cardId, is_string($note) ? $note : null));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function reopen(int $cardId): JSONResponse {
		return new JSONResponse($this->tasks->reopen($cardId));
	}
}
