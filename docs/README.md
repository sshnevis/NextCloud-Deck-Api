# Deck Bot Module — documentation

Design and implementation documentation for **`deckbot`**, a small Nextcloud app that exposes a token-protected JSON API on top of the **Deck** app so that a Bale (or Telegram) bot can show a person their cards and let them report a card as **done** or **not done**.

Last updated: 2026-12-20 · Status: documents 01–07 written and reviewed for consistency; the app exists as real code in `deckbot/` (source of truth), is installed and enabled on the owner's server and passed the smoke matrix as far as one account allows; the bot is specified in document 08 (not implemented yet) — see [HANDOFF](HANDOFF.md) · Documents are in English by convention.

**Starting a new session? Read [`HANDOFF.md`](HANDOFF.md) first.** It contains everything the first session found out, the exact state of work, the open questions and a ready-to-use prompt.

## Reading order

| # | Document | Purpose | State |
| --- | --- | --- | --- |
| — | [Handoff](HANDOFF.md) | All research findings, state of work, open items, prompt for the next session | done |
| 01 | [Overview](01-overview.md) | Goal, scope, architecture, flows, design decisions, open questions | done |
| 02 | [Bot API contract](02-bot-api.md) | Every endpoint, header, field and error code | done |
| 03 | [Identity mapping](03-identity-mapping.md) | How a Bale ID is matched to a Nextcloud account | done |
| 04 | [Module implementation](04-module-implementation.md) | File tree and reference PHP code of the core | done |
| 05 | [Admin settings page](05-admin-settings-page.md) | Admin page: tokens and settings | done |
| 06 | [Security](06-security.md) | Credentials, attacks and mitigations, impersonation side effects, obligations for the bot, go-live checklist | done |
| 07 | [Deployment and testing](07-deployment-and-testing.md) | Install, test data, 23-row smoke matrix, troubleshooting, Runner test plan, assumptions A1–A12 | done |
| 08 | [The Bale bot](08-bale-bot.md) | The program on the other side: webhook (and polling), identity rules, handler, note prompt, double-tap protection, Persian texts and error messages, configuration, deployment, test plan — with tested reference PHP code | written 2026-12-20, bot not implemented |

Where 08 and the earlier documents disagree about **how the bot receives updates**, 08 is current: the owner chose a **webhook** on 2026-12-20 (documents 01, 06, 07 and the HANDOFF fact tables still say "recommendation: long polling" from the first session; 08 explains how the webhook is protected and keeps the polling loop as the fallback).

Related material in this repository:

- [`docs/Bale-Api.md`](../Bale-Api.md) — Bale Bot API reference (used for the bot-side notes).
- `docs/RobotTest/test.php` — a local "chat simulator" page from an earlier bot; the **Runner** (`Runner/` at the repository root) follows the same idea.
- `docs/NextCloudDeckApiSamples/`, `docs/NextCloudModuleSamples/` — third-party reference projects (ignored by git).

## Tools and research material

| Folder | Content |
| --- | --- |
| [`tools/`](tools/) | `run_checks.php` (runs everything below), `extract_reference.php` (writes the code blocks of 04/05 into real files), `check_imports.php` (checks imported `OCP\…` / `OCA\Deck\…` classes against the saved file trees), `check_links.php` (links and anchors of the documents, error codes of 02 thrown in 04, endpoints of 02 routed in 04) |
| [`research/`](research/README.md) | Third-party source excerpts and file trees of Nextcloud 30–33 and Deck 1.14–1.17, kept only to verify facts (ignored by git) |

Run all automated checks on the reference code:

```bash
cd "C:/xampp/htdocs/NextCloud-Deck-Api/docs/DeckBotModule" && /c/xampp/php/php.exe tools/run_checks.php
```

Current result: **ALL CHECKS PASSED** — 27 files extracted, 22 PHP files pass `php -l` (PHP 8.2), JavaScript syntax OK, `appinfo/info.xml` valid against the Nextcloud app schema, 58 imported framework/Deck classes exist in every supported version, documentation consistency OK (54 links, 16 anchors, 17 error codes, 7 endpoints).

## How the facts in these documents were verified

Everything that is stated as a fact about Nextcloud or Deck was read in the source code of these versions (branches of `nextcloud/server` and `nextcloud/deck`):

| Nextcloud | 30 | 31 | 32 | 33 |
| --- | --- | --- | --- | --- |
| Deck | 1.14 | 1.15 | 1.16 | 1.17 |

The PHP code in 04 and 05 is a **reference implementation**: it was syntax-checked with PHP 8.2 and its imports were checked against all supported versions, but it has **not yet been executed on a Nextcloud server**. Document [07](07-deployment-and-testing.md) is the checklist that validates it on the real server (smoke test matrix + assumptions A1–A12); expect small fixes there.

## Conventions used everywhere

| Term | Meaning |
| --- | --- |
| `deckbot` | App id, directory name and database table prefix (`deckbot_…`) |
| `OCA\Deckbot` | PHP namespace of the app |
| bot token (secret) | Random string created by an administrator; the bot sends it with every request |
| Bale ID | Numeric messenger user id of a person in Bale (e.g. `912345678`), **not** a chat id and **not** a username |
| staff member | A Nextcloud user who has cards assigned to them in Deck |
| Runner | Local test page that pretends to be the Bale chat of one hard-coded Bale ID and calls the real API |
| `cloud.example.com` | Placeholder for the Nextcloud base URL |
