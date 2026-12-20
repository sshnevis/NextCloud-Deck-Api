<?php
declare(strict_types=1);

namespace OCA\Deckbot\Db;

use OCP\AppFramework\Db\Entity;

/**
 * An administrator-managed link between a messenger account and a Nextcloud account.
 * Takes precedence over the profile field lookup. Empty in version 1 unless an administrator adds rows.
 *
 * @method int getId()
 * @method string getProvider()
 * @method string getExternalId()
 * @method string getUid()
 * @method string getStatus()
 * @method void setStatus(string $status)
 * @method string getSource()
 * @method int getCreatedAt()
 * @method int getUpdatedAt()
 */
class Identity extends Entity {
	public const STATUS_PENDING = 'pending';
	public const STATUS_ACTIVE = 'active';
	public const STATUS_DISABLED = 'disabled';

	public const SOURCE_PROFILE = 'profile';
	public const SOURCE_MANUAL = 'manual';

	// Every property needs a default: Entity::setter() reads the old value before it writes the new one.
	protected string $provider = '';
	protected string $externalId = '';
	protected string $uid = '';
	protected string $status = self::STATUS_PENDING;
	protected string $source = self::SOURCE_PROFILE;
	protected int $createdAt = 0;
	protected int $updatedAt = 0;
	protected ?int $lastSeenAt = null;
	protected ?string $verifiedBy = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('lastSeenAt', 'integer');
	}
}
