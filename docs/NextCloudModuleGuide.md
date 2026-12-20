# Nextcloud Module (App) Development Guide

A practical reference for designing, building, securing, testing, and deploying Nextcloud apps (modules) targeting **Nextcloud 30–33** and **PHP ≥ 8.1**.  
All framework behaviors, gotchas, and patterns in this guide were verified directly against Nextcloud 30–33 source code and tested in production on Nextcloud 32 (All-in-One / PostgreSQL) during the development of `deckbot`.

---

## 1. Prerequisites & Core Conventions

- **PHP Version:** Nextcloud 30+ requires **PHP ≥ 8.1**.
- **Strict Types:** Always put `declare(strict_types=1);` at the top of every PHP file. Nextcloud's framework uses strict types, so passing mismatched scalar types into `OCP\*` methods will throw a `TypeError`.
- **Line Endings (Windows → Linux):** If developing on Windows, enforce LF line endings in `.gitattributes`:
  ```gitattributes
  * text=auto eol=lf
  *.sh text eol=lf
  ```
- **No-Build-Step Option:** Simple admin pages and settings UIs do **not** require Webpack/Vite/Vue. Plain ES6 JavaScript in `js/` and CSS in `css/` loaded via `OCP\Util::addScript()` and `OCP\Util::addStyle()` work out of the box.
- **Public API Boundary:** Always use `OCP\*` (Public) interfaces. Avoid `OC\*` (Private) classes. If you must integrate with another app that has no public PHP API (e.g., `OCA\Deck\*`), isolate all calls in a dedicated bridge class and resolve them lazily.

---

## 2. Standard Directory Structure

```text
<app_id>/
├── appinfo/
│   ├── info.xml              # App metadata, version, dependencies, settings registration
│   └── routes.php            # HTTP routes ('routes') and OCS routes ('ocs')
├── css/
│   └── <app_id>-admin.css    # Stylesheets (loaded via Util::addStyle)
├── img/
│   ├── app.svg               # App icon (light theme)
│   └── app-dark.svg          # App icon (dark theme / settings sidebar)
├── js/
│   └── <app_id>-admin.js     # Plain JS or compiled bundle (loaded via Util::addScript)
├── lib/
│   ├── AppInfo/
│   │   └── Application.php   # App bootstrapper (IBootstrap)
│   ├── Controller/
│   │   ├── ApiController.php      # Public / token-protected JSON API (Controller)
│   │   └── AdminApiController.php # Admin OCS API (OCSController)
│   ├── Db/
│   │   ├── <Entity>.php           # Database entity (extends OCP\AppFramework\Db\Entity)
│   │   └── <Entity>Mapper.php     # Query builder mapper (extends QBMapper)
│   ├── Exceptions/
│   │   └── ApiException.php       # Domain/HTTP exceptions
│   ├── Middleware/
│   │   └── AuthMiddleware.php     # Request auth, impersonation, JSON error handling
│   ├── Migration/
│   │   └── Version000100DateYYYYMMDDHHMMSS.php  # DB schema migrations
│   ├── Service/
│   │   └── ...                    # Business logic, bridges to other apps
│   └── Settings/
│       ├── AdminSection.php       # Left-sidebar section (IIconSection)
│       └── AdminSettings.php      # Settings form renderer (ISettings)
└── templates/
    └── admin.php                  # PHP template rendered by TemplateResponse
```

> **Autoloading:** Nextcloud automatically maps PSR-4 `OCA\<Namespace>\` to `<app_id>/lib/`, where `<Namespace>` is defined in `appinfo/info.xml`.

---

## 3. App Manifest (`appinfo/info.xml`)

Nextcloud's app store and XSD validator (`https://apps.nextcloud.com/schema/apps/info.xsd`) enforce **strict element ordering** (`xs:sequence`). Placing `<dependencies>` before `<category>` will fail XSD validation.

Required/standard order of common elements:
1. `<id>` (lowercase, matches folder name)
2. `<name>`
3. `<summary>`
4. `<description>`
5. `<version>` (SemVer, e.g. `0.1.0` — **must be bumped** to trigger new DB migrations on `occ upgrade`)
6. `<licence>` (e.g. `agpl`, `mit`)
7. `<author>`
8. `<namespace>` (PascalCase, e.g. `MyApp` → `OCA\MyApp\...`)
9. `<documentation>`
10. `<category>`
11. `<bugs>` (**required** by `info.xsd`)
12. `<repository type="git">`
13. `<dependencies>`
14. `<settings>`

