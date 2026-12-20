<?php
declare(strict_types=1);

namespace OCA\Deckbot\Db;

use OCP\AppFramework\Db\Entity;

/**
 * One row of the assignee snapshot (deckbot_assignees): the assignees of a card that the
 * assignment notification already announced. The primary key is (card_id, participant).
 *
 * @method int getCardId()
 * @method string getParticipant()
 * @method int getSeenAt()
 */
class AssigneeSnapshot extends Entity {
	protected int $cardId = 0;
	protected string $participant = '';
	protected int $seenAt = 0;

	public function __construct() {
		$this->addType('cardId', 'integer');
		$this->addType('seenAt', 'integer');
	}
}
