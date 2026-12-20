# 05 — Admin settings page

The page lives under **Settings → Administration → Deck Bot API** and is the only user interface of the app. It has two jobs:

1. Create and revoke **bot tokens** (the "user/pass for the API").
2. Configure what **"Not done"** writes on a card.

It is built like the admin pages of the sample apps: two small PHP classes registered in `info.xml`, a nearly empty template, and plain browser JavaScript — no npm, no build step.

```
┌─ Administration ──────────────────────────────────────────────────────────┐
│ Groupware  Basic settings  Sharing  ...  Deck Bot API                      │
├───────────────────────────────────────────────────────────────────────────┤
│ Deck Bot API                                                              │
│ Lets a Bale or Telegram bot list the Deck cards of a person and report    │
│ them as done or not done.                                                 │
│                                                                           │
│ "Not done" reports                                                        │
│ Comment added to the card. Placeholders: {user}, {uid}, {provider}, ...   │
│ ┌───────────────────────────────────────────────────────────────────────┐ │
│ │ ❌ Reported as **not done** via {provider} by {user} on {datetime} UTC.│ │
│ └───────────────────────────────────────────────────────────────────────┘ │
│ Label to attach (empty switches the label off)                            │
│ ┌───────────────────────────────┐  Label color  ▮  ☑ Also clear the done  │
│ │ Not done                      │                state of the card        │
│ └───────────────────────────────┘                                           │
│ [ Save ]                                                                   │
│                                                                           │
│ Bot tokens                                                                │
│ One token per bot. Send it as "Authorization: Bearer <token>". ...        │
│ ┌──────────┬──────┬─────────────┬──────────────┬──────────┬────────┬────┐ │
│ │ Name     │ Key  │ Created by  │ Last used    │ Expires  │ Status │    │ │
│ │ bale-bot │ …7Qkz│ admin       │ 2026-12-19 … │ never    │ active │Rev.│ │
│ └──────────┴──────┴─────────────┴──────────────┴──────────┴────────┴────┘ │
│ ┌──────────────────┐ ┌───────┐                                              │
│ │ for example: ... │ │ days  │  [ Create token ]                            │
│ └──────────────────┘ └───────┘                                              │
│ ┌───────────────────────────────────────────────────────────────────────┐ │
│ │ Copy this token now – it will not be shown again:                      │ │
│ │ ┌──────────────────────────────────────────────────┐  [ Copy ]        │ │
│ └───────────────────────────────────────────────────────────────────────┘ │
└───────────────────────────────────────────────────────────────────────────┘
```

## 1. `lib/Controller/AdminApiController.php`

OCS routes: the browser calls them with the header `OCS-APIRequest: true`; Nextcloud then requires a logged-in **administrator** (no `#[NoAdminRequired]`) and skips the CSRF check (not possible for another web site, because of the header).

Request parameters are untyped and checked by hand, like in the bot controller.

#### `lib/Controller/AdminApiController.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Controller;

use OCA\Deckbot\AppInfo\Application;
use OCA\Deckbot\Exceptions\BotApiException;
use OCA\Deckbot\Service\IdentityService;
use OCA\Deckbot\Service\SettingsService;
use OCA\Deckbot\Service\TokenService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\App\IAppManager;
use OCP\IRequest;

/**
 * Endpoints behind the admin settings page (Settings → Administration → Deck Bot API).
 *
 * There is no #[NoAdminRequired] here on purpose: without it Nextcloud requires a logged-in administrator.
 * As OCS routes the endpoints are also safe against cross-site requests: the browser must send the
 * header "OCS-APIRequest: true", which other web sites cannot do.
 */
class AdminApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private SettingsService $settings,
		private TokenService $tokens,
		private IAppManager $appManager,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Everything the page needs to render itself. */
	public function settings(): DataResponse {
		$deckInstalled = $this->appManager->isInstalled('deck');
		return new DataResponse([
			'settings' => $this->settings->getAll(),
			'deck' => [
				'installed' => $deckInstalled,
				'enabled' => $this->appManager->isEnabledForAnyone('deck'),
				'version' => $deckInstalled ? $this->appManager->getAppVersion('deck') : null,
			],
			'identity' => [
				'profileFieldLabel' => 'X (formerly Twitter)',
				'profileProperty' => IdentityService::PROFILE_PROPERTY,
			],
		]);
	}

	public function updateSettings($notDoneCommentTemplate, $notDoneLabelTitle, $notDoneLabelColor, $notDoneClearDone, $notifierUrl): DataResponse {
		try {
			$settings = $this->settings->update([
				SettingsService::KEY_NOT_DONE_COMMENT => $notDoneCommentTemplate,
				SettingsService::KEY_NOT_DONE_LABEL_TITLE => $notDoneLabelTitle,
				SettingsService::KEY_NOT_DONE_LABEL_COLOR => $notDoneLabelColor,
				SettingsService::KEY_NOT_DONE_CLEAR_DONE => $notDoneClearDone,
				SettingsService::KEY_NOTIFIER_URL => $notifierUrl,
			]);
		} catch (BotApiException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_BAD_REQUEST);
		}
		return new DataResponse(['settings' => $settings]);
	}

	public function tokens(): DataResponse {
		return new DataResponse(['tokens' => $this->tokenList()]);
	}

	public function createToken($name, $expiresInDays = null): DataResponse {
		$expiresAt = null;
		if ($expiresInDays !== null && $expiresInDays !== '') {
			if (!is_numeric($expiresInDays) || (int)$expiresInDays < 1 || (int)$expiresInDays > 3650) {
				return new DataResponse(['message' => 'Expiry must be a number of days between 1 and 3650, or empty.'], Http::STATUS_BAD_REQUEST);
			}
			$expiresAt = time() + (int)$expiresInDays * 86400;
		}

		try {
			$created = $this->tokens->create((string)$name, $this->userId, $expiresAt);
		} catch (BotApiException $e) {
			return new DataResponse(['message' => $e->getMessage()], $e->getHttpStatus());
		}

		// The only moment at which the secret leaves the server.
		return new DataResponse(['secret' => $created['secret'], 'tokens' => $this->tokenList()]);
	}

	public function revokeToken(int $tokenId): DataResponse {
		try {
			$this->tokens->revoke($tokenId);
		} catch (BotApiException $e) {
			return new DataResponse(['message' => $e->getMessage()], Http::STATUS_NOT_FOUND);
		}
		return new DataResponse(['tokens' => $this->tokenList()]);
	}

	/** @return array<int, array> */
	private function tokenList(): array {
		$list = [];
		foreach ($this->tokens->listAll() as $token) {
			$list[] = $token->jsonSerialize();
		}
		return $list;
	}
}
```

## 2. `lib/Settings/AdminSection.php`

The entry in the left navigation of the administration area.

#### `lib/Settings/AdminSection.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Settings;

use OCA\Deckbot\AppInfo\Application;
use OCP\IL10N;
use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class AdminSection implements IIconSection {
	public function __construct(
		private IL10N $l10n,
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10n->t('Deck Bot API');
	}

	public function getIcon(): string {
		return $this->urlGenerator->imagePath(Application::APP_ID, 'app-dark.svg');
	}

	public function getPriority(): int {
		return 80;
	}
}
```

## 3. `lib/Settings/AdminSettings.php`

Loads the script and passes the two endpoint URLs to the page. They are built by PHP so the JavaScript needs no global objects (`OC`, `OCP`) and works in a sub-directory installation too.

#### `lib/Settings/AdminSettings.php`

```php
<?php
declare(strict_types=1);

namespace OCA\Deckbot\Settings;

use OCA\Deckbot\AppInfo\Application;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class AdminSettings implements ISettings {
	public function __construct(
		private IURLGenerator $urlGenerator,
	) {
	}

	public function getForm(): TemplateResponse {
		Util::addScript(Application::APP_ID, 'deckbot-admin');
		Util::addStyle(Application::APP_ID, 'deckbot-admin');

		$base = $this->urlGenerator->getAbsoluteURL('/ocs/v2.php/apps/' . Application::APP_ID . '/api/v1/admin');
		return new TemplateResponse(Application::APP_ID, 'admin', [
			'endpoints' => [
				'settings' => $base . '/settings',
				'tokens' => $base . '/tokens',
			],
		], TemplateResponse::RENDER_AS_BLANK);
	}

	public function getSection(): string {
		return Application::APP_ID;
	}

	public function getPriority(): int {
		return 80;
	}
}
```

## 4. `templates/admin.php`

#### `templates/admin.php`

```php
<?php
use OCA\Deckbot\AppInfo\Application;
?>

