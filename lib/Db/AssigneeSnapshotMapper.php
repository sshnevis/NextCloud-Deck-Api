<?php
declare(strict_types=1);

namespace OCA\Deckbot\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<AssigneeSnapshot>
 */
class AssigneeSnapshotMapper extends QBMapper {
	public const TABLE = 'deckbot_assignees';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, AssigneeSnapshot::class);
	}

	/**
	 * The already-announced user assignees of a card.
	 * @return array<string, int> participant uid => seen_at
	 */
	public function findKnown(int $cardId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('participant', 'seen_at')
			->from(self::TABLE)
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)));
		$result = $qb->executeQuery();
		$rows = $result->fetchAll();
		$result->closeCursor();

		$known = [];
		foreach ($rows as $row) {
			$known[(string)$row['participant']] = (int)$row['seen_at'];
		}
		return $known;
	}

	/** Adds an assignee to the snapshot of the card (idempotent). */
	public function remember(int $cardId, string $participant): void {
		$qb = $this->db->getQueryBuilder();
		$qb->insert(self::TABLE)
			->setValue('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT))
			->setValue('participant', $qb->createNamedParameter($participant, IQueryBuilder::PARAM_STR))
			->setValue('seen_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT));
		try {
			$qb->executeStatement();
		} catch (\OCP\DbException|\Doctrine\DBAL\Exception $e) {
			// The primary key (card, participant) exists already: nothing to do.
			// ConstraintViolationException extends both, but the catch must be safe on all
			// supported Nextcloud versions, so a duplicate insert is detected by the error code.
			if (self::isDuplicate($e)) {
				return;
			}
			throw $e;
		}
	}

	public function forgetKnown(int $cardId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete(self::TABLE)
			->where($qb->expr()->eq('card_id', $qb->createNamedParameter($cardId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	private static function isDuplicate(\Throwable $e): bool {
		// PostgreSQL 23505 = unique_violation, MySQL 23000/1062 = duplicate entry.
		return ($e instanceof \OCP\DbException && $e->getPrevious() instanceof \Doctrine\DBAL\Exception\UniqueConstraintViolationException)
			|| $e instanceof \Doctrine\DBAL\Exception\UniqueConstraintViolationException
			|| str_contains($e->getMessage(), 'Duplicate entry')
			|| str_contains($e->getMessage(), 'unique constraint');
	}
}