### Example `appinfo/info.xml`

```xml
<?xml version="1.0" encoding="UTF-8"?>
<info xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
      xsi:noNamespaceSchemaLocation="https://apps.nextcloud.com/schema/apps/info.xsd">
    <id>myapp</id>
    <name>My App</name>
    <summary>Short one-line summary</summary>
    <description><![CDATA[
Detailed description of the module.
    ]]></description>
    <version>0.1.0</version>
    <licence>agpl</licence>
    <author>Your Name</author>
    <namespace>MyApp</namespace>
    <documentation>
        <user>https://github.com/org/repo</user>
    </documentation>
    <category>organization</category>
    <bugs>https://github.com/org/repo/issues</bugs>
    <repository type="git">https://github.com/org/repo.git</repository>

    <dependencies>
        <php min-version="8.1"/>
        <nextcloud min-version="30" max-version="33"/>
    </dependencies>

    <settings>
        <admin>OCA\MyApp\Settings\AdminSettings</admin>
        <admin-section>OCA\MyApp\Settings\AdminSection</admin-section>
    </settings>
</info>
```

> **Gotcha:** `<dependencies>` does **not** support an `<app>` tag. To depend on another app (like `deck` or `circles`), check at runtime using `OCP\App\IAppManager::isInstalled()` / `isEnabledForAnyone()`.

---

## 4. Bootstrapping (`lib/AppInfo/Application.php`)

Modern Nextcloud apps use `IBootstrap` instead of the legacy `appinfo/app.php`.

```php
<?php
declare(strict_types=1);

namespace OCA\MyApp\AppInfo;

use OCA\MyApp\Middleware\AuthMiddleware;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
	public const APP_ID = 'myapp';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		// Register middlewares, event listeners, services, etc.
		$context->registerMiddleware(AuthMiddleware::class);
	}

	public function boot(IBootContext $context): void {
		// Keep empty unless you need code to run on every request after registration.
	}
}
```

---

## 5. Routing (`appinfo/routes.php`)

Routes are split into two top-level keys:
- `'routes'`: Standard app routes served under `/index.php/apps/<app_id><url>` (or `/apps/<app_id><url>` with pretty URLs).
- `'ocs'`: OCS API routes served under `/ocs/v2.php/apps/<app_id><url>`. Ideal for admin/frontend AJAX calls because Nextcloud enforces the `OCS-APIRequest: true` header (CSRF protection) and wraps responses in standard OCS JSON/XML envelopes.

### Route Name → Controller Mapping
Underscores in the route name prefix convert to PascalCase + `Controller`:
- `'bot_api#ping'` → `OCA\MyApp\Controller\BotApiController::ping()`
- `'admin_api#updateSettings'` → `OCA\MyApp\Controller\AdminApiController::updateSettings()`

```php
<?php
declare(strict_types=1);

return [
	'routes' => [
		['name' => 'bot_api#ping', 'url' => '/api/v1/ping', 'verb' => 'GET'],
		['name' => 'bot_api#item', 'url' => '/api/v1/items/{itemId}', 'verb' => 'GET',
			'requirements' => ['itemId' => '\d+']],
	],
	'ocs' => [
		['name' => 'admin_api#settings', 'url' => '/api/v1/admin/settings', 'verb' => 'GET'],
		['name' => 'admin_api#updateSettings', 'url' => '/api/v1/admin/settings', 'verb' => 'PUT'],
	],
];
```

---

## 6. Controllers & Security Attributes

Nextcloud's `SecurityMiddleware` locks down routes by default:
- **No attributes:** Requires a logged-in **Administrator** + valid **CSRF token** (or `OCS-APIRequest: true` for `OCSController`).
- **`#[NoAdminRequired]`:** Allows any logged-in non-admin user.
- **`#[SubAdminRequired]`:** Allows group admins / sub-admins.
- **`#[PublicPage]`:** Allows unauthenticated requests (no Nextcloud session required).
- **`#[NoCSRFRequired]`:** Disables strict cookie / CSRF checks (required for external token-authenticated APIs).
- **`#[BruteForceProtection(action: 'myapp_token')]`:** Automatically delays or returns `429` for IPs with failed attempts registered via `IThrottler::registerAttempt()`.
- **`#[AnonRateLimit(limit: 120, period: 60)]`:** Rate-limits anonymous/public requests per IP.

