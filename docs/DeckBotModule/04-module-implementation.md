# 04 — Module implementation

This document contains the reference implementation of the `deckbot` app, file by file. It follows the conventions found in the sample apps (`bookmarks`, `jalali_calendar`, `shiftsnext`) and in your own `exiryab_reserve` app.

> The code is **syntax-checked with PHP 8.2 but has not been run on a Nextcloud server yet**. Use [07 — Deployment and testing](07-deployment-and-testing.md) to validate it. Treat it as a strong starting point, not as finished code.

## 1. Prerequisites

| Requirement | Why |
| --- | --- |
| Nextcloud 30–33 with the **Deck** app installed and enabled | The app is a layer on top of Deck |
| PHP 8.1+ | Minimum of Nextcloud 30 |
| Administrator access to the server (file system and `occ`) | Installing an app that is not in the app store |
| Deck boards where staff members have **edit** permission and cards assigned to them | Needed to test anything useful |

## 2. File tree

```
deckbot/
├── appinfo/
│   ├── info.xml                         App metadata, dependencies, admin settings registration
│   └── routes.php                       Routes: bot API (plain) and admin API (OCS)
├── lib/
│   ├── AppInfo/Application.php          App class: registers the middleware
│   ├── Controller/
│   │   ├── BotApiController.php         Bot API (7 endpoints, JSON)
│   │   └── AdminApiController.php       Admin API (OCS) – see document 05
│   ├── Db/
│   │   ├── BotToken.php                 Entity: bot tokens
│   │   ├── BotTokenMapper.php
│   │   ├── Identity.php                 Entity: administrator-managed Bale IDs (Phase 3)
│   │   └── IdentityMapper.php           (+ profile lookup query)
│   ├── Exceptions/BotApiException.php   Error with HTTP status + stable error code
│   ├── Middleware/BotAuthMiddleware.php Token check, identity, impersonation, JSON errors
│   ├── Migration/Version000100Date20261219000000.php
│   ├── Service/
│   │   ├── BotContext.php               Who is calling (per request)
│   │   ├── BotAuthService.php           Token + Bale ID → active user
│   │   ├── DeckBridge.php               Only place that touches Deck's PHP classes
│   │   ├── IdentityService.php          Bale ID → account (document 03)
│   │   ├── SettingsService.php          App settings
│   │   ├── TaskService.php              List / detail / done / not done / reopen
│   │   └── TokenService.php             Create / verify / revoke bot tokens
│   └── Settings/
│       ├── AdminSection.php             Admin settings section – document 05
│       └── AdminSettings.php            Admin settings page – document 05
├── css/deckbot-admin.css                – document 05
├── js/deckbot-admin.js                  – document 05
├── img/app-dark.svg                     – document 05
├── img/app.svg                          – document 05
└── templates/admin.php                  – document 05
```

## 3. Framework facts this code relies on

All verified in the Nextcloud 30–33 sources. Read this before changing the structure, because each one explains a design choice.

