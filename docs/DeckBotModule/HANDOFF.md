# HANDOFF — `deckbot`: Nextcloud Deck ↔ Bale bot

> **For the next working session (AI or human). Read this file first, then the documents it points to.**
> Written 2026-12-19 at the end of the first session, updated in the second session (same day): documents 00–07 now exist and were reviewed for consistency. **No code has ever run on a Nextcloud server.** §10 is kept as the source of 06 and 07; §16 lists what the second session changed.

## 0. TL;DR

| Question | Answer |
| --- | --- |
| What is being built? | A small Nextcloud app `deckbot` that exposes a token-protected JSON API on top of the **Deck** app, so that a **Bale** bot can show a person their cards and let them report **done / not done**. The bot is a separate PHP program, built later. |
| How does the bot know who it talks to? | It sends `X-Bale-User-Id` (Bale user id). The app finds the Nextcloud account whose profile field **"X (formerly Twitter)"** contains that number and acts as that account for the request. |
| Where is the design? | `docs/DeckBotModule/01-overview.md` … `07-deployment-and-testing.md`; API contract in `02-bot-api.md`. |
| Is the code there? | Yes, as a **reference implementation inside documents 04 and 05** (27 files, extractable with one command). It passes syntax/schema/import/consistency checks but is **untested on a server**. |
| What is left? | Owner confirms the coding plan (§14 step 4) → coding (steps 5–7). |
| Where is the prompt for the new session? | §15 at the end of this file. |

## 1. The task, as the owner described it