<div id="<?php p(Application::APP_ID); ?>-admin" class="section"
     data-endpoints="<?php p(json_encode($_['endpoints'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); ?>"></div>
```

## 5. `js/deckbot-admin.js`

No frameworks, no build step. It reads the endpoint URLs from the `data-endpoints` attribute, fetches settings and tokens through the OCS endpoints and renders the page with `document.createElement` (never with `innerHTML`, so a token name cannot inject HTML).

#### `js/deckbot-admin.js`

```js
/**
 * Admin settings page of the Deck Bot API app.
 * Plain browser JavaScript, no build step. Talks to the OCS endpoints of the app.
 */
(function () {
	'use strict';

	const root = document.getElementById('deckbot-admin');
	if (!root) {
		return;
	}
	const endpoints = JSON.parse(root.dataset.endpoints || '{}');

	/** Creates a DOM element: el('button', { class: 'primary', text: 'Save', onclick: fn }, [children]). */
	function el(tag, attributes, children) {
		const node = document.createElement(tag);
		Object.entries(attributes || {}).forEach(function (entry) {
			const name = entry[0];
			const value = entry[1];
			if (name === 'class') {
				node.className = value;
			} else if (name === 'text') {
				node.textContent = value;
			} else if (name === 'value') {
				node.value = value;
			} else if (name === 'checked') {
				node.checked = Boolean(value);
			} else if (name.indexOf('on') === 0) {
				node.addEventListener(name.slice(2), value);
			} else {
				node.setAttribute(name, value);
			}
		});
		(children || []).forEach(function (child) {
			if (child !== null && child !== undefined) {
				node.append(child);
			}
		});
		return node;
	}

	/** Calls an OCS endpoint and returns its `data`. Throws an Error with a readable message otherwise. */
	async function request(url, options) {
		const response = await fetch(url, Object.assign({
			headers: {
				'OCS-APIRequest': 'true',
				'Accept': 'application/json',
				'Content-Type': 'application/json',
			},
		}, options || {}));
		let body = null;
		try {
			body = await response.json();
		} catch (error) {
			// not JSON, for example a plain error page from Nextcloud
		}
		if (!response.ok) {
			const meta = body && body.ocs && body.ocs.meta;
			throw new Error((meta && meta.message) || (body && body.message) || (response.status + ' ' + response.statusText));
		}
		return body.ocs.data;
	}

	function formatDate(iso) {
		return iso ? new Date(iso).toLocaleString() : 'never';
	}

	// ------------------------------------------------------------------ settings part

	const state = { settings: null, deck: null };
	const settingsBox = document.createElement('div');
	const settingsStatus = el('p', { class: 'deckbot-status' });
	let commentInput;
	let labelTitleInput;
	let labelColorInput;
	let clearDoneInput;
	let notifierUrlInput;

	function renderSettings() {
		const s = state.settings;
		commentInput = el('textarea', { id: 'deckbot-comment', class: 'deckbot-input', rows: '3', value: s.not_done_comment_template });
		labelTitleInput = el('input', { id: 'deckbot-label-title', class: 'deckbot-input', type: 'text', value: s.not_done_label_title, placeholder: 'empty = no label' });
		labelColorInput = el('input', { id: 'deckbot-label-color', type: 'color', value: '#' + (s.not_done_label_color || 'CC0000') });
		clearDoneInput = el('input', { id: 'deckbot-clear-done', type: 'checkbox', checked: s.not_done_clear_done === '1' });
		notifierUrlInput = el('input', { id: 'deckbot-notifier-url', class: 'deckbot-input', type: 'url', value: s.notifier_url_template, placeholder: 'https://…/webservice.php?bale_id={bale_id}&text={text}' });

		settingsBox.replaceChildren(
			el('h3', { text: '"Not done" reports' }),
			el('label', { for: 'deckbot-comment', class: 'deckbot-label', text: 'Comment added to the card. Placeholders: {user}, {uid}, {provider}, {datetime}, {note} (the text the person sends; left out of the template = the note is added below the comment)' }),
			commentInput,
			el('label', { for: 'deckbot-label-title', class: 'deckbot-label', text: 'Label to attach to the card (empty switches the label off)' }),
			labelTitleInput,
			el('div', { class: 'deckbot-row' }, [
				el('label', { for: 'deckbot-label-color', text: 'Label color' }),
				labelColorInput,
				clearDoneInput,
				el('label', { for: 'deckbot-clear-done', text: 'Also clear the done state of the card' }),
			]),
			el('label', { for: 'deckbot-notifier-url', class: 'deckbot-label', text: 'Webservice of the bot that sends a message to a Bale user (empty = off). Placeholders: {bale_id}, {text}' }),
			notifierUrlInput,
			el('button', { class: 'button primary', onclick: saveSettings, text: 'Save' }),
			settingsStatus,
		);
	}

	async function saveSettings() {
		settingsStatus.textContent = 'Saving…';
		try {
			const data = await request(endpoints.settings, {
				method: 'PUT',
				body: JSON.stringify({
					notDoneCommentTemplate: commentInput.value,
					notDoneLabelTitle: labelTitleInput.value.trim(),
					notDoneLabelColor: labelColorInput.value.replace('#', ''),
					notDoneClearDone: clearDoneInput.checked ? '1' : '0',
					notifierUrl: notifierUrlInput.value.trim(),
				}),
			});
			state.settings = data.settings;
			renderSettings();
			settingsStatus.textContent = 'Saved.';
		} catch (error) {
			settingsStatus.textContent = error.message;
		}
	}

	// ------------------------------------------------------------------ token part

	const tokensBox = document.createElement('div');
	const tokensStatus = el('p', { class: 'deckbot-status' });

	function tokenRow(token) {
		const revoke = token.status === 'active'
			? el('button', { class: 'button error', onclick: () => revokeToken(token), text: 'Revoke' })
			: null;
		return el('tr', {}, [
			el('td', { text: token.name }),
			el('td', { text: '…' + token.tokenHint }),
			el('td', { text: token.createdBy || '' }),
			el('td', { text: formatDate(token.lastUsedAt) }),
			el('td', { text: formatDate(token.expiresAt) }),
			el('td', { text: token.status }),
			el('td', {}, [revoke]),
		]);
	}

	function secretBox(secret) {
		return el('div', { class: 'deckbot-secret' }, [
			el('strong', { text: 'Copy this token now – it will not be shown again:' }),
			el('div', { class: 'deckbot-row' }, [
				el('input', { class: 'deckbot-input', type: 'text', readonly: 'readonly', value: secret, onfocus: (event) => event.target.select() }),
				el('button', { class: 'button', onclick: () => navigator.clipboard.writeText(secret), text: 'Copy' }),
			]),
		]);
	}

	/** Draws the token table; shows the new secret once when one is given. */
	function renderTokens(tokens, secret) {
		const nameInput = el('input', { type: 'text', class: 'deckbot-input', placeholder: 'for example: bale-bot' });
		const daysInput = el('input', { type: 'number', min: '1', max: '3650', class: 'deckbot-input deckbot-input--small', placeholder: 'days' });
		const rows = tokens.map(tokenRow);

		tokensBox.replaceChildren(
			el('h3', { text: 'Bot tokens' }),
			el('p', { class: 'deckbot-hint', text: 'One token per bot. The bot sends it as "Authorization: Bearer <token>". A new token works immediately; a revoked one stops working immediately.' }),
			el('table', { class: 'grid' }, [
				el('thead', {}, [el('tr', {}, ['Name', 'Key', 'Created by', 'Last used', 'Expires', 'Status', ''].map((title) => el('th', { text: title })))]),
				el('tbody', {}, rows.length > 0 ? rows : [el('tr', {}, [el('td', { colspan: '7', text: 'No tokens yet.' })])]),
			]),
			el('div', { class: 'deckbot-row' }, [
				nameInput,
				daysInput,
				el('button', { class: 'button primary', onclick: () => createToken(nameInput, daysInput), text: 'Create token' }),
			]),
			tokensStatus,
			secret ? secretBox(secret) : null,
		);
	}

	async function createToken(nameInput, daysInput) {
		tokensStatus.textContent = 'Creating…';
		const body = { name: nameInput.value.trim() };
		if (daysInput.value) {
			body.expiresInDays = parseInt(daysInput.value, 10);
		}
		try {
			const data = await request(endpoints.tokens, { method: 'POST', body: JSON.stringify(body) });
			renderTokens(data.tokens, data.secret);
			tokensStatus.textContent = '';
		} catch (error) {
			tokensStatus.textContent = error.message;
		}
	}

	async function revokeToken(token) {
		if (!window.confirm('Revoke the token "' + token.name + '"? The bot that uses it stops working immediately.')) {
			return;
		}
		try {
			const data = await request(endpoints.tokens + '/' + token.id, { method: 'DELETE' });
			renderTokens(data.tokens, null);
			tokensStatus.textContent = 'Token revoked.';
		} catch (error) {
			tokensStatus.textContent = error.message;
		}
	}

	// ------------------------------------------------------------------ start

	async function load() {
		try {
			const results = await Promise.all([request(endpoints.settings), request(endpoints.tokens)]);
			state.settings = results[0].settings;
			state.deck = results[0].deck;

			const warning = state.deck && !state.deck.enabled
				? el('p', { class: 'deckbot-warning', text: 'The Deck app is not enabled. The bot API cannot work without it.' })
				: null;
			root.replaceChildren(
				el('h2', { text: 'Deck Bot API' }),
				el('p', { text: 'Lets a Bale or Telegram bot list the Deck cards of a person and report them as done or not done.' }),
				warning,
				settingsBox,
				tokensBox,
			);
			renderSettings();
			renderTokens(results[1].tokens, null);
		} catch (error) {
			root.textContent = 'Could not load the settings: ' + error.message;
		}
	}

	load();
})();
```

## 6. `css/deckbot-admin.css`

#### `css/deckbot-admin.css`

```css
#deckbot-admin .deckbot-label {
	display: block;
	margin-top: 12px;
}

