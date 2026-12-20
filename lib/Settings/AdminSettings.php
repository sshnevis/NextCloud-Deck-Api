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
				// The read-only list of accounts that filled the X (formerly Twitter) field.
				'identities' => $base . '/identities',
				// The bot talks to this base URL (document 02-bot-api.md).
				'base' => $this->urlGenerator->getAbsoluteURL('/index.php/apps/' . Application::APP_ID . '/api/v1'),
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