### Public Token-Protected API Controller (`extends Controller`)
```php
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;

class BotApiController extends Controller {
	#[PublicPage]
	#[NoCSRFRequired]
	#[BruteForceProtection(action: 'myapp_token')]
	#[AnonRateLimit(limit: 120, period: 60)]
	public function ping(): JSONResponse {
		return new JSONResponse(['status' => 'ok']);
	}
}
```

### Admin OCS Controller (`extends OCSController`)
```php
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;

class AdminApiController extends OCSController {
	// Deliberately omit #[NoAdminRequired] -> Admin-only!
	public function settings(): DataResponse {
		return new DataResponse(['key' => 'value']);
	}
}
```

> **Request Parameters:** Nextcloud automatically decodes JSON request bodies and merges them into controller method parameters (and `$request->getParam()`).

---

## 7. DI, Middleware & Execution Order (Critical Gotchas)

Understanding Nextcloud's request lifecycle prevents subtle bugs:

1. **Controller Instantiation Happens BEFORE Middleware:**
   `OC\AppFramework\App::main()` resolves the controller from the DI container **before** `MiddlewareDispatcher` calls `beforeController()`.
   - **Consequence:** If your middleware impersonates a user in `beforeController()`, **never** inject `?string $userId` (or any service that depends on `$userId`) into the controller's constructor. It will receive `null` (the pre-impersonation value). Resolve user-scoped services lazily inside the service layer *after* `beforeController()` has run.
2. **Where `$userId` Comes From:**
   The DI container parameter `userId` is read from `$session->get('user_id')` (the PHP session), **not** from `IUserSession::getUser()`.
3. **Middleware Execution Order:**
   - Framework middlewares (Compression, CORS, OCS, **Security**, CSP, BruteForce, RateLimiting, etc.) run first.
   - App middlewares registered via `$context->registerMiddleware()` run next.
   - `afterController()` and `afterException()` run in **reverse** order.
   - A middleware's own `afterException()` **does** receive exceptions thrown by its own `beforeController()`.
4. **Always Catch `\Throwable` on JSON API Routes:**
   In `afterException()`, catch both your custom `ApiException` and any unexpected `\Throwable` on your API controller, log it with `'app' => Application::APP_ID`, and return a clean `JSONResponse(..., 500)`. Otherwise Nextcloud may return an HTML error page to API clients.

---

## 8. Authentication, Tokens & Impersonation

### Why NOT HTTP Basic Auth for Custom API Tokens
For unauthenticated requests, `lib/base.php` runs `handleLogin()` → `tryBasicAuthLogin()`. Sending `Authorization: Basic ...` with a custom app token causes Nextcloud to treat it as a real user login attempt, generating failed-login logs and triggering core brute-force throttling.
- **Solution:** Use `Authorization: Bearer <token>`. Unknown Bearer tokens are ignored by Nextcloud's core `tryTokenLogin()` and passed cleanly to your middleware.

### Secure Token Storage
- Generate tokens with `OCP\Security\ISecureRandom::generate(40, ISecureRandom::CHAR_ALPHANUMERIC)` (~238 bits of entropy).
- Store **only** `hash('sha256', $rawToken)` in the database (with a unique index) plus a short `token_hint` (e.g., last 4 chars) for the admin UI.
- Return the raw token **once** at creation time and never log it.
- On invalid/missing/expired token, call `OCP\Security\Bruteforce\IThrottler::registerAttempt('myapp_token', $request->getRemoteAddress())`.

### User Impersonation & Session Safety
If an API needs to act on behalf of a Nextcloud user:
- Call `IUserSession::setUser($user)` — this sets both `activeUser` and writes `user_id` into the PHP session (required so DI `userId` works).
  - *Note:* `setVolatileActiveUser()` does **not** set session `user_id` and is insufficient for services injecting `$userId`.
- **Session Cookie Replay Safety (Verified NC 30–33):** Although `setUser()` starts a PHP session and emits a session cookie, replaying that cookie without the Bearer token **cannot** log in. On subsequent requests, `OC\User\Session::getUser()` calls `validateSession()` → `validateToken(sessionId, checkOwner: true)`, which rejects any session ID that is not a registered login token in `authtoken`.
- **Always Clean Up:** Track whether *your* middleware initiated impersonation (`$impersonated = true`) and call `IUserSession::setUser(null)` in both `afterController()` and `afterException()`. Never clear the session if your middleware didn't set it (otherwise an admin visiting an API URL in a browser tab would be logged out).

