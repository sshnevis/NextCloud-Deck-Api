<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deck\BadRequestException as DeckBadRequestException;
use OCA\Deck\Db\Acl;
use OCA\Deck\Db\Assignment;
use OCA\Deck\Db\Attachment;
use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\Card;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\Group as DeckGroup;
use OCA\Deck\Db\Label;
use OCA\Deck\Db\User as DeckUser;
use OCA\Deck\NoPermissionException;
use OCA\Deck\Service\CardService;
use OCA\Deck\StatusException;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http\DataResponse;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDateTimeZone;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

/**
 * The bot's view on Deck: list my cards, read one, mark done / not done / reopen.
 * Call only after BotAuthService made the staff member the active user.
 */
class TaskService {
	public const STATUS_OPEN = 'open';
	public const STATUS_DONE = 'done';
	public const STATUS_ALL = 'all';

	public const DEFAULT_LIMIT = 50;
	public const MAX_LIMIT = 200;
	public const PREVIEW_LENGTH = 280;
	public const NOTE_MAX_LENGTH = 1000;
	public const COMMENT_LIMIT = 20;

	public function __construct(
		private DeckBridge $deck,
		private IDBConnection $db,
		private IGroupManager $groupManager,
		private IUserManager $userManager,
		private IDateTimeZone $dateTimeZone,
		private SettingsService $settings,
		private BotContext $context,
		private LoggerInterface $logger,
	) {
	}

	// ------------------------------------------------------------------ reading

	/** @return array{status: string, total: int, limit: int, offset: int, cards: array} */
	public function listCards(string $status, int $limit, int $offset): array {
		$uid = $this->context->requireUserId();
		if (!in_array($status, [self::STATUS_OPEN, self::STATUS_DONE, self::STATUS_ALL], true)) {
			throw new BotApiException('invalid_request', 'status must be one of: open, done, all.', 400);
		}
		$limit = max(1, min($limit, self::MAX_LIMIT));
		$offset = max(0, $offset);

		$boardIds = $this->accessibleBoardIds($uid);
		$rows = $boardIds === [] ? [] : $this->queryAssignedCards($boardIds, $uid, $status);

		// Sort in PHP so the order does not depend on the database's handling of NULL:
		// cards with a due date first (earliest first), then the rest by last modification (newest first).
		usort($rows, static function (array $a, array $b): int {
			return [$a['due_sort'], -$a['last_modified'], $a['id']]
				<=> [$b['due_sort'], -$b['last_modified'], $b['id']];
		});

		$cards = [];
		$page = array_slice($rows, $offset, $limit);
		if ($page !== []) {
			$cardMapper = $this->deck->cardMapper();
			$entities = [];
			foreach ($page as $row) {
				try {
					$entities[] = $cardMapper->find((int)$row['id'], false);
				} catch (DoesNotExistException $e) {
					// deleted in the meantime – skip it
				}
			}
			if ($entities !== []) {
				$this->deck->cardService()->enrichCards($entities);
				$canEdit = $this->editPermissionByBoard($entities);
				foreach ($entities as $card) {
					$board = $card->getRelatedBoard();
					$cards[] = $this->serializeCard($card, $board !== null && ($canEdit[(int)$board->getId()] ?? false), false);
				}
			}
		}

		return [
			'status' => $status,
			'total' => count($rows),
			'limit' => $limit,
			'offset' => $offset,
			'cards' => $cards,
		];
	}

	/** @return array{card: array} */
	public function getCard(int $cardId): array {
		$this->context->requireUserId();
		$card = $this->findReadableCard($cardId);
		return ['card' => $this->serializeCard($card, $this->canEdit($card), true)];
	}

	// ------------------------------------------------------------------ writing

	/** @return array{action: string, changed: bool, card: array} */
	public function markDone(int $cardId): array {
		return $this->setDone($cardId, true);
	}

	/** @return array{action: string, changed: bool, card: array} */
	public function reopen(int $cardId): array {
		return $this->setDone($cardId, false);
	}

	/** @return array{action: string, changed: bool, card: array} */
	private function setDone(int $cardId, bool $done): array {
		$this->context->requireUserId();
		$card = $this->findReadableCard($cardId);
		$action = $done ? 'done' : 'reopen';

		if ((bool)$card->getArchived()) {
			throw new BotApiException('card_archived', 'The card is archived.', 409, ['cardId' => $cardId]);
		}
		if (($card->getDone() !== null) === $done) {
			return ['action' => $action, 'changed' => false, 'card' => $this->serializeCard($card, $this->canEdit($card), true)];
		}

		$this->requireEditable($cardId);
		$cardService = $this->deck->cardService();
		$this->guard(static function () use ($cardService, $cardId, $done): void {
			if ($done) {
				$cardService->done($cardId);
			} else {
				$cardService->undone($cardId);
			}
		}, $cardId);

		return ['action' => $action, 'changed' => true, 'card' => $this->serializeCard($this->findReadableCard($cardId), true, true)];
	}

