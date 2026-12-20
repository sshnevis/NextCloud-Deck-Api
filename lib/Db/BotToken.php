<?php
declare(strict_types=1);

namespace OCA\Deckbot\Db;

use JsonSerializable;
use OCP\AppFramework\Db\Entity;

/**
 * A bot token. Only the SHA-256 hash of the secret is stored; the secret itself is shown once, on creation.
 *
 * @method int getId()
 * @method void setId(int $id)
 * @method string getName()
 * @method void setName(string $name)
 * @method string getTokenHash()
 * @method void setTokenHash(string $tokenHash)
 * @method string getTokenHint()
 * @method void setTokenHint(string $tokenHint)
 * @method string|null getCreatedBy()
 * @method void setCreatedBy(?string $createdBy)
 * @method int getCreatedAt()
 * @method void setCreatedAt(int $createdAt)
 * @method int|null getLastUsedAt()
 * @method void setLastUsedAt(?int $lastUsedAt)
 * @method int|null getExpiresAt()
 * @method void setExpiresAt(?int $expiresAt)
 * @method int|null getRevokedAt()
 * @method void setRevokedAt(?int $revokedAt)
 */
class BotToken extends Entity implements JsonSerializable {
	public const STATUS_ACTIVE = 'active';
	public const STATUS_EXPIRED = 'expired';
	public const STATUS_REVOKED = 'revoked';

	// Every property needs a default: Entity::setter() reads the old value before it writes the new one.
	protected string $name = '';
	protected string $tokenHash = '';
	protected string $tokenHint = '';
	protected ?string $createdBy = null;
	protected int $createdAt = 0;
	protected ?int $lastUsedAt = null;
	protected ?int $expiresAt = null;
	protected ?int $revokedAt = null;

	public function __construct() {
		$this->addType('id', 'integer');
		$this->addType('createdAt', 'integer');
		$this->addType('lastUsedAt', 'integer');
		$this->addType('expiresAt', 'integer');
		$this->addType('revokedAt', 'integer');
	}

	public function isRevoked(): bool {
		return $this->revokedAt !== null;
	}

	public function isExpired(int $now): bool {
		return $this->expiresAt !== null && $this->expiresAt <= $now;
	}

	public function getStatus(int $now): string {
		if ($this->isRevoked()) {
			return self::STATUS_REVOKED;
		}
		if ($this->isExpired($now)) {
			return self::STATUS_EXPIRED;
		}
		return self::STATUS_ACTIVE;
	}

	/** Never contains the hash. */
	public function jsonSerialize(): array {
		return [
			'id' => $this->getId(),
			'name' => $this->getName(),
			'tokenHint' => $this->getTokenHint(),
			'createdBy' => $this->getCreatedBy(),
			'createdAt' => gmdate('c', $this->getCreatedAt()),
			'lastUsedAt' => $this->lastUsedAt === null ? null : gmdate('c', $this->lastUsedAt),
			'expiresAt' => $this->expiresAt === null ? null : gmdate('c', $this->expiresAt),
			'revokedAt' => $this->revokedAt === null ? null : gmdate('c', $this->revokedAt),
			'status' => $this->getStatus(time()),
		];
	}
}
