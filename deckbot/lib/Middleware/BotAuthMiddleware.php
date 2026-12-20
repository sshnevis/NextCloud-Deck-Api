<?php
declare(strict_types=1);

namespace OCA\Deckbot\Middleware;

use OCA\Deckbot\Controller\BotApiController;
use OCA\Deckbot\Exceptions\BotApiException;
use OCA\Deckbot\Service\BotAuthService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Protects every route of BotApiController:
 *   beforeController  – checks bot token and Bale ID, makes the matched account the active user
 *   afterController   – ends the impersonation after a successful request
 *   afterException    – turns BotApiException into the API's JSON error; any other exception becomes
 *                       500 internal_error (logged with app = deckbot); always ends the impersonation
 *
 * Routes of other controllers (the admin page) are not touched.
 */
class BotAuthMiddleware extends Middleware {
	public function __construct(
		private BotAuthService $auth,
		private IRequest $request,
		private LoggerInterface $logger,
	) {
	}

	public function beforeController($controller, $methodName): void {
		if (!$controller instanceof BotApiController) {
			return;
		}
		// ping only proves that the token works; it needs no Bale ID
		$this->auth->authenticate($this->request, $methodName !== 'ping');
	}

	public function afterController($controller, $methodName, Response $response): Response {
		if ($controller instanceof BotApiController) {
			$this->auth->clear();
		}
		return $response;
	}

	public function afterException($controller, $methodName, \Throwable $exception): Response {
		$isBotRoute = $controller instanceof BotApiController;
		if ($isBotRoute) {
			// Ends the impersonation on every failure, including a card_not_found thrown after it began.
			$this->auth->clear();
		}
		if ($exception instanceof BotApiException) {
			return new JSONResponse($exception->toArray(), $exception->getHttpStatus());
		}
		if ($isBotRoute) {
			// Anything else must still end as a clean JSON error (contract: 500 internal_error), never as an HTML page.
			$this->logger->error('Unexpected {class} in {method}: {message}', [
				'app' => 'deckbot',
				'class' => get_class($exception),
				'method' => is_string($methodName) ? $methodName : '',
				'message' => $exception->getMessage(),
				'exception' => $exception,
			]);
			return new JSONResponse(['error' => [
				'code' => 'internal_error',
				'message' => 'Unexpected server error.',
				'details' => (object)['requestId' => $this->request->getRequestId()],
			]], 500);
		}
		throw $exception;
	}
}
