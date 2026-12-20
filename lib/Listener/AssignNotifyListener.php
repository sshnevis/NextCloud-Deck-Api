<?php
declare(strict_types=1);

namespace OCA\Deckbot\Listener;

use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\Card;
use OCA\Deck\Event\ACardEvent;
use OCA\Deck\Event\CardDeletedEvent;
use OCA\Deck\Event\CardUpdatedEvent;
use OCA\Deckbot\Db\AssigneeSnapshotMapper;
use OCA\Deckbot\Service\AssigneeService;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IDBConnection;
use Psr\Log\LoggerInterface;

/**
 * Sends a Bale message when a card is assigned to a person.
 *
 * Deck 1.16 fires CardUpdatedEvent for every card change (rename, duedate, label, done,
 * assign, unassign …) and the event carries only the Card, without a diff. So the listener
 * reads the card's assignments from Deck's own table (deck_assigned_users) and diffs them
 * against our snapshot (deckbot_assignees): only newly added user assignees are announced.
 *
 * Registered in Application::register() for CardUpdatedEvent and CardDeletedEvent; it must
 * never break a card save, so every failure is caught and logged (AssigneeService does the
 * same for its own part).
 *
 * @template-implements IEventListener<ACardEvent>
 */
class AssignNotifyListener implements IEventListener {
	/** Deck's assignment type for a single user (deck_assigned_users.type). */
	private const TYPE_USER = 0;

	public function __construct(
		private IDBConnection $db,
		private AssigneeService $assigneeService,
		private AssigneeSnapshotMapper $snapshotMapper,
		private LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof CardDeletedEvent) {
			$card = $event->getCard();
			if ($card !== null) {
				try {
					$this->snapshotMapper->forgetKnown((int)$card->getId());
				} catch (\Throwable $e) {
					$this->logger->error('deckbot: could not drop the assignee snapshot of card {cardId}: {message}', [
						'app' => 'deckbot', 'cardId' => $card->getId(), 'message' => $e->getMessage(),
					]);
				}
			}
			return;
		}

		if (!$event instanceof CardUpdatedEvent) {
			return;
		}

		$card = $event->getCard();
		$cardId = (int)$card->getId();

		// Current user assignments straight from Deck's table: reading it here is safe in an
		// event (no permission context) and sees the assignment the save just wrote.
		$participants = $this->currentUserAssignments($cardId);

		// The diff runs in AssigneeService; this listener only passes what is assigned now,
		// so an unassign is a plain snapshot update (the person left, forget them).
		$this->assigneeService->processCardAssignments($cardId, $participants);
	}

	/** @return string[] user ids currently assigned to the card */
	private function currentUserAssignments(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('participant')
			->from('deck_assigned_users')
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('type', $qb->createNamedParameter(self::TYPE_USER, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$participants = $result->fetchAll(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return array_map('strval', $participants);
	}
}
