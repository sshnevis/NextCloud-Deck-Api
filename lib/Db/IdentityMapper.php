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
	 * All entries an administrator manages for one Nextcloud account (reverse direction of find()).
	 * @return Identity[]
	 */
	public function findAllByUid(string $uid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('uid', $qb->createNamedParameter($uid, IQueryBuilder::PARAM_STR)));
		return $this->findEntities($qb);
	}

	/**
	 * All (uid, value) pairs of a profile property, for the admin overview of linked accounts.
	 * Reads Nextcloud's table `accounts_data` directly; empty values are left out.
	 *
	 * @return array<int, array{uid: string, value: string}>
	 */
	public function findProfilePairs(string $property): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('uid', 'value')
			->from('accounts_data')
			->where($qb->expr()->eq('name', $qb->createNamedParameter($property, IQueryBuilder::PARAM_STR)))
			->andWhere($qb->expr()->neq('value', $qb->createNamedParameter('', IQueryBuilder::PARAM_STR)));
		$result = $qb->executeQuery();
		$pairs = $result->fetchAll(\PDO::FETCH_ASSOC);
		$result->closeCursor();
		return array_map(static function (array $row): array {
			return ['uid' => (string)$row['uid'], 'value' => (string)$row['value']];
		}, $pairs);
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