| Fact | Consequence in this app |
| --- | --- |
| The controller is **constructed before** middleware `beforeController()` runs (`OC\AppFramework\App::main()` builds the controller, then the dispatcher runs the middlewares). A `?string $userId` injected into a controller is therefore resolved **too early** for impersonation. | `BotApiController` never injects `$userId`. The staff member is set in `BotAuthMiddleware::beforeController()` and read from `BotContext`. |
| The container parameter `userId` (which Deck's services inject) is `ISession::get('user_id')` — the **session**, not `IUserSession::getUser()`. `IUserSession::setVolatileActiveUser()` does not write the session. | Impersonation uses `IUserSession::setUser($user)`. |
| `IUserSession::setUser()` writes `user_id` into the PHP session and sets the active user, so the response sets a session cookie. On a **later** request that cookie does not log anybody in: `OC\User\Session::getUser()` calls `validateSession()`, which requires the session id to be a registered login token — which a session created by a bot request is not (verified in Nextcloud 30–33). | Safe for the API. The app additionally empties the session after the controller run (and never touches a session it did not create). |
| Deck's services capture the user id **when they are constructed** (`private ?string $userId`), and `CardService::enrichCards()` needs a real user (it calls `getReadMark(…, IUser $user)` with a non-nullable parameter). | Deck services are resolved **lazily, after** impersonation, in `DeckBridge`. Never inject a Deck class into a constructor of this app. |
| The server container resolves `OCA\Deck\…` classes through Deck's own app container; `IAppManager::loadApp('deck')` makes sure Deck's autoloader is registered. | `DeckBridge::get()` = `loadApp()` + `\OCP\Server::get()`. |
| `info.xml` has **no element to declare a dependency on another app** (the schema only knows `php`, `database`, `nextcloud`, `lib`, `command`, `os`, …). | The Deck dependency is checked at run time (`deck_unavailable`, admin warning). |
| App middlewares run **after** the framework middlewares (security, CSRF, rate limit, …), and their `afterException()` runs **before** the framework's. | The bot routes can be `#[PublicPage]`; our middleware enforces the real authentication and renders JSON errors. |
| CSRF checks are skipped only for `OCSController` routes called with the header `OCS-APIRequest: true`. | The admin page uses OCS routes and sends that header. |
| Nextcloud parses a JSON request body into the request parameters. | Controllers can read `note`, `name`, etc. with `$request->getParam()` / method parameters. |
| The brute-force attribute only *delays* requests; failed attempts must be registered with `IThrottler::registerAttempt()`. | `TokenService::verify()` registers an attempt on every bad token. |

## 4. `appinfo/info.xml`

Note two things about this file:

- There is **no `<app>` element** in `<dependencies>` — it does not exist in the schema (section 3), so the Deck dependency is checked at run time.
- The element order matters for the [app store schema](https://apps.nextcloud.com/schema/apps/info.xsd) (Nextcloud itself is lenient, publishing and validators are not): `category` comes before `dependencies`, which comes before `settings`, and `bugs` is required.

#### `appinfo/info.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<info xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:noNamespaceSchemaLocation="https://apps.nextcloud.com/schema/apps/info.xsd">
    <id>deckbot</id>
    <name>Deck Bot API</name>
    <summary>Token-protected API that lets a Bale or Telegram bot list a person's Deck cards and report them as done or not done</summary>
    <description><![CDATA[
A small JSON API on top of the Nextcloud Deck app, designed for chat bots.

- A bot sends a bot token plus the messenger user id of the person it is chatting with.
- The messenger id is matched to a Nextcloud account through the profile field "X (formerly Twitter)".
- The bot can then list that person's assigned cards, read a card, and report it as done or not done.
    ]]></description>
    <version>0.1.2</version>
    <licence>agpl</licence>
    <author>Your Name</author>
    <namespace>Deckbot</namespace>
    <category>organization</category>
    <bugs>https://github.com/your-name/deckbot/issues</bugs>

    <dependencies>
        <php min-version="8.1"/>
        <nextcloud min-version="30" max-version="33"/>
    </dependencies>

    <settings>
        <admin>OCA\Deckbot\Settings\AdminSettings</admin>
        <admin-section>OCA\Deckbot\Settings\AdminSection</admin-section>
    </settings>
</info>
```

## 5. `appinfo/routes.php`

Route names use the underscore style that Deck also uses (`bot_api#…` → class `BotApiController`). Route names in `ocs` are served under `/ocs/v2.php/apps/deckbot/…`; plain routes under `/index.php/apps/deckbot/…`.

#### `appinfo/routes.php`

```php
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
		['name' => 'admin_api#createToken', 'url' => '/api/v1/admin/tokens', 'verb' => 'POST'],
		['name' => 'admin_api#revokeToken', 'url' => '/api/v1/admin/tokens/{tokenId}', 'verb' => 'DELETE',
			'requirements' => ['tokenId' => '\d+']],
	],
];
```

## 6. `lib/AppInfo/Application.php`

The modern bootstrap style (`IBootstrap`), as in the three sample apps. Your `exiryab_reserve` sample used the older `appinfo/app.php`, which still works but is not needed.

#### `lib/AppInfo/Application.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\AppInfo;

use OCA\Deckbot\Middleware\BotAuthMiddleware;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'deckbot';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		$context->registerMiddleware(BotAuthMiddleware::class);
	}

	public function boot(IBootContext $context): void {
	}
}
```

## 7. `lib/Exceptions/BotApiException.php`

Thrown by every service; `BotAuthMiddleware` turns it into the JSON error format of [02, section 5](02-bot-api.md#5-errors).

#### `lib/Exceptions/BotApiException.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Exceptions;

use Throwable;

/**
 * An error that is reported to the bot as JSON with an HTTP status and a stable error code.
 * Converted into a response by BotAuthMiddleware::afterException().
 */
class BotApiException extends \Exception {
	public function __construct(
		private string $errorCode,
		string $message,
		private int $httpStatus,
		private array $details = [],
		?Throwable $previous = null,
	) {
		parent::__construct($message, 0, $previous);
	}

	public function getErrorCode(): string {
		return $this->errorCode;
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}

	public function getDetails(): array {
		return $this->details;
	}

	public function toArray(): array {
		return [
			'error' => [
				'code' => $this->errorCode,
				'message' => $this->getMessage(),
				'details' => (object)$this->details,
			],
		];
	}
}
```

## 8. `lib/Service/BotContext.php`

#### `lib/Service/BotContext.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\BotToken;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\IUser;

/**
 * Who is calling during the current request. Filled by BotAuthService; the app container hands out
 * the same instance to every service of the app for the whole request.
 */
class BotContext {
	private ?BotToken $token = null;
	private string $provider = '';
	private string $externalId = '';
	private string $identitySource = '';
	private string $identityStatus = '';
	private ?IUser $user = null;

	public function setToken(BotToken $token): void {
		$this->token = $token;
	}

	public function setIdentity(string $provider, string $externalId, string $source, string $status, IUser $user): void {
		$this->provider = $provider;
		$this->externalId = $externalId;
		$this->identitySource = $source;
		$this->identityStatus = $status;
		$this->user = $user;
	}

	public function clear(): void {
		$this->token = null;
		$this->provider = '';
		$this->externalId = '';
		$this->identitySource = '';
		$this->identityStatus = '';
		$this->user = null;
	}

