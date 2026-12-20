# Research material

Third-party source code and file listings that were downloaded **only to verify facts** for the documents in this folder. Nothing in here is part of the project, nothing here is executed, and the folder is excluded from git (`.gitignore`).

All files come from public repositories and keep their original licence (Nextcloud and Deck: AGPL):

| Local folder | Content | Downloaded from |
| --- | --- | --- |
| `deck-stable30/`, `deck-stable31/`, `deck-stable32/`, `deck-stable33/` | Selected Deck PHP files (services, mappers, entities, controllers, routes, `info.xml`) for Deck 1.14 / 1.15 / 1.16 / 1.17 | `raw.githubusercontent.com/nextcloud/deck/<branch>/…` |
| `deck-branches/` | `info.xml` and `routes.php` of every Deck branch, plus `Card.php` / `CardService.php` per branch (used to compare signatures) | same |
| `nc-stable32/` | Selected Nextcloud 32 server files: AppFramework (container, dispatcher, middleware, security), session, accounts/profile, `IDateTimeZone`, request, `info.xsd`, plus the file listings `paths-*.txt` (Nextcloud 30/32/33) and `deck-*.txt` (Deck 1.14/1.16/1.17) | `raw.githubusercontent.com/nextcloud/server/stable32/…`, `api.github.com/repos/nextcloud/server/git/trees/<branch>`, `apps.nextcloud.com/schema/apps/info.xsd` |
| `nc-stable30/`, `nc-stable33/` | A few Nextcloud 30 / 33 public API files used for version comparison | same |
| `branches-stable30/`, `branches-stable31/`, `branches-stable33/` | `lib/private/Accounts/AccountManager.php` (profile field validation) and `lib/private/User/Session.php` (session validation) of Nextcloud 30 / 31 / 33 | same |

Not copied on purpose: the raw `git/trees` JSON responses (about 13 MB) — the extracted `.txt` listings contain the same paths.

## Which file proves which fact

| Fact (document) | File to look at |
| --- | --- |
| Deck has native done / undone (01 §5, 02 §4) | `deck-stable32/lib/Service/CardService.php` (`done()`, `undone()`), `deck-branches/routes/*.routes.php` |
| Deck permission model and how the acting user is resolved (04 §3) | `deck-stable32/lib/Service/PermissionService.php`, `deck-stable32/lib/Service/BoardService.php` |
| Deck's own "cards for user" query, copied for the list endpoint (04 §16) | `deck-stable32/lib/Db/CardMapper.php` (`findToMeOrNotAssignedCards`, `queryCardsByBoards`) |
| Deck table and column names (`deck_cards`, `deck_assigned_users`, `a.participant`, `a.type`, …) | `deck-stable32/lib/Db/CardMapper.php`, `deck-stable32/lib/Db/AssignmentMapper.php` |
| Deck exception hierarchy (04 §16 notes) | `deck-stable32/lib/StatusException.php`, `NoPermissionException.php`, `BadRequestException.php`, `NotFoundException.php` |
| Controller is built before middleware; `userId` comes from the session (04 §3) | `nc-stable32/lib/private/AppFramework/App.php`, `Http/Dispatcher.php`, `DependencyInjection/DIContainer.php` |
| Middleware order and exception flow (04 §3) | `nc-stable32/lib/private/AppFramework/DependencyInjection/DIContainer.php`, `Middleware/MiddlewareDispatcher.php` |
| CSRF / public page / admin checks (04 §3, 05 §1) | `nc-stable32/lib/private/AppFramework/Middleware/Security/SecurityMiddleware.php` |
| `IUserSession::setUser()` writes the session; `setVolatileActiveUser()` does not (04 §3) | `nc-stable32/lib/public/IUserSession.php`, `lib/private/User/Session.php`, `lib/private/Session/Internal.php` |
| A replayed session cookie does not log in (06, to be written) | `nc-stable32/lib/private/User/Session.php` (`getUser()`, `validateSession()`, `validateToken()`), `branches-stable30/…`, `branches-stable31/…`, `branches-stable33/…` (same file per version), `nc-stable32/lib/private/Session/CryptoWrapper.php` |
| Profile field "X (formerly Twitter)" validation (03 §2) | `nc-stable32/lib/private/Accounts/AccountManager.php` (`sanitizePropertyTwitter`), `branches-stable30/…`, `branches-stable31/…`, `branches-stable33/…` |
| Profile data table `accounts_data(uid, name, value)` and `searchUsers()` (03 §2) | `nc-stable32/lib/private/Accounts/AccountManager.php` |
| Basic auth is treated as a login attempt (06, to be written) | `nc-stable32/lib/base.php` (`handleLogin`, `tryBasicAuthLogin`) |
| `info.xml` element order and allowed elements (04 §4) | `nc-stable32/info.xsd` |
| Class existence per version | `nc-stable32/paths-stable30.txt`, `paths-stable32.txt`, `paths-stable33.txt`, `deck-stable30.txt`, `deck-stable32.txt`, `deck-stable33.txt` |

The path listings are also used by `../tools/check_imports.php` (see `../tools/run_checks.php`).
