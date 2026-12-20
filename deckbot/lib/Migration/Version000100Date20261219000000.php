<?php
declare(strict_types=1);

namespace OCA\Deckbot\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version000100Date20261219000000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$timestamps = ['notnull' => true, 'unsigned' => true];
		$nullableTimestamps = ['notnull' => false, 'unsigned' => true];

		if (!$schema->hasTable('deckbot_tokens')) {
			$table = $schema->createTable('deckbot_tokens');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('token_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('token_hint', Types::STRING, ['notnull' => true, 'length' => 8]);
			$table->addColumn('created_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('created_at', Types::INTEGER, $timestamps);
			$table->addColumn('last_used_at', Types::INTEGER, $nullableTimestamps);
			$table->addColumn('expires_at', Types::INTEGER, $nullableTimestamps);
			$table->addColumn('revoked_at', Types::INTEGER, $nullableTimestamps);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['token_hash'], 'deckbot_tokens_hash');
		}

		if (!$schema->hasTable('deckbot_identities')) {
			$table = $schema->createTable('deckbot_identities');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('provider', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('external_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'pending']);
			$table->addColumn('source', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'profile']);
			$table->addColumn('created_at', Types::INTEGER, $timestamps);
			$table->addColumn('updated_at', Types::INTEGER, $timestamps);
			$table->addColumn('last_seen_at', Types::INTEGER, $nullableTimestamps);
			$table->addColumn('verified_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['provider', 'external_id'], 'deckbot_identities_ext');
			$table->addIndex(['uid'], 'deckbot_identities_uid');
		}

		if (!$schema->hasTable('deckbot_actions')) {
			$table = $schema->createTable('deckbot_actions');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'length' => 20]);
			$table->addColumn('provider', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('external_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('card_id', Types::INTEGER, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('board_id', Types::INTEGER, ['notnull' => true, 'unsigned' => true]);
			$table->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('result', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('detail', Types::TEXT, ['notnull' => false]);
			$table->addColumn('token_id', Types::BIGINT, ['notnull' => false, 'length' => 20]);
			$table->addColumn('created_at', Types::INTEGER, $timestamps);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['uid', 'created_at'], 'deckbot_actions_user');
			$table->addIndex(['card_id'], 'deckbot_actions_card');
		}

		return $schema;
	}
}