Final goal (owner's words, condensed):

> I want a module in Nextcloud that acts as an API. On the other side I have code that is connected to my bot in Bale or Telegram. Every person in the bot has an id (messenger id). They ask "what are my tasks?" → the list of their cards appears → they can click one → the description appears with two buttons → pressing "done" or "not done" is recorded on the card. So we need an API in Nextcloud that gives the list of cards, one that gives the card details, and one to say a card is done. Probably in the Nextcloud admin we will have a page where we create user/pass for the API that wants to connect, or a token to work with. The challenge: we must link the person's Bale id with their contact in Nextcloud. My idea: in every user's profile there is a field "X (formerly Twitter)"; we put the Bale id there and find out which cards are assigned to that person. On the bot side, as a first step, create a folder `Runner`: a test where we take someone's Bale id and work with it as if it were the bot's test page.

Order the owner wants: **docs for the Nextcloud module → build module → test with the Runner → a complete document for the bot → the owner develops the Bale bot from it.**

## 2. Rules the owner gave (apply in every session)

| Rule | Where it comes from |
| --- | --- |
| The owner may write Persian; **always answer in English**. | Global `AGENTS.md` (`C:\Users\DrSinaShiri\.zcode\AGENTS.md`), repeated by the owner in chat. |
| All documentation files and code comments in **English**. Never translate technical identifiers, commands, paths or quoted output. | same |
| Use the sample projects in `F:\NextCloud-Deck-Api\docs` as patterns for structure and ideas. | chat |
| Git-ignore `docs/NextCloudDeckApiSamples` and `docs/NextCloudModuleSamples`. | chat — done in `F:\NextCloud-Deck-Api\.gitignore` |
| Keep everything the work needs **inside the project folder** (e.g. `docs`), never only in system/temp folders. | chat (last message) |
| Before writing any app code, finish docs and plan with the owner. | chat ("first step: the docs for creating the module") |

## 3. State of work

| # | Item | State |
| --- | --- | --- |
| 1 | Read existing material: `docs/Bale-Api.md`, `docs/RobotTest/test.php`, the six Deck-API sample projects, the three Nextcloud app samples (`bookmarks`, `jalali_calendar`, `shiftsnext`), the owner's own `exiryab_reserve` app | done |
| 2 | Verify Deck internals in source (Deck 1.14, 1.15, 1.16, 1.17) | done — see §5 |
| 3 | Verify Nextcloud platform facts in source (NC 30, 31, 32, 33) | done — see §6 |
| 4 | `.gitignore` for the two sample folders (later extended with `docs/DeckBotModule/research/*/` and `.build/`) | done (folder is **not a git repository yet**; file takes effect after `git init`; `git init` was not run because it was not asked) |
| 5 | `docs/DeckBotModule/README.md` (index) | done |
| 6 | `01-overview.md` | done |
| 7 | `02-bot-api.md` (API contract) | done |
| 8 | `03-identity-mapping.md` | done |
| 9 | `04-module-implementation.md` (reference PHP code of the core) | done |
| 10 | `05-admin-settings-page.md` (admin API, settings classes, JS, CSS, icons) | done |
| 11 | Automated checks on the reference code | done, all pass — see §11 |
| 12 | `06-security.md` | done (second session) — every statement labelled Verified / In the code / Assumption / Obligation |
| 13 | `07-deployment-and-testing.md` (incl. Runner test plan) | done (second session) — 23 smoke rows + 4 optional, assumptions A1–A12 |
| 14 | Consistency review across all documents | done (second session) — see §16; `tools/check_links.php` now runs as part of `run_checks.php` |
| 15 | Coding plan for the module, agreed with the owner | **proposed, waiting for the owner's confirmation** |
| 16 | Module code, install, Runner | not started (waiting for 12–15) |

Mistakes found and fixed by the checks (so you know what kind of errors to expect when the code runs for real):

- `info.xml` had `<dependencies>` before `<category>` → invalid against the official app schema; fixed (element order matters for validators, not for Nextcloud itself).
- Wrong namespaces: `OCP\IAppManager` → `OCP\App\IAppManager`; `OCP\ITimeFactory` → `OCP\AppFramework\Utility\ITimeFactory`.
- Logic error in a validation (`!preg_match(...) === 1`) → fixed.
- A security statement in the working notes ("a leaked session cookie is harmless because of the passphrase cookie") rested on a method (`trySessionLogin`) that does **not** exist in NC 32. It was replaced by what the code really does (`getUser()` → `validateSession()` → registered-token check), verified in NC 30–33. Lesson for the coding phase: re-read the source before trusting a remembered framework detail.

## 4. What is on disk

```
F:\NextCloud-Deck-Api\
├── .gitignore                       sample folders, research sources, .build/
├── Runner\                          (empty; created by the owner — the local bot test page goes here)
└── docs\
    ├── Bale-Api.md                  Bale Bot API reference (pre-existing, 1451 lines)
    ├── RobotTest\test.php           pre-existing local "chat simulator" page of an earlier bot (pattern for the Runner)
    ├── NextCloudDeckApiSamples\     pre-existing third-party samples (git-ignored)
    ├── NextCloudModuleSamples\      pre-existing third-party Nextcloud apps (git-ignored)
    └── DeckBotModule\               ← this documentation set
        ├── README.md                index, verification status, conventions
        ├── HANDOFF.md               this file
        ├── 01-overview.md           goal, scope, architecture, flows, decisions D1–D11, version matrix, open questions Q1–Q8
        ├── 02-bot-api.md            endpoints, headers, card object, error codes, curl examples, bot usage preview
        ├── 03-identity-mapping.md   profile field facts, link procedure, resolution algorithm, "which cards are mine", edge cases, Telegram
        ├── 04-module-implementation.md   file tree, framework facts, reference code of 18 files, extractor, build order
        ├── 05-admin-settings-page.md     admin OCS controller, section, settings class, template, JS, CSS, icons
        ├── 06-security.md                credentials, attacks, impersonation, obligations, go-live checklist
        ├── 07-deployment-and-testing.md  install, test data, smoke matrix, troubleshooting, Runner plan
        ├── tools\
        │   ├── extract_reference.php   writes the code blocks of 04/05 into real files
        │   ├── check_imports.php       checks imported OCP\… and OCA\Deck\… classes against the saved file trees
        │   ├── check_links.php         links/anchors, error codes of 02 thrown in 04, endpoints of 02 routed in 04
        │   └── run_checks.php          runs everything (extract + php -l + node --check + XSD + imports + docs)
        └── research\                  third-party source excerpts + file trees (git-ignored; README.md explains them)
```

## 5. Verified facts — Deck

Source: `nextcloud/deck` branches, read on 2026-12-19. Local copies in `docs/DeckBotModule/research/`.

| Fact | Detail |
| --- | --- |
| Version mapping | NC 30 → Deck **1.14.x** (1.14.12), NC 31 → **1.15.x** (1.15.12), NC 32 → **1.16.x** (1.16.9), NC 33 → **1.17.x** (1.17.8). `main` is 2.0.0-dev for NC 36. Each Deck branch pins exactly one NC version. |
| Native done state | `Card` has `done` (datetime, nullable) and `archived` (boolean). Routes `PUT /index.php/apps/deck/cards/{cardId}/done` and `/undone` exist since 1.14 (internal routes, not under `/api/v1.0`). The public REST API got `archive`/`unarchive` in 1.15 but **no** done/undone. |
| `OCA\Deck\Service\CardService` | `find(int $cardId)` → READ check, enrichment, attachments. `done(int $id): Card` and `undone(int $id): Card` → EDIT check, throw `StatusException('Operation not allowed. This board is archived.')` on archived boards, trigger activity (`SUBJECT_CARD_UPDATE_DONE/UNDONE`) and events, author = service user. `assignLabel($cardId, $labelId)`, `removeLabel`. `enrichCards($cards)` mutates the given `Card` objects (sets labels, assignedUsers, relatedStack, relatedBoard, attachmentCount, commentsUnread, commentsCount) and returns `CardDetails[]`. `getRedirectUrlForCard($cardId)` returns an absolute URL. Identical in 1.14–1.17 (1.17 adds return types). |
| `enrichCards` needs a real user | It calls `ICommentsManager::getReadMark('deckCard', $id, IUser $user)` — parameter is **not nullable** — when the card has comments. With a null user id this is a PHP `TypeError`. |
| Exceptions | `OCA\Deck\StatusException extends \Exception`; `NoPermissionException`, `BadRequestException`, `NotFoundException` **extend `StatusException`** (catch order matters). Messages: `'Permission denied'`, `'Card is deleted'`, `'Operation not allowed. This card is archived.'`. |
| `PermissionService` | constructor injects `private ?string $userId`; `setUserId(string)` clears the permission cache. `checkPermission(?IPermissionMapper $mapper, $id, int $permission, $userId = null, bool $allowDeletedCard = false)` (1.17 adds `bool $allowDeletedBoard = false`). `getPermissions(int $boardId, ?string $userId = null)` returns an array keyed by the `Acl` permission constants (READ / EDIT / MANAGE / SHARE → booleans). `getPermissionsForCards(array $cardIds, …)`. A card id that does not exist or is not readable → `NoPermissionException` (Deck deliberately does not distinguish). |
| `OCA\Deck\Db\Acl` constants | `PERMISSION_READ = 0`, `PERMISSION_EDIT = 1`, `PERMISSION_SHARE = 2`, `PERMISSION_MANAGE = 3`; `PERMISSION_TYPE_USER = 0`, `PERMISSION_TYPE_GROUP = 1`, `PERMISSION_TYPE_CIRCLE = 7`. |
| `BoardService` | `getUserBoards(?int $since, bool $includeArchived, ?int $before, ?string $term)`, `findAll(int $since = -1, bool $fullDetails = false, bool $includeArchived = true)`, `find(int $boardId, bool $fullDetails = true, bool $allowDeleted = false)`, `setUserId(string)` (also sets it on `PermissionService`). |
| `BoardMapper` | `findAllForUser(string $userId, ?int $since = null, bool $includeArchived = true, ?int $before = null, ?string $term = null): array` → boards owned by the user **plus** boards shared with the user, one of their groups (`IGroupManager::getUserGroupIds`) or a circle. With `includeArchived = false`, archived and deleted boards are excluded. `find(int $id, bool $withLabels = false, bool $withAcl = false, bool $allowDeleted = false)`. |
| `AssignmentMapper` | table `deck_assigned_users` (`id`, `participant`, `card_id`, `type`). `findByParticipant(string $participant, $type = Assignment::TYPE_USER): array`, `findIn(array $cardIds)`, `findAll(int $cardId)`, `isUserAssigned($cardId, $userId)` (handles user, group and circle). `Assignment::getTypeString()` → `user` / `group` / `circle`. |
| `CommentService` | `create(int $cardId, string $message, string $replyTo = '0'): DataResponse` (1.17: `int $replyTo = 0`) — READ permission, comment author is `$this->userId`. `list(string $cardId, int $limit = 20, int $offset = 0): DataResponse` (limit capped at 200). Formatted comment keys: `id`, `objectId`, `message`, `actorId`, `actorType`, `actorDisplayName`, `creationDateTime` (`DATE_ATOM`), `mentions`, optional `replyTo`. |
| `LabelService` / `LabelMapper` | `LabelService::create($title, $color, $boardId)` needs **`PERMISSION_MANAGE`** on the board; title must be unique per board. `LabelMapper::findAll($boardId, $limit = null, $offset = null): array`, `findAssignedLabelsForCards($cardIds)`. Label `color` is 6 hex digits without `#`. |
| `CardMapper` | `find($id, bool $enhance = true): Card`; `findBoardId($id): ?int` (cached); `findAllByBoardId`, `findAllByStack`, `findDeleted`; `findToMeOrNotAssignedCards(array $boardIds, string $username)` is Deck's own "upcoming cards" query. |
| Deck's own SQL (copied for the list endpoint) | `FROM deck_cards c JOIN deck_stacks s ON s.id = c.stack_id JOIN deck_boards b ON b.id = s.board_id LEFT JOIN deck_assigned_users u ON u.card_id = c.id` with filters `c.archived = false`, `done IS NULL`, `c.deleted_at = 0`, `s.deleted_at = 0`, `b.archived = false`, `b.deleted_at = 0`. |
| Columns seen in Deck SQL | `deck_cards`: id, title, description, stack_id, type, last_modified, created_at, owner, order, archived, done, duedate, notified, deleted_at, last_editor, description_prev. `deck_stacks`: id, title, board_id, order, deleted_at, last_modified. `deck_boards`: id, title, owner, color, archived, deleted_at, last_modified, settings. `deck_assigned_users`: id, participant, card_id, type. `deck_assigned_labels`: label_id, card_id. |
| Relation objects | `OCA\Deck\Db\User::getUID()`, `getDisplayName()`; `Group::getPrimaryKey()`, `getObject(): IGroup`; both extend `RelationalObject` (`jsonSerialize()` → `primaryKey` + `uid`/`displayname`/`type`). `Card::getOwner()` is a plain uid until `mapOwner()` resolved it to a `User` object. `CardDetails extends Card` (adds `overdue`, `boardId`, `board`, `referenceData` in `jsonSerialize`). |
| Dates | `done` and `duedate` are stored as UTC strings; the entity casts them with `new \DateTime($value)` in PHP's default timezone, which Nextcloud sets to **UTC** (`lib/base.php:594`). `jsonSerialize()` formats with `->format('c')`. |
| Activity | `ActivityManager::triggerEvent($objectType, $entity, $subject, $additionalParams = [], $author = null)`; `$author` defaults to the service's user id. So a done/not-done done through our app is logged as the staff member's action. |
| Container | Deck's `Application::register()` registers `registerService('databaseType')` and `'database4ByteSupport'` in Deck's app container (`CardMapper` has defaults for both). |
| Public REST API (for reference, not used) | `/index.php/apps/deck/api/v1.0/boards`, `/boards/{id}/stacks`, `/boards/{b}/stacks/{s}/cards/{c}`, `…/assignLabel`, `…/assignUser`, `…/reorder`, `…/attachments`; comments are OCS: `/ocs/v2.php/apps/deck/api/v1.0/cards/{cardId}/comments`. |

Deck has **no supported public PHP API**; using `OCA\Deck\Service\*` is what other apps do (the `shiftsnext` sample injects `OCA\DAV\CalDAV\CalDavBackend` the same way). Every Deck call of our app is therefore isolated in `DeckBridge` and `TaskService`.

## 6. Verified facts — Nextcloud platform

Source: `nextcloud/server` branches `stable30`, `stable31`, `stable32`, `stable33`, read on 2026-12-19.

| Fact | Detail |
| --- | --- |
| Where `userId` comes from | `OC\AppFramework\DependencyInjection\DIContainer` registers the container parameter `userId` as `$c->get(ISession::class)->get('user_id')` — the **PHP session**, not `IUserSession::getUser()`. Deck's services inject `private ?string $userId`. |
| Controller vs middleware order | `OC\AppFramework\App::main()` builds the controller (`$container->get($controllerName)`) **before** the dispatcher runs `beforeController()`. A controller that injects `?string $userId` gets the value from *before* any impersonation. |
| Middleware order (NC 32) | Framework middlewares first: Compression, NotModified, ReloadExecution, SameSiteCookie, CORS, OCS, **Security**, CSP, FeaturePolicy, PasswordConfirmation, TwoFactor, BruteForce, RateLimiting, PublicShare, AdditionalScripts; then app middlewares from the registration context (`registerMiddleware($class, $global = false)`), then legacy `registerMiddleWare()`, then `SessionMiddleware` last. `afterController`/`afterException` run in **reverse** order. `middlewareCounter` is incremented *before* a middleware is called, so a middleware's own `afterException()` receives exceptions thrown by its own `beforeController()`. |
| `SecurityMiddleware` | Non-public routes need a login (`NotLoggedInException`). Without `#[NoAdminRequired]`/`#[SubAdminRequired]` the route is **admin only**. Strict-cookie check unless `#[NoCSRFRequired]`. CSRF check passes for `OCSController` routes when the request is a valid OCS request (header `OCS-APIRequest: true`) or Bearer-authenticated. `afterException()` turns a `SecurityException` into `JSONResponse(['message' => …], $code)` when `Accept` does not contain `html`. |
| `IUserSession` | `setUser($user)` → sets `activeUser` **and writes `user_id` into the session**; if the previous session user differs, the session is cleared first. `setVolatileActiveUser(?IUser $user)` (since 29) sets only `activeUser` → **not enough** for the `userId` parameter. `setImpersonatingUserID()` exists since 18 (audit marker only). |
| Sessions | Every web request gets an `Internal` (native PHP) session wrapped by `OC\Session\CryptoWrapper`, except `status.php`; the session is started lazily on first write. The app calls `setUser(null)` only for sessions it impersonated itself (`BotAuthService::$impersonated`), so a logged-in browser session is never logged out. |
| A replayed session cookie does not log in | `OC\User\Session::getUser()` restores the user from the session's `user_id` **and then calls `validateSession()`**, which runs `validateToken(session id, checkOwner: true)`: the session id must be a registered login token of that user (token provider / `authtoken` table), otherwise the session is logged out. A session created by a bot API request has no such token, so its cookie is useless on any later request. Verified in NC 30, 31, 32, 33 (`validateSession` and `checkOwner: true` are present in all four). There is **no** `trySessionLogin()` in NC 32. |
| Guest requests | For unauthenticated requests `lib/base.php` loads only `filesystem`/`logging` apps, then `handleLogin()` → `tryTokenLogin()`, cookie login, **`tryBasicAuthLogin()`**. Only the path `/apps/oauth2/api/v1/token` is exempt. Afterwards, for web requests, `loadApps()` loads **all** apps anyway. |
| ⇒ no Basic auth for the bot | `Authorization: Basic …` with our token would be tried as a real user login → failed-login records and throttling. The API uses `Authorization: Bearer …` (unknown bearer tokens are ignored by `tryTokenLogin`). |
| Request object | A JSON request body is decoded and merged into the request parameters (for POST also into `post`). `IRequest::getHeader(string $name): string` returns `''` when the header is missing. `getParam`, `getParams`, `getRemoteAddress()`. |
| Route names | `'bot_api#ping'` maps to `OCA\<App>\Controller\BotApiController::ping` (underscore → CamelCase), as used by Deck (`board_api#index` → `BoardApiController`) and the `jalali_calendar` sample (`offDay#index` → `OffDayController`). The class doing the conversion (`RouteParser`) was not found in the tree listing, so this is confirmed by precedent only — verify at install. |
| Resolving another app's classes | `DIContainer::query('OCA\Deck\…')` falls back to the server container; `OC\ServerContainer::query()` routes `OCA\…` names to that app's own app container (bootstrapping `OCA\Deck\AppInfo\Application` if needed). `OCP\App\IAppManager::loadApp(string $app): void` (since 27) makes sure the app's `lib/` is on the autoloader (`OC_App::registerAutoloading` adds PSR-4 `OCA\<Namespace>\` → `<app>/lib/`). `IAppManager` has **no** `getAppContainer()` in 32. |
| `OCP\App\IAppManager` (namespace `App`!) | `isEnabledForUser($appId, $user = null)`, `isInstalled($appId)`, `isEnabledForAnyone(string $appId): bool`, `loadApp(string $app)`, `isAppLoaded(string $app)`, `getAppVersion(string $appId, bool $useCache = true): string`, `getAppPath`. |
| Profile field | Internal name `twitter` (`OCP\Accounts\IAccountManager::PROPERTY_TWITTER`), shown as "X (formerly Twitter)". Other fields: `fediverse` (26), `bluesky` (32), `organisation`, `role`, `headline`, `biography`, `pronouns` (31), `birthdate` (30), `phone`, `website`, `address`, `email`. Stored in table **`accounts_data` (`uid`, `name`, `value`)**, one row per property (plus the `accounts` table with the JSON). |
| Field validation | `OC\Accounts\AccountManager::sanitizePropertyTwitter()`: `/^@?([a-zA-Z0-9_]{2,15})$/`, leading `@` dropped, **identical in NC 30, 31, 32, 33**; only run when the value is non-empty. So a numeric Bale id of 2–15 digits is stored unchanged. |
| Searching by value | `IAccountManager::searchUsers(string $property, array $values): array` (since 21) returns `[value => uid]` — a later uid overwrites an earlier one with the same value, so **duplicates are invisible**. Hence our own `SELECT uid FROM accounts_data WHERE name = ? AND value = ?`. |
| Who edits the field | The user themself in Settings → Personal info. The core profile API (`core/Controller/ProfileApiController.php`) only handles *visibility* (self only, password confirmation). The controller that saves personal-info fields was not located; "administrators cannot edit another user's profile field in the web UI" is an **assumption** (§12). |
| Default scope | `DEFAULT_SCOPES[twitter] = v2-local` (visible to logged-in accounts). Scopes affect display only; a direct table read ignores them. |
| `info.xml` schema | `xs:sequence`: id, name, summary, description, version, licence, author, namespace, types, documentation, category, website, discussion, **bugs (required)**, repository, video, screenshot, donation, dependencies, background-jobs, repair-steps, two-factor-providers, commands, settings, activity, dashboard, fulltextsearch, navigations, contactsmenu, collaboration, openmetrics, sabre, trash, versions, external-app. `dependencies` may contain php, database, command, lib, owncloud, nextcloud, architecture, backend — **no `<app>` element**. `settings` may contain admin, admin-section, personal, personal-section, admin-delegation, admin-delegation-section. Schema file saved at `research/nc-stable32/info.xsd`. |
| Admin settings | Interfaces are `OCP\Settings\ISettings` (`getForm`, `getSection`, `getPriority`) and `OCP\Settings\IIconSection` (`getID`, `getName`, `getPriority`, `getIcon`); there is no `IAdminSettings` interface. Registration only through `info.xml` `<settings>`; the section id returned by `getSection()` must equal `getID()` of the section. |
| `TemplateResponse` | `__construct(string $appName, string $templateName, array $params = [], string $renderAs = self::RENDER_AS_USER, …)`; `RENDER_AS_BLANK` renders without page chrome (used by the `jalali_calendar` sample for its admin page). `OCP\Util::addScript($app, $fileWithoutExtension)`, `Util::addStyle`, `Util::getVersion()`. |
| Security attributes (since 27) | `OCP\AppFramework\Http\Attribute\PublicPage`, `NoCSRFRequired`, `BruteForceProtection(action: '…')`, `AnonRateLimit(limit: n, period: seconds)`, `UserRateLimit`, `NoAdminRequired`, `SubAdminRequired`, `AuthorizedAdminSetting`, `UseSession`, `StrictCookiesRequired`, `ApiRoute`, `FrontpageRoute`, `Route`, `OCSRoute`, `OpenAPI`, `CORS`, `RequestHeader`, `ExAppRequired`, `PasswordConfirmationRequired`, `ARateLimit`. |
| Brute force | `BruteForceMiddleware::beforeController()` sleeps (or throws `MaxDelayReached` → HTTP 429) according to earlier attempts for the action + IP. Attempts must be registered by the app: `OCP\Security\Bruteforce\IThrottler::registerAttempt(string $action, string $ip, array $metadata = [])`. |
| Tokens | `OCP\Security\ISecureRandom::generate(int $length, string $characters = 'A–Za–z0–9+/'): string` (same in 30–33); constants `CHAR_UPPER`, `CHAR_LOWER`, `CHAR_DIGITS`, `CHAR_SYMBOLS`, `CHAR_ALPHANUMERIC`, `CHAR_HUMAN_READABLE`. |
| Other APIs used | `OCP\AppFramework\Utility\ITimeFactory::getTime(): int`. `OCP\IDateTimeZone::getTimeZone($timestamp = false, ?string $userId = null)` → `\DateTimeZone` of the **current user** by default (the `$userId` parameter exists only since 32). `IGroupManager::getUserGroupIds(IUser $user): array` (takes an `IUser`, not a uid, in 30–33). `IConfig::getAppValue($app, $key, $default = '')`, `setAppValue`, `getUserValue($uid, $app, $key, $default = '')`. `IURLGenerator::getAbsoluteURL(string $url)`, `imagePath($app, $file)`. `IUser::getUID`, `getDisplayName`, `isEnabled` (no `getTimezone` on `IUser`). |
| Base middleware class | In NC 32 `OCP\AppFramework\Middleware` methods are **not abstract**: `beforeController(Controller $controller, string $methodName)`, `afterException(Controller, string, Exception)`, `afterController(Controller, string, Response)`, `beforeOutput(…)`. Overrides may widen parameter types and add return types. |
| Entities / mappers | `Entity::fromRow()` casts through `setter()` by registered type (`integer`, `boolean`, `datetime` → `new \DateTime($value)`, …). `QBMapper::findEntity()`/`findEntities()` are **protected**; `$this->db` is protected. Column names in snake_case map to camelCase properties automatically. |
| Migrations | `OCP\Migration\SimpleMigrationStep::changeSchema(IOutput $output, Closure $schemaClosure, array $options)`; `OCP\DB\ISchemaWrapper` (`hasTable`, `createTable`), `OCP\DB\Types::*` (`BIGINT`, `INTEGER`, `STRING`, `TEXT`, `BOOLEAN`, …); table methods `addColumn($name, $type, $options)`, `setPrimaryKey`, `addUniqueIndex`. File and class name pattern `Version<6-digit version>Date<YYYYMMDDHHMMSS>`, e.g. `Version000100Date20261219000000`. |
| PHP | NC 30 requires PHP ≥ 8.1. `declare(strict_types=1)` is used by the framework, so do not pass values of the wrong scalar type into typed framework methods. |

## 7. Facts from the Bale Bot API that matter here

From the pre-existing `docs/Bale-Api.md` (English translation of the official Bale docs):

| Fact | Relevance |
| --- | --- |
| Base URL `https://tapi.bale.ai/bot<token>/`; file download `…/file/bot<token>/…` | Bot side only; the module never talks to Bale |
| Updates via **`getUpdates`** (long polling; `offset`, `limit` 1–100, `timeout`) **or** `setWebhook` — never both | `setWebhook` has **only a `url` parameter** (HTTPS, ports 443 or 88) — there is no secret-token parameter, so a webhook endpoint cannot verify that a call really comes from Bale. **Recommendation: long polling.** |
| An `Update` carries at most one payload: `message`, `edited_message`, `callback_query`, `pre_checkout_query` | |
| `Message.from.id` / `CallbackQuery.from.id` = user id (64-bit); `chat.id` = chat id (negative for groups); `chat.type` is `private`, `group` or `channel` | `X-Bale-User-Id` must be `from.id`, and only for private chats |
| `InlineKeyboardButton.callback_data` is **1–64 bytes** | The bot can only encode action + card id (`v321`, `d321`, `n321`) |
| After every inline button press the bot must call `answerCallbackQuery` (callback ids starting with `1` = old client without support) | |
| `sendMessage`/`editMessageText` text: 1–**4096 UTF-16 code units** | Truncate card descriptions; emojis count 2 |
| Bale Markdown: `* bold *` and `_ italic _` need spaces; links `[label](url)` | Escape user content from Deck |
| `editMessageText`, `editMessageReplyMarkup`, `deleteMessage` (48 h limit) | Update the card message after a button press |
| Updates are kept 24 h / last 2000 | Fine for polling |

## 8. Conventions taken from the sample apps

| Source | What was adopted |
| --- | --- |
| `docs/NextCloudModuleSamples/bookmarks` | Public REST routes with `@PublicPage`/`@NoCSRFRequired`/`@BruteForceProtection`, token check, 401 JSON with `->throttle()`; `ExceptionMiddleware` converting exceptions to JSON; `AdminController` with JSON responses |
| `docs/NextCloudModuleSamples/jalali_calendar` | `'ocs'` array in `routes.php` + `OCSController` + `DataResponse` for admin config; admin-only by **omitting** `#[NoAdminRequired]`; `ISettings` + `IIconSection` pair; `TemplateResponse(…, RENDER_AS_BLANK)`; migration with `hasTable()` guard; entity with typed properties; `QBMapper` |
| `docs/NextCloudModuleSamples/shiftsnext` | `Application extends App implements IBootstrap` with `register()`/`boot()`; `$context->registerMiddleware()`; calling another app's class directly |
| `bookmarks` → Circles | Guard with `IAppManager::isEnabledForUser('circles')`, then `Server::get('OCA\Circles\…')` by class name |
| `docs/NextCloudDeckApiSamples/exiryab_reserve` (the owner's own app) | Targets `<nextcloud min-version="30" max-version="32"/>`, AGPL, custom `<namespace>`, `script()`/`style()` helpers, app folder copied into Nextcloud without a build system; older style with `appinfo/app.php` |
| `docs/RobotTest/test.php` | Pattern for the **Runner**: a standalone PHP page on XAMPP that behaves like an opened Bale chat; bot replies are intercepted and rendered in the page instead of calling `tapi.bale.ai`; test data goes to a separate `data_test/` directory; a capture file records every API call |
| `docs/NextCloudDeckApiSamples/nextcloud-api-client`, `ncdeckr`, `nextcloud-deck-api.gem` | Only used to learn Deck's HTTP paths; they authenticate with username + app password, which our design avoids |

## 9. Design in one page

Full detail in `01-overview.md` (decisions D1–D11) and `02-bot-api.md`. Orientation only:

| Piece | Decision |
| --- | --- |
| App | id `deckbot`, namespace `OCA\Deckbot`, no build system, NC 30–33 |
| Bot API | plain routes under `/index.php/apps/deckbot/api/v1`: `GET /ping`, `GET /me`, `GET /cards`, `GET /cards/{id}`, `POST /cards/{id}/done`, `POST /cards/{id}/not-done`, `POST /cards/{id}/reopen` |
| Admin API | OCS routes under `/ocs/v2.php/apps/deckbot/api/v1/admin`: `GET/PUT /settings`, `GET/POST /tokens`, `DELETE /tokens/{id}` |
| Auth | `Authorization: Bearer <bot token>` (40 alnum chars, stored as SHA-256, shown once) + `X-Bale-User-Id` (2–15 digits) |
| Acting identity | `IUserSession::setUser($matchedUser)` in `BotAuthMiddleware::beforeController()`; Deck services resolved lazily afterwards through `DeckBridge` |
| Done | Deck's native done state (`CardService::done()`), card stays in its list |
| Not done | Comment in the staff member's name (+ optional label, + optional clearing of done) |
| My cards | assigned directly or via group, on boards the user can see, not archived/deleted |
| Tables | `deckbot_tokens`, `deckbot_identities` (Phase 3), `deckbot_actions` (Phase 3 audit log) |
| Errors | `{ "error": { "code", "message", "details" } }`; unreadable card = `404 card_not_found`; `403 edit_not_allowed` only when writing |
| Phases | 1a module → 1b Runner test → 2 bot documentation + bot → 3 hardening (approval of Bale IDs, audit log, Telegram) |

## 10. Notes that are NOT yet in a document

These are the raw notes for the two missing documents. They were thought through but not written down anywhere else — **use them to write `06-security.md` and `07-deployment-and-testing.md`.**

### 10.1 Security notes (→ `06-security.md`)

**Credentials model**

- The bot token is a shared secret: 40 alphanumeric characters from `ISecureRandom` (≈ 238 bits), so a plain SHA-256 is a safe way to store it (offline brute force is infeasible, unlike with a password). Only the hash is in `deckbot_tokens.token_hash` (unique index); `token_hint` keeps the last 4 characters for the admin list. The secret is returned exactly once by `POST …/admin/tokens` and never logged.
- Whoever holds the token can act as **any linked Bale id**. The token is therefore the master key: keep it in the bot's configuration outside any repository, never in a URL or query string (reverse proxies log URLs), rotate on suspicion (create a second token → switch the bot → revoke the old one; no downtime because tokens are independent), optionally give it an expiry (`expires_at`).
- Transport: HTTPS only (Bale webhooks also require HTTPS; the Nextcloud server must have a valid certificate for the bot/Runner to call it).

**Attack: guessing the token**

- Every request with a missing header → `401 missing_token`; unknown/revoked → `401 invalid_token`; expired → `401 token_expired`.
- Each failure calls `IThrottler::registerAttempt('deckbot_token', $ip)`; the controller methods carry `#[BruteForceProtection(action: 'deckbot_token')]` so Nextcloud inserts growing delays for that IP and finally answers 429.
- `#[AnonRateLimit(limit: 120, period: 60)]` on every bot route: 120 requests per minute per client IP (the bot's IP). With 238-bit secrets guessing is hopeless anyway; the limits mainly protect the database.
- Do **not** switch to HTTP Basic auth: `lib/base.php` → `handleLogin()` → `tryBasicAuthLogin()` would treat the credentials as a real login (failed-login records, throttling).

**Attack: pretending to be somebody else (identity)**

- The Bale id is trusted because it comes from Bale. That is only true if the bot receives its updates over an authenticated channel: `getUpdates` long polling (TLS to `tapi.bale.ai`) is fine; **a webhook is not protected** — `setWebhook` has no secret-token parameter, so anyone who learns the URL can post forged updates with any `from.id`. If a webhook is ever used: secret unguessable path and/or IP allow-list, plus rejecting non-`private` chats.
- The profile field is edited by the users themselves: a user can enter a colleague's Bale id and would then see and report that colleague's tasks from their own Bale. Impact is limited to "wrong person reports wrong tasks", because the module always acts **as the matched account** and Deck permissions still apply. Mitigations: A trust the field (version 1 default), B approve-once via `deckbot_identities` (recommended for production, Phase 3), C manual mapping only.
- Duplicates: `IAccountManager::searchUsers()` hides them; the module reads `accounts_data` itself and answers `403 identity_ambiguous`; the involved account ids go to `nextcloud.log` only, never to the caller.
- Disabled or deleted accounts never resolve (`403 user_unavailable` / `identity_not_linked`).
- The bot must send `from.id`, never `chat.id`, and must ignore groups/channels (`chat.type !== 'private'`).

**Acting as another account (impersonation) — side effects**

- `IUserSession::setUser()` writes `user_id` into the PHP session of the request, so the response sets a session cookie. That cookie cannot be misused: on a later request without the Bearer header, `OC\User\Session::getUser()` → `validateSession()` → `validateToken(sessionId, checkOwner: true)` fails (the session id is not a registered login token) and Nextcloud logs the session out — verified in source for NC 30–33 (§6). On top of that the module empties the session at the end of every request (`afterController()` / `afterException()`). A PHP fatal error in the middle of a request skips both hooks, but even then the session stays unusable because of `validateSession()`. Bots and the Runner should nevertheless not use a cookie jar, and the cookie replay test (row 23 of the smoke matrix) proves it on the real server.
- The module clears the impersonation in `afterController()`/`afterException()`, and only if it impersonated in this request (`BotAuthService::$impersonated`), so an administrator who opens the API URL in a logged-in browser tab is **not** logged out.
- Hooks: `setUser()` triggers no login hooks; Deck activities/notifications created during the request are attributed to the staff member (desired).

**Authorization (what the app can reach)**

- Every read and write goes through Deck's own services as the staff member: a card the person cannot read is `404 card_not_found` (same as nonexistent → no existence leak); `done`/`reopen`/label need edit permission (`403 edit_not_allowed`, predictable through `canEdit`); a comment needs read permission only.
- The module never writes to Deck tables directly; the single own SQL is read-only and limited to boards from `BoardMapper::findAllForUser()`.

**Information disclosure / privacy**

- Error messages contain the card id at most; `identity_*` codes reveal whether an id is linked (acceptable).
- The Bale id is shown on the user's profile page unless the user sets the field's visibility to private → recommend it in the user instructions (03 §3). The id alone is harmless without the bot token.
- Audit trail: Deck's activity log records done/not-done comments in the user's name; an explicit log of bot actions (`deckbot_actions`, Phase 3) adds who/when/from which token.
- Admin endpoints: session + administrator + `OCS-APIRequest` header (CSRF-safe). The admin page renders everything with `textContent` (no `innerHTML`), so token names cannot inject script.

**Input handling**

- `X-Bale-User-Id`: trimmed, leading `@` removed, must be 2–15 digits.
- `note` on not-done: ≤ 1000 characters, control characters removed (tabs/newlines kept), stored as Markdown comment → the bot should escape what it forwards from users if the bot ever forwards free text.
- Card titles/descriptions are user content from Deck: the bot must escape Bale Markdown and truncate to 4096 UTF-16 units.

**Dependency risk (internal APIs)**

- Deck's PHP services and one Deck SQL are internal, not a supported API. After every Deck upgrade run the smoke tests (07) — `GET /ping` reports `deckVersion`. `info.xml` caps at NC 33; raise deliberately after re-testing.
- Nextcloud platform APIs used are public (`OCP\…`) and existed unchanged in 30–33.

**Operational**

- No secrets in the repository. `.gitignore` already covers `docs/DeckBotModule/research/*/` and `.build/`; when the Runner gets a config with the real token, add that file too.
- Go-live checklist (to be written as a checklist in 06): HTTPS; Deck enabled for the staff group; staff have edit rights on their boards; every staff member linked and has set the field to private; trust mode decided (A/B/C); token stored outside the repo; webhook vs polling decided; smoke tests green; log level checked (`nextcloud.log` entries with `app = deckbot`); backup of the database before enabling.

### 10.2 Deployment, testing and Runner notes (→ `07-deployment-and-testing.md`)

**Pre-checks on the server**

- `occ status` → Nextcloud version (must be 30–33; Deck version must match: 1.14 / 1.15 / 1.16 / 1.17).
- `occ app:list` → `deck` enabled; check whether it is enabled for all users or only for some groups (the staff group must be included).
- PHP ≥ 8.1 on the web server; HTTPS working; the server reachable from the bot/Runner machine.

**Install**

1. Extract the app: `php tools/extract_reference.php F:\NextCloud-Deck-Api\deckbot 04-module-implementation.md 05-admin-settings-page.md` (run inside `docs\DeckBotModule`; ignore the `tools\extract_reference.php` file that lands in the output — it is not part of the app).
2. Copy the `deckbot` folder to `apps/deckbot/` of the Nextcloud installation (or the `apps-external` path when configured), owned/readable by the web server user.
3. `occ app:enable deckbot` → runs the migration and creates the three tables. Verify with `occ migrations:migrate deckbot` (reports "nothing to execute") and a look at the database (`deckbot_tokens`, `deckbot_identities`, `deckbot_actions`). *Command names to be confirmed on the server.*
4. Open Settings → Administration → Deck Bot API: the page must render without the warning "Deck app is not enabled".
5. Uninstall: `occ app:disable deckbot`, `occ app:uninstall deckbot`. *Confirm whether custom tables are dropped; if not, drop them manually.*

**Test data**

- Users: `manager` (owns the board), `staff1` (linked test user, edit rights), `staff2` (read-only share, for the `edit_not_allowed` case), optionally `staff3` with the **same** Bale id as `staff1` (for `identity_ambiguous`).
- Board "Bot test" owned by `manager`, shared with `staff1` (Can edit) and `staff2` (read only); lists "To do", "Doing", "Done"; cards: one assigned to `staff1` directly, one assigned via a group, one done, one archived, one without assignee, one with due date in the past, one on a board not shared with `staff1`.
- `staff1` sets X (formerly Twitter) = the test Bale id (digits only).
- Create a bot token in the admin page; keep it in a shell variable for the tests.

**`curl` smoke test matrix** (Git Bash / Linux; see `02-bot-api.md` §6 for the commands)

| # | Call | Expected |
| --- | --- | --- |
| 1 | `GET /ping` without token | `401` + `missing_token` |
| 2 | `GET /ping` with wrong token | `401` + `invalid_token` |
| 3 | `GET /ping` with token | `200`, versions, `deckEnabled: true` |
| 4 | `GET /me` without `X-Bale-User-Id` | `400` + `missing_bale_user_id` |
| 5 | `GET /me` with `abc12` | `400` + `invalid_bale_user_id` |
| 6 | `GET /me` with unknown id | `403` + `identity_not_linked` |
| 7 | `GET /me` with the linked id | `200`, `user.uid = staff1`, `source: profile` |
| 8 | `GET /cards?status=open` | exactly the two open assigned cards, due-date card first, correct `dueState` |
| 9 | `GET /cards?status=done` / `all` / `limit=1&offset=0` | done card / all assigned cards / paging with correct `total` |
| 10 | `GET /cards?status=foo` | `400` + `invalid_request` |
| 11 | `GET /cards/{id}` of an assigned card | full card with description, labels, assignedUsers, comments |
| 12 | `GET /cards/{id}` of a card on the unshared board (or a nonexistent id) | `404` + `card_not_found` |
| 13 | `POST /cards/{id}/done` | `200`, `changed: true`, `status: done`; Deck UI shows it done; activity entry for `staff1` |
| 14 | `POST /cards/{id}/done` again | `200`, `changed: false` |
| 15 | `POST /cards/{id}/reopen` twice | `changed: true`, then `changed: false` |
| 16 | `POST /cards/{id}/not-done` with a note | comment authored by `staff1`, `label: null` (default) |
| 17 | Configure label `Not done` in the admin page, repeat 16 | label created (manager/owner case) or skipped (`label: null`, log line) for users without manage rights; second call does not duplicate the label |
| 18 | `POST /cards/{id}/done` as `staff2` (read-only) | `403` + `edit_not_allowed`; `not-done` still adds the comment |
| 19 | `POST …/done` on the archived card | `409` + `card_archived` |
| 20 | Disable `staff1`, call `/me` | `403` + `user_unavailable` |
| 21 | Disable Deck, call `/cards` | `503` + `deck_unavailable` |
| 22 | Admin: create token with empty name / revoke twice | readable error / second revoke is harmless |
| 23 | Cookie replay: `curl -c jar … /me`, then `curl -b jar … /me` **without** the Bearer header | `401` + `missing_token` — the stored cookie does not log in |

Also watch `nextcloud.log` (filter `app: deckbot`) for warnings during the run. After a Deck upgrade, repeat 3, 8, 11, 13, 16.

**Troubleshooting table** (symptom → cause → fix)

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| HTML "404 Not found" page instead of JSON | App not enabled; route names not mapped to the controller class; route cache | `occ app:enable deckbot`; check route names (`bot_api#…`) against class names; re-login |
| JSON `Internal Server Error` | PHP exception | `nextcloud.log` (filter `app: deckbot`); the trace names file and line |
| `Could not resolve OCA\Deck\…` in the log | Deck missing/disabled for that user | `occ app:enable deck`, check group restriction |
| `401 invalid_token` with a freshly created token | Whitespace/newline in the variable, `Bearer ` prefix missing, token revoked | Copy again; check the header with `curl -v`; create a new token |
| `403 identity_not_linked` for a user who "entered the id" | Value differs (`@` removed by Nextcloud, spaces, username instead of digits), user disabled, or field not saved | Check the value in Settings → Personal info; `SELECT * FROM oc_accounts_data WHERE uid = '…' AND name = 'twitter'` |
| Admin page stays empty | JavaScript not loaded | Browser console; check that `js/deckbot-admin.js` exists in the app folder and is served (`Util::addScript` path) |
| Admin call answers `412`/`401` OCS error | `OCS-APIRequest` header missing, or not an admin | Header is sent by the page itself; check admin rights |
| Requests redirect to the login page / `StrictCookieMissing` | `#[PublicPage]`/`#[NoCSRFRequired]` missing on the route | Add both attributes |
| Everything worked, then broke after a Deck update | Deck internal API changed | Re-run the smoke tests; adjust `TaskService`/`DeckBridge` |
| DB error "table … not found" on first call | Migration not run | `occ migrations:migrate deckbot` |

**Runner plan** (the local bot test page; folder `F:\NextCloud-Deck-Api\Runner\` exists and is empty)

- Purpose: exercise the **real** module API before the bot exists, exactly like a Bale user would.
- Pattern: `docs/RobotTest/test.php` — one standalone PHP page on XAMPP (e.g. `http://localhost/NextCloud-Deck-Api/Runner/`), no framework, no network calls to `tapi.bale.ai`.
- Configuration `Runner/config.php`: `NEXTCLOUD_BASE_URL`, `BOT_TOKEN`, `TEST_BALE_ID` → **must be added to `.gitignore`** before any real token goes in (ship a `config.example.php`).
- Behaviour:
  1. Text box + buttons "my tasks", "done list", "me", "ping" → the page calls the API with cURL (`X-Bale-User-Id: TEST_BALE_ID`, `Authorization: Bearer …`).
  2. The answer is rendered as a chat bubble with **inline buttons** (card buttons `v<id>`, then `Done` `d<id>` / `Not done` `n<id>` / `Back`), using the same `callback_data` strings the real bot will use — so the callback handling logic can be copied into the bot later.
  3. Card view shows title, board/list, due state, description, comments; the two buttons call `POST …/done` and `POST …/not-done` (optional note field).
  4. A collapsible "raw traffic" panel shows the last request and response (method, URL, headers without the token, status, body) for debugging; a "copy as curl" button.
  5. Error simulation switches: no token, wrong token, unknown Bale id, invalid id, other user's card id — to walk through the whole error table.
  6. No state on disk is required; a page reload starts a new "chat". (If a capture file is written, put it in `Runner/data_test/` and git-ignore it.)
- Acceptance criteria: all 23 rows of the smoke matrix can be reproduced from the page (row 23 with a cookie jar in the cURL options); every error shows the `error.code`; the list → detail → done / not-done round trip works and is visible in the Deck web UI.

## 11. Environment and tooling

| Item | Value |
| --- | --- |
| Workspace | `F:\NextCloud-Deck-Api` — **not a git repository yet** (`.gitignore` exists; `git init` not run) |
| PHP CLI | `C:\xampp\php\php.exe` (PHP 8.2.35), **not on PATH** → call it with the full path from Git Bash |
| Node | v12.22.12 on PATH; `node --check` works |
| One-command check | `cd "F:/NextCloud-Deck-Api/docs/DeckBotModule" && /c/xampp/php/php.exe tools/run_checks.php` → currently **ALL CHECKS PASSED** (extract 27 files · 22 PHP files pass `php -l` · JS syntax · `info.xml` valid against the app schema · 58 imports exist in NC 30/32/33 + Deck 1.14/1.16/1.17). Output goes to `F:\NextCloud-Deck-Api\.build\deckbot-check` (git-ignored, safe to delete). |
| Re-check after editing 04/05 | always run `tools/run_checks.php`; the docs are the single source of truth, the extracted files are disposable |
| Git Bash quirks met in this session | (1) Windows PHP needs `C:/…` style paths for files it opens itself when arguments are built in bash; relative paths from the cwd work. (2) A heredoc passed through the Bash tool was mangled once (a PHP regex containing `#{` and backticks) → create script files with the file-writing tool, not with heredocs. (3) `grep` is `ugrep`: prefer `-F` for fixed strings. |
| Network | `raw.githubusercontent.com`, `api.github.com` and `apps.nextcloud.com` were reachable; unauthenticated GitHub API limit is 60 requests/hour (the tree listings are already saved in `research/`). |
| Temp folders used | `C:\Users\DrSinaShiri\AppData\Local\Temp\ncdeck-research\` and `…\deckbot-lint\` — everything needed was copied into `docs/DeckBotModule/`; the temp folders can be deleted. |

## 12. Assumptions still to verify on the server

None of these blocks writing the docs; all of them are validated by document 07's smoke tests.

| # | Assumption | How to verify |
| --- | --- | --- |
| A1 | The server runs Nextcloud 30–33 with the matching Deck version | `occ status`, `occ app:list` (owner question Q1) |
| A2 | `'bot_api#ping'` resolves to `BotApiController` | Step 1 of the build order: `/ping` returns JSON |
| A3 | `Util::addScript('deckbot', 'deckbot-admin')` loads a plain `js/deckbot-admin.js` without a build step (the owner's `exiryab_reserve` used the `script()` helper the same way; the sample apps ship built bundles) | Admin page step of the build order; browser network tab |
| A4 | `IURLGenerator::getAbsoluteURL('/ocs/v2.php/apps/…')` produces the right URL also when Nextcloud runs in a sub-directory | Open the admin page; compare with the URL the page calls |
| A5 | A session cookie returned by a bot API response does not log a client in when replayed (verified in source for NC 30–33: `validateSession()` requires a registered login token) | Empirical check on the server, smoke test row 23: call `/me` once with `curl -c jar`, then again with `-b jar` but without the Bearer header → must be `401 missing_token` |
| A6 | Administrators cannot edit another user's profile field in the web UI | Try it on the server |
| A7 | `occ migrations:migrate deckbot` exists; `occ app:uninstall` does not drop the app tables | Try on a test instance |
| A8 | Bale user ids are ≤ 15 digits | Check real ids via `getUpdates` |
| A9 | Deck's `CardService::enrichCards()` never throws for accessible boards (it calls `BoardService::find()` per card) | `/cards` smoke test with several boards |
| A10 | `CardService::getRedirectUrlForCard()` returns a URL that opens the card in the browser | Smoke row 11 |
| A11 | `IUserSession::setUser()` sends no "new login" notification to the staff member | Smoke row 13 (ask the test user) |
| A12 | Deleting a linked account leads to a `403` (`identity_not_linked` or `user_unavailable`) | Optional smoke row 27 |

A6–A12 were added in the second session; all twelve are listed with their test in `07-deployment-and-testing.md` §7.

## 16. Changes of the second session (consistency review)

| Finding | Fix |
| --- | --- |
| `POST …/not-done` returned Deck's raw comment (`creationDateTime`, `mentions`, …) while 02 promises `createdAt` | `TaskService::serializeComment()` — one shape for the `comment` of not-done and the `comments` list (04) |
| An exception that is not a `BotApiException` was re-thrown → HTML/`Internal Server Error`, although 02 promises `500 internal_error` JSON | `BotAuthMiddleware::afterException()` catches `Throwable` on bot routes: ends the impersonation, logs with `app = deckbot`, answers `500 internal_error` with `details.requestId` (04, 02, 06) |
| `guard()` mapped every Deck message containing "archived" to `board_archived`, also "This card is archived." | distinguishes `card is archived` → `card_archived` from `board is archived` → `board_archived` (04, 02) |
| 02 listed the not-done steps as comment → clear done → label; the code runs clear done → comment → label | 02 corrected and states that the steps are not a transaction |
| 01 said the approval flow is "Phase 2"; everywhere else Phase 3 | 01 corrected |
| 03 stated as a fact that administrators cannot edit another user's profile field (it is assumption A6) | 03 corrected |
| Anchor `#2-facts-about-the-profile-field-verified-in-nextcloud-30-33-source` in 04 does not resolve (the heading contains an en dash) | link without anchor |
| `Runner/config.php` had to be git-ignored "later" | added to `.gitignore` together with `Runner/data_test/` before the Runner exists |
| Checks covered only code | `tools/check_links.php` added to `run_checks.php`: links, anchors, the 17 error codes of 02 against 04, the 7 endpoints of 02 against `routes.php` |

Checked and found consistent (no change needed): the 17 card fields of 02 against `serializeCard()`; the default comment template in 02, 04 and 05; the 5 admin routes against `AdminApiController`; the resolution algorithm of 03 against `IdentityService`; `info.xml` version against the `/ping` example.

Still open, to be confirmed by the smoke tests: comment order in `GET /cards/{id}` (02 says newest first; Deck's `ICommentsManager::getForObject()` default order was not read), `IRequest::getRequestId()` exists in all versions (it is used by the new error handler; `IRequest.php` is not in `research/`).

## 13. Open questions for the owner

Unchanged from `01-overview.md` §10 — ask them before or during the coding plan:

| # | Question | Default used until answered |
| --- | --- | --- |
| Q1 | Which Nextcloud and Deck versions run on the target server? | Range 30–33 |
| Q2 | Is it OK that "Done" keeps the card in its list and only marks it as done? | Yes |
| Q3 | "Not done": comment only, or comment plus label? Which language for the text? | Comment, label switched off; English text with placeholders |
| Q4 | Do staff members have edit permission on the boards with their tasks? | Yes |
| Q5 | Should read-only users be able to mark their own card done (app acting as board owner)? | No |
| Q6 | Is it acceptable that users can edit their own "X" field (could type a colleague's Bale id)? | Yes for the test phase; approval flow in Phase 3 |
| Q7 | Will the bot use long polling or a webhook? | Polling |
| Q8 | Is `deckbot` the right app name? | `deckbot` |

Additional questions that came up during the work:

| # | Question |
| --- | --- |
| Q9 | Where will the module's source code live in this repository (e.g. `F:\NextCloud-Deck-Api\deckbot\`) and how is it deployed to the server (manual copy, git pull, archive)? Is there SSH/`occ` access from this machine, or does the owner run commands? |
| Q10 | Which language/stack for the bot and the Runner — PHP on XAMPP like `docs/RobotTest/test.php` (assumed), or something else? |
| Q11 | Should cards assigned through a **circle** count as "mine" (needs extra work), and should cards without assignee on the user's own boards be included? |

## 14. Next steps

| Step | What | Done when |
| --- | --- | --- |
| 1 | Run `tools/run_checks.php` to confirm the reference code in 04/05 is still consistent | "ALL CHECKS PASSED" |
| 2 | Write `06-security.md` and `07-deployment-and-testing.md` from §10, in the style of 01–05 (English, tables, verified facts separated from assumptions) | both files exist; `README.md` index updated (rows for 06 and 07 no longer "pending") |
| 3 | Consistency review of all documents: every endpoint in `02` exists in `routes.php` and `BotApiController`; every error code in `02` is thrown somewhere; card fields in `02` match `TaskService::serializeCard()`; default comment text identical in `02`, `04` (`SettingsService`) and `05`; relative links and anchors resolve (e.g. `03-identity-mapping.md#6-which-cards-count-as-mine`, `02-bot-api.md#5-errors`); `README.md` table matches the files | findings fixed, re-run step 1 |
| 4 | Present the coding plan to the owner and **wait for confirmation**: milestones from `04` §19 (1 skeleton + ping → 2 token auth → 3 identity → 4 list/detail → 5 done/not-done/reopen → 6 admin page → 7 Runner), what is tested after each milestone on the server, what is needed from the owner (Q1, Q9, Q10: versions, access, test user, test Bale id, a token) | owner says go |
| 5 | Coding: extract the app to the agreed source folder, install on the server, work through the milestones with the owner, fix what the server reveals (expect small changes — the code has never run) | smoke matrix green |
| 6 | Runner page in `F:\NextCloud-Deck-Api\Runner\` (plan in §10.2); `config.php` git-ignored | Runner acceptance criteria met |
| 7 | Finalize the API contract from the Runner results; then write the complete bot documentation (Bale bot: polling loop, commands, keyboards, Persian texts, error mapping) — the owner develops the bot from it | owner has the bot document |

Things to keep in mind for the coding phase:

- Keep the documentation as the single source of truth while there is no real code folder; once the real `deckbot/` folder exists, decide which one is authoritative and remove the duplication (extract → copy) to avoid drift.
- Never inject a Deck class into a constructor of the app; never inject `$userId` into `BotApiController` (reasons in 04 §3).
- Every new `OCP\…` import should pass `tools/check_imports.php` (it caught two wrong namespaces).

## 15. Prompt for the new session

Copy everything inside the block and send it as the first message:

```text
Read these two files first, completely, before doing anything else:
1) F:\NextCloud-Deck-Api\docs\DeckBotModule\HANDOFF.md
2) F:\NextCloud-Deck-Api\docs\DeckBotModule\README.md
Then read 01-overview.md, 02-bot-api.md, 03-identity-mapping.md, 04-module-implementation.md and 05-admin-settings-page.md in the same folder.

Context: this project builds "deckbot", a small Nextcloud app with a token-protected JSON API on top of the Deck app, so that a Bale bot can list a person's Deck cards and let them report a card as done or not done. A previous session finished the research and wrote documents 00-05 (including reference PHP code inside 04 and 05). Documents 06-security.md and 07-deployment-and-testing.md are NOT written yet, no consistency review was done, and no code has ever run on a server.

Do the following, in this order, and report after each step before continuing:
1. Run  cd "F:/NextCloud-Deck-Api/docs/DeckBotModule" && /c/xampp/php/php.exe tools/run_checks.php  and confirm that all checks pass.
2. Write 06-security.md and 07-deployment-and-testing.md from the notes in HANDOFF.md section 10, in the same style as documents 01-05 (English, tables, verified facts clearly separated from assumptions), and update the table in README.md.
3. Do the consistency review described in HANDOFF.md section 14 step 3 and fix what you find.
4. Then propose the coding plan for the module (milestones, what we test on the server after each milestone, and what you need from me: server versions, server access, a test user, a test Bale ID, answers to the open questions) and WAIT for my confirmation before writing any app code.

Rules: answer in English even when I write Persian; keep all documentation and code comments in English; keep every file inside F:\NextCloud-Deck-Api (never only in system or temp folders); do not modify or delete the sample folders docs\NextCloudDeckApiSamples and docs\NextCloudModuleSamples; never put real tokens or passwords into files in the repository.
```