	public function getToken(): BotToken {
		if ($this->token === null) {
			throw new BotApiException('internal_error', 'The request was not authenticated.', 500);
		}
		return $this->token;
	}

	public function getUser(): ?IUser {
		return $this->user;
	}

	/** @throws BotApiException when no staff member was matched (i.e. the route did not require a Bale ID) */
	public function requireUserId(): string {
		if ($this->user === null) {
			throw new BotApiException('internal_error', 'This endpoint needs a messenger user id.', 500);
		}
		return $this->user->getUID();
	}

	public function getProvider(): string {
		return $this->provider;
	}

	public function getExternalId(): string {
		return $this->externalId;
	}

	public function getIdentitySource(): string {
		return $this->identitySource;
	}

	public function getIdentityStatus(): string {
		return $this->identityStatus;
	}
}
```

## 9. `lib/Service/SettingsService.php`

Settings are stored with `IConfig::getAppValue()/setAppValue()` (table `oc_appconfig`), no extra table.

| Key | Default | Meaning |
| --- | --- | --- |
| `not_done_comment_template` | `❌ Reported as **not done** via {provider} by {user} on {datetime} UTC.` | Comment text; placeholders `{user}`, `{uid}`, `{provider}`, `{datetime}`, `{note}` (`{note}` = the text the person sends; without it in the template the note is appended after an empty line) |
| `not_done_label_title` | *(empty)* | Label to attach on "not done"; empty switches it off |
| `not_done_label_color` | `CC0000` | Label color, 6 hex digits |
| `not_done_clear_done` | `1` | Also remove the done timestamp when "not done" is reported |
| `notifier_url_template` | *(empty)* | Webservice of the bot that sends a message to a Bale user; must contain `{bale_id}` and `{text}` (replaced URL-encoded by `SettingsService::notifierUrl()`); empty = off. Nothing sends yet (seventh session); the owner decides the use |

#### `lib/Service/SettingsService.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\AppInfo\Application;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\IConfig;

class SettingsService {
	public const KEY_NOT_DONE_COMMENT = 'not_done_comment_template';
	public const KEY_NOT_DONE_LABEL_TITLE = 'not_done_label_title';
	public const KEY_NOT_DONE_LABEL_COLOR = 'not_done_label_color';
	public const KEY_NOT_DONE_CLEAR_DONE = 'not_done_clear_done';
	public const KEY_NOTIFIER_URL = 'notifier_url_template';

	public const DEFAULTS = [
		self::KEY_NOT_DONE_COMMENT => '❌ Reported as **not done** via {provider} by {user} on {datetime} UTC.',
		self::KEY_NOT_DONE_LABEL_TITLE => '',
		self::KEY_NOT_DONE_LABEL_COLOR => 'CC0000',
		self::KEY_NOT_DONE_CLEAR_DONE => '1',
		self::KEY_NOTIFIER_URL => '',
	];

	public function __construct(
		private IConfig $config,
	) {
	}

	public function get(string $key): string {
		return (string)$this->config->getAppValue(Application::APP_ID, $key, self::DEFAULTS[$key] ?? '');
	}

	public function getBool(string $key): bool {
		return self::toBool($this->get($key));
	}

	/** Validates and stores all settings at once. @return array the stored settings */
	public function update(array $input): array {
		$comment = trim((string)($input[self::KEY_NOT_DONE_COMMENT] ?? ''));
		if ($comment === '' || mb_strlen($comment) > 1000) {
			throw new BotApiException('invalid_request', 'The comment template must contain 1–1000 characters.', 400);
		}

		$labelTitle = trim((string)($input[self::KEY_NOT_DONE_LABEL_TITLE] ?? ''));
		if (mb_strlen($labelTitle) > 100) {
			throw new BotApiException('invalid_request', 'The label title must not be longer than 100 characters.', 400);
		}

		$labelColor = strtoupper(ltrim(trim((string)($input[self::KEY_NOT_DONE_LABEL_COLOR] ?? '')), '#'));
		if (preg_match('/^[0-9A-F]{6}$/', $labelColor) !== 1) {
			throw new BotApiException('invalid_request', 'The label color must be 6 hex digits, for example CC0000.', 400);
		}

		// The webservice of the bot that sends a message to a Bale user; {bale_id} and {text} are replaced per message.
		$notifierUrl = trim((string)($input[self::KEY_NOTIFIER_URL] ?? ''));
		if ($notifierUrl !== '' && ($notifierUrl !== trim((string)preg_replace('/[ -]/u', '', $notifierUrl))
			|| !preg_match('~^https?://[^\s/{]+~i', $notifierUrl)
			|| mb_strlen($notifierUrl) > 2000
			|| strpos($notifierUrl, '{bale_id}') === false
			|| strpos($notifierUrl, '{text}') === false)) {
			throw new BotApiException('invalid_request', 'The webservice URL must be empty or an http(s) URL of at most 2000 characters that contains {bale_id} and {text}.', 400);
		}

		$this->config->setAppValue(Application::APP_ID, self::KEY_NOT_DONE_COMMENT, $comment);
		$this->config->setAppValue(Application::APP_ID, self::KEY_NOT_DONE_LABEL_TITLE, $labelTitle);
		$this->config->setAppValue(Application::APP_ID, self::KEY_NOT_DONE_LABEL_COLOR, $labelColor);
		$this->config->setAppValue(
			Application::APP_ID,
			self::KEY_NOT_DONE_CLEAR_DONE,
			self::toBool($input[self::KEY_NOT_DONE_CLEAR_DONE] ?? '1') ? '1' : '0',
		);

		$this->config->setAppValue(Application::APP_ID, self::KEY_NOTIFIER_URL, $notifierUrl);

		return $this->getAll();
	}