#deckbot-admin .deckbot-input {
	width: 100%;
	max-width: 640px;
}

#deckbot-admin .deckbot-input--small {
	width: 110px;
}

#deckbot-admin .deckbot-row {
	display: flex;
	flex-wrap: wrap;
	gap: 8px;
	align-items: center;
	margin: 8px 0;
}

#deckbot-admin .deckbot-status {
	min-height: 1.4em;
	color: var(--color-text-maxcontrast);
}

#deckbot-admin .deckbot-hint {
	color: var(--color-text-maxcontrast);
}

#deckbot-admin .deckbot-warning {
	color: var(--color-error);
	font-weight: bold;
}

#deckbot-admin .deckbot-secret {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: 12px;
	margin: 12px 0;
}

#deckbot-admin table.grid {
	margin: 8px 0;
}

#deckbot-admin th,
#deckbot-admin td {
	padding: 4px 12px 4px 0;
	text-align: left;
}
```

## 7. Icons

The section entry uses `app-dark.svg`; `app.svg` is the app icon (not required, but every app has one).

#### `img/app-dark.svg`

```svg
<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 32 32">
  <rect x="3" y="5" width="26" height="22" rx="3" fill="none" stroke="#000000" stroke-width="2"/>
  <line x1="8" y1="11" x2="18" y2="11" stroke="#000000" stroke-width="2" stroke-linecap="round"/>
  <path d="M10 18.5l4 4 8-9" fill="none" stroke="#000000" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