	/** @return array{action: string, clearedDone: bool, comment: array, label: ?array, card: array} */
	public function reportNotDone(int $cardId, ?string $note): array {
		$this->context->requireUserId();
		$note = $this->cleanNote($note);
		$card = $this->findReadableCard($cardId);
		$canEdit = $this->canEdit($card);

		// 1. A card that was done becomes open again (if configured and allowed).
		$clearedDone = false;
		if ($card->getDone() !== null && $canEdit && $this->settings->getBool(SettingsService::KEY_NOT_DONE_CLEAR_DONE)) {
			$cardService = $this->deck->cardService();
			$this->guard(static fn (): Card => $cardService->undone($cardId), $cardId);
			$clearedDone = true;
		}

		// 2. The report itself: a comment in the staff member's name.
		$message = $this->buildNotDoneComment($note);
		$commentService = $this->deck->commentService();
		$comment = $this->guard(static fn (): DataResponse => $commentService->create($cardId, $message), $cardId)->getData();
		// Deck returns its own comment shape (creationDateTime, mentions, ...); the API promises the short shape of document 02.
		$comment = is_array($comment) ? $this->serializeComment($comment, $message) : ['id' => null, 'actorId' => $this->context->requireUserId(), 'actorDisplayName' => null, 'message' => $message, 'createdAt' => gmdate('c')];

		// 3. Optional label.
		$label = null;
		$labelTitle = trim($this->settings->get(SettingsService::KEY_NOT_DONE_LABEL_TITLE));
		if ($labelTitle !== '' && $canEdit) {
			$label = $this->applyLabel($card, $labelTitle, $this->settings->get(SettingsService::KEY_NOT_DONE_LABEL_COLOR));
		}

		return [
			'action' => 'not_done',
			'clearedDone' => $clearedDone,
			'comment' => $comment,
			'label' => $label,
			'card' => $this->serializeCard($this->findReadableCard($cardId), $canEdit, true),
		];
	}

	// ------------------------------------------------------------------ helpers: finding cards

	/** @return int[] ids of boards the person can see that are not archived or deleted */
	private function accessibleBoardIds(string $uid): array {
		$ids = [];
		foreach ($this->deck->boardMapper()->findAllForUser($uid, null, false) as $board) {
			if ((int)$board->getDeletedAt() === 0 && !$board->getArchived()) {
				$ids[] = (int)$board->getId();
			}
		}
		return $ids;
	}

