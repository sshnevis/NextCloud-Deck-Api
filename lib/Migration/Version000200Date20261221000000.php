<?php
declare(strict_types=1);

namespace OCA\Deckbot\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * The assignee snapshot of a card: which participants the last CardUpdatedEvent already saw.
 * Lets the assignment listener send a Bale message only for newly added assignees.
 */
class Version000200Date20261221000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('deckbot_assignees')) {
			$table = $schema->createTable('deckbot_assignees');
			$table->addColumn('card_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('participant', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('seen_at', Types::INTEGER, ['notnull' => true, 'unsigned' => true]);
			$table->setPrimaryKey(['card_id', 'participant']);
		}

		return $schema;
	}
}
