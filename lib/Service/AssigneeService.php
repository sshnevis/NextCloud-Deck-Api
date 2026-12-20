<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\AssigneeSnapshotMapper;
use Psr\Log\LoggerInterface;

/**
 * The snapshot side of the assignment notification: which assignees of a card were already
 * announced. The listener (AssignNotifyListener) diffs the current assignments of the card
 * against this table and sends a Bale message only for the newly added ones.
 *
 * Everything here must survive being called inside a card save: it never throws outward
 * and the webservice call is short (NOTIFY_TIMEOUT) and its failure only logged.
 */
class AssigneeService {
	public const TYPE_USER = 0;

	public function __construct(
		private AssigneeSnapshotMapper $snapshotMapper,
		private IdentityService $identity,
		private SettingsService $settings,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Compares the current user assignees of a card with the snapshot and, for every newly
	 * added one with a linked Bale id, calls the webservice. Then remembers them.
	 *
	 * @param int $cardId
	 * @param string[] $newUserIds user ids currently assigned to the card (the caller reads
	 *   them from Deck's deck_assigned_users table)
	 */
	public function processCardAssignments(int $cardId, array $newUserIds): void {
		try {
			$this->processCardAssignmentsInner($cardId, $newUserIds);
		} catch (\Throwable $e) {
			// never break a card save because of a notification
			$this->logger->error('deckbot: assignment notification for card {cardId} failed: {message}', [
				'app' => 'deckbot', 'cardId' => $cardId, 'message' => $e->getMessage(),
			]);
		}
	}

	private function processCardAssignmentsInner(int $cardId, array $newUserIds): void {
		if ($newUserIds !== []) {
			$known = $this->snapshotMapper->findKnown($cardId);
			foreach ($newUserIds as $uid) {
				if (isset($known[$uid])) {
					continue; // already announced in an earlier event
				}
				$baleId = $this->identity->findExternalId($uid);
				if ($baleId !== null) {
					$this->notify($baleId, $cardId, $uid);
				}
				$this->snapshotMapper->remember($cardId, $uid);
			}
		}
	}

	/**
	 * One non-blocking webservice call with a short timeout. The result is only logged.
	 * @see SettingsService::notifierUrl() the URL template and its validation
	 */
	private function notify(string $baleId, int $cardId, string $uid): void {
		$url = $this->settings->notifierUrl($baleId, $this->messageText($cardId));
		if ($url === null) {
			return; // notifications not configured: remember the assignee anyway
		}

		$context = stream_context_create([
			'http' => [
				'method' => 'GET',
				'timeout' => SettingsService::NOTIFY_TIMEOUT,
				'ignore_errors' => true, // a 4xx/5xx answer is a result, not an exception
				'header' => 'User-Agent: deckbot',
			],
			'ssl' => [
				'verify_peer' => true,
				'verify_peer_name' => true,
			],
		]);
		$result = @file_get_contents($url, false, $context);

		if ($result === false) {
			$this->logger->warning('deckbot: webservice call for card {cardId} to user {uid} failed (timeout or unreachable)', [
				'app' => 'deckbot', 'cardId' => $cardId, 'uid' => $uid,
			]);
		}
	}

	/**
	 * The message text (Persian): what the assignee reads on Bale.
	 * Kept here so the admin can later extend the settings with a text template.
	 */
	private function messageText(int $cardId): string {
		// Minimal first version; the card title would need a Deck lookup that is not
		// safe inside the event (permission context). The bot can show the card by id.
		return sprintf('یک کارت جدید به شما واگذار شد (کارت %d)', $cardId);
	}
}
