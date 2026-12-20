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

	protected string $provider;
	protected string $externalId;
	protected string $uid;
	protected string $status = self::STATUS_PENDING;
	protected string $source = self::SOURCE_PROFILE;
	protected int $createdAt;
	protected int $updatedAt;
	protected ?int $lastSeenAt = null;
	protected ?string $verifiedBy = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('updatedAt', 'integer');
		$this->addType('lastSeenAt', 'integer');
	}
}
