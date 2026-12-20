<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\CommentService;
use OCA\Deck\Service\LabelService;
use OCA\Deck\Service\PermissionService;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\App\IAppManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * The only place that resolves Deck's classes.
 *
 * Services are resolved lazily and only after the staff member was made the active user,
 * because Deck captures the acting user id when a service is constructed.
 * Never inject a Deck class into a constructor of this app.
 */
class DeckBridge {
	public const APP_ID = 'deck';

	public function __construct(
		private IAppManager $appManager,
		private IUserSession $userSession,
	) {
	}

	/**
	 * @template T
	 * @param class-string<T> $className
	 * @return T
	 */
	public function get(string $className) {
		$user = $this->userSession->getUser();
		$enabled = $user !== null
			? $this->appManager->isEnabledForUser(self::APP_ID, $user)
			: $this->appManager->isEnabledForAnyone(self::APP_ID);
		if (!$enabled) {
			throw new BotApiException('deck_unavailable', 'The Deck app is not enabled for this account.', 503);
		}

		// Makes sure Deck's classes can be autoloaded, then resolves through Deck's own app container.
		$this->appManager->loadApp(self::APP_ID);
		return Server::get($className);
	}

	public function cardService(): CardService {
		return $this->get(CardService::class);
	}

	public function permissionService(): PermissionService {
		return $this->get(PermissionService::class);
	}

	public function commentService(): CommentService {
		return $this->get(CommentService::class);
	}

	public function labelService(): LabelService {
		return $this->get(LabelService::class);
	}

	public function cardMapper(): CardMapper {
		return $this->get(CardMapper::class);
	}

	public function boardMapper(): BoardMapper {
		return $this->get(BoardMapper::class);
	}

	public function labelMapper(): LabelMapper {
		return $this->get(LabelMapper::class);
	}
}
