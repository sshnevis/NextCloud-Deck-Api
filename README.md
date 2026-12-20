# NextCloud Deck API (`deckbot`)

A small [Nextcloud](https://nextcloud.com) app that exposes a **token-protected JSON API** on top of the **Deck** app, so that a **Bale** (or Telegram) bot can show a person their cards and let them report **done** / **not done** — without opening Nextcloud.

![How deckbot works: a Bale message goes to your bot, the bot calls the deckbot app inside Nextcloud, and deckbot updates Deck as the staff member](docs/images/deckbot-flow.svg)

| Folder | What it is |
| --- | --- |
| *(repository root)* | The Nextcloud app itself: `appinfo/`, `lib/`, `js/`, `css/`, `img/`, `templates/`. Clone or copy the repository into `custom_apps/deckbot/` and enable it. No build step, no composer, no npm. |
| [`docs/`](docs/README.md) | Design and API documentation: [bot API contract](docs/02-bot-api.md), identity mapping, security, deployment, the test matrix and [the Bale bot](docs/08-bale-bot.md) (webhook, commands, Persian texts, reference PHP code). Start with the [README](docs/README.md) or the [HANDOFF](docs/HANDOFF.md). |
| [`deploy/`](deploy/) | Scripts that package the app and install it on a server: a plain Nextcloud or Nextcloud All-in-One (Docker). |
| [`Runner/`](Runner/) | Local chat-simulator page that calls the real API exactly like the bot will (list → card → done / not done / reopen), with an error simulator and a raw-traffic panel. `BotLogic.php` is the conversation logic the bot can reuse. |
| [`docs/Bale-Api.md`](docs/Bale-Api.md) | Bale Bot API reference (used for the bot side). |

## How it works

1. An administrator creates a **bot token** in *Settings → Administration → Deck Bot API*. The secret is shown once; only its SHA-256 hash is stored.
2. Each staff member puts their Bale user id into the profile field **X (formerly Twitter)** (a numeric id passes Nextcloud's validation for that field unchanged).
3. The bot sends both credentials with every request. The app verifies the token, finds the Nextcloud account for the Bale id and **acts as that account** for the request: everything it reads or writes goes through Deck's own PHP services, so Deck's permissions, activity log and notifications stay intact.
4. **Done** sets Deck's native done state; **not done** writes a comment in the staff member's name (optional label, optional clearing of the done state).

## The API in one line each

Base URL `https://<cloud>/index.php/apps/deckbot/api/v1`, headers `Authorization: Bearer <token>` and `X-Bale-User-Id: <bale id>`:

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/ping` | Connectivity and versions (no Bale id needed) |
| `GET` | `/me` | Which Nextcloud account the Bale id is linked to |
| `GET` | `/cards?status=open\|done\|all&limit=50&offset=0` | Cards assigned to the person |
| `GET` | `/cards/{cardId}` | One card: description, attachments, comments |
| `POST` | `/cards/{cardId}/done` | Mark as done (idempotent) |
| `POST` | `/cards/{cardId}/not-done` | Record "not done" (optional `{"note": "…"}`) |
| `POST` | `/cards/{cardId}/reopen` | Undo a mistaken "done" |

Every error is JSON: `{ "error": { "code": "identity_not_linked", "message": "…", "details": {} } }`. The full contract, all card fields and all error codes are in [02-bot-api.md](docs/02-bot-api.md).

```bash
BASE="https://cloud.example.com/index.php/apps/deckbot/api/v1"
curl -s -H "Authorization: Bearer $TOKEN" "$BASE/ping"
curl -s -H "Authorization: Bearer $TOKEN" -H "X-Bale-User-Id: $BALE_ID" "$BASE/cards?status=open"
```

## Install

Requirements: Nextcloud 30–33 with the **Deck** app enabled (NC 30 → Deck 1.14, NC 31 → 1.15, NC 32 → 1.16, NC 33 → 1.17), PHP ≥ 8.1.

| Step | Action |
| --- | --- |
| 1 | Clone this repository (or copy its app folders) into the custom apps folder as `custom_apps/deckbot/`, owned by the web server user. |
| 2 | `occ app:enable deckbot` — creates the tables `deckbot_tokens`, `deckbot_identities`, `deckbot_actions`. |
| 3 | Open *Settings → Administration → Deck Bot API*: adjust the "not done" text, create a token, copy it. |
| 4 | Each staff member enters their Bale id in *Settings → Personal info → X (formerly Twitter)* (digits only). |
| 5 | Check: `curl -i https://<cloud>/index.php/apps/deckbot/api/v1/ping` answers `401 {"error":{"code":"missing_token",…}}` — JSON, not an HTML page. |

Notes for installation:
- **Board permissions:** staff members need **edit** permission on the Deck boards where their cards live so they can mark cards done, not done or reopen them (read-only access can only list/read cards).
- **Web server `Authorization` header:** if a request with a valid `Authorization: Bearer <token>` header still returns `401 missing_token`, the web server or reverse proxy is stripping the header before PHP sees it (on Apache with PHP-FPM/CGI, enable `CGIPassAuth On`).

To deploy from a workstation over SSH, copy [`deploy/server.env.example`](deploy/server.env.example) to `.secrets/server.env`, fill it in and run [`deploy/deploy.sh`](deploy/deploy.sh) (details in the script header; `deploy/deploy.sh --status` shows what the server has). The app was installed this way on a **Nextcloud All-in-One** installation: the files go into the `custom_apps` volume of the Nextcloud container and `occ` runs through `docker exec` — `deploy/deploy.sh` handles both that and a plain installation. Uninstall: `occ app:disable deckbot` → `occ app:uninstall deckbot`, or `deploy/deploy.sh --remove` for the files; Deck data is never touched by the app's own tables.

## Test it without the bot: the Runner

Copy `Runner/config.example.php` to `Runner/config.php` (git-ignored) and fill in the Nextcloud URL, a bot token and your own Bale id. `Runner/index.php` on a local PHP server (for example XAMPP: `http://localhost/NextCloud-Deck-Api/Runner/`, answers only to localhost) then behaves like the Bale chat — "my tasks", card buttons, **Done** / **Not done** / **Reopen** — with switches that simulate every error (no / wrong token, missing / invalid / unknown Bale id, cookie replay) and a panel that shows every request and response with the token masked. Details: [07, section 6](docs/07-deployment-and-testing.md#6-runner--the-local-bot-test-page).

The API can also be exercised with `curl` as shown in [02-bot-api.md, section 6](docs/02-bot-api.md#6-examples) and the smoke matrix in [07-deployment-and-testing.md, section 4](docs/07-deployment-and-testing.md#4-smoke-test-matrix).

## Repository hygiene

- **Never commit secrets.** The repository is public. Real values live in git-ignored files on your machine only: `.secrets/server.env` (SSH credentials, installation settings, your Nextcloud account and Bale id) and later `Runner/config.php` (bot token, Bale id).
- Activate the local pre-commit hook once per clone — it refuses commits that contain a value from those files, a bot token, a private key or an API key (self-test: `.githooks/pre-commit-selftest.sh`):

  ```bash
  git config core.hooksPath .githooks
  ```

- `docs/RobotTest/` (chat simulator of an earlier bot, contains real Bale ids), `docs/NextCloudDeckApiSamples/`, `docs/NextCloudModuleSamples/` and `docs/research/*/` are reference material that stays out of the repository (see [`.gitignore`](.gitignore)).

## Status

Designed and source-verified against Nextcloud 30–33 and Deck 1.14–1.17. **Installed and enabled on a real server on 2026-12-20** (Nextcloud 32.0.4 All-in-One, Deck 1.16.3, PHP 8.3, PostgreSQL): the migration created the three tables and `/ping` answers `401 missing_token` as designed. The smoke matrix passed as far as one account and a live workspace allow (rows 1–17, 19, 22, 23; four app defects found and fixed; rows needing a second account or disabling things were not run), and the Runner is built and walked against the real server. Results are in [07-deployment-and-testing.md](docs/07-deployment-and-testing.md#results-on-the-first-server-2026-12-20); the complete state and the next steps are in the [HANDOFF](docs/HANDOFF.md) (sections 14 and 18).

The Bale bot itself is a separate PHP program on another machine. It is **specified, not written yet**: [08-bale-bot.md](docs/08-bale-bot.md) is the complete description — webhook (with long polling as the fallback), private chats only, commands and inline keyboards, the note prompt before "not done", double-tap protection, Persian texts for every reply and error, configuration, deployment and a test plan — together with reference PHP code that was run against a mock of this API. It reuses [`Runner/BotLogic.php`](Runner/BotLogic.php) and [`Runner/DeckBotClient.php`](Runner/DeckBotClient.php) unchanged where possible.

## Licence

**GNU Affero General Public License, version 3 or later.** The full text is in [`LICENSE`](LICENSE). It is the licence the app declares in [`appinfo/info.xml`](appinfo/info.xml) (`<licence>agpl</licence>`), the same licence Nextcloud itself uses.

Practical consequence for a company installation: the app may be installed, used and modified freely. If it is modified and people use the modified version over a network, the modified source code has to be offered to them under the same licence. (Informal note — only the licence text counts.)