	/** The webservice URL for one message, or null when no webservice is configured. Both values are URL-encoded. */
	public function notifierUrl(string $baleId, string $text): ?string {
		$template = $this->get(self::KEY_NOTIFIER_URL);
		if ($template === '') {
			return null;
		}
		return str_replace(['{bale_id}', '{text}'], [rawurlencode($baleId), rawurlencode($text)], $template);
	}

	/** @return array<string, string> */
	public function getAll(): array {
		$all = [];
		foreach (array_keys(self::DEFAULTS) as $key) {
			$all[$key] = $this->get($key);
		}
		return $all;
	}

	public static function toBool(mixed $value): bool {
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return $value !== 0;
		}
		return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
	}
}
```

## 10. Database

### `lib/Migration/Version000100Date20261219000000.php`

Three tables are created in one migration so that the Phase 3 features need no schema change. `deckbot_actions` is not written yet.

| Table | Rows | Used in |
| --- | --- | --- |
| `deckbot_tokens` | Bot tokens (hash only) | Version 1 |
| `deckbot_identities` | Administrator-managed Bale IDs with status `pending` / `active` / `disabled` | Read in version 1 (normally empty), managed from Phase 3 |
| `deckbot_actions` | Audit log of bot actions | Phase 3 |

#### `lib/Migration/Version000100Date20261219000000.php`

```php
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
```

### `lib/Db/BotToken.php`

#### `lib/Db/BotToken.php`

```php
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
```

### `lib/Db/BotTokenMapper.php`

#### `lib/Db/BotTokenMapper.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * @template-extends QBMapper<BotToken>
 */
class BotTokenMapper extends QBMapper {
	public const TABLE = 'deckbot_tokens';

	public function __construct(IDBConnection $db) {
		parent::__construct($db, self::TABLE, BotToken::class);
	}

	public function find(int $id): ?BotToken {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	public function findByHash(string $tokenHash): ?BotToken {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->where($qb->expr()->eq('token_hash', $qb->createNamedParameter($tokenHash, IQueryBuilder::PARAM_STR)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException $e) {
			return null;
		}
	}

	/** @return BotToken[] newest first */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')
			->from(self::TABLE)
			->orderBy('created_at', 'DESC');
		return $this->findEntities($qb);
	}

	/** Stores the time of the last use without loading the entity. */
	public function touch(int $id, int $timestamp): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('last_used_at', $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	public function revoke(int $id, int $timestamp): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update(self::TABLE)
			->set('revoked_at', $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('revoked_at'));
		$qb->executeStatement();
	}
}
```

### `lib/Db/Identity.php`

#### `lib/Db/Identity.php`

```php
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
```

### `lib/Db/IdentityMapper.php`

The second query reads Nextcloud's own table `accounts_data` (columns `uid`, `name`, `value`), which stores the profile properties. The reason for not using `IAccountManager::searchUsers()` is given in [03, section 2](03-identity-mapping.md) ("Facts about the profile field").

#### `lib/Db/IdentityMapper.php`

```php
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
```

## 11. `lib/Service/TokenService.php`

The secret has 40 random alphanumeric characters (about 238 bits). Because it is that long, storing a plain SHA-256 of it is safe — unlike a password, it cannot be brute-forced offline — and keeps verification to one indexed lookup.

#### `lib/Service/TokenService.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\BotToken;
use OCA\Deckbot\Db\BotTokenMapper;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Security\Bruteforce\IThrottler;
use OCP\Security\ISecureRandom;

class TokenService {
	/** Brute-force action name; also used by the #[BruteForceProtection] attribute on the controller. */
	public const THROTTLE_ACTION = 'deckbot_token';

	private const SECRET_LENGTH = 40;
	private const TOUCH_INTERVAL = 60;

	public function __construct(
		private BotTokenMapper $mapper,
		private ISecureRandom $random,
		private IThrottler $throttler,
		private ITimeFactory $timeFactory,
	) {
	}

	/**
	 * Creates a token. The secret exists only in the returned array; store it now, it cannot be shown later.
	 *
	 * @return array{secret: string, token: BotToken}
	 */
	public function create(string $name, ?string $createdBy, ?int $expiresAt): array {
		$name = trim($name);
		if ($name === '' || mb_strlen($name) > 64) {
			throw new BotApiException('invalid_request', 'The token name must contain 1–64 characters.', 400);
		}

		$secret = $this->random->generate(self::SECRET_LENGTH, ISecureRandom::CHAR_ALPHANUMERIC);

		$token = new BotToken();
		$token->setName($name);
		$token->setTokenHash(self::hash($secret));
		$token->setTokenHint(substr($secret, -4));
		$token->setCreatedBy($createdBy);
		$token->setCreatedAt($this->timeFactory->getTime());
		$token->setExpiresAt($expiresAt);

		return ['secret' => $secret, 'token' => $this->mapper->insert($token)];
	}

