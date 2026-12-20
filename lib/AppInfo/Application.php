<?php
declare(strict_types=1);

namespace OCA\Deckbot\AppInfo;

use OCA\Deckbot\Listener\AssignNotifyListener;
use OCA\Deckbot\Middleware\BotAuthMiddleware;
use OCA\Deck\Event\CardDeletedEvent;
use OCA\Deck\Event\CardUpdatedEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'deckbot';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerMiddleware(BotAuthMiddleware::class);

		// Assignment notification: Deck fires CardUpdatedEvent for every card change and
		// the listener diffs the assignees itself (see AssignNotifyListener). The class only
		// touches Deck's event classes when Deck is installed; registerEventListener for a
		// missing class would throw, so the app checks first.
		if (class_exists(CardUpdatedEvent::class)) {
			$context->registerEventListener(CardUpdatedEvent::class, AssignNotifyListener::class);
			$context->registerEventListener(CardDeletedEvent::class, AssignNotifyListener::class);
		}
	}

	public function boot(IBootContext $context): void {
	}
}