</svg>
```

#### `img/app.svg`

```svg
<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32" viewBox="0 0 32 32">
  <rect x="3" y="5" width="26" height="22" rx="3" fill="none" stroke="#ffffff" stroke-width="2"/>
  <line x1="8" y1="11" x2="18" y2="11" stroke="#ffffff" stroke-width="2" stroke-linecap="round"/>
  <path d="M10 18.5l4 4 8-9" fill="none" stroke="#ffffff" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/>
</svg>
```

## 8. What the administrator does with the page

| Task | Steps |
| --- | --- |
| Create a bot token | Enter a name (e.g. `bale-bot`), optionally a lifetime in days, **Create token**, copy the secret from the grey box. It is not stored and cannot be shown again; if it is lost, revoke the token and create a new one. |
| Roll a token (suspected leak) | Create a second token, put it into the bot, then revoke the old one. Tokens are independent, so there is no downtime. |
| Revoke a token | **Revoke** in the row. The bot gets `401 invalid_token` from the next request on. |
| Configure "Not done" | Edit the comment template (placeholders `{user}`, `{uid}`, `{provider}`, `{datetime}`), optionally enter a label title such as `Not done`, choose its color, decide whether the done state should be cleared, **Save**. |
| Link a staff member | The administrator cannot do it here in version 1 — each user enters their Bale ID in Settings → Personal info → X (formerly Twitter), see [03](03-identity-mapping.md). |

Deliberately missing in version 1: a list of linked Bale IDs and an approval workflow (`deckbot_identities` table, Phase 3).