	public static function hash(string $secret): string {
		return hash('sha256', $secret);
	}

	public function verify(?string $secret, string $remoteAddress): BotToken {
		if ($secret === null || $secret === '') {
			throw new BotApiException('missing_token', 'Send the bot token as "Authorization: Bearer <token>".', 401);
		}

		$token = $this->mapper->findByHash(self::hash($secret));
		if ($token === null || $token->isRevoked()) {
			$this->throttler->registerAttempt(self::THROTTLE_ACTION, $remoteAddress);
			throw new BotApiException('invalid_token', 'Unknown or revoked bot token.', 401);
		}

		$now = $this->timeFactory->getTime();
		if ($token->isExpired($now)) {
			$this->throttler->registerAttempt(self::THROTTLE_ACTION, $remoteAddress);
			throw new BotApiException('token_expired', 'The bot token has expired.', 401);
		}

		// Remember the last use, but not more than once per minute.
		if ($token->getLastUsedAt() === null || $now - $token->getLastUsedAt() >= self::TOUCH_INTERVAL) {
			$this->mapper->touch($token->getId(), $now);
			$token->setLastUsedAt($now);
		}

		return $token;
	}

	/** @return BotToken[] */
	public function listAll(): array {
		return $this->mapper->findAll();
	}

	public function revoke(int $tokenId): BotToken {
		$token = $this->mapper->find($tokenId);
		if ($token === null) {
			throw new BotApiException('invalid_request', 'Unknown token.', 404);
		}
		if (!$token->isRevoked()) {
			$this->mapper->revoke($tokenId, $this->timeFactory->getTime());
		}
		return $this->mapper->find($tokenId) ?? $token;
	}
}
```

## 12. `lib/Service/IdentityService.php`

Implements the algorithm of [03, section 5](03-identity-mapping.md#5-resolution-algorithm).

#### `lib/Service/IdentityService.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deckbot\Db\Identity;
use OCA\Deckbot\Db\IdentityMapper;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\IUser;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;

class IdentityService {
	public const PROVIDER_BALE = 'bale';

	/** Internal name of the profile field shown as "X (formerly Twitter)". */
	public const PROFILE_PROPERTY = 'twitter';

	public const MIN_ID_LENGTH = 2;
	/** Nextcloud rejects longer values in that profile field. */
	public const MAX_ID_LENGTH = 15;

	public function __construct(
		private IdentityMapper $identityMapper,
		private IUserManager $userManager,
		private LoggerInterface $logger,
	) {
	}

	/** Cleans the value of the X-Bale-User-Id header. @return string digits only */
	public function normalizeExternalId(string $raw): string {
		$id = trim(ltrim(trim($raw), '@'));
		if ($id === '') {
			throw new BotApiException('missing_bale_user_id', 'The header X-Bale-User-Id is required.', 400);
		}
		if (!ctype_digit($id) || strlen($id) < self::MIN_ID_LENGTH || strlen($id) > self::MAX_ID_LENGTH) {
			throw new BotApiException(
				'invalid_bale_user_id',
				'X-Bale-User-Id must be the messenger user id: 2–15 digits.',
				400,
			);
		}
		return $id;
	}

	/**
	 * @return array{user: IUser, source: string, status: string}
	 */
	public function resolveUser(string $provider, string $externalId): array {
		// 1. An entry managed by an administrator always wins.
		$identity = $this->identityMapper->find($provider, $externalId);
		if ($identity !== null) {
			if ($identity->getStatus() === Identity::STATUS_DISABLED) {
				throw new BotApiException('identity_disabled', 'This messenger account was disabled by an administrator.', 403);
			}
			if ($identity->getStatus() === Identity::STATUS_PENDING) {
				throw new BotApiException('identity_pending', 'This messenger account is waiting for administrator approval.', 403);
			}
			return $this->finish($identity->getUid(), Identity::SOURCE_MANUAL, Identity::STATUS_ACTIVE);
		}

		// 2. Fall back to the profile field.
		$uids = $this->identityMapper->findProfileUids(self::PROFILE_PROPERTY, $externalId);
		if (count($uids) === 0) {
			throw new BotApiException('identity_not_linked', 'No Nextcloud account is linked to this messenger account.', 403);
		}
		if (count($uids) > 1) {
			// The account ids go to the server log only, never to the caller.
			$this->logger->error('More than one account claims messenger id {provider}:{externalId}: {uids}', [
				'app' => 'deckbot',
				'provider' => $provider,
				'externalId' => $externalId,
				'uids' => implode(', ', $uids),
			]);
			throw new BotApiException('identity_ambiguous', 'More than one account claims this messenger account. An administrator has to correct the profile fields.', 403);
		}

		return $this->finish($uids[0], Identity::SOURCE_PROFILE, Identity::STATUS_ACTIVE);
	}

