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
		// Keys of SettingsService::DEFAULTS: the API answers with the stored keys, not with the names of the PUT body.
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

	// ------------------------------------------------------------------ setup part

	/** One step of the setup guide: el('li', {}, ['text or node', …]). */
	function step() {
		return el('li', {}, Array.prototype.slice.call(arguments));
	}

	/** A monospace code chip, so URLs and headers stand out from the surrounding text. */
	function code(text) {
		return el('code', { class: 'deckbot-code', text: text });
	}

	function renderSetup(deck, identity) {
		const items = [];
		if (deck && !deck.enabled) {
			items.push(el('li', {}, [
				'Enable the ', el('strong', { text: 'Deck' }), ' app. The bot API cannot work without it.',
			]));
		}
		items.push(
			step(
				'Each user who wants to talk to the bot opens their ',
				el('strong', { text: 'personal settings → Personal info' }),
				' and puts their Bale user id (2–15 digits, the messenger ',
				code('from.id'),
				', not a username) into the profile field ',
				el('strong', { text: 'X (formerly Twitter)' }),
				'. Without it the API answers ',
				code('identity_not_linked'),
				'.',
			),
			step(
				'Below on this page, create a ',
				el('strong', { text: 'bot token' }),
				' and copy the secret shown once. It never appears again.',
			),
			step(
				'Give the bot the base URL ',
				code(String(endpoints.base || '')),
				' — one token per bot, sent as ',
				code('Authorization: Bearer <token>'),
				'.',
			),
			step(
				'The bot must send the person\'s Bale id in the header ',
				code('X-Bale-User-Id'),
				' on every request except ',
				code('GET /ping'),
				'.',
			),
			step(
				'Test the connection: ',
				code('GET /ping'),
				' answers without a Bale id, ',
				code('GET /me'),
				' should return the linked user.',
			),
			step(
				'Optional: fill in the ',
				el('strong', { text: 'webservice URL' }),
				' below (' + code('{bale_id}') + ' and ' + code('{text}') + ' placeholders) so the server messages the person on Bale when a card is assigned to them.',
			),
		);

		/** The bot API of this app, one endpoint per row (paths relative to the base URL). */
		function renderEndpoints() {
			const rows = [
				['GET /ping', 'Connectivity check — the only call without a Bale id header.'],
				['GET /me', 'The Nextcloud user linked to the caller\'s Bale id.'],
				['GET /cards', 'The caller\'s assigned cards; filter with ?status=open or ?status=done.'],
				['GET /cards/{cardId}', 'One card: title, description, labels, assignees, attachments.'],
				['POST /cards/{cardId}/done', 'Marks a card as done.'],
				['POST /cards/{cardId}/not-done', 'Reports a card as not done: comment, label, done state cleared.'],
				['POST /cards/{cardId}/reopen', 'Moves a done card back to open.'],
			];
			return el('ul', { class: 'deckbot-endpoints' }, rows.map(function (row) {
				return el('li', {}, [code(row[0]), ' — ' + row[1]]);
			}));
		}

		/** One curl example in the help popup: title, the command in a <pre>, a copy button. */
		function exampleBlock(title, command) {
			const status = el('span', { class: 'deckbot-status' });
			return el('div', { class: 'deckbot-example' }, [
				el('div', { class: 'deckbot-row' }, [
					el('strong', { text: title }),
					el('button', {
						class: 'button',
						onclick: () => navigator.clipboard.writeText(command).then(() => { status.textContent = 'Copied.'; }),
						text: 'Copy',
					}),
					status,
				]),
				el('pre', { class: 'deckbot-pre', text: command }),
			]);
		}

		/** The help popup with sample curl requests for /ping, /me and /cards. */
		function openExamples() {
			const base = String(endpoints.base || 'https://cloud.example.com/index.php/apps/deckbot/api/v1');
			const auth = 'curl -s -H "Authorization: Bearer $TOKEN"';

			const close = el('button', { class: 'button', text: 'Close' });
			const modal = el('div', { class: 'deckbot-modal', role: 'dialog', 'aria-modal': 'true' }, [
				el('h3', { text: 'Example requests for developers' }),
				el('p', { class: 'deckbot-hint', text: 'Replace $TOKEN with a bot token from this page and $BALE with the person\'s Bale user id.' }),
				el('pre', { class: 'deckbot-pre', text: 'BASE="' + base + '"\nTOKEN="…"\nBALE="912345678"' }),
				exampleBlock('/ping — connectivity check, no Bale id needed', auth + ' "$BASE/ping"'),
				exampleBlock('/me — which Nextcloud user the Bale id resolves to', auth + ' -H "X-Bale-User-Id: $BALE" "$BASE/me"'),
				exampleBlock('/cards — the person\'s open cards', auth + ' -H "X-Bale-User-Id: $BALE" "$BASE/cards?status=open"'),
				close,
			]);
			const overlay = el('div', { class: 'deckbot-modal-overlay' }, [modal]);

			function closePopup() {
				overlay.remove();
				document.removeEventListener('keydown', onKey);
			}
			function onKey(event) {
				if (event.key === 'Escape') {
					closePopup();
				}
			}
			close.addEventListener('click', closePopup);
			overlay.addEventListener('click', (event) => {
				if (event.target === overlay) {
					closePopup();
				}
			});
			document.addEventListener('keydown', onKey);
			document.body.append(overlay);
		}

		return el('div', { class: 'deckbot-setup' }, [
			el('h3', { text: 'Setup — what to do after installing this app' }),
			el('ol', { class: 'deckbot-setup-steps' }, items),
			el('h4', { text: 'Webservices this app offers' }),
			el('p', { class: 'deckbot-hint', text: 'Relative to the base URL above; every call needs the bot token, every call except /ping the X-Bale-User-Id header.' }),
			renderEndpoints(),
			el('p', {}, [el('button', { class: 'button', onclick: openExamples, text: 'Example requests for developers' })]),
		]);
	}

	// ------------------------------------------------------------------ linked accounts part

	/** Read-only table of the accounts that filled the X (formerly Twitter) profile field. */
	function renderIdentities(identities) {
		const rows = identities.map(function (entry) {
			const badges = [];
			if (!entry.enabled) {
				badges.push(el('span', { class: 'deckbot-warning', text: 'account disabled' }));
			}
			if (!entry.valid) {
				badges.push(el('span', { class: 'deckbot-warning', text: 'invalid or duplicate Bale id' }));
			}
			return el('tr', {}, [
				el('td', {}, [el('img', { class: 'deckbot-avatar', src: entry.avatarUrl, alt: '', width: '32', height: '32' })]),
				el('td', { text: entry.displayName }),
				el('td', { text: entry.email || '' }),
				el('td', { text: entry.externalId }),
				el('td', {}, badges),
			]);
		});
		return el('div', { class: 'deckbot-identities' }, [
			el('h3', { text: 'Linked accounts' }),
			el('p', { class: 'deckbot-hint', text: 'Read-only: every account that put a Bale user id into the profile field "X (formerly Twitter)". "Invalid" marks values the bot cannot use: not 2–15 digits, or the same id claimed by more than one account.' }),
			el('table', { class: 'grid' }, [
				el('thead', {}, [el('tr', {}, ['', 'Name', 'Email', 'X (formerly Twitter)', 'Status'].map((title) => el('th', { text: title })))]),
				el('tbody', {}, rows.length > 0 ? rows : [el('tr', {}, [el('td', { colspan: '5', text: 'No account has filled the profile field yet.' })])]),
			]),
		]);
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
			const results = await Promise.all([
				request(endpoints.settings),
				request(endpoints.tokens),
				request(endpoints.identities),
			]);
			state.settings = results[0].settings;
			state.deck = results[0].deck;

			const warning = state.deck && !state.deck.enabled
				? el('p', { class: 'deckbot-warning', text: 'The Deck app is not enabled. The bot API cannot work without it.' })
				: null;
			// replaceChildren(null, …) would render the literal text "null", so the warning
			// is only passed when it exists.
			root.replaceChildren(
				el('h2', { text: 'Deck Bot API' }),
				el('p', { text: 'Lets a Bale or Telegram bot list the Deck cards of a person and report them as done or not done.' }),
				...(warning ? [warning] : []),
				renderSetup(state.deck, results[0].identity),
				renderIdentities(results[2].identities),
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