---

## 9. Database: Migrations, Entities & Mappers

### Migrations (`lib/Migration/`)
- Class & file name **must** follow: `Version<6-digit-version>Date<YYYYMMDDHHMMSS>.php` (e.g., `Version000100Date20261219000000`).
- Extend `OCP\Migration\SimpleMigrationStep` and implement `changeSchema()`.
- Always guard table creation with `if (!$schema->hasTable('myapp_table'))`.
- Prefix all table names with your `<app_id>_` (Nextcloud automatically prepends `oc_`).
- **NC 32 Gotcha:** `occ migrations:migrate` does **not** exist in Nextcloud 32 (only `migrations:preview`).
  - First install: `occ app:enable <app_id>` runs migrations automatically.
  - Subsequent updates: Bump `<version>` in `appinfo/info.xml` and run `occ upgrade`.

### Entities (`extends OCP\AppFramework\Db\Entity`)
- **Critical NC 32 Gotcha:** `Entity::setter()` reads the existing property value before writing the new one. If you use PHP typed properties **without default values**, PHP will throw:
  `Error: Typed property ... must not be accessed before initialization` (HTTP 500).
- **Fix:** Always give every typed property on an `Entity` a default value:
  ```php
  class BotToken extends Entity {
  	protected string $name = '';
  	protected string $tokenHash = '';
  	protected ?int $expiresAt = null;
  	protected int $createdAt = 0;

  	public function __construct() {
  		$this->addType('createdAt', 'integer');
  		$this->addType('expiresAt', 'integer');
  	}
  }
  ```
- Snake_case DB columns (`token_hash`) automatically map to camelCase properties (`$tokenHash`).

### Query Builder (`IQueryBuilder` / `QBMapper`)
- **Gotcha:** `IQueryBuilder::selectDistinct()` takes **one** argument (a string or an array of strings). Calling `$qb->selectDistinct('a', 'b')` silently ignores `'b'`! Always pass an array:
  ```php
  $qb->selectDistinct(['c.id', 'c.duedate', 'c.last_modified']);
  ```
- **Timestamps:** Nextcloud sets PHP's default timezone to **UTC**. In PostgreSQL, `timestamp without time zone` columns return `YYYY-MM-DD HH:MM:SS` — append `' UTC'` before parsing with `strtotime()` if reading via raw SQL.

---

## 10. Integrating with Other Nextcloud Apps

When your module interacts with another app (e.g., Deck, Circles, DAV):
1. Check availability with `OCP\App\IAppManager`:
   ```php
   if (!$this->appManager->isInstalled('deck') || !$this->appManager->isEnabledForAnyone('deck')) {
       // Handle gracefully (e.g., 503)
   }
   ```