	/** @return array{user: IUser, source: string, status: string} */
	private function finish(string $uid, string $source, string $status): array {
		$user = $this->userManager->get($uid);
		if ($user === null || !$user->isEnabled()) {
			throw new BotApiException('user_unavailable', 'The linked account does not exist or is disabled.', 403);
		}
		return ['user' => $user, 'source' => $source, 'status' => $status];
	}
}
```

## 13. `lib/Service/BotAuthService.php`

#### `lib/Service/BotAuthService.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCP\IRequest;
use OCP\IUserSession;

/**
 * Turns the two credentials of a bot request (bot token + Bale ID) into a validated context
 * and makes the matched account the active user for the current request.
 */
class BotAuthService {
	private bool $impersonated = false;

	public function __construct(
		private TokenService $tokens,
		private IdentityService $identities,
		private BotContext $context,
		private IUserSession $userSession,
	) {
	}

	/**
	 * @param bool $requireIdentity false for /ping, which only proves that the token works
	 */
	public function authenticate(IRequest $request, bool $requireIdentity = true): void {
		$token = $this->tokens->verify(self::bearerToken($request), $request->getRemoteAddress());
		$this->context->setToken($token);

		if (!$requireIdentity) {
			return;
		}

		$externalId = $this->identities->normalizeExternalId($request->getHeader('X-Bale-User-Id'));
		$identity = $this->identities->resolveUser(IdentityService::PROVIDER_BALE, $externalId);

		// From here on Nextcloud and Deck treat the request as coming from this account.
		// Deck reads the user id from the session when its services are built, so this must happen
		// before any Deck service is resolved (DeckBridge resolves them lazily, never in a constructor).
		$this->userSession->setUser($identity['user']);
		$this->impersonated = true;

		$this->context->setIdentity(
			IdentityService::PROVIDER_BALE,
			$externalId,
			$identity['source'],
			$identity['status'],
			$identity['user'],
		);
	}

	/** Ends the impersonation. Never touches a session that this service did not create. */
	public function clear(): void {
		if ($this->impersonated) {
			$this->impersonated = false;
			$this->userSession->setUser(null);
		}
		$this->context->clear();
	}

	/** @return string|null the secret behind "Bearer ", or null when there is no Bearer header */
	public static function bearerToken(IRequest $request): ?string {
		$header = trim($request->getHeader('Authorization'));
		if (stripos($header, 'bearer ') !== 0) {
			return null;
		}
		$token = trim(substr($header, 7));
		return $token === '' ? null : $token;
	}
}
```

## 14. `lib/Middleware/BotAuthMiddleware.php`

#### `lib/Middleware/BotAuthMiddleware.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Middleware;

use OCA\Deckbot\Controller\BotApiController;
use OCA\Deckbot\Exceptions\BotApiException;
use OCA\Deckbot\Service\BotAuthService;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Middleware;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * Protects every route of BotApiController:
 *   beforeController  – checks bot token and Bale ID, makes the matched account the active user
 *   afterController   – ends the impersonation after a successful request
 *   afterException    – turns BotApiException into the API's JSON error; any other exception becomes
 *                       500 internal_error (logged with app = deckbot); always ends the impersonation
 *
 * Routes of other controllers (the admin page) are not touched.
 */
class BotAuthMiddleware extends Middleware {
	public function __construct(
		private BotAuthService $auth,
		private IRequest $request,
		private LoggerInterface $logger,
	) {
	}

	public function beforeController($controller, $methodName): void {
		if (!$controller instanceof BotApiController) {
			return;
		}
		// ping only proves that the token works; it needs no Bale ID
		$this->auth->authenticate($this->request, $methodName !== 'ping');
	}

	public function afterController($controller, $methodName, Response $response): Response {
		if ($controller instanceof BotApiController) {
			$this->auth->clear();
		}
		return $response;
	}

	public function afterException($controller, $methodName, \Throwable $exception): Response {
		$isBotRoute = $controller instanceof BotApiController;
		if ($isBotRoute) {
			// Ends the impersonation on every failure, including a card_not_found thrown after it began.
			$this->auth->clear();
		}
		if ($exception instanceof BotApiException) {
			return new JSONResponse($exception->toArray(), $exception->getHttpStatus());
		}
		if ($isBotRoute) {
			// Anything else must still end as a clean JSON error (contract: 500 internal_error), never as an HTML page.
			$this->logger->error('Unexpected {class} in {method}: {message}', [
				'app' => 'deckbot',
				'class' => get_class($exception),
				'method' => is_string($methodName) ? $methodName : '',
				'message' => $exception->getMessage(),
				'exception' => $exception,
			]);
			return new JSONResponse(['error' => [
				'code' => 'internal_error',
				'message' => 'Unexpected server error.',
				'details' => (object)['requestId' => $this->request->getRequestId()],
			]], 500);
		}
		throw $exception;
	}
}
```

## 15. `lib/Service/DeckBridge.php`

Deck has no supported public PHP API; every app that integrates with Deck uses its service classes directly (the `shiftsnext` sample does the same with the Calendar app). To keep that risk in one place, **all** references to `OCA\Deck\…` live in `DeckBridge` and `TaskService`. After a Deck upgrade, run the smoke tests in document 07.

#### `lib/Service/DeckBridge.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Service;

use OCA\Deck\Db\BoardMapper;
use OCA\Deck\Db\CardMapper;
use OCA\Deck\Db\LabelMapper;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\CommentService;
use OCA\Deck\Service\LabelService;
use OCA\Deck\Service\PermissionService;
use OCA\Deckbot\Exceptions\BotApiException;
use OCP\App\IAppManager;
use OCP\IUserSession;
use OCP\Server;

/**
 * The only place that resolves Deck's classes.
 *
 * Services are resolved lazily and only after the staff member was made the active user,
 * because Deck captures the acting user id when a service is constructed.
 * Never inject a Deck class into a constructor of this app.
 */
class DeckBridge {
	public const APP_ID = 'deck';