	/**
	 * Card ids assigned to the person (directly or through one of their groups) on the given boards.
	 * Same joins and filters as Deck's own CardMapper::findToMeOrNotAssignedCards().
	 *
	 * @param int[] $boardIds
	 * @return array<int, array{id: int, last_modified: int, due_sort: int}>
	 */
	private function queryAssignedCards(array $boardIds, string $uid, string $status): array {
		$user = $this->userManager->get($uid);
		if ($user === null) {
			return [];
		}
		$groups = $this->groupManager->getUserGroupIds($user);

		$qb = $this->db->getQueryBuilder();
		$assignedToUser = $qb->expr()->andX(
			$qb->expr()->eq('a.participant', $qb->createNamedParameter($uid, IQueryBuilder::PARAM_STR)),
			$qb->expr()->eq('a.type', $qb->createNamedParameter(Acl::PERMISSION_TYPE_USER, IQueryBuilder::PARAM_INT)),
		);
		$assignedToGroup = $qb->expr()->andX(
			$qb->expr()->in('a.participant', $qb->createNamedParameter($groups, IQueryBuilder::PARAM_STR_ARRAY)),
			$qb->expr()->eq('a.type', $qb->createNamedParameter(Acl::PERMISSION_TYPE_GROUP, IQueryBuilder::PARAM_INT)),
		);

		// selectDistinct() takes ONE argument: further arguments would be dropped silently
		$qb->selectDistinct(['c.id', 'c.duedate', 'c.last_modified'])
			->from('deck_cards', 'c')
			->innerJoin('c', 'deck_stacks', 's', $qb->expr()->eq('s.id', 'c.stack_id'))
			->innerJoin('s', 'deck_boards', 'b', $qb->expr()->eq('b.id', 's.board_id'))
			->innerJoin('c', 'deck_assigned_users', 'a', $qb->expr()->eq('a.card_id', 'c.id'))
			->where($qb->expr()->in('b.id', $qb->createNamedParameter($boardIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->andWhere($groups === [] ? $assignedToUser : $qb->expr()->orX($assignedToUser, $assignedToGroup))
			->andWhere($qb->expr()->eq('c.deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('s.deleted_at', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT)));

		if ($status === self::STATUS_OPEN) {
			$qb->andWhere($qb->expr()->eq('c.archived', $qb->createNamedParameter(false, IQueryBuilder::PARAM_BOOL)))
				->andWhere($qb->expr()->isNull('c.done'));
		} elseif ($status === self::STATUS_DONE) {
			$qb->andWhere($qb->expr()->isNotNull('c.done'));
		}

		$result = $qb->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			// Deck stores due dates as UTC date strings; false means "no valid date".
			$due = isset($row['duedate']) && $row['duedate'] !== '' ? strtotime((string)$row['duedate'] . ' UTC') : false;
			$rows[] = [
				'id' => (int)$row['id'],
				'last_modified' => (int)$row['last_modified'],
				'due_sort' => $due === false ? PHP_INT_MAX : $due,
			];
		}
		$result->closeCursor();
		return $rows;
	}

	/** Loads a card through Deck so that Deck's read permission check runs. */
	private function findReadableCard(int $cardId): Card {
		$cardService = $this->deck->cardService();
		return $this->guard(static fn (): Card => $cardService->find($cardId), $cardId);
	}

	private function canEdit(Card $card): bool {
		$board = $card->getRelatedBoard();
		if ($board === null) {
			return false;
		}
		return (bool)$this->deck->permissionService()->getPermissions((int)$board->getId())[Acl::PERMISSION_EDIT];
	}

	/** @param Card[] $cards @return array<int, bool> board id => may edit */
	private function editPermissionByBoard(array $cards): array {
		$result = [];
		$permissionService = $this->deck->permissionService();
		foreach ($cards as $card) {
			$board = $card->getRelatedBoard();
			if ($board !== null && !array_key_exists((int)$board->getId(), $result)) {
				$result[(int)$board->getId()] = (bool)$permissionService->getPermissions((int)$board->getId())[Acl::PERMISSION_EDIT];
			}
		}
		return $result;
	}

	private function requireEditable(int $cardId): void {
		try {
			$this->deck->permissionService()->checkPermission($this->deck->cardMapper(), $cardId, Acl::PERMISSION_EDIT);
		} catch (NoPermissionException $e) {
			throw new BotApiException(
				'edit_not_allowed',
				'This card can be read but not changed; the board owner has to grant edit permission.',
				403,
				['cardId' => $cardId],
				$e,
			);
		}
	}

	// ------------------------------------------------------------------ helpers: not done

	private function cleanNote(?string $note): ?string {
		if ($note === null) {
			return null;
		}
		// keep tabs and line breaks, drop every other control character
		$note = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $note));
		if (mb_strlen($note) > self::NOTE_MAX_LENGTH) {
			throw new BotApiException('invalid_request', 'The note must not be longer than ' . self::NOTE_MAX_LENGTH . ' characters.', 400);
		}
		return $note === '' ? null : $note;
	}

	private function buildNotDoneComment(?string $note): string {
		$user = $this->context->getUser();
		$replace = [
			'{user}' => $user !== null ? (string)$user->getDisplayName() : $this->context->requireUserId(),
			'{uid}' => $this->context->requireUserId(),
			'{provider}' => ucfirst($this->context->getProvider()),
			'{datetime}' => gmdate('Y-m-d H:i'),
		];
		$template = $this->settings->get(SettingsService::KEY_NOT_DONE_COMMENT);

		// {note} in the template: the note goes exactly there (nothing when there is no note).
		if (strpos($template, '{note}') !== false) {
			return strtr($template, $replace + ['{note}' => $note ?? '']);
		}
		$message = strtr($template, $replace);
		return $note === null ? $message : $message . "\n\n" . $note;
	}

	/** Attaches the label to the card, creating it on the board if necessary. @return array|null summary of the label */
	private function applyLabel(Card $card, string $title, string $color): ?array {
		$cardId = (int)$card->getId();
		$boardId = $this->deck->cardMapper()->findBoardId($cardId);
		if ($boardId === null) {
			return null;
		}

		$label = null;
		foreach ($this->deck->labelMapper()->findAll($boardId) as $candidate) {
			if (mb_strtolower((string)$candidate->getTitle()) === mb_strtolower($title)) {
				$label = $candidate;
				break;
			}
		}
		if ($label === null) {
			try {
				// creating a label needs manage permission on the board
				$label = $this->deck->labelService()->create($title, $color, $boardId);
			} catch (StatusException $e) {
				$this->logger->info('Label "{title}" was not created on board {boardId}: {message}', [
					'app' => 'deckbot', 'title' => $title, 'boardId' => $boardId, 'message' => $e->getMessage(),
				]);
				return null;
			}
		}

		foreach ($card->getLabels() ?? [] as $existing) {
			if ((int)$existing->getId() === (int)$label->getId()) {
				return ['id' => (int)$label->getId(), 'title' => (string)$label->getTitle(), 'color' => (string)$label->getColor()];
			}
		}

		try {
			$this->deck->cardService()->assignLabel($cardId, (int)$label->getId());
		} catch (StatusException $e) {
			$this->logger->info('Label {labelId} was not attached to card {cardId}: {message}', [
				'app' => 'deckbot', 'labelId' => $label->getId(), 'cardId' => $cardId, 'message' => $e->getMessage(),
			]);
			return null;
		}

		return ['id' => (int)$label->getId(), 'title' => (string)$label->getTitle(), 'color' => (string)$label->getColor()];
	}

	// ------------------------------------------------------------------ helpers: serialization

	/** Turns a Deck card into the API representation (document 02, section 3). */
	private function serializeCard(Card $card, bool $canEdit, bool $withDetail): array {
		$board = $card->getRelatedBoard();
		$stack = $card->getRelatedStack();
		$done = $card->getDone();
		$due = $card->getDuedate();

		$data = [
			'id' => (int)$card->getId(),
			'title' => (string)$card->getTitle(),
			'status' => $card->getArchived() ? 'archived' : ($done !== null ? 'done' : 'open'),
			'descriptionPreview' => mb_substr(
				trim((string)preg_replace('/\s+/u', ' ', (string)$card->getDescription())),
				0,
				self::PREVIEW_LENGTH,
			),
			'dueDate' => self::formatDate($due),
			'dueState' => $this->dueState($due),
			'doneAt' => self::formatDate($done),
			'createdAt' => self::formatTimestamp($card->getCreatedAt()),
			'lastModified' => self::formatTimestamp($card->getLastModified()),
			'owner' => $this->participantId($card->getOwner()),
			'board' => [
				'id' => $board !== null ? (int)$board->getId() : 0,
				'title' => $board !== null ? (string)$board->getTitle() : '',
			],
			'stack' => [
				'id' => $stack !== null ? (int)$stack->getId() : 0,
				'title' => $stack !== null ? (string)$stack->getTitle() : '',
			],
			'labels' => array_map(static fn (Label $label): array => [
				'id' => (int)$label->getId(),
				'title' => (string)$label->getTitle(),
				'color' => (string)$label->getColor(),
			], $card->getLabels() ?? []),
			'assignedUsers' => array_map(fn (Assignment $assignment): array => $this->serializeAssignee($assignment), $card->getAssignedUsers() ?? []),
			'commentsCount' => (int)$card->getCommentsCount(),
			'attachmentCount' => (int)$card->getAttachmentCount(),
			'canEdit' => $canEdit,
			'url' => $this->deck->cardService()->getRedirectUrlForCard((int)$card->getId()),
		];

		if ($withDetail) {
			$data['description'] = (string)$card->getDescription();
			$data['attachments'] = array_map(static fn (Attachment $attachment): array => self::serializeAttachment($attachment), $card->getAttachments() ?? []);
			$data['comments'] = $this->comments((int)$card->getId());
		}

		return $data;
	}

	/** @return array{type: string, id: string|null, displayName: string|null} */
	private function serializeAssignee(Assignment $assignment): array {
		$participant = $assignment->getParticipant();
		$id = null;
		$displayName = null;

		if ($participant instanceof DeckUser) {
			$id = $participant->getUID();
			$displayName = $participant->getDisplayName();
		} elseif ($participant instanceof DeckGroup) {
			$id = $participant->getPrimaryKey();
			$displayName = $participant->getObject()->getDisplayName();
		} elseif (is_object($participant)) {
			$id = method_exists($participant, 'getPrimaryKey') ? $participant->getPrimaryKey() : (string)$participant;
		} else {
			// Deck 1.16 leaves the participant as a plain id on cards loaded through CardService::find()
			$id = (string)$participant;
			if ((int)$assignment->getType() === Assignment::TYPE_USER) {
				$displayName = $this->userManager->getDisplayName($id);
			} elseif ((int)$assignment->getType() === Assignment::TYPE_GROUP) {
				$displayName = $this->groupManager->get($id)?->getDisplayName();
			}
		}

		return ['type' => $assignment->getTypeString(), 'id' => $id, 'displayName' => $displayName];
	}

	/** @return array{id: int, type: string, name: string, filesize: mixed, mimetype: mixed, createdAt: string} */
	private static function serializeAttachment(Attachment $attachment): array {
		$extended = $attachment->getExtendedData();
		$extended = is_array($extended) ? $extended : [];
		$info = $extended['info'] ?? [];

		return [
			'id' => (int)$attachment->getId(),
			'type' => (string)$attachment->getType(),
			'name' => (string)(is_array($info) ? ($info['basename'] ?? $attachment->getData()) : $attachment->getData()),
			'filesize' => $extended['filesize'] ?? null,
			'mimetype' => $extended['mimetype'] ?? null,
			'createdAt' => self::formatTimestamp($attachment->getCreatedAt()),
		];
	}

	/** @return array<int, array{id: mixed, actorId: mixed, actorDisplayName: mixed, message: string, createdAt: mixed}> */
	private function comments(int $cardId): array {
		$commentService = $this->deck->commentService();
		$data = $this->guard(static fn (): DataResponse => $commentService->list((string)$cardId, self::COMMENT_LIMIT, 0), $cardId)->getData();
		if (!is_array($data)) {
			return [];
		}
		$comments = [];
		foreach ($data as $comment) {
			if (is_array($comment)) {
				$comments[] = self::serializeComment($comment, '');
			}
		}
		return $comments;
	}

	/** Short comment shape of document 02 (Deck's own key is creationDateTime). @param array<string, mixed> $comment */
	private static function serializeComment(array $comment, string $fallbackMessage): array {
		return [
			'id' => $comment['id'] ?? null,
			'actorId' => $comment['actorId'] ?? null,
			'actorDisplayName' => $comment['actorDisplayName'] ?? null,
			'message' => (string)($comment['message'] ?? $fallbackMessage),
			'createdAt' => $comment['creationDateTime'] ?? null,
		];
	}

	private function participantId(mixed $participant): string {
		if ($participant instanceof DeckUser) {
			return (string)$participant->getUID();
		}
		return is_scalar($participant) ? (string)$participant : '';
	}

	// ------------------------------------------------------------------ helpers: dates and errors

	private static function formatTimestamp(mixed $timestamp): string {
		return gmdate('c', (int)$timestamp);
	}

	private static function formatDate(?\DateTimeInterface $date): ?string {
		return $date === null ? null : gmdate('c', $date->getTimestamp());
	}

	/** overdue / today / future / none – "today" is judged in the staff member's Nextcloud timezone */
	private function dueState(?\DateTimeInterface $due): string {
		if ($due === null) {
			return 'none';
		}
		$zone = $this->dateTimeZone->getTimeZone();
		$now = new \DateTimeImmutable('now', $zone);
		$dueLocal = $due->setTimezone($zone);
		if ($dueLocal < $now) {
			return 'overdue';
		}
		return $dueLocal <= $now->setTime(23, 59, 59) ? 'today' : 'future';
	}

	/**
	 * Runs a Deck call and translates Deck's exceptions into BotApiException.
	 * Order matters: NoPermissionException and BadRequestException extend StatusException.
	 * Reading a card that may not be read answers 404, exactly like a card that does not exist.
	 */
	private function guard(callable $operation, int $cardId) {
		try {
			return $operation();
		} catch (NoPermissionException | DoesNotExistException $e) {
			throw new BotApiException('card_not_found', 'Card not found or not accessible.', 404, ['cardId' => $cardId], $e);
		} catch (DeckBadRequestException $e) {
			throw new BotApiException('invalid_request', 'Deck rejected the request: ' . $e->getMessage(), 400, ['cardId' => $cardId], $e);
		} catch (StatusException $e) {
			// Deck's messages are "Operation not allowed. This board is archived." / "… This card is archived."
			if (stripos($e->getMessage(), 'card is archived') !== false) {
				throw new BotApiException('card_archived', 'The card is archived.', 409, ['cardId' => $cardId], $e);
			}
			if (stripos($e->getMessage(), 'board is archived') !== false) {
				throw new BotApiException('board_archived', 'The board of this card is archived.', 409, ['cardId' => $cardId], $e);
			}
			$this->logger->warning('Deck rejected an operation on card {cardId}: {message}', [
				'app' => 'deckbot', 'cardId' => $cardId, 'message' => $e->getMessage(),
			]);
			throw new BotApiException('internal_error', 'Deck rejected the operation.', 500, ['cardId' => $cardId], $e);
		}
	}
}
