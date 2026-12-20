<?php
declare(strict_types=1);

namespace OCA\Deckbot\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<Identity>
 */
class IdentityMapper extends QBMapper {
	public const TABLE = 'deckbot_identities';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, Identity::class);
	}

	public function find(string $provider, string $externalId): ?Identity {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('provider', $qb->createNamedParameter($provider, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('external_id', $qb->createNamedParameter($externalId, IQueryBuilder::PARAM_STR)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	/**
	 * User ids whose profile property has exactly this value.
	 * Reads Nextcloud's table `accounts_data` directly so that duplicate values are visible.
	 *
	 * @return string[]
	 */
	public function findProfileUids(string $property, string $value): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('uid')
			->from('accounts_data')
			->where($qb->expr()->eq('name', $qb->createNamedParameter($property, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->eq('value', $qb->createNamedParameter($value, IQueryBuilder::PARAM_STR)));
		$result = $qb->executeQuery();
		$uids = $result->fetchAll(\PDO::FETCH_COLUMN);
		$result->closeCursor();
		return array_map('strval', $uids);
	}
}
