# HANDOFF — `deckbot`: Nextcloud Deck ↔ Bale bot

> **For the next working session (AI or human). Read this file first, then the documents it points to.**
> Written 2026-12-19 at the end of the first session, updated in the second session (same day): documents 00–07 now exist and were reviewed for consistency. §10 is kept as the source of 06 and 07; §16 lists what the second session changed.
>
> **Sixth session, 2026-12-20 — read §19 first, then §14 and §15.** A3 and A4 proven by the owner (the admin page renders fully); A10 still open (not tried). The bot was planned with the owner (**webhook on another machine, Persian texts, a note prompt before "Not done", the list refreshed after done**) and **document 08 is written**, with reference PHP code that was run against a mock of the API and a stand-in for Bale (50 + 21 checks). Next: the owner corrects the texts, then the bot is implemented from 08 (§14 steps 7a and 8); §15 has the prompt.
>
> **Fifth session, 2026-12-20 — read §18.6 after §19 (then the rest of §18 and §17).** Smoke matrix finished as far as one account and the live workspace allow (rows 1–17 owner case, 19, 22, 23 pass; 18, 20, 21, 24–27 not run), no new app defect, **Runner built and walked** (`Runner/index.php`). Next: the bot document (§14 step 7); §15 has the prompt.
>
> **Fourth session, 2026-12-20.** Bot token created, Bale ID linked, test board seeded, smoke rows 1–16, 19 and 22 done; four app defects found and fixed in `deckbot/` (one fix not yet deployed). Stopped by the owner in the middle of step 5 of the plan; §15 has the prompt to continue.
>
> **Third session, 2026-12-20.** The app now exists as real code in `deckbot/`, the project folder is a git repository pushed to GitHub, and the app is **installed and enabled on the owner's server** (Nextcloud 32.0.4, Deck 1.16.3): `/ping` answers as designed and the three tables exist. **Not done yet:** bot token, linking the Bale ID, test board, smoke matrix, Runner. §15 has the prompt for the next session.

## 0. TL;DR

| Question | Answer |
| --- | --- |
| What is being built? | A small Nextcloud app `deckbot` that exposes a token-protected JSON API on top of the **Deck** app, so that a **Bale** bot can show a person their cards and let them report **done / not done**. The bot is a separate PHP program, built later. |
| How does the bot know who it talks to? | It sends `X-Bale-User-Id` (Bale user id). The app finds the Nextcloud account whose profile field **"X (formerly Twitter)"** contains that number and acts as that account for the request. |
| Where is the design? | `docs/DeckBotModule/01-overview.md` … `07-deployment-and-testing.md`; API contract in `02-bot-api.md`; the bot itself (the program on the Bale side) in `08-bale-bot.md`. |
| Is the code there? | Yes: **`deckbot/` at the repository root is the app** (26 files, extracted from documents 04 and 05; since 2026-12-20 this folder is the source of truth). It is installed and enabled on the owner's server and passed the smoke matrix as far as one account allows (§18). |
| What is left? | The bot. Its document exists (`08-bale-bot.md`); the owner corrects the Persian texts, then the bot is implemented from the reference code of 08 (folder `bot/`) and tested — first in the Runner, then with Bale (§14). Open on the server: A10 ("Open in Deck" was not tried yet). |
| Where is the bot described? | `docs/DeckBotModule/08-bale-bot.md` — the owner's decisions, webhook and polling, identity rules, the handler, note prompt and double-tap protection, Persian texts, configuration, deployment, test plan, and the reference PHP code. |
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
| Use the sample projects in `C:\xampp\htdocs\NextCloud-Deck-Api\docs` as patterns for structure and ideas. | chat |
| Git-ignore `docs/NextCloudDeckApiSamples` and `docs/NextCloudModuleSamples`. | chat — done in `C:\xampp\htdocs\NextCloud-Deck-Api\.gitignore` |
| Keep everything the work needs **inside the project folder** (e.g. `docs`), never only in system/temp folders. | chat (last message) |
| Before writing any app code, finish docs and plan with the owner. | chat ("first step: the docs for creating the module") |

## 3. State of work

| # | Item | State |
| --- | --- | --- |
| 1 | Read existing material: `docs/Bale-Api.md`, `docs/RobotTest/test.php`, the six Deck-API sample projects, the three Nextcloud app samples (`bookmarks`, `jalali_calendar`, `shiftsnext`), the owner's own `exiryab_reserve` app | done |
| 2 | Verify Deck internals in source (Deck 1.14, 1.15, 1.16, 1.17) | done — see §5 |
| 3 | Verify Nextcloud platform facts in source (NC 30, 31, 32, 33) | done — see §6 |
| 4 | `.gitignore` for the two sample folders (later extended with `docs/DeckBotModule/research/*/` and `.build/`, and in the sixth session with `bot/config.php`, `bot/state/`, `bot/logs/`) | done (folder is **not a git repository yet**; file takes effect after `git init`; `git init` was not run because it was not asked) |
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
| 15 | Coding plan for the module, agreed with the owner | done 2026-12-20 — the owner accepted all defaults and provided the server, his Bale ID and his Nextcloud account |
| 16 | Real app folder `deckbot/` | done 2026-12-20 — extracted from 04/05; `info.xml` now names the author and the GitHub repository; passes `php -l`, JS syntax, XSD and import checks |
| 17 | Git repository → GitHub `sshnevis/NextCloud-Deck-Api` (branch `main`, **public**) | done 2026-12-20 — `.secrets/` is git-ignored; a local pre-commit hook refuses secrets |
| 18 | Install on the owner's server (Nextcloud All-in-One) | done 2026-12-20 with `deploy/deploy.sh` — app enabled, three tables created, `/ping` = `401 missing_token` (smoke rows 1–2) |
| 19 | Bot token, Bale ID link, test board | done 2026-12-20 (fourth session) — §18 |
| 20 | Smoke matrix (document 07) on the server | **done as far as possible** (fifth session) — rows 1–17 (17: owner case), 19, 22, 23 pass; 18, 20, 21, 24–27 and the `staff1` half of 17 **not run** (second account / live workspace) — §18.2, §18.6 |
| 21 | Runner page | **done** (fifth session) — `Runner/index.php`, `BotLogic.php`, `DeckBotClient.php`; walked with `deploy/smoke/runner-walk.php` — §18.6 |
| 22 | Owner's browser checks (A3, A4, A10) | **partly** (sixth session) — A3 and A4 **proven** (the admin page renders fully); A10 **open** (not tried) — §18.7, §12 |
| 23 | Bot planning with the owner | done 2026-12-20 (sixth session) — webhook on another machine; Persian texts proposed by the assistant; note prompt before "Not done"; list refreshed after done — §19.1 |
| 24 | `08-bale-bot.md` (the bot document) | **done** (sixth session) — its reference code was tested against a mock of the API and a stand-in for Bale (50 + 21 checks); **not** run against Bale — §19.3 |

Mistakes found and fixed by the checks (so you know what kind of errors to expect when the code runs for real):