2. Ensure autoloading with `$this->appManager->loadApp('deck')`.
3. Resolve classes lazily via `OCP\IServerContainer::query('OCA\Deck\Service\CardService')` (which routes `OCA\Deck\*` to Deck's own app container).
4. **Never** inject another app's classes into your controllers' or middlewares' constructors — if that app is disabled or uninstalled, your app will crash on load.
5. Note that `IAppManager` has **no** `getAppContainer()` in NC 32; `IServerContainer::query()` is the right way.

---

## 11. Admin Settings Page (No-Build Pattern)

1. Register both `<admin>` and `<admin-section>` in `appinfo/info.xml`.
2. `AdminSection implements OCP\Settings\IIconSection`:
   - `getID()` must return the exact same string as `AdminSettings::getSection()`.
   - `getIcon()` uses `$this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg')`.
3. `AdminSettings implements OCP\Settings\ISettings`:
   - Load assets with `Util::addScript(Application::APP_ID, 'myapp-admin')` and `Util::addStyle(Application::APP_ID, 'myapp-admin')`.
   - Build API URLs with `$this->urlGenerator->getAbsoluteURL('/ocs/v2.php/apps/' . Application::APP_ID . '/...')` so sub-directory installations work.
   - Return `new TemplateResponse(Application::APP_ID, 'admin', $params, TemplateResponse::RENDER_AS_BLANK)`.
4. Frontend JS (`js/myapp-admin.js`):
   - Always send `'OCS-APIRequest': 'true'` and `'Accept': 'application/json'` in `fetch()` headers.
   - Always render dynamic data with `textContent` (never `innerHTML`) to prevent XSS.

---

## 12. Common `OCP\` APIs & Namespace Gotchas

| Interface / Class | Correct Namespace | Notes / Gotchas |
| --- | --- | --- |
| `IAppManager` | `OCP\App\IAppManager` | **Not** `OCP\IAppManager` |
| `ITimeFactory` | `OCP\AppFramework\Utility\ITimeFactory` | **Not** `OCP\ITimeFactory` |
| `ISecureRandom` | `OCP\Security\ISecureRandom` | `generate($len, self::CHAR_ALPHANUMERIC)` |
| `IThrottler` | `OCP\Security\Bruteforce\IThrottler` | `registerAttempt($action, $ip)` |
| `IAccountManager` | `OCP\Accounts\IAccountManager` | `searchUsers()` overwrites duplicate values; query `accounts_data` directly if duplicates matter |
| `IGroupManager` | `OCP\IGroupManager` | `getUserGroupIds(IUser $user)` takes `IUser`, not a `uid` string |
| `IDateTimeZone` | `OCP\IDateTimeZone` | `$userId` parameter only exists since NC 32; default is current user |
| `IConfig` | `OCP\IConfig` | `getAppValue` / `setAppValue` / `getUserValue` |
| `IURLGenerator` | `OCP\IURLGenerator` | `getAbsoluteURL()`, `imagePath()` |
| `IRequest` | `OCP\IRequest` | `getHeader()` returns `''` if missing; `getRequestId()` for error tracing |

---

## 13. Deployment, `occ` & Operations

### App Paths
- `/var/www/html/apps` — core/bundled apps (often read-only in Docker/AIO).
- `/var/www/html/custom_apps` — writable volume for custom modules, owned by `www-data` (uid 33).

### Nextcloud All-in-One (Docker)
Run `occ` inside the `nextcloud-aio-nextcloud` container as `www-data`:
```bash
docker exec -u www-data nextcloud-aio-nextcloud php occ status
docker exec -u www-data nextcloud-aio-nextcloud php occ app:enable myapp
docker exec -u www-data nextcloud-aio-nextcloud php occ app:disable myapp
docker exec -u www-data nextcloud-aio-nextcloud php occ app:getpath myapp
docker exec -u www-data nextcloud-aio-nextcloud php occ upgrade
```
- **OPcache:** With `opcache.validate_timestamps=On` and `opcache.revalidate_freq=60`, updated PHP files take effect within 60 seconds without restarting the container.
- **Note:** `occ config:app:list` does not exist in NC 32; use `occ config:app:get <app> <key>`.
- **Docker `cp` Gotcha:** `docker cp` does not create parent directories inside the container; copy tarballs to `/tmp/myapp.tar.gz` and extract atomically.

### Logging
Inject `Psr\Log\LoggerInterface` and always pass `'app' => Application::APP_ID` in the context array so logs can be filtered cleanly in `nextcloud.log`.

---

## 14. Pre-Release & Testing Checklist

Before deploying or releasing a Nextcloud module:
1. **PHP Syntax:** Run `php -l` on every `.php` file.
2. **JS Syntax:** Run `node --check` on every `.js` file.
3. **Manifest Validation:** Validate `appinfo/info.xml` against Nextcloud's `info.xsd`.
4. **Line Endings:** Confirm no CRLF (`\r\n`) in PHP or shell scripts.
5. **Secrets Hygiene:** Ensure no tokens, server IPs, or credentials are committed (use `.gitignore` and a pre-commit hook).
6. **Smoke Tests on Target Server:**
   - Unauthenticated / invalid token → JSON `401` (not HTML 404/login redirect).
   - Admin OCS endpoint without login → `401`; with admin session + `OCS-APIRequest: true` → `200`.
   - Static assets (`js/`, `css/`, `img/`) return `200`.
   - Cookie replay test (if impersonating): save cookies with `curl -c jar`, replay with `curl -b jar` without Bearer token → must still return `401`.
   - Check `nextcloud.log` filtered by `app = <app_id>` for unexpected warnings or errors.
