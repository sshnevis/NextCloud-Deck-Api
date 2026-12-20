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