- `info.xml` had `<dependencies>` before `<category>` → invalid against the official app schema; fixed (element order matters for validators, not for Nextcloud itself).
- Wrong namespaces: `OCP\IAppManager` → `OCP\App\IAppManager`; `OCP\ITimeFactory` → `OCP\AppFramework\Utility\ITimeFactory`.
- Logic error in a validation (`!preg_match(...) === 1`) → fixed.
- A security statement in the working notes ("a leaked session cookie is harmless because of the passphrase cookie") rested on a method (`trySessionLogin`) that does **not** exist in NC 32. It was replaced by what the code really does (`getUser()` → `validateSession()` → registered-token check), verified in NC 30–33. Lesson for the coding phase: re-read the source before trusting a remembered framework detail.

## 4. What is on disk

```
C:\xampp\htdocs\NextCloud-Deck-Api\        (moved from F:\ on 2026-12-20; git repository, remote = GitHub sshnevis/NextCloud-Deck-Api)
├── README.md                        short project readme for the repository
├── .gitignore                       secrets, sample folders, research sources, .build/, docs/RobotTest/
├── .gitattributes                   LF line endings everywhere (the app is packaged on Windows and runs on Linux)
├── .githooks\                       pre-commit hook that refuses secrets, plus its self-test; activate per clone with
│                                    git config core.hooksPath .githooks
├── .secrets\server.env              LOCAL ONLY, git-ignored: server login, installation settings, owner's account and Bale ID
├── .build\                          output of tools/run_checks.php (git-ignored); .build\doc08\ = the tested
│                                    source files of document 08 and their test harness (§19.2)
├── deckbot\                         THE APP (26 files) — source of truth since 2026-12-20
├── deploy\                          ssh.sh, sudo.sh, deploy.sh, install-remote.sh, run-remote.sh, server.env.example
│   └── smoke\server-part.sh         server-side helper for token and test data (UNTESTED, §17.5)
├── Runner\                          local bot test page: index.php, BotLogic.php, DeckBotClient.php,
│                                    config.example.php; config.php and data_test\ are git-ignored
└── docs\
    ├── Bale-Api.md                  Bale Bot API reference (pre-existing, 1451 lines)
    ├── RobotTest\test.php           pre-existing local "chat simulator" page of an earlier bot (pattern for the Runner; **not in the public repository**, §17.4)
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
        ├── 08-bale-bot.md               the Bale bot: decisions, webhook and polling, handler, note prompt, Persian texts,
        │                                reference PHP code (tested against a mock), deployment, test plan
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
| Updates via **`getUpdates`** (long polling; `offset`, `limit` 1–100, `timeout`) **or** `setWebhook` — never both | `setWebhook` has **only a `url` parameter** (HTTPS, ports 443 or 88) — there is no secret-token parameter, so a webhook endpoint cannot verify that a call really comes from Bale. **Recommendation: long polling.** **Decided by the owner on 2026-12-20: webhook** — the protections are in [08](08-bale-bot.md) §4.1, the polling loop stays as the fallback (08 §4.2). |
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

1. Extract the app: `php tools/extract_reference.php C:\xampp\htdocs\NextCloud-Deck-Api\deckbot 04-module-implementation.md 05-admin-settings-page.md` (run inside `docs\DeckBotModule`; ignore the `tools\extract_reference.php` file that lands in the output — it is not part of the app).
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

**Runner plan** (the local bot test page; folder `C:\xampp\htdocs\NextCloud-Deck-Api\Runner\` exists and is empty)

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
| Workspace | `C:\xampp\htdocs\NextCloud-Deck-Api` (moved from `F:\` on 2026-12-20) — git repository, branch `main`, remote `origin` = GitHub `sshnevis/NextCloud-Deck-Api` (**public**); local git config `core.hooksPath=.githooks` |
| PHP CLI | `C:\xampp\php\php.exe` (PHP 8.2.35), **not on PATH** → call it with the full path from Git Bash |
| Node | v12.22.12 on PATH; `node --check` works |
| One-command check | `cd "C:/xampp/htdocs/NextCloud-Deck-Api/docs/DeckBotModule" && /c/xampp/php/php.exe tools/run_checks.php` → currently **ALL CHECKS PASSED** (extract 27 files · 22 PHP files pass `php -l` · JS syntax · `info.xml` valid against the app schema · 58 imports exist in NC 30/32/33 + Deck 1.14/1.16/1.17). Output goes to `C:\xampp\htdocs\NextCloud-Deck-Api\.build\deckbot-check` (git-ignored, safe to delete). |
| Two copies of the code | `deckbot/` is the source of truth. Documents 04 and 05 still carry the code blocks it was extracted from; the only difference today is `appinfo/info.xml` (author, documentation, bugs and repository point to GitHub). After a fix in `deckbot/`, put the new content of the file into its block in 04/05, or replace the block by a link to the file. |
| Re-check after editing | run `tools/run_checks.php` (it checks the code blocks of 04/05) **and** `php -l` on the changed file in `deckbot/` — `deploy/deploy.sh` does the latter before every upload. `.build/deckbot-check` is disposable. |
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

Results on the real server (2026-12-20, §17.3, §18):

| # | Result |
| --- | --- |
| A1 | **proven** — Nextcloud 32.0.4, Deck 1.16.3 |
| A2 | **proven** — `/ping` answers JSON `401 missing_token`, not an HTML page |
| A3, A4 | **proven** (sixth session, 2026-12-20) — the owner opened Settings → Administration → Deck Bot API: the page renders fully (section, fields and token list, no "Deck app is not enabled" warning, no error), so the plain `js/deckbot-admin.js` loads without a build step and the page calls the right URLs |
| A5 | **proven** (row 23) — the cookies of a bot API response, replayed without the Bearer header, give `401 missing_token` on `/me` and `401` (OCS status 997, not logged in) on the core endpoint `/ocs/v2.php/cloud/user` |
| A6 | open |
| A7 | **disproven, first half** — `occ migrations:migrate` does **not exist** on NC 32 (only `migrations:preview`; the other `migrations:*` commands are debug-only). `occ app:enable` runs the migration; an update with a new migration needs a higher `<version>` in `info.xml` and then `occ upgrade`. Second half (`app:uninstall` and the tables) still open — not tried on the live server. |
| A8 | open (needs `getUpdates` with a real account; the owner's id has 10 digits) |
| A9 | **holds** for the owner's account — `/cards?status=all` across his boards never threw |
| A10 | **format known** — `getRedirectUrlForCard()` returns `<base>/apps/deck/card/<id>` (no `index.php/`, because this server has pretty URLs); opening it in a logged-in browser is **still open** — asked again in the sixth session, the owner had not tried it yet (step 6a in §14) |
| A11 | **proven** (row 13) — no login notification; the only new notifications of the owner were `app_token_created` from the temporary app passwords of `server-part.sh` |
| A12 | not run (row 27) |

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
| Q9 | Where will the module's source code live in this repository (e.g. `C:\xampp\htdocs\NextCloud-Deck-Api\deckbot\`) and how is it deployed to the server (manual copy, git pull, archive)? Is there SSH/`occ` access from this machine, or does the owner run commands? |
| Q10 | Which language/stack for the bot and the Runner — PHP on XAMPP like `docs/RobotTest/test.php` (assumed), or something else? |
| Q11 | Should cards assigned through a **circle** count as "mine" (needs extra work), and should cards without assignee on the user's own boards be included? |

Answered by the owner on 2026-12-20: **all defaults are okay** (Q2–Q8, Q11). **Q1:** the server runs Nextcloud 32.0.4 with Deck 1.16.3. **Q9:** the source lives in `deckbot/` at the repository root and is deployed with `deploy/deploy.sh` over SSH (root, then `docker exec … occ`). **Q10:** PHP on XAMPP, for the Runner and later the bot. $0

Changed by the owner on 2026-12-20 (sixth session): **Q7 → webhook** (08 §4.1; long polling remains the documented fallback, 08 §4.2). **Q10 → the bot runs in PHP (≥ 8.1) on another machine** than Nextcloud; the Runner stays on XAMPP. New decisions: the texts are **Persian** (proposed in 08 §9 and §10, to be corrected by the owner); **"Not done" asks for a note first** (08 §8); the **card list is refreshed after done / not done / reopen** (08 §9.2).

## 14. Next steps

Updated 2026-12-20 (sixth session). Done: token, Bale link, test board (fourth session), the smoke matrix as far as possible and the Runner (fifth session), the bot document (sixth).

| Step | What | Done when |
| --- | --- | --- |
| 6a | Owner: press **"Open in Deck"** in the Runner (A10). The admin page (A3, A4) is proven. | the card opens in the browser |
| 6b | Optional, only with the owner's consent: a second test account (rows 17 `staff1` half, 18, 24, 27) — on a test instance rather than the live workspace | rows green or consciously skipped |
| 7 | Bot documentation `docs/DeckBotModule/08-bale-bot.md` | **done** (sixth session, §19) |
| 7a | Owner: read 08 and **correct the Persian texts** (§9.1 command words, §9.3 screens, §10 errors); decide the allow-list and the admin Bale id (`ALLOWED_BALE_IDS`, `ADMIN_BALE_IDS`), the bot machine, its PHP and its domain for the webhook | owner confirms |
| 8 | Implement the bot from 08: folder `bot/` with the code blocks of 08 (`config.example.php`, `src/webhook.php`, `src/common.php`, `src/Handler.php`, `src/BaleClient.php`, `src/State.php`, `src/Log.php`, `bin/poll.php`); the delta of 08 §9.2 and the Persian texts into `Runner/BotLogic.php` — **`callback_data` unchanged**; `php -l` on everything | `bot/` lints; the code blocks of 08 and the files in `bot/` are identical |
| 8a | Test without Bale: re-run the harness of `.build/doc08` against `bot/`; then test plan **phase 1** (08 §12.2) in the Runner against the real API — **test board only** | all green, with the corrected texts |
| 8b | Bot machine: nginx + PHP-FPM, `config.php` outside the web root, certificate; `getMe`, `deleteWebhook`, `setWebhook` (08 §11.3) | `curl` gives 404 on other paths and 200 on the secret path |
| 8c | Test plan **phase 2** (08 §12.3) with the owner's own Bale account; write the answers to the open points B1–B5 (08 §13) back into 08 | owner confirms |
| 9 | Phase 3 hardening (approval of Bale IDs, audit log, Telegram) — 01 §9 | — |

Things to keep in mind for the coding phase:

- `deckbot/` is the source of truth; documents 04 and 05 still carry the same code in blocks (only `info.xml` differs). After a fix, copy the file's new content into its block in 04/05, or replace the block by a link to the file.
- Never inject a Deck class into a constructor of the app; never inject `$userId` into `BotApiController` (reasons in 04 §3).
- Every new `OCP\…` import should pass `tools/check_imports.php` (it caught two wrong namespaces).
- The server is a live workspace: writes only on the test board; no new users; no disabling of accounts or apps without asking the owner.
- Never build a longer command inline for `deploy/sudo.sh` — upload a script with `deploy/run-remote.sh` instead (§17.7).

## 15. Prompt for the new session

Copy everything inside the block and send it as the first message (written 2026-12-20 at the end of the sixth session; it contains no secret — the values are read from `.secrets/server.env` and `Runner/config.php` on the owner's machine):

```text
Read these files first, completely, before doing anything else:
1) C:\xampp\htdocs\NextCloud-Deck-Api\docs\DeckBotModule\HANDOFF.md   (section 19 = last session, section 14 = next steps, section 15 = this prompt)
2) C:\xampp\htdocs\NextCloud-Deck-Api\docs\DeckBotModule\08-bale-bot.md   (the bot document: every PHP block in it is the content of a file)
3) C:\xampp\htdocs\NextCloud-Deck-Api\README.md
Then read 02-bot-api.md and 07-deployment-and-testing.md (section 6) in docs\DeckBotModule, docs\Bale-Api.md, and Runner\BotLogic.php, Runner\DeckBotClient.php and Runner\index.php.

