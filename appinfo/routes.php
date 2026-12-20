<?php
declare(strict_types=1);

return [
	'routes' => [
		// Bot API: public at framework level, protected by BotAuthMiddleware.
		['name' => 'bot_api#ping', 'url' => '/api/v1/ping', 'verb' => 'GET'],
		['name' => 'bot_api#me', 'url' => '/api/v1/me', 'verb' => 'GET'],
		['name' => 'bot_api#cards', 'url' => '/api/v1/cards', 'verb' => 'GET'],
		['name' => 'bot_api#card', 'url' => '/api/v1/cards/{cardId}', 'verb' => 'GET',
			'requirements' => ['cardId' => '\d+']],
		['name' => 'bot_api#done', 'url' => '/api/v1/cards/{cardId}/done', 'verb' => 'POST',
			'requirements' => ['cardId' => '\d+']],
		['name' => 'bot_api#not_done', 'url' => '/api/v1/cards/{cardId}/not-done', 'verb' => 'POST',
			'requirements' => ['cardId' => '\d+']],
		['name' => 'bot_api#reopen', 'url' => '/api/v1/cards/{cardId}/reopen', 'verb' => 'POST',
			'requirements' => ['cardId' => '\d+']],
	],
	'ocs' => [
		// Admin API: used by the admin settings page (session login + administrator + OCS-APIRequest header).
		['name' => 'admin_api#settings', 'url' => '/api/v1/admin/settings', 'verb' => 'GET'],
		['name' => 'admin_api#updateSettings', 'url' => '/api/v1/admin/settings', 'verb' => 'PUT'],
		['name' => 'admin_api#tokens', 'url' => '/api/v1/admin/tokens', 'verb' => 'GET'],
		['name' => 'admin_api#identities', 'url' => '/api/v1/admin/identities', 'verb' => 'GET'],
		['name' => 'admin_api#createToken', 'url' => '/api/v1/admin/tokens', 'verb' => 'POST'],
		['name' => 'admin_api#revokeToken', 'url' => '/api/v1/admin/tokens/{tokenId}', 'verb' => 'DELETE',
			'requirements' => ['tokenId' => '\d+']],
	],
];