	public function __construct(
		private IAppManager $appManager,
		private IUserSession $userSession,
	) {
	}

	/**
	 * @template T
	 * @param class-string<T> $className
	 * @return T
	 */
	public function get(string $className) {
		$user = $this->userSession->getUser();
		$enabled = $user !== null
			? $this->appManager->isEnabledForUser(self::APP_ID, $user)
			: $this->appManager->isEnabledForAnyone(self::APP_ID);
		if (!$enabled) {
			throw new BotApiException('deck_unavailable', 'The Deck app is not enabled for this account.', 503);
		}

		// Makes sure Deck's classes can be autoloaded, then resolves through Deck's own app container.
		$this->appManager->loadApp(self::APP_ID);
		return Server::get($className);
	}

	public function cardService(): CardService {
		return $this->get(CardService::class);
	}

	public function permissionService(): PermissionService {
		return $this->get(PermissionService::class);
	}

	public function commentService(): CommentService {
		return $this->get(CommentService::class);
	}

	public function labelService(): LabelService {
		return $this->get(LabelService::class);
	}

	public function cardMapper(): CardMapper {
		return $this->get(CardMapper::class);
	}

	public function boardMapper(): BoardMapper {
		return $this->get(BoardMapper::class);
	}

	public function labelMapper(): LabelMapper {
		return $this->get(LabelMapper::class);
	}
}
```

## 16. `lib/Service/TaskService.php`

The largest file. What it does, in order of the endpoints:

| Method | Deck calls used | Notes |
| --- | --- | --- |
| `listCards()` | `BoardMapper::findAllForUser()` (boards the person can see), one own SQL for the assigned card ids (see [03, section 6](03-identity-mapping.md#6-which-cards-count-as-mine)), `CardMapper::find()`, `CardService::enrichCards()`, `PermissionService::getPermissions()` | The SQL copies the shape of Deck's own `CardMapper::findToMeOrNotAssignedCards()`; sorting is done in PHP so the order does not depend on the database |
| `getCard()` | `CardService::find()` (permission check + all relations), `CommentService::list()` | |
| `markDone()`, `reopen()` | `CardService::done()`, `CardService::undone()` | Needs edit permission; idempotent |
| `reportNotDone()` | `CardService::undone()`, `CommentService::create()`, `CardService::assignLabel()`, `LabelService::create()` | Comment always; the other steps depend on settings and permissions |

#### `lib/Service/TaskService.php`

```php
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
```

Notes on details that are easy to get wrong:

- **`guard()` catch order** — `NoPermissionException`, `BadRequestException` and `NotFoundException` all extend Deck's `StatusException`; the specific catches must come first.
- **404 instead of 403 for reading** — `requireEditable()` is the only place that answers 403, and only after the card was readable.
- **`enrichCards()` mutates the `Card` objects it receives** and returns `CardDetails` wrappers; the code uses the mutated input objects, which works identically in Deck 1.14–1.17.
- **Group assignments** — `IGroupManager::getUserGroupIds()` takes an `IUser` object (Nextcloud 30–33), not a uid string.
- **`dueState`** uses `OCP\IDateTimeZone::getTimeZone()`, which returns the timezone of the *active* user — correct because the staff member is already impersonated at that point.

## 17. `lib/Controller/BotApiController.php`

Thin: every method only validates its parameters and delegates to `TaskService`. Parameters coming from the query string or body are **untyped** on purpose and cast by hand, so that a malformed value gives `400 invalid_request` instead of a PHP `TypeError`.

#### `lib/Controller/BotApiController.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Controller;

use OCA\Deckbot\AppInfo\Application;
use OCA\Deckbot\Service\BotContext;
use OCA\Deckbot\Service\TaskService;
use OCA\Deckbot\Service\TokenService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\App\IAppManager;
use OCP\IRequest;
use OCP\Util;

/**
 * The JSON API consumed by the Bale/Telegram bot or the local Runner (contract: document 02).
 *
 * Every route is public at the framework level; the real protection is BotAuthMiddleware.
 * The controller deliberately has no $userId parameter: it would be resolved before the
 * middleware can impersonate the staff member (see document 04, section 3).
 */
class BotApiController extends Controller {
	public function __construct(
		IRequest $request,
		private TaskService $tasks,
		private BotContext $context,
		private IAppManager $appManager,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function ping(): JSONResponse {
		$deckInstalled = $this->appManager->isInstalled('deck');
		return new JSONResponse([
			'status' => 'ok',
			'app' => Application::APP_ID,
			'appVersion' => $this->appManager->getAppVersion(Application::APP_ID),
			'nextcloudVersion' => implode('.', array_slice(Util::getVersion(), 0, 3)),
			'deckVersion' => $deckInstalled ? $this->appManager->getAppVersion('deck') : null,
			'deckEnabled' => $this->appManager->isEnabledForAnyone('deck'),
			'serverTime' => gmdate('c'),
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function me(): JSONResponse {
		$user = $this->context->getUser();
		return new JSONResponse([
			'user' => [
				'uid' => $user !== null ? $user->getUID() : null,
				'displayName' => $user !== null ? (string)$user->getDisplayName() : null,
			],
			'identity' => [
				'provider' => $this->context->getProvider(),
				'externalId' => $this->context->getExternalId(),
				'source' => $this->context->getIdentitySource(),
				'status' => $this->context->getIdentityStatus(),
			],
		]);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function cards($status = null, $limit = null, $offset = null): JSONResponse {
		$status = is_string($status) ? strtolower(trim($status)) : TaskService::STATUS_OPEN;
		$limit = is_numeric($limit) ? (int)$limit : TaskService::DEFAULT_LIMIT;
		$offset = is_numeric($offset) ? (int)$offset : 0;
		return new JSONResponse($this->tasks->listCards($status, $limit, $offset));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function card(int $cardId): JSONResponse {
		return new JSONResponse($this->tasks->getCard($cardId));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function done(int $cardId): JSONResponse {
		return new JSONResponse($this->tasks->markDone($cardId));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function notDone(int $cardId, $note = null): JSONResponse {
		return new JSONResponse($this->tasks->reportNotDone($cardId, is_string($note) ? $note : null));
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: TokenService::THROTTLE_ACTION)]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function reopen(int $cardId): JSONResponse {
		return new JSONResponse($this->tasks->reopen($cardId));
	}
}
```

## 18. Extracting the code

Every file above (and in document 05) is the first fenced code block below a heading with a path in backticks. This script turns them into a ready-to-copy `deckbot/` folder:

#### `tools/extract_reference.php`

```php
<?php
declare(strict_types=1);

/**
 * Extracts the reference files of the deckbot app from the markdown documents.
 *
 * Usage:  php extract_reference.php <output-dir> <doc.md> [<doc.md> ...]
 * Example: php extract_reference.php build 04-module-implementation.md 05-admin-settings-page.md
 *
 * A code block is treated as a file when the nearest heading above it is of the form
 * "#### `path/to/file.ext`" and the block is the first fenced block under that heading.
 */

if ($argc < 3) {
	fwrite(STDERR, "Usage: php extract_reference.php <output-dir> <doc.md> [...]\n");
	exit(1);
}

$outDir = rtrim(str_replace('\\', '/', $argv[1]), '/');
$written = 0;

for ($i = 2; $i < $argc; $i++) {
	$lines = file($argv[$i], FILE_IGNORE_NEW_LINES);
	if ($lines === false) {
		fwrite(STDERR, "Cannot read {$argv[$i]}\n");
		exit(1);
	}

	$currentPath = null;
	$inBlock = false;
	$buffer = [];

	foreach ($lines as $line) {
		if (!$inBlock) {
			if (preg_match('/^#{4,6}\s+`([^`]+\.(?:php|xml|js|css|svg|md))`\s*$/', $line, $match)) {
				$currentPath = $match[1];
			} elseif (str_starts_with($line, '```') && $currentPath !== null) {
				$inBlock = true;
				$buffer = [];
			}
			continue;
		}

		if (str_starts_with($line, '```')) {
			$target = $outDir . '/' . $currentPath;
			if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true)) {
				fwrite(STDERR, "Cannot create directory for $currentPath\n");
				exit(1);
			}
			file_put_contents($target, implode("\n", $buffer) . "\n");
			echo "wrote $currentPath\n";
			$written++;
			$inBlock = false;
			$currentPath = null;
			continue;
		}

		$buffer[] = $line;
	}
}

echo "$written files written to $outDir\n";
```

## 19. Suggested build order

Implement in this order so that every step can be checked on the server before the next one starts:

| Step | Files | Check |
| --- | --- | --- |
| 1 | `info.xml`, `routes.php`, `Application.php`, `BotApiController` with only `ping()` (returning a fixed array) | `occ app:enable deckbot` works; `GET /ping` returns JSON |
| 2 | `BotApiException`, `BotContext`, migration, `BotToken`, `BotTokenMapper`, `TokenService`, `BotAuthService`, `BotAuthMiddleware` | `/ping` without token → 401 JSON; with token → 200 |
| 3 | `IdentityService`, `Identity`, `IdentityMapper`, `/me` | `/me` for a linked and an unlinked Bale ID |
| 4 | `DeckBridge`, `TaskService` reading parts, `/cards`, `/cards/{id}` | Cards of the test user appear |
| 5 | Writing parts: `/done`, `/not-done`, `/reopen` | Results visible in the Deck web UI |
| 6 | Document 05 (admin page) | Token can be created and revoked in the browser |
| 7 | Document 07 test matrix, then the Runner | |