Context: "deckbot" is a Nextcloud app with a token-protected JSON API on top of Deck for a Bale bot. It is installed on my LIVE company server (Nextcloud All-in-One 32.0.4, Deck 1.16.3) and passed the smoke matrix as far as one account allows. The Runner (local chat simulator, http://localhost/NextCloud-Deck-Api/Runner/) calls the real API. Test board "DeckBot test" (board 27, cards A-F = 506-511, foreign card G = 1). The bot document 08 exists: I decided webhook on another machine, Persian texts, a note prompt before "Not done" and a refreshed list after done; its reference PHP code was tested against a mock API (50 + 21 checks, harness in .build\doc08 - git-ignored, disposable). The bot itself is NOT implemented yet. Repository: https://github.com/sshnevis/NextCloud-Deck-Api (PUBLIC - never commit secrets).

Rules: answer in English even when I write Persian; documentation and code comments in English; every file stays inside C:\xampp\htdocs\NextCloud-Deck-Api; never print or commit the server login, the address of my installation, my account, my Bale ID or any token (read them from .secrets\server.env and Runner\config.php; use deploy/smoke/local.sh and deploy/smoke/api.php, which mask them); the server is our live workspace: write only on the test board, never touch real cards, never create or disable users, never disable Deck; do not modify docs\NextCloudDeckApiSamples or docs\NextCloudModuleSamples; docs\RobotTest stays out of the repository. The shell is PowerShell: run sh scripts with & "C:\Program Files\Git\bin\bash.exe" -c '...' and never put double quotes inside that string (PowerShell 5.1 strips them) - use doubled single quotes, or a file for JSON bodies.

Do the following, in this order, and report after each step:
1. Ask me (AskQuestion): whether I corrected the Persian texts of 08 (sections 9 and 10) and where my corrections are; which machine, PHP version and domain will host the bot; which Bale ids go into the allow-list and which is the administrator's; whether I pressed "Open in Deck" (A10). Write the answers into HANDOFF sections 12 and 20.
2. Implement the bot exactly as 08 describes: create bot/ from the code blocks of 08 (config.example.php, src/*.php, bin/poll.php); apply the delta of 08 section 9.2 and the Persian texts (9.1, 9.3, 10) to Runner\BotLogic.php; keep callback_data exactly as it is; do not create bot/config.php with real values and never print a token. php -l on every file.
3. Test without Bale: run the harness in .build\doc08 against the new files (test.php and e2e.sh must pass), then phase 1 of the test plan (08 section 12.2) in the Runner against the real API - test board only. Report every check with its real result.
4. Run cd docs/DeckBotModule && /c/xampp/php/php.exe tools/run_checks.php, update HANDOFF (sections 0, 3, 14, 15, new section 20), commit and push.
5. Stop here and tell me what I have to prepare on the bot machine for phase 2 (Bale). Do not call tapi.bale.ai.
```
## 17. Third session (2026-12-20): real code, repository, first installation

Written when the owner stopped the session ("summarise, save everything, give me a prompt for a new session"). This section is the complete state after that session; sections 0, 3, 4, 11–15 were updated to match.

### 17.1 What the owner provided and decided

| Item | Value |
| --- | --- |
| Server | "for uploading and testing our new module"; SSH on a non-standard port (the owner gave the port in chat after port 22 turned out to be closed) |
| Where the credentials live | **only on the owner's machine**: `.secrets/server.env` (git-ignored, blocked from the local XAMPP by `.secrets/.htaccess` → `HTTP 403`). Never in a committed file. |
| Bale identity of the owner | numeric id, display name and public username → `TEST_BALE_ID`, `TEST_BALE_NAME`, `TEST_BALE_USERNAME` in `.secrets/server.env` (10 digits, so it fits the profile field) |
| Nextcloud account of the owner | given by e-mail; the account with that e-mail is `NC_ADMIN_UID` in `.secrets/server.env` (display name = the Bale display name, member of `admin`) |
| Decisions | "Decisions all of them defaults are okay" → every open question keeps its default; the coding plan is accepted |
| Repository | "please git repository on https://github.com/sshnevis/NextCloud-Deck-Api.git" — the repository existed, empty and **public** |

### 17.2 Facts about the server (read on 2026-12-20)

| Item | Value |
| --- | --- |
| Host | Ubuntu 24.04.3 LTS, 3.8 GB RAM, about 52 GB free, up 200+ days. User `ubuntu`, `sudo` with the same password. Docker with the compose project `nextcloud-aio` (`/home/nextcloud/compose.yaml`). A Baota panel network exists too (`baota_net`) — not used. |
| Installation | **Nextcloud All-in-One**: containers `nextcloud-aio-mastercontainer` (80, 8080, 8443), `nextcloud-aio-apache` (443, direct, valid Let's Encrypt certificate), `nextcloud-aio-nextcloud` (PHP-FPM 8.3.29), `nextcloud-aio-database` (PostgreSQL: db `nextcloud_database`, user `nextcloud`, table prefix `oc_`), redis, clamav, imaginary, whiteboard, notify-push, talk (3478), onlyoffice. **No PHP and no Nextcloud files on the host itself** — everything goes through `docker exec`. |
| Address | own domain with HTTPS (`overwritehost`, `overwriteprotocol https`, `overwrite.cli.url` set). Requests to the bare IP fail the TLS handshake, so the Runner needs the domain: `NEXTCLOUD_BASE_URL` in `.secrets/server.env`. |
| Apps folders | `apps_paths`: `/var/www/html/apps` (read-only) and `/var/www/html/custom_apps` (volume, writable, owner `www-data` uid 33). `deckbot` lives in the second one, next to the owner's apps `exiryab_reserve` and `shiftsnext`. |
| Versions | **Nextcloud 32.0.4**, **Deck 1.16.3** (enabled for everybody), circles 32.0.0 enabled, PHP ≥ 8.1 required → 8.3 present |
| opcache | `opcache.validate_timestamps=On`, `opcache.revalidate_freq=60` → updated app files are active within 60 seconds; no container restart needed after `deploy/deploy.sh` |
| Data | **a live workspace**: 17 users, groups `Design`, `Exir`, `Host`, `Talash`, `admin`; 20 boards, 459 cards, 248 assignments. The owner's account owns 8 project boards. Treat it as production: write tests only on a dedicated test board. |
| Profile field | no user has a value in `twitter` (checked in `oc_accounts_data`) |
| occ | `docker exec -u www-data nextcloud-aio-nextcloud php occ …` run as root on the host. Commands that matter here: `user:profile <uid> <key> [value]` (sets a profile property through the account manager), `user:auth-tokens:add|list|delete <uid> [<id>]` (list needs `--output=json`, gives an array of objects whose `createdAt` is a number), `app:getpath`, `app:enable`, `migrations:migrate`. **Not** available in NC 32: `config:app:list` (use `config:app:get <app> <key>`). |
| Deck tables | `duedate` and `done` are PostgreSQL `timestamp without time zone` → a raw query returns `YYYY-MM-DD HH:MM:SS`; `TaskService::queryAssignedCards()` appends ` UTC` before `strtotime()`, which parses this format. Deck's REST API accepts ISO 8601 with an offset when creating a card. |
| Tools on the host | docker, curl, python3, jq; `psql` inside the database container |

### 17.3 What was done and verified

| Step | Result |
| --- | --- |
| Code | `deckbot/` created with `tools/extract_reference.php` from documents 04 and 05 (26 files; the stray `tools/extract_reference.php` in the output was deleted). `appinfo/info.xml` changed: `<author>Sina Shiri</author>`, `<documentation>`, `<bugs>` and `<repository>` point to the GitHub repository; still valid against the app schema. No CRLF in any file. |
| Local checks | 21 PHP files pass `php -l` (PHP 8.2); hook self-test passes |
| Repository | `git init -b main`, initial commit `c87c374` pushed to `origin` (HTTPS, credentials through `gh auth git-credential` because no git credential helper was configured). `git config core.hooksPath .githooks` is set in this clone. |
| Install | `deploy/deploy.sh` → "installed 26 files in /var/www/html/custom_apps/deckbot (owner www-data)" → `occ app:enable deckbot` → "deckbot 0.1.0 enabled". Migration `000100Date20261219000000` recorded in `oc_migrations`; tables `oc_deckbot_tokens`, `oc_deckbot_identities`, `oc_deckbot_actions` exist (empty). `occ app:getpath deckbot` = `/var/www/html/custom_apps/deckbot`. |
| Smoke row 1 | `GET /index.php/apps/deckbot/api/v1/ping` without token → `401` `{"error":{"code":"missing_token","message":"Send the bot token as \"Authorization: Bearer <token>\".","details":{}}}` in 0.3 s — **A2 proven** (route name → controller class, JSON not HTML) |
| Smoke row 2 | wrong token → `401` `{"error":{"code":"invalid_token",…}}` |
| Static assets | `/custom_apps/deckbot/js/deckbot-admin.js` → 200 `text/javascript`; `css/deckbot-admin.css` → 200; `img/app.svg` → 200 `image/svg+xml` |
| Admin API | `GET /ocs/v2.php/apps/deckbot/api/v1/admin/settings` without login → `401`, OCS meta "Current user is not logged in" (XML, because no `Accept: application/json` was sent) |
| Log | `nextcloud.log` has no entry with `app = deckbot` |
| Clean state at the end | **no bot token, Bale ID not linked, no test board, no app password left behind** (the 5 auth tokens of the owner's account are his own browser/desktop/Talk sessions), no leftover files in `/tmp` of the host or the container. The app itself stays installed and enabled on the server. |
| First attempt failed harmlessly | the first `deploy/deploy.sh` run stopped at `docker cp` ("Could not find the file … in container"): `docker cp` does not create the destination directory inside the container. Fixed in `deploy/install-remote.sh` (flat path `/tmp/deckbot.tar.gz` inside the container). |

Test board and card ids: **none yet** (next session, §17.6).

### 17.4 Decisions for the public repository

| Decision | Why |
| --- | --- |
| `.gitignore` += `.secrets/`, `deploy/*.tar.gz`, `docs/RobotTest/` | secrets never in a public repository; `docs/RobotTest/test.php` (chat simulator of an earlier bot, another project) contains the real Bale ids of three named people, two of them third parties. The file stays untouched on disk; the owner can publish a redacted copy if he wants. |
| `.gitattributes`: `* text=auto eol=lf`, `*.sh text eol=lf` | the machine has `core.autocrlf=true`; the app and the scripts must stay LF because they run on Linux |
| `.githooks/pre-commit` + `pre-commit-selftest.sh` | refuses commits whose staged content contains a value from `.secrets/server.env` or `Runner/config.php`, or matches a bot-token / private-key / API-key pattern (the documentation placeholder `123456789:` is allowed). Activate once per clone with `git config core.hooksPath .githooks`; self-test with `.githooks/pre-commit-selftest.sh`. A first version of the hook had a false positive (an empty grep pattern matches everything; `git grep -f /dev/stdin` does not work on Windows) — fixed and covered by the self-test. |
| Kept out of all committed files | server address and login, SSH port, the domain of the installation, the owner's Nextcloud uid and e-mail, his Bale id. The hook enforces it; to publish one of them on purpose, remove it from `collect_values()` in the hook. |
| Decided by the owner on 2026-12-20 | The repository **stays public**. `LICENSE` at the repository root holds the GNU Affero General Public License v3 (text taken from GitHub's licence API and compared word by word with the SPDX copy: identical except three `https://` links); the README states "version 3 or later". The single source files carry no `@license` header line — add `@license AGPL-3.0-or-later` to the docblocks (and to the code blocks in 04/05) if the owner wants that too. |

### 17.5 Tooling written in this session

| File | Purpose | State |
| --- | --- | --- |
| `deploy/ssh.sh '<command>'` | ssh to the server using `.secrets/server.env`; the password goes through `SSH_ASKPASS` (helper `.secrets/askpass.sh`), never on a command line | used many times |
| `deploy/sudo.sh '<command>'` | same, as root (`sudo -S`, password on stdin) | used many times; **only for short commands** (§17.7) |
| `deploy/deploy.sh [--status \| --disable \| --remove]` | local: `php -l` → tar (owner 0, fixed modes) → upload over ssh → `install-remote.sh` → enable or migrate → status + reachability check | used successfully for the installation |
| `deploy/install-remote.sh` | runs as root on the server: unpacks the archive next to the old folder and swaps it in; `aio` (docker cp + docker exec) or `plain` | used successfully |
| `deploy/run-remote.sh <script> [args]` | uploads a server-side script to a private `/tmp` folder, runs it as root with `NC_KIND`, `NC_BASE_URL`, `AIO_*`, `NC_*`, `DB_*` in the environment, deletes it afterwards | used for read-only probes |
| `deploy/smoke/server-part.sh` | server-side helper with the modes `token` (bot token through the admin API + smoke row 22; prints `BOT_TOKEN=…`), `seed` / `unseed` (test board), `foreign-card`, `setting`, `settings`. It mints a temporary app password of the admin with `occ user:auth-tokens:add`, keeps it inside the script and deletes it in an `EXIT` trap. | **UNTESTED — never run.** A first draft had real bugs (a variable name that did not exist, response bodies printed to stderr including the secret, a wrong assumption about the JSON of `user:auth-tokens:list`); they were fixed on paper, the file is marked accordingly. Read it before the first run. |
| `deploy/server.env.example` | template for `.secrets/server.env` (all keys documented) | — |

### 17.6 Plan for the next session

See §14 and the prompt in §15. In one line: status → bot token (`server-part.sh token`) → link the Bale ID (`occ user:profile`) → rows 3–7 → test board (`seed`, `foreign-card`) → rows 8–17, 19, 23 → fix and mirror → Runner → docs → commit and push.

Rows that are **not** run on this server: 18 (`edit_not_allowed`), 20 (disable account), 21 (disable Deck), 24–27 — they need a second account or would interrupt the live workspace. Report them as "not run".

### 17.7 Lessons of this session

- Never pass a long or nested command inline to `deploy/sudo.sh` or `deploy/ssh.sh`: one such call (python inside sh inside sudo inside ssh) broke apart in the remote shell and executed line fragments as garbage commands. Nothing was damaged, but from now on: scripts go through `deploy/run-remote.sh`.
- `docker cp` does not create directories inside the container.
- Port 22 of the server is closed from outside (GitHub on port 22 was reachable, so it was not the local network) — the SSH port is in `.secrets/server.env`. A port scan was started and stopped as soon as the owner gave the port.
- On Windows git, `git grep -f /dev/stdin` fails, and an empty `-e` pattern matches every line.
- Values with spaces in `.secrets/server.env` need quotes.
- `occ user:auth-tokens:list` prints a table by default; `--output=json` gives an array of objects.
- In Deck's REST API (1.16) a card is created with `POST /index.php/apps/deck/api/v1.0/boards/{b}/stacks/{s}/cards` and the JSON body `title`, `type`, `order`, `description`, `duedate`, `labels` (ids), `users` (`[{"id": uid, "type": 0}]`); the done state is only reachable through Deck's internal route `PUT /index.php/apps/deck/cards/{cardId}/done`; archive through `PUT …/cards/{cardId}/archive`.
- `tools/run_checks.php` still extracts the code from documents 04/05 into `.build/`; it does not look at `deckbot/`. Optional improvement: let it compare the two (drift check) or let a tool regenerate the code blocks from `deckbot/`.
- **Correction (fourth session):** the `users` and `labels` fields of Deck 1.16's card-create call do **not** work — `CardApiController::create()` reads `$card->id`, which is null, and answers `400 cardId must be provided and must be numeric` (the card itself is created first). Assign with `PUT …/cards/{cardId}/assignUser` (`{"userId": uid}`) and `PUT …/cards/{cardId}/assignLabel` (`{"labelId": id}`). Stack creation needs `order`.

## 18. Fourth session (2026-12-20): token, link, test board, first smoke rows

Stopped by the owner in the middle of step 5 of the plan ("save, commit, push, give me a prompt"). The prompt to continue is §15.

### 18.1 State on the server (live workspace)

| Item | State |
| --- | --- |
| App | `deckbot` 0.1.0 enabled; redeployed twice in the fourth session and once in the fifth (`serializeAssignee` display name) — the server runs the committed code |
| Bot token | id **2**, name `bale-bot`, active, no expiry. The secret is only in `Runner/config.php` (git-ignored). Token id 1 (`smoke-temporary`) is revoked (left from the row-22 run). |
| Bale ID | linked: `occ user:profile <NC_ADMIN_UID> twitter <TEST_BALE_ID>` (verified with `occ user:profile <uid> twitter`) |
| Temporary app passwords | created and deleted again by `server-part.sh` (EXIT trap) |
| Test board | "DeckBot test", **board 27**, owner = the owner's account; lists "To do" (stack **104**), "Doing", "Done"; label "Bot test" (**133**) on card A; one comment on A (1636) |
| Test cards | **A = 506** (open, label, comments), **B = 507** (overdue, due 3 days before seeding), **C = 508** (open), **D = 509** (done), **E = 510** (archived), **F = 511** (no assignee). **G (foreign card) = 1** — on a board the owner cannot read; only ever read (row 12). |
| Other leftovers | board 26 "DeckBot" (failed first seed, soft-deleted by `unseed` — Deck purges it); card A carries the not-done comments of rows 16/17 and of the Runner walk (8 comments in total) and the label **"Not done" (134)** created in row 17 (fifth session); card A is open |
| App settings | `not_done_label_title` back to the default (empty) after row 17; the other three keys are stored with their default values (written by the unchanged-settings PUT of row 22) |
| The owner's real cards | untouched. Only reads: 2 real done cards (253, 325) appear in `status=done/all`, as they should. |

### 18.2 Smoke matrix results (document 07, section 4)

| Row | Result |
| --- | --- |
| 1, 2 | pass (third session; `/ping` still 401 at the start) |
| 3 | pass — `200`, NC 32.0.4, Deck 1.16.3, `deckEnabled: true` |
| 4, 5, 6, 7 | pass — `missing_bale_user_id`, `invalid_bale_user_id` (`abc12`), `identity_not_linked` (`100000001`), `/me` = owner's account, `source: profile`, `status: active` |
| 8 | pass after defect 3 (re-run in the fifth session: B overdue first, then A and C) — the right three cards (cross-checked with SQL, `server-part.sh assigned`), `dueState` correct, `canEdit: true`, F absent |
| 9 | pass — done: 253, 325, 509; all: 7 cards incl. E (`archived`), F absent; `limit=1` keeps `total=3` |
| 10 | pass — `400 invalid_request` |
| 11 | pass after defect 4 (re-run in the fifth session: `assignedUsers[].displayName` filled). `url` = `<base>/apps/deck/card/506` (no `index.php`; pretty URLs on this server) — A10: opening it in a browser is still open (§18.7). `attachments: []`; comments newest first. |
| 12 | pass — card 1 and 999999999 both `404 card_not_found` (bodies differ only in `details.cardId`) |
| 13, 14 | pass — `changed: true`/`status: done`, then `changed: false`. Fifth session: Deck activity of card 506 has exactly one `card_update_done` by the owner's account (row 14 added none); no login notification (A11). |
| 15 | pass — reopen `changed: true`, then `false` |
| 16 | pass (fifth session, body from `deploy/smoke/not-done-note.json` via `api.php --data-file`) — comment 1640 in the owner's name ends with "Waiting for the finance department.", `label: null`, `clearedDone: false`; comments newest first (1640 before 1639). The fourth-session run had lost the note because PowerShell stripped the quotes of `--data`. |
| 17 | pass for the owner case (fifth session) — `setting not_done_label_title 'Not done'` (now with `--value`) stored the value; first not-done created label 134 "Not done" (`CC0000`) and attached it, second not-done returned the same label and did not attach it twice; reset with `setting not_done_label_title default`. The `staff1` half (no manage rights → `label: null` + info log line) is **not run** (second account). |
| 18, 20, 21, 24–27 | **not run** (second account needed / would interrupt the live workspace) |
| 19 | pass — `409 card_archived` on card E |
| 22 | pass (after defect 1) — empty name refused with a readable message, temporary token created (40 characters) and revoked twice, revoked status listed, invalid settings refused, unchanged settings accepted |
| 23 | pass (fifth session) — `/me` with `--jar` → 200 and four cookies (`oc_sessionPassphrase`, the two same-site cookies, the session id); replay with `--cookies` and `--token=none` → `401 missing_token`; the same jar against `/ocs/v2.php/cloud/user` → `401`, OCS 997 (A5) |

`nextcloud.log`: the only `deckbot`-related entry was the 500 of defect 1 (fourth session); `log 120` in the fifth session showed nothing new. Read it with `deploy/smoke/local.sh server log [minutes]`.

### 18.3 Defects found and fixed in `deckbot/` (mirrored into document 04)

| # | Defect | Fix |
| --- | --- | --- |
| 1 | `POST /admin/tokens` → `500`: "Typed property BotToken::$name must not be accessed before initialization". NC 32's `Entity::setter()` reads the old value before writing. | defaults for every typed property of `BotToken` and `Identity` (`Identity` would have failed on the first row read) |
| 2 | `deploy/deploy.sh` called `occ migrations:migrate`, which does **not exist** on NC 32 (the `migrations:*` commands are debug-only; only `migrations:preview` is there) — disproves the first half of **A7** | `deploy.sh` runs `occ upgrade` only when `occ status` reports `needsDbUpgrade` (a new migration needs a higher `<version>` in `info.xml`) |
| 3 | `GET /cards` order ignored the due date: `IQueryBuilder::selectDistinct()` takes **one** argument; `selectDistinct('c.id', 'c.duedate', 'c.last_modified')` selected only `c.id` | `selectDistinct([...])` (deployed) |
| 4 | `assignedUsers[].displayName` is `null`: on cards loaded through `CardService::find()` Deck 1.16 leaves the participant as a plain uid string | resolve with `IUserManager::getDisplayName()` / `IGroupManager::get()` (committed, **not deployed**) |

### 18.4 Test tooling written in this session

| File | Purpose |
| --- | --- |
| `deploy/smoke/local.sh` | local front end: `server <mode> [args]` runs `server-part.sh` with the owner's uid filled in, raw output to `.secrets/smoke/<mode>.txt`, masked copy to the terminal; `occ <args>` with `@UID@` / `@BALE@` placeholders; `mask` filter |
| `deploy/smoke/api.php` | curl client for the bot API (reads `Runner/config.php`): `--token=none|wrong`, `--bale=none|<id>`, `--data=<json>`, `--jar` / `--cookies` (row 23), `--summary`, `--pick=a,b.c`; masks token, address, account, Bale ID and name; stack traces without argument values |
| `deploy/smoke/write-runner-config.sh` | writes `Runner/config.php` from `.secrets/server.env` and `.secrets/smoke/token.txt`, then removes the secret from that file |
| `deploy/smoke/server-part.sh` | first real run; fixed: doubled base URL in `seed`/`foreign-card`, settings PUT sent snake_case keys, error message read from `.ocs.meta` instead of `.ocs.data`, `assignLabel` is `PUT`, stacks need `order`, unset `$BOARD` at the end, card assignment via `assignUser`, server cannot always reach its own domain (`--resolve` fallback), `setting` needs `--value`. New read-only modes `log`, `assigned`, `card-row`. |
| `deploy/run-remote.sh` | arguments are now single-quoted (a board title with a space was split) |
| `Runner/config.example.php` | template (committed); `Runner/config.php` (git-ignored) holds the real values |

### 18.5 Lessons

- The shell of this machine is **PowerShell 5.1**: it strips `"` inside arguments passed to native programs (`bash.exe -c "…\"…\"…"` is refused, `'…"…"…'` loses the quotes silently). Use single quotes with doubled `''` inside, or files.
- A PHP stack trace prints argument values: one crash of `api.php` printed the Bale ID and the start of the installation address into the chat (nothing was written to a file or committed). `api.php` now sets `zend.exception_ignore_args` and prints only the exception class.
- HTTP calls from the server to its own domain work (with or without the `--resolve` fallback — `server-part.sh` does not report which). `jq` is not installed on the Windows machine, so local tools are written in PHP.

### 18.6 Fifth session (2026-12-20): rest of the smoke matrix, Runner

Interrupted once by an unexpected shutdown of the owner's PC (between step 4 and 5); nothing was lost — all edits were already on disk.

| Step | Result |
| --- | --- |
| 1 | `deploy/deploy.sh` (defect 4 fix) → rows 11 and 8 re-run: pass (§18.2) |
| 2 | row 16 with the note from a file: pass |
| 3 | row 17 owner case: pass; setting reset |
| 4 | row 23: pass (A5 proven); row 13 activity: pass; A11: pass; `log 120`: nothing new |
| 5 | rows 18, 20, 21, 24–27 and the `staff1` half of 17: **not run** (second account / live workspace) |
| 6 | **no new app defect** — nothing to redeploy; the fixes of the fourth session were already mirrored into 04 |
| 7 | Runner built and walked (below) |

Observations that are not defects:

- Deck's activity stream shows comment entries with the author `DECK_NOAUTHOR_COMMENT_SYSTEM_ENFORCED` — that is how Deck records every comment activity (the author is stored on the comment itself, which is the staff member).
- Card 506 got `card_update_description` activity entries at 10:22:52, 10:27:52 and 10:32:52 UTC although its description never changed: they come on the 5-minute cron tick after card changes (done / comment / label), i.e. from Deck's own background processing, not from deckbot (`CardService::find()` writes nothing; only `CardService::update()` emits that subject).

**Runner** (`Runner/`, document 07 §6):

| File | Content |
| --- | --- |
| `index.php` | the page: chat view with inline buttons, buttons my tasks / done list / me / ping, free text, note field for "Not done", "Open card id" field, error switches (token none/wrong; Bale id none/`abc12`/`100000001`; cookie jar store/replay for row 23), raw traffic panel (newest first, token shown as `$TOKEN`, "copy as curl"). Answers only to `127.0.0.1` / `::1`. Stateless: a reload is a new chat; only the row-23 jar is written to `data_test/` (git-ignored, `.htaccess` deny — verified 403). |
| `BotLogic.php` | conversation logic without Bale transport: text or `callback_data` in, `{text, keyboard}` out. `callback_data`: `v<id>` view, `d<id>` done, `n<id>` not done, `r<id>` reopen, `list`, `po<offset>`/`pd<offset>` paging (8 per page). Error text per `error.code` (English; the bot replaces them with Persian), `(code)` always shown. Bale Markdown neutralisation for Deck content (Bale has no escape character: `*` and backticks removed, `_` next to spaces removed, `[ ]` → `( )`), truncation in UTF-16 units (description 2500, message 4096). |
| `DeckBotClient.php` | API client; curl when available, otherwise PHP HTTPS streams (see lesson below); records every call with the token masked |
| `deploy/smoke/runner-walk.php` | drives the page like a person (21 steps) — run it through `local.sh mask` |

Walk result (`runner-walk.php`, all against the test board): ping → me → my tasks (B ⚠️, A, C) → card A (labels, assignee, 3 newest comments, Done / Not done / Open in Deck / Back) → done (`changed`) → done again ("already done") → reopen → reopen again ("was not done") → not done with note → card A shows the new comment first → done list (D, 253, 325) → archived E done = `card_archived` → card 1 and 999999999 = `card_not_found` → switches: `missing_token`, `invalid_token`, `missing_bale_user_id`, `invalid_bale_user_id`, `identity_not_linked` → row 23 store / replay without token = `missing_token`. **All as expected.** Not walked by a person in a browser yet (step 6a in §14); the page's JavaScript passes `node --check`.

Lessons:

- XAMPP's Apache (Apache Lounge 2.4.58 with OpenSSL 3.1.3) cannot load PHP 8.2.35's `php_curl.dll`: "Unable to load dynamic library 'curl' … The specified procedure could not be found" in `apache/logs/error.log` — Apache's older libcrypto/libssl are loaded first. The PHP CLI is not affected. Putting `C:\xampp\php` on Apache's PATH does not help. Hence the stream fallback in `DeckBotClient`; the fix on the machine would be to replace `libcrypto-3-x64.dll` / `libssl-3-x64.dll` in `C:\xampp\apache\bin` by PHP's copies (not done — outside the project).
- After a PC restart Apache is not running; start it from the XAMPP control panel (or `C:\xampp\apache\bin\httpd.exe`).
- Test tools added: `api.php --data-file=<file>`, `server-part.sh activity <card id>` and `notifications <uid> [minutes]` (read-only), `local.sh mask` also masks the Bale display name and username.

### 18.7 The owner's browser checks (sixth session, 2026-12-20)

Step 6a of §14, asked at the start of the sixth session:

| Check | Answer | Consequence |
| --- | --- | --- |
| Runner → card → **"Open in Deck"** (A10) | the owner **had not tried it** | A10 stays **open**: the URL format is known (`<base>/apps/deck/card/<id>`), opening it in a logged-in browser is unconfirmed. Try it once: it is the same link the bot shows as the "Open in Deck" button |
| Settings → Administration → **Deck Bot API** (A3, A4) | **renders fully** | A3 **proven** (`Util::addScript` loads the plain JS without a build step), A4 **proven** (the page's OCS calls reach the right absolute URL) — §12 |

A6 (administrators editing another user's profile field), A8 (Bale id length), A12 and the second half of A7 remain open; none of them blocks the bot document.

## 19. Sixth session (2026-12-20): browser checks, bot planning, the bot document

No deploy, no call to the live server and no call to Bale in this session: everything was tested against a local mock. The server and the test board are as described in §18.1.

### 19.1 What the owner answered

| Question | Answer | Written to |
| --- | --- | --- |
| "Open in Deck" in the Runner (A10) | **had not tried it** | open — §12, §18.7 |
| Admin page Settings → Administration → Deck Bot API (A3, A4) | **renders fully** | **proven** — §12, §18.7 |
| Where does the bot run, which PHP? | **another machine** than Nextcloud (PHP not named; 08 assumes ≥ 8.1) | §13, 08 §11 |
| How does the bot get updates? | **webhook** (changed the earlier default "polling") | §13, 08 §4.1 |
| Who writes the Persian texts? | the assistant proposes them; the owner corrects them | 08 §9, §10 |
| Should "Not done" ask for a note first? | **yes** | 08 §8 |
| Should the card list refresh after done? | **yes** (after done / not done / reopen) | 08 §9.2 |

### 19.2 What was produced

| File | Content |
| --- | --- |
| `docs/DeckBotModule/08-bale-bot.md` | the bot document, 14 sections: what the bot is; architecture; identity rules; webhook (chosen) and the polling loop with offset and error back-off (fallback); handling one update; talking to Bale (`answerCallbackQuery` first, `editMessageText`, Markdown neutralisation, the 4096 UTF-16 limit); screens, keyboards and `callback_data` exactly as in the Runner; the note prompt and six layers against a double "not done"; commands, the changes to `BotLogic.php` (delta), all Persian texts, dates; every error in Persian; configuration, logging, deployment (nginx, PHP-FPM, systemd, logrotate); the test plan in two phases; unverified facts about Bale; a go-live checklist |
| `docs/DeckBotModule/README.md`, `README.md` | link to 08; note that 08 is current where it disagrees with the "long polling" recommendation of 01/06/07 |
| `.gitignore` | `bot/config.php`, `bot/state/`, `bot/logs/` (before the folder exists) |
| `.build/doc08/` (git-ignored, disposable) | the **source files** of 08's code blocks: `config.example.php`, `src/{webhook,common,Handler,BaleClient,State,Log}.php`, `bin/poll.php`, `src/BotLogic.php` (= the Runner's file with the delta between `// <<docs:botlogic-delta` … `// >>docs:botlogic-delta`), `src/DeckBotClient.php` (copy); the **harness**: `mock-api.php` (mock of the deckbot API, file-backed state), `test.php` (handler), `e2e.sh` + `public/index.php` (webhook endpoint and poller); `08.template.md` + `gen.php` (document ← files), `extract.php` + `assemble.php` (files ← document) |

The document is **generated**: after a change to one of the source files run `php gen.php` in `.build/doc08`; the code blocks of 08 are then the tested files again. Edit the prose in `08.template.md`, not in `08-bale-bot.md`.

### 19.3 How the reference code was verified (2026-12-20, PHP 8.2.35)

Procedure: source files → `gen.php` → 08 → `extract.php` + `assemble.php` → a fresh folder with **only what the document contains** → both harnesses there. The extracted files are byte-identical to the tested ones (`BotLogic.php` apart from one blank line).

| Harness | Checks | Covers |
| --- | --- | --- |
| `test.php` — handler against the mock API and a fake Bale | **50 pass** | non-private / malformed updates cause no Bale call; identity from `from.id` only; `update_id` de-duplication; `answerCallbackQuery` first; `editMessageText` on the same message; note prompt (pending state, double tap, note, skip, cancel, other card, non-text message, expiry, cooldown); done / reopen; refreshed list with and without the done card, empty list; error code in the reply; `sendMessage` fallback; allow-list; admin alert once; note cleaned and cut to 1000; word normalisation; Markdown neutralisation; UTF-16 truncation; `BaleClient` (JSON, `null` left out, failure envelope) |
| `e2e.sh` — `webhook.php` and `poll.php` through two `php -S` servers | **21 pass** | 404 on other paths and on GET; 200 on garbage and on an oversized body; group message handled by nobody; no Bale id in the log; no failed Bale call; poller: second instance refused, offset = last id + 1, restart handles nothing again, back-off 1 s / 2 s, `retry_after` 3 s honoured |

Both runs were repeated once without cleaning anything, with the same result. `tools/run_checks.php`: ALL CHECKS PASSED (54 links, 16 anchors, 17 error codes, 7 endpoints).

**Not verified:** everything that needs the real Bale servers or clients (08 §13, points B1–B10), the nginx / PHP-FPM setup of 08 §11.3, the `intl` branch of `faDate()`, the `pcntl` signal handling of the poller, and `fastcgi_finish_request()` (does not exist under `php -S`).

### 19.4 Findings and lessons

- The **first version of 08 was unusable**: written straight into the file, it ended in drafting notes and a half-finished handler. It was discarded. Lesson: build the code as real files, test them, then generate the document from them.
- A bug that only running could find: `webhook.php` and `poll.php` did `require __DIR__ . '/Log.php'` and then `common.php` `require`d the same file again → `Cannot declare class Log` fatal on every request. `php -l` was clean. Fixed with `require_once`. Found by the end-to-end run, not by linting.
- Most failures during the session were in the **harness**, not in the code: a mock without state (PHP's built-in server keeps nothing between requests), a `??` that swallowed a `NULL` note, expectations one keyboard level too shallow, wrong arithmetic in a count, a mock reading the wrong path segment, a script counting log lines after deleting the log. One of them was announced as "something real" before it was checked. Lesson: print the actual value before touching the code, and say "found" only after that.
- Persian words must be compared after normalising: half-space (ZWNJ) removed, Arabic letter forms turned into Persian (`ي` → `ی`, `ك` → `ک`), spaces collapsed — `Handler::word()` in 08. The commands in `BotLogic::handleText()` need the same rule.
- `exit("message")` exits with code **0**: a following `&&` chain continues. Scripts that must stop use `fwrite(STDERR, …); exit(1)`.
- On Windows the poller is stopped for the test with `php -d max_execution_time=N`; the "Maximum execution time exceeded" lines in that output are expected.
- A folder that is the working directory of the session or of a running `php -S` cannot be removed ("Device or resource busy").
- The Bash tool here is Git Bash (not PowerShell): heredocs worked, but anchored replacement scripts written with the Write tool were the reliable way to patch several places.

### 19.5 Open points for the owner

1. **Correct the Persian texts** of 08 (§9.1 commands, §9.3 screens, §10 errors) — they are proposals.
2. **The bot machine:** which host, which PHP (≥ 8.1, with `curl` and `mbstring`), which domain with a valid certificate for the webhook (port 443 or 88).
3. **Allow-list and admin:** which Bale ids may use the bot (`ALLOWED_BALE_IDS`; recommended for the company), which Bale id gets the configuration alerts (`ADMIN_BALE_IDS`).
4. **A10:** press "Open in Deck" in the Runner once.
5. Optional: when the bot is implemented, move the harness from `.build/doc08` into the repository (for example `bot/tests/`), because `.build/` is disposable — it is the only way to repeat the 71 checks.

## 20. Seventh session (2026-12-21): admin page fix, `{note}`, note prompt, webservice setting

1. **Admin page showed `undefined` after saving.** The PUT body uses camelCase names, but `GET settings` answers with the stored keys of `SettingsService::DEFAULTS` (`not_done_comment_template`, …); the page read the camelCase ones. The values were stored all along; the page reads the snake_case keys now. After that the browser still ran the old script: Nextcloud names app script URLs after the app version, so **every change to `js/` or `css/` needs a version bump** in `appinfo/info.xml` (0.1.0 → 0.1.1 → 0.1.2).
2. **`{note}` placeholder** in the comment template (`TaskService::buildNotDoneComment()`): with it the note goes there; without it nothing changed (note appended after an empty line). Verified on the server with and without a note.
3. **Runner asks for the reason first** (`BotLogic::askNote()` / `answerNote()`): `n<id>` shows the prompt, the next text is the note, `skip` reports without one, `cancel` goes back. The reply of `askNote()` carries `noteFor`; the page keeps the pending state. The bot Handler of document 08 keeps the same division.
4. **Webservice setting** `notifier_url_template` (page: "Webservice of the bot that sends a message to a Bale user"), placeholders `{bale_id}` and `{text}`. The owner already has the sending side on the bot host (`…/webservice.php?bale_id=…&text=…`); what it is used for is decided later. **Nothing in the module calls it yet**; `SettingsService::notifierUrl($baleId, $text)` builds the encoded URL when that time comes.
5. `deploy/smoke/server-part.sh setting <key> <value>` takes the value as a plain argument (no `--value`).

**Open:** the owner confirms the admin page in the browser (0.1.2); the use of the webservice.
